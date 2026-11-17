<?php

/**
 * Durable Remote Cancellation Service
 *
 * Cancels provider-owned recurring billing through a strict, idempotent
 * contract and retries inconclusive lifecycle cancellations without replaying
 * any monetary operation.
 *
 * @package ArraySubs\Features\AutomaticPayments\Services
 */

namespace ArraySubs\Features\AutomaticPayments\Services;

defined('ABSPATH') || exit;

use ArraySubs\Supports\ActionScheduler;
use ArraySubs\Supports\GatewayMetaStore;
use ArraySubs\Supports\GatewayRemoteCancellation;
use ArraySubs\Features\AutomaticPayments\Contracts\AutomaticGatewayContract;

/**
 * Durable, binding-safe remote cancellation coordinator.
 */
final class RemoteCancellationRetry
{
    /**
     * Enable loading through the AutomaticPayments provider.
     *
     * @var bool
     */
    public static $loadable = true;

    /**
     * Persisted operation state.
     */
    private const META_OPERATION = '_arraysubs_gateway_remote_cancellation';

    /**
     * Maximum scheduled provider attempts after the synchronous attempt.
     */
    private const MAX_RETRY_ATTEMPTS = 5;

    /**
     * Provider-owned recurring object identifiers.
     *
     * @var string[]
     */
    private const REMOTE_BINDING_KEYS = [
        '_gateway_paypal_subscription_id',
        '_gateway_paddle_subscription_id',
        '_gateway_remote_subscription_id',
    ];

    /**
     * Backoff delays indexed by scheduled attempt number.
     *
     * @var array<int, int>
     */
    private const RETRY_DELAYS = [
        1 => 60,
        2 => 300,
        3 => 900,
        4 => 3600,
        5 => 21600,
    ];

    /**
     * Register the durable retry handler.
     */
    public function __construct()
    {
        add_action(
            ActionScheduler::HOOK_RETRY_GATEWAY_REMOTE_CANCELLATION,
            [$this, 'retry'],
            10,
            3
        );
    }

    /**
     * Request a strict remote cancellation.
     *
     * Lifecycle callers should enable retries. Administrative detach callers
     * deliberately keep this synchronous: a failure is returned to the REST
     * client and every local provider identifier remains intact.
     *
     * @param int    $subscription_id Subscription post ID.
     * @param string $gateway_slug    Captured gateway slug.
     * @param array  $context         Safe cancellation context.
     * @param bool   $retry_on_failure Whether a bounded retry may be queued.
     * @return array{success: bool, outcome: string, error_code: string, queued: bool, operation_id: string, gateway_context?: array<string, string>}
     */
    public static function request(
        int $subscription_id,
        string $gateway_slug,
        array $context = [],
        bool $retry_on_failure = true
    ): array {
        $subscription_id = absint($subscription_id);
        $gateway_slug    = sanitize_key($gateway_slug);
        $subscription    = function_exists('arraysubs_get_subscription')
            ? arraysubs_get_subscription($subscription_id)
            : null;
        $gateway         = GatewayResolver::resolveBySlug($gateway_slug);

        if (! $subscription instanceof \WP_Post) {
            return self::failure('invalid_subscription');
        }

        if (! $gateway instanceof AutomaticGatewayContract && ! $retry_on_failure) {
            return self::failure('gateway_unavailable');
        }

        // Lifecycle mutex is always outermost. This matches renewal,
        // cancellation finalization, undo, and gateway detach lock ordering.
        if (! ActionScheduler::acquireLock(
            ActionScheduler::HOOK_SUBSCRIPTION_MUTATION,
            [$subscription_id]
        )) {
            return self::failure('lifecycle_lock_busy');
        }

        if (! ActionScheduler::acquireLock(
            ActionScheduler::HOOK_RETRY_GATEWAY_REMOTE_CANCELLATION,
            [$subscription_id]
        )) {
            ActionScheduler::releaseLock(
                ActionScheduler::HOOK_SUBSCRIPTION_MUTATION,
                [$subscription_id]
            );
            return self::failure('operation_busy');
        }

        try {
            $operation_gateway_slug = $gateway instanceof AutomaticGatewayContract
                ? $gateway->getGatewaySlug()
                : $gateway_slug;
            $record = self::buildOperation($subscription_id, $operation_gateway_slug, $context);

            if ($retry_on_failure) {
                $existing = self::getOperation($subscription_id);

                // The cancellation lifecycle is emitted through two compatible
                // hooks. Reuse an already-queued operation instead of issuing a
                // second provider request in the same request.
                if (self::isSamePendingOperation($existing, $record)) {
                    return [
                        'success'      => false,
                        'outcome'      => 'pending',
                        'error_code'   => sanitize_key((string) ($existing['last_error'] ?? 'retry_pending')) ?: 'retry_pending',
                        'queued'       => true,
                        'operation_id' => (string) $existing['operation_id'],
                    ];
                }

                if (! self::saveOperation($subscription_id, $record)) {
                    // Still attempt the provider call. A successful synchronous
                    // cancellation is safe even when retry persistence is down.
                    $retry_on_failure     = false;
                    $record['error_code'] = 'operation_persistence_failed';
                }
            }

            $result = $gateway instanceof AutomaticGatewayContract
                ? self::execute($subscription_id, $gateway, $record)
                : self::failure('gateway_unavailable', (string) $record['operation_id']);

            if ($result['success']) {
                if ($retry_on_failure) {
                    self::completeOperation($subscription_id, $record, $result['outcome'], 0);
                }

                return array_merge($result, [
                    'queued'          => false,
                    'operation_id'    => (string) $record['operation_id'],
                    'gateway_context' => (array) ($result['gateway_context'] ?? []),
                ]);
            }

            if (self::isPermanentFailure($result['error_code'])) {
                if ($retry_on_failure) {
                    self::finishOperation(
                        $subscription_id,
                        $record,
                        'superseded',
                        $result['error_code'],
                        0
                    );
                }

                self::logFailure($operation_gateway_slug, $subscription_id, $result['error_code'], false);

                return array_merge($result, [
                    'queued'       => false,
                    'operation_id' => (string) $record['operation_id'],
                ]);
            }

            if ($retry_on_failure && self::queueRetry($subscription_id, $record, 1, $result['error_code'])) {
                return self::queuedFailure($record, $result['error_code']);
            }

            self::logFailure($operation_gateway_slug, $subscription_id, $result['error_code'], false);

            return array_merge($result, [
                'queued'       => false,
                'operation_id' => (string) $record['operation_id'],
            ]);
        } finally {
            ActionScheduler::releaseLock(
                ActionScheduler::HOOK_RETRY_GATEWAY_REMOTE_CANCELLATION,
                [$subscription_id]
            );
            ActionScheduler::releaseLock(
                ActionScheduler::HOOK_SUBSCRIPTION_MUTATION,
                [$subscription_id]
            );
        }
    }

