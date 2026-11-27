<?php

/**
 * Payment Hooks Gateway Sync Trait
 *
 * Split from Hooks.php — verbatim method moves only, no logic changes.
 *
 * @package ArraySubs\Features\AutomaticPayments\Services\Traits
 */

namespace ArraySubs\Features\AutomaticPayments\Services\Traits;

defined('ABSPATH') || exit;

use ArraySubs\Supports\ActionScheduler;
use ArraySubs\Supports\GatewayMetaStore;
use ArraySubs\Features\AutomaticPayments\Services\GatewayResolver;
use ArraySubs\Features\AutomaticPayments\Services\PaymentLoggingService;

trait PaymentHooksGatewaySyncTrait
{
    /**
     * Reconcile a subscription's local state with the gateway's authoritative
     * state. Triggered by the admin "Sync from Gateway" action.
     *
     * Reads via the gateway's `syncFromGateway()` method and applies safe
     * corrections to local meta. Reports the diff so the admin sees what
     * changed.
     *
     * @param array $result          Default result from the free plugin.
     * @param int   $subscription_id Subscription ID.
     * @return array
     */
    public function filterGatewaySyncSubscription(array $result, int $subscription_id): array
    {
        if (! ActionScheduler::acquireLock(
            ActionScheduler::HOOK_SUBSCRIPTION_MUTATION,
            [$subscription_id]
        )) {
            return [
                'success' => false,
                'changes' => [],
                'message' => __('Subscription state is changing. Try gateway sync again.', 'arraysubs'),
                'gateway' => '',
                'status'  => 409,
            ];
        }

        try {
            $snapshot = $this->captureGatewaySyncSnapshot($subscription_id);

            if (is_wp_error($snapshot)) {
                return [
                    'success' => false,
                    'changes' => [],
                    'message' => __('Subscription state could not be read safely. Try gateway sync again.', 'arraysubs'),
                    'gateway' => '',
                    'status'  => $this->gatewayMetaErrorStatus($snapshot),
                ];
            }

            if (! $this->gatewaySyncLifecycleMatches($subscription_id, $snapshot)) {
                return [
                    'success' => false,
                    'changes' => [],
                    'message' => __('Subscription state does not allow gateway sync.', 'arraysubs'),
                    'gateway' => '',
                    'status'  => 409,
                ];
            }

            return $this->filterGatewaySyncSubscriptionUnderLock(
                $result,
                $subscription_id,
                $snapshot
            );
        } finally {
            ActionScheduler::releaseLock(
                ActionScheduler::HOOK_SUBSCRIPTION_MUTATION,
                [$subscription_id]
            );
        }
    }

