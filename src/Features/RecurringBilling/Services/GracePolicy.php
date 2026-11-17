<?php

namespace ArraySubs\Features\RecurringBilling\Services;

defined('ABSPATH') || exit;

/** Shared grace thresholds for the overdue worker and read-only snapshots. */
final class GracePolicy
{
    public static $loadable = false;

    public static function settings(int $subscription_id): array
    {
        $result = [];
        foreach (['before_on_hold', 'before_cancel'] as $key) {
            $stored = metadata_exists('post', $subscription_id, '_grace_days_' . $key) ? get_post_meta($subscription_id, '_grace_days_' . $key, true) : '';
            $default = $key === 'before_on_hold' ? arraysubs_get_grace_days_before_on_hold() : arraysubs_get_grace_days_before_cancel();
            $result[$key] = $stored !== '' && is_numeric($stored) ? max(0, (int) $stored) : max(0, $default);
            $result[$key . '_source'] = $stored !== '' && is_numeric($stored) ? 'subscription' : 'site';
        }
        return $result;
    }

    public static function timestamp($date): ?int
    {
        if (!is_string($date) || $date === '') {
            return null;
        }
        $value = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $date, new \DateTimeZone('UTC'));
        return $value && $value->format('Y-m-d H:i:s') === $date ? $value->getTimestamp() : null;
    }

    public static function thresholds(int $id): array
    {
        $policy = self::settings($id);
        $due = self::timestamp(get_post_meta($id, '_next_payment_date', true));
        $on_hold = self::timestamp(get_post_meta($id, '_on_hold_date', true));
        $hold_at = $due !== null ? $due + $policy['before_on_hold'] * DAY_IN_SECONDS : null;
        $cancel_at = $due !== null ? $due + ($policy['before_on_hold'] + $policy['before_cancel']) * DAY_IN_SECONDS : null;
        if ($due !== null) {
            $offset = arraysubs_get_renewal_spread_offset($id);
            $hold_at = max($hold_at, $due + $offset + HOUR_IN_SECONDS);
            // The charge runs at due + offset and each retry counts from the run
            // before it, so a retry the schedule places inside the window can
            // still fall after it. Hold after such a retry, not over it.
            $retry_at = arraysubs_get_payment_retry_next_attempt_at($id);
            if ($retry_at !== null) {
                $intervals = arraysubs_get_payment_retry_config($id)['intervals'];
                $planned = array_sum(array_slice($intervals, 0, arraysubs_get_payment_retry_attempts($id)));
                if ($planned <= $policy['before_on_hold'] * DAY_IN_SECONDS + HOUR_IN_SECONDS) {
                    $hold_at = max($hold_at, $retry_at + HOUR_IN_SECONDS);
                }
            }
        }
        if ($on_hold !== null && $cancel_at !== null) {
            $cancel_at = max($cancel_at, $on_hold + $policy['before_cancel'] * DAY_IN_SECONDS);
        }
        return ['policy' => $policy, 'due_at' => $due, 'on_hold_at' => $on_hold, 'hold_eligible_at' => $hold_at, 'cancel_eligible_at' => $cancel_at];
    }

    /** Find one actual unpaid renewal without creating an invoice or retry. */
    public static function unpaidOrder(int $id): ?\WC_Order
    {
        $pending = wc_get_order((int) get_post_meta($id, '_pending_renewal_order_id', true));
        if ($pending && $pending->has_status(['pending', 'failed', 'on-hold'])
            && $pending->get_meta('_is_renewal_order', true) === 'yes'
            && (int) $pending->get_meta('_subscription_id', true) === $id
            && arraysubs_subscription_matches_order_customer($pending, $id)) {
            return $pending;
        }
        $meta = ['relation' => 'AND', ['key' => '_is_renewal_order', 'value' => 'yes'], ['key' => '_subscription_id', 'value' => $id]];
        for ($offset = 0; ; $offset += 50) {
            if (\Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled()) {
                $orders = wc_get_orders(['limit' => 50, 'offset' => $offset, 'orderby' => 'ID', 'order' => 'DESC', 'status' => ['pending', 'failed', 'on-hold'], 'meta_query' => $meta]);
            } else {
                $ids = get_posts(['post_type' => 'shop_order', 'post_status' => ['wc-pending', 'wc-failed', 'wc-on-hold'], 'posts_per_page' => 50, 'offset' => $offset, 'orderby' => 'ID', 'order' => 'DESC', 'fields' => 'ids', 'meta_query' => $meta]);
                $orders = array_filter(array_map('wc_get_order', $ids));
            }
            foreach ($orders as $order) {
                if ($order instanceof \WC_Order && arraysubs_subscription_matches_order_customer($order, $id)) {
                    return $order;
                }
            }
            if (count($orders) < 50) {
                return null;
            }
        }
    }

    public static function snapshot(int $id): array
    {
        $state = self::thresholds($id);
        $now = time();
        $status = get_post_status($id);
        $unpaid = self::unpaidOrder($id);
        $settling = arraysubs_is_awaiting_gateway_settlement($id, $unpaid);
        $overdue = $state['due_at'] !== null && $state['due_at'] < $now && !arraysubs_is_lifetime_subscription($id);
        $phase = 'none';
        if ($overdue && in_array($status, ['arraysubs-active', 'arraysubs-trial'], true)) {
            $phase = $unpaid ? ($now < $state['hold_eligible_at'] ? 'before_on_hold' : 'on_hold_due') : 'awaiting_invoice';
        } elseif ($overdue && $status === 'arraysubs-on-hold'
            && !\ArraySubs\Features\Subscriptions\Services\DeferredActivation::isWaiting($id)) {
            $phase = $now < $state['cancel_eligible_at'] ? 'on_hold' : 'cancellation_due';
        }
        return $state + [
            'evaluated_at' => $now,
            'phase' => $phase,
            'renewal_overdue' => $overdue,
            'unpaid_renewal_order_id' => $unpaid ? $unpaid->get_id() : null,
            'awaiting_gateway_settlement' => $settling,
            'can_enter_on_hold' => !$settling && $phase === 'on_hold_due',
            'can_cancel_overdue' => !$settling && $phase === 'cancellation_due',
            'retry_attempts' => (int) get_post_meta($id, '_payment_retry_attempts', true),
            'next_retry_at' => arraysubs_get_payment_retry_next_attempt_at($id),
            'last_failure_at' => self::timestamp(get_post_meta($id, '_last_payment_failure', true)),
            'failure_category' => (string) get_post_meta($id, '_last_payment_failure_category', true) ?: null,
        ];
    }
}
