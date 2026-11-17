<?php

/**
 * Database Migration
 *
 * Creates and manages the webhook events idempotency table.
 * Ensures webhook events are processed exactly once.
 *
 * @package ArraySubs\Features\AutomaticPayments\Services
 * @since 1.0.0
 */

namespace ArraySubs\Features\AutomaticPayments\Services;

defined('ABSPATH') || exit;

use ArraySubs\Supports\GatewayMetaStore;

/**
 * Database Migration Service
 */
class DatabaseMigration
{
    /**
     * Database version for migration tracking.
     *
     * @var string
     */
    const DB_VERSION = '1.0.2';

    /**
     * Option name for tracking migration version.
     *
     * @var string
     */
    const VERSION_OPTION = 'arraysubs_gateway_db_version';

    /**
     * Whether the webhook events table exists (cached per-request).
     *
     * @var bool|null
     */
    private static ?bool $table_exists = null;

    /**
     * Check whether the webhook events table exists.
     *
     * @return bool
     */
    public static function tableExists(): bool
    {
        if (null !== self::$table_exists) {
            return self::$table_exists;
        }

        global $wpdb;

        $table = $wpdb->prefix . 'arraysubs_webhook_events';

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        self::$table_exists = $wpdb->get_var(
            $wpdb->prepare('SHOW TABLES LIKE %s', $table)
        ) === $table;

        return self::$table_exists;
    }

    /**
     * Run migrations if needed.
     *
     * @return void
     */
    public static function maybeRunMigrations(): void
    {
        $current_version = get_option(self::VERSION_OPTION, '');

        self::maybeRunStripeSlugMigration();
        self::maybeRepairDuplicateGatewayMeta();

        if (self::DB_VERSION === $current_version) {
            return;
        }

        self::createWebhookEventsTable();

        update_option(self::VERSION_OPTION, self::DB_VERSION);
    }

    /**
     * One-shot closed-preview Stripe slug cleanup.
     *
     * @return void
     */
    private static function maybeRunStripeSlugMigration(): void
    {
        if (get_option('arraysubs_stripe_migration_v1_complete')) {
            return;
        }

        // This cleanup belonged to the closed Pro preview. A fresh free-only
        // installation must not delete similarly named data unless there is
        // concrete evidence that the legacy ArraySubs Stripe integration was
        // installed. Existing upgrade sites retain the exact old migration.
        if (! self::hasLegacyStripeMigrationData()) {
            update_option('arraysubs_stripe_migration_v1_complete', 'yes');
            return;
        }

        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->query(
            $wpdb->prepare(
                "UPDATE {$wpdb->postmeta} pm
                INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
                SET pm.meta_value = %s
                WHERE pm.meta_key IN ('_payment_gateway', '_payment_method')
                AND pm.meta_value = %s
                AND p.post_type IN ('arraysubs_data', 'shop_order', 'shop_order_placehold')",
                'stripe',
                'arraysubs_stripe'
            )
        );

        $hpos_order_meta_table = esc_sql($wpdb->prefix . 'wc_orders_meta');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $hpos_table_exists = $wpdb->get_var(
            $wpdb->prepare('SHOW TABLES LIKE %s', $hpos_order_meta_table)
        );

        if ($hpos_table_exists === $hpos_order_meta_table) {
            foreach (['_payment_gateway', '_payment_method'] as $meta_key) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                $wpdb->update(
                    $hpos_order_meta_table,
                    ['meta_value' => 'stripe'],
                    [
                        'meta_key'   => $meta_key,
                        'meta_value' => 'arraysubs_stripe',
                    ],
                    ['%s'],
                    ['%s', '%s']
                );
            }
        }

        delete_option('woocommerce_arraysubs_stripe_settings');

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->delete(
            $wpdb->usermeta,
            ['meta_key' => '_arraysubs_stripe_customer_id'],
            ['%s']
        );

