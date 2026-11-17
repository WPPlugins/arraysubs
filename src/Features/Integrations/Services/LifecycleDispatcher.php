<?php

/**
 * Normalises subscription lifecycle events for integrations.
 *
 * ArraySubs fires a couple of dozen lifecycle actions with inconsistent
 * signatures. Rather than have every integration bind six of them and rebuild
 * the same customer/product lookup, this binds them once and re-emits a single
 * action with a flat payload:
 *
 *     do_action( 'arraysubs_lifecycle_event', string $event, array $payload );
 *
 * This class is ours end to end — it references no third-party symbol and has no
 * detection gate, so it always loads.
 *
 * @package ArraySubs\Features\Integrations\Services
 */

namespace ArraySubs\Features\Integrations\Services;

defined('ABSPATH') || exit;

use ArraySubs\Features\Integrations\Support\SubscriptionEvent;

/**
 * Class LifecycleDispatcher
 */
class LifecycleDispatcher
{
    use \ArraySubs\Features\Integrations\Services\Traits\LifecycleDetailsTrait;
    use \ArraySubs\Features\Integrations\Services\Traits\LifecycleOperationsTrait;
    /**
     * Enable auto-loading.
     *
     * @var bool
     */
    public static $loadable = true;

    /**
     * The action integrations listen on.
     *
     * @var string
     */
    public const EVENT_HOOK = 'arraysubs_lifecycle_event';

    /**
     * Events that start or confirm an entitlement in their own right.
     *
     * A subscription with a trial is created directly in `arraysubs-trial`, so
     * its only transition is `new -> arraysubs-trial` and `new` is not a
     * lifecycle status — there is no granting transition to read. Same for a
     * subscription activated straight from creation. Deriving `effect` from the
     * current status for these events is what stops an adapter that keys on
     * `effect` from never granting anything on a normal checkout.
     *
     * @var string[]
     */
    private const ENTITLEMENT_START_EVENTS = [
        'activated',
        'trial_started',
        'trial_converted',
        'renewed',
    ];

    /**
     * Subscription meta holding the number of the latest charge attempt.
     *
     * @var string
     */
    private const ATTEMPT_SEQUENCE_META = '_arraysubs_lifecycle_attempt_seq';

    /**
     * Charge attempt numbers assigned in this request, keyed by subscription ID.
     *
     * @var array<int, int>
     */
    private array $attemptSequences = [];

    /** Scalar snapshots retained until WordPress confirms permanent deletion. */
    private array $deletionSnapshots = [];

    /**
     * Constructor.
     */
    public function __construct()
    {
        $this->registerDetailHooks();
        $this->registerOperationHooks();
        // Priority 30 keeps these behind the shipped listeners on the same
        // actions — Affiliates Manager awards commission on
        // arraysubs_renewal_payment_complete at 20, and must not wait behind a
        // CRM's HTTP call.
        add_action('arraysubs_data_activated', [$this, 'onActivated'], 30, 2);
        add_action('arraysubs_trial_started', [$this, 'onTrialStarted'], 30, 1);
        add_action('arraysubs_trial_converted', [$this, 'onTrialConverted'], 30, 2);
        add_action('arraysubs_renewal_payment_complete', [$this, 'onRenewed'], 30, 2);
        add_action('arraysubs_renewal_payment_failed', [$this, 'onRenewalFailed'], 30, 3);
        add_action('arraysubs_data_expired', [$this, 'onExpired'], 30, 1);
        add_action('arraysubs_plan_switch_completed', [$this, 'onPlanSwitched'], 30, 5);

        // Permanent deletion never produces a status transition, so entitlement
        // would otherwise outlive the subscription.
        add_action('arraysubs_before_delete_subscription', [$this, 'onDeleted'], 10, 2);
        add_action('before_delete_post', [$this, 'onPermanentDeletionStarting'], 1, 2);
        add_action('deleted_post', [$this, 'onPermanentDeletionCompleted'], 30, 2);

        // Catches every remaining entitlement change — cancel, on-hold, pause,
        // resume, reactivate — from one place, because they all move post status.
        add_action('arraysubs_data_status_changed', [$this, 'onStatusChanged'], 30, 3);
        add_action('arraysubs_settings_updated', [$this, 'onPauseAccessSettingsUpdated'], 30, 3);
    }

