<?php

/**
 * Order and Subscription linking helper functions
 *
 * @package ArraySubs\Functions
 */

defined('ABSPATH') || exit;

/**
 * Resolve all subscription IDs a WooCommerce order is linked to.
 *
 * Single source of truth for "which subscription does this order belong
 * to?". Handles every variant of the order ↔ subscription contract:
 *
 *   - parent (initial) order: `_subscription_ids` (array on order meta)
 *   - renewal order: `_subscription_id` (single on order meta)
 *   - per-line-item: `_subscription_id` (on order item meta)
 *   - plan-switch / migration order: `_arraysubs_subscription_id`
 *     (legacy single-key written by PlanManager and CheckoutMigrationTrait)
 *   - reverse lookup via subscription `_parent_order_id` and
 *     `_pending_renewal_order_id`
 *
 * Use this anywhere a refund, webhook, or admin tool needs to find the
 * subscription(s) a WC order belongs to. Returns a unique, integer-cast
 * list (may be empty).
 *
 * @param int|\WC_Order $order Order ID or object
 * @return int[] Unique subscription IDs (may be empty)
 */
function arraysubs_get_subscription_ids_for_order($order): array
{
    if (is_numeric($order)) {
        $order = wc_get_order($order);
    }

    if (!$order instanceof \WC_Order) {
        return [];
    }

    $order_id = $order->get_id();
    $ids = [];

    // Parent (initial) order — `_subscription_ids` is an array.
    $parent_ids = $order->get_meta('_subscription_ids', true);
    if (is_array($parent_ids)) {
        foreach ($parent_ids as $id) {
            $ids[] = (int) $id;
        }
    }

    // Renewal order — `_subscription_id` is a single ID.
    $renewal_id = (int) $order->get_meta('_subscription_id', true);
    if ($renewal_id > 0) {
        $ids[] = $renewal_id;
    }

    // Plan-switch / migration order — `_arraysubs_subscription_id` is a
    // legacy single key written by PlanManager and CheckoutMigrationTrait.
    $legacy_id = (int) $order->get_meta('_arraysubs_subscription_id', true);
    if ($legacy_id > 0) {
        $ids[] = $legacy_id;
    }

    // Order items — each line may carry `_subscription_id`.
    foreach ($order->get_items() as $item) {
        $line_id = (int) $item->get_meta('_subscription_id', true);
        if ($line_id > 0) {
            $ids[] = $line_id;
        }
    }

    // Reverse lookup: subscriptions whose parent or pending-renewal order
    // points back to this order. Handles cases where the order was created
    // out-of-band (gateway-driven, admin manual, etc.) and the order meta
    // was never stamped.
    if (empty($ids)) {
        $linked_subs = get_posts([
            'post_type'      => 'arraysubs_data',
            'post_status'    => 'any',
            'posts_per_page' => 50,
            'fields'         => 'ids',
            'meta_query'     => [
                'relation' => 'OR',
                ['key' => '_parent_order_id', 'value' => $order_id, 'type' => 'NUMERIC'],
                ['key' => '_pending_renewal_order_id', 'value' => $order_id, 'type' => 'NUMERIC'],
            ],
        ]);
        foreach ($linked_subs as $sub_id) {
            $ids[] = (int) $sub_id;
        }
    }

    $ids = array_values(array_unique(array_filter(array_map('absint', $ids))));

    // Relationship metadata is an index, not authorization. A stale, forged,
    // or imported cross-customer ID must not expose order details in the
    // customer portal or authorize a refund/gateway mutation. Guest checkout
    // remains supported, so an unclaimed identity is verified by email.
    return array_values(array_filter(
        $ids,
        static function ($subscription_id) use ($order) {
            return arraysubs_subscription_matches_order_customer(
                $order,
                absint($subscription_id)
            );
        }
    ));
}

/**
 * Verify that an order and subscription belong to the same customer identity.
 *
 * Two registered identities must have the same customer ID. When either side
 * is still a guest/unclaimed record, require the normalized billing email to
 * match the subscription email. This preserves the guest-account claim flow
 * without allowing equal emails to bridge two different registered users.
 *
 * @param int|\WC_Order $order           Order ID or object.
 * @param int           $subscription_id Subscription ID.
 * @return bool True for a valid same-customer pair.
 */
