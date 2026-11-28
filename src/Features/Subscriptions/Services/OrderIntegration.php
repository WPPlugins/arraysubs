<?php

/**
 * WooCommerce Order Integration
 *
 * Listens to WooCommerce order hooks and subscription hooks to sync state.
 * - When order status changes, update related subscription
 * - When subscription status changes, can trigger order actions
 *
 * Custom Hooks Fired:
 * - arraysubs_order_created (order_id, order)
 * - arraysubs_order_status_changed (order_id, new_status, old_status, order)
 * - arraysubs_order_paid (order_id, order) - for completed/processing
 *
 * ## Order ↔ Subscription meta contract (canonical)
 *
 * - Initial parent order (the WooCommerce order created at checkout):
 *     order meta `_subscription_ids`  = array<int> of subscription IDs created from the order
 *     order item meta `_subscription_id` = subscription ID for that line item
 * - Renewal order (created by RecurringBilling\OrderCreation):
 *     order meta `_subscription_id`     = single subscription ID this renewal belongs to
 *     order item meta `_subscription_id` = the same subscription ID on its billed product line
 *     order meta `_is_renewal_order`    = 'yes'
 *     order meta `_renewal_scheduled_date` = original due date (anchors next-payment calc)
 * - Subscription post (CPT `arraysubs_data`):
 *     post meta `_parent_order_id`     = the initial WC order ID
 *     post meta `_pending_renewal_order_id` = the latest unpaid renewal order, if any
 *
 * Helpers must use these keys exclusively. Do not introduce alternate names
 * like `_arraysubs_subscription_id` — they will silently miss subscriptions.
 *
 * @package ArraySubs\Features\Subscriptions\Services
 */

namespace ArraySubs\Features\Subscriptions\Services;

defined('ABSPATH') || exit;

use ArraySubs\Supports\ActionScheduler;
use ArraySubs\Supports\GatewayMetaStore;
use ArraySubs\Features\AutomaticPayments\Services\PaymentMetaNormalizer;
use ArraySubs\Features\AutomaticPayments\Services\BillingClockOwnership;
use ArraySubs\Features\AutomaticPayments\Services\GatewayRegistry;
use ArraySubs\Features\AutomaticPayments\Services\GatewayResolver;
use ArraySubs\Features\AutomaticPayments\Services\RemoteBillingDateCoordinator;
use ArraySubs\Features\RecurringBilling\Services\RenewalScheduler;
use ArraySubs\Features\RecurringBilling\Services\TrialConverter;
use ArraySubs\Features\PlanSwitching\Services\PlanManager;

/**
 * Order integration hooks
 */
class OrderIntegration
{
    use Traits\InitialPaymentTrait;

    /**
     * Enable auto-loading
     *
     * @var bool
     */
    public static $loadable = true;

    /**
     * Pending changed order props collected during the current admin save request.
     *
     * @var array<int, string[]>
     */
    private array $pending_order_audit_props = [];

    /**
     * Pending order snapshots before admin save.
     *
     * @var array<int, \WC_Order>
     */
    private array $pending_order_audit_snapshots = [];

    /**
     * Subscription locks retained from WooCommerce's pre-payment boundary
     * until the matching local payment completion finishes.
     *
     * @var array<int, int[]>
     */
    private array $retained_renewal_payment_locks = [];

    /**
     * Constructor
     */
    public function __construct()
    {
        // WooCommerce order created
        add_action('woocommerce_new_order', [$this, 'onOrderCreated'], 10, 2);
        add_action('woocommerce_before_order_object_save', [$this, 'captureOrderSnapshot'], 20, 1);
        add_action('woocommerce_order_object_updated_props', [$this, 'captureOrderUpdatedProps'], 20, 2);
        add_action('woocommerce_process_shop_order_meta', [$this, 'onOrderAdminUpdated'], 60, 2);

        // A stale renewal invoice must not remain payable after its owning
        // subscription has entered a terminal/pending-cancel lifecycle. The
        // needs-payment filter closes the customer order-pay entry point; the
        // pre-completion boundary serializes direct gateway/webhook completion
        // against immediate cancellation using the same lock order.
        add_filter(
            'woocommerce_order_needs_payment',
            [$this, 'guardRenewalOrderNeedsPayment'],
            PHP_INT_MAX,
            3
        );
        add_action(
            'woocommerce_pre_payment_complete',
            [$this, 'guardRenewalPaymentCompletion'],
            1,
            2
        );
        add_action(
            'woocommerce_payment_complete',
            [$this, 'releaseRenewalPaymentCompletionLock'],
            PHP_INT_MAX,
            2
        );
        add_action('shutdown', [$this, 'releaseAllRenewalPaymentCompletionLocks'], PHP_INT_MAX);

        // WooCommerce order status changes
        add_action('woocommerce_order_status_changed', [$this, 'onOrderStatusChanged'], 10, 4);

        // Listen to our custom subscription hooks
        add_action('arraysubs_data_created', [$this, 'onSubscriptionCreated'], 10, 2);
        add_action('arraysubs_data_status_changed', [$this, 'onSubscriptionStatusChanged'], 10, 3);

        // Listen to order paid event (completed/processing) to activate subscriptions
        add_action('arraysubs_order_paid', [$this, 'activateSubscriptionsFromOrder'], 10, 2);

        // Reusable entry point for integrations that attach subscriptions to an
        // order that WooCommerce already marked as paid.
        add_action('arraysubs_activate_subscriptions_from_order', [$this, 'activateSubscriptionsForOrderRequest'], 10, 2);

        // Durable retry when another request owns the paid-order fan-out lock.
        add_action(
            ActionScheduler::HOOK_REPLAY_ORDER_PAID_PROCESSING,
            [$this, 'replayOrderPaidProcessing'],
            10,
            2
        );
    }

    /**
     * Make a lifecycle-retired renewal invoice non-payable at WooCommerce's final check.
     *
     * Already-paid orders arrive with $needs_payment=false and are returned
     * untouched. An unpaid renewal must have one exact charge owner and belong
     * to a live subscription. The pending-order pointer is deliberately not a
     * prerequisite here: older legitimate invoices may predate that index, and
     * lifecycle state is the authority for this final fail-closed gate.
     *
     * @param bool            $needs_payment       WooCommerce result.
     * @param \WC_Order|mixed $order               Order object.
     * @param array           $valid_order_statuses Payable statuses.
     * @return bool
     */
    public function guardRenewalOrderNeedsPayment(
        bool $needs_payment,
        $order,
        array $valid_order_statuses = []
    ): bool {
        if (
            !$needs_payment
            || !$order instanceof \WC_Order
            || 'yes' !== (string) $order->get_meta('_is_renewal_order', true)
        ) {
            return $needs_payment;
        }

        $subscription_id = $this->resolveExactRenewalPaymentOwner($order);

        return $subscription_id > 0
            && $this->renewalLifecycleAllowsPayment($subscription_id);
    }

    /**
     * Serialize local renewal payment completion against cancellation.
     *
     * WooCommerce fires this after a gateway reports payment but before it
     * writes transaction/date/status. Holding subscription then order locks
     * through `woocommerce_payment_complete` removes the final cancellation
     * race. Throwing here leaves an already-remote payment for explicit
     * reconciliation instead of reviving a dead subscription locally.
     *
     * @param int   $order_id       Order ID.
     * @param mixed $transaction_id Transaction ID.
     * @return void
     * @throws \Exception When payment is not lifecycle-authorized.
     */
    public function guardRenewalPaymentCompletion(int $order_id, $transaction_id = ''): void
    {
        $order = $this->reloadOrderForPaymentGuard($order_id);
        if (
            !$order instanceof \WC_Order
            || 'yes' !== (string) $order->get_meta('_is_renewal_order', true)
            || $order->is_paid()
        ) {
            return;
        }

        $subscription_id = $this->resolveExactRenewalPaymentOwner($order);
        if ($subscription_id <= 0) {
            throw new \Exception(
                __('This renewal payment has no one exact active subscription owner.', 'arraysubs')
            );
        }

        if (!ActionScheduler::acquireLock(
            ActionScheduler::HOOK_SUBSCRIPTION_MUTATION,
            [$subscription_id]
        )) {
            throw new \Exception(
                __('The subscription is being updated. Please retry the renewal payment.', 'arraysubs')
            );
        }

        if (!ActionScheduler::acquireLock(
            ActionScheduler::HOOK_GATEWAY_ORDER_PAYMENT,
            [$order_id]
        )) {
            ActionScheduler::releaseLock(
                ActionScheduler::HOOK_SUBSCRIPTION_MUTATION,
                [$subscription_id]
            );

            throw new \Exception(
                __('The renewal order is being updated. Please retry the payment.', 'arraysubs')
            );
        }

        $fresh_order = $this->reloadOrderForPaymentGuard($order_id);
        if ($fresh_order instanceof \WC_Order && $fresh_order->is_paid()) {
            $this->releaseRenewalPaymentLocks($subscription_id, $order_id);

            // The WC_Order instance that entered payment_complete() may still
            // be stale and payable. Returning would let that stale object save
            // and fire the paid hooks a second time after another request has
            // already committed the payment.
            throw new \Exception(
                __('This renewal order was already paid by another request.', 'arraysubs')
            );
        }

        if (
            !$fresh_order instanceof \WC_Order
            || $subscription_id !== $this->resolveExactRenewalPaymentOwner($fresh_order)
            || !$this->renewalLifecycleAllowsPayment($subscription_id)
            || $fresh_order->has_status(['cancelled', 'refunded'])
        ) {
            $this->releaseRenewalPaymentLocks($subscription_id, $order_id);

            throw new \Exception(
                __('This renewal order cannot be paid because its subscription is cancelled, expired, or awaiting cancellation.', 'arraysubs')
            );
        }

        $this->retained_renewal_payment_locks[$order_id][] = $subscription_id;
    }

    /**
     * Release the lock depth acquired by one pre-payment callback.
     *
     * @param int   $order_id       Order ID.
     * @param mixed $transaction_id Transaction ID.
     * @return void
     */
    public function releaseRenewalPaymentCompletionLock(
        int $order_id,
        $transaction_id = ''
    ): void {
        if (empty($this->retained_renewal_payment_locks[$order_id])) {
            return;
        }

        $subscription_id = (int) array_pop($this->retained_renewal_payment_locks[$order_id]);
        if (empty($this->retained_renewal_payment_locks[$order_id])) {
            unset($this->retained_renewal_payment_locks[$order_id]);
        }

        $this->releaseRenewalPaymentLocks($subscription_id, $order_id);
    }

    /**
     * Fail-safe release for an exception before Woo's completion action.
     */
    public function releaseAllRenewalPaymentCompletionLocks(): void
    {
        foreach (array_keys($this->retained_renewal_payment_locks) as $order_id) {
            while (!empty($this->retained_renewal_payment_locks[$order_id])) {
                $this->releaseRenewalPaymentCompletionLock((int) $order_id);
            }
        }
    }

    /**
     * Resolve the one exact positive charge owner for a renewal order.
     */
    private function resolveExactRenewalPaymentOwner(\WC_Order $order): int
    {
        try {
            $linked_ids = PaymentMetaNormalizer::findSubscriptionIdsForOrder($order->get_id());
            $owner_ids = PaymentMetaNormalizer::findChargeOwnerSubscriptionIdsForOrder($order->get_id());
        } catch (\Throwable $throwable) {
            return 0;
        }

        sort($linked_ids, SORT_NUMERIC);
        sort($owner_ids, SORT_NUMERIC);
        $direct_subscription_id = absint($order->get_meta('_subscription_id', true));
        $positive_total = (float) wc_format_decimal(
            $order->get_total(),
            wc_get_price_decimals()
        ) > 0.0;
        if (
            $direct_subscription_id <= 0
            || !in_array($direct_subscription_id, $linked_ids, true)
            || (
                $positive_total
                && [$direct_subscription_id] !== $owner_ids
            )
            || (
                !$positive_total
                && !empty($owner_ids)
                && [$direct_subscription_id] !== $owner_ids
            )
        ) {
            return 0;
        }

        return $direct_subscription_id;
    }

    /**
     * Whether a renewal may still commit locally for this subscription.
     */
    private function renewalLifecycleAllowsPayment(int $subscription_id): bool
    {
        clean_post_cache($subscription_id);
        wp_cache_delete($subscription_id, 'post_meta');

        return !get_post_meta($subscription_id, '_waiting_cancellation', true)
            && in_array(
                (string) get_post_status($subscription_id),
                ['arraysubs-active', 'arraysubs-trial', 'arraysubs-on-hold'],
                true
            );
    }