    /**
     * Whether anything is listening.
     *
     * Building a payload costs several meta reads, and the renewal cron walks
     * subscriptions in batches. A store with no integration enabled should pay
     * one has_action() per event rather than six queries per subscription.
     *
     * @return bool
     */
    private function hasListeners(): bool
    {
        return (bool) has_action(self::EVENT_HOOK);
    }

    // ---------------------------------------------------------------------
    // Native hook adapters
    // ---------------------------------------------------------------------

    /**
     * @param int $subscription_id Subscription ID.
     * @param int $order_id        Activating order ID.
     * @return void
     */
    public function onActivated($subscription_id, $order_id = 0): void
    {
        $this->emit('activated', absint($subscription_id), ['order_id' => absint($order_id)]);
    }

    /**
     * @param int $subscription_id Subscription ID.
     * @return void
     */
    public function onTrialStarted($subscription_id): void
    {
        $this->emit('trial_started', absint($subscription_id));
    }

    /**
     * The hook fires once per trial, so the event identity is the trial
     * itself: a replayed request emits the same event_id instead of a new one.
     *
     * @param int   $subscription_id Subscription ID.
     * @param array $context         'source', 'order_id' and 'paid'.
     * @return void
     */
    public function onTrialConverted($subscription_id, $context = []): void
    {
        $subscription_id = absint($subscription_id);
        $order_id        = is_array($context) ? absint($context['order_id'] ?? 0) : 0;

        $this->emit('trial_converted', $subscription_id, [
            'order_id'      => $order_id,
            'is_renewal'    => $order_id > 0,
            'operation_key' => 'trial_conversion:' . $subscription_id,
        ]);
    }

    /**
     * @param int $subscription_id Subscription ID.
     * @param int $order_id        Renewal order ID.
     * @return void
     */
    public function onRenewed($subscription_id, $order_id = 0): void
    {
        $this->emit('renewed', absint($subscription_id), [
            'order_id'   => absint($order_id),
            'is_renewal' => true,
        ]);
    }

    /**
     * @param int    $subscription_id Subscription ID.
     * @param int    $order_id        Renewal order ID, when one exists.
     * @param string $message         Gateway failure message.
     * @return void
     */
    public function onRenewalFailed($subscription_id, $order_id = 0, $message = ''): void
    {
        $subscription_id = absint($subscription_id);
        $order_id        = absint($order_id);

        $this->emit('renewal_failed', $subscription_id, [
            'order_id'      => $order_id,
            'is_renewal'    => true,
            'error_message' => is_scalar($message) ? (string) $message : '',
            'operation_key' => $this->failureOperationKey($subscription_id, $order_id),
        ]);
        $this->emitGraceEntry($subscription_id, $order_id);
    }

    /**
     * Identify one recorded renewal failure.
     *
     * A renewal order can fail several times (the first charge, each retry,
     * each manual retry), and every failure is its own event. Keying it on the
     * order alone gave all of them one event ID, so a consumer that skips IDs it
     * has seen dropped every failure after the first. ArraySubs stamps
     * `_last_payment_failure` right before it fires the failure action, so the
     * stamp names this failure; the attempt number separates two attempts that
     * failed within the same second.
     *
     * @param int $subscription_id Subscription ID.
     * @param int $order_id        Renewal order ID.
     * @return string
     */
    private function failureOperationKey(int $subscription_id, int $order_id): string
    {
        $failed_at = (string) get_post_meta($subscription_id, '_last_payment_failure', true);
        $sequence  = $this->attemptSequences[$subscription_id] ?? 0;

        if ('' === $failed_at && $sequence <= 0) {
            return 'order:' . $order_id . ':failure:' . wp_generate_uuid4();
        }

        return 'order:' . $order_id . ':failure:' . $failed_at . ($sequence > 0 ? ':attempt-seq:' . $sequence : '');
    }