    /**
     * Whether a cancellation has provider-owned recurring billing to stop.
     *
     * Manual and other non-automatic gateways (bacs, cheque, cod, ...) never
     * own a remote recurring schedule, so there is nothing to cancel or retry.
     * A recorded provider binding still requires the durable path while its
     * automatic gateway is unavailable.
     *
     * @param int    $subscription_id Subscription post ID.
     * @param string $gateway_slug    Captured gateway slug.
     * @return bool
     */
    public static function requiresRemoteCancellation(int $subscription_id, string $gateway_slug): bool
    {
        $gateway_slug = sanitize_key($gateway_slug);

        if (GatewayResolver::resolveBySlug($gateway_slug) instanceof AutomaticGatewayContract) {
            return true;
        }

        return self::bindingSnapshot(absint($subscription_id), $gateway_slug)['has_remote_binding'];
    }

    /**
     * Process one scheduled cancellation attempt.
     *
     * @param int    $subscription_id Subscription post ID.
     * @param string $operation_id    Immutable operation ID.
     * @param int    $attempt         Scheduled attempt number.
     * @return void
     */
    public function retry(int $subscription_id, string $operation_id, int $attempt): void
    {
        $subscription_id = absint($subscription_id);
        $operation_id    = sanitize_text_field($operation_id);
        $attempt         = absint($attempt);

        if (
            $subscription_id <= 0
            || '' === $operation_id
            || $attempt < 1
            || $attempt > self::MAX_RETRY_ATTEMPTS
        ) {
            return;
        }

        if (! ActionScheduler::acquireLock(
            ActionScheduler::HOOK_SUBSCRIPTION_MUTATION,
            [$subscription_id]
        )) {
            self::requeueContendedAttempt($subscription_id, $operation_id, $attempt);
            return;
        }

        if (! ActionScheduler::acquireLock(
            ActionScheduler::HOOK_RETRY_GATEWAY_REMOTE_CANCELLATION,
            [$subscription_id]
        )) {
            self::requeueContendedAttempt($subscription_id, $operation_id, $attempt);
            ActionScheduler::releaseLock(
                ActionScheduler::HOOK_SUBSCRIPTION_MUTATION,
                [$subscription_id]
            );
            return;
        }

        try {
            $record = self::getOperation($subscription_id);
            if (
                ! self::operationMatches($record, $operation_id)
                || 'pending' !== ($record['status'] ?? '')
                || $attempt !== (int) ($record['next_attempt'] ?? 0)
            ) {
                return;
            }

            if (! self::isRetryLifecycleValid($subscription_id, $record)) {
                self::finishOperation($subscription_id, $record, 'superseded', 'lifecycle_changed', $attempt);
                return;
            }

            $gateway = GatewayResolver::resolveBySlug((string) ($record['gateway_slug'] ?? ''));
            if (! $gateway instanceof AutomaticGatewayContract) {
                // A manual gateway can never resolve, so retrying would only
                // loop to exhaustion. Close it when no remote object exists.
                if (
                    empty($record['has_remote_binding'])
                    && ! self::requiresRemoteCancellation($subscription_id, (string) ($record['gateway_slug'] ?? ''))
                ) {
                    self::completeOperation(
                        $subscription_id,
                        $record,
                        GatewayRemoteCancellation::OUTCOME_NOT_REQUIRED,
                        $attempt
                    );
                    return;
                }

                $result = self::failure('gateway_unavailable', $operation_id);
            } else {
                $result = self::execute($subscription_id, $gateway, $record);
            }

            if ($result['success']) {
                self::completeOperation($subscription_id, $record, $result['outcome'], $attempt);
                return;
            }

            if (self::isPermanentFailure($result['error_code'])) {
                self::finishOperation($subscription_id, $record, 'superseded', $result['error_code'], $attempt);
                self::logFailure((string) ($record['gateway_slug'] ?? ''), $subscription_id, $result['error_code'], false);
                return;
            }

            if ($attempt >= self::MAX_RETRY_ATTEMPTS) {
                self::finishOperation($subscription_id, $record, 'exhausted', $result['error_code'], $attempt);
                self::logFailure((string) ($record['gateway_slug'] ?? ''), $subscription_id, $result['error_code'], true);
                self::addExhaustedNote($subscription_id);
                return;
            }

            self::queueRetry($subscription_id, $record, $attempt + 1, $result['error_code']);
        } finally {
            ActionScheduler::releaseLock(
                ActionScheduler::HOOK_RETRY_GATEWAY_REMOTE_CANCELLATION,
                [$subscription_id]
            );
            ActionScheduler::releaseLock(
                ActionScheduler::HOOK_SUBSCRIPTION_MUTATION,
                [$subscription_id]
            );
        }
    }

