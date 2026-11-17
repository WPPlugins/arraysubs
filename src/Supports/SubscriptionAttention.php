<?php

/**
 * Subscription attention signals.
 *
 * One definition of "this subscription needs looking at", used both by the
 * overview dashboard's Action Center counts and by the `attention` filter on
 * the subscriptions list. Defining the rules once is what makes the number on
 * the dashboard equal the number of rows the link opens.
 *
 * @package ArraySubs\Supports
 */

namespace ArraySubs\Supports;

defined('ABSPATH') || exit;

class SubscriptionAttention
{
    /**
     * Cache key for the computed summary.
     *
     * @var string
     */
    private const CACHE_KEY = 'arraysubs_attention_summary';

    /**
     * Cache lifetime for the summary.
     *
     * Short enough that a subscription that stops needing attention drops off
     * the dashboard promptly, long enough that opening the list does not
     * re-run six full-table queries on every page of results.
     *
     * @var int
     */
    private const CACHE_TTL = 5 * MINUTE_IN_SECONDS;

    /**
     * Signal keys, ordered by how urgently they usually need a human.
     *
     * @return array<int, string>
     */
    public static function keys(): array
    {
        return [
            'overdue-renewal',
            'on-hold',
            'trial-ending',
            'scheduled-cancel',
            'stale-pending',
            'expiring',
        ];
    }

    /**
     * Labels and descriptions for the Action Center.
     *
     * @return array<string, array<string, string>>
     */
    public static function definitions(): array
    {
        return [
            'overdue-renewal' => [
                'label'       => __('Overdue or failed renewals', 'arraysubs'),
                'description' => __('Renewal payment did not complete on time.', 'arraysubs'),
                'tone'        => 'danger',
            ],
            'on-hold' => [
                'label'       => __('On-hold subscriptions', 'arraysubs'),
                'description' => __('Held by a failed payment or a manual hold.', 'arraysubs'),
                'tone'        => 'warning',
            ],
            'trial-ending' => [
                'label'       => __('Trials ending soon', 'arraysubs'),
                'description' => __('Trial ends within 7 days without a successful payment.', 'arraysubs'),
                'tone'        => 'notice',
            ],
            'scheduled-cancel' => [
                'label'       => __('Scheduled cancellations', 'arraysubs'),
                'description' => __('Cancellation completes at the end of the period.', 'arraysubs'),
                'tone'        => 'warning',
            ],
            'stale-pending' => [
                'label'       => __('Stale pending subscriptions', 'arraysubs'),
                'description' => __('Created 7 or more days ago and never activated.', 'arraysubs'),
                'tone'        => 'info',
            ],
            'expiring' => [
                'label'       => __('Expiring fixed-term', 'arraysubs'),
                'description' => __('Reaches its end date within 30 days.', 'arraysubs'),
                'tone'        => 'info',
            ],
        ];
    }

    /**
     * WP_Query arguments that select exactly the subscriptions tripping a signal.
     *
     * Returns an empty array for an unknown key so callers can treat "no rule"
     * as "no filter" rather than silently selecting everything.
     *
     * @param string $key Signal key.
     * @return array<string, mixed>
     */
    public static function queryArgs(string $key): array
    {
        $now   = gmdate('Y-m-d H:i:s');
        $week  = gmdate('Y-m-d H:i:s', time() + (7 * DAY_IN_SECONDS));
        $month = gmdate('Y-m-d H:i:s', time() + (30 * DAY_IN_SECONDS));
        $live  = ['arraysubs-active', 'arraysubs-trial'];

        switch ($key) {
            case 'overdue-renewal':
                return [
                    'post_status' => $live,
                    'meta_query'  => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- admin-only report filter.
                        [
                            'key'     => '_next_payment_date',
                            'value'   => $now,
                            'compare' => '<',
                            'type'    => 'DATETIME',
                        ],
                        [
                            'key'     => '_next_payment_date',
                            'value'   => '',
                            'compare' => '!=',
                        ],
                    ],
                ];

            case 'on-hold':
                return ['post_status' => ['arraysubs-on-hold']];

            case 'trial-ending':
                // A trial ends at its next payment date; a skip, pause or
                // charge notice moves that, while `_trial_end_date` keeps the
                // original end for reporting.
                return [
                    'post_status' => ['arraysubs-trial'],
                    'meta_query'  => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- admin-only report filter.
                        [
                            'key'     => '_next_payment_date',
                            'value'   => [$now, $week],
                            'compare' => 'BETWEEN',
                            'type'    => 'DATETIME',
                        ],
                    ],
                ];