        update_option('arraysubs_stripe_migration_v1_complete', 'yes');
    }

    /**
     * Detect data written by the retired ArraySubs Stripe preview gateway.
     *
     * @return bool
     */
    private static function hasLegacyStripeMigrationData(): bool
    {
        if (false !== get_option('woocommerce_arraysubs_stripe_settings', false)) {
            return true;
        }

        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $legacy_post_meta = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT meta_id FROM {$wpdb->postmeta}
                WHERE meta_key IN ('_payment_gateway', '_payment_method')
                AND meta_value = %s
                LIMIT 1",
                'arraysubs_stripe'
            )
        );

        if (! empty($legacy_post_meta)) {
            return true;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $legacy_user_meta = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT umeta_id FROM {$wpdb->usermeta} WHERE meta_key = %s LIMIT 1",
                '_arraysubs_stripe_customer_id'
            )
        );

        if (! empty($legacy_user_meta)) {
            return true;
        }

        $hpos_order_meta_table = esc_sql($wpdb->prefix . 'wc_orders_meta');

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $hpos_order_meta_table)) !== $hpos_order_meta_table) {
            return false;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return ! empty($wpdb->get_var(
            $wpdb->prepare(
                "SELECT id FROM {$hpos_order_meta_table}
                WHERE meta_key IN ('_payment_gateway', '_payment_method')
                AND meta_value = %s
                LIMIT 1",
                'arraysubs_stripe'
            )
        ));
    }

    /**
     * Repair legacy duplicate canonical gateway rows in bounded batches.
     *
     * The completion marker remains unset while any duplicate remains or a
     * locked subscription could not be repaired, so a later request retries
     * safely. Values are deliberately excluded from logs.
     *
     * @return void
     */
    private static function maybeRepairDuplicateGatewayMeta(): void
    {
        $completion_option = 'arraysubs_gateway_meta_dedupe_v1_complete';

        if (get_option($completion_option) || ! class_exists(GatewayMetaStore::class)) {
            return;
        }

        $managed_keys = GatewayMetaStore::managedKeys();

        $subscription_ids = self::findDuplicateGatewayMetaSubscriptions($managed_keys, 25);
        $had_error        = is_wp_error($subscription_ids);

        if (is_wp_error($subscription_ids)) {
            self::logDuplicateScanFailure($subscription_ids);
            $subscription_ids = [];
        }

        foreach ($subscription_ids as $subscription_id) {
            $result = GatewayMetaStore::repairDuplicates((int) $subscription_id, $managed_keys);

            if (is_wp_error($result)) {
                $had_error = true;
                self::logDuplicateRepairFailure((int) $subscription_id, $result);
            }
        }

        $remaining = self::findDuplicateGatewayMetaSubscriptions($managed_keys, 1);

        if (is_wp_error($remaining)) {
            $had_error = true;
            self::logDuplicateScanFailure($remaining);
            $remaining = [];
        }

        if (! $had_error && empty($remaining)) {
            update_option($completion_option, 'yes', false);
            return;
        }

        delete_option($completion_option);
    }

    /**
     * Find subscriptions containing duplicate rows for managed gateway keys.
     *
     * @param array $managed_keys Managed metadata keys.
     * @param int   $limit        Maximum subscription IDs to return.
     * @return int[]|\WP_Error Subscription IDs, or a safe query error.
     */
    private static function findDuplicateGatewayMetaSubscriptions(array $managed_keys, int $limit)
    {
        global $wpdb;

        if (empty($managed_keys) || $limit <= 0) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($managed_keys), '%s'));
        $query        = "SELECT pm.post_id
            FROM {$wpdb->postmeta} pm
            INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
            WHERE p.post_type = %s
            AND pm.meta_key IN ({$placeholders})
            GROUP BY pm.post_id
            HAVING COUNT(*) > COUNT(DISTINCT pm.meta_key)
            ORDER BY MIN(pm.meta_id) ASC
            LIMIT %d";
        $query_args = array_merge(['arraysubs_data'], $managed_keys, [$limit]);
        $prepared   = $wpdb->prepare($query, ...$query_args);

        if (! is_string($prepared) || '' === $prepared) {
            return new \WP_Error(
                'arraysubs_gateway_meta_duplicate_scan_failed',
                __('Could not prepare the duplicate gateway metadata scan.', 'arraysubs')
            );
        }

        $wpdb->last_error = '';

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
        $subscription_ids = $wpdb->get_col($prepared);

        if ('' !== (string) $wpdb->last_error) {
            return new \WP_Error(
                'arraysubs_gateway_meta_duplicate_scan_failed',
                __('Could not scan duplicate gateway metadata.', 'arraysubs')
            );
        }

        return array_values(array_filter(array_map('absint', (array) $subscription_ids)));
    }

    /**
     * Log a duplicate scan failure without exposing database error text.
     *
     * @param \WP_Error $error Safe scan error.
     * @return void
     */
    private static function logDuplicateScanFailure(\WP_Error $error): void
    {
        if (! function_exists('wc_get_logger')) {
            return;
        }

        wc_get_logger()->error(
            sprintf(
                'Could not scan duplicate gateway metadata (%s).',
                sanitize_key($error->get_error_code())
            ),
            ['source' => 'arraysubspro-gateway-meta']
        );
    }

    /**
     * Log a duplicate-repair failure without exposing stored gateway values.
     *
     * @param int       $subscription_id Subscription ID.
     * @param \WP_Error $error           Repair error.
     * @return void
     */
    private static function logDuplicateRepairFailure(int $subscription_id, \WP_Error $error): void
    {
        if (! function_exists('wc_get_logger')) {
            return;
        }

        wc_get_logger()->error(
            sprintf(
                'Could not repair duplicate gateway metadata for subscription #%1$d (%2$s).',
                $subscription_id,
                sanitize_key($error->get_error_code())
            ),
            ['source' => 'arraysubspro-gateway-meta']
        );
    }

    /**
     * Create the webhook events idempotency table.
     *
     * @return void
     */
    private static function createWebhookEventsTable(): void
    {
        global $wpdb;

        $table_name      = $wpdb->prefix . 'arraysubs_webhook_events';
        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE {$table_name} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			gateway_slug varchar(50) NOT NULL,
			event_id varchar(255) NOT NULL,
			event_type varchar(100) NOT NULL DEFAULT '',
			processed_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			UNIQUE KEY gateway_event (gateway_slug, event_id)
		) {$charset_collate};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);
    }

    /**
     * Clean up old webhook events (older than 30 days).
     * Called by the scheduled cleanup job.
     *
     * @return int Number of rows deleted.
     */
    public static function cleanupOldEvents(): int
    {
        if (! self::tableExists()) {
            return 0;
        }

        global $wpdb;

        $table    = $wpdb->prefix . 'arraysubs_webhook_events';
        $cutoff   = gmdate('Y-m-d H:i:s', time() - (30 * DAY_IN_SECONDS));

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $deleted = $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$table} WHERE processed_at < %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                $cutoff
            )
        );

        return (int) $deleted;
    }
}
