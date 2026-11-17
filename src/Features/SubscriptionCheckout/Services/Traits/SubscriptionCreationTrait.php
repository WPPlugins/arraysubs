<?php

/**
 * Subscription Creation Trait
 *
 * Handles creating subscriptions from checkout orders, including
 * classic checkout, block checkout, and fallback order creation.
 *
 * @package ArraySubs\Features\SubscriptionCheckout\Services\Traits
 */

namespace ArraySubs\Features\SubscriptionCheckout\Services\Traits;

defined('ABSPATH') || exit;

use ArraySubs\Supports\ActionScheduler;

/**
 * Subscription creation methods
 */
trait SubscriptionCreationTrait
{
    /**
     * Create subscriptions from Block Checkout (Store API)
     *
     * @param \WC_Order $order Order object
     */
    public function createSubscriptionsFromOrderApi($order): void
    {
        if (!$order) {
            return;
        }

        $this->createSubscriptionsFromOrder($order->get_id(), [], $order);
    }

    /**
     * Fallback: Create subscriptions when new order is created
     * Only processes if subscriptions haven't been created yet
     *
     * @param int       $order_id Order ID
     * @param \WC_Order $order Order object
     */
    public function maybeCreateSubscriptionsFromNewOrder($order_id, $order = null): void
    {
        // Check if this is a renewal order - don't create new subscriptions for renewals
        if (!$order) {
            $order = wc_get_order($order_id);
        }

        if (!$order) {
            return;
        }

        // Orders may use HPOS, so order metadata must be read through the
        // WooCommerce data store. The main creation method safely rescans
        // linked lines and repairs an interrupted checkout when necessary.
        $existing_subscriptions = $order->get_meta('_subscription_ids', true);
        if (!empty($existing_subscriptions)) {
            $this->createSubscriptionsFromOrder($order_id, [], $order);
            return;
        }

        if ($order->has_status('checkout-draft')) {
            return;
        }

        if ($order->get_meta('_arraysubs_order_type') === 'plan_switch_checkout') {
            return;
        }

        $is_renewal = $order->get_meta('_is_renewal_order');
        if ($is_renewal) {
            return;
        }

        $this->createSubscriptionsFromOrder($order_id, [], $order);
    }

    /**
     * Create subscriptions for an order on request from an integration.
     *
     * Third-party flows (CartFlows one-click offers, custom order builders)
     * add purchasable lines to an order after checkout has finished, so they
     * need a way to ask the checkout feature to process that order again.
     *
     * @param \WC_Order|int $order         Order object or ID.
     * @param bool          $rescan_items  Process line items that do not have a
     *                                     subscription yet, even when the order
     *                                     already produced subscriptions.
     * @return void
     */
    public function createSubscriptionsForOrderRequest($order, bool $rescan_items = false): void
    {
        $order = $order instanceof \WC_Order ? $order : wc_get_order($order);

        if (!$order instanceof \WC_Order) {
            return;
        }

        $this->createSubscriptionsFromOrder($order->get_id(), [], $order, $rescan_items);
    }

    /**
     * Create subscriptions from order
     *
     * @param int       $order_id Order ID
     * @param array     $posted_data Posted checkout data
     * @param \WC_Order $order Order object (may be null in some cases)
     * @param bool      $rescan_items Re-scan line items on an order that already
     *                                has subscriptions, creating subscriptions
     *                                only for lines that do not have one yet.
     */
    public function createSubscriptionsFromOrder($order_id, $posted_data = [], $order = null, bool $rescan_items = false): void
    {
        if (!$order) {
            $order = wc_get_order($order_id);
        }

        if (!$order instanceof \WC_Order) {
            return;
        }

        $order_id = absint($order->get_id());
        $lock_args = [$order_id];

        if ($order_id <= 0 || !$this->acquireCheckoutCreationLock($order_id)) {
            $this->reportCheckoutCreationFailure(
                $order_id,
                new \WP_Error(
                    'arraysubs_checkout_creation_lock_timeout',
                    __('Subscription checkout is already being processed.', 'arraysubs')
                )
            );
            return;
        }

        try {
            // A classic checkout's woocommerce_new_order callback runs before
            // save_items(), so its in-memory items are the sole authoritative
            // copy. Every persisted-order entry point is reloaded only after
            // acquiring the lock so a waiter cannot act on stale item/meta data.
            if (!$this->orderHasUnsavedItems($order)) {
                $order = wc_get_order($order_id);

                if (!$order instanceof \WC_Order) {
                    $this->reportCheckoutCreationFailure(
                        $order_id,
                        new \WP_Error(
                            'arraysubs_checkout_creation_order_missing',
                            __('The checkout order is no longer available.', 'arraysubs')
                        )
                    );
                    return;
                }

                $order->read_meta_data(true);
                $order->get_items(['line_item', 'fee', 'shipping', 'coupon']);
            }

            $this->createSubscriptionsFromOrderLocked(
                $order,
                $posted_data,
                $rescan_items
            );
        } finally {
            ActionScheduler::releaseLock(
                ActionScheduler::HOOK_CHECKOUT_SUBSCRIPTION_CREATION,
                $lock_args
            );
        }
    }

