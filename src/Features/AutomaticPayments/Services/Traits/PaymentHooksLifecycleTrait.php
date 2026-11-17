<?php

/**
 * Payment Hooks Lifecycle Trait
 *
 * Split from Hooks.php — verbatim method moves only, no logic changes.
 *
 * @package ArraySubs\Features\AutomaticPayments\Services\Traits
 */

namespace ArraySubs\Features\AutomaticPayments\Services\Traits;

defined('ABSPATH') || exit;

use ArraySubs\Supports\GatewayMetaStore;
use ArraySubs\Supports\GatewayRemoteCancellation;
use ArraySubs\Features\AutomaticPayments\Services\BillingClockOwnership;
use ArraySubs\Features\AutomaticPayments\Services\GatewayResolver;
use ArraySubs\Features\AutomaticPayments\Services\PaymentLoggingService;
use ArraySubs\Features\AutomaticPayments\Services\PaymentMetaNormalizer;
use ArraySubs\Features\AutomaticPayments\Services\RemoteCancellationRetry;
use ArraySubs\Features\AutomaticPayments\Services\TwoWaySyncGuard;

trait PaymentHooksLifecycleTrait
{
    /**
     * Handle subscription cancellation — clean up remote billing context.
     *
     * @param int      $subscription_id The subscription post ID.
     * @param \WP_Post $subscription    Subscription post.
     * @param string   $cancel_type     Cancellation type.
     * @return void
     */
    public function onSubscriptionCancelled(int $subscription_id, \WP_Post $subscription, string $cancel_type): void
    {
        $this->cleanupRemoteBillingContext($subscription_id, 'cancelled');
    }

    /**
     * Handle overdue subscription cancellation.
     *
     * @param int   $subscription_id The subscription post ID.
     * @param mixed $data            Subscription data.
     * @return void
     */
    public function onSubscriptionCancelledOverdue(int $subscription_id, $data = null): void
    {
        $this->cleanupRemoteBillingContext($subscription_id, 'cancelled_overdue');
    }

    /**
     * Handle explicit remote-billing cancellation requests from core flows such
     * as auto-downgrade before the subscription is switched back to a manual
     * renewal model.
     *
     * @param int    $subscription_id The subscription post ID.
     * @param string $gateway_slug    Gateway slug passed by core.
     * @return void
     */
    public function onGatewaySubscriptionCancelled(int $subscription_id, string $gateway_slug = ''): void
    {
        $this->cleanupRemoteBillingContext($subscription_id, 'gateway_cancelled');
    }