function arraysubs_subscription_matches_order_customer($order, int $subscription_id): bool
{
    if (is_numeric($order)) {
        $order = wc_get_order(absint($order));
    }

    $subscription = arraysubs_get_subscription(absint($subscription_id));

    if (!$order instanceof \WC_Order || !$subscription instanceof \WP_Post) {
        return false;
    }

    $order_customer_id = absint($order->get_customer_id());
    $subscription_customer_id = absint(get_post_meta(
        $subscription->ID,
        '_customer_id',
        true
    ));

    if ($order_customer_id > 0 && $subscription_customer_id > 0) {
        return $order_customer_id === $subscription_customer_id;
    }

    $order_email = strtolower(sanitize_email((string) $order->get_billing_email()));
    $subscription_email = strtolower(sanitize_email((string) get_post_meta(
        $subscription->ID,
        '_customer_email',
        true
    )));

    return '' !== $order_email
        && $order_email === $subscription_email;
}

/**
 * Check whether an order is canonically linked to a subscription.
 *
 * @param int|\WC_Order $order           Order ID or object.
 * @param int           $subscription_id Subscription ID.
 * @return bool True when the relationship is present.
 */
function arraysubs_order_belongs_to_subscription($order, int $subscription_id): bool
{
    $subscription_id = absint($subscription_id);

    if ($subscription_id <= 0) {
        return false;
    }

    return in_array($subscription_id, arraysubs_get_subscription_ids_for_order($order), true);
}

/**
 * Persist a subscription on its canonical parent order.
 *
 * WooCommerce orders may live in HPOS or the WordPress posts table. Always
 * write through the order data store; direct post-meta writes are invisible to
 * HPOS orders. The subscription's parent and customer identity are verified
 * before the relationship is trusted or persisted.
 *
 * @param int|\WC_Order $order           Parent order ID or object.
 * @param int           $subscription_id Subscription ID.
 * @return bool True when the exact relationship is durable.
 */