    /**
     * Number a new charge attempt for a subscription.
     *
     * The retry counter is not an attempt identity: it stays the same when an
     * attempt schedules no further retry, for example a manual retry after a
     * hard decline. Each attempt gets the next sequence number instead, so its
     * events keep distinct IDs. Attempts run under the subscription lock, so
     * the read and increment cannot interleave.
     *
     * @param int $subscription_id Subscription ID.
     * @return int Sequence number, or 0 when nothing listens for events.
     */
    private function nextAttemptSequence(int $subscription_id): int
    {
        if ($subscription_id <= 0 || !$this->hasListeners()) {
            return 0;
        }

        $sequence = absint(get_post_meta($subscription_id, self::ATTEMPT_SEQUENCE_META, true)) + 1;
        update_post_meta($subscription_id, self::ATTEMPT_SEQUENCE_META, $sequence);
        $this->attemptSequences[$subscription_id] = $sequence;

        return $sequence;
    }

    /**
     * Sequence number of the attempt whose result is being reported.
     *
     * @param int $subscription_id Subscription ID.
     * @return int
     */
    private function currentAttemptSequence(int $subscription_id): int
    {
        return $this->attemptSequences[$subscription_id]
            ?? absint(get_post_meta($subscription_id, self::ATTEMPT_SEQUENCE_META, true));
    }

    /**
     * Operation key for an attempt event, or empty to keep the order-based key.
     *
     * @param int    $order_id Renewal order ID.
     * @param int    $sequence Attempt sequence number.
     * @param string $result   Attempt result, for result events.
     * @return string
     */
    private function attemptOperationKey(int $order_id, int $sequence, string $result = ''): string
    {
        if ($sequence <= 0) {
            return '';
        }

        return 'order:' . $order_id . ':attempt-seq:' . $sequence . ('' !== $result ? ':result:' . $result : '');
    }

    /**
     * @param int $subscription_id Subscription ID.
     * @return void
     */
    public function onExpired($subscription_id): void
    {
        $this->emit('expired', absint($subscription_id));
    }

    /**
     * A plan switch swaps the product on a live subscription without any status
     * change, so entitlement adapters would otherwise keep granting the old plan
     * and never grant the new one.
     *
     * @param int    $subscription_id Subscription ID.
     * @param int    $old_product_id  Product before the switch.
     * @param int    $new_product_id  Product after the switch.
     * @param string $switch_type     upgrade|downgrade|crossgrade.
     * @param array  $event_context   Optional signed-order completion context.
     * @return void
     */
    public function onPlanSwitched(
        $subscription_id,
        $old_product_id = 0,
        $new_product_id = 0,
        $switch_type = '',
        $event_context = []
    ): void {
        $event_context = is_array($event_context) ? $event_context : [];
        $subscription_id = absint($subscription_id);
        $contract_key = strtolower((string) ($event_context['contract_key'] ?? ''));
        $is_contract_event = 1 === preg_match('/^[a-f0-9]{64}$/D', $contract_key);
        $marker_key = '_arraysubs_integrations_switch_contract';

        if (
            $is_contract_event
            && hash_equals(
                $contract_key,
                (string) get_post_meta($subscription_id, $marker_key, true)
            )
        ) {
            return;
        }

        $this->emit('plan_switched', absint($subscription_id), [
            'old_product_id' => absint($old_product_id),
            'new_product_id' => absint($new_product_id),
            'switch_type'    => is_scalar($switch_type) ? (string) $switch_type : '',
            'effect'         => SubscriptionEvent::NONE,
            'event_id'       => is_scalar($event_context['event_id'] ?? null)
                ? sanitize_text_field((string) $event_context['event_id'])
                : '',
            'event_time'     => is_scalar($event_context['event_time'] ?? null)
                ? sanitize_text_field((string) $event_context['event_time'])
                : '',
        ]);

        if ($is_contract_event) {
            update_post_meta($subscription_id, $marker_key, $contract_key);
        }
    }

