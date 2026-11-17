<?php

/**
 * Subscription Box — child subscriptions
 *
 * Every subscription product a customer puts inside a box gets its own
 * subscription record with a ZERO recurring amount, linked to the box's
 * subscription. This keeps per-product integrations working unchanged
 * (member access, feature entitlements, "has an active subscription for
 * product X" checks, reporting, third-party code keyed on subscription IDs)
 * while the box itself remains the single thing that is actually billed.
 *
 * Children are strictly parent-driven:
 *  - they never generate their own renewal invoices or orders;
 *  - they never schedule their own billing jobs;
 *  - their status, next payment date and payment counters mirror the box;
 *  - customers cannot act on them directly — the portal links back to the box.
 *
 * Non-subscription products inside a box stay plain zero-priced order items;
 * only subscription products get a child subscription.
 *
 * @package ArraySubs\Features\SubscriptionBox\Services
 */

namespace ArraySubs\Features\SubscriptionBox\Services;

use ArraySubs\Supports\ActionScheduler;

defined('ABSPATH') || exit;

/**
 * Creates and synchronises the zero-value child subscriptions of a box
 */
class ChildSubscriptions
{
    public static $loadable = true;

    /** Child subscription meta: the box subscription that owns it. */
    public const META_PARENT = '_arraysubs_box_parent_subscription';

    /** Box subscription meta: JSON list of its child subscription IDs. */
    public const META_CHILDREN = '_arraysubs_box_child_subscriptions';

    /** Guards status mirroring against re-entrancy. */
    private static $syncing = false;

    public function __construct()
    {
        // Children are created once the order is fully persisted. The box
        // subscription itself can be created from `woocommerce_new_order`,
        // which fires mid-save — the child line items are not reliably
        // readable back yet at that moment — so creation is deferred to the
        // settled points below and made idempotent instead.
        add_action('woocommerce_checkout_order_processed', [$this, 'ensureChildSubscriptionsForOrder'], 20);
        add_action('woocommerce_store_api_checkout_order_processed', [$this, 'ensureChildSubscriptionsFromOrderObject'], 20);
        // Safety net for gateway/admin paths that skip the checkout actions.
        add_action('arraysubs_order_paid', [$this, 'ensureChildSubscriptionsForOrder'], 5);

        // Children never bill on their own. The externally-billed gate covers
        // every invoice/charge path (including the overdue sweep and early
        // renew); the invoice filter is kept as a second, earlier line.
        add_filter('arraysubs_subscription_externally_billed', [$this, 'markChildExternallyBilled'], 10, 2);
        add_filter('arraysubs_should_generate_renewal_invoice', [$this, 'blockChildRenewalInvoice'], 10, 2);

        // Mirror the box's lifecycle onto its children.
        add_action('arraysubs_data_status_changed', [$this, 'mirrorStatus'], 20, 3);
        add_action('arraysubs_renewal_payment_complete', [$this, 'mirrorRenewalPayment'], 20, 2);
        add_action('arraysubs_manual_payment_recorded', [$this, 'mirrorRenewalPayment'], 20, 2);
        add_filter(
            'arraysubs_subscription_history_includes_order',
            [$this, 'includeParentOrderInChildHistory'],
            10,
            3
        );
        add_filter(
            'arraysubs_subscription_owns_order_charge',
            [$this, 'preventChildOrderChargeOwnership'],
            10,
            3
        );

        // Customers manage a box, never its children directly.
        add_filter('arraysubs_customer_subscription_actions_locked', [$this, 'lockChildActions'], 10, 2);
        add_filter('arraysubs_can_customer_cancel', [$this, 'denyChildCustomerAction'], 10, 2);
        add_filter('arraysubs_can_customer_reactivate', [$this, 'denyChildCustomerAction'], 10, 2);

        // Server-side guard: reject customer-initiated writes to a child.
        add_filter('rest_request_before_callbacks', [$this, 'guardChildRestWrites'], 10, 3);

        // Deletion cascades only through arraysubs_delete_subscription(), which
        // fires arraysubs_before_delete_subscription. Admin-list deletes use WP
        // REST with force and intentionally retain box children; they remain
        // visible in customer/admin lists while pointing at the deleted parent.
        // Switching away from a box plan releases children through the hooks below.
        add_action('arraysubs_before_delete_subscription', [$this, 'deleteChildrenWithParent'], 10, 2);
        add_action('arraysubs_plan_switch_completed', [$this, 'releaseChildrenOnSwitchAway'], 20);
        add_action('arraysubs_pending_switch_applied', [$this, 'releaseChildrenOnSwitchAway'], 20);
    }

    /**
     * Delete a box's child subscriptions along with the box itself.
     *
     * Runs on `arraysubs_before_delete_subscription`, i.e. while the parent
     * post (and therefore META_CHILDREN) is still readable.
     *
     * @param int  $subscription_id Box subscription being deleted.
     * @param bool $force_delete    Whether the parent is permanently deleted.
     */
    public function deleteChildrenWithParent($subscription_id, $force_delete = false): void
    {
        $subscription_id = absint($subscription_id);

        // Never cascade sideways from one child to another.
        if ($subscription_id <= 0 || self::isChild($subscription_id)) {
            return;
        }

        $child_ids = self::getChildIds($subscription_id);
        if (empty($child_ids)) {
            return;
        }

        foreach ($child_ids as $child_id) {
            // META_CHILDREN is a stored list and can go stale; only ever touch a
            // record that still points back at this parent.
            if (self::getParentId($child_id) !== $subscription_id) {
                continue;
            }

            $this->unscheduleChildJobs($child_id);

            if (function_exists('arraysubs_delete_subscription')) {
                arraysubs_delete_subscription($child_id, (bool) $force_delete);
                continue;
            }

            wp_delete_post($child_id, (bool) $force_delete);
        }

        delete_post_meta($subscription_id, self::META_CHILDREN);
    }

