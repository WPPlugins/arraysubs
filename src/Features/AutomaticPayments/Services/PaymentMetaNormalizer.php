<?php

/**
 * Payment Meta Normalizer
 *
 * Canonical lookup service for finding subscriptions and orders
 * across all meta key variants. Resolves relationships between
 * subscriptions and orders regardless of how they are stored.
 *
 * @package ArraySubs\Features\AutomaticPayments\Services
 * @since 1.0.0
 */

namespace ArraySubs\Features\AutomaticPayments\Services;

defined('ABSPATH') || exit;

/**
 * Payment Meta Normalizer Service
 */
class PaymentMetaNormalizer
{
    /**
     * Find subscription IDs linked to a WooCommerce order.
     *
     * @param int $order_id The WooCommerce order ID.
     * @return array Array of subscription post IDs.
     */
    public static function findSubscriptionIdsForOrder(int $order_id): array
    {
        $subscription_ids = [];

        $order = \wc_get_order($order_id);

        if (! $order instanceof \WC_Order) {
            return [];
        }

        // Core owns the order-to-subscription contract. Besides using the
        // HPOS-safe WC order API, the helper validates customer identity and
        // consults reverse links only when direct relationship metadata is
        // absent. Keep the local implementation below solely as a defensive
        // fallback for unusual bootstrap contexts where core functions have
        // not loaded yet.
        if (\function_exists('arraysubs_get_subscription_ids_for_order')) {
            return \array_values(\array_unique(\array_filter(\array_map(
                'absint',
                \arraysubs_get_subscription_ids_for_order($order)
            ))));
        }

        $order_subscription_ids = $order->get_meta('_subscription_ids', true);

        if (\is_array($order_subscription_ids)) {
            $subscription_ids = \array_merge($subscription_ids, \array_map('intval', $order_subscription_ids));
        }

        $direct_subscription_id = (int) $order->get_meta('_subscription_id', true);
        if ($direct_subscription_id > 0) {
            $subscription_ids[] = $direct_subscription_id;
        }

        $arraysubs_subscription_id = (int) $order->get_meta('_arraysubs_subscription_id', true);
        if ($arraysubs_subscription_id > 0) {
            $subscription_ids[] = $arraysubs_subscription_id;
        }

        foreach ($order->get_items() as $item) {
            $item_subscription_id = (int) $item->get_meta('_subscription_id', true);

            if ($item_subscription_id > 0) {
                $subscription_ids[] = $item_subscription_id;
            }
        }

        // Reverse links are a fallback only. Merging them into direct order
        // metadata could let a stale subscription pointer expand the trusted
        // set of subscriptions for a paid order.
        if (empty($subscription_ids)) {
            $by_order = self::getPosts([
                'post_type'   => 'arraysubs_data',
                'post_status' => 'any',
                'meta_query'  => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
                    'relation' => 'OR',
                    [
                        'key'   => '_parent_order_id',
                        'value' => $order_id,
                    ],
                    [
                        'key'   => '_pending_renewal_order_id',
                        'value' => $order_id,
                    ],
                ],
                'fields'      => 'ids',
                'numberposts' => 50,
            ]);

            if (! empty($by_order)) {
                $subscription_ids = \array_merge($subscription_ids, \array_map('intval', $by_order));
            }
        }