function arraysubs_link_subscription_to_parent_order($order, int $subscription_id): bool
{
    if (is_numeric($order)) {
        $order = wc_get_order(absint($order));
    }

    $subscription_id = absint($subscription_id);
    $order_id = $order instanceof \WC_Order ? $order->get_id() : 0;
    $subscription = arraysubs_get_subscription($subscription_id);

    if (
        $order_id <= 0
        || !$subscription instanceof \WP_Post
        || absint(get_post_meta($subscription_id, '_parent_order_id', true)) !== $order_id
    ) {
        return false;
    }

    $timeout_ms = (int) apply_filters(
        'arraysubs_checkout_creation_lock_timeout_ms',
        30000,
        $order_id
    );
    $timeout_ms = max(0, min(30000, $timeout_ms));
    $deadline = microtime(true) + ($timeout_ms / 1000);
    $lock_args = [$order_id];
    $lock_acquired = false;

    do {
        if (\ArraySubs\Supports\ActionScheduler::acquireLock(
            \ArraySubs\Supports\ActionScheduler::HOOK_CHECKOUT_SUBSCRIPTION_CREATION,
            $lock_args
        )) {
            $lock_acquired = true;
            break;
        }

        if (microtime(true) >= $deadline) {
            return false;
        }

        usleep(100000);
    } while (true);

    try {
        // A subscription-created callback can write the relationship through
        // a second WC_Order object while checkout still holds an older object.
        // Always merge from a post-lock data-store read so that stale objects
        // cannot insert an identical HPOS row.
        $fresh_order = wc_get_order($order_id);
        if (!$fresh_order instanceof \WC_Order) {
            return false;
        }

        $fresh_order->get_data_store()->read($fresh_order);
        $fresh_order->read_meta_data(true);
        $subscription = arraysubs_get_subscription($subscription_id);

        if (
            !$subscription instanceof \WP_Post
            || absint(get_post_meta($subscription_id, '_parent_order_id', true)) !== $order_id
            || !arraysubs_subscription_matches_order_customer($fresh_order, $subscription_id)
        ) {
            return false;
        }

        $stored_subscription_ids = $fresh_order->get_meta('_subscription_ids', true);
        $subscription_ids = is_array($stored_subscription_ids)
            ? array_values(array_unique(array_filter(array_map('absint', $stored_subscription_ids))))
            : [];
        $subscription_ids = array_values(array_filter(
            $subscription_ids,
            static function (int $candidate_id) use ($fresh_order): bool {
                return absint(get_post_meta($candidate_id, '_parent_order_id', true)) === $fresh_order->get_id()
                    && arraysubs_subscription_matches_order_customer($fresh_order, $candidate_id);
            }
        ));

        if (!in_array($subscription_id, $subscription_ids, true)) {
            $subscription_ids[] = $subscription_id;
        }

        $stored_meta_rows = $fresh_order->get_meta('_subscription_ids', false);
        if (
            is_array($stored_subscription_ids)
            && $stored_subscription_ids === $subscription_ids
            && 1 === count($stored_meta_rows)
        ) {
            return true;
        }

        // WC_Data::update_meta_data() updates the first matching row and marks
        // every duplicate for deletion. Saving through the order data store
        // keeps HPOS and its compatibility table aligned.
        $fresh_order->update_meta_data('_subscription_ids', $subscription_ids);
        $fresh_order->save_meta_data();

        $fresh_order->get_data_store()->read($fresh_order);
        $fresh_order->read_meta_data(true);
        $stored_ids = $fresh_order->get_meta('_subscription_ids', true);
        $stored_ids = is_array($stored_ids)
            ? array_values(array_unique(array_filter(array_map('absint', $stored_ids))))
            : [];
        $stored_meta_rows = $fresh_order->get_meta('_subscription_ids', false);

        return $stored_ids === $subscription_ids
            && 1 === count($stored_meta_rows);
    } catch (\Throwable $exception) {
        return false;
    } finally {
        if ($lock_acquired) {
            \ArraySubs\Supports\ActionScheduler::releaseLock(
                \ArraySubs\Supports\ActionScheduler::HOOK_CHECKOUT_SUBSCRIPTION_CREATION,
                $lock_args
            );
        }
    }
}

/**
 * Get the charge amount attributable to each subscription on an order.
 *
 * Direct `_subscription_id` items and validated shared fee/shipping allocation
 * maps are summed with their signs intact, so subscription-specific discounts
 * reduce that subscription's refundable capacity. Unlinked mixed-cart items
 * never add to a subscription's charge. An unattributed negative adjustment
 * fails closed because ignoring it could authorize an excessive refund.
 *
 * Older orders may have order-level linkage but no item attribution. That
 * legacy shape is accepted only when the charge-owner filter leaves exactly
 * one linked subscription; an ambiguous multi-subscription order fails closed.
 *
 * Attributed amounts are added up in the store's minor units, so a
 * subscription whose shares come to exactly 0.00 (a line held at 0 by a larger
 * discount, say) is never a charge owner because of a float residue.
 *
 * @param int|\WC_Order $order Order ID or object.
 * @return array<int, float> Positive charge amount keyed by subscription ID.
 */
