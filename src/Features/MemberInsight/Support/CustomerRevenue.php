<?php

namespace ArraySubs\Features\MemberInsight\Support;

defined('ABSPATH') || exit;

use ArraySubs\Features\MainAdmin\Support\Overview\Money;

/** Current annual recurring run rate, shared by customer lists and reports. */
class CustomerRevenue
{
    /**
     * Calculate one page of customers together, using the dashboard's pricing rules.
     *
     * @param int[] $user_ids Registered customer IDs.
     * @return array<int, array<string, mixed>>
     */
    public static function forCustomers(array $user_ids): array
    {
        $user_ids = array_values(array_unique(array_filter(array_map('absint', $user_ids))));
        if (!$user_ids) {
            return [];
        }

        $totals = array_fill_keys($user_ids, []);
        $page = 1;
        do {
            $subscriptions = get_posts([
                'post_type'              => 'arraysubs_data',
                'post_status'            => 'arraysubs-active',
                'posts_per_page'         => 200,
                'paged'                  => $page++,
                'orderby'                => 'ID',
                'order'                  => 'ASC',
                'update_post_term_cache' => false,
                'meta_query'             => [[
                    'key'     => '_customer_id',
                    'value'   => $user_ids,
                    'compare' => 'IN',
                    'type'    => 'NUMERIC',
                ]],
            ]);

            foreach ($subscriptions as $post) {
                $subscription = arraysubs_get_subscription($post->ID);
                if (!$subscription) {
                    continue;
                }

                $meta = array_map(static fn($values) => $values[0] ?? '', get_post_meta($subscription->ID));
                if ((int) ($meta['_arraysubs_bundle_parent_subscription'] ?? 0) > 0) {
                    continue;
                }

                $yearly = Money::monthlyValue($meta) * 12;
                if ($yearly <= 0) {
                    continue;
                }

                $user_id = (int) ($meta['_customer_id'] ?? 0);
                if (!isset($totals[$user_id])) {
                    continue;
                }
                $currency = strtoupper((string) ($meta['_currency'] ?? '') ?: Money::currency());
                $totals[$user_id][$currency] = ($totals[$user_id][$currency] ?? 0.0) + $yearly;
            }
        } while (count($subscriptions) === 200);

        $results = [];
        foreach ($totals as $user_id => $currencies) {
            // Without exchange rates, adding different currencies would invent a total.
            $mixed = count($currencies) > 1;
            $currency = $mixed ? null : (array_key_first($currencies) ?: Money::currency());
            $yrr = $mixed ? null : Money::round(array_sum($currencies));
            $formatted = $mixed ? '—' : wc_price($yrr, ['currency' => $currency]);
            if (!$mixed && $currency !== Money::currency()) {
                $formatted .= ' ' . esc_html($currency);
            }

            $results[$user_id] = [
                'yrr'                => $yrr,
                'yrr_formatted'      => $formatted,
                'yrr_currency'       => $currency,
                'yrr_mixed_currency' => $mixed,
            ];
        }

        return $results;
    }
}