    /**
     * Reconcile one subscription while its lifecycle mutex is held.
     *
     * @param array  $result          Default result from core.
     * @param int    $subscription_id Subscription ID.
     * @param array  $snapshot        Exact pre-I/O lifecycle snapshot.
     * @return array
     */
    private function filterGatewaySyncSubscriptionUnderLock(
        array $result,
        int $subscription_id,
        array $snapshot
    ): array
    {
        if (GatewayMetaStore::isDetached($subscription_id)) {
            return [
                'success' => false,
                'changes' => [],
                'message' => __('Automatic payment context is detached. Gateway sync cannot restore it.', 'arraysubs'),
                'gateway' => '',
                'status'  => 409,
            ];
        }

        $gateway = GatewayResolver::resolveForSubscription($subscription_id);

        if (! $gateway) {
            return $result;
        }

        $capabilities = $gateway->getSubscriptionCapabilities();
        if (empty($capabilities['supports_sync'])) {
            return [
                'success'  => false,
                'changes'  => [],
                'message'  => __('This gateway does not support subscription sync.', 'arraysubs'),
                'gateway'  => $gateway->getGatewaySlug(),
            ];
        }

        $gateway_slug = $gateway->getGatewaySlug();
        $state        = $gateway->syncFromGateway($subscription_id);

        if (empty($state['success'])) {
            return [
                'success'  => false,
                'changes'  => [],
                'message'  => $state['message'] ?? __('Gateway sync failed.', 'arraysubs'),
                'gateway'  => $gateway_slug,
            ];
        }

        // Remote I/O is an untrusted scheduling point. Lifecycle state, the
        // due-date row, and all three renewal legs must still be the exact
        // generation captured before the call. Managed gateway metadata is
        // checked atomically by compareAndMutate() immediately before commit.
        if (! $this->gatewaySyncLifecycleMatches($subscription_id, $snapshot)) {
            return [
                'success' => false,
                'changes' => [],
                'message' => __('Subscription or payment context changed during gateway sync.', 'arraysubs'),
                'gateway' => $gateway_slug,
                'status'  => 409,
            ];
        }

        $changes = [];

        // Reconcile gateway status (active/paused/inactive).
        //
        // A gateway that has no remote subscription object has no opinion about
        // lifecycle state and says so with `gateway_status_authoritative: false`.
        // Honouring that explicitly — as well as an empty status — means a future
        // change that reintroduces a fabricated status still cannot overwrite
        // real local state with it.
        $gateway_meta_updates = [];
        $status_authoritative = ! array_key_exists('gateway_status_authoritative', $state)
            || ! empty($state['gateway_status_authoritative']);
        $remote_status = $status_authoritative ? (string) ($state['gateway_status'] ?? '') : '';
        if ('' !== $remote_status) {
            $local_status = $this->gatewayContextValue($snapshot['gateway'], '_gateway_status');
            if ($remote_status !== $local_status) {
                $gateway_meta_updates['_gateway_status'] = $remote_status;
                $changes[] = sprintf('gateway_status: %s → %s', $local_status ?: '(empty)', $remote_status);
            }
        }

        // Reconcile next payment date when the gateway reports one — and only when
        // the gateway is the one that decides it.
        $date_authoritative = ! array_key_exists('next_payment_date_authoritative', $state)
            || ! empty($state['next_payment_date_authoritative']);
        $remote_next = $date_authoritative ? (string) ($state['next_payment_date'] ?? '') : '';
        $remote_next_ts = 0;
        if ('' !== $remote_next) {
            $remote_next_ts = (int) strtotime($remote_next . ' UTC');
            if ($remote_next_ts <= time()) {
                return [
                    'success' => false,
                    'changes' => [],
                    'message' => __('Gateway returned an invalid next payment date.', 'arraysubs'),
                    'gateway' => $gateway_slug,
                    'status'  => 502,
                ];
            }
            $local_next = $this->postMetaSnapshotValue($snapshot['next_payment']);
            if ($remote_next !== $local_next) {
                $changes[] = sprintf('next_payment_date: %s → %s', $local_next ?: '(empty)', $remote_next);
            }
        }

        // Reconcile payment method display fields.
        $pm = $state['payment_method'] ?? [];
        if (is_array($pm) && ! empty($pm)) {
            $pm_keys = [
                '_payment_method_brand'        => $pm['brand'] ?? '',
                '_payment_method_last4'        => $pm['last4'] ?? '',
                '_payment_method_expiry_month' => $pm['expiry_month'] ?? '',
                '_payment_method_expiry_year'  => $pm['expiry_year'] ?? '',
            ];
            foreach ($pm_keys as $meta_key => $remote_value) {
                $remote_value = (string) $remote_value;
                if ('' === $remote_value) {
                    continue;
                }
                $local_value = $this->gatewayContextValue($snapshot['gateway'], $meta_key);
                if ($remote_value !== $local_value) {
                    $gateway_meta_updates[$meta_key] = $remote_value;
                    $changes[] = sprintf('%s: %s → %s', $meta_key, $local_value ?: '(empty)', $remote_value);
                }
            }
        }

        $changes_next_payment = '' !== $remote_next
            && $remote_next !== $this->postMetaSnapshotValue($snapshot['next_payment']);

        if (
            $changes_next_payment
            && (
                ! class_exists(\ArraySubs\Features\RecurringBilling\Services\RenewalScheduler::class)
                || ! class_exists(\ArraySubs\Features\Emails\Services\EmailManager::class)
                || ! ActionScheduler::isAvailable()
            )
        ) {
            return [
                'success' => false,
                'changes' => [],
                'message' => __('Renewal scheduling is unavailable. No gateway changes were applied.', 'arraysubs'),
                'gateway' => $gateway_slug,
                'status'  => 503,
            ];
        }

        // Compare and commit under the metadata advisory lock. The returned
        // full context is the only generation a later rollback may replace.
        $committed_gateway = GatewayMetaStore::compareAndMutate(
            $subscription_id,
            $snapshot['gateway'],
            $gateway_meta_updates
        );

        if (is_wp_error($committed_gateway)) {
            return [
                'success' => false,
                'changes' => [],
                'message' => in_array(
                    $committed_gateway->get_error_code(),
                    ['arraysubs_gateway_meta_context_changed', 'arraysubs_gateway_meta_detached'],
                    true
                )
                    ? __('Subscription or payment context changed during gateway sync. No changes were applied.', 'arraysubs')
                    : __('Gateway data was retrieved, but its metadata could not be saved locally.', 'arraysubs'),
                'gateway' => $gateway_slug,
                'status'  => $this->gatewayMetaErrorStatus($committed_gateway),
            ];
        }

        if ($changes_next_payment) {
            $committed_next = $this->compareAndReplacePostMeta(
                $subscription_id,
                '_next_payment_date',
                $snapshot['next_payment'],
                $remote_next
            );

            if (is_wp_error($committed_next)) {
                $current_next     = $this->capturePostMetaSnapshot($subscription_id, '_next_payment_date');
                $current_schedule = $this->captureRenewalSchedule($subscription_id);
                $rolled_back      = $this->rollbackGatewaySyncCommit(
                    $subscription_id,
                    $snapshot['gateway'],
                    $committed_gateway,
                    array_keys($gateway_meta_updates),
                    $snapshot['next_payment'],
                    $current_next,
                    $snapshot['schedule'],
                    $current_schedule
                );

                return $this->gatewaySyncRollbackFailure(
                    $subscription_id,
                    $gateway_slug,
                    __('Gateway schedule could not be stored.', 'arraysubs'),
                    $rolled_back
                );
            }

            $schedule_result = $this->realignRenewalSchedule($subscription_id, $remote_next_ts);

            if (! $schedule_result['success']) {
                $rolled_back = $this->rollbackGatewaySyncCommit(
                    $subscription_id,
                    $snapshot['gateway'],
                    $committed_gateway,
                    array_keys($gateway_meta_updates),
                    $snapshot['next_payment'],
                    $committed_next,
                    $snapshot['schedule'],
                    $schedule_result['snapshot']
                );

                return $this->gatewaySyncRollbackFailure(
                    $subscription_id,
                    $gateway_slug,
                    __('Renewal scheduling failed.', 'arraysubs'),
                    $rolled_back
                );
            }
        }

        // Reconcile recent charges: for any charge that succeeded at the
        // gateway but our matching renewal order is still failed/pending, mark
        // it paid. This is the missed-webhook recovery path.
        $reconciled_orders = [];
        $charges           = $state['recent_charges'] ?? [];
        if (is_array($charges)) {
            foreach ($charges as $charge) {
                if (empty($charge['order_id']) || (string) ($charge['status'] ?? '') !== 'succeeded') {
                    continue;
                }
                $order = wc_get_order((int) $charge['order_id']);
                if (! $order instanceof \WC_Order) {
                    continue;
                }
                if ($order->is_paid()) {
                    continue;
                }
                $tx = (string) ($charge['transaction_id'] ?? '');
                $completion = $this->completeSyncedRenewalCharge(
                    $gateway_slug,
                    $subscription_id,
                    $order,
                    $charge
                );

                if (empty($completion['success'])) {
                    continue;
                }

                $order->add_order_note(sprintf(
                    /* translators: 1: gateway slug, 2: transaction id */
                    __('Reconciled from %1$s gateway sync — charge %2$s succeeded but local order was not paid (likely missed webhook).', 'arraysubs'),
                    $gateway_slug,
                    $tx
                ));
                $reconciled_orders[] = $order->get_id();
            }
        }
        if (! empty($reconciled_orders)) {
            $changes[] = 'reconciled_orders: ' . implode(', ', $reconciled_orders);
        }

        PaymentLoggingService::logPayment(
            $gateway_slug,
            $subscription_id,
            empty($changes)
                ? 'Gateway sync completed: no changes required.'
                : sprintf(
                    1 === count($changes) ? 'Gateway sync applied %d change: %s' : 'Gateway sync applied %d changes: %s',
                    count($changes),
                    implode('; ', $changes)
                )
        );

        return [
            'success' => true,
            'changes' => $changes,
            'message' => empty($changes)
                ? __('Local state already matches gateway. No changes were applied.', 'arraysubs')
                : sprintf(
                    /* translators: %d: number of changes applied */
                    _n('%d change applied from gateway state.', '%d changes applied from gateway state.', count($changes), 'arraysubs'),
                    count($changes)
                ),
            'gateway' => $gateway_slug,
        ];
    }