function arraysubs_get_subscription_order_charge_amounts($order): array
{
    if (is_numeric($order)) {
        $order = wc_get_order($order);
    }

    if (!$order instanceof \WC_Order) {
        return [];
    }

    $amounts = [];
    $has_attributed_items = false;
    $has_unattributed_negative_adjustment = false;

    foreach ($order->get_items(['line_item', 'fee', 'shipping']) as $item) {
        if (function_exists('arraysubs_get_order_item_subscription_charge_amounts')) {
            $item_amounts = arraysubs_get_order_item_subscription_charge_amounts($item, $order);
        } else {
            $subscription_id = absint($item->get_meta('_subscription_id', true));
            $item_amounts = $subscription_id > 0
                ? [
                    $subscription_id => (float) $item->get_total()
                        + (float) $item->get_total_tax(),
                ]
                : [];
        }

        if (empty($item_amounts)) {
            $item_gross = (float) $item->get_total() + (float) $item->get_total_tax();
            $has_valid_unowned_envelope = false;

            if (
                function_exists('arraysubs_get_order_item_subscription_charge_envelope')
                && $item->meta_exists('_arraysubs_subscription_charge_allocations')
            ) {
                $envelope = arraysubs_get_order_item_subscription_charge_envelope($item, $order);
                $has_valid_unowned_envelope = is_array($envelope)
                    && empty($envelope['allocations']);
            }

            // An unattributed discount or credit makes every larger computed
            // capacity unsafe. New checkout paths persist exact source
            // envelopes; a valid all-unowned envelope proves an ordinary-only
            // adjustment, while malformed, stale, or older negatives fail closed.
            if (
                arraysubs_currency_amount_to_minor_units($item_gross) < 0
                && !$has_valid_unowned_envelope
            ) {
                $has_unattributed_negative_adjustment = true;
            }

            continue;
        }

        $has_attributed_items = true;

        foreach ($item_amounts as $subscription_id => $item_amount) {
            $subscription_id = absint($subscription_id);

            if ($subscription_id <= 0) {
                continue;
            }

            $amounts[$subscription_id] = ($amounts[$subscription_id] ?? 0)
                + arraysubs_currency_amount_to_minor_units((float) $item_amount);
        }
    }

    if ($has_attributed_items) {
        if ($has_unattributed_negative_adjustment) {
            return [];
        }

        $factor = 10 ** max(0, wc_get_price_decimals());

        foreach ($amounts as $subscription_id => $amount_units) {
            $owns_charge = $amount_units > 0;

            /**
             * Filters whether a subscription owns the billed amount on an order.
             *
             * This filter may veto core ownership, for example when a composite
             * child has a zero-value history link to its billed parent.
             *
             * @param bool      $owns_charge     Whether core found a positive attributed charge.
             * @param \WC_Order $order           Candidate order.
             * @param int       $subscription_id Subscription ID.
             */
            $owns_charge = $owns_charge && (bool) apply_filters(
                'arraysubs_subscription_owns_order_charge',
                $owns_charge,
                $order,
                absint($subscription_id)
            );

            if (!$owns_charge) {
                unset($amounts[$subscription_id]);
                continue;
            }

            $amounts[$subscription_id] = (float) ($amount_units / $factor);
        }

        ksort($amounts, SORT_NUMERIC);

        return $amounts;
    }

    $legacy_owner_ids = [];

    foreach (arraysubs_get_subscription_ids_for_order($order) as $subscription_id) {
        /**
         * Filters legacy order-level charge ownership.
         *
         * @param bool      $owns_charge     Whether core found order linkage.
         * @param \WC_Order $order           Candidate order.
         * @param int       $subscription_id Subscription ID.
         */
        $owns_charge = (bool) apply_filters(
            'arraysubs_subscription_owns_order_charge',
            true,
            $order,
            absint($subscription_id)
        );

        if ($owns_charge) {
            $legacy_owner_ids[] = absint($subscription_id);
        }
    }

    $legacy_owner_ids = array_values(array_unique(array_filter($legacy_owner_ids)));
    $order_total = max(0.0, (float) $order->get_total());

    if (1 !== count($legacy_owner_ids) || $order_total <= 0) {
        return [];
    }

    return [$legacy_owner_ids[0] => $order_total];
}

/**
 * Get subscriptions that own a positive billed amount on an order.
 *
 * @param int|\WC_Order $order Order ID or object.
 * @return int[] Charge-owner subscription IDs.
 */
function arraysubs_get_order_charge_owner_ids($order): array
{
    return array_map(
        'absint',
        array_keys(arraysubs_get_subscription_order_charge_amounts($order))
    );
}

