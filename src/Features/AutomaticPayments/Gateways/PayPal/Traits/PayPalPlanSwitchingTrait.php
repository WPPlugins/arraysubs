<?php

/**
 * Pay Pal Plan Switching Trait
 *
 * Split from PayPalGateway.php — verbatim method moves only, no logic changes.
 *
 * @package ArraySubs\Features\AutomaticPayments\Gateways\PayPal\Traits
 */

namespace ArraySubs\Features\AutomaticPayments\Gateways\PayPal\Traits;

defined('ABSPATH') || exit;


trait PayPalPlanSwitchingTrait
{
    /**
     * Build the proration payload the local switch will be committed with.
     *
     * Deliberately omits `new_next_payment_date`: PayPal owns this
     * subscription's billing clock, so the date is taken from PayPal after the
     * switch commits rather than computed here and written over PayPal's answer.
     *
     * @param array $context Switch context.
     * @return array
     */
    private function buildPayPalPlanSwitchProration(array $context): array
    {
        $new_plan = is_array($context['new_plan'] ?? null) ? $context['new_plan'] : [];

        return [
            'switch_type'   => sanitize_key((string) ($context['switch_type'] ?? '')) ?: 'crossgrade',
            'currency'      => strtoupper((string) ($context['currency'] ?? '')),
            'quantity'      => max(1, (int) ($context['quantity'] ?? 1)),
            // A deferred PayPal switch never moves money, so there is nothing to
            // refund and nothing to charge.
            'refund_amount' => 0,
            'credit_amount' => 0,
            'charge_amount' => 0,
            'net_amount'    => 0,
            'new_plan'      => [
                'price'            => (string) ($new_plan['price'] ?? ''),
                'billing_period'   => sanitize_key((string) ($new_plan['billing_period'] ?? '')),
                'billing_interval' => max(1, (int) ($new_plan['billing_interval'] ?? 1)),
            ],
        ];
    }

    /**
     * Refuse a PayPal plan switch that carries a payable proration balance.
     *
     * PayPal Subscriptions does not prorate a plan change, and a separate
     * one-off charge taken here would be money moved for a change PayPal will
     * not apply until the next cycle. Rather than invent that, PayPal supports
     * next-cycle switches only, and says so.
     *
     * @param mixed $result       Current provider approval.
     * @param mixed $order        Plan-switch order.
     * @param mixed $subscription Source subscription.
     * @param array $contract     Authenticated core contract.
     * @return true|\WP_Error
     */
    public function refusePayPalProratedPlanSwitch($result, $order, $subscription, array $contract)
    {
        if (is_wp_error($result)) {
            return $result;
        }

        if (! $subscription instanceof \WP_Post) {
            return $result;
        }

        if (! hash_equals(
            $this->id,
            sanitize_key((string) get_post_meta((int) $subscription->ID, '_payment_gateway', true))
        )) {
            return $result;
        }

        if (empty($contract['requires_gateway_approval'])) {
            return $result;
        }

        return new \WP_Error(
            'paypal_plan_switch_proration_unsupported',
            __('PayPal cannot prorate a plan change, so a plan switch that requires a payment now is not available for PayPal subscriptions. A change that takes effect at the end of the current period can be made instead.', 'arraysubs')
        );
    }

    /**
     * Resolve the PayPal plan for a switch's target terms.
     *
     * @param int   $subscription_id Subscription post ID.
     * @param array $context         Switch context.
     * @return string|\WP_Error
     */
    private function resolvePayPalPlanForSwitch(int $subscription_id, array $context)
    {
        $new_plan   = is_array($context['new_plan'] ?? null) ? $context['new_plan'] : [];
        $product_id = (int) ($new_plan['variation_id'] ?? 0) > 0
            ? (int) $new_plan['variation_id']
            : (int) ($context['new_product_id'] ?? 0);
        $product    = $product_id > 0 ? wc_get_product($product_id) : null;

        if (! $product instanceof \WC_Product) {
            return new \WP_Error(
                'paypal_plan_switch_target_missing',
                __('The plan being switched to could not be found.', 'arraysubs')
            );
        }

        // Tax follows the customer, and the customer's address is on the order
        // that created this subscription.
        $parent_order_id = (int) get_post_meta($subscription_id, '_parent_order_id', true);
        $parent_order    = $parent_order_id > 0 ? wc_get_order($parent_order_id) : null;

        return $this->resolvePayPalPlanForTerms($product, [
            'billing_period'   => (string) ($new_plan['billing_period'] ?? ''),
            'billing_interval' => (int) ($new_plan['billing_interval'] ?? 0),
            'recurring_amount' => (float) ($new_plan['price'] ?? 0),
            // A switch never re-charges a signup fee, and PayPal would apply a
            // plan's setup_fee on the revised agreement's next cycle.
            'signup_fee'       => 0.0,
            // Nor does it restart a trial.
            'trial_length'     => 0,
            'trial_period'     => '',
            'currency'         => (string) ($context['currency'] ?? get_woocommerce_currency()),
            'tax_order'        => $parent_order instanceof \WC_Order ? $parent_order : null,
        ]);
    }

    /**
     * Whether PayPal's current state shows a subscription on a given plan.
     *
     * @param string $paypal_sub_id  PayPal subscription ID.
     * @param string $target_plan_id Expected plan ID.
     * @return bool
     */
    private function payPalSubscriptionHoldsPlan(string $paypal_sub_id, string $target_plan_id): bool
    {
        if ('' === $paypal_sub_id || '' === $target_plan_id) {
            return false;
        }

        $subscription = $this->getApi()->getSubscription($paypal_sub_id);

        if (is_wp_error($subscription)) {
            return false;
        }

        return hash_equals($target_plan_id, (string) ($subscription['plan_id'] ?? ''));
    }
}