    /**
     * Authoritatively reload an HPOS or CPT-backed order.
     */
    private function reloadOrderForPaymentGuard(int $order_id): ?\WC_Order
    {
        $order = wc_get_order($order_id);
        if (!$order instanceof \WC_Order) {
            return null;
        }

        try {
            $order->get_data_store()->read($order);
            $order->read_meta_data(true);
        } catch (\Throwable $throwable) {
            return null;
        }

        return $order;
    }

    /**
     * Release payment then subscription in reverse acquisition order.
     */
    private function releaseRenewalPaymentLocks(int $subscription_id, int $order_id): void
    {
        ActionScheduler::releaseLock(
            ActionScheduler::HOOK_GATEWAY_ORDER_PAYMENT,
            [$order_id]
        );
        ActionScheduler::releaseLock(
            ActionScheduler::HOOK_SUBSCRIPTION_MUTATION,
            [$subscription_id]
        );
    }

    /**
     * Run the initial-payment transition for specific subscriptions on a paid order.
     *
     * `activateSubscriptionsFromOrder()` only runs while `arraysubs_order_paid`
     * fires. Integrations that create a subscription after the order was already
     * paid (CartFlows one-click offers charge the order before announcing the
     * purchase) would otherwise leave it stuck in pending.
     *
     * @param \WC_Order|int $order            Order object or ID.
     * @param array         $subscription_ids Subscription IDs to activate.
     * @return void
     */
    public function activateSubscriptionsForOrderRequest($order, array $subscription_ids): void
    {
        $order = $order instanceof \WC_Order ? $order : wc_get_order($order);

        if (!$order instanceof \WC_Order) {
            return;
        }

        if (in_array((string) $order->get_meta('_arraysubs_order_type', true), ['plan_switch', 'plan_switch_checkout'], true)) {
            return;
        }

        $subscription_ids = array_values(array_unique(array_filter(array_map('absint', $subscription_ids))));

        if (empty($subscription_ids)) {
            return;
        }

        // Same per-order claim as activateSubscriptionsFromOrder(): this path
        // (CartFlows post-paid activation) can race the regular order-paid
        // fan-out for the same order. Bounded wait then fall through on the
        // meta guard — never skip silently.
        $order_id = $order->get_id();
        $locked = ActionScheduler::acquireLock(ActionScheduler::HOOK_ORDER_PAID_PROCESSING, [$order_id]);

        if (!$locked) {
            for ($attempt = 0; $attempt < 3 && !$locked; $attempt++) {
                sleep(1);
                $locked = ActionScheduler::acquireLock(ActionScheduler::HOOK_ORDER_PAID_PROCESSING, [$order_id]);
            }
        }

        if (!$locked) {
            $this->scheduleOrderPaidReplay($order_id, $subscription_ids);
            return;
        }

        try {
            $order->read_meta_data(true);

            if ('yes' === $order->get_meta('_subscription_payment_processed', true)) {
                return;
            }

            $processed = false;

            foreach ($subscription_ids as $subscription_id) {
                $subscription = get_post($subscription_id);

                if (!$subscription instanceof \WP_Post || $subscription->post_type !== 'arraysubs_data') {
                    continue;
                }

                if (!$this->processInitialPayment($subscription_id, $order_id, $order)) {
                    $this->scheduleOrderPaidReplay($order_id, $subscription_ids);
                    return;
                }
                $processed = true;
            }

            // Same guard `activateSubscriptionsFromOrder()` sets: without it a later
            // processing -> completed transition would run the initial payment a
            // second time and double-count the cycle on trial subscriptions.
            if ($processed && 'yes' !== $order->get_meta('_subscription_payment_processed', true)) {
                $order->update_meta_data('_subscription_payment_processed', 'yes');
                $order->save();
            }
        } finally {
            ActionScheduler::releaseLock(ActionScheduler::HOOK_ORDER_PAID_PROCESSING, [$order_id]);
        }
    }

    /**
     * Retry paid-order bookkeeping after transient lock contention.
     *
     * Explicit subscription IDs preserve integrations that attach a
     * subscription after the order was already paid. Normal order-paid replay
     * derives its canonical links from the fresh order object.
     *
     * @param int   $order_id        WooCommerce order ID.
     * @param array $subscription_ids Optional explicitly attached subscriptions.
     * @return void
     */
    public function replayOrderPaidProcessing(int $order_id, array $subscription_ids = []): void
    {
        $order = wc_get_order($order_id);
        if (!$order instanceof \WC_Order || !$order->is_paid()) {
            return;
        }

        $subscription_ids = array_values(array_unique(array_filter(array_map(
            'absint',
            $subscription_ids
        ))));

        if (!empty($subscription_ids)) {
            $this->activateSubscriptionsForOrderRequest($order, $subscription_ids);
            return;
        }

        $this->activateSubscriptionsFromOrder($order_id, $order);
    }

    /**
     * Schedule an exact paid-order replay instead of ever processing unlocked.
     *
     * @param int   $order_id        WooCommerce order ID.
     * @param array $subscription_ids Optional explicitly attached subscriptions.
     * @return void
     */
    private function scheduleOrderPaidReplay(int $order_id, array $subscription_ids = []): void
    {
        $subscription_ids = array_values(array_unique(array_filter(array_map(
            'absint',
            $subscription_ids
        ))));
        $scheduled = false;
        $error = '';

        try {
            $scheduled = false !== ActionScheduler::scheduleSingle(
                ActionScheduler::HOOK_REPLAY_ORDER_PAID_PROCESSING,
                time() + 15,
                [$order_id, $subscription_ids],
                ActionScheduler::GROUP_BILLING
            );
        } catch (\Throwable $throwable) {
            $error = $throwable->getMessage();
        }

        if ($scheduled || !function_exists('wc_get_logger')) {
            return;
        }

        try {
            wc_get_logger()->error(
                sprintf(
                    'Could not schedule paid-order replay for order #%1$d.%2$s',
                    $order_id,
                    $error !== '' ? ' ' . $error : ''
                ),
                ['source' => 'arraysubs-order-integration']
            );
        } catch (\Throwable) {
            // Payment hooks must not fail because logging is unavailable.
        }
    }

    /**
     * Fire custom hook when WooCommerce order is created
     *
     * @param int       $order_id Order ID
     * @param \WC_Order $order Order object
     */
    public function onOrderCreated(int $order_id, $order = null): void
    {
        if (!$order) {
            $order = wc_get_order($order_id);
        }

        if (!$order) {
            return;
        }

        /**
         * Fires when a WooCommerce order is created
         *
         * @param int       $order_id The order ID
         * @param \WC_Order $order The order object
         */
        do_action('arraysubs_order_created', $order_id, $order);
    }

    /**
     * Collect changed order props during WooCommerce order saves.
     *
     * @param \WC_Order|mixed $order         Order object.
     * @param array           $updated_props Updated order props.
     * @return void
     */
    public function captureOrderUpdatedProps($order, array $updated_props): void
    {
        if (!$order instanceof \WC_Order) {
            return;
        }

        $order_id = $order->get_id();

        if ($order_id <= 0 || empty($updated_props)) {
            return;
        }

        $existing = $this->pending_order_audit_props[$order_id] ?? [];
        $merged   = array_merge($existing, $updated_props);

        $this->pending_order_audit_props[$order_id] = array_values(array_unique($merged));
    }

    /**
     * Capture a clean order snapshot before save for audit diffs.
     *
     * @param \WC_Order|mixed $order Order object.
     * @return void
     */
    public function captureOrderSnapshot($order): void
    {
        if (!$order instanceof \WC_Order) {
            return;
        }

        $order_id = $order->get_id();

        if ($order_id <= 0) {
            return;
        }

        $this->pending_order_audit_snapshots[$order_id] = new \WC_Order($order_id);
    }

    /**
     * Log admin-side order updates for audits.
     *
     * @param int             $order_id Order ID.
     * @param \WC_Order|mixed $order   Order object.
     * @return void
     */
    public function onOrderAdminUpdated(int $order_id, $order): void
    {
        if (!function_exists('arraysubs_add_global_note')) {
            return;
        }

        if (!$order instanceof \WC_Order) {
            $order = wc_get_order($order_id);
        }

        if (!$order instanceof \WC_Order) {
            return;
        }

        $updated_props  = $this->pending_order_audit_props[$order_id] ?? [];
        $before_order   = $this->pending_order_audit_snapshots[$order_id] ?? null;
        $audit_changes  = $before_order instanceof \WC_Order
            ? $this->buildOrderAuditChanges($updated_props, $before_order, $order)
            : [];
        $changed_fields = !empty($audit_changes)
            ? array_map(static fn(array $change): string => $change['label'], $audit_changes)
            : $this->getChangedOrderProps($updated_props);

        unset($this->pending_order_audit_props[$order_id]);
        unset($this->pending_order_audit_snapshots[$order_id]);

        if (empty($changed_fields)) {
            return;
        }

        $actor_id = get_current_user_id();

        arraysubs_add_global_note(
            sprintf(
                /* translators: 1: order number, 2: changed field labels. */
                __('Order updated: #%1$s — changed %2$s.', 'arraysubs'),
                esc_html($order->get_order_number()),
                esc_html(implode(', ', $changed_fields))
            ),
            'private',
            $actor_id > 0 ? $actor_id : 0,
            $audit_changes,
            'order'
        );
    }

    /**
     * Get changed WooCommerce order props as readable labels.
     *
     * @param array $updated_props Updated order props.
     * @return string[]
     */
    private function getChangedOrderProps(array $updated_props): array
    {
        if (empty($updated_props)) {
            return [];
        }

        $skip_keys = [
            'billing',
            'shipping',
            'order_key',
            'cart_hash',
            'version',
            'created_via',
            'customer_ip_address',
            'customer_user_agent',
            'recorded_sales',
            'recorded_coupon_usage_counts',
            'new_order_email_sent',
            'order_stock_reduced',
            'download_permissions_granted',
            'cogs_total_value',
        ];

        $labels = [
            'customer_id' => __('customer', 'arraysubs'),
            'payment_method' => __('payment method', 'arraysubs'),
            'payment_method_title' => __('payment method', 'arraysubs'),
            'transaction_id' => __('transaction ID', 'arraysubs'),
            'date_paid' => __('paid date', 'arraysubs'),
            'date_completed' => __('completed date', 'arraysubs'),
            'currency' => __('currency', 'arraysubs'),
            'discount_total' => __('discount total', 'arraysubs'),
            'discount_tax' => __('discount tax', 'arraysubs'),
            'shipping_total' => __('shipping total', 'arraysubs'),
            'shipping_tax' => __('shipping tax', 'arraysubs'),
            'cart_tax' => __('cart tax', 'arraysubs'),
            'total' => __('order total', 'arraysubs'),
            'prices_include_tax' => __('prices include tax', 'arraysubs'),
            'billing_first_name' => __('billing first name', 'arraysubs'),
            'billing_last_name' => __('billing last name', 'arraysubs'),
            'billing_company' => __('billing company', 'arraysubs'),
            'billing_address_1' => __('billing address line 1', 'arraysubs'),
            'billing_address_2' => __('billing address line 2', 'arraysubs'),
            'billing_city' => __('billing city', 'arraysubs'),
            'billing_state' => __('billing state', 'arraysubs'),
            'billing_postcode' => __('billing postcode', 'arraysubs'),
            'billing_country' => __('billing country', 'arraysubs'),
            'billing_email' => __('billing email', 'arraysubs'),
            'billing_phone' => __('billing phone', 'arraysubs'),
            'shipping_first_name' => __('shipping first name', 'arraysubs'),
            'shipping_last_name' => __('shipping last name', 'arraysubs'),
            'shipping_company' => __('shipping company', 'arraysubs'),
            'shipping_address_1' => __('shipping address line 1', 'arraysubs'),
            'shipping_address_2' => __('shipping address line 2', 'arraysubs'),
            'shipping_city' => __('shipping city', 'arraysubs'),
            'shipping_state' => __('shipping state', 'arraysubs'),
            'shipping_postcode' => __('shipping postcode', 'arraysubs'),
            'shipping_country' => __('shipping country', 'arraysubs'),
            'shipping_phone' => __('shipping phone', 'arraysubs'),
        ];

        $changed = [];

        foreach ($updated_props as $key) {
            if (in_array($key, $skip_keys, true)) {
                continue;
            }

            $changed[] = $labels[$key] ?? ucwords(str_replace('_', ' ', (string) $key));
        }

        return array_values(array_unique($changed));
    }

