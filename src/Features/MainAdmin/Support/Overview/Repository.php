<?php

/**
 * Overview data access.
 *
 * Reads subscriptions in fixed-size chunks so a large store never loads its
 * whole subscription table into memory, and reads orders through
 * `wc_get_orders()` so the numbers are identical under HPOS and legacy
 * post storage.
 *
 * @package ArraySubs\Features\MainAdmin\Support\Overview
 */

namespace ArraySubs\Features\MainAdmin\Support\Overview;

defined('ABSPATH') || exit;

class Repository
{
    /**
     * Subscription post type.
     *
     * @var string
     */
    public const POST_TYPE = 'arraysubs_data';

    /**
     * Rows pulled per chunk while streaming subscriptions.
     *
     * @var int
     */
    private const CHUNK_SIZE = 500;

    /**
     * Meta the dashboard reads for every subscription.
     *
     * Kept explicit so the join stays narrow: pulling all meta for a store with
     * gateway payloads and cached product blobs is an order of magnitude more
     * rows than the dashboard needs.
     *
     * @var array<int, string>
     */
    private const META_KEYS = [
        '_billing_period',
        '_billing_interval',
        '_recurring_amount',
        '_subscription_price',
        '_quantity',
        '_enable_different_renewal_price',
        '_different_renewal_price',
        '_different_renewal_price_after',
        '_completed_payments',
        '_start_date',
        '_next_payment_date',
        '_cancelled_date',
        '_end_date',
        '_trial_end_date',
        '_cancellation_scheduled_date',
        '_arraysubs_bundle_parent_subscription',
        // Not used by the core payload, but the single pass is the only place
        // an extension can see every subscription cheaply, and grouping by
        // product is the obvious thing to want from it.
        '_product_id',
        '_variation_id',
    ];

    /**
     * All subscription statuses the plugin registers.
     *
     * @return array<int, string>
     */
    public static function statuses(): array
    {
        return array_keys(\arraysubs_get_subscription_statuses());
    }

    /**
     * Statuses that represent a subscription currently entitled to its product.
     *
     * @return array<int, string>
     */
    public static function liveStatuses(): array
    {
        return ['arraysubs-active', 'arraysubs-trial'];
    }

    /**
     * Stream every subscription through a callback, one chunk at a time.
     *
     * The callback receives a row shaped as:
     *   ['id' => int, 'status' => string, 'created' => string, 'meta' => array]
     * where `created` and every date in `meta` are UTC MySQL datetimes, matching
     * how the plugin writes them.
     *
     * @param callable $callback Receives one subscription row at a time.
     * @return void
     */
    public static function eachSubscription(callable $callback): void
    {
        global $wpdb;

        $statuses = self::statuses();
        $meta_keys = self::META_KEYS;

        $status_placeholders = implode(', ', array_fill(0, count($statuses), '%s'));
        $meta_placeholders   = implode(', ', array_fill(0, count($meta_keys), '%s'));

        $last_id = 0;

        do {
            // Keyset pagination on the primary key. OFFSET would re-scan every
            // preceding row on each chunk, which turns quadratic on big stores.
            $sql = $wpdb->prepare(
                // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders are generated above and every value is bound.
                "SELECT p.ID, p.post_status, p.post_date_gmt, pm.meta_key, pm.meta_value
                 FROM (
                     SELECT ID, post_status, post_date_gmt
                     FROM {$wpdb->posts}
                     WHERE post_type = %s
                       AND post_status IN ({$status_placeholders})
                       AND ID > %d
                     ORDER BY ID ASC
                     LIMIT %d
                 ) AS p
                 LEFT JOIN {$wpdb->postmeta} pm
                     ON pm.post_id = p.ID AND pm.meta_key IN ({$meta_placeholders})
                 ORDER BY p.ID ASC",
                // phpcs:enable
                array_merge(
                    [self::POST_TYPE],
                    $statuses,
                    [$last_id, self::CHUNK_SIZE],
                    $meta_keys
                )
            );

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- aggregate dashboard read, cached by the caller.
            $rows = $wpdb->get_results($sql, ARRAY_A);

            if (empty($rows)) {
                return;
            }

            $current = null;

            foreach ($rows as $row) {
                $id = (int) $row['ID'];

                if (null === $current || $current['id'] !== $id) {
                    if (null !== $current) {
                        $callback($current);
                    }

                    $current = [
                        'id'      => $id,
                        'status'  => (string) $row['post_status'],
                        'created' => (string) $row['post_date_gmt'],
                        'meta'    => [],
                    ];
                }

                if (null !== $row['meta_key']) {
                    $current['meta'][(string) $row['meta_key']] = $row['meta_value'];
                }

                $last_id = $id;
            }

            if (null !== $current) {
                $callback($current);
            }
        } while (count($rows) > 0);
    }