            case 'scheduled-cancel':
                return [
                    'post_status' => $live,
                    'meta_query'  => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- admin-only report filter.
                        [
                            'key'     => '_cancellation_scheduled_date',
                            'value'   => $now,
                            'compare' => '>=',
                            'type'    => 'DATETIME',
                        ],
                    ],
                ];

            case 'stale-pending':
                return [
                    'post_status' => ['arraysubs-pending'],
                    'date_query'  => [
                        [
                            'column' => 'post_date_gmt',
                            'before' => gmdate('Y-m-d H:i:s', time() - (7 * DAY_IN_SECONDS)),
                        ],
                    ],
                ];

            case 'expiring':
                return [
                    'post_status' => $live,
                    'meta_query'  => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- admin-only report filter.
                        [
                            'key'     => '_end_date',
                            'value'   => [$now, $month],
                            'compare' => 'BETWEEN',
                            'type'    => 'DATETIME',
                        ],
                    ],
                ];

            default:
                return [];
        }
    }

    /**
     * Subscription IDs tripping one signal.
     *
     * @param string $key Signal key.
     * @return array<int, int>
     */
    public static function ids(string $key): array
    {
        $args = self::queryArgs($key);

        if (empty($args)) {
            return [];
        }

        $query = new \WP_Query(
            array_merge(
                $args,
                [
                    'post_type'              => 'arraysubs_data',
                    'fields'                 => 'ids',
                    'posts_per_page'         => -1,
                    'no_found_rows'          => true,
                    'ignore_sticky_posts'    => true,
                    'update_post_meta_cache' => false,
                    'update_post_term_cache' => false,
                ]
            )
        );

        return array_map('intval', $query->posts);
    }

    /**
     * Per-signal counts plus the de-duplicated total.
     *
     * A subscription commonly trips several signals at once — an on-hold
     * subscription is usually overdue too — so the headline is the size of the
     * union, not the sum of the counts.
     *
     * @return array{counts: array<string, int>, unique: int, ids: array<int, int>}
     */
    public static function summary(): array
    {
        $cached = get_transient(self::CACHE_KEY);

        if (is_array($cached) && isset($cached['counts'], $cached['unique'], $cached['ids'])) {
            return $cached;
        }

        $counts = [];
        $union  = [];

        foreach (self::keys() as $key) {
            $ids          = self::ids($key);
            $counts[$key] = count($ids);

            foreach ($ids as $id) {
                $union[$id] = true;
            }
        }

        $summary = [
            'counts' => $counts,
            'unique' => count($union),
            'ids'    => array_keys($union),
        ];

        set_transient(self::CACHE_KEY, $summary, self::CACHE_TTL);

        return $summary;
    }

    /**
     * Drop the cached summary.
     *
     * @return void
     */
    public static function flush(): void
    {
        delete_transient(self::CACHE_KEY);
    }

    /**
     * Merge a signal's rules into an existing query argument array.
     *
     * @param array<string, mixed> $args Existing query args.
     * @param string               $key  Signal key, or `all` for the union.
     * @return array<string, mixed>
     */
    public static function applyToQueryArgs(array $args, string $key): array
    {
        if ('all' === $key) {
            $ids = self::summary()['ids'];

            // An empty union must return nothing rather than everything, so a
            // healthy store does not present its whole subscription table as
            // needing attention.
            $args['post__in']    = empty($ids) ? [0] : $ids;
            $args['post_status'] = array_keys(\arraysubs_get_subscription_statuses());

            return $args;
        }

        $rules = self::queryArgs($key);

        if (empty($rules)) {
            return $args;
        }

        if (isset($rules['post_status'])) {
            $args['post_status'] = $rules['post_status'];
        }

        if (isset($rules['meta_query'])) {
            $existing = isset($args['meta_query']) && is_array($args['meta_query']) ? $args['meta_query'] : [];

            $args['meta_query'] = array_merge($existing, $rules['meta_query']); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- admin-only report filter.
        }

        if (isset($rules['date_query'])) {
            $existing = isset($args['date_query']) && is_array($args['date_query']) ? $args['date_query'] : [];

            $args['date_query'] = array_merge($existing, $rules['date_query']);
        }

        return $args;
    }
}
