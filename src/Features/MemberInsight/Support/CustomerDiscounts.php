<?php

/**
 * Discounts a customer used on initial purchases: coupons, member discount
 * rule savings recorded at checkout, and store credit.
 *
 * Renewal invoices are excluded on purpose: the question this answers is what
 * the customer redeemed when they bought, not what recurring coupons keep
 * taking off each cycle.
 *
 * @package ArraySubs\Features\MemberInsight\Support
 */

namespace ArraySubs\Features\MemberInsight\Support;

defined('ABSPATH') || exit;

class CustomerDiscounts
{
    /**
     * Discount rows, newest first, with a total saved.
     *
     * @param int $user_id Customer user ID.
     * @return array{items: array<int, array<string, mixed>>, summary: array<string, mixed>}
     */
    public static function forCustomer(int $user_id): array
    {
        $items   = [];
        $amounts = ['all' => [], 'subscription' => [], 'product' => []];
        $counts  = ['all' => 0, 'subscription' => 0, 'product' => 0];

        foreach (CustomerOrders::all($user_id) as $order) {
            if (CustomerOrders::TYPE_RENEWAL === CustomerOrders::type($order)) {
                continue;
            }

            if (!CustomerOrders::isReportable($order)) {
                continue;
            }

            $rows = self::orderDiscounts($order);
            if (!$rows) {
                continue;
            }

            $reference = CustomerOrders::reference($order);
            $date      = $order->get_date_created();
            $context   = [
                'date'           => $date ? gmdate('Y-m-d H:i:s', $date->getTimestamp()) : '',
                'timestamp'      => $date ? $date->getTimestamp() : 0,
                'date_formatted' => $date
                    ? arraysubs_format_timestamp_local($date->getTimestamp(), get_option('date_format'))
                    : '',
                'purchase'       => self::purchaseKind($order, $reference['order_type']),
            ];
            $context['purchase_label'] = self::purchaseLabel($context['purchase']);

            foreach ($rows as $row) {
                $items[] = array_merge($reference, $context, $row);

                $currency = $reference['currency'];
                $kind     = $reference['kind'];
                $counts['all']++;
                $counts[$kind]++;
                $amounts['all'][$currency]  = ($amounts['all'][$currency] ?? 0.0) + $row['amount'];
                $amounts[$kind][$currency]  = ($amounts[$kind][$currency] ?? 0.0) + $row['amount'];
            }
        }

        usort($items, static fn(array $a, array $b): int => $b['timestamp'] <=> $a['timestamp'] ?: $b['order_id'] <=> $a['order_id']);

        $all          = CustomerOrders::formatTotals($amounts['all']);
        $subscription = CustomerOrders::formatTotals($amounts['subscription']);
        $product      = CustomerOrders::formatTotals($amounts['product']);

        return [
            'items'   => $items,
            'summary' => [
                'count'                        => $counts['all'],
                'total_formatted'              => $all['total_formatted'],
                'subscription_count'           => $counts['subscription'],
                'subscription_total_formatted' => $subscription['total_formatted'],
                'product_count'                => $counts['product'],
                'product_total_formatted'      => $product['total_formatted'],
                'mixed_currency'               => $all['mixed_currency'],
            ],
        ];
    }

    /**
     * Coupons and store credit applied to one order.
     *
     * @param \WC_Order $order Order.
     * @return array<int, array<string, mixed>>
     */
    private static function orderDiscounts(\WC_Order $order): array
    {
        $currency = $order->get_currency();
        $rows     = [];

        foreach ($order->get_items('coupon') as $item) {
            if (!$item instanceof \WC_Order_Item_Coupon) {
                continue;
            }

            $amount = round((float) $item->get_discount() + (float) $item->get_discount_tax(), wc_get_price_decimals());
            $rows[] = array_merge(
                [
                    'id'               => 'coupon-' . $order->get_id() . '-' . $item->get_id(),
                    'source'           => 'coupon',
                    'source_label'     => __('Coupon', 'arraysubs'),
                    'code'             => $item->get_code(),
                    'amount'           => $amount,
                    'amount_formatted' => wc_price($amount, ['currency' => $currency]),
                ],
                self::describeCoupon($item, $currency)
            );
        }

        foreach ($order->get_items() as $item) {
            $row = self::lineMemberDiscount($item, $currency);
            if ($row) {
                $rows[] = $row;
            }
        }

        foreach ($order->get_items('fee') as $fee) {
            $row = self::feeMemberDiscount($fee, $currency);
            if ($row) {
                $rows[] = $row;
            }
        }

        $credit = round((float) $order->get_meta('_arraysubs_credit_applied', true), wc_get_price_decimals());
        if ($credit > 0) {
            $rows[] = [
                'id'               => 'credit-' . $order->get_id(),
                'source'           => 'store_credit',
                'source_label'     => __('Store credit', 'arraysubs'),
                'code'             => __('Store credit', 'arraysubs'),
                'description'      => __('Balance applied at checkout', 'arraysubs'),
                'coupon_url'       => '',
                'amount'           => $credit,
                'amount_formatted' => wc_price($credit, ['currency' => $currency]),
            ];
        }

        return $rows;
    }

