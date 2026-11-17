<?php

namespace ArraySubs\Features\Integrations\Services\Traits;

use ArraySubs\Features\Integrations\Support\SubscriptionEvent;

defined('ABSPATH') || exit;

/** Native lifecycle adapters for the existing scalar integration bus. */
trait LifecycleDetailsTrait
{
    private function registerDetailHooks(): void
    {
        add_action('arraysubs_renewal_invoice_created', [$this, 'onInvoiceCreated'], 30, 2);
        add_action('arraysubs_grace_recovered', [$this, 'onGraceRecovered'], 30, 2);
        add_action('arraysubs_renewal_payment_attempt', [$this, 'onPaymentAttempt'], 30, 3);
        add_action('arraysubs_renewal_payment_attempt_result', [$this, 'onPaymentAttemptResult'], 30, 4);
        add_action('arraysubs_payment_retry_scheduled', [$this, 'onRetryScheduled'], 30, 4);
        add_action('arraysubs_payment_retry_exhausted', [$this, 'onRetryExhausted'], 30, 2);
        add_action('arraysubs_data_status_changed', [$this, 'onDetailedStatusChanged'], 31, 3);
        add_action('arraysubs_data_waiting_cancellation', [$this, 'onCancellationScheduled'], 30, 2);
        add_action('arraysubs_data_cancellation_undone', [$this, 'onCancellationUndone'], 30);
        add_action('arraysubs_data_cancelled', [$this, 'onCancellationCompleted'], 30, 3);
        add_action('arraysubs_data_cancelled_overdue', [$this, 'onGraceEnded'], 30, 2);
        add_action('arraysubs_subscription_paused', [$this, 'onPaused'], 30, 4);
        add_action('arraysubs_subscription_resumed', [$this, 'onResumed'], 30, 4);
        add_action('arraysubs_pending_switch_set', [$this, 'onPendingSwitchSet'], 30, 3);
        add_action('arraysubs_pending_switch_cleared', [$this, 'onPendingSwitchCleared'], 30, 3);
        add_action('arraysubs_pending_switch_applied', [$this, 'onPendingSwitchApplied'], 30, 3);
        add_action('arraysubs_auto_downgrade_completed', [$this, 'onAutoDowngraded'], 30, 3);
        add_action('arraysubs_trial_terms_updated', [$this, 'onTrialTermsUpdated'], 30, 3);
        add_action('arraysubs_grace_terms_updated', [$this, 'onGraceTermsUpdated'], 30, 3);
        add_action('arraysubs_settings_updated', [$this, 'onGraceSiteSettingsUpdated'], 31, 3);
        add_action('arraysubs_subscription_terms_updated', [$this, 'onSubscriptionTermsUpdated'], 30, 3);
        add_action('arraysubs_data_updated', [$this, 'onLowLevelSubscriptionUpdated'], 30, 2);
    }

    public function onInvoiceCreated($id, $order_id): void
    {
        $this->emit('renewal_invoice_created', absint($id), ['order_id' => absint($order_id), 'is_renewal' => true]);
    }

    public function onPaymentAttempt(\WP_Post $subscription, \WC_Order $order, int $attempt): void
    {
        $sequence = $this->nextAttemptSequence($subscription->ID);
        $this->emit($attempt > 0 ? 'retry_attempted' : 'renewal_payment_attempted', $subscription->ID, ['order_id' => $order->get_id(), 'attempt' => $attempt, 'is_renewal' => true, 'operation_key' => $this->attemptOperationKey($order->get_id(), $sequence)]);
    }

    public function onPaymentAttemptResult(\WP_Post $subscription, \WC_Order $order, int $attempt, string $result): void
    {
        $event = $result === 'paid' ? 'retry_succeeded' : (in_array($result, ['pending', 'manual_required', 'requires_action'], true) ? 'retry_pending' : 'retry_failed');
        $sequence = $this->currentAttemptSequence($subscription->ID);
        $this->emit($attempt > 0 ? $event : 'renewal_payment_result', $subscription->ID, ['order_id' => $order->get_id(), 'attempt' => $attempt, 'result' => $result, 'is_renewal' => true, 'operation_key' => $this->attemptOperationKey($order->get_id(), $sequence, $result)]);
        if ($result !== 'paid') {
            $this->emitGraceEntry($subscription->ID, $order->get_id());
        }
    }

