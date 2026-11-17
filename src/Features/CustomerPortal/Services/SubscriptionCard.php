<?php

/**
 * Customer-facing subscription card data.
 *
 * @package ArraySubs\Features\CustomerPortal\Services
 */

namespace ArraySubs\Features\CustomerPortal\Services;

defined('ABSPATH') || exit;

class SubscriptionCard
{
    /**
     * Prepare display data without changing billing or entitlement state.
     */
    public static function getData(\WP_Post $subscription): array
    {
        $id = $subscription->ID;
        $product_id = arraysubs_get_subscription_effective_product_id($id);
        $status = $subscription->post_status;
        $period = (string) get_post_meta($id, '_billing_period', true);
        $waiting_cancellation = arraysubs_is_waiting_cancellation($id);
        $cancel_date = $waiting_cancellation ? arraysubs_get_scheduled_cancel_date($id) : '';
        $next_payment = (string) get_post_meta($id, '_next_payment_date', true);
        $end_date = (string) get_post_meta($id, '_end_date', true);

        // A scheduled cancellation can end access before a fixed expiry.
        if ($cancel_date && (!$end_date || $end_date === '0000-00-00 00:00:00' || $cancel_date < $end_date)) {
            $end_date = $cancel_date;
        }
        $access_expiry = self::getAccessExpiryData($subscription, $end_date);

        // A trial that changes plan at its end is never charged for this plan,
        // including while it is paused: it resumes as that trial.
        $downgrade_name = in_array($status, ['arraysubs-trial', 'arraysubs-paused'], true)
            ? arraysubs_get_trial_downgrade_product_name($id)
            : '';

        // Rows never restate a badge or the billing string, so cancelling,
        // paused, lifetime and ended subscriptions show no renewal row.
        $next_renewal = '';
        $next_renewal_label = __('Next Renewal', 'arraysubs');
        if (!$waiting_cancellation && '' !== $downgrade_name) {
            if ('arraysubs-paused' === $status) {
                $next_renewal_label = __('After Trial', 'arraysubs');
                $next_renewal = $downgrade_name;
            } else {
                $next_renewal_label = __('Trial Ends', 'arraysubs');
                $next_renewal = sprintf(
                    /* translators: 1: trial end date, 2: plan the subscription changes to when the trial ends */
                    __('%1$s, then changes to %2$s', 'arraysubs'),
                    self::formatDate($next_payment),
                    $downgrade_name
                );
            }
        } elseif (
            !$waiting_cancellation
            && 'lifetime' !== $period
            && in_array($status, ['arraysubs-active', 'arraysubs-trial', 'arraysubs-on-hold'], true)
        ) {
            $next_renewal = self::formatDate($next_payment, '');
        }

        $order = arraysubs_get_subscription_parent_order($id);
        $order_url = $order && (int) $order->get_customer_id() === get_current_user_id()
            ? $order->get_view_order_url()
            : '';

        return [
            'id' => $id,
            'title' => arraysubs_get_subscription_product_name_by_subscription($id) ?: __('Unavailable product', 'arraysubs'),
            'details_url' => wc_get_endpoint_url('view-subscription', $id, wc_get_page_permalink('myaccount')),
            'status_class' => str_replace('arraysubs-', '', $status),
            'status_label' => arraysubs_get_subscription_status_name($status),
            'waiting_cancellation' => $waiting_cancellation,
            // The trial being tried is never charged.
            'price' => wc_price('' !== $downgrade_name ? 0 : arraysubs_get_subscription_effective_recurring_amount($id), [
                'currency' => get_post_meta($id, '_currency', true) ?: get_woocommerce_currency(),
            ]),
            'billing' => '' !== $downgrade_name
                ? ''
                : arraysubs_get_billing_schedule_string(
                    (int) get_post_meta($id, '_billing_interval', true) ?: 1,
                    $period ?: 'month'
                ),
            'start_date' => self::formatDate((string) get_post_meta($id, '_start_date', true)),
            'next_renewal_label' => $next_renewal_label,
            'next_renewal' => $next_renewal,
            'access_expiry_label' => $access_expiry['label'],
            'access_expiry' => $access_expiry['value'],
            'features' => self::getFeatures($subscription, $product_id),
            'order_url' => $order_url,
        ];
    }