    /**
     * Return proof of remote cancellation to the core auto-downgrade gate.
     *
     * This path deliberately preserves all local gateway identifiers and
     * statuses. Core performs the serialized detach only after this callback
     * returns a validated success outcome.
     *
     * @param mixed  $current_result Current filter result.
     * @param int    $subscription_id Subscription post ID.
     * @param string $gateway_slug    Gateway slug captured by core.
     * @param array  $context         Auto-downgrade context.
     * @return array{success: bool, outcome: string, error_code: string}
     */
    public function filterAutoDowngradeRemoteCancellation(
        $current_result,
        int $subscription_id,
        string $gateway_slug,
        array $context
    ): array {
        if (is_array($current_result) && GatewayRemoteCancellation::isSuccessful($current_result)) {
            return $current_result;
        }

        $subscription = arraysubs_get_subscription($subscription_id);
        $gateway      = GatewayResolver::resolveBySlug($gateway_slug);

        if (! $subscription instanceof \WP_Post || ! $gateway) {
            return $this->autoDowngradeCancellationFailure('gateway_unavailable');
        }

        $expected_binding = is_array($context['remote_binding'] ?? null)
            ? $context['remote_binding']
            : [];
        $expected_remote_id = trim((string) ($expected_binding['value'] ?? ''));

        if (
            true !== ($expected_binding['valid'] ?? false)
            || (! empty($context['has_remote_binding']) && '' === $expected_remote_id)
        ) {
            return $this->autoDowngradeCancellationFailure('invalid_remote_binding');
        }

        try {
            $verified_outcome = '';
            if (method_exists($gateway, 'getRemoteBillingCancellationOutcome')) {
                $verified_outcome = sanitize_key((string) $gateway->getRemoteBillingCancellationOutcome(
                    $subscription_id,
                    [
                        'effective_from' => 'immediately',
                        'expected_remote_subscription_id' => $expected_remote_id,
                    ]
                ));
            }

            if (in_array(
                $verified_outcome,
                [
                    GatewayRemoteCancellation::OUTCOME_CANCELLED,
                    GatewayRemoteCancellation::OUTCOME_NOT_REQUIRED,
                    GatewayRemoteCancellation::OUTCOME_ALREADY_ABSENT,
                ],
                true
            )) {
                return [
                    'success'    => true,
                    'outcome'    => $verified_outcome,
                    'error_code' => '',
                ];
            }

            if ('' === $expected_remote_id && $gateway->isRemoteBillingCancellationSatisfied($subscription_id)) {
                return [
                    'success'    => true,
                    'outcome'    => empty($context['has_remote_binding'])
                        ? GatewayRemoteCancellation::OUTCOME_NOT_REQUIRED
                        : GatewayRemoteCancellation::OUTCOME_ALREADY_ABSENT,
                    'error_code' => '',
                ];
            }

            $result = $gateway->cancelRemoteBillingContext(
                $subscription_id,
                [
                    'reason'                 => __('Automatic plan downgrade.', 'arraysubs'),
                    'source'                 => 'auto_downgrade',
                    'effective_from'         => 'immediately',
                    'preserve_local_context' => true,
                    'expected_remote_subscription_id' => $expected_remote_id,
                ]
            );
        } catch (\Throwable) {
            $this->logAutoDowngradeCancellationFailure($gateway->getGatewaySlug(), $subscription_id, 'gateway_exception');
            return $this->autoDowngradeCancellationFailure('gateway_exception');
        }

        if (! is_array($result) || true !== ($result['success'] ?? false)) {
            $error_code = is_array($result)
                ? sanitize_key((string) ($result['error_code'] ?? 'gateway_cancellation_failed'))
                : 'invalid_gateway_response';
            $error_code = $error_code ?: 'gateway_cancellation_failed';

            $this->logAutoDowngradeCancellationFailure($gateway->getGatewaySlug(), $subscription_id, $error_code);
            return $this->autoDowngradeCancellationFailure($error_code);
        }

        $outcome = sanitize_key((string) ($result['outcome'] ?? ''));
        if (! in_array(
            $outcome,
            [
                GatewayRemoteCancellation::OUTCOME_CANCELLED,
                GatewayRemoteCancellation::OUTCOME_NOT_REQUIRED,
                GatewayRemoteCancellation::OUTCOME_ALREADY_ABSENT,
            ],
            true
        )) {
            $this->logAutoDowngradeCancellationFailure($gateway->getGatewaySlug(), $subscription_id, 'invalid_gateway_outcome');
            return $this->autoDowngradeCancellationFailure('invalid_gateway_outcome');
        }

        PaymentLoggingService::log(
            $gateway->getGatewaySlug(),
            'info',
            sprintf(
                'Auto-downgrade remote cancellation gate satisfied for subscription #%1$d (%2$s).',
                $subscription_id,
                $outcome
            )
        );

        return [
            'success'    => true,
            'outcome'    => $outcome,
            'error_code' => '',
        ];
    }