    /**
     * Execute the checkout subscription transaction while its order lock is held.
     *
     * @param \WC_Order $order        Fresh persisted order or authoritative
     *                                unsaved classic-checkout order.
     * @param array     $posted_data  Posted checkout data.
     * @param bool      $rescan_items Whether an integration requested a rescan.
     * @return void
     */
    private function createSubscriptionsFromOrderLocked(
        \WC_Order $order,
        array $posted_data,
        bool $rescan_items
    ): void {
        unset($posted_data, $rescan_items);

        $order_id = $order->get_id();

        if ($order->get_meta('_arraysubs_order_type') === 'plan_switch_checkout') {
            return;
        }

        // A renewal invoice belongs to an existing subscription. Paying it
        // through the Store API order route also fires the checkout hooks,
        // and it must never be treated as a new subscription purchase.
        if ($order->get_meta('_is_renewal_order')) {
            return;
        }

        // A listener can fail after arraysubs_create_subscription() commits but
        // before this method stamps the source item. Reconcile that interrupted
        // state before deciding which lines still require creation. Exact
        // parent, customer, product, variation, and item ownership are required;
        // an ambiguous match fails closed instead of creating another object.
        $recovery = $this->recoverInterruptedSubscriptionLinks($order);

        if (is_wp_error($recovery)) {
            $this->reportCheckoutCreationFailure($order_id, $recovery);
            return;
        }

        $existing_subscriptions = $recovery['subscription_ids'];
        $recovery_changed = $recovery['changed'];

        if (!empty($existing_subscriptions)) {
            $this->syncSubscriptionsWithOrderCustomer($existing_subscriptions, $order);
        }

        $is_one_per_customer = function_exists('arraysubs_is_one_subscription_per_customer')
            && arraysubs_is_one_subscription_per_customer();

        $subscription_ids = [];

        $items = $order->get_items();

        foreach ($items as $item) {
            // One per customer: stop after the first subscription is created
            if ($is_one_per_customer && (!empty($subscription_ids) || !empty($existing_subscriptions))) {
                break;
            }

            $product_id = $item->get_product_id();
            $variation_id = $item->get_variation_id();
            $check_id = $variation_id > 0 ? $variation_id : $product_id;

            // The recovery pass refreshed durable item ownership. Always skip
            // a covered line, regardless of which checkout hook re-entered the
            // service; this makes normal callbacks and integration rescans share
            // the same idempotency contract.
            if ($this->getOrderItemSubscriptionId($item) > 0) {
                continue;
            }

            // Check if this is a subscription product
            $is_subscription = get_post_meta($check_id, '_is_subscription', true);

            if (!arraysubs_is_subscription_product($check_id)) {
                continue;
            }

            /**
             * Allow extensions to skip subscription creation for a specific
             * order line. Used by container products (e.g. Subscription Box)
             * whose zero-priced child lines must not become subscriptions of
             * their own — the container's subscription owns the whole group.
             *
             * @param bool           $skip  Whether to skip this item.
             * @param \WC_Order_Item $item  Order item.
             * @param \WC_Order      $order Order object.
             */
            if (apply_filters('arraysubs_skip_subscription_for_order_item', false, $item, $order)) {
                continue;
            }

            // Get subscription data (per-item overrides applied, e.g. flexible terms)
            $subscription_data = arraysubs_get_order_item_subscription_data($item, $order);

            if (!$subscription_data) {
                continue;
            }

            // Create subscription
            $subscription_id = $this->createSubscription($order, $item, $subscription_data, $check_id);

            if (is_wp_error($subscription_id)) {
                $this->reportCheckoutCreationFailure($order_id, $subscription_id);
                return;
            }

            $subscription_ids[] = $subscription_id;

            if (!$this->linkOrderItemToSubscription($item, $subscription_id)) {
                $this->reportCheckoutCreationFailure(
                    $order_id,
                    new \WP_Error(
                        'arraysubs_checkout_creation_item_link_failed',
                        __('The subscription order item could not be linked.', 'arraysubs')
                    )
                );
                return;
            }
        }

        $subscription_ids = array_values(array_unique(array_merge(
            $existing_subscriptions,
            array_filter(array_map('absint', $subscription_ids))
        )));

        foreach ($subscription_ids as $subscription_id) {
            if (
                !function_exists('arraysubs_link_subscription_to_parent_order')
                || !arraysubs_link_subscription_to_parent_order($order, $subscription_id)
            ) {
                $this->reportCheckoutCreationFailure(
                    $order_id,
                    new \WP_Error(
                        'arraysubs_checkout_creation_order_link_failed',
                        __('The subscription order could not be linked.', 'arraysubs')
                    )
                );
                return;
            }
        }

        if (
            !empty($subscription_ids)
            && (
                !empty(array_diff($subscription_ids, $existing_subscriptions))
                || $recovery_changed
                || $this->hasPendingInitialChargeAttribution($order)
            )
        ) {
            $charge_sources = [];

            if ($this->finalizeInitialOrderChargeAttribution($order, $charge_sources)) {
                /**
                 * Fires after initial fee and shipping charges have canonical owners.
                 *
                 * Checkout has more than one subscription-creation entry point,
                 * so consumers must remain idempotent.
                 *
                 * @param \WC_Order         $order            Initial checkout order.
                 * @param int[]             $subscription_ids Linked subscription IDs.
                 * @param array<int, int[]> $charge_sources   Subscriptions whose lines
                 *                                            shared each fee or shipping
                 *                                            item finalized in this pass,
                 *                                            keyed by item ID. A listed
                 *                                            subscription may own none of
                 *                                            the item, as in a free
                 *                                            shipping package.
                 */
                do_action(
                    'arraysubs_initial_order_charge_attribution_finalized',
                    $order,
                    $subscription_ids,
                    $charge_sources
                );
            }
        }
    }

