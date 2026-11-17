<?php

/**
 * CartFlows integration.
 *
 * A CartFlows one-click offer is charged after checkout has already finished,
 * so a subscription product bought from an upsell or downsell step never passes
 * through the normal cart-to-subscription path. This service picks the offer up
 * and hands the resulting order back to the checkout feature.
 *
 * CartFlows fires `cartflows_offer_product_processed` with
 * ($order, $product_data, $child_order). `$child_order` is only an order when
 * the flow is set to create separate offer orders; otherwise it is null and the
 * offer product was appended to the original order instead. Both shapes are
 * handled here.
 *
 * The offer hook ships with CartFlows Pro, so on a free-only CartFlows install
 * nothing below ever runs.
 *
 * @package ArraySubs\Features\Integrations\Services
 */

namespace ArraySubs\Features\Integrations\Services;

defined('ABSPATH') || exit;

use ArraySubs\Supports\GatewayMetaStore;

/**
 * Class CartFlows
 */
class CartFlows
{
    /**
     * Enable auto-loading.
     *
     * @var bool
     */
    public static $loadable = true;

    /**
     * Subscription meta marking an offer-created subscription.
     *
     * @var string
     */
    public const OFFER_META = '_arraysubs_cartflows_offer';

    /**
     * Constructor.
     */
    public function __construct()
    {
        add_action('init', [$this, 'bootstrap'], 20);
    }

    /**
     * Register hooks once CartFlows is confirmed present.
     *
     * @return void
     */
    public function bootstrap(): void
    {
        if (!arraysubs_is_cartflows_active() || !arraysubs_is_integration_enabled('cartflows')) {
            return;
        }

        // Primary path for offers that get their own order. Priority 5 puts this
        // ahead of OrderIntegration::activateSubscriptionsFromOrder() at 10, so
        // the subscription exists by the time core activates it, captures the
        // payment token from the order that carried the charge, and schedules
        // the first renewal. No special-case activation needed.
        add_action('arraysubs_order_paid', [$this, 'onOrderPaid'], 5, 2);

        // Covers the funnel setting where the offer product is appended to the
        // original order instead: that order was paid long before the offer, so
        // no `arraysubs_order_paid` will fire for it again.
        add_action('cartflows_offer_product_processed', [$this, 'onOfferProcessed'], 20, 3);
    }

    /**
     * Handle a CartFlows offer order that WooCommerce just marked paid.
     *
     * @param int   $order_id Order ID.
     * @param mixed $order    Order object.
     * @return void
     */
    public function onOrderPaid($order_id, $order = null): void
    {
        $order = $order instanceof \WC_Order ? $order : wc_get_order(absint($order_id));

        if (!$order instanceof \WC_Order || !$this->isOfferOrder($order)) {
            return;
        }

        // Core's listener on this same hook activates at priority 10 — but only
        // on the order's first paid transition, because it bails once
        // `_subscription_payment_processed` is stamped. On any later transition
        // (processing -> completed) it will not run, so this has to activate.
        $defer_activation = 'yes' !== $order->get_meta('_subscription_payment_processed', true);

        $this->createSubscriptionsForOffer($order, null, [], $defer_activation);
    }

    /**
     * Whether WooCommerce order is one CartFlows created for an offer step.
     *
     * @param \WC_Order $order Order object.
     * @return bool
     */
    private function isOfferOrder(\WC_Order $order): bool
    {
        if ('yes' !== $order->get_meta('_cartflows_offer', true)) {
            return false;
        }

        if ('yes' === $order->get_meta('_is_renewal_order', true)) {
            return false;
        }

        if ('plan_switch_checkout' === $order->get_meta('_arraysubs_order_type', true)) {
            return false;
        }

        return !$order->has_status('checkout-draft');
    }

    /**
     * Turn an accepted offer into a subscription.
     *
     * @param mixed $order        Parent order the funnel started from.
     * @param mixed $product_data Offer product data from CartFlows.
     * @param mixed $child_order  Separate offer order, or null when the offer
     *                            product was added to the parent order.
     * @return void
     */
    public function onOfferProcessed($order, $product_data = [], $child_order = null): void
    {
        $parent_order = $order instanceof \WC_Order ? $order : null;
        $target_order = $child_order instanceof \WC_Order ? $child_order : $parent_order;

        if (!$target_order instanceof \WC_Order) {
            return;
        }

        $this->createSubscriptionsForOffer($target_order, $parent_order, $product_data);
    }

