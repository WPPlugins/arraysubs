<?php

/**
 * Affiliates Manager (WP Insider) integration.
 *
 * Affiliates Manager only credits the affiliate for the order the referral
 * cookie was present on, so a subscription earns commission once and every
 * renewal after that earns nothing. This service carries the referral recorded
 * on the parent order forward onto each paid renewal order.
 *
 * The commission arguments mirror Affiliates Manager's own WooCommerce handler
 * (WPAM_Plugin::WooCommerceProcessTransaction) so both paths credit identically.
 *
 * @package ArraySubs\Features\Integrations\Services
 */

namespace ArraySubs\Features\Integrations\Services;

defined('ABSPATH') || exit;

use WPAM_Commission_Tracking;

/**
 * Class AffiliatesManager
 */
class AffiliatesManager
{
    /**
     * Enable auto-loading.
     *
     * @var bool
     */
    public static $loadable = true;

    /**
     * Renewal-order meta recording that commission was already handed over.
     *
     * @var string
     */
    public const AWARDED_META = '_arraysubs_wpam_commission_awarded';

    /**
     * Renewal-order meta recording which affiliate was credited.
     *
     * @var string
     */
    public const AFFILIATE_META = '_arraysubs_wpam_affiliate_id';

    /**
     * Constructor.
     */
    public function __construct()
    {
        add_action('init', [$this, 'bootstrap'], 20);
    }

    /**
     * Register hooks once Affiliates Manager is confirmed present.
     *
     * @return void
     */
    public function bootstrap(): void
    {
        if (!arraysubs_is_affiliates_manager_active() || !arraysubs_is_integration_enabled('affiliates_manager')) {
            return;
        }

        // Renewal-specific and already one-shot: it fires from processRenewalPayment(),
        // which the order's `_subscription_payment_processed` guard only lets through
        // once, so a pending -> processing -> completed walk cannot award twice.
        add_action('arraysubs_renewal_payment_complete', [$this, 'awardRenewalCommission'], 20, 2);
    }

    /**
     * Credit the original affiliate when a renewal payment succeeds.
     *
     * @param int $subscription_id Subscription ID.
     * @param int $order_id        Renewal order ID.
     * @return void
     */
    public function awardRenewalCommission($subscription_id, $order_id): void
    {
        $subscription_id = absint($subscription_id);
        $order           = wc_get_order(absint($order_id));

        if ($subscription_id <= 0 || !$order instanceof \WC_Order) {
            return;
        }

        if ('yes' !== $order->get_meta('_is_renewal_order', true)) {
            return;
        }

        // Read-then-write, but single-writer in practice: the triggering hook
        // fires from inside the per-order HOOK_ORDER_PAID_PROCESSING lock.
        if ('yes' === $order->get_meta(self::AWARDED_META, true)) {
            return;
        }

        // Affiliates Manager stamps `_wpam_id` on any order created while a
        // referral cookie is set and credits that order itself. Leave it alone.
        if ('' !== trim((string) $order->get_meta('_wpam_id', true))) {
            return;
        }

        $affiliate_id = $this->resolveAffiliateId($subscription_id, $order);

        // award_commission() only looks an affiliate up directly when aff_id is
        // numeric; anything else falls through to a legacy purchase-log lookup
        // that cannot match a renewal order.
        if (!is_numeric($affiliate_id) || (int) $affiliate_id <= 0) {
            return;
        }

        $amount = $this->getCommissionableAmount($order);

        if ($amount <= 0) {
            return;
        }

        /**
         * Filter the commissionable amount for a subscription renewal.
         *
         * @param float     $amount          Commissionable amount.
         * @param \WC_Order $order           Renewal order.
         * @param int       $subscription_id Subscription ID.
         */
        $amount = (float) apply_filters(
            'arraysubs_affiliates_manager_commission_amount',
            $amount,
            $order,
            $subscription_id
        );

        if ($amount <= 0) {
            return;
        }

        // txn_id stays the plain order ID, matching Affiliates Manager's own
        // WooCommerce integration. That keeps its reports readable and lets its
        // `woocommerce_order_status_refunded` handler reverse this commission
        // by itself if the renewal is later refunded.
        $args = [
            'txn_id'        => $order->get_id(),
            'amount'        => $amount,
            'aff_id'        => (int) $affiliate_id,
            'currency'      => $order->get_currency(),
            'integration'   => 'woocommerce',
            'comm_override' => '1',
        ];

        $buyer_email = $order->get_billing_email();

        if (!empty($buyer_email)) {
            $args['email'] = $buyer_email;
        }

        /**
         * Filter the commission arguments sent to Affiliates Manager for a renewal.
         *
         * @param array     $args            Commission arguments.
         * @param \WC_Order $order           Renewal order.
         * @param int       $subscription_id Subscription ID.
         */
        $args = apply_filters(
            'arraysubs_affiliates_manager_commission_args',
            $args,
            $order,
            $subscription_id
        );

        // award_commission() returns nothing and quietly declines in several
        // cases — a suspended affiliate, an addon vetoing through
        // `wpam_commission_tracking_override`, a self-referral, a zero credit,
        // or its own duplicate check. Watch for the insert instead of assuming
        // it happened, so a declined renewal is not recorded as paid and stays
        // eligible for a retry.
        $recorded = false;
        $watcher  = static function () use (&$recorded): void {
            $recorded = true;
        };

        add_action('wpam_affiliate_commission_added', $watcher, 1);

        try {
            WPAM_Commission_Tracking::award_commission($args);
        } finally {
            remove_action('wpam_affiliate_commission_added', $watcher, 1);
        }

        if (!$recorded) {
            return;
        }

        $order->update_meta_data(self::AWARDED_META, 'yes');
        $order->update_meta_data(self::AFFILIATE_META, (int) $affiliate_id);
        $order->save();

        $this->recordSubscriptionNote($subscription_id, $order, (int) $affiliate_id, $amount);
    }