    /**
     * Supersede a queued pending-cancellation operation when cancellation is
     * undone locally.
     *
     * @param int $subscription_id Subscription post ID.
     * @return void
     */
    public static function supersedePendingCancellation(int $subscription_id): void
    {
        if (! ActionScheduler::acquireLock(
            ActionScheduler::HOOK_SUBSCRIPTION_MUTATION,
            [$subscription_id]
        )) {
            return;
        }

        if (! ActionScheduler::acquireLock(
            ActionScheduler::HOOK_RETRY_GATEWAY_REMOTE_CANCELLATION,
            [$subscription_id]
        )) {
            ActionScheduler::releaseLock(
                ActionScheduler::HOOK_SUBSCRIPTION_MUTATION,
                [$subscription_id]
            );
            return;
        }

        try {
            $record = self::getOperation($subscription_id);

            if (
                'pending_cancel' !== ($record['purpose'] ?? '')
                || ! in_array(($record['status'] ?? ''), ['created', 'pending'], true)
            ) {
                return;
            }

            self::finishOperation(
                $subscription_id,
                $record,
                'superseded',
                'cancellation_undone',
                (int) ($record['last_attempt'] ?? 0)
            );
            ActionScheduler::unscheduleAllForSubscriptionArg(
                ActionScheduler::HOOK_RETRY_GATEWAY_REMOTE_CANCELLATION,
                $subscription_id,
                ActionScheduler::GROUP_GATEWAY
            );
        } finally {
            ActionScheduler::releaseLock(
                ActionScheduler::HOOK_RETRY_GATEWAY_REMOTE_CANCELLATION,
                [$subscription_id]
            );
            ActionScheduler::releaseLock(
                ActionScheduler::HOOK_SUBSCRIPTION_MUTATION,
                [$subscription_id]
            );
        }
    }