    /**
     * Build structured order audit changes from before/after snapshots.
     *
     * @param array     $updated_props Updated order props.
     * @param \WC_Order $before       Previous order snapshot.
     * @param \WC_Order $after        Current order object.
     * @return array<int, array<string, string>>
     */
    private function buildOrderAuditChanges(array $updated_props, \WC_Order $before, \WC_Order $after): array
    {
        $labels = [
            'customer_id' => __('Customer', 'arraysubs'),
            'payment_method' => __('Payment method', 'arraysubs'),
            'payment_method_title' => __('Payment method title', 'arraysubs'),
            'transaction_id' => __('Transaction ID', 'arraysubs'),
            'date_paid' => __('Paid date', 'arraysubs'),
            'date_completed' => __('Completed date', 'arraysubs'),
            'currency' => __('Currency', 'arraysubs'),
            'discount_total' => __('Discount total', 'arraysubs'),
            'discount_tax' => __('Discount tax', 'arraysubs'),
            'shipping_total' => __('Shipping total', 'arraysubs'),
            'shipping_tax' => __('Shipping tax', 'arraysubs'),
            'cart_tax' => __('Cart tax', 'arraysubs'),
            'total' => __('Order total', 'arraysubs'),
            'prices_include_tax' => __('Prices include tax', 'arraysubs'),
            'billing_first_name' => __('Billing first name', 'arraysubs'),
            'billing_last_name' => __('Billing last name', 'arraysubs'),
            'billing_company' => __('Billing company', 'arraysubs'),
            'billing_address_1' => __('Billing address line 1', 'arraysubs'),
            'billing_address_2' => __('Billing address line 2', 'arraysubs'),
            'billing_city' => __('Billing city', 'arraysubs'),
            'billing_state' => __('Billing state', 'arraysubs'),
            'billing_postcode' => __('Billing postcode', 'arraysubs'),
            'billing_country' => __('Billing country', 'arraysubs'),
            'billing_email' => __('Billing email', 'arraysubs'),
            'billing_phone' => __('Billing phone', 'arraysubs'),
            'shipping_first_name' => __('Shipping first name', 'arraysubs'),
            'shipping_last_name' => __('Shipping last name', 'arraysubs'),
            'shipping_company' => __('Shipping company', 'arraysubs'),
            'shipping_address_1' => __('Shipping address line 1', 'arraysubs'),
            'shipping_address_2' => __('Shipping address line 2', 'arraysubs'),
            'shipping_city' => __('Shipping city', 'arraysubs'),
            'shipping_state' => __('Shipping state', 'arraysubs'),
            'shipping_postcode' => __('Shipping postcode', 'arraysubs'),
            'shipping_country' => __('Shipping country', 'arraysubs'),
            'shipping_phone' => __('Shipping phone', 'arraysubs'),
        ];

        $changes  = [];
        $currency = $after->get_currency();

        foreach ($updated_props as $key) {
            $old_value = $this->getOrderAuditPropValue($before, $key, $currency);
            $new_value = $this->getOrderAuditPropValue($after, $key, $currency);

            if ($old_value === $new_value) {
                continue;
            }

            $changes[] = arraysubs_create_audit_change_entry(
                $labels[$key] ?? ucwords(str_replace('_', ' ', (string) $key)),
                $old_value,
                $new_value
            );
        }

        return $changes;
    }

    /**
     * Get a formatted audit value for an order property.
     *
     * @param \WC_Order $order    Order object.
     * @param string    $key      Property key.
     * @param string    $currency Currency code.
     * @return string
     */
    private function getOrderAuditPropValue(\WC_Order $order, string $key, string $currency): string
    {
        switch ($key) {
            case 'customer_id':
                return arraysubs_format_audit_value($order->get_customer_id());
            case 'payment_method':
                return arraysubs_format_audit_value($order->get_payment_method());
            case 'payment_method_title':
                return arraysubs_format_audit_value($order->get_payment_method_title());
            case 'transaction_id':
                return arraysubs_format_audit_value($order->get_transaction_id());
            case 'date_paid':
                return $this->formatOrderDateAuditValue($order->get_date_paid());
            case 'date_completed':
                return $this->formatOrderDateAuditValue($order->get_date_completed());
            case 'currency':
                return arraysubs_format_audit_value($order->get_currency());
            case 'discount_total':
            case 'discount_tax':
            case 'shipping_total':
            case 'shipping_tax':
            case 'cart_tax':
            case 'total':
                $getter = 'get_' . $key;
                return arraysubs_format_audit_value($order->{$getter}(), 'money', ['currency' => $currency]);
            case 'prices_include_tax':
                return arraysubs_format_audit_value($order->get_prices_include_tax());
            default:
                if (str_starts_with($key, 'billing_') || str_starts_with($key, 'shipping_')) {
                    $getter = 'get_' . $key;
                    return arraysubs_format_audit_value($order->{$getter}());
                }
        }

        return '—';
    }

    /**
     * Format an order date object for audits.
     *
     * @param \WC_DateTime|mixed $date Date object.
     * @return string
     */
    private function formatOrderDateAuditValue($date): string
    {
        if (!$date instanceof \WC_DateTime) {
            return '—';
        }

        return arraysubs_format_timestamp_local($date->getTimestamp());
    }

    /**
     * Handle WooCommerce order status change
     *
     * @param int       $order_id Order ID
     * @param string    $old_status Old status (without wc- prefix)
     * @param string    $new_status New status (without wc- prefix)
     * @param \WC_Order $order Order object
     */
    public function onOrderStatusChanged(int $order_id, string $old_status, string $new_status, $order): void
    {
        if (function_exists('arraysubs_add_global_note') && $order instanceof \WC_Order) {
            $actor_id = get_current_user_id();

            arraysubs_add_global_note(
                sprintf(
                    /* translators: 1: order number, 2: old status, 3: new status. */
                    __('Order #%1$s status changed from %2$s to %3$s.', 'arraysubs'),
                    esc_html($order->get_order_number()),
                    esc_html(wc_get_order_status_name($old_status)),
                    esc_html(wc_get_order_status_name($new_status))
                ),
                'private',
                $actor_id > 0 ? $actor_id : 0,
                [
                    arraysubs_create_audit_change_entry(
                        __('Order status', 'arraysubs'),
                        wc_get_order_status_name($old_status),
                        wc_get_order_status_name($new_status)
                    ),
                ],
                'order'
            );
        }

        /**
         * Fires when WooCommerce order status changes
         *
         * @param int       $order_id The order ID
         * @param string    $new_status The new status
         * @param string    $old_status The old status
         * @param \WC_Order $order The order object
         */
        do_action('arraysubs_order_status_changed', $order_id, $new_status, $old_status, $order);
        // A paid plan-switch order has its own finalizer, which listens to
        // WooCommerce's paid signals: PlanSwitching Hooks::onProrationOrderPaid()
        // for plan_switch, SubscriptionCheckout Hooks::onCheckoutMigrationOrderPaid()
        // for plan_switch_checkout. It must never enter the generic
        // initial-payment or renewal fan-out because that path can restart
        // trials, advance dates, and fire payment hooks.
        $order_type = $order instanceof \WC_Order
            ? (string) $order->get_meta('_arraysubs_order_type', true)
            : '';

        // Fire order paid event for completed/processing.
        if (
            in_array($new_status, ['completed', 'processing'], true)
            && !in_array($order_type, ['plan_switch', 'plan_switch_checkout'], true)
        ) {
            /**
             * Fires when order is considered paid
             *
             * @param int       $order_id The order ID
             * @param \WC_Order $order The order object
             */
            do_action('arraysubs_order_paid', $order_id, $order);
        }

        // Handle order failure/cancellation
        if (in_array($new_status, ['failed', 'cancelled'], true)) {
            $this->handleOrderFailure($order_id, $order);
        }
    }

    /**
     * Handle subscription created event
     * 
     * The canonical Subscriptions/Hooks.php emitter passes a WP_Post after all
     * subscription metadata has been persisted.
     *
     * @param int      $subscription_id Subscription ID.
     * @param \WP_Post $data            Subscription post object.
     */
    public function onSubscriptionCreated(int $subscription_id, \WP_Post $data): void
    {
        // Calculate and set next payment date if not set
        $next_payment_date = get_post_meta($subscription_id, '_next_payment_date', true);

        if (empty($next_payment_date)) {
            $this->calculateAndSetNextPaymentDate($subscription_id);
        }

        $parent_order_id = absint(get_post_meta($subscription_id, '_parent_order_id', true));

        // Orders may use HPOS, so the relationship must go through the
        // WooCommerce data store rather than WordPress post meta.
        if (
            $parent_order_id > 0
            && function_exists('arraysubs_link_subscription_to_parent_order')
        ) {
            arraysubs_link_subscription_to_parent_order(
                $parent_order_id,
                $subscription_id
            );
        }
    }

    /**
     * Handle subscription status changed event
     *
     * Status transitions and their effects on Action Scheduler:
     * - Active/Trial: Schedule renewal (if not already scheduled)
     * - Pending-Cancel: Keep renewal scheduled (subscription stays active until end of period)
     * - Paused: Unschedule renewal for a customer vacation pause
     * - On-Hold: Unschedule renewal while payment/dunning is unresolved
     * - Cancelled/Expired: Unschedule ALL actions + clear next payment date
     *
     * @param int    $subscription_id Subscription ID
     * @param string $new_status New status
     * @param string $old_status Old status
     */
    public function onSubscriptionStatusChanged(int $subscription_id, string $new_status, string $old_status): void
    {
        $reactivation_statuses = ['arraysubs-cancelled', 'arraysubs-expired', 'arraysubs-on-hold'];
        $status_context        = (string) get_post_meta($subscription_id, '_arraysubs_status_change_context', true);
        $is_initial_payment    = 'initial_payment' === $status_context;

        // When subscription becomes active, recalculate next payment if needed and schedule renewal
        if ($new_status === 'arraysubs-active' && $old_status !== 'arraysubs-active') {
            $deferred = (bool) get_post_meta($subscription_id, DeferredActivation::META, true);
            if (!$deferred || !get_post_meta($subscription_id, '_next_payment_date', true)) {
                $this->recalculateNextPaymentOnReactivation($subscription_id, $old_status);
            }

            if (!$is_initial_payment) {
                $this->validateGatewayOnReactivation($subscription_id, $old_status);
            }

            $next_payment = (string) get_post_meta($subscription_id, '_next_payment_date', true);
            $due = $next_payment !== '' ? strtotime($next_payment . ' UTC') : false;
            if ($deferred && $due && $due <= time()) {
                // Preserve the agreed billing date, but do not lose the jobs
                // merely because manual approval arrived after that date.
                RenewalScheduler::schedule($subscription_id, $due);
            } else {
                $this->scheduleSubscriptionRenewal($subscription_id);
            }

            if (!$is_initial_payment && in_array($old_status, $reactivation_statuses, true)) {
                do_action('arraysubs_data_reactivated', $subscription_id, $old_status);
            }
        }

        // When subscription becomes trial (and wasn't already active/trial), schedule renewal
        if ($new_status === 'arraysubs-trial' && !in_array($old_status, ['arraysubs-active', 'arraysubs-trial'], true)) {
            $this->scheduleSubscriptionRenewal($subscription_id);
        }

        // These states are both non-billable, but remain semantically distinct:
        // Paused is customer vacation time; On Hold is payment/admin state.
        if (in_array($new_status, ['arraysubs-paused', 'arraysubs-on-hold'], true)) {
            $this->unscheduleSubscriptionRenewal($subscription_id);
        }

        // When subscription is cancelled or expired, unschedule ALL future actions
        // and clear the next payment date so it does not display stale data
        if (in_array($new_status, ['arraysubs-cancelled', 'arraysubs-expired'], true)) {
            ActionScheduler::unscheduleAllForSubscription($subscription_id);
            update_post_meta($subscription_id, '_next_payment_date', '');
        }
    }

