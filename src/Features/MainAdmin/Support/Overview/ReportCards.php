<?php

/** Report summaries owned by the free plugin. */
namespace ArraySubs\Features\MainAdmin\Support\Overview;

defined('ABSPATH') || exit;

class ReportCards
{
    /** Build current module-aware summaries; addons supply their own cards. */
    public static function get(array $payload, bool $refresh = false): array
    {
        $cards = [];

        if (arraysubs_has_module('Features\\MemberInsight\\')) {
            $cards[] = self::members();
        }

        if (arraysubs_has_module('Features\\AutomaticPayments\\')) {
            $gateways = Operations::snapshotGateways();
            $cards[] = [
                'id' => 'gateway-health',
                'title' => __('Gateway health & webhooks', 'arraysubs'),
                'description' => __('Current payment gateway readiness.', 'arraysubs'),
                'url' => admin_url('admin.php?page=arraysubs-mainadmin#/renewal-flow/gateway-logs'),
                'metrics' => [
                    ['label' => __('Registered', 'arraysubs'), 'value' => number_format_i18n($gateways['total'])],
                    ['label' => __('Enabled', 'arraysubs'), 'value' => number_format_i18n($gateways['enabled'])],
                    ['label' => __('Ready', 'arraysubs'), 'value' => number_format_i18n($gateways['ready'])],
                ],
                'footnote' => __('Open gateway health to review capabilities, webhook history, and processing results.', 'arraysubs'),
            ];
        }

        /**
         * Add module-owned report cards using the Home card contract.
         *
         * @param array $cards Core report cards.
         * @param array $payload Overview payload, including its UTC reporting range.
         * @param bool $refresh Whether caches should be rebuilt.
         */
        return array_values(apply_filters('arraysubs_overview_report_cards', $cards, $payload, $refresh));
    }

    private static function members(): array
    {
        global $wpdb;

        // Join real accounts so guest and deleted user IDs are not counted as members.
        $counts = $wpdb->get_row($wpdb->prepare(
            "SELECT COUNT(DISTINCT u.ID) AS members,
                COUNT(DISTINCT CASE WHEN p.post_status = %s THEN u.ID END) AS active_members
             FROM {$wpdb->users} u
             INNER JOIN {$wpdb->postmeta} pm ON pm.meta_key = %s AND CAST(pm.meta_value AS UNSIGNED) = u.ID
             INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
             WHERE p.post_type = %s AND p.post_status NOT IN ('trash', 'auto-draft')",
            'arraysubs-active', '_customer_id', 'arraysubs_data'
        ), ARRAY_A);

        $card = [
            'id' => 'members',
            'title' => __('Member insights', 'arraysubs'),
            'description' => __('Customer accounts with subscription records, across all time.', 'arraysubs'),
            'url' => admin_url('admin.php?page=arraysubs-mainadmin#/manage-members'),
            'metrics' => [],
            'footnote' => __('Explore member spending, yearly recurring value, orders, discounts, and refunds.', 'arraysubs'),
        ];

        if ($wpdb->last_error || !is_array($counts)) {
            $card['error'] = __('Member totals could not be loaded. Open member insights or refresh to try again.', 'arraysubs');
        } else {
            $card['metrics'] = [
                ['label' => __('Members', 'arraysubs'), 'value' => number_format_i18n((int) $counts['members'])],
                ['label' => __('With active subscriptions', 'arraysubs'), 'value' => number_format_i18n((int) $counts['active_members'])],
            ];
        }

        return $card;
    }
}