    /**
     * Execute cancellation for the operation's exact gateway binding.
     *
     * @param int                      $subscription_id Subscription post ID.
     * @param AutomaticGatewayContract $gateway         Resolved gateway.
     * @param array                    $record          Persisted operation.
     * @return array{success: bool, outcome: string, error_code: string}
     */
    private static function execute(
        int $subscription_id,
        AutomaticGatewayContract $gateway,
        array $record
    ): array {
        $canonical_slug = sanitize_key($gateway->getGatewaySlug());
        $operation_slug = sanitize_key((string) ($record['gateway_slug'] ?? ''));

        if (!ActionScheduler::acquireLock(ActionScheduler::HOOK_SUBSCRIPTION_MUTATION, [$subscription_id])) {
            return self::failure('lifecycle_lock_busy', (string) ($record['operation_id'] ?? ''));
        }

        try {
            $current = self::bindingSnapshot($subscription_id, $operation_slug);

            if (
                'pending_cancel' === ($record['purpose'] ?? '')
                && ! self::isRetryLifecycleValid($subscription_id, $record)
            ) {
                return self::failure('lifecycle_changed', (string) ($record['operation_id'] ?? ''));
            }

            if (
                '' === $operation_slug
                || $canonical_slug !== $operation_slug
                || true !== ($record['binding_valid'] ?? false)
                || true !== ($current['binding_valid'] ?? false)
                || ! hash_equals((string) ($record['binding_fingerprint'] ?? ''), $current['fingerprint'])
            ) {
                $error_code = (string) (
                    $current['binding_error']
                    ?? $record['binding_error']
                    ?? 'binding_changed'
                );
                return self::failure($error_code ?: 'binding_changed', (string) ($record['operation_id'] ?? ''));
            }

            $expected_remote_id = (string) ($record['remote_subscription_id'] ?? '');
            if ($current['has_remote_binding'] && '' === $expected_remote_id) {
                return self::failure('invalid_remote_binding', (string) ($record['operation_id'] ?? ''));
            }

            try {
                $verified_outcome = '';
                if (method_exists($gateway, 'getRemoteBillingCancellationOutcome')) {
                    $verified_outcome = sanitize_key((string) $gateway->getRemoteBillingCancellationOutcome(
                        $subscription_id,
                        [
                            'effective_from' => (string) ($record['effective_from'] ?? 'immediately'),
                            'expected_remote_subscription_id' => $expected_remote_id,
                        ]
                    ));
                }

                if (in_array($verified_outcome, self::successfulOutcomes(), true)) {
                    $result = [
                        'success'    => true,
                        'outcome'    => $verified_outcome,
                        'error_code' => '',
                    ];
                } elseif (
                    '' === $expected_remote_id
                    && $gateway->isRemoteBillingCancellationSatisfied($subscription_id)
                ) {
                    $result = [
                        'success'    => true,
                        'outcome'    => $current['has_remote_binding']
                            ? GatewayRemoteCancellation::OUTCOME_ALREADY_ABSENT
                            : GatewayRemoteCancellation::OUTCOME_NOT_REQUIRED,
                        'error_code' => '',
                    ];
                } else {
                    $result = $gateway->cancelRemoteBillingContext(
                        $subscription_id,
                        [
                            'reason'                 => (string) ($record['reason'] ?? ''),
                            'source'                 => (string) ($record['source'] ?? 'system'),
                            'effective_from'         => (string) ($record['effective_from'] ?? 'immediately'),
                            'preserve_local_context' => true,
                            'expected_remote_subscription_id' => $expected_remote_id,
                        ]
                    );
                }
            } catch (\Throwable) {
                return self::failure('gateway_exception', (string) ($record['operation_id'] ?? ''));
            }

            $result = self::normalizeGatewayResult($result, $current['has_remote_binding']);
            if (! $result['success']) {
                return $result;
            }

        // The provider result is valid only for the exact binding captured
        // before the call. If an authorized reattachment won the race, leave
        // its local context intact and require a fresh operation.
            $verified = self::bindingSnapshot($subscription_id, $operation_slug);
            if (! hash_equals($current['fingerprint'], $verified['fingerprint'])) {
                return self::failure('binding_changed', (string) ($record['operation_id'] ?? ''));
            }

            if ('pending_cancel' === ($record['purpose'] ?? '')) {
                $pending_state = self::persistPendingCancellationState(
                    $subscription_id,
                    $record,
                    $result['outcome']
                );
                if (! $pending_state) {
                    return self::failure('local_persistence_failed', (string) ($record['operation_id'] ?? ''));
                }
            }

            if (! empty($record['persist_local_status']) && ! GatewayMetaStore::isDetached($subscription_id)) {
                $persisted = GatewayMetaStore::persist($subscription_id, ['_gateway_status' => 'inactive']);
                if (is_wp_error($persisted)) {
                    return self::failure('local_persistence_failed', (string) ($record['operation_id'] ?? ''));
                }
            }

            PaymentLoggingService::logPayment(
                $canonical_slug,
                $subscription_id,
                sprintf(
                    'Remote recurring billing cancellation satisfied (%s).',
                    $result['outcome']
                )
            );

            $result['gateway_context'] = $verified['gateway_context'];

            return $result;
        } finally {
            ActionScheduler::releaseLock(ActionScheduler::HOOK_SUBSCRIPTION_MUTATION, [$subscription_id]);
        }
    }

