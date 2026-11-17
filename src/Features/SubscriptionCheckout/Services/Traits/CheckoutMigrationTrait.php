<?php

/**
 * Checkout Migration Trait
 *
 * Handles checkout-time plan switching / migration for existing subscribers,
 * including pricing adjustments, proration, order metadata, and processing.
 *
 * @package ArraySubs\Features\SubscriptionCheckout\Services\Traits
 */

namespace ArraySubs\Features\SubscriptionCheckout\Services\Traits;

defined('ABSPATH') || exit;

use ArraySubs\Features\AutomaticPayments\Services\BillingClockOwnership;
use ArraySubs\Features\PlanSwitching\Services\PlanManager;
use ArraySubs\Features\PlanSwitching\Services\ProrationCalculator;
use ArraySubs\Supports\ActionScheduler;

/**
 * Checkout migration methods
 */
trait CheckoutMigrationTrait
{
    /**
     * Orders whose checkout migration this request is finalizing.
     *
     * @var array<int, true>
     */
    private static array $checkout_migrations_in_progress = [];

    /**
     * Orders this request already queued a checkout-migration retry for.
     *
     * One payment fires several paid signals in the same request; they share
     * one retry.
     *
     * @var array<int, true>
     */
    private static array $checkout_migration_retries_queued = [];

    /**
     * Orders the Store API pay-for-order requests being answered pay,
     * innermost request last.
     *
     * @var int[]
     */
    private static array $store_api_pay_order_ids = [];

    /**
     * Billing email each Store API pay-for-order request's order had before
     * WooCommerce saved the request's address on it, keyed by order ID.
     *
     * @var array<int, string>
     */
    private static array $store_api_pay_order_emails = [];

    /**
     * Apply checkout migration pricing to an eligible cart item.
     *
     * @param \WC_Cart $cart Cart object.
     * @return void
     */
    public function applyCheckoutMigrationPricing($cart): void
    {
        if (is_admin() && !defined('DOING_AJAX')) {
            return;
        }

        if (!$cart || !method_exists($cart, 'get_cart')) {
            return;
        }

        $summary = $this->getSubscriptionCartSummary($cart);

        foreach ($cart->get_cart() as $cart_item_key => $cart_item) {
            $check_id = $this->getCartItemProductId($cart_item);

            if ($check_id <= 0 || !arraysubs_is_subscription_product($check_id)) {
                continue;
            }

            $subscription_data = arraysubs_get_cart_item_subscription_data($cart_item);
            if (is_array($subscription_data) && isset($cart_item['data']) && method_exists($cart_item['data'], 'set_price')) {
                // Preserve the $0 trial price set by beforeCalculateTotals (priority 10).
                $has_trial = !empty($subscription_data['trial_length']) && (int) $subscription_data['trial_length'] > 0;

                if ($has_trial) {
                    $price = 0;
                } else {
                    $quantity = max(1, absint($cart_item['quantity'] ?? 1));
                    $gateway_context = function_exists('arraysubs_get_current_renewal_sync_gateway_context')
                        ? arraysubs_get_current_renewal_sync_gateway_context()
                        : ['id' => '', 'gateway' => null];
                    $sync_context = function_exists('arraysubs_get_renewal_sync_context')
                        ? arraysubs_get_renewal_sync_context($subscription_data, $quantity, '', (string) $gateway_context['id'], $gateway_context['gateway'])
                        : ['applies' => false];
                    $price = !empty($sync_context['applies'])
                        ? (float) $sync_context['initial_unit_amount']
                        : (float) ($subscription_data['price'] ?? $cart_item['data']->get_price());
                }

                $cart_item['data']->set_price($price);
            }

            unset($cart->cart_contents[$cart_item_key]['arraysubs_checkout_migration']);
        }

        if (!function_exists('arraysubs_can_auto_migrate_subscription_on_checkout') || !arraysubs_can_auto_migrate_subscription_on_checkout()) {
            return;
        }

        if (($summary['subscription_item_count'] ?? 0) !== 1 || ($summary['distinct_subscription_count'] ?? 0) !== 1) {
            return;
        }

        $identity = $this->getCheckoutIdentity();
        if (($identity['customer_id'] ?? 0) <= 0 && empty($identity['email'])) {
            return;
        }

        $target_product_id = (int) ($summary['first_subscription_product_id'] ?? 0);
        $quantity = (int) ($summary['quantities'][$target_product_id] ?? 1);
        $migration_context = $this->getCheckoutMigrationContext($target_product_id, $quantity, $identity);

        if (!$migration_context['eligible']) {
            return;
        }

        foreach ($cart->get_cart() as $cart_item_key => $cart_item) {
            if ($this->getCartItemProductId($cart_item) !== $target_product_id) {
                continue;
            }

            $cart->cart_contents[$cart_item_key]['arraysubs_checkout_migration'] = $migration_context;

            if (isset($cart_item['data']) && method_exists($cart_item['data'], 'set_price')) {
                $cart_item['data']->set_price((float) $migration_context['display_price']);
            }
        }
    }