    /**
     * @param int  $subscription_id Subscription ID.
     * @param bool $force_delete    Whether this is a permanent delete.
     * @return void
     */
    public function onDeleted($subscription_id, $force_delete = false): void
    {
        $this->emit('deleted', absint($subscription_id), [
            'effect'       => SubscriptionEvent::REVOKE,
            'force_delete' => (bool) $force_delete,
        ]);
    }

    /**
     * Catch-all for entitlement changes that move post status.
     *
     * @param int    $subscription_id Subscription ID.
     * @param string $new_status      New status.
     * @param string $old_status      Previous status.
     * @return void
     */
    public function onStatusChanged($subscription_id, $new_status = '', $old_status = ''): void
    {
        $new_status = (string) $new_status;
        $old_status = (string) $old_status;

        $effect = SubscriptionEvent::effect($new_status, $old_status);

        // Trash, drafts and same-side moves (trial -> active) carry no entitlement
        // change, and the richer events above already covered the rest.
        if (SubscriptionEvent::NONE === $effect) {
            return;
        }

        $event = SubscriptionEvent::GRANT === $effect ? 'granted' : 'revoked';

        $this->emit($event, absint($subscription_id), [
            'effect' => $effect,
        ], $new_status, $old_status);
    }

    /**
     * Reconcile third-party entitlements for subscriptions already paused when
     * the global pause-access policy crosses the full-access boundary.
     */
    public function onPauseAccessSettingsUpdated(array $settings, array $previous, array $changed_keys): void
    {
        if (!in_array('pause_subscription.access_during_pause', $changed_keys, true)) {
            return;
        }

        $new_mode = (string) ($settings['pause_subscription']['access_during_pause'] ?? 'none');
        $old_mode = (string) ($previous['pause_subscription']['access_during_pause'] ?? 'none');

        if (('full' === $new_mode) === ('full' === $old_mode)) {
            return;
        }

        $effect = 'full' === $new_mode ? SubscriptionEvent::GRANT : SubscriptionEvent::REVOKE;
        $event = SubscriptionEvent::GRANT === $effect ? 'granted' : 'revoked';
        $subscription_ids = get_posts([
            'post_type'      => 'arraysubs_data',
            'post_status'    => 'arraysubs-paused',
            'posts_per_page' => -1,
            'fields'         => 'ids',
            'no_found_rows'  => true,
        ]);

        foreach ($subscription_ids as $subscription_id) {
            $this->emit(
                $event,
                absint($subscription_id),
                [
                    'effect'                    => $effect,
                    'pause_access_mode_changed' => true,
                    'previous_pause_access_mode' => $old_mode,
                    'pause_access_mode'          => $new_mode,
                ],
                'arraysubs-paused',
                'arraysubs-paused'
            );
        }
    }

    // ---------------------------------------------------------------------
    // Emit
    // ---------------------------------------------------------------------