    public function onRetryScheduled(\WP_Post $subscription, int $attempt, int $at, int $action_id): void
    {
        $this->emit('retry_scheduled', $subscription->ID, ['attempt' => $attempt, 'scheduled_at' => $at, 'action_id' => $action_id, 'operation_key' => 'action:' . $action_id, 'is_renewal' => true]);
    }

    public function onRetryExhausted(\WP_Post $subscription, int $attempt): void
    {
        $order_id = absint(get_post_meta($subscription->ID, '_pending_renewal_order_id', true));
        $this->emit('retry_exhausted', $subscription->ID, ['order_id' => $order_id, 'attempt' => $attempt, 'is_renewal' => true]);
    }

    public function onDetailedStatusChanged($id, string $new, string $old): void
    {
        if ($new === $old || in_array($new, SubscriptionEvent::NON_LIFECYCLE_STATUSES, true)) {
            return;
        }
        $id = absint($id);
        $this->emit('status_changed', $id, ['effect' => SubscriptionEvent::NONE], $new, $old);
        if ($old === 'arraysubs-trial') {
            $this->emit('trial_ended', $id, ['result' => $new, 'effect' => SubscriptionEvent::NONE], $new, $old);
        }
        if ($new === 'arraysubs-on-hold') {
            $this->emit('on_hold', $id, ['effect' => SubscriptionEvent::NONE], $new, $old);
        }
    }

    public function onCancellationScheduled($id, string $reason = ''): void
    {
        $at = (string) get_post_meta($id, '_cancellation_scheduled_date', true);
        // Scheduling again after an undo in the same period keeps the date, so
        // the per-scheduling ID keeps the two operations apart.
        $scheduling = (string) get_post_meta($id, '_cancellation_scheduling_id', true);
        $this->emit('cancellation_scheduled', absint($id), ['scheduled_date' => $at, 'reason' => sanitize_text_field($reason), 'operation_key' => 'cancel:' . $at . ':' . $scheduling]);
    }

    public function onCancellationUndone($id): void
    {
        $this->emit('cancellation_undone', absint($id));
    }

    public function onCancellationCompleted($id, $subscription = null, string $mode = ''): void
    {
        $this->emit('cancelled', absint($id), ['cancellation_mode' => $mode]);
    }

    public function onGraceEnded($id, $order_id = 0): void
    {
        // The pending-order pointer is already cleared when this fires, so the
        // overdue invoice comes from the hook.
        $order_id = absint($order_id) ?: absint(get_post_meta($id, '_pending_renewal_order_id', true));
        $this->emit('grace_ended', absint($id), ['order_id' => $order_id, 'reason' => 'overdue']);
        $this->emit('cancelled', absint($id), ['cancellation_mode' => 'overdue']);
    }

    public function onPaused($id, int $days, int $actor_id, string $reason = ''): void
    {
        $this->emit('paused', absint($id), ['duration_days' => $days, 'actor_id' => $actor_id, 'reason' => sanitize_text_field($reason)]);
    }

    public function onResumed($id, int $actor_id = 0, bool $automatic = false, array $context = []): void
    {
        $this->emit('resumed', absint($id), ['actor_id' => $actor_id, 'automatic' => $automatic]);
    }

    public function onPendingSwitchSet($id, array $payload, ?array $previous = null): void
    {
        $this->emit($previous ? 'pending_switch_replaced' : 'pending_switch_set', absint($id), $this->pendingEventFields($payload));
    }

    public function onPendingSwitchCleared($id, ?array $previous = null, string $reason = 'cleared'): void
    {
        $event = in_array($reason, ['cancelled', 'cancellation'], true) ? 'pending_switch_cancelled' : 'pending_switch_cleared';
        $this->emit($event, absint($id), ['reason' => $reason] + $this->pendingEventFields($previous ?? []));
    }