    /**
     * Recalculate next payment date when a subscription is reactivated
     *
     * Handles:
     * - Cancelled/Expired/On-Hold → Active: recalculate from now using billing period
     * - Trial → Active (admin manual activation): recalculate from now using billing period
     * - Pending → Active: keep the pre-calculated next payment date from checkout
     *
     * @param int    $subscription_id Subscription ID
     * @param string $old_status Previous status
     */
    private function recalculateNextPaymentOnReactivation(int $subscription_id, string $old_status): void
    {
        $needs_recalculation = in_array($old_status, ['arraysubs-cancelled', 'arraysubs-expired', 'arraysubs-on-hold', 'arraysubs-trial'], true);

        if (!$needs_recalculation) {
            return;
        }

        // Clear stale lifecycle meta that no longer applies after reactivation
        if (in_array($old_status, ['arraysubs-cancelled', 'arraysubs-expired'], true)) {
            delete_post_meta($subscription_id, '_end_date');
            delete_post_meta($subscription_id, '_waiting_cancellation');
            delete_post_meta($subscription_id, '_cancellation_scheduled_date');
            delete_post_meta($subscription_id, '_on_hold_date');
        }

        $billing_interval = (int) get_post_meta($subscription_id, '_billing_interval', true) ?: 1;
        $billing_period   = get_post_meta($subscription_id, '_billing_period', true) ?: 'month';

        // Lifetime subscriptions do not have recurring payments
        if ($billing_period === 'lifetime') {
            update_post_meta($subscription_id, '_next_payment_date', '');
            return;
        }

        $existing_next_payment = get_post_meta($subscription_id, '_next_payment_date', true);

        if (!empty($existing_next_payment) && strtotime($existing_next_payment) > time()) {
            return;
        }

        // A synced subscription belongs to a cohort that all bills on the same
        // day. Reactivating it on a plain anniversary from "now" would quietly
        // move it off that day forever — and on a delayed-settlement gateway
        // that happens with no payment failure at all, just a debit that took
        // longer to clear than the on-hold grace. Route through the single
        // sync-aware implementation instead of recomputing here.
        if ('yes' === get_post_meta($subscription_id, '_renewal_sync_enabled', true)) {
            $this->calculateAndSetNextPaymentDate($subscription_id, current_time('mysql', true));
            return;
        }

        $next_payment_date = arraysubs_calculate_next_payment_date(
            current_time('mysql', true),
            $billing_interval,
            $billing_period
        );

        $this->persistNextPaymentDate($subscription_id, $next_payment_date, 'reactivation');
    }

    /**
     * Validate the payment gateway state when a subscription is reactivated
     *
     * Checks whether the subscription's original payment gateway is still
     * available and properly configured. Adds subscription notes to inform
     * the admin about the gateway state after reactivation:
     * - Manual payment: simple reactivation note
     * - Automatic gateway available + payment method valid: confirms auto-billing
     * - Automatic gateway available but payment method missing/expired: warning note
     * - Automatic gateway no longer available: warning that billing will be manual
     *
     * A stored gateway ID alone does not make a subscription automatic.
     * Checkout writes the WooCommerce method into `_payment_gateway` for every
     * subscription, so bank transfer, cheque and cash on delivery arrive here
     * as `bacs`, `cheque` and `cod`. Those, and any gateway ArraySubs cannot
     * charge (a third-party method or a bare host-gateway alias without a
     * captured credential), are manual billing. Only persisted automatic
     * billing context — an ArraySubs gateway identity or provider-owned
     * routing/credential meta — gets the availability checks below.
     *
     * @param int    $subscription_id Subscription ID
     * @param string $old_status Previous status before reactivation
     */
    private function validateGatewayOnReactivation(int $subscription_id, string $old_status): void
    {
        $reactivation_statuses = ['arraysubs-cancelled', 'arraysubs-expired', 'arraysubs-on-hold'];

        if (!in_array($old_status, $reactivation_statuses, true)) {
            return;
        }

        if (!function_exists('arraysubs_add_subscription_note')) {
            return;
        }

        $payment_method_title = (string) get_post_meta($subscription_id, '_payment_method_title', true);
        $payment_gateway      = (string) get_post_meta($subscription_id, '_payment_gateway', true);

        $old_status_label = arraysubs_get_subscription_status_name($old_status);
        $gateway_title    = '' !== $payment_gateway
            ? arraysubs_get_subscription_gateway_title($subscription_id, $payment_gateway)
            : '';

        $is_automatic_billing = '' !== $payment_gateway
            && arraysubs_subscription_has_persisted_automatic_payment_context($subscription_id);

        // Manual payment subscription — no gateway checks needed
        if (!$is_automatic_billing) {
            if ('' === $gateway_title) {
                $gateway_title = '' !== $payment_method_title ? $payment_method_title : __('Manual', 'arraysubs');
            }

            arraysubs_add_subscription_note(
                $subscription_id,
                sprintf(
                    /* translators: 1: old status, 2: payment method title */
                    __('Subscription reactivated from %1$s. Payment method: %2$s (manual billing).', 'arraysubs'),
                    $old_status_label,
                    $gateway_title
                ),
                'private',
                0,
                [],
                'subscription'
            );
            return;
        }

        // Automatic payment subscription — validate gateway availability.
        // Availability is the gateway's presence, not the subscription's
        // automatic classification: a binding the gateway refuses (errored)
        // is reported by the status check below and keeps its marker.
        $is_gateway_available = GatewayRegistry::isRegistered($payment_gateway);

        if (!$is_gateway_available) {
            // Gateway was set but is no longer registered/enabled (Pro deactivated or gateway disabled)
            // This is not a verified detach: provider identifiers are retained
            // so recurring billing can be reconciled when Pro/the gateway is
            // restored. Reserve `detached` for the atomic full-detach service
            // after remote cancellation has been proven.
            $meta_result = GatewayMetaStore::persist($subscription_id, ['_gateway_status' => 'unavailable']);

            if (is_wp_error($meta_result)) {
                $this->logGatewayMetaError($subscription_id, $meta_result);
                return;
            }

            arraysubs_add_subscription_note(
                $subscription_id,
                sprintf(
                    /* translators: 1: old status, 2: payment gateway title */
                    __('Subscription reactivated from %1$s. Warning: The automatic payment gateway (%2$s) is no longer available. Future renewals will use manual billing (invoice). The customer will need to pay renewal invoices manually, or the payment method must be updated.', 'arraysubs'),
                    $old_status_label,
                    $gateway_title
                ),
                'private',
                0,
                [],
                'subscription'
            );
            return;
        }

        // Gateway is available — check payment method and gateway status
        $gateway_status    = get_post_meta($subscription_id, '_gateway_status', true);
        $gateway_pm_id     = get_post_meta($subscription_id, '_gateway_payment_method_id', true);
        $auto_renew        = function_exists('arraysubs_is_auto_renew_enabled')
            ? arraysubs_is_auto_renew_enabled($subscription_id)
            : true;

        // Check for payment method issues
        if (empty($gateway_pm_id)) {
            arraysubs_add_subscription_note(
                $subscription_id,
                sprintf(
                    /* translators: 1: old status, 2: payment method title */
                    __('Subscription reactivated from %1$s. Warning: No stored payment method found for the automatic gateway (%2$s). The customer must update their payment method before the next renewal, otherwise a manual invoice will be generated.', 'arraysubs'),
                    $old_status_label,
                    $gateway_title
                ),
                'private',
                0,
                [],
                'subscription'
            );
            return;
        }

        // Check gateway status
        if (!empty($gateway_status) && !in_array($gateway_status, ['active', ''], true)) {
            arraysubs_add_subscription_note(
                $subscription_id,
                sprintf(
                    /* translators: 1: old status, 2: payment method title, 3: gateway status */
                    __('Subscription reactivated from %1$s. Warning: The automatic payment gateway (%2$s) status is "%3$s". Automatic billing may not process until the gateway status is restored. If the gateway cannot be resumed, a manual invoice will be generated for the next renewal.', 'arraysubs'),
                    $old_status_label,
                    $gateway_title,
                    $gateway_status
                ),
                'private',
                0,
                [],
                'subscription'
            );
            return;
        }

        // Check auto-renew toggle
        if (!$auto_renew) {
            arraysubs_add_subscription_note(
                $subscription_id,
                sprintf(
                    /* translators: 1: old status, 2: payment method title */
                    __('Subscription reactivated from %1$s. Gateway: %2$s. Note: Auto-renew is currently disabled by the customer. The next renewal will generate a manual invoice unless auto-renew is re-enabled.', 'arraysubs'),
                    $old_status_label,
                    $gateway_title
                ),
                'private',
                0,
                [],
                'subscription'
            );
            return;
        }

        // All checks passed — gateway is healthy
        arraysubs_add_subscription_note(
            $subscription_id,
            sprintf(
                /* translators: 1: old status, 2: payment method title */
                __('Subscription reactivated from %1$s. Automatic billing will continue via %2$s.', 'arraysubs'),
                $old_status_label,
                $gateway_title
            ),
            'private',
            0,
            [],
            'subscription'
        );
    }

    /**
     * Activate subscriptions when order is paid
     *
     * This method can be called multiple times if an order transitions through
     * multiple paid statuses (e.g., pending → processing → completed).
     * We prevent duplicate processing by checking order meta.
     *
     * @param int       $order_id Order ID
     * @param \WC_Order $order Order object
     */
    public function activateSubscriptionsFromOrder(int $order_id, $order): void
    {
        if (!$order instanceof \WC_Order) {
            return;
        }

        if (in_array((string) $order->get_meta('_arraysubs_order_type', true), ['plan_switch', 'plan_switch_checkout'], true)) {
            return;
        }

        // Cheap pre-check before touching the lock. The authoritative check
        // happens again below after a forced meta re-read.
        if ($order->get_meta('_subscription_payment_processed', true) === 'yes') {
            return;
        }

        // Per-order atomic claim. The paid fan-out can be triggered
        // concurrently by a gateway webhook, the scheduled renewal action's
        // inline payment_complete(), and the reconcile sweep. Without this
        // lock the _subscription_payment_processed read-then-write window
        // spans the entire body, so two triggers could both pass it and
        // double-advance _next_payment_date / double-fire side effects.
        //
        // IMPORTANT: on contention we must NEVER skip silently — the loser
        // could be the only path that would ever run this fan-out (e.g. the
        // inline payment_complete inside RenewalProcessor::process()). We
        // briefly wait for the holder, then fall through relying on the
        // meta guard (exactly today's protection level, never less).
        $locked = ActionScheduler::acquireLock(ActionScheduler::HOOK_ORDER_PAID_PROCESSING, [$order_id]);

        if (!$locked) {
            for ($attempt = 0; $attempt < 3 && !$locked; $attempt++) {
                sleep(1);
                $locked = ActionScheduler::acquireLock(ActionScheduler::HOOK_ORDER_PAID_PROCESSING, [$order_id]);
            }
        }

        if (!$locked) {
            $this->scheduleOrderPaidReplay($order_id);
            return;
        }

        try {
            // Force a fresh meta read: this WC_Order instance was hydrated
            // before any concurrent holder finished its work.
            $order->read_meta_data(true);

            if ($order->get_meta('_subscription_payment_processed', true) === 'yes') {
                return;
            }

            // Check if this is a renewal order first (uses _subscription_id singular)
            $is_renewal = $order->get_meta('_is_renewal_order');
            $subscription_ids = [];

            if ($is_renewal === 'yes') {
                // Renewal orders store subscription ID in _subscription_id (singular)
                $subscription_id = (int) $order->get_meta('_subscription_id', true);
                if ($subscription_id) {
                    $subscription_ids = [$subscription_id];
                }
            }

            // If not a renewal or no subscription found, check _subscription_ids (plural, for initial orders)
            if (empty($subscription_ids)) {
                $subscription_ids = get_post_meta($order_id, '_subscription_ids', true);
            }

            if (empty($subscription_ids) || !is_array($subscription_ids)) {
                // No direct subscription link, check order items for subscription info
                $subscription_ids = $this->findSubscriptionsInOrder($order);
            }

            if (empty($subscription_ids) && function_exists('arraysubs_get_subscription_ids_for_order')) {
                $subscription_ids = arraysubs_get_subscription_ids_for_order($order);
            }

            if (empty($subscription_ids)) {
                return;
            }

            $subscription_ids = array_values(array_unique(array_filter(array_map('absint', $subscription_ids))));

            if (empty($subscription_ids)) {
                return;
            }

            if ($is_renewal !== 'yes') {
                update_post_meta($order_id, '_subscription_ids', $subscription_ids);
            }

            foreach ($subscription_ids as $subscription_id) {
                $subscription = get_post($subscription_id);

                if (!$subscription || $subscription->post_type !== 'arraysubs_data') {
                    continue;
                }

                if ($is_renewal) {
                    $renewal_result = $this->processRenewalPayment($subscription_id, $order_id, $order);
                    if (is_wp_error($renewal_result)) {
                        $this->handleRenewalProcessingError(
                            $subscription_id,
                            $order,
                            $renewal_result
                        );
                        return;
                    }
                } else {
                    if (!$this->processInitialPayment($subscription_id, $order_id, $order)) {
                        $this->scheduleOrderPaidReplay($order_id);
                        return;
                    }
                }
            }

            // Mark order as processed to prevent duplicate processing.
            // Written LAST deliberately: writing it before the work would turn
            // a crash mid-fan-out into a permanently skipped renewal advance
            // (paid invoice, stale _next_payment_date → the hourly batch
            // would raise a duplicate invoice and charge again). A crash
            // before this line re-runs the fan-out, which is date-idempotent
            // because the next-cycle advance derives from the order's fixed
            // _renewal_scheduled_date anchor, never from payment time.
            $order->update_meta_data('_subscription_payment_processed', 'yes');
            $order->save();
        } finally {
            ActionScheduler::releaseLock(ActionScheduler::HOOK_ORDER_PAID_PROCESSING, [$order_id]);
        }
    }