    /**
     * Append checkout migration details to subscription cart metadata.
     *
     * @param array $details   Existing metadata rows.
     * @param array $cart_item Cart item data.
     * @param array $data      Subscription data.
     * @param int   $quantity  Cart item quantity.
     * @return array
     */
    public function appendCheckoutMigrationCartItemData(array $details, array $cart_item, array $data, int $quantity): array
    {
        $migration = $cart_item['arraysubs_checkout_migration'] ?? null;

        if (!is_array($migration) || empty($migration['eligible'])) {
            return $details;
        }

        $details[] = [
            'key'       => __('Checkout action', 'arraysubs'),
            'value'     => sprintf(
                /* translators: %s: current product name */
                __('Replaces your current %s subscription', 'arraysubs'),
                esc_html($migration['current_product_name'])
            ),
            'className' => 'arraysubs-subscription-meta arraysubs-subscription-meta--migration-action',
        ];

        if (!empty($migration['proration']['credit_amount'])) {
            $details[] = [
                'key'       => __('Credit applied', 'arraysubs'),
                'value'     => wp_kses_post($migration['proration']['formatted']['credit'] ?? wc_price($migration['proration']['credit_amount'])),
                'className' => 'arraysubs-subscription-meta arraysubs-subscription-meta--migration-credit',
            ];
        }

        return $details;
    }

    /**
     * Keep gateways that own the billing clock away from a checkout migration.
     *
     * A checkout migration is a one-time charge for the plan change; the
     * subscription keeps its own billing. A gateway that owns the billing
     * clock (PayPal, Paddle) pays a subscription line by starting a recurring
     * agreement for the subscription it finds, which here is the subscription
     * being replaced.
     *
     * @param array<string, \WC_Payment_Gateway> $available_gateways Available payment gateways.
     * @return array<string, \WC_Payment_Gateway>
     */
    public function maybeHideBillingClockGatewaysForCheckoutMigration($available_gateways)
    {
        if (!is_array($available_gateways) || empty($available_gateways) || !$this->paymentIsForCheckoutMigration()) {
            return $available_gateways;
        }

        foreach ($available_gateways as $gateway_id => $gateway) {
            if (BillingClockOwnership::forGateway($gateway)) {
                unset($available_gateways[$gateway_id]);
            }
        }

        return $available_gateways;
    }

    /**
     * Remember the order a Store API pay-for-order request pays.
     *
     * The block checkout pays an existing order through
     * POST /wc/store/v1/checkout/{order_id}. That route checks the chosen
     * gateway against the available gateways before it saves it on the
     * order, so a gateway hidden here is refused before the order changes.
     *
     * Other REST requests, including ones dispatched while a pay-for-order
     * request runs, leave the remembered order alone.
     *
     * @param mixed            $response Response short-circuit, passed through.
     * @param mixed            $handler  Route handler.
     * @param \WP_REST_Request $request  Request.
     * @return mixed
     */
    public function rememberCheckoutMigrationPayOrderRequest($response, $handler, $request)
    {
        $order_id = $this->getStoreApiPayOrderRequestId($request);

        if ($order_id > 0) {
            self::$store_api_pay_order_ids[] = $order_id;

            $order = wc_get_order($order_id);
            if ($order instanceof \WC_Order && !isset(self::$store_api_pay_order_emails[$order_id])) {
                self::$store_api_pay_order_emails[$order_id] = sanitize_email($order->get_billing_email());
            }
        }

        return $response;
    }

    /**
     * Forget a Store API pay-for-order request once it is answered.
     *
     * @param mixed                 $response Response, passed through.
     * @param mixed                 $handler  Route handler.
     * @param \WP_REST_Request|null $request  Request.
     * @return mixed
     */
    public function forgetCheckoutMigrationPayOrderRequest($response, $handler = null, $request = null)
    {
        $order_id = $this->getStoreApiPayOrderRequestId($request);

        if ($order_id > 0) {
            array_pop(self::$store_api_pay_order_ids);

            if (!in_array($order_id, self::$store_api_pay_order_ids, true)) {
                unset(self::$store_api_pay_order_emails[$order_id]);
            }
        }

        return $response;
    }

    /**
     * The billing email an order had when its Store API pay-for-order request
     * began, or '' outside such a request.
     *
     * @param int $order_id Order ID.
     * @return string
     */
    private function getStoreApiPayOrderOriginalEmail(int $order_id): string
    {
        return self::$store_api_pay_order_emails[$order_id] ?? '';
    }

    /**
     * The order a Store API pay-for-order request pays, or 0 for any other request.
     *
     * WordPress matches REST routes case-insensitively, so every spelling of
     * the route it serves (/wc/store/v1/Checkout/{id}, say) counts.
     *
     * @param mixed $request Request.
     * @return int
     */
    private function getStoreApiPayOrderRequestId($request): int
    {
        return $request instanceof \WP_REST_Request
            && 1 === preg_match('#^/wc/store(?:/v\d+)?/checkout/(\d+)/?$#i', (string) $request->get_route(), $matches)
                ? absint($matches[1])
                : 0;
    }

    /**
     * Whether a Store API pay-for-order request for this order is being answered.
     *
     * @param int $order_id Order ID.
     * @return bool
     */
    private function isStoreApiPayOrderRequest(int $order_id): bool
    {
        return $order_id > 0 && in_array($order_id, self::$store_api_pay_order_ids, true);
    }

    /**
     * The existing order the payment being chosen pays: the classic order-pay
     * page's order or the Store API pay-for-order request's order, or 0 when
     * the payment is for the cart.
     *
     * @return int
     */
    private function getPaymentOrderId(): int
    {
        return function_exists('is_checkout_pay_page') && is_checkout_pay_page()
            ? absint(get_query_var('order-pay'))
            : (int) (end(self::$store_api_pay_order_ids) ?: 0);
    }