    public function onPendingSwitchApplied($id, array $payload, int $order_id): void
    {
        $this->emit('pending_switch_applied', absint($id), ['order_id' => $order_id] + $this->pendingEventFields($payload));
    }

    private function pendingEventFields(array $payload): array
    {
        return ['new_product_id' => absint($payload['target_variation_id'] ?? 0) ?: absint($payload['target_product_id'] ?? 0), 'switch_type' => sanitize_key($payload['switch_type'] ?? ''), 'operation_key' => hash('sha256', wp_json_encode($payload))];
    }

    public function onAutoDowngraded($id, $old_product, $new_product): void
    {
        $this->emit('auto_downgraded', absint($id), ['old_product_id' => absint($old_product), 'new_product_id' => absint($new_product)]);
    }

    public function onTrialTermsUpdated(\WP_Post $subscription, array $previous, array $current): void
    {
        $this->emit('trial_changed', $subscription->ID, ['previous_trial_end_at' => $previous['ends_at'] ?? null, 'trial_end_at' => $current['ends_at'] ?? null, 'previous_trial_length' => $previous['length'] ?? null, 'trial_length' => $current['length'] ?? null, 'previous_trial_period' => $previous['period'] ?? null, 'trial_period' => $current['period'] ?? null]);
    }

    public function onGraceTermsUpdated(\WP_Post $subscription, array $previous, array $current): void
    {
        $this->emit('grace_changed', $subscription->ID, ['previous_grace_days_before_on_hold' => $previous['before_on_hold'] ?? null, 'grace_days_before_on_hold' => $current['before_on_hold'] ?? null, 'previous_grace_days_before_cancel' => $previous['before_cancel'] ?? null, 'grace_days_before_cancel' => $current['before_cancel'] ?? null]);
    }

    /** Bridge completed editor/API mutations, preserving only public scalar terms. */
    public function onSubscriptionTermsUpdated(\WP_Post $subscription, array $previous, array $current): void
    {
        $previous = $this->normalizeUpdatedTerms($previous);
        $current = $this->normalizeUpdatedTerms($current);
        $changed = array_filter(array_keys($current), static fn($key) => !array_key_exists($key, $previous) || $previous[$key] !== $current[$key]);
        $this->emitUpdatedTerms($subscription, $previous, $current, array_values($changed), true);
    }

    /** The low-level helper has no previous snapshot; report that limit explicitly. */
    public function onLowLevelSubscriptionUpdated(int $id, array $args): void
    {
        $subscription = $id > 0 ? arraysubs_get_subscription($id) : null;
        if (!$subscription) {
            return;
        }
        $terms = [];
        foreach ($args as $key => $value) {
            if (is_string($key) && $key !== '_status') {
                $terms[ltrim($key, '_')] = $value;
            }
        }
        $keys = array_keys($this->normalizeUpdatedTerms($terms));
        $current = [];
        foreach ($keys as $key) {
            $current[$key] = $key === 'status' ? $subscription->post_status : get_post_meta($id, '_' . $key, true);
        }
        $this->emitUpdatedTerms($subscription, [], $this->normalizeUpdatedTerms($current), $keys, false);
    }

    private function emitUpdatedTerms(\WP_Post $subscription, array $previous, array $current, array $changed, bool $previous_available): void
    {
        if (!$changed) {
            return;
        }
        sort($changed, SORT_STRING);
        $extra = ['previous_state_available' => $previous_available, 'changed_fields' => implode(',', $changed), 'effect' => SubscriptionEvent::NONE];
        foreach ($changed as $key) {
            $extra['previous_' . $key] = $previous[$key] ?? null;
            $extra['current_' . $key] = $current[$key] ?? null;
        }
        // This signature only deduplicates this request; it is not a durable operation ID.
        $extra['request_key'] = hash('sha256', wp_json_encode($extra));
        $this->emit('updated', $subscription->ID, $extra, $subscription->post_status, $previous['status'] ?? '');
    }