    /**
     * Process renewal payment for subscription
     *
     * @param int       $subscription_id Subscription ID
     * @param int       $order_id Order ID
     * @param \WC_Order $order Order object
     */
    private function processRenewalPayment(int $subscription_id, int $order_id, $order)
    {
        if (
            !function_exists('arraysubs_acquire_subscription_mutation_lock')
            || !arraysubs_acquire_subscription_mutation_lock($subscription_id)
        ) {
            return new \WP_Error(
                'renewal_subscription_locked',
                __('The subscription is being updated. Paid-order processing will retry shortly.', 'arraysubs'),
                ['retryable' => true]
            );
        }

        try {
            $order->read_meta_data(true);

            // The order-paid hook can arrive after a concurrent immediate or
            // end-of-period cancellation committed. Re-read lifecycle state
            // inside the canonical subscription lock and stop before payment
            // counters, dates, status, schedules, or hooks are advanced. The
            // paid order is retained for explicit refund/reconciliation.
            clean_post_cache($subscription_id);
            wp_cache_delete($subscription_id, 'post_meta');
            $subscription = arraysubs_get_subscription($subscription_id);
            $subscription_status = $subscription instanceof \WP_Post
                ? (string) $subscription->post_status
                : '';
            $failure_at = \ArraySubs\Features\RecurringBilling\Services\GracePolicy::timestamp(get_post_meta($subscription_id, '_last_payment_failure', true));
            $recovering = $subscription_status === 'arraysubs-on-hold' || ($failure_at && $order->get_date_created() && $failure_at >= $order->get_date_created()->getTimestamp());
            $waiting_cancellation = '1' === (string) get_post_meta(
                $subscription_id,
                '_waiting_cancellation',
                true
            );

            if (
                !$subscription instanceof \WP_Post
                || $waiting_cancellation
                || !in_array(
                    $subscription_status,
                    ['arraysubs-active', 'arraysubs-trial', 'arraysubs-on-hold'],
                    true
                )
            ) {
                return new \WP_Error(
                    'renewal_payment_lifecycle_blocked',
                    __(
                        'The paid renewal cannot advance because the subscription is cancelled, expired, or awaiting cancellation. The payment requires operator reconciliation.',
                        'arraysubs'
                    ),
                    [
                        'retryable'              => false,
                        'reconciliation_required' => true,
                        'subscription_status'    => $subscription_status,
                        'waiting_cancellation'   => $waiting_cancellation,
                    ]
                );
            }

            // A renewal and its deferred switch form one signed contract. If
            // either side exists without the other, stop before advancing the
            // paid cycle so an operator can reconcile the charged terms.
            $pending_payload = $order->get_meta('_pending_switch_payload', true);
            $has_order_switch_contract = is_array($pending_payload)
                || (string) $order->get_meta('_arraysubs_pending_switch_id', true) !== ''
                || (string) $order->get_meta('_arraysubs_pending_switch_signature', true) !== '';
            $current_pending = arraysubs_get_pending_switch($subscription_id);

            if ($has_order_switch_contract) {
                if (!is_array($pending_payload)) {
                    return new \WP_Error(
                        'pending_switch_order_contract_missing',
                        __('The paid renewal order has an incomplete pending-switch contract.', 'arraysubs'),
                        ['retryable' => false]
                    );
                }

                $switch_result = $this->applyPendingSwitch(
                    $subscription_id,
                    $pending_payload,
                    $order
                );
                if (is_wp_error($switch_result)) {
                    return $switch_result;
                }
            } elseif ($current_pending !== null) {
                return new \WP_Error(
                    'pending_switch_order_snapshot_missing',
                    __('A pending plan switch exists but the paid renewal order has no signed switch snapshot.', 'arraysubs'),
                    ['retryable' => false]
                );
            }

            // Update payment tracking only after any signed deferred switch
            // has finalized. A failure above must not advance the paid cycle.
            update_post_meta($subscription_id, '_last_payment_date', current_time('mysql', true));

            // Use the immutable renewal cycle number rather than read+increment.
            // This makes a replay after a mid-request failure idempotent.
            if ((float) $order->get_total() > 0) {
                $completed_payments = (int) get_post_meta($subscription_id, '_completed_payments', true);
                $renewal_cycle = max(1, absint($order->get_meta('_renewal_cycle_number', true)));
                update_post_meta(
                    $subscription_id,
                    '_completed_payments',
                    max($completed_payments, $renewal_cycle)
                );
            }

            // Add order to subscription's order list (stored as JSON).
            $order_ids_json = get_post_meta($subscription_id, '_order_ids', true);
            $order_ids = !empty($order_ids_json) ? json_decode($order_ids_json, true) : [];
            if (!is_array($order_ids)) {
                $order_ids = [];
            }
            if (!in_array($order_id, $order_ids, true)) {
                $order_ids[] = $order_id;
                update_post_meta($subscription_id, '_order_ids', \wp_json_encode($order_ids));
            }

            // Delete only this paid order's pointer. A delayed completion for
            // an older renewal must not erase a newer unpaid invoice.
            delete_post_meta($subscription_id, '_pending_renewal_order_id', $order_id);
            delete_post_meta($subscription_id, '_on_hold_date');

            if (function_exists('arraysubs_reset_payment_retry_attempts')) {
                arraysubs_reset_payment_retry_attempts($subscription_id);
            }

            $scheduled_base_date = $this->getRenewalScheduleBaseDate($subscription_id, $order);
            $this->calculateAndSetNextPaymentDate($subscription_id, $scheduled_base_date);
            $this->scheduleSubscriptionRenewal($subscription_id);
            $this->checkDifferentRenewalPrice($subscription_id);

            $current_status = get_post_status($subscription_id);
            if (in_array($current_status, ['arraysubs-on-hold', 'arraysubs-active', 'arraysubs-trial'], true)) {
                $new_status = 'arraysubs-active';

                if ($current_status !== $new_status) {
                    update_post_meta($subscription_id, '_arraysubs_renewal_activation_in_progress', $order_id);
                    update_post_meta($subscription_id, '_arraysubs_status_change_context', 'renewal_payment');

                    try {
                        wp_update_post([
                            'ID'          => $subscription_id,
                            'post_status' => $new_status,
                        ]);
                    } finally {
                        delete_post_meta($subscription_id, '_arraysubs_renewal_activation_in_progress');
                        delete_post_meta($subscription_id, '_arraysubs_status_change_context');
                    }
                }
            }

            // Read before the cycle pointer below advances: whether this is the
            // trial's first paid cycle, so its conversion is announced once.
            $converts_trial = TrialConverter::paidRenewalConvertsTrial($subscription_id, $order_id);

            // Only a successfully paid renewal advances the usage cycle. The
            // immutable order ID also makes delayed/replayed completions safe.
            update_post_meta($subscription_id, '_current_cycle_order_id', max(
                (int) get_post_meta($subscription_id, '_current_cycle_order_id', true),
                $order_id
            ));

            do_action('arraysubs_renewal_payment_complete', $subscription_id, $order_id);
            if ($recovering) {
                do_action('arraysubs_grace_recovered', arraysubs_get_subscription($subscription_id), $order);
            }

            if ($converts_trial) {
                TrialConverter::announcePaidConversion($subscription_id, $order_id);
            }

            /**
             * Fires after a gateway payment succeeds (renewal payment).
             *
             * @param int    $subscription_id Subscription ID.
             * @param int    $order_id        Order ID.
             * @param string $txn_id          Transaction ID from the order.
             * @param string $gateway_slug    Payment gateway slug.
             */
            do_action(
                'arraysubs_gateway_payment_succeeded',
                $subscription_id,
                $order_id,
                $order->get_transaction_id(),
                arraysubs_get_subscription_gateway($subscription_id) ?: $order->get_payment_method()
            );

            $order->delete_meta_data('_arraysubs_renewal_processing_error_hash');

            return true;
        } catch (\Throwable $throwable) {
            if (function_exists('wc_get_logger')) {
                wc_get_logger()->error(
                    sprintf(
                        'Paid renewal processing failed for order #%1$d and subscription #%2$d: %3$s',
                        $order_id,
                        $subscription_id,
                        $throwable->getMessage()
                    ),
                    ['source' => 'arraysubs-order-integration']
                );
            }

            return new \WP_Error(
                'renewal_processing_exception',
                __('Paid renewal processing encountered an unexpected error and will retry.', 'arraysubs'),
                ['retryable' => true]
            );
        } finally {
            arraysubs_release_subscription_mutation_lock($subscription_id);
        }
    }