    private static function formatDate(string $date, string $empty_label = '—'): string
    {
        return $date && '0000-00-00 00:00:00' !== $date ? arraysubs_format_date_local($date) : $empty_label;
    }

    /**
     * Dated access fact for the card. The status badge already names the
     * state, so a row shows only a date it does not.
     */
    private static function getAccessExpiryData(\WP_Post $subscription, string $end_date): array
    {
        $label = '';
        $date = '';

        switch ($subscription->post_status) {
            case 'arraysubs-active':
                $end_timestamp = arraysubs_get_datetime_timestamp_from_string($end_date, new \DateTimeZone('UTC'));
                if (null === $end_timestamp) {
                    // Access that lasts until cancelled has nothing to show.
                    return ['label' => '', 'value' => ''];
                }
                if ($end_timestamp > time()) {
                    return ['label' => __('Access Expiry', 'arraysubs'), 'value' => self::formatDate($end_date)];
                }
                // The expiry may pass before the scheduled status update runs.
                // Fall through to display the elapsed expiry as historical.
            case 'arraysubs-expired':
                $label = __('Expired On', 'arraysubs');
                $date = $end_date;
                break;
            case 'arraysubs-cancelled':
                $label = __('Access Ended', 'arraysubs');
                $date = (string) get_post_meta($subscription->ID, '_cancelled_date', true);
                if (null === arraysubs_get_datetime_timestamp_from_string($date, new \DateTimeZone('UTC'))) {
                    $date = $end_date;
                }
                break;
            case 'arraysubs-paused':
                $label = __('Paused Since', 'arraysubs');
                $date = (string) get_post_meta($subscription->ID, '_pause_start_date', true);
                break;
            case 'arraysubs-on-hold':
                $label = __('On Hold Since', 'arraysubs');
                $date = (string) get_post_meta($subscription->ID, '_on_hold_date', true);
                break;
        }

        // Without an elapsed date the row would only restate the badge.
        $timestamp = arraysubs_get_datetime_timestamp_from_string($date, new \DateTimeZone('UTC'));

        return [
            'label' => $label,
            'value' => null !== $timestamp && $timestamp <= time() ? self::formatDate($date) : '',
        ];
    }

    /**
     * Expose entitlement labels and values only; feature types stay internal.
     *
     * Shown only while the Pro Feature Manager is booted with its module on.
     */
    private static function getFeatures(\WP_Post $subscription, int $product_id): array
    {
        if (!$product_id || 1 !== arraysubs_has_module('Features\\FeatureManager\\')
            || !in_array($subscription->post_status, arraysubs_get_member_access_subscription_statuses('view'), true)) {
            return [];
        }

        $labels = [];
        foreach (arraysubs_get_product_features($product_id) as $feature) {
            $name = trim((string) ($feature['name'] ?? ''));
            $value = trim((string) ($feature['value'] ?? ''));
            if ('' === $name || '' === $value) {
                continue;
            }

            // Display only: the toggle and number checks read the stored value.
            $display_name = arraysubs_translate_saved_text($name);

            if ('toggle' === ($feature['type'] ?? 'text')) {
                if (in_array(strtolower($value), ['yes', 'true', '1', 'on'], true)) {
                    $labels[] = $display_name;
                }
            } elseif ('number' !== ($feature['type'] ?? 'text') || !is_numeric($value) || (float) $value > 0) {
                /* translators: 1: feature name, 2: available feature value. */
                $labels[] = sprintf(__('%1$s: %2$s', 'arraysubs'), $display_name, arraysubs_translate_saved_text($value));
            }
        }

        return array_values(array_unique($labels));
    }
}