    /**
     * Handle a scheduled (end-of-period) cancellation.
     *
     * Stripe is plugin-controlled — the free plugin's renewal-pipeline layers
     * already block charges during the pending-cancel window, so no gateway
     * call is needed.
     *
     * Paddle natively supports a reversible cancel-at-period-end via
     * `effective_from='next_billing_period'`. We use that.
     *
     * PayPal does not support scheduling a cancel; cancelling its billing
     * agreement is terminal. To avoid a double charge during the pending-cancel
     * window we cancel the agreement immediately. The local subscription stays
     * active until the scheduled date. If the customer undoes the cancellation
     * a clear note is added explaining that auto-renewal must be re-authorized.
     *
     * Hook signature: arraysubs_data_waiting_cancellation ($subscription_id, $reason)
     *
     * The actor (`_cancelled_by`) is read from subscription meta which is
     * populated by the canonical helper before this action fires. The
     * second action argument is the cancellation reason, not the actor.
     *
     * @param int    $subscription_id The subscription ID.
     * @param string $reason          Cancellation reason text (informational).
     * @return void
     */
    public function onPendingCancellationScheduled(int $subscription_id, string $reason = ''): void
    {
        $gateway = GatewayResolver::resolveForSubscription($subscription_id);

        if (! $gateway || GatewayMetaStore::isDetached($subscription_id)) {
            return;
        }

        // Avoid acting twice if the gateway was already cancelled (e.g. by an
        // admin who clicked schedule then immediate-cancel within the same
        // session, or by a webhook echo).
        $already_handled = get_post_meta($subscription_id, '_gateway_pending_cancel_handled', true);
        if (! empty($already_handled)) {
            return;
        }

        // Plugin-controlled gateways (Stripe, Mollie): the renewal pipeline
        // already blocks charges during pending-cancel via Action Scheduler
        // unschedule + the `arraysubs_should_generate_renewal_invoice` filter.
        // ArraySubs owns the clock, so there is no remote billing schedule to
        // stop and nothing to call.
        if (! BillingClockOwnership::forGateway($gateway, $subscription_id)) {
            return;
        }

        // Can the provider itself be told to stop at the end of the period?
        $supports_period_end = $gateway->supportsSubscriptionCapability('remote_cancel_at_period_end');

        if (TwoWaySyncGuard::wasInitiatedLocally('cancel', $subscription_id)) {
            return;
        }

        TwoWaySyncGuard::markInitiated('cancel', $subscription_id);

        // Read the actual actor from canonical meta (set by the helper
        // before this action fires).
        $cancelled_by = (string) get_post_meta($subscription_id, '_cancelled_by', true);

        // Paddle: cancel at next billing period (reversible).
        if ($supports_period_end) {
            $result = RemoteCancellationRetry::request(
                $subscription_id,
                $gateway->getGatewaySlug(),
                [
                    'purpose'        => 'pending_cancel',
                    'reason'         => 'scheduled_end_of_period',
                    'source'         => $cancelled_by ?: 'system',
                    'effective_from' => 'next_billing_period',
                ],
                true
            );

            if ($result['success']) {
                PaymentLoggingService::logPayment(
                    $gateway->getGatewaySlug(),
                    $subscription_id,
                    'Gateway scheduled to cancel at next billing period.'
                );
                return;
            }

            if (! $result['queued']) {
                PaymentLoggingService::logPayment(
                    $gateway->getGatewaySlug(),
                    $subscription_id,
                    sprintf(
                        'Failed to schedule gateway cancellation without a queued retry (%s).',
                        sanitize_key((string) ($result['error_code'] ?? 'gateway_cancellation_failed'))
                    ),
                    'error'
                );
            }
            return;
        }

        // PayPal (gateway-controlled, non-reversible): cancel the billing
        // agreement immediately. The local subscription stays active until the
        // scheduled date. Auto-renew is set to off so the local pipeline never
        // tries to charge a cancelled agreement.
        $result = RemoteCancellationRetry::request(
            $subscription_id,
            $gateway->getGatewaySlug(),
            [
                'purpose'        => 'pending_cancel',
                'reason'         => 'scheduled_end_of_period',
                'source'         => $cancelled_by ?: 'system',
                'effective_from' => 'immediately',
            ],
            true
        );

        if ($result['success']) {
            PaymentLoggingService::logPayment(
                $gateway->getGatewaySlug(),
                $subscription_id,
                'Gateway billing agreement cancelled immediately to prevent charges during pending-cancel window. Auto-renew disabled locally.'
            );
            return;
        }

        if (! $result['queued']) {
            PaymentLoggingService::logPayment(
                $gateway->getGatewaySlug(),
                $subscription_id,
                sprintf(
                    'Failed to cancel gateway billing agreement during pending-cancel without a queued retry (%s).',
                    sanitize_key((string) ($result['error_code'] ?? 'gateway_cancellation_failed'))
                ),
                'error'
            );
        }
    }