    /**
     * Build subscriptions for whichever order carries the offer product.
     *
     * Safe to call more than once for the same order: line items that already
     * own a subscription are skipped, so a funnel with several offer steps adds
     * one subscription per new line and nothing more.
     *
     * @param \WC_Order      $target_order     Order carrying the offer product.
     * @param \WC_Order|null $parent_order     Order the funnel started from.
     * @param mixed          $product_data     Offer product data from CartFlows.
     * @param bool           $defer_activation Leave the initial-payment transition
     *                                         to core's `arraysubs_order_paid` listener.
     * @return void
     */
    private function createSubscriptionsForOffer(
        \WC_Order $target_order,
        ?\WC_Order $parent_order,
        $product_data,
        bool $defer_activation = false
    ): void {
        $parent_order = $this->resolveParentOrder($target_order, $parent_order);
        $before       = $this->getOrderSubscriptionIds($target_order);

        /**
         * Ask the checkout feature to process this order. The rescan flag matters
         * for the shared-order case: the parent order already produced
         * subscriptions at checkout, and without it the offer line would be
         * skipped entirely.
         */
        do_action('arraysubs_create_subscriptions_for_order', $target_order, true);

        $after   = $this->getOrderSubscriptionIds($target_order);
        $new_ids = array_values(array_diff($after, $before));

        if (empty($new_ids)) {
            return;
        }

        // CartFlows records upsell/downsell on the offer order, not in $product_data.
        $offer_type = sanitize_key((string) $target_order->get_meta('_cartflows_offer_type', true)) ?: 'offer';
        $step_id    = is_array($product_data) ? absint($product_data['step_id'] ?? 0) : 0;

        foreach ($new_ids as $subscription_id) {
            update_post_meta($subscription_id, self::OFFER_META, 'yes');
            update_post_meta($subscription_id, self::OFFER_META . '_type', $offer_type);

            if ($step_id > 0) {
                update_post_meta($subscription_id, self::OFFER_META . '_step_id', $step_id);
            }

            if ($parent_order instanceof \WC_Order && $parent_order->get_id() !== $target_order->get_id()) {
                update_post_meta($subscription_id, self::OFFER_META . '_parent_order_id', $parent_order->get_id());
                $this->inheritPaymentToken($subscription_id, $target_order, $parent_order);
            }

            $this->recordSubscriptionNote($subscription_id, $target_order, $parent_order);
        }

        $target_order->add_order_note(
            sprintf(
                /* translators: %d: number of subscriptions created. */
                _n(
                    'ArraySubs created %d subscription from this CartFlows offer.',
                    'ArraySubs created %d subscriptions from this CartFlows offer.',
                    count($new_ids),
                    'arraysubs'
                ),
                count($new_ids)
            )
        );

        // When the offer product was appended to an order that WooCommerce had
        // already marked paid, no further `arraysubs_order_paid` will fire for
        // it, so the new subscriptions would sit pending forever.
        if (!$defer_activation && $this->isOrderPaid($target_order)) {
            do_action('arraysubs_activate_subscriptions_from_order', $target_order, $new_ids);
        }
    }

    /**
     * Work out which order the funnel started from.
     *
     * @param \WC_Order      $target_order Order carrying the offer product.
     * @param \WC_Order|null $parent_order Parent order passed by the caller, if any.
     * @return \WC_Order|null
     */
    private function resolveParentOrder(\WC_Order $target_order, ?\WC_Order $parent_order): ?\WC_Order
    {
        if ($parent_order instanceof \WC_Order) {
            return $parent_order;
        }

        $parent_id = absint($target_order->get_meta('_cartflows_offer_parent_id', true));

        if ($parent_id <= 0 || $parent_id === $target_order->get_id()) {
            return null;
        }

        $resolved = wc_get_order($parent_id);

        return $resolved instanceof \WC_Order ? $resolved : null;
    }

    /**
     * Read the subscription IDs currently recorded against an order.
     *
     * @param \WC_Order $order Order object.
     * @return int[]
     */
    private function getOrderSubscriptionIds(\WC_Order $order): array
    {
        $ids = get_post_meta($order->get_id(), '_subscription_ids', true);

        if (!is_array($ids)) {
            return [];
        }

        return array_values(array_filter(array_map('absint', $ids)));
    }