    /**
     * Build the payload and fire the normalised event.
     *
     * @param string               $event           Event name.
     * @param int                  $subscription_id Subscription ID.
     * @param array<string, mixed> $extra           Event-specific fields.
     * @param string               $new_status      New status, when known.
     * @param string               $old_status      Previous status, when known.
     * @return void
     */
    private function emit(
        string $event,
        int $subscription_id,
        array $extra = [],
        string $new_status = '',
        string $old_status = '',
        ?array $saved_context = null
    ): void {
        if ($subscription_id <= 0 || !$this->hasListeners()) {
            return;
        }

        $context = $saved_context ?? SubscriptionEvent::context($subscription_id, $new_status, $old_status);

        if (null === $context) {
            return;
        }

        // One claim here means downstream listeners inherit a de-duplicated
        // stream and must not claim again — a second claim would swallow a
        // legitimate event another consumer had already seen.
        $operation_key = (string) ($extra['operation_key'] ?? '');
        if ($operation_key === '' && !empty($extra['event_id'])) {
            $operation_key = 'event:' . $extra['event_id'];
        }
        if ($operation_key === '' && !empty($extra['order_id'])) {
            $operation_key = 'order:' . $extra['order_id'] . ':attempt:' . ($extra['attempt'] ?? '') . ':result:' . ($extra['result'] ?? '');
        }
        $request_key = (string) ($extra['request_key'] ?? '');
        unset($extra['operation_key'], $extra['request_key']);
        $claim_key = $operation_key !== '' ? $operation_key : $request_key;
        if (!SubscriptionEvent::claim('lifecycle:' . $event . ':' . $claim_key, $subscription_id, $context['status'], $old_status)) {
            return;
        }

        $effect = $context['effect'];

        // No granting transition exists for a subscription created straight into
        // an entitling status, so read entitlement off the status itself.
        if (
            SubscriptionEvent::NONE === $effect
            && in_array($event, self::ENTITLEMENT_START_EVENTS, true)
            && SubscriptionEvent::isEntitling((string) $context['status'])
        ) {
            $effect = SubscriptionEvent::GRANT;
        }

        $payload = array_merge(
            [
                'event'             => $event,
                'subscription_id'   => $subscription_id,
                'status'            => $context['status'],
                'previous_status'   => $context['previous_status'],
                'effect'            => $effect,
                'user_id'           => $context['user_id'],
                'customer_email'    => $context['email'],
                'product_id'        => $context['product_id'],
                'parent_product_id' => $context['parent_product_id'],
                'variation_id'      => $context['variation_id'],
                'parent_order_id'   => $context['parent_order_id'],
                'order_id'          => 0,
                'currency'          => (string) get_post_meta($subscription_id, '_currency', true),
                'recurring_amount'  => (string) get_post_meta($subscription_id, '_recurring_amount', true),
                'next_payment_date' => (string) get_post_meta($subscription_id, '_next_payment_date', true),
                'trial_end_date'    => (string) get_post_meta($subscription_id, '_trial_end_date', true),
                'end_date'          => (string) get_post_meta($subscription_id, '_end_date', true),
                'error_message'     => '',
                'switch_type'       => '',
                'old_product_id'    => 0,
                'new_product_id'    => 0,
                'is_renewal'        => false,
                'force_delete'      => false,
            ],
            $extra
        );

        $payload['source_hook'] = current_filter();
        $payload['persistence_phase'] = current_filter() === 'arraysubs_data_status_changed' ? 'status_transition' : 'domain_hook';
        $payload['actor_id'] = $payload['actor_id'] ?? get_current_user_id();
        $payload['event_time'] = !empty($payload['event_time']) ? $payload['event_time'] : gmdate('Y-m-d\TH:i:s\Z');
        $payload['identity_scope'] = $operation_key !== '' ? 'operation' : 'request';
        if (empty($payload['event_id'])) {
            $payload['event_id'] = $operation_key !== ''
                ? hash('sha256', $event . ':' . $subscription_id . ':' . $operation_key)
                : wp_generate_uuid4();
        }

        // Scalars only. Automation platforms reflect whatever they receive into
        // their own log tables and can forward it to external destinations, so a
        // WC_Order or WP_Post here is both a data leak and a recursion hazard.
        $payload = array_filter($payload, static fn($value): bool => is_scalar($value) || null === $value);

        /**
         * Fires once per normalised subscription lifecycle event.
         *
         * @param string $event   Event name.
         * @param array  $payload Flat, scalar-only event payload.
         */
        do_action(self::EVENT_HOOK, $event, $payload);
    }
}
