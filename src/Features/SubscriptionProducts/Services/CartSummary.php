<?php

/**
 * Cart Summary
 *
 * Subscription summary rows shared by the cart item details (classic and
 * block cart, checkout, mini-cart, order emails) and the classic checkout
 * totals table, so every surface shows the same amounts.
 *
 * @package ArraySubs\Features\SubscriptionProducts\Services
 */

namespace ArraySubs\Features\SubscriptionProducts\Services;

defined('ABSPATH') || exit;

use ArraySubs\Features\PlanSwitching\Services\ProrationCalculator;

/**
 * Builds the renewal, today's charge and next charge summaries for a
 * subscription cart line.
 */
final class CartSummary
{
    /**
     * Not a hook container.
     *
     * @var bool
     */
    public static $loadable = false;

    /**
     * Trial-downgrade targets resolved this request, keyed by
     * "product:variation". Item details are built many times per request.
     *
     * @var array<string, \WC_Product|null>
     */
    private static array $trial_downgrade_targets = [];

    /**
     * Renewal sync context for a subscription line at checkout.
     *
     * @param array $data     Subscription product data.
     * @param int   $quantity Cart item quantity.
     * @return array
     */
    public static function syncContext(array $data, int $quantity): array
    {
        $gateway_context = function_exists('arraysubs_get_current_renewal_sync_gateway_context')
            ? arraysubs_get_current_renewal_sync_gateway_context()
            : ['id' => '', 'gateway' => null];

        return function_exists('arraysubs_get_renewal_sync_context')
            ? arraysubs_get_renewal_sync_context($data, $quantity, '', (string) $gateway_context['id'], $gateway_context['gateway'])
            : ['applies' => false];
    }

    /**
     * The checkout-migration context of a line that replaces the customer's
     * current subscription, or null. Such a line charges the plan change
     * today and keeps the subscription's own renewal date: it has no trial
     * and no renewal sync.
     *
     * @param array $cart_item Cart item, or [] outside a cart.
     * @return array|null
     */
    private static function migration(array $cart_item): ?array
    {
        $migration = $cart_item['arraysubs_checkout_migration'] ?? null;

        return is_array($migration) && !empty($migration['eligible']) ? $migration : null;
    }

    /**
     * Whether a cart line replaces the customer's current subscription (a plan
     * switch at checkout). It keeps that subscription's renewal date, with no
     * trial or renewal sync.
     *
     * @param array $cart_item Cart item.
     * @return bool
     */
    public static function isMigration(array $cart_item): bool
    {
        return null !== self::migration($cart_item);
    }

    /**
     * Whether a subscription line starts with a free trial. A line that
     * replaces the customer's current subscription has none.
     *
     * @param array $data      Subscription product data.
     * @param array $cart_item Cart item, or [] outside a cart.
     * @return bool
     */
    public static function hasTrial(array $data, array $cart_item = []): bool
    {
        return null === self::migration($cart_item)
            && !empty($data['trial_length'])
            && (int) $data['trial_length'] > 0;
    }

    /**
     * The plan a line's trial changes to when it ends, or null when the line
     * has no trial or its trial is charged as usual.
     *
     * Such a trial is never charged for the plan being tried, so displays name
     * the target plan instead of the trialled plan's renewals. The product
     * page passes the product's own data and no cart item.
     *
     * @param array $data      Subscription product data.
     * @param array $cart_item Cart item, or [] outside a cart.
     * @return \WC_Product|null
     */
    public static function trialDowngradeTarget(array $data, array $cart_item = []): ?\WC_Product
    {
        if (($data['period'] ?? '') === 'lifetime' || !self::hasTrial($data, $cart_item)) {
            return null;
        }

        if (!function_exists('arraysubs_get_product_trial_downgrade_target')) {
            return null;
        }

        if ([] !== $cart_item) {
            $product_id   = (int) ($cart_item['product_id'] ?? 0);
            $variation_id = (int) ($cart_item['variation_id'] ?? 0);
        } else {
            $product = wc_get_product((int) ($data['product_id'] ?? 0));

            if (!$product instanceof \WC_Product) {
                return null;
            }

            $is_variation = $product->is_type('variation');
            $product_id   = $is_variation ? (int) $product->get_parent_id() : (int) $product->get_id();
            $variation_id = $is_variation ? (int) $product->get_id() : 0;
        }

        if ($product_id <= 0) {
            return null;
        }

        $key = $product_id . ':' . $variation_id;

        // An answer given while the gateway list itself is being worked out
        // comes from settings alone, so it is not kept for display.
        if (\ArraySubs\Features\PlanSwitching\Services\AutoDowngradeHandler::isReadingCheckout()) {
            return arraysubs_get_product_trial_downgrade_target($product_id, $variation_id);
        }

        if (!array_key_exists($key, self::$trial_downgrade_targets)) {
            self::$trial_downgrade_targets[$key] = arraysubs_get_product_trial_downgrade_target($product_id, $variation_id);
        }

        return self::$trial_downgrade_targets[$key];
    }