    /**
     * Cancel and unlink children when a subscription switches off a box.
     *
     * `OrderHooks::maybeClearContentsOnSwitch()` (priority 10) drops the frozen
     * contents so renewals stop reproducing them; this runs afterwards and
     * retires the child records themselves. Children are cancelled rather than
     * deleted: a plan switch is live billing history worth keeping.
     *
     * @param int $subscription_id Subscription that completed a plan switch.
     */
    public function releaseChildrenOnSwitchAway($subscription_id): void
    {
        $subscription_id = absint($subscription_id);
        if ($subscription_id <= 0) {
            return;
        }

        // Box → box switch: the new contents were rebuilt by the switch itself.
        $product_id = absint(get_post_meta($subscription_id, '_product_id', true));
        if ($product_id > 0 && BoxConfig::isBoxProduct($product_id)) {
            return;
        }

        $child_ids = self::getChildIds($subscription_id);
        if (empty($child_ids)) {
            return;
        }

        foreach ($child_ids as $child_id) {
            if (self::getParentId($child_id) !== $subscription_id) {
                continue;
            }

            $this->unscheduleChildJobs($child_id);

            if (get_post_status($child_id) !== 'arraysubs-cancelled') {
                wp_update_post([
                    'ID'          => $child_id,
                    'post_status' => 'arraysubs-cancelled',
                ]);
                // Same terminal-state handling mirrorStatus() applies.
                update_post_meta($child_id, '_next_payment_date', '');
                update_post_meta($child_id, '_cancelled_date', current_time('mysql', true));
            }

            delete_post_meta($child_id, self::META_PARENT);
        }

        delete_post_meta($subscription_id, self::META_CHILDREN);
    }

    /**
     * Whether a subscription is a box child.
     */
    public static function isChild(int $subscription_id): bool
    {
        return $subscription_id > 0
            && (int) get_post_meta($subscription_id, self::META_PARENT, true) > 0;
    }

    /**
     * The box subscription that owns a child (0 when not a child).
     */
    public static function getParentId(int $subscription_id): int
    {
        return (int) get_post_meta($subscription_id, self::META_PARENT, true);
    }

    /**
     * Include a parent-billed renewal in a box child's read-only history.
     *
     * @param bool      $include_order   Whether core validated a direct relationship.
     * @param \WC_Order $order           Candidate order.
     * @param int       $subscription_id Candidate child subscription ID.
     * @return bool
     */
    public function includeParentOrderInChildHistory($include_order, $order, $subscription_id): bool
    {
        if ($include_order) {
            return true;
        }

        $subscription_id = absint($subscription_id);
        $parent_id = self::getParentId($subscription_id);
        if (
            !$order instanceof \WC_Order
            || $parent_id <= 0
            || !in_array($subscription_id, self::getChildIds($parent_id), true)
            || !function_exists('arraysubs_order_belongs_to_subscription')
            || !function_exists('arraysubs_subscription_matches_order_customer')
            || !arraysubs_subscription_matches_order_customer($order, $subscription_id)
            || !arraysubs_subscription_matches_order_customer($order, $parent_id)
        ) {
            return false;
        }

        return arraysubs_order_belongs_to_subscription($order, $parent_id);
    }

    /**
     * Keep a zero-value box child from owning its parent's billed amount.
     *
     * @param bool      $owns_charge     Whether core found direct order linkage.
     * @param \WC_Order $order           Candidate order.
     * @param int       $subscription_id Subscription ID.
     * @return bool
     */
    public function preventChildOrderChargeOwnership($owns_charge, $order, $subscription_id): bool
    {
        return (bool) $owns_charge && !self::isChild(absint($subscription_id));
    }

    /**
     * Child subscription IDs of a box subscription.
     *
     * @return int[]
     */
    public static function getChildIds(int $subscription_id): array
    {
        $raw = get_post_meta($subscription_id, self::META_CHILDREN, true);
        $ids = is_string($raw) && $raw !== '' ? json_decode($raw, true) : $raw;

        if (!is_array($ids)) {
            return [];
        }

        return array_values(array_filter(array_map('absint', $ids)));
    }

    /**
     * Store API variant: the hook passes the order object.
     *
     * @param \WC_Order $order Order object.
     */
    public function ensureChildSubscriptionsFromOrderObject($order): void
    {
        if ($order instanceof \WC_Order) {
            $this->ensureChildSubscriptionsForOrder($order->get_id());
        }
    }