/**
 * Check whether a subscription owns a billed amount on an order.
 *
 * Composite products can keep parent orders in child histories while denying
 * the zero-value children ownership of the parent's charge.
 *
 * @param int|\WC_Order $order           Order ID or object.
 * @param int           $subscription_id Subscription ID.
 * @return bool True when the subscription owns part of the charge.
 */
function arraysubs_subscription_owns_order_charge($order, int $subscription_id): bool
{
    $subscription_id = absint($subscription_id);

    return $subscription_id > 0
        && in_array($subscription_id, arraysubs_get_order_charge_owner_ids($order), true);
}

/**
 * Get subscriptions from an order
 *
 * @param int|\WC_Order $order Order ID or object
 * @return array Array of subscription post objects
 */
function arraysubs_get_order_subscriptions($order): array
{
    if (is_numeric($order)) {
        $order = wc_get_order($order);
    }

    if (!$order) {
        return [];
    }

    $subscription_ids = arraysubs_get_subscription_ids_for_order($order);

    if (empty($subscription_ids)) {
        return [];
    }

    $subscriptions = [];

    foreach ($subscription_ids as $subscription_id) {
        $subscription = arraysubs_get_subscription($subscription_id);
        if ($subscription) {
            $subscriptions[] = $subscription;
        }
    }

    return $subscriptions;
}

/**
 * Normalize the JSON or array representation of subscription order history.
 *
 * @param mixed $value Stored `_order_ids` value.
 * @return int[] Unique positive order IDs.
 */
function arraysubs_normalize_subscription_order_ids($value): array
{
    if (is_string($value) && '' !== $value) {
        $value = json_decode($value, true);
    }

    if (!is_array($value)) {
        return [];
    }

    return array_values(array_unique(array_filter(array_map('absint', $value))));
}

/**
 * Get all orders for a subscription
 *
 * @param int    $subscription_id Subscription post ID
 * @param string $order_by Sort order: 'desc' (newest first) or 'asc' (oldest first)
 * @return array Array of WC_Order objects
 */
function arraysubs_get_subscription_orders(int $subscription_id, string $order_by = 'desc'): array
{
    $subscription_id = absint($subscription_id);

    if (!$subscription_id || !(arraysubs_get_subscription($subscription_id) instanceof \WP_Post)) {
        return [];
    }

    $order_ids = arraysubs_normalize_subscription_order_ids(
        get_post_meta($subscription_id, '_order_ids', true)
    );

    foreach (['_parent_order_id', '_original_order_id', '_pending_renewal_order_id'] as $meta_key) {
        $related_order_id = absint(get_post_meta($subscription_id, $meta_key, true));

        if ($related_order_id > 0) {
            $order_ids[] = $related_order_id;
        }
    }

    $order_ids = array_values(array_unique(array_filter(array_map('absint', $order_ids))));

    $orders = [];

    foreach ($order_ids as $order_id) {
        $order = wc_get_order($order_id);

        if (!$order instanceof \WC_Order) {
            continue;
        }

        // Treat subscription history as an index, not as authorization. A
        // stale or corrupted ID must never expose another customer's order.
        // Composite products may explicitly validate a parent-billed order
        // for a read-only child history through this filter.
        $include_order = arraysubs_order_belongs_to_subscription($order, $subscription_id);

        /**
         * Filters whether an indexed order belongs in a subscription's history.
         *
         * @param bool      $include_order   Whether core found a direct relationship.
         * @param \WC_Order $order           Candidate order.
         * @param int       $subscription_id Subscription ID.
         */
        $include_order = (bool) apply_filters(
            'arraysubs_subscription_history_includes_order',
            $include_order,
            $order,
            $subscription_id
        );

        if (!$include_order) {
            continue;
        }

        $orders[] = $order;
    }

    $order_by = 'asc' === strtolower($order_by) ? 'asc' : 'desc';

    // Sort orders by date, then ID for deterministic same-second results.
    usort($orders, function ($a, $b) use ($order_by) {
        $date_a = $a->get_date_created() ? $a->get_date_created()->getTimestamp() : 0;
        $date_b = $b->get_date_created() ? $b->get_date_created()->getTimestamp() : 0;

        $comparison = $date_a <=> $date_b;

        if (0 === $comparison) {
            $comparison = $a->get_id() <=> $b->get_id();
        }

        return 'desc' === $order_by ? -$comparison : $comparison;
    });

    return $orders;
}