    /**
     * Display name of a trial-downgrade target plan, unescaped.
     *
     * @param \WC_Product $target Target plan.
     * @return string
     */
    public static function planName(\WC_Product $target): string
    {
        return (string) arraysubs_get_subscription_product_name($target);
    }

    /**
     * What a trial-downgrade target plan renews at once the trial changes to
     * it, such as "$5.00 every month": the plan's current price for one unit
     * on its own schedule, as the change applies it (the plan switch resolves
     * the price and sets quantity 1).
     *
     * Before purchase only: a subscription keeps the price it changed at.
     *
     * @param \WC_Product $target    Target plan.
     * @param array       $cart_item Cart item, or [] outside a cart.
     * @return string Price HTML, or '' when the target has no subscription terms.
     */
    public static function targetBilling(\WC_Product $target, array $cart_item = []): string
    {
        $target_data = function_exists('arraysubs_get_product_subscription_data')
            ? arraysubs_get_product_subscription_data($target)
            : null;

        if (!is_array($target_data)) {
            return '';
        }

        $target_data['price'] = ProrationCalculator::resolveProductPrice($target);

        // In a cart the amount follows the cart's tax display, with the
        // target's own tax class.
        return wp_kses_post(self::billing($target_data, 1, [] !== $cart_item ? ['data' => $target] : []));
    }

    /**
     * Name and price of a trial-downgrade target plan, for copy shown before
     * purchase: "Basic ($5.00 every month)".
     *
     * @param \WC_Product $target    Target plan.
     * @param array       $cart_item Cart item, or [] outside a cart.
     * @return string Escaped HTML.
     */
    public static function planWithTerms(\WC_Product $target, array $cart_item = []): string
    {
        $terms = self::targetBilling($target, $cart_item);

        if ('' === $terms) {
            return esc_html(self::planName($target));
        }

        return sprintf(
            /* translators: 1: plan name, 2: the plan's price and billing schedule, such as "$5.00 every month" */
            esc_html_x('%1$s (%2$s)', 'plan name and billing terms', 'arraysubs'),
            esc_html(self::planName($target)),
            $terms
        );
    }

    /**
     * Trial line for a downgrade trial: "14 days free trial, then changes
     * to Basic ($5.00 every month)".
     *
     * @param array       $data      Subscription product data.
     * @param \WC_Product $target    Target plan.
     * @param array       $cart_item Cart item, or [] outside a cart.
     * @return string Escaped HTML.
     */
    public static function trialThenChanges(array $data, \WC_Product $target, array $cart_item = []): string
    {
        return sprintf(
            /* translators: 1: free trial duration, such as "14 days", 2: plan the subscription changes to when the trial ends, with its price, such as "Basic ($5.00 every month)" */
            esc_html__('%1$s free trial, then changes to %2$s', 'arraysubs'),
            esc_html(arraysubs_get_duration_string((int) $data['trial_length'], (string) $data['trial_period'])),
            self::planWithTerms($target, $cart_item)
        );
    }

    /**
     * What a line renews as after its trial: the trialled plan's billing, or
     * the plan a downgrade trial changes to, with that plan's price.
     *
     * @param array $data      Subscription product data.
     * @param int   $quantity  Cart item quantity.
     * @param array $cart_item Cart item, or [] outside a cart.
     * @return string
     */
    public static function afterTrial(array $data, int $quantity, array $cart_item = []): string
    {
        $target = self::trialDowngradeTarget($data, $cart_item);

        return null !== $target ? self::planWithTerms($target, $cart_item) : self::billing($data, $quantity, $cart_item);
    }