    /**
     * Whether WooCommerce considers the order paid.
     *
     * @param \WC_Order $order Order object.
     * @return bool
     */
    private function isOrderPaid(\WC_Order $order): bool
    {
        if (method_exists($order, 'is_paid')) {
            return (bool) $order->is_paid();
        }

        return $order->has_status(['processing', 'completed']);
    }

    /**
     * Give the subscription the parent order's stored payment token.
     *
     * CartFlows charges the offer off-session against the token captured at
     * checkout and does not attach that token to the offer order, so without
     * this the subscription would have no card on file to renew against.
     *
     * @param int            $subscription_id Subscription ID.
     * @param \WC_Order      $target_order    Order the subscription was built from.
     * @param \WC_Order      $parent_order    Original checkout order.
     * @return void
     */
    private function inheritPaymentToken(int $subscription_id, \WC_Order $target_order, \WC_Order $parent_order): void
    {
        if (!class_exists('WC_Payment_Tokens')) {
            return;
        }

        if (!empty(get_post_meta($subscription_id, '_payment_token_id', true))) {
            return;
        }

        if (!empty($target_order->get_payment_tokens())) {
            return;
        }

        // Only inherit within the same gateway, otherwise the token cannot be charged.
        if ($target_order->get_payment_method() !== $parent_order->get_payment_method()) {
            return;
        }

        $tokens = $parent_order->get_payment_tokens();

        if (empty($tokens)) {
            return;
        }

        $token = \WC_Payment_Tokens::get(absint(reset($tokens)));

        if (!$token instanceof \WC_Payment_Token) {
            return;
        }

        if (absint($token->get_user_id()) !== absint($parent_order->get_customer_id())) {
            return;
        }

        $meta_result = GatewayMetaStore::persist(
            $subscription_id,
            [
                '_payment_token_id'    => $token->get_id(),
                '_payment_method_token' => $token->get_token(),
            ]
        );

        if (is_wp_error($meta_result)) {
            $this->logGatewayMetaError($subscription_id, $meta_result);

            /**
             * Fires when offer-order gateway context could not be persisted.
             *
             * The error object is in-process only. Listeners may schedule a
             * metadata-only retry using identifiers, never payment processing.
             *
             * @param int       $subscription_id Subscription post ID.
             * @param int       $order_id        Exact offer order ID.
             * @param \WP_Error $error           Persistence error.
             */
            do_action(
                'arraysubs_gateway_context_persist_failed',
                $subscription_id,
                $target_order->get_id(),
                $meta_result
            );
        }
    }

    /**
     * Log a gateway-meta failure without exposing provider credentials.
     *
     * @param int       $subscription_id Subscription post ID.
     * @param \WP_Error $error           Safe service error.
     * @return void
     */
    private function logGatewayMetaError(int $subscription_id, \WP_Error $error): void
    {
        if (!function_exists('wc_get_logger')) {
            return;
        }

        try {
            wc_get_logger()->error(
                sprintf(
                    'Gateway metadata operation failed for subscription #%1$d (%2$s).',
                    $subscription_id,
                    sanitize_key((string) $error->get_error_code())
                ),
                ['source' => 'arraysubs-gateway-meta']
            );
        } catch (\Throwable) {
            // Logging must never interrupt offer processing.
        }
    }

    /**
     * Log where the subscription came from.
     *
     * @param int            $subscription_id Subscription ID.
     * @param \WC_Order      $target_order    Order the subscription was built from.
     * @param \WC_Order|null $parent_order    Original checkout order.
     * @return void
     */
    private function recordSubscriptionNote(int $subscription_id, \WC_Order $target_order, ?\WC_Order $parent_order): void
    {
        if (!function_exists('arraysubs_add_subscription_note')) {
            return;
        }

        $note = $parent_order instanceof \WC_Order && $parent_order->get_id() !== $target_order->get_id()
            ? sprintf(
                /* translators: 1: offer order number, 2: original checkout order number. */
                __('Created from a CartFlows offer on order #%1$s (funnel started on order #%2$s).', 'arraysubs'),
                $target_order->get_order_number(),
                $parent_order->get_order_number()
            )
            : sprintf(
                /* translators: %s: order number. */
                __('Created from a CartFlows offer added to order #%s.', 'arraysubs'),
                $target_order->get_order_number()
            );

        arraysubs_add_subscription_note($subscription_id, $note, 'private');
    }
}
