<?php

/**
 * Subscription Address Repair
 *
 * Rebuilds address blobs that were destroyed before the storage fix landed.
 *
 * Addresses used to be written with a bare `update_post_meta()`, whose
 * `wp_unslash()` stripped the escaping backslash out of every `\"` the JSON
 * encoder emitted, and were then sanitized as a single text field, which
 * truncated the blob at the first `<` tag. Either one leaves a string that no
 * longer decodes, so the whole address reads back as empty.
 *
 * The parent order keeps each address field in its own column and is therefore
 * untouched by both faults, so it can restore what the blob lost.
 *
 * @package ArraySubs\Features\Subscriptions\Services
 */

namespace ArraySubs\Features\Subscriptions\Services;

defined('ABSPATH') || exit;

/**
 * One-shot repair pass over corrupted address meta.
 */
class AddressRepair
{
    /**
     * Option holding the meta_id the next batch resumes from.
     *
     * @var string
     */
    const CURSOR_OPTION = 'arraysubs_address_repair_cursor';

    /**
     * Option set once the whole table has been walked.
     *
     * @var string
     */
    const COMPLETE_OPTION = 'arraysubs_address_repair_complete';

    /**
     * Option holding the number of blobs rebuilt so far.
     *
     * @var string
     */
    const REPAIRED_OPTION = 'arraysubs_address_repair_count';

    /**
     * Meta rows inspected per batch.
     *
     * @var int
     */
    const BATCH_SIZE = 200;

    /**
     * Advance the repair by one batch.
     *
     * Bounded per request, and kept off the front end so a shop with a large
     * subscription table never pays for it on a customer page view.
     *
     * @return void
     */
    public static function maybeRepair(): void
    {
        if (get_option(self::COMPLETE_OPTION)) {
            return;
        }

        $is_cli = defined('WP_CLI') && WP_CLI;

        if (! is_admin() && ! wp_doing_cron() && ! $is_cli) {
            return;
        }

        $batch = self::runBatch((int) get_option(self::CURSOR_OPTION, 0), self::BATCH_SIZE);

        self::recordProgress($batch);
    }

    /**
     * Inspect one batch of address meta and repair what is unreadable.
     *
     * The cursor is passed in and handed back rather than read from the option
     * store, so a dry run can walk the whole table without moving the real one.
     *
     * @param int  $cursor  meta_id to resume after.
     * @param int  $limit   Meta rows to inspect.
     * @param bool $dry_run Report what would change without writing.
     * @return array{inspected:int, corrupt:int, repaired:int, cursor:int, done:bool}
     */
    public static function runBatch(int $cursor, int $limit, bool $dry_run = false): array
    {
        global $wpdb;

        $limit = max(1, $limit);

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT pm.meta_id, pm.post_id, pm.meta_key, pm.meta_value
                FROM {$wpdb->postmeta} pm
                INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
                WHERE pm.meta_key IN ('_billing_address', '_shipping_address')
                AND pm.meta_value != ''
                AND pm.meta_id > %d
                AND p.post_type = %s
                ORDER BY pm.meta_id ASC
                LIMIT %d",
                $cursor,
                'arraysubs_data',
                $limit
            )
        );

        $result = [
            'inspected' => 0,
            'corrupt'   => 0,
            'repaired'  => 0,
            'cursor'    => $cursor,
            'done'      => count($rows) < $limit,
        ];

        foreach ($rows as $row) {
            $result['inspected']++;
            $result['cursor'] = (int) $row->meta_id;

            if (! arraysubs_subscription_address_is_corrupt($row->meta_value)) {
                continue;
            }

            $result['corrupt']++;

            $subscription_id = (int) $row->post_id;
            $meta_key        = (string) $row->meta_key;

            if ($dry_run) {
                $rebuilt = arraysubs_subscription_address_from_parent_order($subscription_id, $meta_key);

                if (! empty(array_filter($rebuilt, static fn($value) => '' !== $value))) {
                    $result['repaired']++;
                }

                continue;
            }

            if (arraysubs_repair_subscription_address($subscription_id, $meta_key)) {
                $result['repaired']++;
            }
        }

        return $result;
    }

    /**
     * Walk every remaining batch in one go.
     *
     * @param bool $dry_run Report what would change without writing.
     * @return array{inspected:int, corrupt:int, repaired:int}
     */
    public static function runAll(bool $dry_run = false): array
    {
        $totals = [
            'inspected' => 0,
            'corrupt'   => 0,
            'repaired'  => 0,
        ];

        // A dry run always starts from the top: it changes nothing, so there is
        // no partial progress worth resuming.
        $cursor = $dry_run ? 0 : (int) get_option(self::CURSOR_OPTION, 0);

        do {
            $batch = self::runBatch($cursor, self::BATCH_SIZE, $dry_run);
            $cursor = $batch['cursor'];

            $totals['inspected'] += $batch['inspected'];
            $totals['corrupt']   += $batch['corrupt'];
            $totals['repaired']  += $batch['repaired'];

            if (! $dry_run) {
                self::recordProgress($batch);
            }
        } while (! $batch['done']);

        return $totals;
    }

    /**
     * Persist what a batch achieved and where the next one resumes.
     *
     * @param array{repaired:int, cursor:int, done:bool} $batch Batch result.
     * @return void
     */
    private static function recordProgress(array $batch): void
    {
        if ($batch['repaired'] > 0) {
            update_option(
                self::REPAIRED_OPTION,
                (int) get_option(self::REPAIRED_OPTION, 0) + $batch['repaired'],
                false
            );
        }

        if ($batch['done']) {
            update_option(self::COMPLETE_OPTION, 'yes', false);
            delete_option(self::CURSOR_OPTION);

            return;
        }

        update_option(self::CURSOR_OPTION, $batch['cursor'], false);
    }

    /**
     * Register `wp arraysubs repair-addresses`.
     *
     * @return void
     */
    public static function registerCliCommand(): void
    {
        if (! defined('WP_CLI') || ! WP_CLI) {
            return;
        }

        \WP_CLI::add_command(
            'arraysubs repair-addresses',
            static function ($args, $assoc_args) {
                $dry_run = isset($assoc_args['dry-run']);

                $totals = self::runAll($dry_run);

                \WP_CLI::log(sprintf('Inspected: %d', $totals['inspected']));
                \WP_CLI::log(sprintf('Corrupted: %d', $totals['corrupt']));

                $unrepairable = $totals['corrupt'] - $totals['repaired'];

                if ($unrepairable > 0) {
                    \WP_CLI::warning(
                        sprintf(
                            '%d corrupted address(es) have no parent order to rebuild from.',
                            $unrepairable
                        )
                    );
                }

                \WP_CLI::success(
                    $dry_run
                        ? sprintf('%d address(es) would be repaired.', $totals['repaired'])
                        : sprintf('%d address(es) repaired.', $totals['repaired'])
                );
            },
            [
                'shortdesc' => 'Rebuild subscription addresses whose stored JSON is unreadable.',
                'synopsis'  => [
                    [
                        'type'        => 'flag',
                        'name'        => 'dry-run',
                        'description' => 'Report what would be repaired without writing.',
                        'optional'    => true,
                    ],
                ],
            ]
        );
    }
}
