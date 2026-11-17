<?php

namespace ArraySubs\Developer;

use ArraySubs\Features\RecurringBilling\Services\GracePolicy;

defined('ABSPATH') || exit;

/** Allowlisted, lazy field groups. All machine times are UTC Unix timestamps. */
final class SubscriptionSnapshot
{
    public const GROUPS = ['identity', 'status', 'plan', 'pricing', 'schedule', 'trial', 'recovery', 'cancellation', 'pending_switch', 'family', 'order_references', 'orders', 'billing', 'shipping', 'modules'];

    public static function read(int $id, array $fields = [])
    {
        $selected = Fields::select(array_fill_keys(self::GROUPS, null), $fields);
        if (is_wp_error($selected)) {
            return $selected;
        }
        $subscription = arraysubs_get_subscription($id);
        if (!$subscription) {
            return new \WP_Error('not_found', __('Subscription not found.', 'arraysubs'));
        }
        $meta = static fn($key) => get_post_meta($id, '_' . $key, true);
        foreach ($selected as $key => $_) {
            switch ($key) {
                case 'identity':
                    $selected[$key] = ['id' => $id, 'customer_id' => (int) $meta('customer_id') ?: null, 'guest' => (int) $meta('customer_id') === 0, 'customer_email' => (string) $meta('customer_email'), 'created_at' => GracePolicy::timestamp($subscription->post_date_gmt), 'evaluated_at' => time()];
                    break;
                case 'status':
                    $selected[$key] = ['stored' => $subscription->post_status, 'has_view_entitlement' => in_array($subscription->post_status, arraysubs_get_member_access_subscription_statuses('view'), true), 'terminal' => in_array($subscription->post_status, ['arraysubs-cancelled', 'arraysubs-expired'], true)];
                    break;
                case 'plan':
                    $selected[$key] = ['product_id' => (int) $meta('product_id'), 'variation_id' => (int) $meta('variation_id') ?: null, 'effective_product_id' => arraysubs_get_subscription_effective_product_id($id), 'name' => arraysubs_get_subscription_product_name_by_subscription($id), 'quantity' => (int) $meta('quantity')];
                    break;
                case 'pricing':
                    $selected[$key] = ['currency' => (string) $meta('currency'), 'initial_amount' => (string) $meta('subscription_price'), 'recurring_amount' => (string) $meta('recurring_amount'), 'effective_recurring_amount' => arraysubs_get_subscription_effective_recurring_amount($id), 'signup_fee' => (string) $meta('signup_fee'), 'different_renewal_price_enabled' => $meta('enable_different_renewal_price') === 'yes', 'different_renewal_price' => (string) $meta('different_renewal_price'), 'different_renewal_price_after' => (int) $meta('different_renewal_price_after')];
                    break;
                case 'schedule':
                    $selected[$key] = ['period' => (string) $meta('billing_period'), 'interval' => (int) $meta('billing_interval'), 'length' => (int) $meta('subscription_length'), 'start_at' => GracePolicy::timestamp($meta('start_date')), 'next_payment_at' => GracePolicy::timestamp($meta('next_payment_date')), 'last_payment_at' => GracePolicy::timestamp($meta('last_payment_date')), 'completed_payments' => (int) $meta('completed_payments'), 'provider_owns_billing_clock' => \ArraySubs\Features\AutomaticPayments\Services\BillingClockOwnership::forSubscription($id)];
                    break;
                case 'trial':
                    $selected[$key] = ['active' => $subscription->post_status === 'arraysubs-trial', 'length' => (int) $meta('trial_length'), 'period' => (string) $meta('trial_period'), 'ends_at' => $subscription->post_status === 'arraysubs-trial' ? GracePolicy::timestamp($meta('next_payment_date')) : null];
                    break;
                case 'recovery':
                    $selected[$key] = GracePolicy::snapshot($id);
                    break;
                case 'cancellation':
                    $selected[$key] = ['scheduled' => arraysubs_is_waiting_cancellation($id), 'scheduled_at' => GracePolicy::timestamp(arraysubs_get_scheduled_cancel_date($id)), 'cancelled_at' => GracePolicy::timestamp($meta('cancelled_date')), 'reason' => arraysubs_get_cancellation_reason($id), 'actor' => arraysubs_get_cancelled_by($id)];
                    break;
                case 'pending_switch':
                    $details = arraysubs_get_pending_switch_details($id);
                    $selected[$key] = $details ? array_intersect_key($details, array_fill_keys(['target_product_id', 'target_variation_id', 'target_product_name', 'quantity', 'switch_type', 'target_unit_price', 'target_line_total', 'switch_fee_total'], true)) : null;
                    if ($details) {
                        $pending_order = wc_get_order((int) $meta('pending_renewal_order_id'));
                        $selected[$key]['expected_renewal_at'] = GracePolicy::timestamp($details['effective_renewal_date'] ?? '');
                        $selected[$key]['requested_at'] = GracePolicy::timestamp($details['requested_at'] ?? '');
                        $expected_id = (string) ($details['raw']['pending_switch_id'] ?? '');
                        $current_invoice = $pending_order && $expected_id !== ''
                            && hash_equals($expected_id, (string) $pending_order->get_meta('_arraysubs_pending_switch_id', true))
                            && $pending_order->get_meta('_is_renewal_order', true) === 'yes'
                            && (int) $pending_order->get_meta('_subscription_id', true) === $id
                            && arraysubs_subscription_matches_order_customer($pending_order, $id)
                            && !$pending_order->has_status(['cancelled', 'refunded']);
                        $paid_unprocessed = $current_invoice && $pending_order->is_paid()
                            && $pending_order->get_meta('_subscription_payment_processed', true) !== 'yes'
                            && is_array($pending_order->get_meta('_pending_switch_payload', true));
                        $selected[$key]['awaiting_paid_finalization'] = (bool) $paid_unprocessed;
                        $selected[$key]['frozen_by_order_id'] = $current_invoice && (!$pending_order->is_paid() || $paid_unprocessed) ? $pending_order->get_id() : null;
                    }
                    break;
                case 'family':
                    $resource = Subscriptions::fromId($id);
                    $selected[$key] = $resource->family();
                    $selected[$key]['children'] = $resource->children(['output' => 'ids']);
                    break;
                case 'orders':
                    $selected[$key] = Orders::query(['subscription_id' => $id, 'output' => 'ids']);
                    break;
                case 'order_references':
                    $selected[$key] = [];
                    foreach (['initial_order_id' => 'parent_order_id', 'original_order_id' => 'original_order_id', 'pending_renewal_order_id' => 'pending_renewal_order_id', 'pending_plan_switch_order_id' => 'arraysubs_pending_plan_switch_order_id'] as $label => $meta_key) {
                        $order_id = (int) $meta($meta_key);
                        $verified = $order_id > 0 ? Orders::query(['subscription_id' => $id, 'include' => [$order_id], 'per_page' => 1, 'output' => 'ids']) : null;
                        $selected[$key][$label] = is_array($verified) && !empty($verified['items']) ? $order_id : null;
                    }
                    break;
                case 'modules':
                    $module_data = apply_filters('arraysubs_developer_subscription_modules', [], $subscription);
                    $selected[$key] = is_array($module_data) ? $module_data : [];
                    break;
                case 'billing':
                case 'shipping':
                    $address = arraysubs_get_subscription_address($id, '_' . $key . '_address');
                    $selected[$key] = array_intersect_key(is_array($address) ? $address : [], array_fill_keys(['first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country', 'email', 'phone'], true));
                    break;
            }
        }
        return $selected;
    }
}