    /**
     * Persist the provider-side result needed by cancellation undo/finalize.
     *
     * @param int   $subscription_id Subscription post ID.
     * @param array $record          Operation record.
     * @param string $outcome         Confirmed cancellation outcome.
     * @return bool
     */
    private static function persistPendingCancellationState(
        int $subscription_id,
        array $record,
        string $outcome
    ): bool
    {
        $handled = 'next_billing_period' === ($record['effective_from'] ?? '')
            && GatewayRemoteCancellation::OUTCOME_CANCELLED === $outcome
            ? 'scheduled'
            : 'cancelled_eagerly';

        update_post_meta($subscription_id, '_gateway_pending_cancel_handled', $handled);
        update_post_meta(
            $subscription_id,
            '_gateway_pending_cancel_handled_at',
            current_time('mysql', true)
        );

        if ('cancelled_eagerly' === $handled) {
            update_post_meta($subscription_id, '_auto_renew', 'off');
        }

        return $handled === (string) get_post_meta(
            $subscription_id,
            '_gateway_pending_cancel_handled',
            true
        ) && '' !== (string) get_post_meta(
            $subscription_id,
            '_gateway_pending_cancel_handled_at',
            true
        ) && (
            'scheduled' === $handled
            || 'off' === (string) get_post_meta($subscription_id, '_auto_renew', true)
        );
    }

    /**
     * Normalize and strictly validate a gateway response.
     *
     * @param mixed $result             Raw gateway result.
     * @param bool  $has_remote_binding Whether a recurring object is recorded.
     * @return array{success: bool, outcome: string, error_code: string}
     */
    private static function normalizeGatewayResult($result, bool $has_remote_binding): array
    {
        if (! is_array($result) || true !== ($result['success'] ?? false)) {
            $error_code = is_array($result)
                ? sanitize_key((string) ($result['error_code'] ?? 'gateway_cancellation_failed'))
                : 'invalid_gateway_response';

            return self::failure($error_code ?: 'gateway_cancellation_failed');
        }

        $outcome = sanitize_key((string) ($result['outcome'] ?? ''));
        if (! in_array($outcome, self::successfulOutcomes(), true)) {
            return self::failure('invalid_gateway_outcome');
        }

        if (GatewayRemoteCancellation::OUTCOME_NOT_REQUIRED === $outcome && $has_remote_binding) {
            return self::failure('remote_binding_unresolved');
        }

        return [
            'success'    => true,
            'outcome'    => $outcome,
            'error_code' => '',
        ];
    }

    /**
     * Get successful outcomes accepted by the strict cancellation contract.
     *
     * @return string[]
     */
    private static function successfulOutcomes(): array
    {
        return [
            GatewayRemoteCancellation::OUTCOME_CANCELLED,
            GatewayRemoteCancellation::OUTCOME_NOT_REQUIRED,
            GatewayRemoteCancellation::OUTCOME_ALREADY_ABSENT,
        ];
    }

    /**
     * Build an immutable operation record.
     *
     * @param int                      $subscription_id Subscription post ID.
     * @param string                   $gateway_slug    Captured gateway slug.
     * @param array                    $context         Cancellation context.
     * @return array
     */
    private static function buildOperation(
        int $subscription_id,
        string $gateway_slug,
        array $context
    ): array {
        $gateway_slug = sanitize_key($gateway_slug);
        $binding      = self::bindingSnapshot($subscription_id, $gateway_slug);
        $purpose      = sanitize_key((string) ($context['purpose'] ?? 'lifecycle_cancel'));

        if (! in_array($purpose, ['admin_detach', 'lifecycle_cancel', 'pending_cancel'], true)) {
            $purpose = 'lifecycle_cancel';
        }

        $effective_from = 'next_billing_period' === ($context['effective_from'] ?? '')
            ? 'next_billing_period'
            : 'immediately';

        return [
            'operation_id'        => wp_generate_uuid4(),
            'gateway_slug'        => $gateway_slug,
            'binding_fingerprint' => $binding['fingerprint'],
            'binding_valid'       => $binding['binding_valid'],
            'binding_error'       => $binding['binding_error'],
            'has_remote_binding'  => $binding['has_remote_binding'],
            'remote_subscription_id' => (string) ($binding['remote_binding']['value'] ?? ''),
            'purpose'             => $purpose,
            'reason'              => sanitize_text_field((string) ($context['reason'] ?? 'subscription_cancelled')),
            'source'              => sanitize_text_field((string) ($context['source'] ?? 'system')),
            'effective_from'      => $effective_from,
            'persist_local_status' => ! empty($context['persist_local_status']),
            'status'              => 'created',
            'next_attempt'        => 0,
            'last_attempt'        => 0,
            'last_error'          => '',
            'created_at'          => time(),
            'updated_at'          => time(),
        ];
    }