    /**
     * Capture the complete state an admin gateway sync is allowed to replace.
     *
     * @param int $subscription_id Subscription ID.
     * @return array|\WP_Error
     */
    private function captureGatewaySyncSnapshot(int $subscription_id)
    {
        $gateway_context = GatewayMetaStore::captureContext($subscription_id);

        if (is_wp_error($gateway_context)) {
            return $gateway_context;
        }

        return [
            'gateway'              => $gateway_context,
            'post_status'          => (string) get_post_status($subscription_id),
            'waiting_cancellation' => $this->capturePostMetaSnapshot($subscription_id, '_waiting_cancellation'),
            'next_payment'         => $this->capturePostMetaSnapshot($subscription_id, '_next_payment_date'),
            'schedule'             => $this->captureRenewalSchedule($subscription_id),
        ];
    }

    /**
     * Verify lifecycle/date/scheduler state after remote I/O.
     *
     * Gateway metadata is intentionally excluded here because the subsequent
     * compareAndMutate() checks it under the authoritative metadata lock.
     *
     * @param int   $subscription_id Subscription ID.
     * @param array $snapshot        Expected lifecycle snapshot.
     * @return bool
     */
    private function gatewaySyncLifecycleMatches(int $subscription_id, array $snapshot): bool
    {
        $post_status = (string) get_post_status($subscription_id);

        return in_array(
            $post_status,
            [
                'arraysubs-pending',
                'arraysubs-active',
                'arraysubs-trial',
                'arraysubs-on-hold',
                'arraysubs-paused',
            ],
            true
        )
            && $post_status === ($snapshot['post_status'] ?? '')
            && $this->capturePostMetaSnapshot($subscription_id, '_waiting_cancellation') === ($snapshot['waiting_cancellation'] ?? [])
            && '1' !== $this->postMetaSnapshotValue($snapshot['waiting_cancellation'] ?? [])
            && $this->capturePostMetaSnapshot($subscription_id, '_next_payment_date') === ($snapshot['next_payment'] ?? [])
            && $this->captureRenewalSchedule($subscription_id) === ($snapshot['schedule'] ?? []);
    }

