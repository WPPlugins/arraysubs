<?php

/**
 * Twelve-month order and renewal history for one customer.
 *
 * @package ArraySubs\Features\MemberInsight\Support
 */

namespace ArraySubs\Features\MemberInsight\Support;

defined('ABSPATH') || exit;

class CustomerActivity
{
    private const MONTHS = 12;

    /**
     * Monthly purchase and renewal counts for the trailing twelve months.
     *
     * Months are site-local calendar months ending with the current one, so
     * the last point is the month in progress. Orders are bucketed by their
     * creation date and limited to the statuses WooCommerce Analytics reports.
     *
     * @param int $user_id Customer user ID.
     * @return array<string, mixed>
     */
    public static function forCustomer(int $user_id): array
    {
        $timezone = wp_timezone();
        $now      = new \DateTimeImmutable('now', $timezone);
        $start    = $now->modify('first day of -' . (self::MONTHS - 1) . ' months')->setTime(0, 0, 0);

        $points = [];
        for ($i = self::MONTHS - 1; $i >= 0; $i--) {
            $month = $now->modify('first day of -' . $i . ' months')->setTime(0, 0, 0);
            $points[$month->format('Y-m')] = [
                'key'            => $month->format('Y-m'),
                'label'          => wp_date('M', $month->getTimestamp()),
                'full_label'     => wp_date('F Y', $month->getTimestamp()),
                'orders'         => 0,
                'renewals'       => 0,
                'orders_total'   => [],
                'renewals_total' => [],
            ];
        }

        $totals = ['orders' => 0, 'renewals' => 0];
        $amounts = ['orders' => [], 'renewals' => []];
        $currencies = [];

        foreach (CustomerOrders::all($user_id) as $order) {
            $created = $order->get_date_created();
            if (!$created || $created->getTimestamp() < $start->getTimestamp()) {
                continue;
            }

            if (!CustomerOrders::isReportable($order)) {
                continue;
            }

            $key = wp_date('Y-m', $created->getTimestamp());
            if (!isset($points[$key])) {
                continue;
            }

            $series   = CustomerOrders::TYPE_RENEWAL === CustomerOrders::type($order) ? 'renewals' : 'orders';
            $currency = $order->get_currency();
            $amount   = (float) $order->get_total();

            $points[$key][$series]++;
            $points[$key][$series . '_total'][$currency] = ($points[$key][$series . '_total'][$currency] ?? 0.0) + $amount;
            $totals[$series]++;
            $amounts[$series][$currency] = ($amounts[$series][$currency] ?? 0.0) + $amount;
            $currencies[$currency] = true;
        }

        $mixed = count($currencies) > 1;

        foreach ($points as &$point) {
            foreach (['orders', 'renewals'] as $series) {
                $formatted = CustomerOrders::formatTotals($point[$series . '_total']);
                $point[$series . '_total']           = $mixed ? null : $formatted['total'];
                $point[$series . '_total_formatted'] = $mixed ? null : $formatted['total_formatted'];
            }
        }
        unset($point);

        $orders_total   = CustomerOrders::formatTotals($amounts['orders']);
        $renewals_total = CustomerOrders::formatTotals($amounts['renewals']);
        $first          = reset($points);
        $last           = end($points);

        return [
            'points'         => array_values($points),
            'totals'         => [
                'orders'                   => $totals['orders'],
                'renewals'                 => $totals['renewals'],
                'orders_total_formatted'   => $mixed ? null : $orders_total['total_formatted'],
                'renewals_total_formatted' => $mixed ? null : $renewals_total['total_formatted'],
            ],
            'mixed_currency' => $mixed,
            'range_label'    => sprintf(
                /* translators: 1: first month, 2: last month. */
                __('%1$s – %2$s', 'arraysubs'),
                $first ? $first['full_label'] : '',
                $last ? $last['full_label'] : ''
            ),
        ];
    }
}