    /**
     * Build a one-way fingerprint for the exact provider binding.
     *
     * @param int    $subscription_id Subscription post ID.
     * @param string $gateway_slug    Canonical gateway slug.
     * @return array{fingerprint: string, binding_valid: bool, binding_error: string, has_remote_binding: bool, gateway_context: array<string, string>, remote_binding: array}
     */
    private static function bindingSnapshot(int $subscription_id, string $gateway_slug): array
    {
        $context            = self::gatewayContextSnapshot($subscription_id);
        $remote_binding     = GatewayRemoteCancellation::getRemoteBinding($subscription_id, $gateway_slug);
        $has_remote_binding = false;

        foreach (self::REMOTE_BINDING_KEYS as $meta_key) {
            $value = $context[$meta_key] ?? '';
            if ('' !== $value) {
                $has_remote_binding = true;
                break;
            }
        }

        $fingerprint_context = $context;
        ksort($fingerprint_context);

        $payload = wp_json_encode([$gateway_slug, $fingerprint_context]);
        $secret  = function_exists('wp_salt')
            ? wp_salt('auth')
            : (defined('AUTH_KEY') ? (string) AUTH_KEY : 'arraysubs-gateway-binding');

        return [
            'fingerprint'        => hash_hmac('sha256', (string) $payload, $secret),
            'binding_valid'      => true === ($remote_binding['valid'] ?? false),
            'binding_error'      => sanitize_key((string) ($remote_binding['error_code'] ?? '')),
            'has_remote_binding' => $has_remote_binding,
            'gateway_context'    => $context,
            'remote_binding'     => $remote_binding,
        ];
    }

    /**
     * Ensure lock contention leaves one future pending retry action.
     *
     * Action Scheduler considers the current in-progress action "scheduled",
     * so its ordinary uniqueness helpers cannot be used here. A separate
     * short-lived requeue mutex serializes pending-only inspection and a
     * direct non-unique insert, while never advancing immutable operation
     * state without the main operation lock.
     *
     * @param int    $subscription_id Subscription ID.
     * @param string $operation_id    Operation ID.
     * @param int    $attempt         Exact attempt number.
     * @return bool
     */
    private static function requeueContendedAttempt(
        int $subscription_id,
        string $operation_id,
        int $attempt
    ): bool {
        $args      = [$subscription_id, $operation_id, $attempt];
        $lock_args = [$subscription_id, 'requeue', $operation_id, $attempt];

        if (!ActionScheduler::acquireLock(
            ActionScheduler::HOOK_RETRY_GATEWAY_REMOTE_CANCELLATION,
            $lock_args
        )) {
            return false;
        }

        try {
            if (!function_exists('as_get_scheduled_actions') || !function_exists('as_schedule_single_action')) {
                return false;
            }

            $pending_ids = as_get_scheduled_actions(
                [
                    'hook'     => ActionScheduler::HOOK_RETRY_GATEWAY_REMOTE_CANCELLATION,
                    'args'     => $args,
                    'group'    => ActionScheduler::GROUP_GATEWAY,
                    'status'   => \ActionScheduler_Store::STATUS_PENDING,
                    'per_page' => 10,
                    'orderby'  => 'date',
                    'order'    => 'ASC',
                ],
                'ids'
            );
            $pending_ids = array_values(array_map('absint', (array) $pending_ids));

            if (empty($pending_ids)) {
                $action_id = as_schedule_single_action(
                    time() + self::RETRY_DELAYS[1],
                    ActionScheduler::HOOK_RETRY_GATEWAY_REMOTE_CANCELLATION,
                    $args,
                    ActionScheduler::GROUP_GATEWAY,
                    false
                );

                return (int) $action_id > 0;
            }

            // Collapse any historical pending duplicates while retaining the
            // oldest future action. In-progress actions are excluded above.
            foreach (array_slice($pending_ids, 1) as $action_id) {
                try {
                    \ActionScheduler::store()->cancel_action($action_id);
                } catch (\Throwable) {
                    return false;
                }
            }

            return true;
        } finally {
            ActionScheduler::releaseLock(
                ActionScheduler::HOOK_RETRY_GATEWAY_REMOTE_CANCELLATION,
                $lock_args
            );
        }
    }

    /**
     * Capture the exact routing/provider context used by a subsequent atomic
     * detach compare. Values are returned only to trusted in-process callers.
     *
     * @param int $subscription_id Subscription post ID.
     * @return array<string, string>
     */
    private static function gatewayContextSnapshot(int $subscription_id): array
    {
        clean_post_cache($subscription_id);
        wp_cache_delete($subscription_id, 'post_meta');

        return GatewayMetaStore::captureDetachContext($subscription_id);
    }