    /**
     * Whether the payment being chosen pays for a checkout migration.
     *
     * @return bool
     */
    private function paymentIsForCheckoutMigration(): bool
    {
        $pay_order_id = $this->getPaymentOrderId();

        if ($pay_order_id > 0) {
            $order = wc_get_order($pay_order_id);

            return $order instanceof \WC_Order
                && 'plan_switch_checkout' === (string) $order->get_meta('_arraysubs_order_type', true);
        }

        if (!function_exists('WC') || !WC()->cart) {
            return false;
        }

        foreach (WC()->cart->get_cart() as $cart_item) {
            if (!empty($cart_item['arraysubs_checkout_migration']['eligible'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Store checkout migration metadata on the order and line item.
     *
     * @param \WC_Order_Item $item           Order line item.
     * @param string         $cart_item_key  Cart item key.
     * @param array          $values         Cart item values.
     * @param \WC_Order      $order          Order object.
     * @return void
     */
    public function addCheckoutMigrationOrderItemMeta($item, string $cart_item_key, array $values, $order): void
    {
        $migration = $values['arraysubs_checkout_migration'] ?? null;

        if (!is_array($migration) || empty($migration['eligible'])) {
            return;
        }

        $item->add_meta_data('_arraysubs_checkout_migration', 'yes', true);
        $item->add_meta_data('_arraysubs_subscription_id', absint($migration['subscription_id']), true);
        $item->add_meta_data('_arraysubs_new_product_id', absint($migration['new_product_id']), true);

        $order->update_meta_data('_arraysubs_order_type', 'plan_switch_checkout');
        $order->update_meta_data('_arraysubs_subscription_id', absint($migration['subscription_id']));
        $order->update_meta_data('_arraysubs_new_product_id', absint($migration['new_product_id']));
        $order->update_meta_data('_arraysubs_switch_quantity', absint($values['quantity'] ?? 1));
        $order->update_meta_data('_arraysubs_switch_type', sanitize_text_field($migration['switch_type']));
        $order->update_meta_data('_arraysubs_proration_data', $migration['proration']);
    }

    /**
     * Drop the migration markers a reused checkout order kept from an earlier cart.
     *
     * Checkout reuses an unpaid order (the block checkout draft, the classic
     * order awaiting payment) and rebuilds its lines from the current cart.
     * Runs once the lines are rebuilt: when no line migrates any more, the
     * order no longer replaces a subscription. Stale markers would keep the
     * order from creating the subscription it now sells and would link it to
     * the subscription it no longer changes. The caller saves the order.
     *
     * @param \WC_Order|mixed $order Order object.
     * @return void
     */
    public function clearStaleCheckoutMigrationOrderMeta($order): void
    {
        if (
            !$order instanceof \WC_Order
            || 'plan_switch_checkout' !== (string) $order->get_meta('_arraysubs_order_type', true)
            || 'yes' === (string) $order->get_meta('_arraysubs_switch_processed', true)
            || !$order->has_status(['checkout-draft', 'pending', 'failed'])
            || $order->is_paid()
        ) {
            return;
        }

        foreach ($order->get_items() as $item) {
            if ('yes' === (string) $item->get_meta('_arraysubs_checkout_migration', true)) {
                return;
            }
        }

        foreach ([
            '_arraysubs_order_type',
            '_arraysubs_subscription_id',
            '_arraysubs_new_product_id',
            '_arraysubs_switch_quantity',
            '_arraysubs_switch_type',
            '_arraysubs_proration_data',
        ] as $meta_key) {
            $order->delete_meta_data($meta_key);
        }
    }

    /**
     * Drop stale migration markers when a block checkout order is rebuilt.
     *
     * Every Store API rebuild of an order from the cart (checkout, cart
     * updates, coupon re-sync) ends by recalculating and saving the order.
     *
     * @param bool            $and_taxes Whether taxes are recalculated.
     * @param \WC_Order|mixed $order     Order object.
     * @return void
     */
    public function clearStaleCheckoutMigrationMetaBeforeTotals($and_taxes, $order): void
    {
        $this->clearStaleCheckoutMigrationOrderMeta($order);
    }

    /**
     * Finalize a paid checkout-migration order exactly once.
     *
     * A paid plan-switch order never fires arraysubs_order_paid: the initial
     * payment fan-out behind it would treat the order as a new subscription
     * purchase. Like the plan-switch proration finalizer, a checkout migration
     * therefore listens to WooCommerce's own paid signals. Card and redirect
     * gateways call payment_complete(); a manual gateway (bank transfer,
     * cheque) reaches processing or completed when the order is marked paid.
     * The first signal on a paid order switches the subscription; every later
     * one finds the order processed.
     *
     * @param int|string $order_id Order ID.
     * @return void
     */
    public function onCheckoutMigrationOrderPaid($order_id): void
    {
        $order_id = absint($order_id);

        if ($order_id <= 0 || isset(self::$checkout_migrations_in_progress[$order_id])) {
            return;
        }

        // A replay is the retry itself: it may queue the next one.
        if (doing_action(ActionScheduler::HOOK_REPLAY_ORDER_PAID_PROCESSING)) {
            unset(self::$checkout_migration_retries_queued[$order_id]);
        }

        // Keep unrelated orders off the lock path. The checks are repeated on
        // fresh data once the order is locked.
        if (!$this->isUnprocessedPaidCheckoutMigration(wc_get_order($order_id))) {
            return;
        }

        // The paid-order lock serializes the gateway webhook, the return page
        // and an admin status change. A request that finds it taken leaves the
        // order to the request holding it, and replays the order later in case
        // that request stops before the switch.
        if (!ActionScheduler::acquireLock(ActionScheduler::HOOK_ORDER_PAID_PROCESSING, [$order_id])) {
            $this->queueCheckoutMigrationReplay($order_id, 2 * MINUTE_IN_SECONDS);
            return;
        }

        self::$checkout_migrations_in_progress[$order_id] = true;

        try {
            $order = wc_get_order($order_id);

            if ($order instanceof \WC_Order) {
                $order->read_meta_data(true);
            }

            if ($this->isUnprocessedPaidCheckoutMigration($order)) {
                $this->finalizeCheckoutMigrationOrder($order);
            }
        } finally {
            unset(self::$checkout_migrations_in_progress[$order_id]);
            ActionScheduler::releaseLock(ActionScheduler::HOOK_ORDER_PAID_PROCESSING, [$order_id]);
        }
    }

    /**
     * Whether an order is a paid checkout migration that has not switched its
     * subscription yet.
     *
     * @param \WC_Order|mixed $order Order object.
     * @return bool
     */
    private function isUnprocessedPaidCheckoutMigration($order): bool
    {
        return $order instanceof \WC_Order
            && 'plan_switch_checkout' === (string) $order->get_meta('_arraysubs_order_type', true)
            && 'yes' !== (string) $order->get_meta('_arraysubs_switch_processed', true)
            && $order->is_paid();
    }

    /**
     * Switch the subscription of a paid checkout-migration order and link the order.
     *
     * Runs while the order's paid-order lock is held.
     *
     * @param \WC_Order $order Paid checkout-migration order.
     * @return void
     */
    private function finalizeCheckoutMigrationOrder(\WC_Order $order): void
    {
        $subscription_id = absint($order->get_meta('_arraysubs_subscription_id', true));
        $new_product_id  = absint($order->get_meta('_arraysubs_new_product_id', true));
        $quantity        = absint($order->get_meta('_arraysubs_switch_quantity', true)) ?: 1;
        $proration       = $order->get_meta('_arraysubs_proration_data', true);

        if (
            $subscription_id <= 0
            || $new_product_id <= 0
            || !is_array($proration)
            || !$this->orderMigratesSubscription($order, $subscription_id, $new_product_id)
        ) {
            $this->recordCheckoutMigrationFailure(
                $order,
                __('Checkout migration could not be completed because required switch data was missing.', 'arraysubs')
            );
            return;
        }

        // Order meta names the subscription, so it is trusted only for a
        // subscription the order's customer owns. Checked again on fresh data
        // once the subscription is locked.
        $ownership_error = $this->checkoutMigrationOwnershipError($order, $subscription_id);
        if (null !== $ownership_error) {
            $this->recordCheckoutMigrationError($order, $ownership_error);
            return;
        }

        if (
            !function_exists('arraysubs_acquire_subscription_mutation_lock')
            || !arraysubs_acquire_subscription_mutation_lock($subscription_id)
        ) {
            $this->scheduleCheckoutMigrationRetry($order);
            return;
        }

        try {
            $result = $this->applyCheckoutMigration($order, $subscription_id, $new_product_id, $proration, $quantity);

            if (true === $result) {
                $this->linkMigratedOrderToSubscription($order, $subscription_id);
            }
        } finally {
            arraysubs_release_subscription_mutation_lock($subscription_id);
        }

        if (is_wp_error($result)) {
            $this->recordCheckoutMigrationError($order, $result);
            return;
        }

        $order->update_meta_data('_arraysubs_switch_processed', 'yes');
        $order->delete_meta_data('_arraysubs_checkout_migration_error');
        $order->delete_meta_data('_arraysubs_checkout_migration_attempts');
        $order->save();
        $order->add_order_note(__('Existing subscription updated from checkout migration.', 'arraysubs'));

        if (function_exists('arraysubs_add_system_note')) {
            arraysubs_add_system_note(
                $subscription_id,
                sprintf(
                    /* translators: %s: order number of the checkout migration */
                    __('Existing subscription updated from checkout migration (order #%s)', 'arraysubs'),
                    $order->get_order_number()
                ),
                'private',
                'subscription',
                'checkout_migration'
            );
        }
    }

    /**
     * Whether an order line carries the migration the order meta describes.
     *
     * The line meta is rebuilt with every cart change, so it confirms that the
     * order-level migration markers belong to the cart that was paid.
     *
     * @param \WC_Order $order           Order object.
     * @param int       $subscription_id Subscription the order migrates.
     * @param int       $new_product_id  Plan the order migrates to.
     * @return bool
     */
    private function orderMigratesSubscription(\WC_Order $order, int $subscription_id, int $new_product_id): bool
    {
        foreach ($order->get_items() as $item) {
            if (
                'yes' === (string) $item->get_meta('_arraysubs_checkout_migration', true)
                && absint($item->get_meta('_arraysubs_subscription_id', true)) === $subscription_id
                && absint($item->get_meta('_arraysubs_new_product_id', true)) === $new_product_id
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Switch the subscription to the plan the migration order paid for.
     *
     * Runs while the subscription mutation lock is held. The order carries the
     * switch quote checkout charged, and it is applied only while the
     * subscription is still in the state it was quoted for: a manual payment
     * can arrive days later, after a renewal or another plan change, and an
     * old quote would then move the renewal date back or switch from the wrong
     * plan.
     *
     * @param \WC_Order $order           Paid checkout-migration order.
     * @param int       $subscription_id Subscription ID.
     * @param int       $new_product_id  Target product or variation ID.
     * @param array     $proration       Switch quote stored on the order.
     * @param int       $quantity        Target quantity.
     * @return true|\WP_Error
     */
    private function applyCheckoutMigration(\WC_Order $order, int $subscription_id, int $new_product_id, array $proration, int $quantity)
    {
        clean_post_cache($subscription_id);
        $subscription = arraysubs_get_subscription($subscription_id);

        if (!$subscription instanceof \WP_Post) {
            return new \WP_Error(
                'checkout_migration_subscription_missing',
                __('The subscription no longer exists.', 'arraysubs')
            );
        }

        $ownership_error = $this->checkoutMigrationOwnershipError($order, $subscription_id);
        if (null !== $ownership_error) {
            return $ownership_error;
        }

        $order_id    = $order->get_id();
        $switched_by = absint(get_post_meta($subscription_id, '_arraysubs_checkout_migration_order_id', true));

        if (arraysubs_get_subscription_effective_product_id($subscription_id) === $new_product_id) {
            // An earlier run of this order switched the plan but stopped
            // before the order was marked processed: only the order
            // bookkeeping is left.
            if ($switched_by === $order_id) {
                return true;
            }

            // Another payment (a second checkout for the same change, an admin
            // edit) already moved the subscription to this plan, so this
            // payment bought nothing. The marker names that order only while
            // it is a migration of this subscription to this plan; any other
            // plan change clears it (clearCheckoutMigrationMarkerAfterOtherSwitch()).
            $applied_by = $switched_by > 0 ? wc_get_order($switched_by) : null;

            if (
                $applied_by instanceof \WC_Order
                && 'plan_switch_checkout' === (string) $applied_by->get_meta('_arraysubs_order_type', true)
                && absint($applied_by->get_meta('_arraysubs_subscription_id', true)) === $subscription_id
                && absint($applied_by->get_meta('_arraysubs_new_product_id', true)) === $new_product_id
            ) {
                return new \WP_Error(
                    'checkout_migration_already_applied',
                    sprintf(
                        /* translators: %s: order number that already applied the plan change */
                        __('The subscription is already on this plan; order #%s applied the change, so this payment did not change it. Review this payment: refunding this order does not change the subscription.', 'arraysubs'),
                        $applied_by->get_order_number()
                    )
                );
            }

            return new \WP_Error(
                'checkout_migration_already_applied',
                __('The subscription is already on this plan, so this payment did not change it. Review this payment: refunding this order does not change the subscription.', 'arraysubs')
            );
        }

        // A provider that owns the billing clock (PayPal, Paddle) bills the
        // plan it agreed to; only the switch screen can obtain its approval.
        if (PlanManager::requiresGatewayApprovalForSwitch($subscription_id)) {
            return new \WP_Error(
                'checkout_migration_gateway_approval',
                __('The subscription is billed by its payment provider, which has to approve a plan change, so its plan was not changed. Change the plan from the subscription screen or refund this order; refunding it does not change the subscription.', 'arraysubs')
            );
        }

        if (!$this->checkoutMigrationQuoteIsCurrent($subscription, $proration)) {
            return new \WP_Error(
                'checkout_migration_stale',
                __('The subscription changed after this order was placed, so its plan was not changed. Change the plan from the subscription screen if the change is still wanted, or refund this order; refunding it does not change the subscription.', 'arraysubs')
            );
        }

        // Record the order that switches the plan before changing it: a retry
        // of this order can then finish an interrupted run, and another paid
        // order for the same change is not mistaken for it.
        update_post_meta($subscription_id, '_arraysubs_checkout_migration_order_id', $order_id);

        if (absint(get_post_meta($subscription_id, '_arraysubs_checkout_migration_order_id', true)) !== $order_id) {
            return new \WP_Error(
                'checkout_migration_failed',
                __('The subscription could not be updated.', 'arraysubs')
            );
        }

        $result = PlanManager::updateSubscriptionProduct($subscription_id, $new_product_id, $proration, $quantity);

        if (true === $result) {
            return true;
        }

        // The plan was not changed, so the marker must not vouch for this
        // order: a later paid signal would otherwise report a switch this
        // payment never made once the plan reaches the target another way.
        if (absint(get_post_meta($subscription_id, '_arraysubs_checkout_migration_order_id', true)) === $order_id) {
            delete_post_meta($subscription_id, '_arraysubs_checkout_migration_order_id');
        }

        return is_wp_error($result)
            ? $result
            : new \WP_Error(
                'checkout_migration_failed',
                __('The subscription could not be updated.', 'arraysubs')
            );
    }

    /**
     * Clear the checkout-migration marker when the plan changes another way.
     *
     * The marker names the migration order that put the subscription on its
     * plan. A plan change from the switch screen, a scheduled switch or a
     * later migration replaces that plan, so an old marker would name an order
     * that no longer explains the current plan.
     *
     * @param int|string $subscription_id Subscription ID.
     * @return void
     */
    public function clearCheckoutMigrationMarkerAfterOtherSwitch($subscription_id): void
    {
        $subscription_id = absint($subscription_id);
        $marker          = $subscription_id > 0
            ? absint(get_post_meta($subscription_id, '_arraysubs_checkout_migration_order_id', true))
            : 0;

        // The migration that wrote the marker is switching the plan right now.
        if ($marker <= 0 || isset(self::$checkout_migrations_in_progress[$marker])) {
            return;
        }

        delete_post_meta($subscription_id, '_arraysubs_checkout_migration_order_id');
    }

    /**
     * Refuse a migration order whose customer account does not own the subscription.
     *
     * Only a subscription on the order's customer account can be changed; a
     * guest subscription is never changed from checkout, whatever email the
     * order carries.
     *
     * @param \WC_Order $order           Checkout-migration order.
     * @param int       $subscription_id Subscription the order migrates.
     * @return \WP_Error|null Null when the order's customer account owns the subscription.
     */
    private function checkoutMigrationOwnershipError(\WC_Order $order, int $subscription_id): ?\WP_Error
    {
        if ($this->checkoutAccountOwnsSubscription(absint($order->get_customer_id()), $subscription_id)) {
            return null;
        }

        return new \WP_Error(
            'checkout_migration_not_owner',
            __('The subscription is not on the account of the customer who placed this order, so its plan was not changed. Review this payment: refunding this order does not change the subscription.', 'arraysubs')
        );
    }

    /**
     * Whether the subscription is still in the state the switch quote priced.
     *
     * @param \WP_Post $subscription Subscription post.
     * @param array    $proration    Switch quote stored on the order.
     * @return bool
     */
    private function checkoutMigrationQuoteIsCurrent(\WP_Post $subscription, array $proration): bool
    {
        $subscription_id   = $subscription->ID;
        $quoted_product_id = absint($proration['current_product_id'] ?? 0);
        $quoted_quantity   = max(1, absint($proration['current_plan']['quantity'] ?? 1));

        return in_array($subscription->post_status, ['arraysubs-active', 'arraysubs-trial'], true)
            && $quoted_product_id > 0
            && arraysubs_get_subscription_effective_product_id($subscription_id) === $quoted_product_id
            && max(1, absint(get_post_meta($subscription_id, '_quantity', true))) === $quoted_quantity
            && $this->normalizeCheckoutMigrationDate(get_post_meta($subscription_id, '_next_payment_date', true))
                === $this->normalizeCheckoutMigrationDate($proration['next_payment_date'] ?? '');
    }

    /**
     * Normalize a stored UTC date for comparison.
     *
     * @param mixed $value Stored date.
     * @return string
     */
    private function normalizeCheckoutMigrationDate($value): string
    {
        $value = trim((string) $value);

        if ('' === $value) {
            return '';
        }

        $timestamp = strtotime($value . ' UTC');

        return false === $timestamp ? $value : gmdate('Y-m-d H:i:s', $timestamp);
    }

    /**
     * Retry a checkout migration while another process updates the subscription.
     *
     * The subscription lock is held briefly (a renewal charge, a customer
     * portal action), so the paid order is replayed a few minutes later
     * through the shared paid-order replay action instead of staying on the
     * old plan.
     *
     * @param \WC_Order $order Paid checkout-migration order.
     * @return void
     */
    private function scheduleCheckoutMigrationRetry(\WC_Order $order): void
    {
        if (isset(self::$checkout_migration_retries_queued[$order->get_id()])) {
            return;
        }

        $attempt   = absint($order->get_meta('_arraysubs_checkout_migration_attempts', true)) + 1;
        $scheduled = $attempt <= 5
            && $this->queueCheckoutMigrationReplay($order->get_id(), $attempt * 2 * MINUTE_IN_SECONDS);

        if (!$scheduled) {
            $this->recordCheckoutMigrationFailure(
                $order,
                __('Checkout migration could not be completed because another update kept the subscription locked. Change the plan from the subscription screen.', 'arraysubs')
            );
            return;
        }

        $order->update_meta_data('_arraysubs_checkout_migration_attempts', $attempt);
        $order->save();
    }

    /**
     * Queue the shared paid-order replay for a checkout-migration order.
     *
     * One replay per order and request: one payment fires several paid
     * signals in the same request. Scheduling replaces a replay already
     * pending for the order.
     *
     * @param int $order_id Order ID.
     * @param int $delay    Seconds from now.
     * @return bool Whether a replay is queued.
     */
    private function queueCheckoutMigrationReplay(int $order_id, int $delay): bool
    {
        if (isset(self::$checkout_migration_retries_queued[$order_id])) {
            return true;
        }

        try {
            $scheduled = false !== ActionScheduler::scheduleSingle(
                ActionScheduler::HOOK_REPLAY_ORDER_PAID_PROCESSING,
                time() + max(MINUTE_IN_SECONDS, $delay),
                [$order_id, []],
                ActionScheduler::GROUP_BILLING
            );
        } catch (\Throwable) {
            $scheduled = false;
        }

        if ($scheduled) {
            self::$checkout_migration_retries_queued[$order_id] = true;
        }

        return $scheduled;
    }

    /**
     * Note a refused or failed checkout migration on its order.
     *
     * @param \WC_Order $order Order object.
     * @param \WP_Error $error Reason.
     * @return void
     */
    private function recordCheckoutMigrationError(\WC_Order $order, \WP_Error $error): void
    {
        $this->recordCheckoutMigrationFailure(
            $order,
            sprintf(
                /* translators: %s: error message */
                __('Checkout migration failed: %s', 'arraysubs'),
                $error->get_error_message()
            )
        );
    }

    /**
     * Note why a paid checkout migration was not applied, once per reason.
     *
     * A later paid signal (completed after processing, a webhook redelivery)
     * runs the finalizer again; the order keeps one note per reason.
     *
     * @param \WC_Order $order   Order object.
     * @param string    $message Reason.
     * @return void
     */
    private function recordCheckoutMigrationFailure(\WC_Order $order, string $message): void
    {
        $fingerprint = hash('sha256', $message);

        if (hash_equals((string) $order->get_meta('_arraysubs_checkout_migration_error', true), $fingerprint)) {
            return;
        }

        $order->update_meta_data('_arraysubs_checkout_migration_error', $fingerprint);
        $order->save();
        $order->add_order_note($message);
    }

    /**
     * Build migration context for a checkout-time subscription replacement.
     *
     * @param int   $target_product_id Target product or variation ID.
     * @param int   $quantity          Requested quantity.
     * @param array $identity          Checkout identity.
     * @return array<string,mixed>
     */
    private function getCheckoutMigrationContext(int $target_product_id, int $quantity, array $identity): array
    {
        $context = [
            'eligible' => false,
            'message'  => __('One Subscription per Customer is enabled, so this order must either replace the customer\'s existing live subscription or be handled from the subscription screen.', 'arraysubs'),
        ];

        if ($target_product_id <= 0) {
            return $context;
        }

        // Only a subscription the checkout identity owns can be replaced: the
        // billing email is typed by the shopper and must never reach the
        // subscription of another account.
        $existing_subscriptions = $this->getCheckoutIdentityLiveSubscriptions($identity);

        if (empty($existing_subscriptions)) {
            $context['message'] = __('No live subscription was found for this customer, so One Subscription per Customer does not need a checkout migration for this order.', 'arraysubs');
            return $context;
        }

        if (count($existing_subscriptions) > 1) {
            $context['message'] = __('One Subscription per Customer is enabled, but this customer has more than one live subscription. Checkout cannot decide which subscription to replace; manage the correct subscription from the subscription screen first.', 'arraysubs');
            return $context;
        }

        $subscription_id = (int) reset($existing_subscriptions);

        // Checkout migration changes the subscription it replaces, so it acts
        // only on a subscription on the account placing the order. A guest
        // subscription matched by the checkout email still counts for One
        // Subscription per Customer, but checkout never changes it.
        if (!$this->checkoutAccountOwnsSubscription(absint($identity['account_id'] ?? 0), $subscription_id)) {
            $context['message'] = __('One Subscription per Customer is enabled and this checkout email already has a live subscription that is not linked to a customer account. Checkout can only replace a subscription on the account placing the order, so please contact us to change the existing subscription.', 'arraysubs');
            return $context;
        }

        if (!arraysubs_get_setting('plan_switching.enabled', true)) {
            $context['message'] = __('One Subscription per Customer is enabled and this customer already has a live subscription. Checkout migration requires Plan Switching to be enabled; turn on Plan Switching or manage the current subscription manually.', 'arraysubs');
            return $context;
        }

        $current_product_id = arraysubs_get_subscription_effective_product_id($subscription_id);

        if ($current_product_id <= 0) {
            $context['message'] = __('One Subscription per Customer is enabled, but the customer\'s current subscription could not be matched to a product. Manage the existing subscription manually before starting a new one.', 'arraysubs');
            return $context;
        }

        if ($current_product_id === $target_product_id) {
            $context['message'] = __('This customer already has this subscription plan. Because One Subscription per Customer is enabled, checkout can only continue when switching to a different allowed subscription product.', 'arraysubs');
            return $context;
        }

        // Checkout changes the plan locally. A provider that owns the billing
        // clock (PayPal, Paddle) must approve a plan change, which only the
        // subscription's switch screen can request.
        if (PlanManager::requiresGatewayApprovalForSwitch($subscription_id)) {
            $context['message'] = __('One Subscription per Customer is enabled, but the current subscription is billed by its payment provider, which has to approve a plan change. Change the plan from the subscription screen instead.', 'arraysubs');
            return $context;
        }

        $eligibility = ProrationCalculator::validateSwitchTarget(
            $subscription_id,
            $target_product_id
        );
        if (is_wp_error($eligibility)) {
            $context['message'] = $eligibility->get_error_message();
            return $context;
        }

        $switch_type = sanitize_key((string) ($eligibility['switch_type'] ?? ''));

        if (!$this->isSwitchTypeEnabled($switch_type)) {
            $context['message'] = sprintf(
                /* translators: %s: switch type label */
                __('One Subscription per Customer is enabled and this checkout would need a %s, but that switch type is disabled in Plan Switching settings. Enable that switch type or manage the current subscription manually.', 'arraysubs'),
                strtolower($this->getSwitchTypeLabel($switch_type))
            );
            return $context;
        }

        if (!$this->isTargetAllowedForSubscriptionSwitch($current_product_id, $target_product_id, $switch_type)) {
            $context['message'] = __('One Subscription per Customer is enabled and this customer already has a live subscription. This product can only be purchased as a plan switch if it is configured as an allowed upgrade, downgrade, or crossgrade for the current subscription. Choose an allowed switch target or manage the existing subscription first.', 'arraysubs');
            return $context;
        }

        // Checkout replacement is an immediate paid flow. The global
        // Apply at Renewal mode belongs to explicit switch requests, not
        // cart replacement, otherwise the customer could receive an
        // immediate entitlement change from a zero-cost checkout.
        $proration_type = ProrationCalculator::PRORATE_IMMEDIATELY;
        $proration = ProrationCalculator::calculate(
            $subscription_id,
            $target_product_id,
            $proration_type,
            $quantity
        );

        if (empty($proration['success'])) {
            $context['message'] = $proration['error'] ?? __('One Subscription per Customer is enabled, but ArraySubs could not calculate the checkout migration price for this subscription. Manage the existing subscription manually before starting a new one.', 'arraysubs');
            return $context;
        }

        // A checkout-migration order is not the signed, staged plan-switch
        // contract used for durable downgrade credits. Refuse this path before
        // checkout can collect a switch fee and leave the paid order unable to
        // apply its accompanying credit.
        if ((float) ($proration['refund_amount'] ?? 0) > 0) {
            $context['message'] = __(
                'This plan change includes a downgrade credit and cannot be completed through checkout. Manage the existing subscription from its subscription screen instead.',
                'arraysubs'
            );
            return $context;
        }

        $current_product = wc_get_product($current_product_id);

        $context['eligible'] = true;
        $context['subscription_id'] = $subscription_id;
        $context['current_product_id'] = $current_product_id;
        $context['new_product_id'] = $target_product_id;
        $context['switch_type'] = $switch_type;
        $context['switch_type_label'] = $this->getSwitchTypeLabel($switch_type);
        $context['current_product_name'] = $current_product ? arraysubs_get_subscription_product_name($current_product) : __('Current subscription', 'arraysubs');
        $context['proration'] = $proration;
        $context['display_price'] = $quantity > 0 ? ((float) $proration['net_amount'] / $quantity) : (float) $proration['net_amount'];

        return $context;
    }

    /**
     * Check whether a switch type is enabled globally.
     *
     * @param string $switch_type Switch type.
     * @return bool
     */
    private function isSwitchTypeEnabled(string $switch_type): bool
    {
        $map = [
            'upgrade' => 'plan_switching.allow_upgrades',
            'downgrade' => 'plan_switching.allow_downgrades',
            'crossgrade' => 'plan_switching.allow_crossgrades',
        ];

        $setting_key = $map[$switch_type] ?? '';

        return !empty($setting_key) ? (bool) arraysubs_get_setting($setting_key, true) : false;
    }

    /**
     * Check whether a target product is configured as an allowed switch target.
     *
     * @param int    $current_product_id Current product ID.
     * @param int    $target_product_id  Target product ID.
     * @param string $switch_type        Switch type.
     * @return bool
     */
    private function isTargetAllowedForSubscriptionSwitch(int $current_product_id, int $target_product_id, string $switch_type): bool
    {
        $meta_map = [
            'upgrade' => '_arraysubs_upgrade_products',
            'downgrade' => '_arraysubs_downgrade_products',
            'crossgrade' => '_arraysubs_crossgrade_products',
        ];

        $meta_key = $meta_map[$switch_type] ?? '';
        if (empty($meta_key)) {
            return false;
        }

        $allowed_targets = get_post_meta($current_product_id, $meta_key, true);
        $allowed_targets = is_array($allowed_targets) ? array_map('absint', $allowed_targets) : [];

        return in_array($target_product_id, $allowed_targets, true);
    }

    /**
     * Get a readable switch type label.
     *
     * @param string $switch_type Switch type.
     * @return string
     */
    private function getSwitchTypeLabel(string $switch_type): string
    {
        $labels = [
            'upgrade' => __('Upgrade', 'arraysubs'),
            'downgrade' => __('Downgrade', 'arraysubs'),
            'crossgrade' => __('Crossgrade', 'arraysubs'),
        ];

        return $labels[$switch_type] ?? __('Plan change', 'arraysubs');
    }

    /**
     * Link a migration order to the subscription it updated.
     *
     * Only the order side is linked. Like a plan-switch order from the
     * subscription screen, the order stays out of the subscription's order
     * history (`_order_ids`): that history holds the orders that paid billing
     * cycles, and plan-switch proration, refunds and payment counts read the
     * latest of them as the current paid cycle. A plan-change charge would
     * otherwise replace the cycle it was charged within.
     *
     * @param \WC_Order $order           Order object.
     * @param int       $subscription_id Subscription ID.
     * @return void
     */
    private function linkMigratedOrderToSubscription($order, int $subscription_id): void
    {
        $order->update_meta_data('_subscription_ids', [$subscription_id]);

        foreach ($order->get_items() as $item_id => $item) {
            if ($item->get_meta('_arraysubs_checkout_migration', true) !== 'yes') {
                continue;
            }

            wc_add_order_item_meta($item_id, '_subscription_id', $subscription_id, true);
        }
    }
}
