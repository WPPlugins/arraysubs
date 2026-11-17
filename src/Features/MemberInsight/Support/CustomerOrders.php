<?php

/**
 * Customer order loader and classifier for the member insight page.
 *
 * Every member-page section that walks a customer's orders (statistics,
 * purchases, activity chart, refunds, discounts) reads the same request-cached
 * list and classifies orders with the same canonical ArraySubs markers.
 *
 * @package ArraySubs\Features\MemberInsight\Support
 */

namespace ArraySubs\Features\MemberInsight\Support;

defined('ABSPATH') || exit;

class CustomerOrders
{
    public const TYPE_RENEWAL      = 'renewal';
    public const TYPE_PLAN_SWITCH  = 'plan_switch';
    public const TYPE_SUBSCRIPTION = 'subscription';
    public const TYPE_REGULAR      = 'regular';

    /**
     * Orders already loaded in this request, keyed by customer ID.
     *
     * @var array<int, \WC_Order[]>
     */
    private static array $cache = [];

    /**
     * Order types resolved in this request, keyed by order ID.
     *
     * @var array<int, string>
     */
    private static array $types = [];

    /**
     * Every shop order of a customer, newest first.
     *
     * @param int $user_id Customer user ID.
     * @return \WC_Order[]
     */
    public static function all(int $user_id): array
    {
        if ($user_id <= 0) {
            return [];
        }

        if (!isset(self::$cache[$user_id])) {
            $orders = wc_get_orders([
                'customer_id' => $user_id,
                'type'        => 'shop_order',
                'limit'       => -1,
                'orderby'     => 'date',
                'order'       => 'DESC',
                'return'      => 'objects',
            ]);

            self::$cache[$user_id] = array_values(array_filter(
                is_array($orders) ? $orders : [],
                static fn($order) => $order instanceof \WC_Order
            ));
        }

        return self::$cache[$user_id];
    }

    /**
     * Forget cached orders, e.g. after the member profile was saved.
     *
     * @param int|null $user_id Customer user ID, or null for everything.
     * @return void
     */
    public static function flush(?int $user_id = null): void
    {
        if (null === $user_id) {
            self::$cache = [];
            self::$types = [];
            return;
        }

        unset(self::$cache[$user_id]);
    }

    /**
     * Order statuses that count as real purchases.
     *
     * Follows WooCommerce Analytics: pending, failed and cancelled orders are
     * excluded by default, and stores can widen or narrow the set with the
     * same `woocommerce_excluded_report_order_statuses` filter.
     *
     * @return string[] Statuses without the `wc-` prefix.
     */
    public static function reportingStatuses(): array
    {
        $excluded = apply_filters('woocommerce_excluded_report_order_statuses', ['pending', 'failed', 'cancelled']);
        $excluded = array_merge(is_array($excluded) ? $excluded : [], ['checkout-draft', 'auto-draft', 'trash']);

        $statuses = array_map(
            static fn(string $status): string => 0 === strpos($status, 'wc-') ? substr($status, 3) : $status,
            array_keys(wc_get_order_statuses())
        );

        return array_values(array_diff($statuses, $excluded));
    }

    /**
     * Whether an order counts as a real purchase.
     *
     * @param \WC_Order $order Order.
     * @return bool
     */
    public static function isReportable(\WC_Order $order): bool
    {
        return in_array($order->get_status(), self::reportingStatuses(), true);
    }

    /**
     * Classify an order with the markers the billing engine writes.
     *
     * Renewal invoices carry `_is_renewal_order`, plan-switch checkouts carry
     * `_arraysubs_order_type`, and an initial purchase is any order that
     * contains a subscription line or created a subscription.
     *
     * @param \WC_Order $order Order.
     * @return string One of the TYPE_* constants.
     */
    public static function type(\WC_Order $order): string
    {
        $order_id = $order->get_id();

        if (isset(self::$types[$order_id])) {
            return self::$types[$order_id];
        }

        $type = self::TYPE_REGULAR;

        if ('yes' === $order->get_meta('_is_renewal_order', true)) {
            $type = self::TYPE_RENEWAL;
        } elseif (in_array((string) $order->get_meta('_arraysubs_order_type', true), ['plan_switch', 'plan_switch_checkout'], true)) {
            $type = self::TYPE_PLAN_SWITCH;
        } elseif (self::hasSubscriptionItems($order)) {
            $type = self::TYPE_SUBSCRIPTION;
        }

        self::$types[$order_id] = $type;

        return $type;
    }