    /**
     * Capture an exact scalar postmeta generation.
     *
     * @param int    $subscription_id Subscription ID.
     * @param string $meta_key        Meta key.
     * @return array{rows: int, values: string[]}
     */
    private function capturePostMetaSnapshot(int $subscription_id, string $meta_key): array
    {
        wp_cache_delete($subscription_id, 'post_meta');
        $values = array_map(
            static fn($value): string => (string) $value,
            (array) get_post_meta($subscription_id, $meta_key, false)
        );

        return [
            'rows'   => count($values),
            'values' => array_values($values),
        ];
    }

    /**
     * Read the effective scalar value from an exact postmeta snapshot.
     *
     * @param array $snapshot Postmeta snapshot.
     * @return string
     */
    private function postMetaSnapshotValue(array $snapshot): string
    {
        return (string) ($snapshot['values'][0] ?? '');
    }

    /**
     * Read one value from a full managed gateway context.
     *
     * @param array  $context Full gateway context.
     * @param string $meta_key Managed key.
     * @return string
     */
    private function gatewayContextValue(array $context, string $meta_key): string
    {
        return (string) ($context[$meta_key]['value'] ?? '');
    }

    /**
     * Replace one ordinary scalar meta value only when its complete row
     * generation is unchanged, then return the verified committed snapshot.
     *
     * @param int    $subscription_id Subscription ID.
     * @param string $meta_key        Meta key.
     * @param array  $expected        Expected row snapshot.
     * @param string $value           New value.
     * @return array|\WP_Error
     */
    private function compareAndReplacePostMeta(
        int $subscription_id,
        string $meta_key,
        array $expected,
        string $value
    ) {
        if ($this->capturePostMetaSnapshot($subscription_id, $meta_key) !== $expected) {
            return new \WP_Error(
                'arraysubs_gateway_sync_context_changed',
                __('Subscription scheduling data changed before it could be saved.', 'arraysubs'),
                ['status' => 409]
            );
        }

        $row_count = absint($expected['rows'] ?? 0);
        if ($row_count > 1) {
            return new \WP_Error(
                'arraysubs_gateway_sync_duplicate_date',
                __('Subscription scheduling data contains duplicate values.', 'arraysubs'),
                ['status' => 500]
            );
        }

        if (0 === $row_count) {
            add_post_meta($subscription_id, $meta_key, wp_slash($value), true);
        } else {
            update_post_meta(
                $subscription_id,
                $meta_key,
                wp_slash($value),
                $this->postMetaSnapshotValue($expected)
            );
        }

        $committed = $this->capturePostMetaSnapshot($subscription_id, $meta_key);
        $target    = [
            'rows'   => 1,
            'values' => [$value],
        ];

        if ($committed !== $target) {
            return new \WP_Error(
                'arraysubs_gateway_sync_date_write_failed',
                __('Subscription scheduling data could not be verified after saving.', 'arraysubs'),
                ['status' => 500]
            );
        }

        return $committed;
    }