    /**
     * Subscriptions whose next payment falls inside a window, newest first.
     *
     * @param int $limit Maximum rows.
     * @return array<int, array<string, mixed>>
     */
    public static function upcomingRenewals(int $limit = 5): array
    {
        global $wpdb;

        $statuses = self::liveStatuses();
        $status_placeholders = implode(', ', array_fill(0, count($statuses), '%s'));
        $now = gmdate('Y-m-d H:i:s');

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders generated above, values bound below.
        $sql = $wpdb->prepare(
            "SELECT p.ID, p.post_status, npd.meta_value AS next_payment_date
             FROM {$wpdb->posts} p
             INNER JOIN {$wpdb->postmeta} npd
                 ON npd.post_id = p.ID AND npd.meta_key = '_next_payment_date'
             WHERE p.post_type = %s
               AND p.post_status IN ({$status_placeholders})
               AND npd.meta_value >= %s
             ORDER BY npd.meta_value ASC
             LIMIT %d",
            array_merge([self::POST_TYPE], $statuses, [$now, $limit])
        );
        // phpcs:enable

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- aggregate dashboard read, cached by the caller.
        $rows = $wpdb->get_results($sql, ARRAY_A);

        return is_array($rows) ? $rows : [];
    }

    /**
     * The most recently started subscriptions.
     *
     * Ordered by `_start_date` rather than `post_date` because an imported or
     * back-dated subscription has a start date that differs from when its post
     * row happened to be written.
     *
     * @param int $limit Maximum rows.
     * @return array<int, array<string, mixed>>
     */
    public static function recentSubscriptions(int $limit = 5): array
    {
        global $wpdb;

        $statuses = self::statuses();
        $status_placeholders = implode(', ', array_fill(0, count($statuses), '%s'));

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders generated above, values bound below.
        $sql = $wpdb->prepare(
            "SELECT p.ID, p.post_status, sd.meta_value AS start_date
             FROM {$wpdb->posts} p
             INNER JOIN {$wpdb->postmeta} sd
                 ON sd.post_id = p.ID AND sd.meta_key = '_start_date'
             WHERE p.post_type = %s
               AND p.post_status IN ({$status_placeholders})
             ORDER BY sd.meta_value DESC, p.ID DESC
             LIMIT %d",
            array_merge([self::POST_TYPE], $statuses, [$limit])
        );
        // phpcs:enable

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- aggregate dashboard read, cached by the caller.
        $rows = $wpdb->get_results($sql, ARRAY_A);

        return is_array($rows) ? $rows : [];
    }