    /**
     * A renewal amount, shown the way the cart shows the line's price.
     *
     * @param array $cart_item   Cart item, or [] outside a cart.
     * @param float $unit_amount Renewal amount for one unit, as entered.
     * @param int   $quantity    Quantity.
     * @return string Price HTML.
     */
    public static function recurringAmount(array $cart_item, float $unit_amount, int $quantity): string
    {
        return [] !== $cart_item
            ? wp_kses_post(arraysubs_format_cart_recurring_amount($cart_item, $unit_amount, $quantity))
            : wp_kses_post(wc_price($unit_amount * $quantity));
    }

    /**
     * Renewal amount and schedule for a subscription line.
     *
     * @param array $data      Subscription product data.
     * @param int   $quantity  Cart item quantity.
     * @param array $cart_item Cart item, or [] outside a cart.
     * @return string
     */
    public static function billing(array $data, int $quantity, array $cart_item = []): string
    {
        if (($data['period'] ?? '') === 'lifetime') {
            return __('Lifetime Deal — No recurring charges', 'arraysubs');
        }

        $billing_schedule_phrase = arraysubs_get_billing_schedule_phrase((int) $data['interval'], (string) $data['period']);
        $recurring_amount        = self::recurringAmount($cart_item, (float) $data['price'], $quantity);

        if (!empty($data['enable_different_renewal_price']) && !empty($data['different_renewal_price'])) {
            $renewal_amount  = self::recurringAmount($cart_item, (float) $data['different_renewal_price'], $quantity);
            $different_after = max(1, absint($data['different_renewal_price_after'] ?? 1));

            if ($different_after > 1) {
                return sprintf(
                    /* translators: %1$s: initial amount, %2$s: billing schedule, %3$d: initial payment count, %4$s: later amount. */
                    __('%1$s %2$s for the first %3$d payments, then %4$s %2$s', 'arraysubs'),
                    $recurring_amount,
                    esc_html($billing_schedule_phrase),
                    $different_after,
                    $renewal_amount
                );
            }

            return sprintf(
                /* translators: %1$s: first payment amount, %2$s: later amount, %3$s: billing schedule. */
                __('%1$s first payment, then %2$s %3$s', 'arraysubs'),
                $recurring_amount,
                $renewal_amount,
                esc_html($billing_schedule_phrase)
            );
        }

        return sprintf(
            /* translators: 1: recurring amount, 2: billing schedule */
            __('%1$s %2$s', 'arraysubs'),
            $recurring_amount,
            esc_html($billing_schedule_phrase)
        );
    }

    /**
     * Date of the next charge. A downgrade trial charges nothing at its end:
     * it shows the trial end date. The amount is on the line's renewals row.
     *
     * @param array $data      Subscription product data.
     * @param int   $quantity  Cart item quantity.
     * @param array $cart_item Cart item, or [] outside a cart.
     * @return string
     */
    public static function nextCharge(array $data, int $quantity, array $cart_item = []): string
    {
        if (($data['period'] ?? '') === 'lifetime') {
            return __('Lifetime Deal — No recurring charges', 'arraysubs');
        }

        $target = self::trialDowngradeTarget($data, $cart_item);

        if (null !== $target) {
            $trial_end = arraysubs_calculate_next_payment_date(
                current_time('mysql', true),
                (int) $data['trial_length'],
                (string) $data['trial_period']
            );

            return esc_html(arraysubs_format_date_local($trial_end, \get_option('date_format')));
        }

        $migration = self::migration($cart_item);
        $has_trial = self::hasTrial($data, $cart_item);
        $sync      = null === $migration ? self::syncContext($data, $quantity) : ['applies' => false];

        if (null !== $migration && !empty($migration['proration']['new_next_payment_date'])) {
            // The plan change keeps the subscription's renewal date, or moves it
            // as the switch calculation says.
            $next_charge_date = (string) $migration['proration']['new_next_payment_date'];
        } elseif (!empty($sync['applies']) && !empty($sync['next_payment_date'])) {
            $next_charge_date = (string) $sync['next_payment_date'];
        } elseif ($has_trial) {
            $next_charge_date = arraysubs_calculate_next_payment_date(
                current_time('mysql', true),
                (int) $data['trial_length'],
                (string) $data['trial_period']
            );
        } else {
            $next_charge_date = arraysubs_calculate_next_payment_date(
                current_time('mysql', true),
                (int) $data['interval'],
                (string) $data['period']
            );
        }

        return esc_html(arraysubs_format_date_local($next_charge_date, \get_option('date_format')));
    }
}