        return \array_values(\array_unique(\array_filter(\array_map('intval', $subscription_ids))));
    }

    /**
     * Find subscriptions that canonically own a positive charge on an order.
     *
     * Relationship metadata is deliberately not enough here. Composite Box
     * and Bundle children share the parent order for history and entitlement
     * purposes but are externally billed at zero by their parent.
     *
     * @param int $order_id WooCommerce order ID.
     * @return int[] Canonical positive charge-owner IDs.
     */
    public static function findChargeOwnerSubscriptionIdsForOrder(int $order_id): array
    {
        $order = \wc_get_order($order_id);

        if (
            ! $order instanceof \WC_Order
            || ! \function_exists('arraysubs_get_order_charge_owner_ids')
        ) {
            return [];
        }

        $linked_ids = self::findSubscriptionIdsForOrder($order_id);
        $owner_ids  = \array_values(\array_unique(\array_filter(\array_map(
            'absint',
            \arraysubs_get_order_charge_owner_ids($order)
        ))));

        // Charge allocation is authorization, while linkage proves that the
        // subscription actually belongs to this exact order and customer.
        return \array_values(\array_intersect($owner_ids, $linked_ids));
    }

    /**
     * Find the WooCommerce order linked to a subscription.
     *
     * @param int    $subscription_id The subscription post ID.
     * @param string $type            Order type: 'initial' or 'renewal'.
     * @return int Order ID or 0 if not found.
     */
    public static function findOrderForSubscription(int $subscription_id, string $type = 'initial'): int
    {
        if ('renewal' === $type) {
            $renewal_order = self::getPostMeta($subscription_id, '_pending_renewal_order_id');
            return $renewal_order ? (int) $renewal_order : 0;
        }

        $parent_order_id = self::getPostMeta($subscription_id, '_parent_order_id');
        if ($parent_order_id) {
            return (int) $parent_order_id;
        }

        $order_id = self::getPostMeta($subscription_id, '_order_id');
        if ($order_id) {
            return (int) $order_id;
        }

        $original_order_id = self::getPostMeta($subscription_id, '_original_order_id');
        if ($original_order_id) {
            return (int) $original_order_id;
        }

        $order_ids_json = self::getPostMeta($subscription_id, '_order_ids');
        $order_ids      = ! empty($order_ids_json) ? \json_decode($order_ids_json, true) : [];

        if (\is_array($order_ids) && ! empty($order_ids)) {
            return (int) \reset($order_ids);
        }

        return 0;
    }

    /**
     * Get the full gateway context for a subscription.
     *
     * @param int $subscription_id The subscription post ID.
     * @return array Gateway context data.
     */
    public static function getGatewayContext(int $subscription_id): array
    {
        return [
            'gateway_slug'        => self::getPostMeta($subscription_id, '_payment_gateway'),
            'customer_id'         => self::getPostMeta($subscription_id, '_gateway_customer_id'),
            'payment_method_id'   => self::getPostMeta($subscription_id, '_gateway_payment_method_id'),
            'session_id'          => self::getPostMeta($subscription_id, '_gateway_session_id'),
            'gateway_status'      => self::getPostMeta($subscription_id, '_gateway_status'),
            'transaction_id'      => self::getPostMeta($subscription_id, '_last_gateway_transaction_id'),
            'brand'               => self::getPostMeta($subscription_id, '_payment_method_brand'),
            'last4'               => self::getPostMeta($subscription_id, '_payment_method_last4'),
            'expiry_month'        => (int) self::getPostMeta($subscription_id, '_payment_method_expiry_month'),
            'expiry_year'         => (int) self::getPostMeta($subscription_id, '_payment_method_expiry_year'),
            'payment_method_type' => self::getPostMeta($subscription_id, '_payment_method_type'),
            'cancellation_source' => self::getPostMeta($subscription_id, '_cancellation_source'),
            'order_id'            => self::findOrderForSubscription($subscription_id),
        ];
    }

    /**
     * Find the only subscription for a gateway customer ID and gateway slug.
     *
     * Gateway customer IDs are account-scoped and are intentionally shared by
     * every subscription owned by that account. They may therefore be used as
     * a fallback only when exactly one subscription matches; selecting the
     * first match can attribute an order or webhook to an unrelated contract.
     *
     * @param string $gateway_customer_id The remote customer ID.
     * @param string $gateway_slug        The gateway slug.
     * @return int Subscription ID or 0 if not found.
     */
    public static function findSubscriptionByGatewayCustomer(string $gateway_customer_id, string $gateway_slug): int
    {
        if ('' === $gateway_customer_id || '' === $gateway_slug) {
            return 0;
        }

        $subscriptions = self::getPosts([
            'post_type'   => 'arraysubs_data',
            'post_status' => 'any',
            'meta_query'  => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
                'relation' => 'AND',
                [
                    'key'   => '_gateway_customer_id',
                    'value' => $gateway_customer_id,
                ],
                [
                    'key'   => '_payment_gateway',
                    'value' => $gateway_slug,
                ],
            ],
            'fields'      => 'ids',
            'numberposts' => 2,
        ]);

        $subscription_ids = \array_values(\array_unique(\array_filter(\array_map('absint', $subscriptions))));

        return 1 === \count($subscription_ids) ? (int) $subscription_ids[0] : 0;
    }

    /**
     * Verify an orderless gateway event against a subscription's stored scope.
     *
     * A signed webhook proves that the gateway sent the event, but it does not
     * prove that arbitrary metadata names the right local subscription. Both
     * the gateway and remote customer must already match before an orderless
     * event may mutate subscription data.
     *
     * @param int    $subscription_id    Subscription post ID.
     * @param string $gateway_customer_id Remote gateway customer ID.
     * @param string $gateway_slug        Gateway slug.
     * @return bool True when the stored gateway scope matches exactly.
     */
    public static function subscriptionMatchesGatewayCustomer(
        int $subscription_id,
        string $gateway_customer_id,
        string $gateway_slug
    ): bool {
        if ($subscription_id <= 0 || '' === $gateway_customer_id || '' === $gateway_slug) {
            return false;
        }

        $subscription = \get_post($subscription_id);
        if (! $subscription instanceof \WP_Post || 'arraysubs_data' !== $subscription->post_type) {
            return false;
        }

        $stored_customer_id = (string) self::getPostMeta($subscription_id, '_gateway_customer_id');
        $stored_gateway     = (string) self::getPostMeta($subscription_id, '_payment_gateway');

        return '' !== $stored_customer_id
            && '' !== $stored_gateway
            && \hash_equals($stored_customer_id, $gateway_customer_id)
            && \hash_equals($stored_gateway, $gateway_slug);
    }

    /**
     * Find subscriptions that match an exact gateway payment method.
     *
     * Customer IDs are shared account-wide, while a payment-method ID scopes a
     * Stripe card update or expiry event to the subscriptions that actually use
     * that method. Requiring both values prevents an account-level event from
     * mutating every subscription merely because they share a customer.
     *
     * @param string $gateway_customer_id The remote customer ID.
     * @param string $payment_method_id    The remote payment method ID.
     * @param string $gateway_slug         Gateway slug.
     * @return int[] Matching subscription IDs.
     */
    public static function findSubscriptionIdsByGatewayPaymentMethod(
        string $gateway_customer_id,
        string $payment_method_id,
        string $gateway_slug
    ): array {
        if ('' === $gateway_customer_id || '' === $payment_method_id || '' === $gateway_slug) {
            return [];
        }

        $subscriptions = self::getPosts([
            'post_type'      => 'arraysubs_data',
            'post_status'    => 'any',
            'posts_per_page' => 50,
            'meta_query'     => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
                'relation' => 'AND',
                [
                    'key'   => '_gateway_customer_id',
                    'value' => $gateway_customer_id,
                ],
                [
                    'key'   => '_gateway_payment_method_id',
                    'value' => $payment_method_id,
                ],
                [
                    'key'   => '_payment_gateway',
                    'value' => $gateway_slug,
                ],
            ],
            'fields'         => 'ids',
        ]);

        return \array_values(\array_unique(\array_filter(\array_map('absint', $subscriptions))));
    }

    /**
     * Find subscriptions bound to a gateway payment method, whoever its
     * customer is.
     *
     * For a provider whose payment-method IDs are globally unique (Stripe
     * `pm_…`) the method alone identifies the binding; this serves events
     * that name the method but not the customer, such as a mandate update
     * whose PaymentMethod can no longer be read.
     *
     * @param string $payment_method_id Gateway payment method ID.
     * @param string $gateway_slug      Canonical gateway slug.
     * @return int[] Subscription IDs.
     */
    public static function findSubscriptionIdsByGatewayPaymentMethodId(
        string $payment_method_id,
        string $gateway_slug
    ): array {
        if ('' === $payment_method_id || '' === $gateway_slug) {
            return [];
        }

        $subscriptions = self::getPosts([
            'post_type'      => 'arraysubs_data',
            'post_status'    => 'any',
            'posts_per_page' => 50,
            'meta_query'     => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
                'relation' => 'AND',
                [
                    'key'   => '_gateway_payment_method_id',
                    'value' => $payment_method_id,
                ],
                [
                    'key'   => '_payment_gateway',
                    'value' => $gateway_slug,
                ],
            ],
            'fields'         => 'ids',
        ]);

        return \array_values(\array_unique(\array_filter(\array_map('absint', $subscriptions))));
    }

    /**
     * Find a subscription by gateway session ID.
     *
     * @param string $session_id The gateway checkout session ID.
     * @return int Subscription ID or 0 if not found.
     */
    public static function findSubscriptionByGatewaySession(string $session_id): int
    {
        $subscriptions = self::getPosts([
            'post_type'   => 'arraysubs_data',
            'post_status' => 'any',
            'meta_key'    => '_gateway_session_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
            'meta_value'  => $session_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
            'fields'      => 'ids',
            'numberposts' => 1,
        ]);

        return ! empty($subscriptions) ? (int) $subscriptions[0] : 0;
    }

    /**
     * Cross-resolve missing order/subscription/customer identifiers.
     *
     * @param array{subscription_id?: int, order_id?: int, customer_id?: int} $resolved Current IDs.
     * @return array{subscription_id: int, order_id: int, customer_id: int}
     */
    public function resolve(array $resolved): array
    {
        $result = [
            'subscription_id' => (int) ($resolved['subscription_id'] ?? 0),
            'order_id'        => (int) ($resolved['order_id'] ?? 0),
            'customer_id'     => (int) ($resolved['customer_id'] ?? 0),
        ];

        if ($result['subscription_id'] <= 0 && $result['order_id'] > 0) {
            $subscription_ids = self::findSubscriptionIdsForOrder($result['order_id']);

            if (1 === count($subscription_ids)) {
                $result['subscription_id'] = (int) $subscription_ids[0];
            }
        }

        if ($result['order_id'] <= 0 && $result['subscription_id'] > 0) {
            $result['order_id'] = self::findOrderForSubscription($result['subscription_id'], 'renewal')
                ?: self::findOrderForSubscription($result['subscription_id'], 'initial');
        }

        if ($result['customer_id'] <= 0 && $result['subscription_id'] > 0) {
            $result['customer_id'] = (int) self::getPostMeta($result['subscription_id'], '_customer_id');
        }

        return $result;
    }

    /**
     * Read a single post meta value.
     *
     * @param int    $post_id  Post ID.
     * @param string $meta_key Meta key.
     * @return mixed
     */
    private static function getPostMeta(int $post_id, string $meta_key)
    {
        if (! \function_exists('get_post_meta')) {
            return '';
        }

        return \call_user_func('get_post_meta', $post_id, $meta_key, true);
    }

    /**
     * Query posts via a local wrapper for static-analysis safety.
     *
     * @param array $args Query arguments.
     * @return array
     */
    private static function getPosts(array $args): array
    {
        if (! \function_exists('get_posts')) {
            return [];
        }

        $posts = \call_user_func('get_posts', $args);

        return \is_array($posts) ? $posts : [];
    }
}