    /**
     * Presentation fields for one subscription row in the compact tables.
     *
     * @param int $subscription_id Subscription post ID.
     * @return array<string, mixed>
     */
    public static function rowSummary(int $subscription_id): array
    {
        $customer_id = (int) get_post_meta($subscription_id, '_customer_id', true);
        $customer    = '';

        if ($customer_id > 0) {
            $user = get_userdata($customer_id);

            if ($user) {
                $customer = $user->display_name ?: $user->user_login;
            }
        }

        if ('' === $customer) {
            $customer = (string) get_post_meta($subscription_id, '_customer_email', true);
        }

        if ('' === $customer) {
            $customer = __('Guest', 'arraysubs');
        }

        return [
            'customer' => $customer,
            'product'  => \arraysubs_get_subscription_product_name_by_subscription($subscription_id),
        ];
    }

    /**
     * Revenue actually collected from subscription orders in a window.
     *
     * Both order shapes the plugin creates are counted: a signup order carries
     * `_subscription_ids` (the subscriptions it created) and a renewal order
     * carries `_subscription_id`. Matching on only one of them would drop
     * every signup payment, or every renewal.
     *
     * The window is keyed on the paid date rather than the created date, and
     * refunds are subtracted, so the figure is what the store banked rather
     * than what it invoiced.
     *
     * @param string $from_gmt Inclusive UTC MySQL datetime.
     * @param string $to_gmt   Inclusive UTC MySQL datetime.
     * @param array  $buckets Reporting intervals for the mini revenue chart.
     * @return array{total: float, orders: int, refunded: float, buckets: array}
     */
    public static function collectedRevenue(string $from_gmt, string $to_gmt, array $buckets = []): array
    {
        $series = array_map(static function (array $bucket): array {
            return [
                'label' => $bucket['label'],
                'start' => strtotime($bucket['start'] . ' UTC'),
                'end'   => strtotime($bucket['end'] . ' UTC'),
                'value' => 0.0,
            ];
        }, $buckets);
        $empty = ['total' => 0.0, 'orders' => 0, 'refunded' => 0.0, 'buckets' => $series];

        if (!function_exists('wc_get_orders')) {
            return $empty;
        }

        $total    = 0.0;
        $refunded = 0.0;
        $count    = 0;
        $page     = 1;
        $paid     = function_exists('wc_get_is_paid_statuses') ? \wc_get_is_paid_statuses() : ['processing', 'completed'];
        $per_page = 200;

        do {
            $orders = \wc_get_orders([
                'limit'      => $per_page,
                'page'       => $page,
                'status'     => $paid,
                'type'       => 'shop_order',
                'date_paid'  => strtotime($from_gmt . ' UTC') . '...' . strtotime($to_gmt . ' UTC'),
                'orderby'    => 'ID',
                'order'      => 'ASC',
                'meta_query' => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- the subscription link is the only way to scope orders to this plugin.
                    'relation' => 'OR',
                    [
                        'key'     => '_subscription_id',
                        'compare' => 'EXISTS',
                    ],
                    [
                        'key'     => '_subscription_ids',
                        'compare' => 'EXISTS',
                    ],
                ],
            ]);

            if (empty($orders) || !is_array($orders)) {
                break;
            }

            foreach ($orders as $order) {
                if (!$order instanceof \WC_Order) {
                    continue;
                }

                $order_refunded = (float) $order->get_total_refunded();
                $amount         = (float) $order->get_total() - $order_refunded;

                $total    += $amount;
                $refunded += $order_refunded;
                $count++;

                $paid_at = $order->get_date_paid();

                if (null === $paid_at) {
                    continue;
                }

                $paid_ts = $paid_at->getTimestamp();

                foreach ($series as $index => $bucket) {
                    // Match the movement chart's half-open intervals; the last
                    // interval includes its end so each payment is counted once.
                    $is_last = $index === count($series) - 1;

                    if ($paid_ts >= $bucket['start'] && ($is_last ? $paid_ts <= $bucket['end'] : $paid_ts < $bucket['end'])) {
                        $series[$index]['value'] += $amount;
                        break;
                    }
                }
            }

            $page++;
        } while (count($orders) === $per_page);

        return ['total' => $total, 'orders' => $count, 'refunded' => $refunded, 'buckets' => $series];
    }
}