    /**
     * Apply a deferred plan switch (APPLY_AT_RENEWAL) after the renewal
     * order is paid. Updates the subscription product, billing period,
     * interval, quantity, and recurring price to the target plan, then
     * clears the pending-switch meta. The next-payment recalculation in
     * processRenewalPayment() runs immediately after this and uses the
     * new billing period.
     *
     * @param int   $subscription_id Subscription ID.
     * @param array $payload         The pending-switch payload from the order.
     * @param int   $order_id        Renewal order ID (for the audit note).
     */
    private function applyPendingSwitch(int $subscription_id, array $payload, \WC_Order $order)
    {
        $contract_validation = $this->validatePendingSwitchOrder($subscription_id, $payload, $order);
        if (is_wp_error($contract_validation)) {
            return $contract_validation;
        }

        $state = $order->get_meta('_arraysubs_pending_switch_apply_state', true);
        $state = is_array($state) ? $state : [];
        $state_outcome = sanitize_key((string) ($state['outcome'] ?? ''));

        if (
            !empty($state)
            && (
                !hash_equals((string) $payload['pending_switch_id'], (string) ($state['pending_switch_id'] ?? ''))
                || !hash_equals((string) $payload['signature'], (string) ($state['signature'] ?? ''))
                || !in_array($state_outcome, ['applying', 'applied'], true)
            )
        ) {
            return new \WP_Error(
                'pending_switch_apply_state_invalid',
                __('The renewal order has an invalid pending-switch application state.', 'arraysubs'),
                ['retryable' => false]
            );
        }

        $current_pending = arraysubs_get_pending_switch($subscription_id);
        if (is_array($current_pending)) {
            $current_validation = arraysubs_validate_pending_switch_snapshot(
                $subscription_id,
                $current_pending
            );
            if (is_wp_error($current_validation)) {
                return $current_validation;
            }
        }

        $target_matches = $this->pendingSwitchTargetMatchesSubscription(
            $subscription_id,
            $payload
        );

        // Recovery point: PlanManager may have completed before PHP stopped.
        // The durable `applying` marker and exact target-state comparison let
        // a replay finish cleanup without firing PlanManager a second time.
        if ($target_matches && in_array($state_outcome, ['applying', 'applied'], true)) {
            $state['outcome'] = 'applied';
            $state['updated_at'] = current_time('mysql', true);
            $this->persistPendingSwitchApplyState($order, $state);

            if (
                is_array($current_pending)
                && arraysubs_pending_switch_snapshots_match($payload, $current_pending)
            ) {
                arraysubs_clear_pending_switch_if_matches($subscription_id, $payload, 'applied');
            }

            $this->announcePendingSwitchApplication($subscription_id, $payload, $order, $state);
            return true;
        }

        if (
            !is_array($current_pending)
            || !arraysubs_pending_switch_snapshots_match($payload, $current_pending)
        ) {
            return new \WP_Error(
                'pending_switch_stale_renewal_order',
                __('This paid renewal order belongs to an older pending plan switch and was not applied.', 'arraysubs'),
                ['retryable' => false]
            );
        }

        $source_validation = arraysubs_pending_switch_source_matches_subscription(
            $subscription_id,
            $payload
        );
        if (is_wp_error($source_validation)) {
            return $source_validation;
        }

        if ($state_outcome === 'applied') {
            return new \WP_Error(
                'pending_switch_applied_state_mismatch',
                __('The pending-switch state says it was applied but the subscription does not match.', 'arraysubs'),
                ['retryable' => false]
            );
        }

        $state = [
            'pending_switch_id' => (string) $payload['pending_switch_id'],
            'signature' => (string) $payload['signature'],
            'outcome' => 'applying',
            'announced' => (string) ($state['announced'] ?? 'no'),
            'updated_at' => current_time('mysql', true),
        ];
        $this->persistPendingSwitchApplyState($order, $state);

        $target_product_id = absint($payload['target_product_id']);
        $target_variation_id = absint($payload['target_variation_id']);
        $target_item_id = $target_variation_id ?: $target_product_id;
        $quantity = absint($payload['quantity']);
        $old_product_id = get_post_meta($subscription_id, '_variation_id', true)
            ?: get_post_meta($subscription_id, '_product_id', true);

        $proration = [
            'success' => true,
            'subscription_id' => $subscription_id,
            'current_product_id' => absint($old_product_id),
            'new_product_id' => $target_item_id,
            'switch_type' => sanitize_key((string) $payload['switch_type']),
            'proration_type' => 'apply_at_renewal',
            'currency' => (string) $payload['currency'],
            'new_plan' => [
                // Never consult the mutable catalog here. This is the exact
                // per-unit amount authenticated and charged by the order.
                'price' => (float) $payload['new_price'],
                'billing_period' => sanitize_key((string) $payload['new_billing_period']),
                'billing_interval' => absint($payload['new_billing_interval']),
            ],
        ];

        $result = PlanManager::updateSubscriptionProduct(
            $subscription_id,
            $target_item_id,
            $proration,
            $quantity
        );
        if (is_wp_error($result)) {
            return new \WP_Error(
                $result->get_error_code(),
                $result->get_error_message(),
                ['retryable' => false]
            );
        }

        if (!$this->pendingSwitchTargetMatchesSubscription($subscription_id, $payload)) {
            return new \WP_Error(
                'pending_switch_target_write_incomplete',
                __('The pending plan switch did not reach its exact authenticated target state.', 'arraysubs'),
                ['retryable' => false]
            );
        }

        delete_post_meta($subscription_id, '_different_renewal_price');
        delete_post_meta($subscription_id, '_different_renewal_price_after');

        $state['outcome'] = 'applied';
        $state['updated_at'] = current_time('mysql', true);
        $this->persistPendingSwitchApplyState($order, $state);

        if (!arraysubs_clear_pending_switch_if_matches($subscription_id, $payload, 'applied')) {
            $fresh_pending = arraysubs_get_pending_switch($subscription_id);
            if (
                is_array($fresh_pending)
                && arraysubs_pending_switch_snapshots_match($payload, $fresh_pending)
            ) {
                return new \WP_Error(
                    'pending_switch_cleanup_failed',
                    __('The applied pending plan switch could not be cleared and will retry.', 'arraysubs'),
                    ['retryable' => true]
                );
            }
        }

        $this->announcePendingSwitchApplication($subscription_id, $payload, $order, $state);
        return true;
    }

    /**
     * Authenticate the exact renewal-order terms for a deferred switch.
     *
     * @param int       $subscription_id Subscription ID.
     * @param array     $payload         Signed pending-switch snapshot.
     * @param \WC_Order $order           Paid renewal order.
     * @return true|\WP_Error
     */
    private function validatePendingSwitchOrder(
        int $subscription_id,
        array $payload,
        \WC_Order $order
    ) {
        $snapshot_validation = arraysubs_validate_pending_switch_snapshot(
            $subscription_id,
            $payload
        );
        if (is_wp_error($snapshot_validation)) {
            return $snapshot_validation;
        }

        $order_payload = $order->get_meta('_pending_switch_payload', true);
        if (
            !is_array($order_payload)
            || !arraysubs_pending_switch_snapshots_match($payload, $order_payload)
            || !hash_equals(
                (string) $payload['pending_switch_id'],
                (string) $order->get_meta('_arraysubs_pending_switch_id', true)
            )
            || !hash_equals(
                (string) $payload['signature'],
                (string) $order->get_meta('_arraysubs_pending_switch_signature', true)
            )
            || 'yes' !== $order->get_meta('_is_renewal_order', true)
            || absint($order->get_meta('_subscription_id', true)) !== $subscription_id
            || !hash_equals((string) $payload['currency'], strtoupper($order->get_currency()))
            || !hash_equals(
                (string) $payload['effective_renewal_date'],
                (string) $order->get_meta('_renewal_scheduled_date', true)
            )
            || !arraysubs_subscription_matches_order_customer($order, $subscription_id)
            || !$order->is_paid()
        ) {
            return new \WP_Error(
                'pending_switch_order_contract_invalid',
                __('The paid renewal order does not match its authenticated pending-switch contract.', 'arraysubs'),
                ['retryable' => false]
            );
        }

        $decimals = absint($payload['price_decimals']);
        $expected_line_total = arraysubs_normalize_pending_switch_amount(
            (float) $payload['new_price'] * absint($payload['quantity']),
            $decimals
        );
        $target_lines = [];

        foreach ($order->get_items('line_item') as $item) {
            $role = sanitize_key((string) $item->get_meta('_arraysubs_pending_switch_role', true));
            $item_subscription_id = absint($item->get_meta('_subscription_id', true));

            if ($role !== 'target_plan') {
                if ($role !== '' || $item_subscription_id === $subscription_id) {
                    return new \WP_Error(
                        'pending_switch_order_line_ambiguous',
                        __('The paid renewal order contains an unexpected subscription product line.', 'arraysubs'),
                        ['retryable' => false]
                    );
                }
                continue;
            }

            $target_lines[] = $item;
        }

        if (count($target_lines) !== 1 || $expected_line_total === null) {
            return new \WP_Error(
                'pending_switch_order_line_missing',
                __('The authenticated target-plan line is missing or duplicated.', 'arraysubs'),
                ['retryable' => false]
            );
        }

        $target_line = reset($target_lines);
        $line_subtotal = arraysubs_normalize_pending_switch_amount($target_line->get_subtotal(), $decimals);
        $line_total = arraysubs_normalize_pending_switch_amount($target_line->get_total(), $decimals);

        if (
            !hash_equals(
                (string) $payload['pending_switch_id'],
                (string) $target_line->get_meta('_arraysubs_pending_switch_id', true)
            )
            || !hash_equals(
                (string) $payload['signature'],
                (string) $target_line->get_meta('_arraysubs_pending_switch_signature', true)
            )
            || absint($target_line->get_meta('_subscription_id', true)) !== $subscription_id
            || absint($target_line->get_product_id()) !== absint($payload['target_product_id'])
            || absint($target_line->get_variation_id()) !== absint($payload['target_variation_id'])
            || absint($target_line->get_quantity()) !== absint($payload['quantity'])
            || $line_subtotal === null
            || $line_total === null
            || !hash_equals($expected_line_total, $line_subtotal)
            || !hash_equals($expected_line_total, $line_total)
        ) {
            return new \WP_Error(
                'pending_switch_order_line_invalid',
                __('The paid renewal order target-plan line was changed after it was created.', 'arraysubs'),
                ['retryable' => false]
            );
        }

        $switch_fees = [];
        foreach ($order->get_items('fee') as $fee_item) {
            $role = sanitize_key((string) $fee_item->get_meta('_arraysubs_pending_switch_role', true));
            if ($role === 'switch_fee') {
                $switch_fees[] = $fee_item;
            } elseif ($role !== '') {
                return new \WP_Error(
                    'pending_switch_order_fee_ambiguous',
                    __('The paid renewal order contains an unexpected pending-switch fee line.', 'arraysubs'),
                    ['retryable' => false]
                );
            }
        }

        $expects_fee = (float) $payload['switch_fee'] > 0;
        if (count($switch_fees) !== ($expects_fee ? 1 : 0)) {
            return new \WP_Error(
                'pending_switch_order_fee_missing',
                __('The authenticated plan-switch fee is missing or duplicated.', 'arraysubs'),
                ['retryable' => false]
            );
        }

        if ($expects_fee) {
            $switch_fee = reset($switch_fees);
            $fee_amount = arraysubs_normalize_pending_switch_amount($switch_fee->get_amount(), $decimals);
            $fee_total = arraysubs_normalize_pending_switch_amount($switch_fee->get_total(), $decimals);

            if (
                !hash_equals(
                    (string) $payload['pending_switch_id'],
                    (string) $switch_fee->get_meta('_arraysubs_pending_switch_id', true)
                )
                || !hash_equals(
                    (string) $payload['signature'],
                    (string) $switch_fee->get_meta('_arraysubs_pending_switch_signature', true)
                )
                || absint($switch_fee->get_meta('_subscription_id', true)) !== $subscription_id
                || $fee_amount === null
                || $fee_total === null
                || !hash_equals((string) $payload['switch_fee'], $fee_amount)
                || !hash_equals((string) $payload['switch_fee'], $fee_total)
            ) {
                return new \WP_Error(
                    'pending_switch_order_fee_invalid',
                    __('The paid renewal order plan-switch fee was changed after it was created.', 'arraysubs'),
                    ['retryable' => false]
                );
            }
        }

        return true;
    }

    /**
     * Check the exact critical subscription state promised by the snapshot.
     *
     * @param int   $subscription_id Subscription ID.
     * @param array $payload         Signed pending-switch snapshot.
     * @return bool
     */
    private function pendingSwitchTargetMatchesSubscription(
        int $subscription_id,
        array $payload
    ): bool {
        $current_price = arraysubs_normalize_pending_switch_amount(
            get_post_meta($subscription_id, '_recurring_amount', true),
            absint($payload['price_decimals'])
        );

        return absint(get_post_meta($subscription_id, '_product_id', true)) === absint($payload['target_product_id'])
            && absint(get_post_meta($subscription_id, '_variation_id', true)) === absint($payload['target_variation_id'])
            && max(1, absint(get_post_meta($subscription_id, '_quantity', true))) === absint($payload['quantity'])
            && $current_price !== null
            && hash_equals((string) $payload['new_price'], $current_price)
            && hash_equals(
                (string) $payload['new_billing_period'],
                sanitize_key((string) get_post_meta($subscription_id, '_billing_period', true))
            )
            && absint(get_post_meta($subscription_id, '_billing_interval', true)) === absint($payload['new_billing_interval']);
    }

    /**
     * Persist and verify the order-local deferred-application checkpoint.
     *
     * @param \WC_Order $order Paid renewal order.
     * @param array     $state Application state.
     * @return void
     * @throws \RuntimeException When the checkpoint cannot be verified.
     */
    private function persistPendingSwitchApplyState(\WC_Order $order, array $state): void
    {
        $order->update_meta_data('_arraysubs_pending_switch_apply_state', $state);
        $order->save();
        $order->read_meta_data(true);

        $stored = $order->get_meta('_arraysubs_pending_switch_apply_state', true);
        if (
            !is_array($stored)
            || !hash_equals((string) $state['pending_switch_id'], (string) ($stored['pending_switch_id'] ?? ''))
            || !hash_equals((string) $state['signature'], (string) ($stored['signature'] ?? ''))
            || !hash_equals((string) $state['outcome'], (string) ($stored['outcome'] ?? ''))
        ) {
            throw new \RuntimeException('Could not verify the pending-switch application checkpoint.');
        }
    }