/**
 * Get the latest settled order linked to a subscription.
 *
 * Refunded and zero-total paid orders remain settled and authoritative. Charge
 * ownership is deliberately not required here: a current cycle with no
 * refundable capacity (credit, discount, zero price, or fail-closed malformed
 * attribution) must block callers from walking backwards to an older charge.
 *
 * @param int $subscription_id Subscription post ID.
 * @return \WC_Order|null Latest settled order, or null when none exists.
 */
function arraysubs_get_latest_settled_subscription_order(int $subscription_id): ?\WC_Order
{
    foreach (arraysubs_get_subscription_orders($subscription_id, 'desc') as $order) {
        if ($order->is_paid() || $order->get_date_paid() !== null) {
            return $order;
        }
    }

    return null;
}

/**
 * Get parent order for a subscription
 *
 * @param int $subscription_id Subscription post ID
 * @return \WC_Order|null Order object or null
 */
function arraysubs_get_subscription_parent_order(int $subscription_id): ?\WC_Order
{
    $parent_order_id = get_post_meta($subscription_id, '_parent_order_id', true);

    if (empty($parent_order_id)) {
        return null;
    }

    $order = wc_get_order($parent_order_id);

    return $order ?: null;
}

/**
 * Add order to subscription's order history
 *
 * @param int $subscription_id Subscription post ID
 * @param int $order_id        Order ID to add
 * @return bool True on success
 */
function arraysubs_add_subscription_order(int $subscription_id, int $order_id): bool
{
    $subscription_id = absint($subscription_id);
    $order_id = absint($order_id);
    $order = wc_get_order($order_id);

    if (!arraysubs_subscription_matches_order_customer($order, $subscription_id)) {
        return false;
    }

    $order_ids = arraysubs_normalize_subscription_order_ids(
        get_post_meta($subscription_id, '_order_ids', true)
    );

    // Add order if not already present
    if (!in_array($order_id, $order_ids, true)) {
        $order_ids[] = $order_id;
        update_post_meta($subscription_id, '_order_ids', wp_json_encode($order_ids));
        return true;
    }

    return false;
}

/**
 * Check if order contains subscription products
 *
 * @param int|\WC_Order $order Order ID or object
 * @return bool True if order has subscriptions
 */
function arraysubs_order_contains_subscription($order): bool
{
    if (is_numeric($order)) {
        $order = wc_get_order($order);
    }

    if (!$order) {
        return false;
    }

    return !empty(arraysubs_get_subscription_ids_for_order($order));
}

/**
 * Get subscription by order and product
 *
 * @param int|\WC_Order $order Order ID or object
 * @param int           $product_id Product ID
 * @return \WP_Post|null Subscription post object or null
 */
function arraysubs_get_order_subscription_by_product($order, int $product_id): ?\WP_Post
{
    $subscriptions = arraysubs_get_order_subscriptions($order);

    foreach ($subscriptions as $subscription) {
        $sub_product_id = get_post_meta($subscription->ID, '_product_id', true);
        $sub_variation_id = get_post_meta($subscription->ID, '_variation_id', true);

        if ((int) $sub_product_id === $product_id || (int) $sub_variation_id === $product_id) {
            return $subscription;
        }
    }

    return null;
}

/**
 * Check if cart contains subscription products
 *
 * @return bool True if cart has subscriptions
 */
function arraysubs_cart_contains_subscription(): bool
{
    $cart = WC()->cart;

    if (!$cart) {
        return false;
    }

    foreach ($cart->get_cart() as $cart_item) {
        $product_id = $cart_item['product_id'];
        $variation_id = $cart_item['variation_id'] ?? 0;
        $check_id = $variation_id > 0 ? $variation_id : $product_id;

        if (arraysubs_is_subscription_product($check_id)) {
            return true;
        }
    }

    return false;
}