    /**
     * Queue one bounded retry attempt.
     *
     * @param int    $subscription_id Subscription post ID.
     * @param array  $record          Operation record.
     * @param int    $attempt         Next attempt number.
     * @param string $error_code      Safe failure code.
     * @return bool True when an action is pending.
     */
    private static function queueRetry(
        int $subscription_id,
        array $record,
        int $attempt,
        string $error_code
    ): bool {
        if ($attempt < 1 || $attempt > self::MAX_RETRY_ATTEMPTS) {
            self::finishOperation($subscription_id, $record, 'exhausted', $error_code, $attempt - 1);
            self::addExhaustedNote($subscription_id);
            return false;
        }

        $current = self::getOperation($subscription_id);
        if (
            ! self::operationMatches($current, (string) ($record['operation_id'] ?? ''))
            || ! in_array(($current['status'] ?? ''), ['created', 'pending'], true)
        ) {
            return false;
        }

        $record['status']       = 'pending';
        $record['next_attempt'] = $attempt;
        $record['last_attempt'] = max(0, $attempt - 1);
        $record['last_error']   = sanitize_key($error_code) ?: 'gateway_cancellation_failed';
        $record['updated_at']   = time();

        if (! self::saveOperation($subscription_id, $record)) {
            return false;
        }

        $args = [$subscription_id, (string) $record['operation_id'], $attempt];
        if (ActionScheduler::isScheduled(
            ActionScheduler::HOOK_RETRY_GATEWAY_REMOTE_CANCELLATION,
            $args,
            ActionScheduler::GROUP_GATEWAY
        )) {
            return true;
        }

        $scheduled = ActionScheduler::scheduleIfNotExists(
            ActionScheduler::HOOK_RETRY_GATEWAY_REMOTE_CANCELLATION,
            time() + self::RETRY_DELAYS[$attempt],
            $args,
            ActionScheduler::GROUP_GATEWAY
        );

        if ($scheduled || ActionScheduler::isScheduled(
            ActionScheduler::HOOK_RETRY_GATEWAY_REMOTE_CANCELLATION,
            $args,
            ActionScheduler::GROUP_GATEWAY
        )) {
            self::logFailure(
                (string) ($record['gateway_slug'] ?? ''),
                $subscription_id,
                $record['last_error'],
                false,
                true
            );
            return true;
        }

        self::finishOperation($subscription_id, $record, 'exhausted', 'retry_schedule_failed', $attempt - 1);
        self::addExhaustedNote($subscription_id);
        return false;
    }

    /**
     * Verify a retry still belongs to a locally cancelled lifecycle.
     *
     * @param int   $subscription_id Subscription post ID.
     * @param array $record          Operation record.
     * @return bool
     */
    private static function isRetryLifecycleValid(int $subscription_id, array $record): bool
    {
        clean_post_cache($subscription_id);
        wp_cache_delete($subscription_id, 'post_meta');

        if ('pending_cancel' === ($record['purpose'] ?? '')) {
            return '1' === (string) get_post_meta($subscription_id, '_waiting_cancellation', true)
                && in_array(get_post_status($subscription_id), ['arraysubs-active', 'arraysubs-trial'], true);
        }

        return 'lifecycle_cancel' === ($record['purpose'] ?? '')
            && in_array(
                get_post_status($subscription_id),
                ['arraysubs-cancelled', 'arraysubs-expired', 'arraysubs-trial-expired'],
                true
            );
    }

    /**
     * Store the current operation and verify the write.
     *
     * @param int   $subscription_id Subscription post ID.
     * @param array $record          Operation record.
     * @return bool
     */
    private static function saveOperation(int $subscription_id, array $record): bool
    {
        update_post_meta($subscription_id, self::META_OPERATION, $record);

        return self::getOperation($subscription_id) === $record;
    }

    /**
     * Read the persisted operation.
     *
     * @param int $subscription_id Subscription post ID.
     * @return array
     */
    private static function getOperation(int $subscription_id): array
    {
        wp_cache_delete($subscription_id, 'post_meta');
        $record = get_post_meta($subscription_id, self::META_OPERATION, true);

        return is_array($record) ? $record : [];
    }

    /**
     * Check whether a record has an exact operation ID.
     *
     * @param array  $record       Operation record.
     * @param string $operation_id Operation ID.
     * @return bool
     */
    private static function operationMatches(array $record, string $operation_id): bool
    {
        $stored_id = (string) ($record['operation_id'] ?? '');

        return '' !== $stored_id && '' !== $operation_id && hash_equals($stored_id, $operation_id);
    }

    /**
     * Check whether an operation is still current.
     *
     * @param int    $subscription_id Subscription post ID.
     * @param string $operation_id    Operation ID.
     * @return bool
     */
    private static function isCurrentOperation(int $subscription_id, string $operation_id): bool
    {
        return self::operationMatches(self::getOperation($subscription_id), $operation_id);
    }

    /**
     * Detect an equivalent pending operation.
     *
     * @param array $existing Existing record.
     * @param array $new      Proposed record.
     * @return bool
     */
    private static function isSamePendingOperation(array $existing, array $new): bool
    {
        return 'pending' === ($existing['status'] ?? '')
            && 0 < (int) ($existing['next_attempt'] ?? 0)
            && ($existing['gateway_slug'] ?? '') === ($new['gateway_slug'] ?? '')
            && ($existing['purpose'] ?? '') === ($new['purpose'] ?? '')
            && ($existing['effective_from'] ?? '') === ($new['effective_from'] ?? '')
            && hash_equals(
                (string) ($existing['binding_fingerprint'] ?? ''),
                (string) ($new['binding_fingerprint'] ?? '')
            );
    }