    /**
     * Handle reversal of a scheduled cancellation.
     *
     * For gateways where the gateway-side cancellation was reversible (Paddle),
     * reverse it. For non-reversible gateways (PayPal) log a clear note that
     * the customer must re-authorize auto-renewal.
     *
     * @param int $subscription_id The subscription ID.
     * @return void
     */
    public function onPendingCancellationUndone(int $subscription_id): void
    {
        RemoteCancellationRetry::supersedePendingCancellation($subscription_id);

        $handled = (string) get_post_meta($subscription_id, '_gateway_pending_cancel_handled', true);

        if ('' === $handled) {
            return;
        }

        $gateway = GatewayResolver::resolveForSubscription($subscription_id);

        delete_post_meta($subscription_id, '_gateway_pending_cancel_handled');
        delete_post_meta($subscription_id, '_gateway_pending_cancel_handled_at');

        if (! $gateway || GatewayMetaStore::isDetached($subscription_id)) {
            return;
        }

        if ('scheduled' === $handled && $gateway->supportsSubscriptionCapability('cancel_at_period_end_reversible')) {
            $result = $gateway->restoreScheduledCancel($subscription_id);

            if (! empty($result['success'])) {
                PaymentLoggingService::logPayment(
                    $gateway->getGatewaySlug(),
                    $subscription_id,
                    'Gateway scheduled cancellation reversed; renewals will resume on the original schedule.'
                );
                return;
            }

            PaymentLoggingService::logPayment(
                $gateway->getGatewaySlug(),
                $subscription_id,
                sprintf('Failed to reverse gateway scheduled cancellation: %s. Customer may need to update payment method.', $result['message'] ?? 'unknown error'),
                'error'
            );
            return;
        }

        if ('cancelled_eagerly' === $handled) {
            // PayPal-style: gateway billing agreement is gone for good. Mark
            // the gateway inactive and leave a clear note. Auto-renew remains
            // off so the local pipeline does not attempt automatic charges.
            $this->persistGatewayMetaOrLog($subscription_id, ['_gateway_status' => 'inactive']);

            PaymentLoggingService::logPayment(
                $gateway->getGatewaySlug(),
                $subscription_id,
                'Cancellation undone, but the gateway billing agreement was already cancelled and cannot be reactivated. The customer must re-authorize automatic payments to resume auto-renewal.',
                'warning'
            );
        }
    }

    /**
     * Handle subscription paused.
     * Calls pauseRemoteBillingContext() on the gateway if it supports pause.
     *
     * @param mixed $current         Result from an earlier handler.
     * @param int   $subscription_id The subscription post ID.
     * @param mixed $data            Pause duration/context.
     * @return mixed Gateway result or the previous result when not handled.
     */
    public function onSubscriptionPaused($current, int $subscription_id, $data = null)
    {
        if (is_wp_error($current) || false === $current || (is_array($current) && isset($current['success']) && empty($current['success']))) {
            return $current;
        }

        $gateway = GatewayResolver::resolveForSubscription($subscription_id);

        if (! $gateway || ! $gateway->supportsSubscriptionCapability('pause')) {
            return $current;
        }

        if (TwoWaySyncGuard::wasInitiatedLocally('pause', $subscription_id)) {
            return $current;
        }

        TwoWaySyncGuard::markInitiated('pause', $subscription_id);

        $result = $gateway->pauseRemoteBillingContext($subscription_id);

        PaymentLoggingService::logPayment(
            $gateway->getGatewaySlug(),
            $subscription_id,
            ! empty($result['success'])
                ? 'Remote billing paused'
                : sprintf('Failed to pause remote billing: %s', $result['message'] ?? 'unknown error'),
            ! empty($result['success']) ? 'info' : 'error'
        );

        return is_array($result) ? array_merge($result, ['handled' => true]) : $result;
    }