    /**
     * Capture the exact pending renewal, invoice, and reminder legs.
     *
     * @param int $subscription_id Subscription ID.
     * @return array
     */
    private function captureRenewalSchedule(int $subscription_id): array
    {
        $days_before = (int) arraysubs_get_setting('emails.renewal_upcoming.days_before', 3);

        return [
            'process' => (int) (ActionScheduler::getNextScheduledTime(
                ActionScheduler::HOOK_PROCESS_RENEWAL,
                [$subscription_id],
                ActionScheduler::GROUP_RENEWALS
            ) ?: 0),
            'invoice' => (int) (ActionScheduler::getNextScheduledTime(
                ActionScheduler::HOOK_GENERATE_RENEWAL_INVOICE,
                [$subscription_id],
                ActionScheduler::GROUP_BILLING
            ) ?: 0),
            'reminder' => (int) (ActionScheduler::getNextScheduledTime(
                ActionScheduler::HOOK_SEND_RENEWAL_REMINDER,
                [$subscription_id, $days_before],
                ActionScheduler::GROUP_EMAILS
            ) ?: 0),
            'reminder_days' => $days_before,
        ];
    }

    /**
     * Realign all renewal legs to one authoritative due date.
     *
     * @param int $subscription_id Subscription ID.
     * @param int $renewal_timestamp UTC renewal timestamp.
     * @return array{success: bool, snapshot: array}
     */
    private function realignRenewalSchedule(int $subscription_id, int $renewal_timestamp): array
    {
        \ArraySubs\Features\RecurringBilling\Services\RenewalScheduler::unschedule($subscription_id);
        $scheduled = \ArraySubs\Features\RecurringBilling\Services\RenewalScheduler::schedule(
            $subscription_id,
            $renewal_timestamp
        );
        \ArraySubs\Features\Emails\Services\EmailManager::scheduleRenewalReminder($subscription_id);

        $snapshot         = $this->captureRenewalSchedule($subscription_id);
        $expected_process = $renewal_timestamp + arraysubs_get_renewal_spread_offset($subscription_id);
        $invoice_required = $expected_process > time();
        $reminder_time    = 0;

        if ($snapshot['reminder_days'] > 0) {
            $reminder_time = (int) strtotime(
                '-' . $snapshot['reminder_days'] . ' days',
                $renewal_timestamp
            ) + arraysubs_get_renewal_spread_offset($subscription_id);
        }

        $reminder_matches = $reminder_time > time()
            ? $snapshot['reminder'] === $reminder_time
            : 0 === $snapshot['reminder'];

        return [
            'success'  => false !== $scheduled
                && $snapshot['process'] === $expected_process
                && (! $invoice_required || $snapshot['invoice'] > 0)
                && $reminder_matches,
            'snapshot' => $snapshot,
        ];
    }