    /**
     * Mark an operation successful.
     *
     * @param int    $subscription_id Subscription post ID.
     * @param array  $record          Operation record.
     * @param string $outcome         Successful outcome.
     * @param int    $attempt         Last attempt number.
     * @return void
     */
    private static function completeOperation(
        int $subscription_id,
        array $record,
        string $outcome,
        int $attempt
    ): void {
        $record['outcome']      = sanitize_key($outcome);
        $record['completed_at'] = time();
        self::finishOperation($subscription_id, $record, 'succeeded', '', $attempt);
    }

    /**
     * Persist a terminal operation state when it is still current.
     *
     * @param int    $subscription_id Subscription post ID.
     * @param array  $record          Operation record.
     * @param string $status          Terminal status.
     * @param string $error_code      Safe failure code.
     * @param int    $attempt         Last attempt number.
     * @return void
     */
    private static function finishOperation(
        int $subscription_id,
        array $record,
        string $status,
        string $error_code,
        int $attempt
    ): void {
        $current = self::getOperation($subscription_id);
        if (
            ! self::operationMatches($current, (string) ($record['operation_id'] ?? ''))
            || ! in_array(($current['status'] ?? ''), ['created', 'pending'], true)
        ) {
            return;
        }

        $record['status']       = sanitize_key($status);
        $record['last_error']   = sanitize_key($error_code);
        $record['last_attempt'] = max(0, $attempt);
        $record['next_attempt'] = 0;
        $record['updated_at']   = time();

        self::saveOperation($subscription_id, $record);
    }

    /**
     * Return whether a failure can never become safe on retry.
     *
     * @param string $error_code Safe error code.
     * @return bool
     */
    private static function isPermanentFailure(string $error_code): bool
    {
        return in_array(
            $error_code,
            [
                'binding_changed',
                'remote_binding_ambiguous',
                'remote_binding_gateway_mismatch',
                'invalid_gateway_outcome',
                'invalid_remote_identifier',
                'invalid_remote_binding',
                'lifecycle_changed',
                'remote_binding_unresolved',
            ],
            true
        );
    }

    /**
     * Log a safe retry result without provider payloads or credentials.
     *
     * @param string $gateway_slug    Gateway slug.
     * @param int    $subscription_id Subscription post ID.
     * @param string $error_code      Safe error code.
     * @param bool   $exhausted       Whether attempts are exhausted.
     * @param bool   $queued          Whether another attempt is queued.
     * @return void
     */
    private static function logFailure(
        string $gateway_slug,
        int $subscription_id,
        string $error_code,
        bool $exhausted = false,
        bool $queued = false
    ): void {
        $state = $exhausted ? 'exhausted' : ($queued ? 'retry queued' : 'failed');

        PaymentLoggingService::logPayment(
            sanitize_key($gateway_slug) ?: 'system',
            $subscription_id,
            sprintf(
                'Remote recurring billing cancellation %1$s (%2$s).',
                $state,
                sanitize_key($error_code) ?: 'gateway_cancellation_failed'
            ),
            'error'
        );
    }

    /**
     * Add one private operational note after retries are exhausted.
     *
     * @param int $subscription_id Subscription post ID.
     * @return void
     */
    private static function addExhaustedNote(int $subscription_id): void
    {
        if (! function_exists('arraysubs_add_subscription_note')) {
            return;
        }

        arraysubs_add_subscription_note(
            $subscription_id,
            sprintf(
                /* translators: %d: number of remote cancellation retry attempts */
                __('Remote recurring billing cancellation could not be confirmed after %d retry attempts. Review the gateway before re-enabling automatic renewal.', 'arraysubs'),
                self::MAX_RETRY_ATTEMPTS
            ),
            'private'
        );
    }

    /**
     * Build a normalized failure.
     *
     * @param string $error_code   Safe error code.
     * @param string $operation_id Optional operation ID.
     * @return array{success: bool, outcome: string, error_code: string, queued: bool, operation_id: string}
     */
    private static function failure(string $error_code, string $operation_id = ''): array
    {
        return [
            'success'      => false,
            'outcome'      => 'failed',
            'error_code'   => sanitize_key($error_code) ?: 'gateway_cancellation_failed',
            'queued'       => false,
            'operation_id' => sanitize_text_field($operation_id),
        ];
    }

    /**
     * Build a normalized queued failure.
     *
     * @param array  $record     Operation record.
     * @param string $error_code Safe error code.
     * @return array{success: bool, outcome: string, error_code: string, queued: bool, operation_id: string}
     */
    private static function queuedFailure(array $record, string $error_code): array
    {
        return [
            'success'      => false,
            'outcome'      => 'pending',
            'error_code'   => sanitize_key($error_code) ?: 'gateway_cancellation_failed',
            'queued'       => true,
            'operation_id' => (string) ($record['operation_id'] ?? ''),
        ];
    }
}