    /**
     * Handle subscription resumed.
     * Calls resumeRemoteBillingContext() on the gateway if it supports resume.
     *
     * @param mixed $current         Result from an earlier handler.
     * @param int   $subscription_id The subscription post ID.
     * @return mixed Gateway result or the previous result when not handled.
     */
    public function onSubscriptionResumed($current, int $subscription_id)
    {
        if (is_wp_error($current) || false === $current || (is_array($current) && isset($current['success']) && empty($current['success']))) {
            return $current;
        }

        $gateway = GatewayResolver::resolveForSubscription($subscription_id);

        if (! $gateway || ! $gateway->supportsSubscriptionCapability('resume')) {
            return $current;
        }

        if (TwoWaySyncGuard::wasInitiatedLocally('resume', $subscription_id)) {
            return $current;
        }

        TwoWaySyncGuard::markInitiated('resume', $subscription_id);

        $result = $gateway->resumeRemoteBillingContext($subscription_id);

        PaymentLoggingService::logPayment(
            $gateway->getGatewaySlug(),
            $subscription_id,
            ! empty($result['success'])
                ? 'Remote billing resumed'
                : sprintf('Failed to resume remote billing: %s', $result['message'] ?? 'unknown error'),
            ! empty($result['success']) ? 'info' : 'error'
        );

        return is_array($result) ? array_merge($result, ['handled' => true]) : $result;
    }

    /**
     * Handle plan switch completed.
     * Re-captures payment context after a subscription product switch.
     *
     * Core fires: do_action('arraysubs_plan_switch_completed', $subscription_id, $old_product_id, $new_product_id, $switch_type)
     *
     * @param int    $subscription_id The subscription post ID.
     * @param int    $old_product_id  The previous product ID.
     * @param int    $new_product_id  The new product ID.
     * @param string $switch_type     Switch type (upgrade, downgrade, crossgrade).
     * @param array  $event_context   Optional signed-order completion context.
     * @return void
     */
    public function onPlanSwitchCompleted(
        int $subscription_id,
        int $old_product_id = 0,
        int $new_product_id = 0,
        string $switch_type = '',
        array $event_context = []
    ): void {
        if ($switch_type === 'auto_downgrade') {
            return;
        }

        $contract_key = strtolower((string) ($event_context['contract_key'] ?? ''));
        $is_contract_event = 1 === preg_match('/^[a-f0-9]{64}$/D', $contract_key);
        $marker_key = '_arraysubs_gateway_context_switch_contract';

        if (
            $is_contract_event
            && hash_equals(
                $contract_key,
                (string) get_post_meta($subscription_id, $marker_key, true)
            )
        ) {
            return;
        }

        $gateway = GatewayResolver::resolveForSubscription($subscription_id);

        if (! $gateway || GatewayMetaStore::isDetached($subscription_id)) {
            return;
        }

        // Look up the subscription's current order to re-capture payment context.
        $order_id = PaymentMetaNormalizer::findOrderForSubscription($subscription_id);
        $order    = $order_id > 0 ? wc_get_order($order_id) : null;

        if (! $order) {
            return;
        }

        // Re-capture payment context from the existing order.
        $gateway->captureContextFromOrder($order, $subscription_id);

        PaymentLoggingService::logPayment(
            $gateway->getGatewaySlug(),
            $subscription_id,
            sprintf(
                'Payment context updated after plan switch (%s): product %d → %d',
                $switch_type,
                $old_product_id,
                $new_product_id
            )
        );

        if ($is_contract_event) {
            update_post_meta($subscription_id, $marker_key, $contract_key);
        }
    }