    /**
     * Restore one exact pre-sync generation without overwriting a newer
     * webhook or detach winner.
     *
     * @param int   $subscription_id Subscription ID.
     * @param array $original_gateway Pre-sync full gateway context.
     * @param array $committed_gateway Exact gateway context committed by sync.
     * @param array $owned_gateway_keys Managed keys written by this sync.
     * @param array $original_next Pre-sync date snapshot.
     * @param array $committed_next Exact date snapshot currently owned by sync.
     * @param array $original_schedule Pre-sync renewal legs.
     * @param array $committed_schedule Exact renewal legs currently owned by sync.
     * @return bool
     */
    private function rollbackGatewaySyncCommit(
        int $subscription_id,
        array $original_gateway,
        array $committed_gateway,
        array $owned_gateway_keys,
        array $original_next,
        array $committed_next,
        array $original_schedule,
        array $committed_schedule
    ): bool {
        if (
            $this->capturePostMetaSnapshot($subscription_id, '_next_payment_date') !== $committed_next
            || $this->captureRenewalSchedule($subscription_id) !== $committed_schedule
        ) {
            return false;
        }

        $current_gateway = GatewayMetaStore::captureContext($subscription_id);

        if (is_wp_error($current_gateway)) {
            return false;
        }

        // A newer writer may safely change keys this sync did not own. Adopt
        // that generation as the CAS expectation and roll back only our keys.
        // If a newer writer changed an owned key (especially the detach
        // tombstone), it wins and rollback must not touch gateway metadata.
        foreach ($owned_gateway_keys as $key) {
            if (
                GatewayMetaStore::isManagedKey((string) $key)
                && ($current_gateway[$key] ?? null) !== ($committed_gateway[$key] ?? null)
            ) {
                return false;
            }
        }

        $set            = [];
        $delete         = [];
        $target_gateway = $current_gateway;

        foreach ($owned_gateway_keys as $key) {
            if (
                ! GatewayMetaStore::isManagedKey((string) $key)
                || ! isset($original_gateway[$key], $committed_gateway[$key])
                || $original_gateway[$key] === $committed_gateway[$key]
            ) {
                continue;
            }

            if (! empty($original_gateway[$key]['exists'])) {
                $set[$key] = (string) $original_gateway[$key]['value'];
            } else {
                $delete[] = $key;
            }

            $target_gateway[$key] = $original_gateway[$key];
        }

        $gateway_rollback = GatewayMetaStore::compareAndMutate(
            $subscription_id,
            $current_gateway,
            $set,
            $delete
        );

        if (is_wp_error($gateway_rollback)) {
            return false;
        }

        if (! $this->restorePostMetaSnapshot(
            $subscription_id,
            '_next_payment_date',
            $committed_next,
            $original_next
        )) {
            return false;
        }

        if (! $this->restoreRenewalSchedule($subscription_id, $committed_schedule, $original_schedule)) {
            return false;
        }

        return $gateway_rollback === $target_gateway
            && $this->capturePostMetaSnapshot($subscription_id, '_next_payment_date') === $original_next
            && $this->captureRenewalSchedule($subscription_id) === $original_schedule;
    }