    /**
     * Emit pending-switch completion side effects once per normal replay.
     *
     * @param int       $subscription_id Subscription ID.
     * @param array     $payload         Signed pending-switch snapshot.
     * @param \WC_Order $order           Paid renewal order.
     * @param array     $state           Current application state.
     * @return void
     */
    private function announcePendingSwitchApplication(
        int $subscription_id,
        array $payload,
        \WC_Order $order,
        array $state
    ): void {
        if (($state['announced'] ?? 'no') === 'yes') {
            return;
        }

        if (function_exists('arraysubs_add_subscription_note')) {
            $target_product_id = absint($payload['target_variation_id'])
                ?: absint($payload['target_product_id']);
            $product = wc_get_product($target_product_id);
            arraysubs_add_subscription_note(
                $subscription_id,
                sprintf(
                    /* translators: 1: new product name, 2: order ID */
                    __('Plan switch applied at renewal: now on %1$s. Renewal order #%2$d settled the recurring charge and switch fee.', 'arraysubs'),
                    $product ? arraysubs_get_subscription_product_name($product) : '#' . $target_product_id,
                    $order->get_id()
                ),
                'customer',
                0,
                [],
                'subscription',
                'pending_switch_applied_at_renewal'
            );
        }

        do_action(
            'arraysubs_pending_switch_applied',
            $subscription_id,
            $payload,
            $order->get_id()
        );

        $state['announced'] = 'yes';
        $state['updated_at'] = current_time('mysql', true);
        $this->persistPendingSwitchApplyState($order, $state);
    }

    /**
     * Record a fail-closed paid-renewal error and queue only retryable cases.
     *
     * @param int       $subscription_id Subscription ID.
     * @param \WC_Order $order           Paid renewal order.
     * @param \WP_Error $error           Processing error.
     * @return void
     */
    private function handleRenewalProcessingError(
        int $subscription_id,
        \WC_Order $order,
        \WP_Error $error
    ): void {
        $fingerprint = hash(
            'sha256',
            $error->get_error_code() . '|' . $error->get_error_message()
        );

        if (!hash_equals(
            $fingerprint,
            (string) $order->get_meta('_arraysubs_renewal_processing_error_hash', true)
        )) {
            $order->add_order_note(sprintf(
                /* translators: 1: subscription ID, 2: error message. */
                __('Paid renewal processing for subscription #%1$d stopped safely: %2$s', 'arraysubs'),
                $subscription_id,
                $error->get_error_message()
            ));
            $order->update_meta_data('_arraysubs_renewal_processing_error_hash', $fingerprint);
            $order->save();
        }

        $error_data = $error->get_error_data();
        if (is_array($error_data) && !empty($error_data['retryable'])) {
            $this->scheduleOrderPaidReplay($order->get_id());
        }
    }

    /**
     * Handle order failure
     *
     * @param int       $order_id Order ID
     * @param \WC_Order $order Order object
     */
    private function handleOrderFailure(int $order_id, $order): void
    {
        if (
            $order instanceof \WC_Order
            && in_array((string) $order->get_meta('_arraysubs_order_type', true), ['plan_switch', 'plan_switch_checkout'], true)
        ) {
            return;
        }

        // Renewal failures stay active during the configured grace window.
        // RenewalProcessor records the failure; the overdue checker owns the
        // later active -> on-hold transition.
        if ($order instanceof \WC_Order && 'yes' === $order->get_meta('_is_renewal_order', true)) {
            if ($order->has_status('cancelled')) {
                $this->clearPendingRenewalOrderReference($order_id, $order);
            }

            return;
        }

        $subscription_ids = function_exists('arraysubs_get_subscription_ids_for_order')
            ? arraysubs_get_subscription_ids_for_order($order)
            : get_post_meta($order_id, '_subscription_ids', true);

        if (empty($subscription_ids) || !is_array($subscription_ids)) {
            return;
        }

        $subscription_ids = array_values(array_unique(array_filter(array_map('absint', $subscription_ids))));

        foreach ($subscription_ids as $subscription_id) {
            $current_status = get_post_status($subscription_id);

            // Trial subscriptions can still have an initial payment, such as a signup fee.
            if (in_array($current_status, ['arraysubs-pending', 'arraysubs-active', 'arraysubs-trial'], true)) {
                update_post_meta($subscription_id, '_arraysubs_status_change_context', 'payment_failure');

                wp_update_post([
                    'ID'          => $subscription_id,
                    'post_status' => 'arraysubs-on-hold',
                ]);

                delete_post_meta($subscription_id, '_arraysubs_status_change_context');
            }
        }
    }

    /**
     * Clear stale pending-renewal pointers when an unpaid renewal invoice is cancelled.
     *
     * Failed renewal orders stay linked for retry and recovery screens. A cancelled
     * renewal invoice is different: it is no longer payable, so the subscription
     * should not keep pointing at it as the pending invoice.
     *
     * @param int       $order_id Order ID.
     * @param \WC_Order $order    Order object.
     * @return void
     */
    private function clearPendingRenewalOrderReference(int $order_id, \WC_Order $order): void
    {
        $subscription_ids = function_exists('arraysubs_get_subscription_ids_for_order')
            ? arraysubs_get_subscription_ids_for_order($order)
            : [];

        $order_subscription_id = (int) $order->get_meta('_subscription_id', true);
        if ($order_subscription_id > 0) {
            $subscription_ids[] = $order_subscription_id;
        }

        $subscription_ids = array_values(array_unique(array_filter(array_map('absint', $subscription_ids))));

        foreach ($subscription_ids as $subscription_id) {
            $pending_order_id = (int) get_post_meta($subscription_id, '_pending_renewal_order_id', true);

            if ($pending_order_id === $order_id) {
                delete_post_meta($subscription_id, '_pending_renewal_order_id');
            }
        }
    }

    /**
     * Find subscriptions linked to order items
     *
     * @param \WC_Order $order Order object
     * @return array Subscription IDs
     */
    private function findSubscriptionsInOrder($order): array
    {
        $subscription_ids = [];

        foreach ($order->get_items() as $item) {
            $sub_id = $item->get_meta('_subscription_id');
            if ($sub_id) {
                $subscription_ids[] = (int) $sub_id;
            }
        }

        return $subscription_ids;
    }

    /**
     * Calculate and set next payment date
     *
    * @param int    $subscription_id Subscription ID.
    * @param string $base_date       Base UTC datetime. Defaults to last payment/current time.
     */
    private function calculateAndSetNextPaymentDate(int $subscription_id, string $base_date = ''): void
    {
        $billing_interval = (int) get_post_meta($subscription_id, '_billing_interval', true) ?: 1;
        $billing_period = get_post_meta($subscription_id, '_billing_period', true) ?: 'month';

        // Lifetime subscriptions do not have recurring payments
        if ($billing_period === 'lifetime') {
            update_post_meta($subscription_id, '_next_payment_date', '');
            return;
        }

        $base_date = !empty($base_date)
            ? $base_date
            : (get_post_meta($subscription_id, '_last_payment_date', true) ?: current_time('mysql', true));

        // Check subscription length
        $subscription_length = (int) get_post_meta($subscription_id, '_subscription_length', true);
        $completed_payments = (int) get_post_meta($subscription_id, '_completed_payments', true);

        // If subscription has a length and we've reached it, set end date instead
        if ($subscription_length > 0 && $completed_payments >= $subscription_length) {
            update_post_meta($subscription_id, '_end_date', current_time('mysql', true));
            update_post_meta($subscription_id, '_next_payment_date', '');

            // Expire the subscription
            wp_update_post([
                'ID'          => $subscription_id,
                'post_status' => 'arraysubs-expired',
            ]);

            return;
        }

        $sync_enabled = 'yes' === get_post_meta($subscription_id, '_renewal_sync_enabled', true);
        $provider_owns_clock = class_exists(BillingClockOwnership::class)
            && BillingClockOwnership::forSubscription($subscription_id);

        // A provider that owns the billing clock has already decided when the
        // next charge falls, and its own webhook path aligns the local date and
        // the renewal actions to that decision. Computing a second date here
        // and writing it over the provider's is how a subscription ends up
        // showing one date while being billed on another.
        //
        // Renewal Sync is the one case where ArraySubs genuinely wants to move
        // that date — onto the cohort's shared billing day. That is a real
        // billing-date change and goes through the provider or not at all.
        if ($provider_owns_clock && ! $sync_enabled) {
            $this->adoptProviderNextPaymentDate($subscription_id);
            return;
        }

        if ($sync_enabled && function_exists('arraysubs_calculate_renewal_sync_cycle_dates')) {
            $synced_dates = arraysubs_calculate_renewal_sync_cycle_dates($base_date, $billing_interval, $billing_period);

            if (!empty($synced_dates['next_payment_date'])) {
                $this->persistNextPaymentDate(
                    $subscription_id,
                    $this->advanceSyncedBoundaryPastDue(
                        $subscription_id,
                        (string) $synced_dates['next_payment_date'],
                        $billing_interval,
                        $billing_period
                    ),
                    'renewal_sync_cohort_anchor'
                );
                return;
            }
        }

        $next_payment_date = arraysubs_calculate_next_payment_date($base_date, $billing_interval, $billing_period);

        $this->persistNextPaymentDate($subscription_id, $next_payment_date, 'billing_cycle_advance');
    }

    /**
     * Persist a locally derived next payment date, propagating it first when the
     * payment provider owns the billing clock.
     *
     * When the provider will not move its date the local value is left as the
     * provider reports it and the divergence is recorded on the subscription.
     * The alternative — writing the local date anyway — produces a subscription
     * that silently disagrees with the account that is actually charging.
     *
     * @param int    $subscription_id Subscription ID.
     * @param string $date_gmt        Locally derived UTC MySQL date.
     * @param string $reason          Why the date is changing.
     * @return void
     */
    private function persistNextPaymentDate(int $subscription_id, string $date_gmt, string $reason): void
    {
        if (! class_exists(RemoteBillingDateCoordinator::class)) {
            update_post_meta($subscription_id, '_next_payment_date', $date_gmt);
            return;
        }

        $propagated = RemoteBillingDateCoordinator::propagate(
            $subscription_id,
            $date_gmt,
            ['reason' => $reason, 'source' => 'subscription_lifecycle']
        );

        if (is_wp_error($propagated)) {
            if (function_exists('arraysubs_add_subscription_note')) {
                arraysubs_add_subscription_note(
                    $subscription_id,
                    sprintf(
                        /* translators: %s: reason reported by the payment provider */
                        __('The next payment date was left as the payment provider holds it: %s', 'arraysubs'),
                        $propagated->get_error_message()
                    ),
                    'private',
                    0,
                    [],
                    'subscription'
                );
            }

            $this->adoptProviderNextPaymentDate($subscription_id);
            return;
        }

        update_post_meta($subscription_id, '_next_payment_date', $date_gmt);
    }

    /**
     * Align the local next payment date with the one the provider holds.
     *
     * Cheap by design: a provider that owns the clock normally writes the date
     * itself through its webhook path, so an existing future date is already
     * the provider's answer and needs no API call. Only a missing or stale date
     * is worth asking about, and a provider that cannot be reached leaves the
     * stored value alone rather than having a guess written over it.
     *
     * @param int $subscription_id Subscription ID.
     * @return void
     */
    private function adoptProviderNextPaymentDate(int $subscription_id): void
    {
        $stored = (string) get_post_meta($subscription_id, '_next_payment_date', true);

        if ('' !== $stored) {
            $stored_ts = strtotime($stored . ' UTC');

            if (false !== $stored_ts && $stored_ts > time()) {
                return;
            }
        }

        if (! class_exists(RemoteBillingDateCoordinator::class)) {
            return;
        }

        $provider_date = RemoteBillingDateCoordinator::providerBillingDate($subscription_id);

        if ('' === $provider_date || $provider_date === $stored) {
            return;
        }

        RemoteBillingDateCoordinator::commitLocal($subscription_id, $provider_date);
    }