    /**
     * Create the child subscriptions for every box line in an order.
     * Idempotent: safe to call from several lifecycle points.
     *
     * @param int $order_id Order ID.
     */
    public function ensureChildSubscriptionsForOrder($order_id): void
    {
        $order_id = absint($order_id);

        if ($order_id <= 0) {
            return;
        }

        if (!$this->acquireCheckoutCreationLock($order_id)) {
            $this->reportChildCreationFailure(
                $order_id,
                new \WP_Error(
                    'arraysubs_box_child_creation_lock_timeout',
                    __('Subscription box children are already being processed.', 'arraysubs')
                )
            );
            return;
        }

        try {
            // The checkout callbacks run after WooCommerce has persisted the
            // order. Reload only after acquiring the shared order lock so a
            // waiter cannot act on stale HPOS meta or item objects.
            $order = wc_get_order($order_id);

            if (!$order instanceof \WC_Order) {
                $this->reportChildCreationFailure(
                    $order_id,
                    new \WP_Error(
                        'arraysubs_box_child_creation_order_missing',
                        __('The subscription box order is no longer available.', 'arraysubs')
                    )
                );
                return;
            }

            $order->read_meta_data(true);
            $order->get_items('line_item');
            $result = $this->ensureChildSubscriptionsForOrderLocked($order);

            if (is_wp_error($result)) {
                $this->reportChildCreationFailure($order_id, $result);
            }
        } catch (\Throwable $exception) {
            $this->reportChildCreationFailure(
                $order_id,
                new \WP_Error(
                    'arraysubs_box_child_creation_unexpected_failure',
                    __('Subscription box children could not be completed.', 'arraysubs')
                )
            );
        } finally {
            ActionScheduler::releaseLock(
                ActionScheduler::HOOK_CHECKOUT_SUBSCRIPTION_CREATION,
                [$order_id]
            );
        }
    }

    /**
     * Process every box relationship while the shared checkout lock is held.
     *
     * @param \WC_Order $order Fresh persisted order.
     * @return true|\WP_Error True on success or a fail-closed error.
     */
    private function ensureChildSubscriptionsForOrderLocked(\WC_Order $order)
    {
        $subscription_ids = $order->get_meta('_subscription_ids', true);
        $subscription_ids = is_array($subscription_ids)
            ? array_values(array_unique(array_filter(array_map('absint', $subscription_ids))))
            : [];

        if (empty($subscription_ids)) {
            return true;
        }

        $items = array_values(array_filter(
            $order->get_items('line_item'),
            static fn($item): bool => $item instanceof \WC_Order_Item_Product
        ));
        $box_items = array_values(array_filter(
            $items,
            static fn(\WC_Order_Item_Product $item): bool =>
                '' !== (string) $item->get_meta(BoxConfig::META_CONTENTS, true)
        ));
        $candidates = [];

        foreach ($subscription_ids as $candidate_id) {
            clean_post_cache($candidate_id);

            if (
                self::isChild($candidate_id)
                || !$this->subscriptionBelongsToOrder($candidate_id, $order)
            ) {
                continue;
            }

            $product_id = absint(get_post_meta($candidate_id, '_product_id', true));

            if ($product_id > 0 && BoxConfig::isBoxProduct($product_id)) {
                $candidates[$candidate_id] = $this->subscriptionPurchasableKey($candidate_id);
            }
        }

        if (empty($box_items)) {
            return empty($candidates)
                ? true
                : new \WP_Error(
                    'arraysubs_box_orphaned_parent_subscription',
                    __('The order contains an unclaimed subscription box.', 'arraysubs')
                );
        }

        $claimed_ids = [];
        $unlinked_items = [];

        foreach ($box_items as $item) {
            $candidate_id = $this->orderItemSubscriptionId($item);

            if ($candidate_id <= 0) {
                $unlinked_items[] = $item;
                continue;
            }

            if (
                !isset($candidates[$candidate_id])
                || $candidates[$candidate_id] !== $this->orderItemPurchasableKey($item)
                || isset($claimed_ids[$candidate_id])
            ) {
                return new \WP_Error(
                    'arraysubs_box_ambiguous_parent_item',
                    __('The subscription box order relationship is ambiguous.', 'arraysubs')
                );
            }

            $claimed_ids[$candidate_id] = $item;
        }

        $candidate_groups = [];
        foreach ($candidates as $candidate_id => $purchasable_key) {
            if (!isset($claimed_ids[$candidate_id])) {
                $candidate_groups[$purchasable_key][] = $candidate_id;
            }
        }

        $item_groups = [];
        foreach ($unlinked_items as $item) {
            $item_groups[$this->orderItemPurchasableKey($item)][] = $item;
        }

        foreach ($candidate_groups as $purchasable_key => $matching_candidate_ids) {
            $matching_items = $item_groups[$purchasable_key] ?? [];

            if (1 !== count($matching_candidate_ids) || 1 !== count($matching_items)) {
                return new \WP_Error(
                    empty($matching_items)
                        ? 'arraysubs_box_orphaned_parent_subscription'
                        : 'arraysubs_box_ambiguous_parent_match',
                    __('The subscription box order cannot be recovered unambiguously.', 'arraysubs')
                );
            }

            $candidate_id = absint($matching_candidate_ids[0]);
            $claimed_ids[$candidate_id] = $matching_items[0];
        }

        if (!empty(array_diff(array_keys($candidates), array_keys($claimed_ids)))) {
            return new \WP_Error(
                'arraysubs_box_orphaned_parent_subscription',
                __('The order contains an unclaimed subscription box.', 'arraysubs')
            );
        }

        if (count($box_items) > 1) {
            foreach ($box_items as $item) {
                if ('' === (string) $item->get_meta('_arraysubs_box_parent_key', true)) {
                    return new \WP_Error(
                        'arraysubs_box_ambiguous_parent_key',
                        __('The subscription box item relationship is ambiguous.', 'arraysubs')
                    );
                }
            }
        }

        // The mapping above is read-only. Persist only after every parent is
        // accounted for, so an ambiguity never leaves a partial repair.
        foreach ($claimed_ids as $subscription_id => $item) {
            if (!$this->linkOrderItem($item, absint($subscription_id))) {
                return new \WP_Error(
                    'arraysubs_box_parent_item_link_failed',
                    __('The subscription box order item could not be linked.', 'arraysubs')
                );
            }

            if (
                !function_exists('arraysubs_link_subscription_to_parent_order')
                || !arraysubs_link_subscription_to_parent_order($order, absint($subscription_id))
            ) {
                return new \WP_Error(
                    'arraysubs_box_parent_order_link_failed',
                    __('The subscription box order could not be linked.', 'arraysubs')
                );
            }

            $result = $this->createChildSubscriptionsLocked(
                absint($subscription_id),
                $item,
                $order,
                $items
            );

            if (is_wp_error($result)) {
                return $result;
            }
        }

        return true;
    }

