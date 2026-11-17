<?php

/**
 * Every refund issued to one customer, across subscription and product orders.
 *
 * @package ArraySubs\Features\MemberInsight\Support
 */

namespace ArraySubs\Features\MemberInsight\Support;

defined('ABSPATH') || exit;

class CustomerRefunds
{
    /**
     * Refund rows, newest first, with subscription/product subtotals.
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
            $refunds = $order->get_refunds();
            if (!$refunds) {
                continue;
            }

            $reference      = CustomerOrders::reference($order);
            $credit_refunds = self::creditRefundIds($order);

            foreach ($refunds as $refund) {
                if (!$refund instanceof \WC_Order_Refund) {
                    continue;
                }

                $amount   = round((float) $refund->get_amount(), wc_get_price_decimals());
                $currency = $refund->get_currency() ?: $order->get_currency();
                $date     = $refund->get_date_created();
                $kind     = $reference['kind'];

                $via = 'manual';
                if (in_array($refund->get_id(), $credit_refunds, true)) {
                    $via = 'store_credit';
                } elseif ($refund->get_refunded_payment()) {
                    $via = 'gateway';
                }

                $items[] = array_merge($reference, [
                    'id'               => $refund->get_id(),
                    'amount'           => $amount,
                    'amount_formatted' => wc_price($amount, ['currency' => $currency]),
                    'reason'           => (string) $refund->get_reason(),
                    'date'             => $date ? gmdate('Y-m-d H:i:s', $date->getTimestamp()) : '',
                    'timestamp'        => $date ? $date->getTimestamp() : 0,
                    'date_formatted'   => $date
                        ? arraysubs_format_timestamp_local($date->getTimestamp(), get_option('date_format'))
                        : '',
                    'refunded_by'      => self::refundedBy($refund),
                    'via'              => $via,
                    'via_label'        => self::viaLabel($via),
                    'items'            => self::refundedItems($refund),
                ]);

                $counts['all']++;
                $counts[$kind]++;
                $amounts['all'][$currency]   = ($amounts['all'][$currency] ?? 0.0) + $amount;
                $amounts[$kind][$currency]   = ($amounts[$kind][$currency] ?? 0.0) + $amount;
            }
        }

        usort($items, static fn(array $a, array $b): int => $b['timestamp'] <=> $a['timestamp'] ?: $b['id'] <=> $a['id']);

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
     * Refund IDs that were settled as store credit instead of money.
     *
     * @param \WC_Order $order Order.
     * @return int[]
     */
    private static function creditRefundIds(\WC_Order $order): array
    {
        $records = $order->get_meta('_arraysubs_credit_refunds', true);
        if (!is_array($records)) {
            return [];
        }

        $ids = [];
        foreach ($records as $record) {
            $refund_id = absint(is_array($record) ? ($record['refund_id'] ?? 0) : 0);
            if ($refund_id > 0) {
                $ids[] = $refund_id;
            }
        }

        return $ids;
    }

    /**
     * Display name of the user who issued the refund.
     *
     * @param \WC_Order_Refund $refund Refund.
     * @return string
     */
    private static function refundedBy(\WC_Order_Refund $refund): string
    {
        $user_id = (int) $refund->get_refunded_by();
        if ($user_id <= 0) {
            return '';
        }

        $user = get_userdata($user_id);

        return $user ? $user->display_name : '';
    }

    /**
     * Human label for how the refund was settled.
     *
     * @param string $via Settlement channel.
     * @return string
     */
    private static function viaLabel(string $via): string
    {
        $labels = [
            'gateway'      => __('Payment gateway', 'arraysubs'),
            'store_credit' => __('Store credit', 'arraysubs'),
            'manual'       => __('Manual', 'arraysubs'),
        ];

        return $labels[$via] ?? $via;
    }

    /**
     * Refunded product lines as "Name × qty" strings.
     *
     * @param \WC_Order_Refund $refund Refund.
     * @return string[]
     */
    private static function refundedItems(\WC_Order_Refund $refund): array
    {
        $lines = [];
        foreach ($refund->get_items() as $item) {
            $quantity = abs((int) $item->get_quantity());
            $lines[]  = $quantity > 1
                ? sprintf('%s × %d', $item->get_name(), $quantity)
                : $item->get_name();
        }

        return $lines;
    }
}