    /**
     * Human label for an order type.
     *
     * @param string $type Order type.
     * @return string
     */
    public static function typeLabel(string $type): string
    {
        $labels = [
            self::TYPE_RENEWAL      => __('Renewal', 'arraysubs'),
            self::TYPE_PLAN_SWITCH  => __('Plan switch', 'arraysubs'),
            self::TYPE_SUBSCRIPTION => __('Subscription', 'arraysubs'),
            self::TYPE_REGULAR      => __('Non-subscription', 'arraysubs'),
        ];

        return $labels[$type] ?? ucfirst(str_replace('_', ' ', $type));
    }

    /**
     * Whether an order type belongs to the subscription side of the ledger.
     *
     * @param string $type Order type.
     * @return string `subscription` or `product`.
     */
    public static function kind(string $type): string
    {
        return self::TYPE_REGULAR === $type ? 'product' : 'subscription';
    }

    /**
     * Whether an order contains subscription lines or created a subscription.
     *
     * @param \WC_Order $order Order.
     * @return bool
     */
    public static function hasSubscriptionItems(\WC_Order $order): bool
    {
        $created = $order->get_meta('_subscription_ids', true);
        if (is_array($created) && array_filter(array_map('absint', $created))) {
            return true;
        }

        foreach ($order->get_items() as $item) {
            if ((int) $item->get_meta('_subscription_id', true) > 0) {
                return true;
            }

            if (is_array(arraysubs_get_order_item_subscription_data($item, $order))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether an order contains at least one non-subscription product line.
     *
     * @param \WC_Order $order Order.
     * @return bool
     */
    public static function hasProductItems(\WC_Order $order): bool
    {
        foreach ($order->get_items() as $item) {
            if (
                (int) $item->get_meta('_subscription_id', true) <= 0
                && !is_array(arraysubs_get_order_item_subscription_data($item, $order))
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Subscriptions an order belongs to, verified against the order customer.
     *
     * @param \WC_Order $order Order.
     * @return int[]
     */
    public static function subscriptionIds(\WC_Order $order): array
    {
        return arraysubs_get_subscription_ids_for_order($order);
    }

    /**
     * Shared order fields for member-page rows.
     *
     * @param \WC_Order $order Order.
     * @return array<string, mixed>
     */
    public static function reference(\WC_Order $order): array
    {
        $type = self::type($order);

        return [
            'order_id'         => $order->get_id(),
            'order_number'     => $order->get_order_number(),
            'order_url'        => $order->get_edit_order_url(),
            'order_status'     => $order->get_status(),
            'order_type'       => $type,
            'order_type_label' => self::typeLabel($type),
            'kind'             => self::kind($type),
            'subscription_ids' => self::subscriptionIds($order),
            'currency'         => $order->get_currency(),
        ];
    }

    /**
     * Format an amount in one currency, or an em dash when currencies were mixed.
     *
     * @param array<string, float> $totals Amount per currency code.
     * @return array{total: float|null, total_formatted: string, currency: string|null, mixed_currency: bool}
     */
    public static function formatTotals(array $totals): array
    {
        $totals = array_filter($totals, static fn($amount) => (float) $amount !== 0.0);

        if (!$totals) {
            return [
                'total'           => 0.0,
                'total_formatted' => wc_price(0),
                'currency'        => get_woocommerce_currency(),
                'mixed_currency'  => false,
            ];
        }

        if (count($totals) > 1) {
            // Without exchange rates, adding different currencies would invent a total.
            return [
                'total'           => null,
                'total_formatted' => '—',
                'currency'        => null,
                'mixed_currency'  => true,
            ];
        }

        $currency = (string) array_key_first($totals);
        $amount   = round((float) reset($totals), wc_get_price_decimals());

        return [
            'total'           => $amount,
            'total_formatted' => wc_price($amount, ['currency' => $currency]),
            'currency'        => $currency,
            'mixed_currency'  => false,
        ];
    }
}