    /**
     * Create one zero-value subscription per subscription product inside the box.
     *
     * @param int                    $subscription_id Box subscription ID.
     * @param int                    $order_id        Parent order ID.
     * @param \WC_Order_Item_Product $item            The box order line.
     * @param \WC_Order|null         $order           Loaded order (optional).
     */
    public function createChildSubscriptions($subscription_id, $order_id, $item, $order = null): void
    {
        unset($subscription_id, $item, $order);
        $this->ensureChildSubscriptionsForOrder($order_id);
    }

    /**
     * Reconcile and create the children of one box under the order lock.
     *
     * @param int                      $subscription_id Box subscription ID.
     * @param \WC_Order_Item_Product   $parent_item     Box order line.
     * @param \WC_Order                $order           Fresh order.
     * @param \WC_Order_Item_Product[] $order_items     Fresh order lines.
     * @return true|\WP_Error True on success or a fail-closed error.
     */
    private function createChildSubscriptionsLocked(
        int $subscription_id,
        \WC_Order_Item_Product $parent_item,
        \WC_Order $order,
        array $order_items
    ) {
        $parent_key = (string) $parent_item->get_meta('_arraysubs_box_parent_key', true);
        $expected_items = [];

        foreach ($order_items as $child_item) {
            if (
                'yes' !== (string) $child_item->get_meta('_arraysubs_box_child', true)
                || (
                    '' !== $parent_key
                    && $parent_key !== (string) $child_item->get_meta('_arraysubs_box_parent_key', true)
                )
            ) {
                continue;
            }

            $check_id = $child_item->get_variation_id() > 0
                ? $child_item->get_variation_id()
                : $child_item->get_product_id();

            if (
                function_exists('arraysubs_is_subscription_product')
                && arraysubs_is_subscription_product($check_id)
            ) {
                if ($child_item->get_id() <= 0) {
                    return new \WP_Error(
                        'arraysubs_box_unpersisted_child_item',
                        __('A subscription box child item is not persisted.', 'arraysubs')
                    );
                }

                $expected_items[] = $child_item;
            }
        }

        clean_post_cache($subscription_id);
        $listed_ids = array_values(array_unique(self::getChildIds($subscription_id)));
        $candidate_ids = $listed_ids;

        foreach ($expected_items as $child_item) {
            $item_subscription_id = $this->orderItemSubscriptionId($child_item);

            if ($item_subscription_id > 0) {
                $candidate_ids[] = $item_subscription_id;
            }
        }

        $reverse_ids = get_posts([
            'post_type'      => 'arraysubs_data',
            'post_status'    => 'any',
            'posts_per_page' => -1,
            'fields'         => 'ids',
            'orderby'        => 'ID',
            'order'          => 'ASC',
            'no_found_rows'  => true,
            'cache_results'  => false,
            'meta_query'     => [
                [
                    'key'     => self::META_PARENT,
                    'value'   => $subscription_id,
                    'compare' => '=',
                    'type'    => 'NUMERIC',
                ],
            ],
        ]);
        $candidate_ids = array_values(array_unique(array_filter(array_map(
            'absint',
            array_merge($candidate_ids, (array) $reverse_ids)
        ))));
        $candidates = [];

        foreach ($candidate_ids as $candidate_id) {
            clean_post_cache($candidate_id);

            if (!$this->isValidChildSubscription(
                $candidate_id,
                $subscription_id,
                $order
            )) {
                return new \WP_Error(
                    'arraysubs_box_invalid_child_relationship',
                    __('A subscription box child relationship is invalid.', 'arraysubs')
                );
            }

            $candidates[$candidate_id] = $this->subscriptionPurchasableKey($candidate_id);
        }

        $resolved_by_item = [];
        $claimed_ids = [];
        $unlinked_items = [];

        foreach ($expected_items as $child_item) {
            $item_id = $child_item->get_id();
            $candidate_id = $this->orderItemSubscriptionId($child_item);

            if ($candidate_id <= 0) {
                $unlinked_items[] = $child_item;
                continue;
            }

            if (
                !isset($candidates[$candidate_id])
                || $candidates[$candidate_id] !== $this->orderItemPurchasableKey($child_item)
                || isset($claimed_ids[$candidate_id])
            ) {
                return new \WP_Error(
                    'arraysubs_box_ambiguous_child_item',
                    __('A subscription box child item relationship is ambiguous.', 'arraysubs')
                );
            }

            $resolved_by_item[$item_id] = $candidate_id;
            $claimed_ids[$candidate_id] = true;
        }

        $candidate_groups = [];
        foreach ($candidates as $candidate_id => $purchasable_key) {
            if (!isset($claimed_ids[$candidate_id])) {
                $candidate_groups[$purchasable_key][] = $candidate_id;
            }
        }

        $item_groups = [];
        foreach ($unlinked_items as $child_item) {
            $item_groups[$this->orderItemPurchasableKey($child_item)][] = $child_item;
        }

        foreach ($candidate_groups as $purchasable_key => $matching_candidate_ids) {
            $matching_items = $item_groups[$purchasable_key] ?? [];

            if (1 !== count($matching_candidate_ids) || 1 !== count($matching_items)) {
                return new \WP_Error(
                    empty($matching_items)
                        ? 'arraysubs_box_orphaned_child_subscription'
                        : 'arraysubs_box_ambiguous_child_match',
                    __('Subscription box children cannot be recovered unambiguously.', 'arraysubs')
                );
            }

            $candidate_id = absint($matching_candidate_ids[0]);
            $item_id = $matching_items[0]->get_id();
            $resolved_by_item[$item_id] = $candidate_id;
            $claimed_ids[$candidate_id] = true;
        }

        if (!empty(array_diff(array_keys($candidates), array_keys($claimed_ids)))) {
            return new \WP_Error(
                'arraysubs_box_orphaned_child_subscription',
                __('The subscription box has an unclaimed child subscription.', 'arraysubs')
            );
        }

        if ($this->hasOrphanedChildCandidate(
            $subscription_id,
            $order,
            $expected_items,
            array_keys($candidates),
            $order_items
        )) {
            return new \WP_Error(
                'arraysubs_box_orphaned_child_candidate',
                __('The subscription box has an incomplete child subscription.', 'arraysubs')
            );
        }

        $created_ids = [];

        foreach ($expected_items as $child_item) {
            $item_id = $child_item->get_id();
            $child_subscription_id = absint($resolved_by_item[$item_id] ?? 0);

            if ($child_subscription_id <= 0) {
                $child_subscription_id = $this->createChildSubscription(
                    $subscription_id,
                    $order,
                    $child_item,
                    absint($child_item->get_product_id()),
                    absint($child_item->get_variation_id())
                );

                if ($child_subscription_id <= 0) {
                    return new \WP_Error(
                        'arraysubs_box_child_creation_failed',
                        __('A subscription box child could not be created.', 'arraysubs')
                    );
                }

                $created_ids[] = $child_subscription_id;
                $resolved_by_item[$item_id] = $child_subscription_id;
            }

            update_post_meta($child_subscription_id, self::META_PARENT, $subscription_id);
            update_post_meta($child_subscription_id, '_arraysubs_box_included', 'yes');

            if (
                absint(get_post_meta($child_subscription_id, self::META_PARENT, true)) !== $subscription_id
                || 'yes' !== get_post_meta($child_subscription_id, '_arraysubs_box_included', true)
                || !$this->linkOrderItem($child_item, $child_subscription_id)
                || !function_exists('arraysubs_link_subscription_to_parent_order')
                || !arraysubs_link_subscription_to_parent_order($order, $child_subscription_id)
            ) {
                return new \WP_Error(
                    'arraysubs_box_child_link_failed',
                    __('A subscription box child relationship could not be saved.', 'arraysubs')
                );
            }
        }

        $child_ids = [];
        foreach ($expected_items as $child_item) {
            $child_ids[] = absint($resolved_by_item[$child_item->get_id()] ?? 0);
        }
        $child_ids = array_values(array_filter($child_ids));

        if (empty($child_ids)) {
            if (!empty($listed_ids)) {
                return new \WP_Error(
                    'arraysubs_box_orphaned_child_subscription',
                    __('The subscription box has an unclaimed child subscription.', 'arraysubs')
                );
            }

            return true;
        }

        if ($listed_ids !== $child_ids) {
            update_post_meta($subscription_id, self::META_CHILDREN, wp_json_encode($child_ids));
            clean_post_cache($subscription_id);
        }

        if (self::getChildIds($subscription_id) !== $child_ids) {
            return new \WP_Error(
                'arraysubs_box_child_index_failed',
                __('Subscription box children could not be indexed.', 'arraysubs')
            );
        }

        if (!empty($created_ids)) {
            /**
             * Fires after a box's child subscriptions have been created.
             *
             * @param int   $subscription_id Box subscription ID.
             * @param int[] $child_ids       Complete child subscription IDs.
             * @param int   $order_id        Parent order ID.
             */
            do_action(
                'arraysubs_box_child_subscriptions_created',
                $subscription_id,
                $child_ids,
                $order->get_id()
            );
        }

        return true;
    }