    /**
     * Acquire the order-scoped checkout creation lock, waiting for its holder.
     *
     * @param int $order_id WooCommerce order ID.
     * @return bool True when this request owns the lock.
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
        $lock_args = [$order_id];

        do {
            if (ActionScheduler::acquireLock(
                ActionScheduler::HOOK_CHECKOUT_SUBSCRIPTION_CREATION,
                $lock_args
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
     * Check whether a classic-checkout order still owns unsaved item objects.
     *
     * @param \WC_Order $order WooCommerce order.
     * @return bool True when reloading would discard authoritative item state.
     */
    private function orderHasUnsavedItems(\WC_Order $order): bool
    {
        foreach ($order->get_items(['line_item', 'fee', 'shipping', 'coupon']) as $item) {
            if ($item instanceof \WC_Order_Item && $item->get_id() <= 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check for durable recovery sources that still require attribution.
     *
     * @param \WC_Order $order WooCommerce order.
     * @return bool True when initial charge attribution remains incomplete.
     */
    private function hasPendingInitialChargeAttribution(\WC_Order $order): bool
    {
        foreach ($order->get_items('line_item') as $item) {
            if ($item->meta_exists('_arraysubs_checkout_cart_item_key')) {
                return true;
            }
        }

        foreach ($order->get_items(['fee', 'shipping']) as $item) {
            if ($item->meta_exists('_arraysubs_charge_source_weights')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Surface a fail-closed checkout creation error without logging customer data.
     *
     * @param int       $order_id WooCommerce order ID.
     * @param \WP_Error $error    Failure details.
     * @return void
     */
    private function reportCheckoutCreationFailure(int $order_id, \WP_Error $error): void
    {
        $error_code = sanitize_key((string) $error->get_error_code());

        if (function_exists('wc_get_logger')) {
            wc_get_logger()->error(
                sprintf(
                    'Subscription checkout creation failed for order #%1$d (%2$s).',
                    absint($order_id),
                    $error_code ?: 'unknown_error'
                ),
                ['source' => 'arraysubs']
            );
        }

        /**
         * Fires when checkout subscription creation fails closed.
         *
         * @param int       $order_id WooCommerce order ID.
         * @param \WP_Error $error    Safe structured failure.
         */
        do_action('arraysubs_checkout_subscription_creation_failed', absint($order_id), $error);
    }

    /**
     * Resolve shared checkout fees and shipping to their subscription owners.
     *
     * Cart item keys are retained on classic checkout's unsaved items so the
     * normal post-save checkout callback can recompute attribution after any
     * priority-5 integration adjustments. Persisted items are cleaned up once
     * that final pass completes.
     *
     * @param \WC_Order  $order          Initial checkout order.
     * @param array|null $charge_sources Set to the subscriptions whose lines
     *                                   shared each item this pass finalized,
     *                                   keyed by item ID.
     * @return bool True when attribution is complete and durable, or no source
     *              attribution is required. False when a later checkout pass
     *              must retry it.
     */
    private function finalizeInitialOrderChargeAttribution(
        \WC_Order $order,
        ?array &$charge_sources = null
    ): bool {
        $charge_sources = [];
        $source_owners = [];
        $source_items = [];
        $charge_items = $order->get_items(['fee', 'shipping']);

        foreach ($order->get_items('line_item') as $item) {
            $source_key = sanitize_text_field((string) $item->get_meta(
                '_arraysubs_checkout_cart_item_key',
                true
            ));

            if ('' !== $source_key) {
                $source_owners[$source_key] = absint($item->get_meta('_subscription_id', true));
                $source_items[] = $item;
            }
        }

        if (empty($source_owners)) {
            // An order without recovery sources is already finalized only when
            // no shared charge is still waiting for those sources. This keeps
            // legacy/integration-created orders as a successful no-op without
            // announcing malformed, unrecoverable checkout attribution.
            foreach ($charge_items as $item) {
                if ($item->meta_exists('_arraysubs_charge_source_weights')) {
                    return false;
                }
            }

            return true;
        }

        $pending_items = [];
        $resumed = false;

        foreach ($charge_items as $item) {
            if (!$item->meta_exists('_arraysubs_charge_source_weights')) {
                // An envelope without its recovery source was finished by an
                // earlier pass that stopped while removing those sources.
                $resumed = $resumed
                    || $item->meta_exists('_arraysubs_subscription_charge_allocations');
                continue;
            }

            $source_weights = $item->get_meta('_arraysubs_charge_source_weights', true);

            if (!is_array($source_weights) || empty($source_weights)) {
                return false;
            }

            $source_weights = $this->normalizeInitialChargeSourceWeights($source_weights);

            if (
                empty($source_weights)
                || !empty(array_diff(array_keys($source_weights), array_keys($source_owners)))
            ) {
                $item->delete_meta_data('_subscription_id');
                $item->delete_meta_data('_arraysubs_subscription_charge_allocations');

                if ($item->get_id() > 0) {
                    $item->save_meta_data();
                }

                return false;
            }

            $pending_items[] = [
                'item' => $item,
                'source_weights' => $source_weights,
            ];
        }

        // A discount can move between lines, so every pending item is split
        // in one pass over all of them.
        $allocations_by_item = $this->buildInitialChargeAllocations(
            $order,
            $pending_items,
            $source_items,
            $source_owners,
            $resumed
        );

        if (null === $allocations_by_item) {
            return false;
        }

        $attributed_items = [];
        $requires_persisted_retry = false;

        foreach ($pending_items as $index => $pending_item) {
            $item = $pending_item['item'];
            $source_weights = $pending_item['source_weights'];
            $allocations = $allocations_by_item[$index] ?? [];

            $item->delete_meta_data('_subscription_id');

            if (
                !function_exists('arraysubs_set_order_item_subscription_charge_allocations')
                || !arraysubs_set_order_item_subscription_charge_allocations(
                    $item,
                    $allocations,
                    $order
                )
            ) {
                $item->delete_meta_data('_arraysubs_subscription_charge_allocations');

                if ($item->get_id() > 0) {
                    $item->save_meta_data();
                }

                return false;
            }

            // Persist the complete envelope while its recovery source remains.
            // A crash can therefore rerun this method without trusting partial
            // state or accepting a stale fee/tax amount.
            if ($item->get_id() > 0) {
                if (!$this->persistInitialChargeAttribution($item)) {
                    return false;
                }
            } else {
                // Classic checkout's woocommerce_new_order fallback runs before
                // save_items(). Keep the complete envelope and recovery sources
                // on the objects, but defer the finalized action until the
                // normal post-save classic/Store API callback can prove them.
                $requires_persisted_retry = true;
            }

            $attributed_items[] = [
                'item' => $item,
                'source_weights' => $source_weights,
            ];
        }

        foreach ($source_items as $item) {
            if ($item->get_id() <= 0) {
                $requires_persisted_retry = true;
            }
        }

        if ($requires_persisted_retry) {
            return false;
        }

        // Every envelope is now durable. Remove charge recovery sources first;
        // only then remove line keys. Either interruption point is rerunnable.
        foreach ($attributed_items as $attributed_item) {
            $item = $attributed_item['item'];
            $this->clearPersistedInitialChargeSourceMeta($item);

            if (!$this->persistInitialChargeMetaDeletion($item, '_arraysubs_charge_source_weights')) {
                $item->update_meta_data(
                    '_arraysubs_charge_source_weights',
                    $attributed_item['source_weights']
                );
                return false;
            }
        }

        foreach ($source_items as $item) {
            if ($item->meta_exists('_arraysubs_checkout_cart_item_key')) {
                $source_key = sanitize_text_field((string) $item->get_meta(
                    '_arraysubs_checkout_cart_item_key',
                    true
                ));
                $item->delete_meta_data('_arraysubs_checkout_cart_item_key');

                if (!$this->persistInitialChargeMetaDeletion($item, '_arraysubs_checkout_cart_item_key')) {
                    $item->update_meta_data('_arraysubs_checkout_cart_item_key', $source_key);
                    return false;
                }
            }
        }

        foreach ($attributed_items as $attributed_item) {
            $owner_ids = [];

            foreach (array_keys($attributed_item['source_weights']) as $source_key) {
                $owner_ids[] = absint($source_owners[$source_key] ?? 0);
            }

            $charge_sources[$attributed_item['item']->get_id()] = array_values(array_unique(array_filter($owner_ids)));
        }

        return true;
    }

    /**
     * Persist and verify a complete shared-charge attribution envelope.
     *
     * @param \WC_Order_Item $item Fee or shipping item.
     * @return bool True when the exact in-memory envelope is durable.
     */
    private function persistInitialChargeAttribution(\WC_Order_Item $item): bool
    {
        if ($item->get_id() <= 0 || !function_exists('wc_get_order_item_meta')) {
            return false;
        }

        $expected = $item->get_meta('_arraysubs_subscription_charge_allocations', true);

        try {
            $item->save_meta_data();
        } catch (\Throwable $exception) {
            return false;
        }

        return $expected === wc_get_order_item_meta(
            $item->get_id(),
            '_arraysubs_subscription_charge_allocations',
            true
        ) && !metadata_exists('order_item', $item->get_id(), '_subscription_id');
    }

    /**
     * Persist and verify removal of temporary checkout attribution metadata.
     *
     * @param \WC_Order_Item $item     Order item.
     * @param string         $meta_key Meta key being removed.
     * @return bool True when the key no longer exists in the item-meta store.
     */
    private function persistInitialChargeMetaDeletion(
        \WC_Order_Item $item,
        string $meta_key
    ): bool {
        if ($item->get_id() <= 0) {
            return false;
        }

        try {
            $item->save_meta_data();
        } catch (\Throwable $exception) {
            return false;
        }

        return !metadata_exists('order_item', $item->get_id(), $meta_key);
    }

    /**
     * Normalize persisted cart-source weights before attribution.
     *
     * @param array $weights Source weights keyed by cart item key.
     * @return array<string,float>
     */
    private function normalizeInitialChargeSourceWeights(array $weights): array
    {
        $normalized = [];

        foreach ($weights as $source_key => $weight) {
            $source_key = sanitize_text_field((string) $source_key);

            if (
                '' === $source_key
                || !is_numeric($weight)
                || !is_finite((float) $weight)
                || (float) $weight <= 0
            ) {
                continue;
            }

            $normalized[$source_key] = (float) $weight;
        }

        ksort($normalized, SORT_STRING);

        return $normalized;
    }

    /**
     * Allocate the pending shared items across their canonical subscription
     * source lines.
     *
     * Every source participates in the denominator. Sources without a linked
     * subscription therefore retain an unowned mixed-cart remainder. No line
     * is attributed less than 0: a discount larger than its line moves to the
     * other lines by the cart's Today's charge rule (see
     * arraysubs_split_initial_order_charges()), so a subscription is charged
     * what was actually paid for it.
     *
     * When an earlier pass stopped while removing recovery sources, the items
     * it finished no longer carry them and their shares cannot be split again.
     * The complete envelopes that pass stored on the remaining items are kept.
     *
     * @param \WC_Order $order         Initial checkout order.
     * @param array     $pending_items Items still carrying recovery sources,
     *                                 each ['item' => item, 'source_weights' => weights].
     * @param array     $source_items  Line items carrying their cart source key.
     * @param array     $source_owners Subscription IDs keyed by source.
     * @param bool      $resumed       Whether an earlier pass finished some items.
     * @return array<int,array<int,array{total:float,taxes:array<string,float>}>>|null
     *         Allocations keyed like $pending_items, or null when they cannot
     *         be built.
     */
    private function buildInitialChargeAllocations(
        \WC_Order $order,
        array $pending_items,
        array $source_items,
        array $source_owners,
        bool $resumed
    ): ?array {
        $allocations_by_item = [];
        $charges = [];

        foreach ($pending_items as $index => $pending_item) {
            $item = $pending_item['item'];

            if ($resumed && function_exists('arraysubs_get_order_item_subscription_charge_envelope')) {
                $envelope = arraysubs_get_order_item_subscription_charge_envelope($item, $order);

                if (is_array($envelope)) {
                    $allocations_by_item[$index] = $envelope['allocations'];
                    continue;
                }
            }

            $taxes = $item->get_taxes();
            $charges[$index] = [
                'weights' => $pending_item['source_weights'],
                'total' => (float) $item->get_total(),
                'taxes' => is_array($taxes['total'] ?? null) ? $taxes['total'] : [],
            ];
        }

        if (empty($charges)) {
            return $allocations_by_item;
        }

        if (!function_exists('arraysubs_split_initial_order_charges')) {
            return null;
        }

        // A line's own charge, rounded the way the cart rounds it.
        $decimals = wc_get_price_decimals();
        $lines = [];

        foreach ($source_items as $item) {
            $source_key = sanitize_text_field((string) $item->get_meta(
                '_arraysubs_checkout_cart_item_key',
                true
            ));
            $lines[$source_key] = ($lines[$source_key] ?? 0.0)
                + round((float) $item->get_total(), $decimals)
                + round((float) $item->get_total_tax(), $decimals);
        }

        $splits = arraysubs_split_initial_order_charges($lines, $charges);

        foreach ($charges as $index => $charge) {
            $total_by_source = $splits[$index]['total'] ?? [];
            $taxes_by_source = $splits[$index]['taxes'] ?? [];

            // A line can take over part of a discount that was not weighted on it.
            $source_keys = array_keys($charge['weights']);

            foreach (array_merge([$total_by_source], array_values($taxes_by_source)) as $shares) {
                foreach (array_keys($shares) as $source_key) {
                    if (!in_array($source_key, $source_keys, true)) {
                        $source_keys[] = $source_key;
                    }
                }
            }

            $allocations = [];

            foreach ($source_keys as $source_key) {
                $subscription_id = absint($source_owners[$source_key] ?? 0);

                if ($subscription_id <= 0) {
                    continue;
                }

                if (!isset($allocations[$subscription_id])) {
                    $allocations[$subscription_id] = [
                        'total' => 0.0,
                        'taxes' => [],
                    ];
                }

                $allocations[$subscription_id]['total'] += (float) ($total_by_source[$source_key] ?? 0);

                foreach ($taxes_by_source as $rate_key => $source_tax_amounts) {
                    $tax_amount = (float) ($source_tax_amounts[$source_key] ?? 0);

                    if (0.0 === $tax_amount) {
                        continue;
                    }

                    $allocations[$subscription_id]['taxes'][$rate_key] =
                        ($allocations[$subscription_id]['taxes'][$rate_key] ?? 0.0) + $tax_amount;
                }
            }

            // A subscription whose share came to 0 (free shipping, a line held
            // at 0 by a larger discount, a cent that went to another line) has
            // none of this charge. When no subscription has any of it, the whole
            // charge is stored as the order's own (an empty allocation map).
            $allocations = array_filter(
                $allocations,
                static fn(array $allocation): bool => [] !== $allocation['taxes']
                    || 0 !== arraysubs_currency_amount_to_minor_units((float) $allocation['total'])
            );

            ksort($allocations, SORT_NUMERIC);
            $allocations_by_item[$index] = $allocations;
        }

        return $allocations_by_item;
    }

    /**
     * Remove temporary source metadata only after an item has persisted.
     *
     * @param \WC_Order_Item $item Fee or shipping item.
     * @return void
     */
    private function clearPersistedInitialChargeSourceMeta(\WC_Order_Item $item): void
    {
        if ($item->get_id() > 0) {
            $item->delete_meta_data('_arraysubs_charge_source_weights');
        }
    }

    /**
     * Repair checkout linkage after a subscription insert was interrupted.
     *
     * A subscription is recoverable only when its canonical parent and customer
     * match the order. Unclaimed children are attached to a line only when one
     * exact product/variation pair identifies one candidate and one item. A
     * repeated product without durable item ownership is deliberately rejected:
     * guessing would either steal another line's subscription or create a
     * duplicate on the next retry.
     *
     * @param \WC_Order $order Checkout order.
     * @return array{subscription_ids:int[],changed:bool}|\WP_Error Recovery
     *         result or a fail-closed error.
     */
    private function recoverInterruptedSubscriptionLinks(\WC_Order $order)
    {
        $order_id = $order->get_id();

        if ($order_id <= 0) {
            return new \WP_Error(
                'arraysubs_checkout_recovery_invalid_order',
                __('The checkout order cannot be recovered.', 'arraysubs')
            );
        }

        $indexed_ids = $order->get_meta('_subscription_ids', true);
        $indexed_ids = is_array($indexed_ids)
            ? array_values(array_unique(array_filter(array_map('absint', $indexed_ids))))
            : [];
        $items = array_values(array_filter(
            $order->get_items('line_item'),
            static fn($item): bool => $item instanceof \WC_Order_Item_Product
        ));
        $candidate_ids = $indexed_ids;

        foreach ($items as $item) {
            $item_subscription_id = $this->getOrderItemSubscriptionId($item);

            if ($item_subscription_id > 0) {
                $candidate_ids[] = $item_subscription_id;
            }
        }

        $parent_ids = get_posts([
            'post_type'      => 'arraysubs_data',
            'post_status'    => 'any',
            'posts_per_page' => -1,
            'fields'         => 'ids',
            'orderby'        => 'ID',
            'order'          => 'ASC',
            'no_found_rows'  => true,
            'meta_query'     => [
                [
                    'key'     => '_parent_order_id',
                    'value'   => $order_id,
                    'compare' => '=',
                    'type'    => 'NUMERIC',
                ],
            ],
        ]);
        $candidate_ids = array_values(array_unique(array_filter(array_map(
            'absint',
            array_merge($candidate_ids, (array) $parent_ids)
        ))));
        $candidates = [];

        foreach ($candidate_ids as $candidate_id) {
            $subscription = arraysubs_get_subscription($candidate_id);

            if (
                !$subscription instanceof \WP_Post
                || absint(get_post_meta($candidate_id, '_parent_order_id', true)) !== $order_id
                || !arraysubs_subscription_matches_order_customer($order, $candidate_id)
            ) {
                continue;
            }

            $candidates[$candidate_id] = $this->getSubscriptionPurchasableKey($candidate_id);
        }

        $claimed_ids = [];
        $unlinked_items = [];
        $planned_item_links = [];

        foreach ($items as $item) {
            $item_subscription_id = $this->getOrderItemSubscriptionId($item);

            if ($item_subscription_id <= 0) {
                $unlinked_items[] = $item;
                continue;
            }

            if (
                !isset($candidates[$item_subscription_id])
                || $candidates[$item_subscription_id] !== $this->getOrderItemPurchasableKey($item)
                || isset($claimed_ids[$item_subscription_id])
            ) {
                return new \WP_Error(
                    'arraysubs_checkout_recovery_ambiguous_item',
                    __('The checkout subscription relationship is ambiguous.', 'arraysubs')
                );
            }

            $claimed_ids[$item_subscription_id] = true;
        }

        $candidate_groups = [];
        foreach ($candidates as $candidate_id => $purchasable_key) {
            if (!isset($claimed_ids[$candidate_id])) {
                $candidate_groups[$purchasable_key][] = $candidate_id;
            }
        }

        $item_groups = [];
        foreach ($unlinked_items as $item) {
            $item_groups[$this->getOrderItemPurchasableKey($item)][] = $item;
        }

        foreach ($candidate_groups as $purchasable_key => $matching_candidate_ids) {
            $matching_items = $item_groups[$purchasable_key] ?? [];

            if (empty($matching_items)) {
                return new \WP_Error(
                    'arraysubs_checkout_recovery_orphaned_subscription',
                    __('The checkout has an unclaimed subscription.', 'arraysubs')
                );
            }

            if (1 !== count($matching_candidate_ids) || 1 !== count($matching_items)) {
                return new \WP_Error(
                    'arraysubs_checkout_recovery_ambiguous_match',
                    __('The interrupted checkout cannot be recovered unambiguously.', 'arraysubs')
                );
            }

            $candidate_id = absint($matching_candidate_ids[0]);
            $planned_item_links[] = [
                'item' => $matching_items[0],
                'subscription_id' => $candidate_id,
            ];
            $claimed_ids[$candidate_id] = true;
        }

        if (!empty(array_diff(array_keys($candidates), array_keys($claimed_ids)))) {
            return new \WP_Error(
                'arraysubs_checkout_recovery_unclaimed_subscription',
                __('The checkout has an unclaimed subscription.', 'arraysubs')
            );
        }

        $linked_ids = array_values(array_unique(array_map(
            'absint',
            array_keys($claimed_ids)
        )));
        sort($linked_ids, SORT_NUMERIC);
        $previous_indexed_ids = $indexed_ids;
        sort($previous_indexed_ids, SORT_NUMERIC);

        // Recovery is intentionally two-phase: do not persist even a safe
        // relationship until every candidate and item has been validated. An
        // orphan or ambiguous candidate therefore leaves the order untouched.
        if (!function_exists('arraysubs_link_subscription_to_parent_order')) {
            return new \WP_Error(
                'arraysubs_checkout_recovery_link_helper_missing',
                __('The interrupted checkout relationship could not be saved.', 'arraysubs')
            );
        }

        foreach ($planned_item_links as $planned_item_link) {
            if (!$this->linkOrderItemToSubscription(
                $planned_item_link['item'],
                $planned_item_link['subscription_id']
            )) {
                return new \WP_Error(
                    'arraysubs_checkout_recovery_item_link_failed',
                    __('The interrupted checkout relationship could not be saved.', 'arraysubs')
                );
            }
        }

        foreach ($linked_ids as $subscription_id) {
            if (!arraysubs_link_subscription_to_parent_order($order, $subscription_id)) {
                return new \WP_Error(
                    'arraysubs_checkout_recovery_order_link_failed',
                    __('The checkout subscription relationship could not be saved.', 'arraysubs')
                );
            }
        }

        $stored_ids = $order->get_meta('_subscription_ids', true);
        $stored_ids = is_array($stored_ids)
            ? array_values(array_unique(array_filter(array_map('absint', $stored_ids))))
            : [];
        sort($stored_ids, SORT_NUMERIC);

        if (!empty($linked_ids) && $stored_ids !== $linked_ids) {
            return new \WP_Error(
                'arraysubs_checkout_recovery_order_link_failed',
                __('The checkout subscription relationship could not be saved.', 'arraysubs')
            );
        }

        $changed = !empty($planned_item_links)
            || (!empty($linked_ids) && $previous_indexed_ids !== $linked_ids);

        return [
            'subscription_ids' => $linked_ids,
            'changed' => $changed,
        ];
    }

    /**
     * Read a line item's durable subscription owner.
     *
     * @param \WC_Order_Item_Product $item Order product item.
     * @return int Subscription ID, or zero when unclaimed.
     */
    private function getOrderItemSubscriptionId(\WC_Order_Item_Product $item): int
    {
        if ($item->get_id() > 0) {
            return absint(wc_get_order_item_meta(
                $item->get_id(),
                '_subscription_id',
                true
            ));
        }

        return absint($item->get_meta('_subscription_id', true));
    }

    /**
     * Build the exact product/variation identity for an order line.
     *
     * @param \WC_Order_Item_Product $item Order product item.
     * @return string Purchasable identity.
     */
    private function getOrderItemPurchasableKey(\WC_Order_Item_Product $item): string
    {
        return absint($item->get_product_id()) . ':' . absint($item->get_variation_id());
    }

    /**
     * Build the exact product/variation identity for a subscription.
     *
     * @param int $subscription_id Subscription ID.
     * @return string Purchasable identity.
     */
    private function getSubscriptionPurchasableKey(int $subscription_id): string
    {
        return absint(get_post_meta($subscription_id, '_product_id', true))
            . ':' . absint(get_post_meta($subscription_id, '_variation_id', true));
    }

    /**
     * Record which subscription an order line produced.
     *
     * This cannot go through `wc_add_order_item_meta()`. The `woocommerce_new_order`
     * entry point runs from inside `$data_store->create()`, which
     * `WC_Abstract_Order::save()` calls *before* `save_items()` — so on a classic
     * checkout the line items have no IDs yet and an ID-based meta write is
     * silently dropped by `add_metadata()`.
     *
     * Writing through the item object works either way: an item that is still
     * unsaved carries the pending meta into the `save_items()` pass that is about
     * to run, and an item that already exists is saved here.
     *
     * @param mixed $item            Order line item.
     * @param int   $subscription_id Subscription ID.
     * @return bool True when the exact item relationship is durable or queued
     *              on an unsaved classic-checkout item.
     */
    private function linkOrderItemToSubscription($item, int $subscription_id): bool
    {
        if (!$item instanceof \WC_Order_Item || $subscription_id <= 0) {
            return false;
        }

        $item->update_meta_data('_subscription_id', $subscription_id);

        if ($item->get_id()) {
            try {
                $item->save_meta_data();
            } catch (\Throwable $exception) {
                return false;
            }

            return $subscription_id === absint(wc_get_order_item_meta(
                $item->get_id(),
                '_subscription_id',
                true
            ));
        }

        return $subscription_id === absint($item->get_meta('_subscription_id', true));
    }

    /**
     * Create a single subscription
     *
     * @param \WC_Order      $order Order object
     * @param \WC_Order_Item $item Order item
     * @param array          $subscription_data Subscription product data
     * @param int            $product_id Product or variation ID
     * @return int|\WP_Error Subscription ID or error
     */
    private function createSubscription($order, $item, array $subscription_data, int $product_id)
    {
        $customer_id = $order->get_customer_id();
        $start_date = current_time('mysql', true);

        // Check if trial period exists
        $has_trial = !empty($subscription_data['trial_length']) && $subscription_data['trial_length'] > 0;
        $payment_method = (string) $order->get_payment_method();
        $renewal_sync_context = function_exists('arraysubs_get_renewal_sync_context')
            ? arraysubs_get_renewal_sync_context($subscription_data, max(1, absint($item->get_quantity())), $start_date, $payment_method)
            : ['applies' => false];

        // Calculate next payment date
        if ($has_trial) {
            // Next payment after trial
            $next_payment_date = arraysubs_calculate_next_payment_date(
                $start_date,
                $subscription_data['trial_length'],
                $subscription_data['trial_period']
            );
        } elseif (!empty($renewal_sync_context['applies']) && !empty($renewal_sync_context['next_payment_date'])) {
            $next_payment_date = (string) $renewal_sync_context['next_payment_date'];
        } else {
            // Regular next payment date
            $next_payment_date = arraysubs_calculate_next_payment_date(
                $start_date,
                $subscription_data['interval'],
                $subscription_data['period']
            );
        }

        // Determine pricing
        // IMPORTANT: These prices are captured at checkout time and will be locked for this subscription
        // Future product price changes (including sale price changes) will NOT affect this subscription
        //
        // Price structure:
        // - subscription_price: The original price at checkout (for reference)
        // - recurring_amount: The current recurring price (this may be changed later after X payments if different renewal price is enabled)
        // - different_renewal_price: The price that will apply after X payments (if enabled)
        // - different_renewal_price_after: After how many payments to switch to different_renewal_price
        //
        // The recurring_amount ALWAYS starts with the current price (sale or regular).
        // OrderCreation.php handles switching to different_renewal_price after the threshold is met.
        $current_price = $subscription_data['price']; // This is already sale price if on sale, or regular price
        $recurring_amount = $current_price; // Start with current price, NOT the different renewal price

        $subscription_quantity = max(1, absint($item->get_quantity()));

        if (
            $has_trial
            && function_exists('arraysubs_is_one_trial_per_customer')
            && arraysubs_is_one_trial_per_customer()
        ) {
            $subscription_quantity = 1;
        }

        if (
            function_exists('arraysubs_is_one_subscription_per_product')
            && arraysubs_is_one_subscription_per_product()
        ) {
            $subscription_quantity = 1;
        }

        // Add signup fee to first payment if exists
        $signup_fee = !empty($subscription_data['signup_fee']) ? (float) $subscription_data['signup_fee'] : 0;

        // Create subscription with locked-in prices
        $subscription_id = arraysubs_create_subscription([
            'customer_id'         => $customer_id ?: 0,
            'customer_email'      => $order->get_billing_email(),
            'product_id'          => $item->get_product_id(),
            'variation_id'        => $item->get_variation_id(),
            'quantity'            => $subscription_quantity,
            'billing_period'      => $subscription_data['period'],
            'billing_interval'    => $subscription_data['interval'],
            'subscription_length' => $subscription_data['length'],
            'subscription_price'  => $current_price,
            'recurring_amount'    => $recurring_amount,
            'trial_length'        => $has_trial ? $subscription_data['trial_length'] : 0,
            'trial_period'        => $has_trial ? $subscription_data['trial_period'] : '',
            'signup_fee'          => $signup_fee,
            'currency'            => $order->get_currency(),
            'start_date'          => $start_date,
            'next_payment_date'   => $next_payment_date,
            'status'              => 'arraysubs-pending',
            'payment_method'      => $payment_method,
            'payment_method_title' => $order->get_payment_method_title(),
            'parent_order_id'     => $order->get_id(),
            'different_renewal_price' => $subscription_data['enable_different_renewal_price'] ? (float) $subscription_data['different_renewal_price'] : 0,
            'different_renewal_price_after' => $subscription_data['different_renewal_price_after'],
            'enable_different_renewal_price' => $subscription_data['enable_different_renewal_price'],
        ]);

        if (!is_wp_error($subscription_id)) {
            // Store addresses and invoice email for future renewal orders
            $this->storeSubscriptionAddresses($subscription_id, $order);

            if (!empty($renewal_sync_context['applies'])) {
                $renewal_sync_initial_amount = (float) ($renewal_sync_context['initial_line_amount'] ?? 0);

                if ($item instanceof \WC_Order_Item_Product) {
                    $expected_initial_amount = $renewal_sync_initial_amount;
                    $renewal_sync_initial_amount = (float) $item->get_total();

                    // The cart is priced against whichever gateway was selected
                    // at the time totals were last calculated; this recompute
                    // uses the gateway that actually took the money. When a
                    // gateway-specific minimum charge is in play the two can
                    // disagree — the customer was charged one gateway's floor
                    // through another. The money has already moved by now, so
                    // record it rather than pretend the figures matched.
                    if (abs($expected_initial_amount - $renewal_sync_initial_amount) > 0.004) {
                        $order->add_order_note(sprintf(
                            /* translators: 1: amount charged, 2: amount expected for the paying gateway, 3: gateway id */
                            __('Renewal Sync signup charge was %1$s but %2$s was expected for the payment method used (%3$s). The cart was most likely priced against a different payment method before checkout completed.', 'arraysubs'),
                            wc_price($renewal_sync_initial_amount, ['currency' => $order->get_currency()]),
                            wc_price($expected_initial_amount, ['currency' => $order->get_currency()]),
                            $payment_method
                        ));
                    }
                }

                update_post_meta($subscription_id, '_renewal_sync_enabled', 'yes');
                update_post_meta($subscription_id, '_renewal_sync_first_charge_mode', (string) $renewal_sync_context['mode']);
                update_post_meta($subscription_id, '_renewal_sync_cycle_start_date', (string) $renewal_sync_context['cycle_start_date']);
                update_post_meta($subscription_id, '_renewal_sync_first_full_renewal_date', (string) $renewal_sync_context['next_payment_date']);
                update_post_meta($subscription_id, '_renewal_sync_initial_recurring_amount', $renewal_sync_initial_amount);

                if ($item instanceof \WC_Order_Item_Product) {
                    $item->add_meta_data('_renewal_sync_enabled', 'yes', true);
                    $item->add_meta_data('_renewal_sync_first_charge_mode', (string) $renewal_sync_context['mode'], true);
                    $item->add_meta_data('_renewal_sync_cycle_start_date', (string) $renewal_sync_context['cycle_start_date'], true);
                    $item->add_meta_data('_renewal_sync_first_full_renewal_date', (string) $renewal_sync_context['next_payment_date'], true);
                    $item->add_meta_data('_renewal_sync_initial_recurring_amount', $renewal_sync_initial_amount, true);
                    $item->save();
                }
            }

            /**
             * Fires after a subscription is created from an order item.
             *
             * The order object is passed because classic checkout fires the
             * `woocommerce_new_order` fallback before WooCommerce persists its
             * in-memory line and coupon items. Consumers that need the complete
             * checkout state must not reload an incomplete order at that point.
             *
             * @param int                    $subscription_id Created subscription ID.
             * @param int                    $order_id        Source order ID.
             * @param \WC_Order_Item_Product $item            Source order line item.
             * @param \WC_Order              $order           Authoritative source order.
             */
            do_action(
                'arraysubs_data_created_from_order',
                $subscription_id,
                $order->get_id(),
                $item,
                $order
            );
        }

        return $subscription_id;
    }

    /**
     * Sync existing subscription ownership from the final checkout order customer.
     *
     * @param array     $subscription_ids Subscription IDs.
     * @param \WC_Order $order            Order object.
     * @return void
     */
    private function syncSubscriptionsWithOrderCustomer(array $subscription_ids, \WC_Order $order): void
    {
        $customer_id = absint($order->get_customer_id());
        if ($customer_id <= 0) {
            return;
        }

        $subscription_ids = array_values(array_unique(array_filter(array_map('absint', $subscription_ids))));
        if (empty($subscription_ids)) {
            return;
        }

        $customer = get_userdata($customer_id);
        $email    = $order->get_billing_email();
        if (empty($email) && $customer) {
            $email = $customer->user_email;
        }

        foreach ($subscription_ids as $subscription_id) {
            $subscription = get_post($subscription_id);
            if (! $subscription instanceof \WP_Post || $subscription->post_type !== 'arraysubs_data') {
                continue;
            }

            $previous = [
                'customer_id' => absint(get_post_meta($subscription_id, '_customer_id', true)),
                'customer_email' => sanitize_email((string) get_post_meta(
                    $subscription_id,
                    '_customer_email',
                    true
                )),
            ];
            update_post_meta($subscription_id, '_customer_id', $customer_id);

            if (!empty($email)) {
                update_post_meta($subscription_id, '_customer_email', $email);
            }

            if ((int) $subscription->post_author !== $customer_id) {
                wp_update_post([
                    'ID'          => $subscription_id,
                    'post_author' => $customer_id,
                ]);
            }

            $current = [
                'customer_id' => $customer_id,
                'customer_email' => sanitize_email((string) get_post_meta(
                    $subscription_id,
                    '_customer_email',
                    true
                )),
            ];
            if ($previous !== $current) {
                /**
                 * Fires after checkout durably assigns an existing subscription
                 * to its final customer identity.
                 *
                 * @param \WP_Post $subscription Subscription post.
                 * @param array    $previous     Previous customer identity.
                 * @param array    $current      Current customer identity.
                 * @param string   $source       Mutation source.
                 */
                do_action(
                    'arraysubs_subscription_customer_identity_changed',
                    $subscription,
                    $previous,
                    $current,
                    'checkout_customer_sync'
                );
            }
        }
    }

    /**
     * Store billing and shipping addresses in subscription
     *
     * These addresses are used for all renewal orders and can be updated by admin or customer
     *
     * @param int       $subscription_id Subscription ID
     * @param \WC_Order $order Order object
     */
    private function storeSubscriptionAddresses(int $subscription_id, $order): void
    {
        // Store billing address
        $billing_address = [
            'first_name' => $order->get_billing_first_name(),
            'last_name'  => $order->get_billing_last_name(),
            'company'    => $order->get_billing_company(),
            'address_1'  => $order->get_billing_address_1(),
            'address_2'  => $order->get_billing_address_2(),
            'city'       => $order->get_billing_city(),
            'state'      => $order->get_billing_state(),
            'postcode'   => $order->get_billing_postcode(),
            'country'    => $order->get_billing_country(),
            'email'      => $order->get_billing_email(),
            'phone'      => $order->get_billing_phone(),
        ];

        arraysubs_save_subscription_address($subscription_id, '_billing_address', $billing_address);

        // Classic checkout omits saved shipping data from virtual orders. Use the
        // authenticated customer's saved profile only when the order has no
        // deliverable shipping address of its own.
        $shipping_source = $order;
        $customer_id     = absint($order->get_customer_id());

        if (! $order->has_shipping_address() && $customer_id > 0) {
            $shipping_source = new \WC_Customer($customer_id);
        }

        $shipping_address = [
            'first_name' => $shipping_source->get_shipping_first_name(),
            'last_name'  => $shipping_source->get_shipping_last_name(),
            'company'    => $shipping_source->get_shipping_company(),
            'address_1'  => $shipping_source->get_shipping_address_1(),
            'address_2'  => $shipping_source->get_shipping_address_2(),
            'city'       => $shipping_source->get_shipping_city(),
            'state'      => $shipping_source->get_shipping_state(),
            'postcode'   => $shipping_source->get_shipping_postcode(),
            'country'    => $shipping_source->get_shipping_country(),
        ];

        if (! empty(trim($shipping_address['address_1'])) || ! empty(trim($shipping_address['address_2']))) {
            arraysubs_save_subscription_address($subscription_id, '_shipping_address', $shipping_address);
        }

        // Store invoice email (defaults to billing email)
        update_post_meta($subscription_id, '_invoice_email', $order->get_billing_email());
    }
}