    /**
     * Restore an ordinary scalar postmeta snapshot after an exact comparison.
     *
     * @param int    $subscription_id Subscription ID.
     * @param string $meta_key        Meta key.
     * @param array  $expected        Current generation owned by sync.
     * @param array  $target          Pre-sync generation.
     * @return bool
     */
    private function restorePostMetaSnapshot(
        int $subscription_id,
        string $meta_key,
        array $expected,
        array $target
    ): bool {
        if (
            $this->capturePostMetaSnapshot($subscription_id, $meta_key) !== $expected
            || absint($expected['rows'] ?? 0) > 1
            || absint($target['rows'] ?? 0) > 1
        ) {
            return false;
        }

        if (0 === absint($target['rows'] ?? 0)) {
            delete_post_meta(
                $subscription_id,
                $meta_key,
                $this->postMetaSnapshotValue($expected)
            );
        } else {
            update_post_meta(
                $subscription_id,
                $meta_key,
                wp_slash($this->postMetaSnapshotValue($target)),
                $this->postMetaSnapshotValue($expected)
            );
        }

        return $this->capturePostMetaSnapshot($subscription_id, $meta_key) === $target;
    }

    /**
     * Restore the exact pre-sync renewal legs after proving sync still owns
     * the current scheduler generation.
     *
     * @param int   $subscription_id Subscription ID.
     * @param array $expected        Scheduler generation owned by sync.
     * @param array $target          Pre-sync scheduler generation.
     * @return bool
     */
    private function restoreRenewalSchedule(
        int $subscription_id,
        array $expected,
        array $target
    ): bool {
        if ($this->captureRenewalSchedule($subscription_id) !== $expected) {
            return false;
        }

        \ArraySubs\Features\RecurringBilling\Services\RenewalScheduler::unschedule($subscription_id);

        $legs = [
            'process' => [ActionScheduler::HOOK_PROCESS_RENEWAL, [$subscription_id], ActionScheduler::GROUP_RENEWALS],
            'invoice' => [ActionScheduler::HOOK_GENERATE_RENEWAL_INVOICE, [$subscription_id], ActionScheduler::GROUP_BILLING],
            'reminder' => [
                ActionScheduler::HOOK_SEND_RENEWAL_REMINDER,
                [$subscription_id, (int) ($target['reminder_days'] ?? 0)],
                ActionScheduler::GROUP_EMAILS,
            ],
        ];

        foreach ($legs as $name => [$hook, $args, $group]) {
            $timestamp = (int) ($target[$name] ?? 0);

            if ($timestamp <= 0) {
                continue;
            }

            if (false === ActionScheduler::scheduleSingle($hook, $timestamp, $args, $group)) {
                return false;
            }
        }

        return $this->captureRenewalSchedule($subscription_id) === $target;
    }

    /**
     * Build a safe response for a failed local sync commit.
     *
     * @param int    $subscription_id Subscription ID.
     * @param string $gateway_slug    Gateway slug.
     * @param string $reason          Safe translated reason.
     * @param bool   $rolled_back     Whether the exact pre-sync generation was restored.
     * @return array
     */
    private function gatewaySyncRollbackFailure(
        int $subscription_id,
        string $gateway_slug,
        string $reason,
        bool $rolled_back
    ): array {
        if (! $rolled_back) {
            PaymentLoggingService::logPayment(
                $gateway_slug,
                $subscription_id,
                'Gateway sync rollback was rejected because a newer local generation won.',
                'error'
            );
        }

        return [
            'success' => false,
            'changes' => [],
            'message' => $rolled_back
                ? sprintf(
                    /* translators: %s: failure reason */
                    __('%s The gateway sync was rolled back.', 'arraysubs'),
                    $reason
                )
                : __('Subscription state changed during gateway sync. The newer state was preserved; refresh before retrying.', 'arraysubs'),
            'gateway' => $gateway_slug,
            'status'  => $rolled_back ? 503 : 409,
        ];
    }

    /**
     * Map a gateway-meta error to a safe REST status.
     *
     * @param \WP_Error $error Store error.
     * @return int
     */
    private function gatewayMetaErrorStatus(\WP_Error $error): int
    {
        if (in_array(
            $error->get_error_code(),
            ['arraysubs_gateway_meta_context_changed', 'arraysubs_gateway_meta_detached'],
            true
        )) {
            return 409;
        }

        return 'arraysubs_gateway_meta_lock_timeout' === $error->get_error_code() ? 503 : 500;
    }
}