    /**
     * Detect a zero-value, unowned child candidate left by an interruption.
     *
     * @param int                      $parent_subscription_id Parent box ID.
     * @param \WC_Order                $order                  Parent order.
     * @param \WC_Order_Item_Product[] $expected_items         Expected child lines.
     * @param int[]                    $known_child_ids         Valid child IDs.
     * @param \WC_Order_Item_Product[] $order_items             All order lines.
     * @return bool True when creating another child would be unsafe.
     */
    private function hasOrphanedChildCandidate(
        int $parent_subscription_id,
        \WC_Order $order,
        array $expected_items,
        array $known_child_ids,
        array $order_items
    ): bool {
        if (empty($expected_items)) {
            return false;
        }

        $expected_keys = [];
        foreach ($expected_items as $item) {
            $expected_keys[$this->orderItemPurchasableKey($item)] = true;
        }

        $owned_ids = [$parent_subscription_id];
        foreach ($order_items as $item) {
            $owner_id = $this->orderItemSubscriptionId($item);
            if ($owner_id > 0) {
                $owned_ids[] = $owner_id;
            }
        }
        $ignored_ids = array_fill_keys(array_merge($owned_ids, $known_child_ids), true);
        $parent_order_ids = get_posts([
            'post_type'      => 'arraysubs_data',
            'post_status'    => 'any',
            'posts_per_page' => -1,
            'fields'         => 'ids',
            'no_found_rows'  => true,
            'cache_results'  => false,
            'meta_query'     => [
                [
                    'key'     => '_parent_order_id',
                    'value'   => $order->get_id(),
                    'compare' => '=',
                    'type'    => 'NUMERIC',
                ],
            ],
        ]);

        foreach ($parent_order_ids as $candidate_id) {
            $candidate_id = absint($candidate_id);

            if (isset($ignored_ids[$candidate_id])) {
                continue;
            }

            clean_post_cache($candidate_id);

            if (
                !$this->subscriptionBelongsToOrder($candidate_id, $order)
                || absint(get_post_meta($candidate_id, self::META_PARENT, true)) > 0
                || absint(get_post_meta($candidate_id, '_arraysubs_bundle_parent_subscription', true)) > 0
                || 0.0 !== (float) get_post_meta($candidate_id, '_subscription_price', true)
                || 0.0 !== (float) get_post_meta($candidate_id, '_recurring_amount', true)
            ) {
                continue;
            }

            if (isset($expected_keys[$this->subscriptionPurchasableKey($candidate_id)])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Validate a persisted box child against its canonical parent and order.
     */
    private function isValidChildSubscription(
        int $child_subscription_id,
        int $parent_subscription_id,
        \WC_Order $order
    ): bool {
        return self::getParentId($child_subscription_id) === $parent_subscription_id
            && $this->subscriptionBelongsToOrder($child_subscription_id, $order)
            && 0.0 === (float) get_post_meta($child_subscription_id, '_subscription_price', true)
            && 0.0 === (float) get_post_meta($child_subscription_id, '_recurring_amount', true);
    }

    /**
     * Verify that a subscription belongs to this exact order and customer.
     */
    private function subscriptionBelongsToOrder(int $subscription_id, \WC_Order $order): bool
    {
        return function_exists('arraysubs_get_subscription')
            && arraysubs_get_subscription($subscription_id) instanceof \WP_Post
            && absint(get_post_meta($subscription_id, '_parent_order_id', true)) === $order->get_id()
            && function_exists('arraysubs_subscription_matches_order_customer')
            && arraysubs_subscription_matches_order_customer($order, $subscription_id);
    }

    /**
     * Read a persisted order item's subscription owner.
     */
    private function orderItemSubscriptionId(\WC_Order_Item_Product $item): int
    {
        return $item->get_id() > 0
            ? absint(wc_get_order_item_meta($item->get_id(), '_subscription_id', true))
            : 0;
    }

    /**
     * Persist and verify an order item's subscription owner.
     */
    private function linkOrderItem(\WC_Order_Item_Product $item, int $subscription_id): bool
    {
        if ($item->get_id() <= 0 || $subscription_id <= 0) {
            return false;
        }

        if ($this->orderItemSubscriptionId($item) === $subscription_id) {
            return true;
        }

        $item->update_meta_data('_subscription_id', $subscription_id);

        try {
            $item->save_meta_data();
        } catch (\Throwable $exception) {
            return false;
        }

        return $this->orderItemSubscriptionId($item) === $subscription_id;
    }

    /**
     * Exact product and variation identity for an order item.
     */
    private function orderItemPurchasableKey(\WC_Order_Item_Product $item): string
    {
        return absint($item->get_product_id()) . ':' . absint($item->get_variation_id());
    }

    /**
     * Exact product and variation identity for a subscription.
     */
    private function subscriptionPurchasableKey(int $subscription_id): string
    {
        return absint(get_post_meta($subscription_id, '_product_id', true))
            . ':' . absint(get_post_meta($subscription_id, '_variation_id', true));
    }

    /**
     * Acquire the shared order-scoped checkout lock with the core timeout.
     */
    private function acquireCheckoutCreationLock(int $order_id): bool
    {
        $timeout_ms = (int) apply_filters(
            'arraysubs_checkout_creation_lock_timeout_ms',
            30000,
            $order_id
        );
        $timeout_ms = max(0, min(30000, $timeout_ms));
        $deadline = microtime(true) + ($timeout_ms / 1000);

        do {
            if (ActionScheduler::acquireLock(
                ActionScheduler::HOOK_CHECKOUT_SUBSCRIPTION_CREATION,
                [$order_id]
            )) {
                return true;
            }

            if (microtime(true) >= $deadline) {
                return false;
            }

            usleep(100000);
        } while (true);
    }

    /**
     * Report a safe, structured child-creation failure.
     */
    private function reportChildCreationFailure(int $order_id, \WP_Error $error): void
    {
        $error_code = sanitize_key((string) $error->get_error_code());

        if (function_exists('wc_get_logger')) {
            wc_get_logger()->error(
                sprintf(
                    'Subscription box child creation failed for order #%1$d (%2$s).',
                    absint($order_id),
                    $error_code ?: 'unknown_error'
                ),
                ['source' => 'arraysubs']
            );
        }

        do_action(
            'arraysubs_checkout_subscription_creation_failed',
            absint($order_id),
            $error
        );
    }

    /**
     * Create a single zero-value child subscription.
     *
     * @return int Subscription ID, or 0 on failure.
     */
    private function createChildSubscription(
        int $parent_subscription_id,
        \WC_Order $order,
        \WC_Order_Item_Product $child_item,
        int $product_id,
        int $variation_id
    ): int {
        if (!function_exists('arraysubs_create_subscription')) {
            return 0;
        }

        // Terms come from the box so parent and children always move together.
        $child_subscription_id = arraysubs_create_subscription([
            'customer_id'          => (int) get_post_meta($parent_subscription_id, '_customer_id', true),
            'customer_email'       => (string) get_post_meta($parent_subscription_id, '_customer_email', true),
            'product_id'           => $product_id,
            'variation_id'         => $variation_id,
            'quantity'             => max(1, (int) $child_item->get_quantity()),
            'billing_period'       => (string) get_post_meta($parent_subscription_id, '_billing_period', true),
            'billing_interval'     => (int) get_post_meta($parent_subscription_id, '_billing_interval', true),
            'subscription_length'  => (int) get_post_meta($parent_subscription_id, '_subscription_length', true),
            // Included in the box: never billed on its own.
            'subscription_price'   => 0,
            'recurring_amount'     => 0,
            'signup_fee'           => 0,
            'trial_length'         => 0,
            'trial_period'         => '',
            'currency'             => $order->get_currency(),
            'start_date'           => (string) get_post_meta($parent_subscription_id, '_start_date', true),
            'next_payment_date'    => (string) get_post_meta($parent_subscription_id, '_next_payment_date', true),
            'status'               => get_post_status($parent_subscription_id) ?: 'arraysubs-pending',
            'payment_method'       => (string) get_post_meta($parent_subscription_id, '_payment_method', true),
            'payment_method_title' => (string) get_post_meta($parent_subscription_id, '_payment_method_title', true),
            'parent_order_id'      => $order->get_id(),
        ]);

        if (is_wp_error($child_subscription_id)) {
            return 0;
        }

        $child_subscription_id = (int) $child_subscription_id;

        update_post_meta($child_subscription_id, self::META_PARENT, $parent_subscription_id);
        update_post_meta($child_subscription_id, '_current_cycle_order_id', (int) get_post_meta($parent_subscription_id, '_current_cycle_order_id', true));
        update_post_meta($child_subscription_id, '_arraysubs_box_included', 'yes');

        // Copy the addresses so shipping/invoice logic behaves normally.
        foreach (['_billing_address', '_shipping_address'] as $meta_key) {
            $address = arraysubs_get_subscription_address($parent_subscription_id, $meta_key);
            if (!empty($address)) {
                arraysubs_save_subscription_address($child_subscription_id, $meta_key, $address);
            }
        }

        $invoice_email = get_post_meta($parent_subscription_id, '_invoice_email', true);
        if ($invoice_email !== '' && $invoice_email !== false) {
            update_post_meta($child_subscription_id, '_invoice_email', $invoice_email);
        }

        // A child is never charged, so it must never hold billing jobs.
        $this->unscheduleChildJobs($child_subscription_id);

        $parent_name = get_the_title(
            (int) get_post_meta($parent_subscription_id, '_product_id', true)
        );

        if (function_exists('arraysubs_add_subscription_note')) {
            arraysubs_add_subscription_note(
                $child_subscription_id,
                sprintf(
                    /* translators: 1: box product name, 2: box subscription ID. */
                    __('Included in the subscription box "%1$s" (subscription #%2$d). Billing, renewal and cancellation are handled by that subscription.', 'arraysubs'),
                    $parent_name,
                    $parent_subscription_id
                ),
                'private'
            );
        }

        return $child_subscription_id;
    }

    /**
     * A child's cost is already inside the box's recurring total.
     *
     * @param bool $externally_billed Current state.
     * @param int  $subscription_id   Subscription ID.
     */
    public function markChildExternallyBilled($externally_billed, $subscription_id): bool
    {
        return $externally_billed || self::isChild((int) $subscription_id);
    }

    /**
     * Children are covered by the box's renewal: never invoice them.
     *
     * @param bool     $should       Whether to generate an invoice.
     * @param \WP_Post $subscription Subscription post.
     */
    public function blockChildRenewalInvoice($should, $subscription): bool
    {
        if (!$should) {
            return false;
        }

        if ($subscription instanceof \WP_Post && self::isChild((int) $subscription->ID)) {
            return false;
        }

        return (bool) $should;
    }

    /**
     * Mirror a box subscription's status onto its children.
     *
     * @param int    $subscription_id Subscription ID.
     * @param string $new_status      New status.
     * @param string $old_status      Old status.
     */
    public function mirrorStatus($subscription_id, $new_status, $old_status): void
    {
        if (self::$syncing) {
            return;
        }

        $subscription_id = (int) $subscription_id;
        $child_ids = self::getChildIds($subscription_id);

        if (empty($child_ids)) {
            return;
        }

        $new_status = (string) $new_status;
        if (strpos($new_status, 'arraysubs-') !== 0) {
            $new_status = 'arraysubs-' . $new_status;
        }

        self::$syncing = true;

        foreach ($child_ids as $child_id) {
            if (get_post_status($child_id) === $new_status) {
                continue;
            }

            wp_update_post([
                'ID'          => $child_id,
                'post_status' => $new_status,
            ]);

            // Terminal states clear the child's dates the same way core does.
            if (in_array($new_status, ['arraysubs-cancelled', 'arraysubs-expired'], true)) {
                update_post_meta($child_id, '_next_payment_date', '');
                update_post_meta($child_id, '_cancelled_date', current_time('mysql', true));
            }

            $this->unscheduleChildJobs($child_id);
        }

        self::$syncing = false;
    }

    /**
     * Advance children in step with a paid box renewal.
     *
     * @param int $subscription_id Box subscription ID.
     * @param int $order_id        Renewal order ID.
     */
    public function mirrorRenewalPayment($subscription_id, $order_id): void
    {
        $subscription_id = (int) $subscription_id;
        $child_ids = self::getChildIds($subscription_id);

        if (empty($child_ids)) {
            return;
        }

        $next_payment = (string) get_post_meta($subscription_id, '_next_payment_date', true);
        $last_payment = (string) get_post_meta($subscription_id, '_last_payment_date', true);
        $completed = (int) get_post_meta($subscription_id, '_completed_payments', true);
        $cycle_order = (int) get_post_meta($subscription_id, '_current_cycle_order_id', true);

        foreach ($child_ids as $child_id) {
            update_post_meta($child_id, '_next_payment_date', $next_payment);
            update_post_meta($child_id, '_last_payment_date', $last_payment);
            update_post_meta($child_id, '_completed_payments', $completed);
            update_post_meta($child_id, '_current_cycle_order_id', $cycle_order);

            // The box's renewal order covers the child too.
            if (function_exists('arraysubs_add_subscription_order')) {
                arraysubs_add_subscription_order($child_id, (int) $order_id);
            }

            $this->unscheduleChildJobs($child_id);
        }
    }

    /**
     * Strip any scheduled billing jobs from a child subscription.
     */
    private function unscheduleChildJobs(int $child_id): void
    {
        if (class_exists(ActionScheduler::class)) {
            ActionScheduler::unscheduleAllForSubscription($child_id);
        }
    }

    /**
     * Children render read-only in the customer portal.
     *
     * @param bool $locked          Current lock state.
     * @param int  $subscription_id Subscription ID.
     */
    public function lockChildActions($locked, $subscription_id): bool
    {
        return $locked || self::isChild((int) $subscription_id);
    }

    /**
     * Deny per-subscription customer capabilities for children.
     *
     * @param bool $allowed         Whether the action is allowed.
     * @param int  $subscription_id Subscription ID.
     */
    public function denyChildCustomerAction($allowed, $subscription_id): bool
    {
        if (!$allowed) {
            return false;
        }

        return !self::isChild((int) $subscription_id);
    }

    /**
     * Reject customer-initiated writes targeting a child subscription.
     *
     * The portal hides the controls, but a child must also be safe against a
     * hand-crafted request, so every non-GET plugin route carrying a child
     * subscription id is refused here.
     *
     * @param mixed            $response Current response (null to continue).
     * @param array            $handler  Route handler.
     * @param \WP_REST_Request $request  Request object.
     * @return mixed
     */
    public function guardChildRestWrites($response, $handler, $request)
    {
        if ($response !== null || !$request instanceof \WP_REST_Request) {
            return $response;
        }

        if (in_array($request->get_method(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return $response;
        }

        if (strpos((string) $request->get_route(), '/arraysubs/v1/') !== 0) {
            return $response;
        }

        // Admins manage anything; this guard is about customer self-service.
        if (current_user_can('manage_woocommerce') || current_user_can('manage_options')) {
            return $response;
        }

        foreach (['id', 'subscription_id'] as $param) {
            $value = $request->get_param($param);
            if (!is_numeric($value)) {
                continue;
            }

            if (self::isChild((int) $value)) {
                return new \WP_Error(
                    'arraysubs_box_child_locked',
                    __('This subscription is included in a subscription box. Manage it from the box subscription instead.', 'arraysubs'),
                    ['status' => 403]
                );
            }
        }

        return $response;
    }
}