    /** Normalize an allowlist, never serializing arbitrary metadata or contact fields. */
    private function normalizeUpdatedTerms(array $terms): array
    {
        $types = [
            'customer_id' => 'int', 'product_id' => 'int', 'variation_id' => 'int',
            'status' => 'key', 'quantity' => 'int', 'billing_period' => 'key',
            'billing_interval' => 'int', 'subscription_length' => 'int',
            'subscription_price' => 'amount', 'recurring_amount' => 'amount', 'signup_fee' => 'amount',
            'currency' => 'currency', 'trial_length' => 'int', 'trial_period' => 'key',
            'enable_different_renewal_price' => 'bool', 'different_renewal_price' => 'amount',
            'different_renewal_price_after' => 'int', 'next_payment_date' => 'text',
            'start_date' => 'text', 'end_date' => 'text',
        ];
        $normalized = [];
        foreach ($types as $key => $type) {
            if (!array_key_exists($key, $terms) || !is_scalar($terms[$key])) {
                continue;
            }
            $value = $terms[$key];
            if (in_array($type, ['int', 'amount'], true)) {
                if (!is_numeric($value) || !is_finite((float) $value)) {
                    continue;
                }
                $value = $type === 'int' ? (int) $value : (float) $value;
            } elseif ($type === 'bool') {
                $value = in_array($value, [true, 1, '1', 'yes'], true);
            } else {
                $value = $type === 'key' ? sanitize_key((string) $value) : ($type === 'currency' ? strtoupper(sanitize_key((string) $value)) : sanitize_text_field((string) $value));
            }
            $normalized[$key] = $value;
        }
        return $normalized;
    }

    /** Site policy changes affect only subscribers inheriting that threshold. */
    public function onGraceSiteSettingsUpdated(array $settings, array $previous, array $changed_keys): void
    {
        if (!array_intersect($changed_keys, ['renewals.grace_days_before_on_hold', 'renewals.grace_days_before_cancel'])) {
            return;
        }
        $defaults = arraysubs_get_default_settings()['renewals'];
        for ($page = 1; ; ++$page) {
            $subscriptions = get_posts(['post_type' => 'arraysubs_data', 'post_status' => ['arraysubs-active', 'arraysubs-trial', 'arraysubs-on-hold'], 'posts_per_page' => 100, 'paged' => $page, 'orderby' => 'ID', 'order' => 'ASC']);
            foreach ($subscriptions as $subscription) {
                $old = [];
                $new = [];
                foreach (['before_on_hold', 'before_cancel'] as $key) {
                    $override = get_post_meta($subscription->ID, '_grace_days_' . $key, true);
                    $old[$key] = $override !== '' && is_numeric($override) ? max(0, (int) $override) : max(0, (int) ($previous['renewals']['grace_days_' . $key] ?? $defaults['grace_days_' . $key]));
                    $new[$key] = $override !== '' && is_numeric($override) ? max(0, (int) $override) : max(0, (int) ($settings['renewals']['grace_days_' . $key] ?? $defaults['grace_days_' . $key]));
                }
                if ($old !== $new) {
                    $this->onGraceTermsUpdated($subscription, $old, $new);
                }
            }
            if (count($subscriptions) < 100) {
                break;
            }
        }
    }

    private function emitGraceEntry(int $id, int $order_id): void
    {
        $due = strtotime((string) get_post_meta($id, '_next_payment_date', true) . ' UTC');
        if ($due && $due <= time() && in_array(get_post_status($id), ['arraysubs-active', 'arraysubs-trial'], true)) {
            $this->emit('grace_entered', $id, ['order_id' => $order_id]);
        }
    }

    public function onGraceRecovered(\WP_Post $subscription, \WC_Order $order): void
    {
        $this->emit('grace_recovered', $subscription->ID, ['order_id' => $order->get_id(), 'is_renewal' => true]);
    }
}