    /**
     * Roll a synced billing boundary forward until it lands in the future.
     *
     * A boundary can be derived in the past whenever a renewal took longer to
     * resolve than the billing cycle itself — a SEPA Direct Debit that settles
     * over a fortnight on a weekly plan, for instance. The date is correct
     * arithmetic (it is the boundary that renewal consumed) but useless as a
     * schedule: nothing queues a job for a moment that has already passed, so
     * the subscription would stop billing entirely and silently.
     *
     * Advancing to the next real boundary keeps the subscriber on their cohort's
     * billing day and restarts the chain. The skipped cycles are recorded on
     * the subscription rather than swallowed, because they were periods of
     * service the customer received without being invoiced.
     *
     * @param int    $subscription_id Subscription ID.
     * @param string $boundary        Computed boundary, UTC MySQL datetime.
     * @param int    $interval        Billing interval.
     * @param string $period          Billing period.
     * @return string UTC MySQL datetime in the future where possible.
     */
    private function advanceSyncedBoundaryPastDue(int $subscription_id, string $boundary, int $interval, string $period): string
    {
        if (
            !function_exists('arraysubs_increment_renewal_sync_boundary')
            || !function_exists('arraysubs_renewal_sync_to_utc_mysql')
        ) {
            return $boundary;
        }

        $timestamp = strtotime($boundary . ' UTC');

        if (false === $timestamp || $timestamp > time()) {
            return $boundary;
        }

        $site_timezone = function_exists('wp_timezone') ? wp_timezone() : new \DateTimeZone('UTC');

        try {
            $cursor = (new \DateTimeImmutable($boundary, new \DateTimeZone('UTC')))->setTimezone($site_timezone);
        } catch (\Exception $e) {
            return $boundary;
        }

        $interval = max(1, $interval);
        $skipped  = 0;

        // Ceiling guards against a boundary far enough in the past (a restored
        // backup, an import) that walking it forward one cycle at a time would
        // run long. 600 covers a decade of weekly billing.
        $max_advances = 600;

        while ($skipped < $max_advances) {
            $next = arraysubs_increment_renewal_sync_boundary($cursor, $interval, $period);

            if ($next->getTimestamp() <= $cursor->getTimestamp()) {
                // Refuses to move: fall back rather than spin.
                return $boundary;
            }

            $cursor = $next;
            ++$skipped;

            if ($cursor->getTimestamp() > time()) {
                break;
            }
        }

        $advanced = arraysubs_renewal_sync_to_utc_mysql($cursor);

        if ($skipped > 0 && function_exists('arraysubs_add_subscription_note')) {
            arraysubs_add_subscription_note(
                $subscription_id,
                sprintf(
                    /* translators: 1: number of billing cycles skipped, 2: new next payment date */
                    _n(
                        'The renewal took longer to settle than one billing cycle, so %1$d synced billing date passed unbilled. The schedule was moved forward to the next boundary, %2$s, to keep this subscription on its shared billing day.',
                        'The renewal took longer to settle than one billing cycle, so %1$d synced billing dates passed unbilled. The schedule was moved forward to the next boundary, %2$s, to keep this subscription on its shared billing day.',
                        $skipped,
                        'arraysubs'
                    ),
                    $skipped,
                    $advanced
                ),
                'private',
                0,
                [],
                'subscription'
            );
        }

        return $advanced;
    }

    /**
     * Get the schedule base date for a paid renewal.
     *
     * @param int       $subscription_id Subscription ID.
     * @param \WC_Order $order           Renewal order.
     * @return string UTC MySQL datetime.
     */
    private function getRenewalScheduleBaseDate(int $subscription_id, $order): string
    {
        $synced_base_date = $this->getSyncedFirstRenewalBaseDate($subscription_id, $order);

        if (!empty($synced_base_date)) {
            return $synced_base_date;
        }

        if ($order instanceof \WC_Order) {
            $scheduled = $order->get_meta('_renewal_scheduled_date', true);

            if (!empty($scheduled)) {
                return (string) $scheduled;
            }
        }

        $next_payment = get_post_meta($subscription_id, '_next_payment_date', true);

        if (!empty($next_payment)) {
            return (string) $next_payment;
        }

        return current_time('mysql', true);
    }

    /**
     * Get the boundary a paid synced renewal consumed, as the schedule base date.
     *
     * This keeps Renewal Sync subscriptions anchored to their billing-cycle
     * boundary even when QA or an operator time-travels _next_payment_date.
     * The first synced renewal (cycle 2) consumes the stored first full
     * renewal boundary; every later renewal consumes the boundary that many
     * billing intervals after it. Deriving the base from the stored anchor
     * instead of _renewal_scheduled_date prevents a time-traveled second
     * renewal from resetting _next_payment_date to an already-consumed
     * boundary.
     *
     * @param int $subscription_id Subscription ID.
     * @return string UTC MySQL datetime or empty string.
     */
    private function getSyncedFirstRenewalBaseDate(int $subscription_id, $order = null): string
    {
        if ('yes' !== get_post_meta($subscription_id, '_renewal_sync_enabled', true)) {
            return '';
        }

        $first_full_renewal = (string) get_post_meta($subscription_id, '_renewal_sync_first_full_renewal_date', true);

        if (empty($first_full_renewal)) {
            return '';
        }

        $renewal_cycle_number = 0;

        if ($order instanceof \WC_Order) {
            $renewal_cycle_number = (int) $order->get_meta('_renewal_cycle_number', true);
        }

        if ($renewal_cycle_number <= 0) {
            // _completed_payments has already been incremented for this paid
            // renewal, so it matches the renewal cycle number at this point.
            $renewal_cycle_number = (int) get_post_meta($subscription_id, '_completed_payments', true);
        }

        // Cycle 1 is the initial order; the first renewal is cycle 2 and
        // consumes the stored first full renewal boundary directly.
        $boundaries_to_advance = max(0, $renewal_cycle_number - 2);

        if (0 === $boundaries_to_advance) {
            return $first_full_renewal;
        }

        if (!function_exists('arraysubs_increment_renewal_sync_boundary') || !function_exists('arraysubs_renewal_sync_to_utc_mysql')) {
            return '';
        }

        $interval = max(1, (int) get_post_meta($subscription_id, '_billing_interval', true));
        $period   = (string) get_post_meta($subscription_id, '_billing_period', true) ?: 'month';

        $site_timezone = function_exists('wp_timezone') ? wp_timezone() : new \DateTimeZone('UTC');

        try {
            $boundary = (new \DateTimeImmutable($first_full_renewal, new \DateTimeZone('UTC')))
                ->setTimezone($site_timezone);
        } catch (\Exception $e) {
            return '';
        }

        for ($i = 0; $i < $boundaries_to_advance; $i++) {
            $boundary = arraysubs_increment_renewal_sync_boundary($boundary, $interval, $period);
        }

        return arraysubs_renewal_sync_to_utc_mysql($boundary);
    }

    /**
     * Schedule subscription renewal
     *
     * Uses RenewalScheduler (which uses the centralized ActionScheduler)
     * to ensure consistent scheduling across the entire codebase.
     *
     * @param int $subscription_id Subscription ID
     */
    private function scheduleSubscriptionRenewal(int $subscription_id): void
    {
        $next_payment_date = get_post_meta($subscription_id, '_next_payment_date', true);

        if (empty($next_payment_date)) {
            return;
        }

        $timestamp = strtotime($next_payment_date);

        if ($timestamp <= time()) {
            return;
        }

        // Use RenewalScheduler which uses the centralized ActionScheduler
        RenewalScheduler::schedule($subscription_id, $timestamp);
    }

    /**
     * Unschedule subscription renewal
     *
     * Uses RenewalScheduler (which uses the centralized ActionScheduler)
     * to ensure consistent unscheduling across the entire codebase.
     *
     * @param int $subscription_id Subscription ID
     */
    private function unscheduleSubscriptionRenewal(int $subscription_id): void
    {
        // Use RenewalScheduler which uses the centralized ActionScheduler
        RenewalScheduler::unschedule($subscription_id);
    }

    /**
     * Check and apply different renewal price
     *
     * @param int $subscription_id Subscription ID
     */
    private function checkDifferentRenewalPrice(int $subscription_id): void
    {
        if (!\ArraySubs\Features\MainAdmin\REST\LicenseController::status()) {
            return;
        }

        $enable_different = get_post_meta($subscription_id, '_enable_different_renewal_price', true);

        // Check both 'yes' string and boolean true
        if ($enable_different !== 'yes' && $enable_different !== true && $enable_different !== '1') {
            return;
        }

        $different_price = (float) get_post_meta($subscription_id, '_different_renewal_price', true);
        $after_payments = (int) get_post_meta($subscription_id, '_different_renewal_price_after', true);
        $completed_payments = (int) get_post_meta($subscription_id, '_completed_payments', true);

        // Default after_payments to 1 if not set
        if ($after_payments <= 0) {
            $after_payments = 1;
        }

        if ($completed_payments >= $after_payments && $different_price > 0) {
            // Update recurring amount to different renewal price
            $current_recurring = (float) get_post_meta($subscription_id, '_recurring_amount', true);

            if ($current_recurring === $different_price) {
                return;
            }

            // When the provider owns the billing clock it charges its own
            // recorded amount, so changing only the local one produces a
            // renewal order the provider's charge can never match — and the
            // amount check then deadlocks that renewal permanently. The local
            // change waits until the provider has accepted the new amount.
            if (! $this->propagateRenewalAmountChange($subscription_id, $different_price)) {
                return;
            }

            update_post_meta($subscription_id, '_recurring_amount', $different_price);
        }
    }

    /**
     * Ask the payment provider to charge a new recurring amount from now on.
     *
     * @param int   $subscription_id Subscription ID.
     * @param float $new_amount      New recurring amount.
     * @return bool Whether the local amount may now be changed.
     */
    private function propagateRenewalAmountChange(int $subscription_id, float $new_amount): bool
    {
        if (! class_exists(BillingClockOwnership::class)) {
            return true;
        }

        $gateway = GatewayResolver::resolveForSubscription($subscription_id);

        if (! BillingClockOwnership::forGateway($gateway, $subscription_id)) {
            // ArraySubs owns the schedule and builds the renewal order itself,
            // so the local amount is the whole truth.
            return true;
        }

        if (! $gateway || ! method_exists($gateway, 'updateNextRenewalAmount')) {
            $this->noteRenewalAmountChangeRefused(
                $subscription_id,
                __('the payment gateway cannot change a recurring amount', 'arraysubs')
            );

            return false;
        }

        $result = $gateway->updateNextRenewalAmount($subscription_id, $new_amount, [
            'reason' => 'different_renewal_price',
        ]);

        if (! is_array($result) || empty($result['success'])) {
            $this->noteRenewalAmountChangeRefused(
                $subscription_id,
                is_array($result) && ! empty($result['message'])
                    ? (string) $result['message']
                    : __('the payment provider did not accept the new amount', 'arraysubs')
            );

            return false;
        }

        return true;
    }

    /**
     * Record that a scheduled renewal-price change could not be applied.
     *
     * @param int    $subscription_id Subscription ID.
     * @param string $reason          Why it was refused.
     * @return void
     */
    private function noteRenewalAmountChangeRefused(int $subscription_id, string $reason): void
    {
        if (! function_exists('arraysubs_add_subscription_note')) {
            return;
        }

        arraysubs_add_subscription_note(
            $subscription_id,
            sprintf(
                /* translators: %s: reason the change was refused */
                __('The scheduled change to a different renewal price was not applied because %s. The subscription keeps its current price and the change will be attempted again after the next payment.', 'arraysubs'),
                $reason
            ),
            'private',
            0,
            [],
            'subscription'
        );
    }

    /**
     * Get payment token metadata from an order.
     *
     * @param \WC_Order $order Order object.
     * @return array<string, int|string> Token metadata, or an empty array.
     */
    private function getPaymentTokenMeta($order): array
    {
        $tokens = $order->get_payment_tokens();

        if (empty($tokens)) {
            return [];
        }

        $token_id = reset($tokens);
        $token = \WC_Payment_Tokens::get($token_id);

        if (!$token) {
            return [];
        }

        return [
            '_payment_token_id'    => $token->get_id(),
            '_payment_method_token' => $token->get_token(),
        ];
    }

    /**
     * Announce a failed local context capture so Pro can schedule a strictly
     * metadata-only retry. The error object remains in-process; scheduled args
     * must contain identifiers only.
     *
     * @param int       $subscription_id Subscription post ID.
     * @param int       $order_id        Exact locally linked order ID.
     * @param \WP_Error $error           Safe persistence error.
     * @return void
     */
    private function announceGatewayContextPersistFailure(int $subscription_id, int $order_id, \WP_Error $error): void
    {
        /**
         * Fires when paid-order gateway context could not be persisted locally.
         *
         * Listeners may schedule a metadata-only retry. They must never retry
         * payment, replay a webhook side effect, or serialize the WP_Error.
         *
         * @param int       $subscription_id Subscription post ID.
         * @param int       $order_id        Exact locally linked order ID.
         * @param \WP_Error $error           In-process persistence error.
         */
        do_action('arraysubs_gateway_context_persist_failed', $subscription_id, $order_id, $error);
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
            // Logging must never interrupt subscription lifecycle processing.
        }
    }
}
