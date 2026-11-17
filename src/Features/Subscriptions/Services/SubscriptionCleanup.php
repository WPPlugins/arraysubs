<?php

/**
 * Subscription Deletion Cleanup
 *
 * A subscription owns two classes of child records that live outside its own
 * post row: `arraysubs_sub_note` audit/timeline notes linked through
 * `_subscription_id`, and Action Scheduler rows whose first argument is the
 * subscription ID. WordPress cascades neither, so every permanently deleted
 * subscription used to leave both behind forever — orphan notes that still
 * surface in audit queries and pending renewal/reminder actions that fire
 * against a post that no longer exists.
 *
 * These child records are notes and scheduled jobs, not box/bundle child
 * subscriptions. Admin-list deletes intentionally keep those subscriptions;
 * their cascade runs only through arraysubs_delete_subscription().
 *
 * This service hooks `before_delete_post` rather than the plugin's own
 * `arraysubs_delete_subscription()` helper so the cleanup also covers
 * `wp_delete_post()`, WP-CLI, and any third-party deletion path.
 *
 * @package ArraySubs\Features\Subscriptions\Services
 */

namespace ArraySubs\Features\Subscriptions\Services;

defined('ABSPATH') || exit;

use ArraySubs\Supports\ActionScheduler;

/**
 * Removes the child records of a permanently deleted subscription.
 */
class SubscriptionCleanup
{
    /**
     * Enable auto-loading
     *
     * @var bool
     */
    public static $loadable = true;

    /**
     * Notes deleted per batch. Deletion goes through wp_delete_post() so the
     * note postmeta rows are cleaned correctly; batching keeps a subscription
     * with a very long timeline from building one huge ID array.
     */
    const NOTE_BATCH_SIZE = 200;

    /**
     * Hard stop for the batch loop so a pathological data set can never turn a
     * single delete into an unbounded request.
     */
    const MAX_NOTE_BATCHES = 50;

    /**
     * Guards against re-entry while our own wp_delete_post() calls run.
     *
     * @var bool
     */
    private static $cleaning = false;

    /**
     * Constructor
     */
    public function __construct()
    {
        add_action('before_delete_post', [$this, 'onSubscriptionDeleting'], 10, 2);
    }

    /**
     * Delete the child records of a subscription that is about to be removed.
     *
     * Runs before the post row disappears, so `_subscription_id` lookups and
     * the scheduler's action-id postmeta are both still resolvable.
     *
     * @param int           $post_id Post ID being deleted.
     * @param \WP_Post|null $post    Post object, when the caller supplied one.
     * @return void
     */
    public function onSubscriptionDeleting(int $post_id, $post = null): void
    {
        if (self::$cleaning) {
            return;
        }

        if (!$post instanceof \WP_Post) {
            $post = get_post($post_id);
        }

        if (!$post instanceof \WP_Post || 'arraysubs_data' !== $post->post_type) {
            return;
        }

        self::$cleaning = true;

        try {
            ActionScheduler::unscheduleAllForSubscription($post_id);

            $deleted_notes = $this->deleteSubscriptionNotes($post_id);

            /**
             * Fires after a deleted subscription's child records are removed.
             *
             * Extensions that store their own subscription-linked rows can
             * hook this to clean up in the same pass.
             *
             * @param int $post_id       Subscription ID being deleted.
             * @param int $deleted_notes Number of notes removed.
             */
            do_action('arraysubs_subscription_children_deleted', $post_id, $deleted_notes);
        } finally {
            self::$cleaning = false;
        }
    }

    /**
     * Delete every note linked to a subscription.
     *
     * Global notes carry `_subscription_id = 0` and are matched by no
     * subscription ID, so audit entries that belong to the store rather than
     * to one subscription are never touched.
     *
     * @param int $subscription_id Subscription ID.
     * @return int Number of notes deleted.
     */
    private function deleteSubscriptionNotes(int $subscription_id): int
    {
        if ($subscription_id <= 0) {
            return 0;
        }

        global $wpdb;

        $deleted = 0;

        for ($batch = 0; $batch < self::MAX_NOTE_BATCHES; $batch++) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Targeted child-record cleanup during deletion; WP_Query would need a meta_query over the same rows and prime caches for posts about to be removed.
            $note_ids = (array) $wpdb->get_col($wpdb->prepare(
                "SELECT p.ID
                 FROM {$wpdb->posts} p
                 INNER JOIN {$wpdb->postmeta} m
                    ON m.post_id = p.ID
                   AND m.meta_key = '_subscription_id'
                 WHERE p.post_type = 'arraysubs_sub_note'
                   AND CAST(m.meta_value AS UNSIGNED) = %d
                 ORDER BY p.ID ASC
                 LIMIT %d",
                $subscription_id,
                self::NOTE_BATCH_SIZE
            ));

            if (empty($note_ids)) {
                break;
            }

            $removed_this_batch = 0;

            foreach ($note_ids as $note_id) {
                $note_id = (int) $note_id;

                if ($note_id <= 0) {
                    continue;
                }

                // Belt and suspenders: never delete a row that is not a note
                // still pointing at this subscription, even if the batch
                // result went stale between the query and the delete.
                if ((int) get_post_meta($note_id, '_subscription_id', true) !== $subscription_id) {
                    continue;
                }

                if (function_exists('arraysubs_delete_subscription_note')) {
                    $removed = arraysubs_delete_subscription_note($note_id);
                } else {
                    $removed = (bool) wp_delete_post($note_id, true);
                }

                if ($removed) {
                    ++$deleted;
                    ++$removed_this_batch;
                }
            }

            // Nothing in the batch could be removed, so another pass would
            // return the same rows forever.
            if (0 === $removed_this_batch) {
                break;
            }
        }

        return $deleted;
    }
}