    /**
     * Clean up remote billing context when subscription ends.
     *
     * @param int    $subscription_id The subscription post ID.
     * @param string $reason          Cancellation reason.
     * @return void
     */
    private function cleanupRemoteBillingContext(int $subscription_id, string $reason): void
    {
        $gateway_slug = sanitize_key((string) get_post_meta($subscription_id, '_payment_gateway', true));
        if ('' === $gateway_slug) {
            $gateway_slug = sanitize_key((string) get_post_meta($subscription_id, '_payment_method', true));
        }

        if ('' === $gateway_slug) {
            return;
        }

        // Manual gateways (bacs, cheque, cod, ...) have no remote billing to
        // cancel, so no operation, retry, or failure note may be created.
        if (! RemoteCancellationRetry::requiresRemoteCancellation($subscription_id, $gateway_slug)) {
            return;
        }

        // Check TwoWaySyncGuard to avoid echo loops
        if (TwoWaySyncGuard::wasInitiatedLocally('cancel', $subscription_id)) {
            return;
        }

        $cancellation_source = get_post_meta($subscription_id, '_cancellation_source', true);

        // If gateway initiated this cancellation, don't call back to gateway
        if ('gateway' === $cancellation_source) {
            return;
        }

        // If we already handled the gateway side at pending-cancel scheduling
        // (PayPal eager cancel) the billing agreement is already terminated;
        // calling cancel again will return an error or a no-op. Treat the
        // gateway side as already done and just clear the sentinel meta.
        $pending_handled = (string) get_post_meta($subscription_id, '_gateway_pending_cancel_handled', true);
        if ('cancelled_eagerly' === $pending_handled) {
            delete_post_meta($subscription_id, '_gateway_pending_cancel_handled');
            delete_post_meta($subscription_id, '_gateway_pending_cancel_handled_at');
            $this->persistGatewayMetaOrLog($subscription_id, ['_gateway_status' => 'inactive']);
            return;
        }
        // For Paddle scheduled-cancel: the gateway will cancel itself when its
        // own scheduled change fires; clear our sentinel and let the webhook
        // confirm the final state. If the cron beats Paddle's schedule we still
        // call cancel here as a safety net.
        if ('scheduled' === $pending_handled) {
            delete_post_meta($subscription_id, '_gateway_pending_cancel_handled');
            delete_post_meta($subscription_id, '_gateway_pending_cancel_handled_at');
        }

        // Mark that we're initiating this action locally
        TwoWaySyncGuard::markInitiated('cancel', $subscription_id);

        $result = RemoteCancellationRetry::request(
            $subscription_id,
            $gateway_slug,
            [
                'purpose'              => 'lifecycle_cancel',
                'reason'               => $reason,
                'source'               => $cancellation_source ?: 'system',
                'effective_from'       => 'immediately',
                'persist_local_status' => true,
            ],
            true
        );

        if (! $result['success'] && ! $result['queued']) {
            PaymentLoggingService::logPayment(
                $gateway_slug,
                $subscription_id,
                sprintf(
                    'Remote billing cancellation failed without a queued retry (%s).',
                    sanitize_key((string) ($result['error_code'] ?? 'gateway_cancellation_failed'))
                ),
                'error'
            );
        }
    }

    /**
     * Build a safe failure for the core auto-downgrade cancellation contract.
     *
     * @param string $error_code Internal error code.
     * @return array{success: bool, outcome: string, error_code: string}
     */
    private function autoDowngradeCancellationFailure(string $error_code): array
    {
        return [
            'success'    => false,
            'outcome'    => 'failed',
            'error_code' => sanitize_key($error_code) ?: 'gateway_cancellation_failed',
        ];
    }

    /**
     * Log an auto-downgrade cancellation failure without provider payloads.
     *
     * @param string $gateway_slug    Gateway slug.
     * @param int    $subscription_id Subscription post ID.
     * @param string $error_code      Safe internal error code.
     * @return void
     */
    private function logAutoDowngradeCancellationFailure(
        string $gateway_slug,
        int $subscription_id,
        string $error_code
    ): void {
        PaymentLoggingService::log(
            $gateway_slug,
            'error',
            sprintf(
                'Auto-downgrade remote cancellation failed for subscription #%1$d (%2$s).',
                $subscription_id,
                sanitize_key($error_code) ?: 'gateway_cancellation_failed'
            )
        );
    }
}