    /**
     * A product line sold at a member price, as recorded at checkout.
     *
     * @param \WC_Order_Item $item     Order line.
     * @param string         $currency Order currency.
     * @return array<string, mixed>|null
     */
    private static function lineMemberDiscount(\WC_Order_Item $item, string $currency): ?array
    {
        if (!$item instanceof \WC_Order_Item_Product) {
            return null;
        }

        $trace  = $item->get_meta('_arraysubs_member_discount', true);
        $amount = is_array($trace) ? round((float) ($trace['amount'] ?? 0), wc_get_price_decimals()) : 0.0;
        if ($amount <= 0) {
            return null;
        }

        $parts = [self::ruleTerms($trace, $currency)];

        $quantity = max(1, (int) ($trace['quantity'] ?? $item->get_quantity()));
        $parts[]  = $quantity > 1
            ? sprintf('%s × %d', $item->get_name(), $quantity)
            : $item->get_name();

        if ((float) ($trace['base_price'] ?? 0) > 0) {
            $parts[] = sprintf(
                /* translators: 1: regular unit price, 2: member unit price. */
                __('%1$s → %2$s each', 'arraysubs'),
                self::plainPrice((float) $trace['base_price'], $currency),
                self::plainPrice((float) ($trace['price'] ?? 0), $currency)
            );
        }

        return self::memberDiscountRow('member-' . $item->get_order_id() . '-' . $item->get_id(), $trace, $parts, $amount, $currency);
    }

    /**
     * A per-cart member discount fee, recorded at checkout or recognised on
     * an older order by the negative charge map the fee carries.
     *
     * @param \WC_Order_Item $fee      Fee line.
     * @param string         $currency Order currency.
     * @return array<string, mixed>|null
     */
    private static function feeMemberDiscount(\WC_Order_Item $fee, string $currency): ?array
    {
        if (!$fee instanceof \WC_Order_Item_Fee) {
            return null;
        }

        $total = (float) $fee->get_total() + (float) $fee->get_total_tax();
        $trace = $fee->get_meta('_arraysubs_member_discount', true);

        if (!is_array($trace)) {
            // Placed before the rule was recorded on the fee: only the
            // member discount adds a negative fee with a charge map.
            if ($total >= 0 || !$fee->meta_exists('_arraysubs_charge_source_weights')) {
                return null;
            }
            $trace = ['rule_name' => $fee->get_name(), 'apply_to' => 'per_cart'];
        }

        $amount = round(abs($total), wc_get_price_decimals());
        if ($amount <= 0) {
            return null;
        }

        $parts = array_filter([
            self::ruleTerms($trace, $currency),
            __('Cart discount on matching products', 'arraysubs'),
        ]);

        return self::memberDiscountRow('member-fee-' . $fee->get_order_id() . '-' . $fee->get_id(), $trace, $parts, $amount, $currency);
    }

    /**
     * "15% off" / "5.00$ off" for a recorded rule, or '' when unknown.
     *
     * @param array<string, mixed> $trace    Recorded rule facts.
     * @param string               $currency Order currency.
     * @return string
     */
    private static function ruleTerms(array $trace, string $currency): string
    {
        $value = (float) ($trace['discount_value'] ?? 0);
        if ($value <= 0) {
            return '';
        }

        if ('percentage' === ($trace['discount_type'] ?? '')) {
            return sprintf(
                /* translators: %s: percentage. */
                __('%s%% off', 'arraysubs'),
                wc_format_decimal($value, '', true)
            );
        }

        return sprintf(
            /* translators: %s: amount. */
            __('%s off', 'arraysubs'),
            self::plainPrice($value, $currency)
        );
    }

    /**
     * A price as plain text, for strings React renders as text nodes.
     *
     * @param float  $amount   Amount.
     * @param string $currency Currency code.
     * @return string
     */
    private static function plainPrice(float $amount, string $currency): string
    {
        return html_entity_decode(
            wp_strip_all_tags(wc_price($amount, ['currency' => $currency])),
            ENT_QUOTES,
            'UTF-8'
        );
    }