    /**
     * Find the affiliate credited on the subscription's parent order.
     *
     * The referral is deliberately not copied onto the renewal order: Affiliates
     * Manager awards commission for any order carrying `_wpam_id`, so stamping it
     * would let its own handler credit the same renewal a second time.
     *
     * @param int       $subscription_id Subscription ID.
     * @param \WC_Order $order           Renewal order.
     * @return string Affiliate reference, or an empty string when not referred.
     */
    private function resolveAffiliateId(int $subscription_id, \WC_Order $order): string
    {
        $parent_order = $this->getParentOrder($subscription_id);

        if (!$parent_order instanceof \WC_Order) {
            return '';
        }

        $affiliate_id = (string) $parent_order->get_meta('_wpam_id', true);

        if ($affiliate_id === '') {
            $affiliate_id = (string) $parent_order->get_meta('_wpam_refkey', true);
        }

        /**
         * Affiliates Manager's own override filter, applied here so sites that
         * remap referrals keep one source of truth.
         *
         * @param string    $affiliate_id Affiliate reference.
         * @param \WC_Order $order        Order being credited.
         */
        $affiliate_id = (string) apply_filters('wpam_woo_override_refkey', $affiliate_id, $order);

        return trim($affiliate_id);
    }

    /**
     * Resolve the original checkout order behind a subscription.
     *
     * @param int $subscription_id Subscription ID.
     * @return \WC_Order|null
     */
    private function getParentOrder(int $subscription_id): ?\WC_Order
    {
        if ($subscription_id <= 0) {
            return null;
        }

        $parent_order_id = absint(get_post_meta($subscription_id, '_parent_order_id', true));

        if ($parent_order_id <= 0) {
            return null;
        }

        $parent_order = wc_get_order($parent_order_id);

        return $parent_order instanceof \WC_Order ? $parent_order : null;
    }

    /**
     * Commissionable amount: order total minus shipping, tax and fees.
     *
     * Matches Affiliates Manager's own WooCommerce calculation so both paths
     * credit identically. Refunds are deliberately not subtracted here: the
     * figure `get_total_refunded()` returns is gross (it includes refunded tax,
     * shipping and fees) and this base already has those removed, so netting it
     * off would under-pay. A refunded renewal is instead reversed by Affiliates
     * Manager itself, which hooks `woocommerce_order_status_refunded` and calls
     * `refund_commission()` with the order ID this integration awards under.
     *
     * @param \WC_Order $order Renewal order.
     * @return float
     */
    private function getCommissionableAmount(\WC_Order $order): float
    {
        $amount = (float) $order->get_total()
            - (float) $order->get_shipping_total()
            - (float) $order->get_total_tax()
            - $this->getTotalFees($order);

        return max(0.0, round($amount, wc_get_price_decimals()));
    }

    /**
     * Sum the order's chargeable fee lines.
     *
     * Only positive lines count. WooCommerce also models discounts as fees with
     * a negative total, and subtracting one of those would pay commission on
     * more than the customer was charged — while flooring the whole sum would
     * let a discount line mask genuine fees the store keeps.
     *
     * @param \WC_Order $order Renewal order.
     * @return float
     */
    private function getTotalFees(\WC_Order $order): float
    {
        $fees = 0.0;

        foreach ($order->get_fees() as $fee) {
            $fees += max(0.0, (float) $fee->get_total());
        }

        return $fees;
    }

    /**
     * Log the payout against the subscription so it is auditable.
     *
     * @param int       $subscription_id Subscription ID.
     * @param \WC_Order $order           Renewal order.
     * @param int       $affiliate_id    Affiliate ID.
     * @param float     $amount          Commissionable amount.
     * @return void
     */
    private function recordSubscriptionNote(int $subscription_id, \WC_Order $order, int $affiliate_id, float $amount): void
    {
        if (!function_exists('arraysubs_add_subscription_note') || $subscription_id <= 0) {
            return;
        }

        arraysubs_add_subscription_note(
            $subscription_id,
            sprintf(
                /* translators: 1: affiliate ID, 2: commissionable amount, 3: renewal order number. */
                __('Affiliates Manager commission sent for affiliate #%1$d on %2$s (renewal order #%3$s).', 'arraysubs'),
                $affiliate_id,
                wp_strip_all_tags(wc_price($amount, ['currency' => $order->get_currency()])),
                $order->get_order_number()
            ),
            'private'
        );
    }
}