    /**
     * Shared row shape for member discount rule savings.
     *
     * @param string               $id       Row ID.
     * @param array<string, mixed> $trace    Recorded rule facts.
     * @param string[]             $parts    Description parts.
     * @param float                $amount   Amount saved.
     * @param string               $currency Order currency.
     * @return array<string, mixed>
     */
    private static function memberDiscountRow(string $id, array $trace, array $parts, float $amount, string $currency): array
    {
        $name = trim((string) ($trace['rule_name'] ?? ''));

        return [
            'id'               => $id,
            'source'           => 'member_discount',
            'source_label'     => __('Member discount', 'arraysubs'),
            'code'             => '' !== $name ? $name : __('Member discount rule', 'arraysubs'),
            'description'      => implode(' · ', array_filter($parts)),
            'coupon_url'       => admin_url('admin.php?page=arraysubs-mainadmin#/members-access/discount-rules'),
            'amount'           => $amount,
            'amount_formatted' => wc_price($amount, ['currency' => $currency]),
        ];
    }

    /**
     * Coupon terms: discount type, value and ArraySubs renewal behaviour.
     *
     * The live coupon is preferred; a deleted coupon falls back to the terms
     * WooCommerce snapshotted on the order line.
     *
     * @param \WC_Order_Item_Coupon $item     Coupon line.
     * @param string                $currency Order currency.
     * @return array{description: string, coupon_url: string}
     */
    private static function describeCoupon(\WC_Order_Item_Coupon $item, string $currency): array
    {
        $coupon     = new \WC_Coupon($item->get_code());
        $coupon_id  = $coupon->get_id();
        $type       = '';
        $value      = 0.0;
        $coupon_url = '';

        if ($coupon_id > 0) {
            $type       = (string) $coupon->get_discount_type();
            $value      = (float) $coupon->get_amount();
            $coupon_url = (string) get_edit_post_link($coupon_id, 'raw');
        } else {
            $snapshot = $item->get_meta('coupon_data', true);
            if (!is_array($snapshot)) {
                $info = json_decode((string) $item->get_meta('coupon_info', true), true);
                // WooCommerce 8.7+ stores [id, code, type, amount].
                $snapshot = is_array($info) && isset($info[2])
                    ? ['discount_type' => $info[2], 'amount' => $info[3] ?? 0]
                    : [];
            }
            $type  = (string) ($snapshot['discount_type'] ?? '');
            $value = (float) ($snapshot['amount'] ?? 0);
        }

        $parts = [];
        if ('percent' === $type) {
            $parts[] = sprintf(
                /* translators: %s: percentage. */
                __('%s%% off', 'arraysubs'),
                wc_format_decimal($value, '', true)
            );
        } elseif ('' !== $type) {
            $parts[] = sprintf(
                /* translators: 1: amount, 2: coupon type. */
                __('%1$s off · %2$s', 'arraysubs'),
                self::plainPrice($value, $currency),
                wc_get_coupon_type($type)
            );
        }

        if ($coupon_id > 0 && 'yes' === get_post_meta($coupon_id, '_arraysubs_apply_to_subscriptions', true)) {
            $duration = get_post_meta($coupon_id, '_arraysubs_discount_duration', true) ?: 'one-time';
            $cycles   = absint(get_post_meta($coupon_id, '_arraysubs_discount_cycles', true));

            if ('recurring' === $duration) {
                $parts[] = $cycles > 0
                    ? sprintf(
                        /* translators: %d: number of billing cycles. */
                        _n('Recurring for %d cycle', 'Recurring for %d cycles', $cycles, 'arraysubs'),
                        $cycles
                    )
                    : __('Recurring on every renewal', 'arraysubs');
            } else {
                $parts[] = __('First payment only', 'arraysubs');
            }
        } elseif ($coupon_id <= 0) {
            $parts[] = __('Coupon deleted', 'arraysubs');
        }

        return [
            'description' => implode(' · ', array_filter($parts)),
            'coupon_url'  => $coupon_url,
        ];
    }

    /**
     * What the discount was redeemed on.
     *
     * @param \WC_Order $order Order.
     * @param string    $type  Order type.
     * @return string `subscription`, `product` or `mixed`.
     */
    private static function purchaseKind(\WC_Order $order, string $type): string
    {
        if (CustomerOrders::TYPE_REGULAR === $type) {
            return 'product';
        }

        return CustomerOrders::hasProductItems($order) ? 'mixed' : 'subscription';
    }

    /**
     * Human label for a purchase kind.
     *
     * @param string $kind Purchase kind.
     * @return string
     */
    private static function purchaseLabel(string $kind): string
    {
        $labels = [
            'subscription' => __('Subscription purchase', 'arraysubs'),
            'product'      => __('Product purchase', 'arraysubs'),
            'mixed'        => __('Subscription + products', 'arraysubs'),
        ];

        return $labels[$kind] ?? $kind;
    }
}
