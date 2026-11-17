<?php

/**
 * Subscription Checkout Hooks
 *
 * @package ArraySubs\Features\SubscriptionCheckout\Services
 */

namespace ArraySubs\Features\SubscriptionCheckout\Services;

defined('ABSPATH') || exit;

use ArraySubs\Supports\ActionScheduler;
use ArraySubs\Supports\Config;
use ArraySubs\Features\SubscriptionCheckout\Services\Traits\CartValidationTrait;
use ArraySubs\Features\SubscriptionCheckout\Services\Traits\CheckoutDisplayTrait;
use ArraySubs\Features\SubscriptionCheckout\Services\Traits\CheckoutHelpersTrait;
use ArraySubs\Features\SubscriptionCheckout\Services\Traits\CheckoutMigrationTrait;
use ArraySubs\Features\SubscriptionCheckout\Services\Traits\OneClickCheckoutTrait;
use ArraySubs\Features\SubscriptionCheckout\Services\Traits\OneClickCartTrait;
use ArraySubs\Features\SubscriptionCheckout\Services\Traits\SubscriptionCreationTrait;
use ArraySubs\Features\SubscriptionCheckout\Services\Traits\TrialCheckoutTrait;

/**
 * Main checkout integration hooks
 */
class Hooks
{
    use CartValidationTrait;
    use CheckoutDisplayTrait;
    use CheckoutHelpersTrait;
    use CheckoutMigrationTrait;
    use OneClickCheckoutTrait;
    use OneClickCartTrait;
    use SubscriptionCreationTrait;
    use TrialCheckoutTrait;

    /**
     * Enable auto-loading
     *
     * @var bool
     */
    public static $loadable = true;

    /**
     * Constructor
     */
    public function __construct()
    {
        // Verify helper functions are available
        if (!function_exists('arraysubs_is_subscription_product')) {
            return;
        }
        if (!function_exists('arraysubs_create_subscription')) {
            return;
        }

        // Cart validation - enforce multiple subscription settings
        add_filter('woocommerce_add_to_cart_quantity', [$this, 'limitAddToCartSubscriptionQuantity'], 10, 2);
        add_filter('woocommerce_add_to_cart_validation', [$this, 'validateAddToCart'], 10, 5);
        add_filter('woocommerce_update_cart_validation', [$this, 'validateCartQuantityUpdate'], 10, 4);
        add_action('internal_woocommerce_cart_item_updated_from_user_request', [$this, 'enforceStoreApiSingleProductQuantity'], 10, 4);
        add_action('woocommerce_add_to_cart', [$this, 'enforceSingleProductQuantityOnAdd'], 30, 6);

        // One-click checkout behavior
        add_filter('woocommerce_add_to_cart_validation', [$this, 'prepareOneClickCartValidation'], 0, 4);
        add_filter('woocommerce_add_to_cart_validation', [$this, 'finishOneClickCartValidation'], PHP_INT_MAX);
        add_filter('woocommerce_add_cart_item_data', [$this, 'prepareOneClickCartItemData'], 0, 4);
        add_action('woocommerce_add_to_cart', [$this, 'recordOneClickCartAddition'], 0, 4);
        add_action('wp_loaded', [$this, 'restorePendingOneClickCart'], 30);
        add_action('shutdown', [$this, 'restorePendingOneClickCart'], 0);
        add_filter('rest_request_after_callbacks', [$this, 'finishOneClickCartRestRequest'], 10, 3);
        add_filter('woocommerce_add_to_cart_redirect', [$this, 'redirectOneClickPurchasesToCheckout'], 20, 1);
        add_filter('wc_add_to_cart_message_html', [$this, 'maybeSuppressOneClickAddToCartMessage'], 20, 3);
        add_action('template_redirect', [$this, 'maybeRedirectCartPageToCheckout'], 20);
        add_filter('woocommerce_product_supports', [$this, 'disableAjaxAddToCartForOneClick'], 10, 3);
        add_action('template_redirect', [$this, 'sendCheckoutNoCacheHeaders'], 1);
        add_action('wp_enqueue_scripts', [$this, 'enqueueCheckoutSessionGuard'], 20);
        add_action('wp_ajax_arraysubs_checkout_session_state', [$this, 'ajaxCheckoutSessionState']);
        add_action('wp_ajax_nopriv_arraysubs_checkout_session_state', [$this, 'ajaxCheckoutSessionState']);

        // Checkout display - add after order totals (inside order review table, works with AJAX)
        add_action('woocommerce_review_order_after_order_total', [$this, 'displayRecurringAuthorizationNotice']);

        // Checkout migration pricing and metadata.
        add_action('woocommerce_before_calculate_totals', [$this, 'applyCheckoutMigrationPricing'], 30);
        add_filter('arraysubs_subscription_cart_item_data', [$this, 'appendCheckoutMigrationCartItemData'], 10, 4);
        add_action('woocommerce_checkout_create_order_line_item', [$this, 'captureCheckoutCartItemSource'], 5, 4);
        add_action('woocommerce_checkout_create_order_fee_item', [$this, 'captureCheckoutFeeChargeSources'], 5, 4);
        add_action('woocommerce_checkout_create_order_shipping_item', [$this, 'captureCheckoutShippingChargeSources'], 5, 4);
        add_action('woocommerce_checkout_create_order_line_item', [$this, 'addCheckoutMigrationOrderItemMeta'], 10, 4);
        // A reused unpaid order is rebuilt from the current cart; drop its
        // migration markers once no line migrates any more.
        add_action('woocommerce_checkout_create_order', [$this, 'clearStaleCheckoutMigrationOrderMeta'], 5, 1);
        add_action('woocommerce_order_before_calculate_totals', [$this, 'clearStaleCheckoutMigrationMetaBeforeTotals'], 10, 2);
        add_action('woocommerce_after_checkout_validation', [$this, 'validateCheckoutCustomerRestrictions'], 20, 2);
        add_action('woocommerce_checkout_validate_order_before_payment', [$this, 'validateCheckoutCustomerRestrictionsStoreApi'], 20, 2);
        // Paying an existing order checks that order, never the cart: the
        // order-pay form here, the Store API pay-for-order route above.
        add_action('woocommerce_before_pay_action', [$this, 'validatePayForOrderCustomerRestrictions'], 10, 1);
        // The block checkout creates a guest's account before it validates the
        // order; check the guest first, as the classic checkout does.
        add_action('woocommerce_store_api_checkout_update_customer_from_request', [$this, 'validateGuestCheckoutCustomerRestrictionsStoreApi'], 20, 2);

        // A paid checkout migration switches the customer's existing
        // subscription. Plan-switch orders never fire arraysubs_order_paid, so
        // the migration listens to WooCommerce's paid signals (every gateway,
        // and a manual payment marked paid) and to the paid-order replay.
        add_action('woocommerce_payment_complete', [$this, 'onCheckoutMigrationOrderPaid'], 10, 1);
        add_action('woocommerce_order_status_processing', [$this, 'onCheckoutMigrationOrderPaid'], 10, 1);
        add_action('woocommerce_order_status_completed', [$this, 'onCheckoutMigrationOrderPaid'], 10, 1);
        add_action(ActionScheduler::HOOK_REPLAY_ORDER_PAID_PROCESSING, [$this, 'onCheckoutMigrationOrderPaid'], 20, 1);
        // Any other plan change retires the order that last switched the plan
        // at checkout, so a refusal note never names a stale order.
        add_action('arraysubs_plan_switch_completed', [$this, 'clearCheckoutMigrationMarkerAfterOtherSwitch'], 5, 1);

        // Create subscription on order - Classic Checkout
        add_action('woocommerce_checkout_order_processed', [$this, 'createSubscriptionsFromOrder'], 10, 3);

        // Create subscription on order - Block Checkout (Store API)
        // This hook fires for Block Checkout in WooCommerce 8.0+
        add_action('woocommerce_store_api_checkout_order_processed', [$this, 'createSubscriptionsFromOrderApi'], 10, 1);

        // Also hook into order creation directly as a fallback
        add_action('woocommerce_new_order', [$this, 'maybeCreateSubscriptionsFromNewOrder'], 20, 2);

        // Reusable entry point for integrations that build orders outside the
        // normal checkout flow (e.g. CartFlows one-click offers).
        add_action('arraysubs_create_subscriptions_for_order', [$this, 'createSubscriptionsForOrderRequest'], 10, 2);

        // Display subscription info in order details
        add_action('woocommerce_order_details_after_order_table', [$this, 'displayOrderSubscriptions'], 10, 1);

        // Create subscription customer accounts through WooCommerce in both checkouts.
        add_filter('woocommerce_checkout_registration_enabled', [$this, 'maybeEnableRegistrationForSubscriptionCheckout'], 10, 1);
        add_filter('woocommerce_checkout_registration_required', [$this, 'maybeRequireRegistration'], 10, 1);
        add_filter('pre_option_woocommerce_registration_generate_password', [$this, 'maybeGenerateCredentialsForSubscriptionCheckout'], 20, 1);
        add_filter('pre_option_woocommerce_registration_generate_username', [$this, 'maybeGenerateCredentialsForSubscriptionCheckout'], 20, 1);
        add_filter('woocommerce_checkout_fields', [$this, 'maybeRemoveAccountCredentialsForSubscriptionCheckout'], 1000, 1);

        // Gateway-aware renewal-sync pricing: when Block Checkout persists a
        // payment-method change (Store API checkout PATCH), the cart totals
        // for that request were calculated before the session was updated, so
        // the response would carry the previous gateway's pricing (e.g. a
        // Stripe minimum bump leaking onto Direct bank transfer). Recalculate
        // after the session update so the response reflects the new gateway.
        add_action('woocommerce_store_api_checkout_update_draft', [$this, 'recalculateTotalsForChosenGateway']);

        // Subscription checkout products cannot use cash on delivery.
        add_filter('woocommerce_available_payment_gateways', [$this, 'maybeHideCashOnDeliveryForSubscriptionCheckout'], 20, 1);
        add_filter('woocommerce_available_payment_gateways', [$this, 'maybeHideUnsupportedRenewalSyncGateways'], 21, 1);
        // A checkout migration is a one-time charge; PayPal and Paddle would
        // start a recurring agreement for the subscription being replaced.
        // The Store API pay-for-order route is told apart by its request.
        add_filter('woocommerce_available_payment_gateways', [$this, 'maybeHideBillingClockGatewaysForCheckoutMigration'], 22, 1);
        // A trial that changes to its downgrade plan when it ends is never
        // charged; PayPal and Paddle would bill the trial end themselves.
        // The order being paid decides on order-pay and the Store API
        // pay-for-order route. The late safety net puts them back when later
        // filters leave no payment method.
        add_filter('woocommerce_available_payment_gateways', [$this, 'maybeHideBillingClockGatewaysForTrialDowngrade'], 23, 1);
        add_filter('woocommerce_available_payment_gateways', [$this, 'restoreBillingClockGatewaysForTrialDowngrade'], PHP_INT_MAX - 1, 1);
        add_filter('rest_request_before_callbacks', [$this, 'rememberCheckoutMigrationPayOrderRequest'], 10, 3);
        add_filter('rest_request_after_callbacks', [$this, 'forgetCheckoutMigrationPayOrderRequest'], 10, 3);
        add_action('woocommerce_after_checkout_validation', [$this, 'validateRenewalSyncGatewaySupport'], 30, 2);
        add_action('woocommerce_checkout_validate_order_before_payment', [$this, 'validateRenewalSyncGatewaySupportStoreApi'], 30, 2);

        // Trial checkout: skip payment when trial doesn't require a payment method
        add_filter('woocommerce_cart_needs_payment', [$this, 'maybeSkipPaymentForTrial'], 10, 1);
        add_filter('woocommerce_order_needs_payment', [$this, 'maybeSkipOrderPaymentForTrial'], 10, 2);
        add_filter('woocommerce_payment_complete_order_status', [$this, 'filterSubscriptionPaymentCompleteOrderStatus'], 20, 3);

        // Auto-complete zero-total trial orders when the customer lands on the order-received page.
        // Some gateways (e.g. ones that only capture a card-on-file for trials) do not call
        // payment_complete() themselves when the order total is $0, so the order stays in pending.
        add_action('woocommerce_thankyou', [$this, 'maybeAutoCompleteZeroTrialOrder'], 10, 1);

        // Note: Order status changes and subscription activation is now handled by
        // Subscriptions\Services\OrderIntegration which listens to woocommerce_order_status_changed
    }

    /**
     * Preserve the cart source key until shared initial charges are attributed.
     *
     * @param \WC_Order_Item_Product $item          Order product item.
     * @param string                 $cart_item_key Cart item key.
     * @param array                  $values        Cart item values.
     * @param \WC_Order              $order         Order object.
     * @return void
     */
    public function captureCheckoutCartItemSource($item, string $cart_item_key, array $values, $order): void
    {
        unset($values, $order);

        if (!$item instanceof \WC_Order_Item_Product || '' === $cart_item_key) {
            return;
        }

        $item->update_meta_data(
            '_arraysubs_checkout_cart_item_key',
            sanitize_text_field($cart_item_key)
        );
    }

    /**
     * Copy private cart-fee source weights to the pending order fee item.
     *
     * @param \WC_Order_Item_Fee $item    Order fee item.
     * @param string             $fee_key Cart fee key.
     * @param object             $fee     Cart fee object.
     * @param \WC_Order          $order   Order object.
     * @return void
     */
    public function captureCheckoutFeeChargeSources($item, string $fee_key, $fee, $order): void
    {
        unset($fee_key, $order);

        if (!$item instanceof \WC_Order_Item_Fee || !is_object($fee)) {
            return;
        }

        $weights = $this->normalizeCheckoutChargeSourceWeights(
            $fee->arraysubs_charge_source_weights ?? []
        );

        if (!empty($weights)) {
            $item->update_meta_data('_arraysubs_charge_source_weights', $weights);
        }
    }

    /**
     * Capture every cart line sharing a WooCommerce shipping package.
     *
     * Ordinary cart lines deliberately remain in the source weights. During
     * finalization their monetary share stays unowned instead of being assigned
     * to a subscription merely because it shared the package.
     *
     * @param \WC_Order_Item_Shipping $item        Shipping item.
     * @param int|string              $package_key Package key.
     * @param array                   $package     Shipping package.
     * @param \WC_Order               $order       Order object.
     * @return void
     */
    public function captureCheckoutShippingChargeSources($item, $package_key, array $package, $order): void
    {
        if (!$item instanceof \WC_Order_Item_Shipping) {
            return;
        }

        $weights = [];

        foreach ((array) ($package['contents'] ?? []) as $cart_item_key => $cart_item) {
            $quantity = is_array($cart_item)
                ? max(0, (float) ($cart_item['quantity'] ?? 0))
                : 0;

            if ($quantity > 0) {
                $weights[(string) $cart_item_key] = $quantity;
            }
        }

        /**
         * Filters checkout shipping source weights before charge attribution.
         *
         * The default quantity basis is deterministic and includes ordinary
         * package lines. Shipping integrations with exact per-line costs may
         * replace these weights without changing checkout presentation.
         *
         * @param array                   $weights     Weights keyed by cart item key.
         * @param \WC_Order_Item_Shipping $item        Pending shipping item.
         * @param int|string              $package_key Shipping package key.
         * @param array                   $package     Shipping package data.
         * @param \WC_Order               $order       Order object.
         */
        $weights = apply_filters(
            'arraysubs_checkout_shipping_charge_source_weights',
            $weights,
            $item,
            $package_key,
            $package,
            $order
        );
        $weights = $this->normalizeCheckoutChargeSourceWeights($weights);

        if (!empty($weights)) {
            $item->update_meta_data('_arraysubs_charge_source_weights', $weights);
        }
    }

    /**
     * Sanitize checkout charge-source weights.
     *
     * @param mixed $weights Candidate source weights.
     * @return array<string,float>
     */
    private function normalizeCheckoutChargeSourceWeights($weights): array
    {
        if (!is_array($weights)) {
            return [];
        }

        $normalized = [];

        foreach ($weights as $cart_item_key => $weight) {
            $cart_item_key = sanitize_text_field((string) $cart_item_key);

            if (
                '' === $cart_item_key
                || !is_numeric($weight)
                || !is_finite((float) $weight)
                || (float) $weight <= 0
            ) {
                continue;
            }

            $normalized[$cart_item_key] = (float) $weight;
        }

        ksort($normalized, SORT_STRING);

        return $normalized;
    }

    /**
     * Recalculate cart totals after a Store API checkout PATCH persisted a
     * payment-method change, so gateway-aware renewal-sync pricing (raw
     * prorate for manual gateways, minimum-bumped for Stripe) is reflected in
     * the PATCH response instead of lagging one request behind.
     *
     * @return void
     */
    public function recalculateTotalsForChosenGateway(): void
    {
        if (!function_exists('WC') || !WC()->cart || WC()->cart->is_empty()) {
            return;
        }

        foreach (WC()->cart->get_cart() as $cart_item) {
            $check_id = $this->getCartItemProductId($cart_item);

            if ($check_id > 0 && arraysubs_is_subscription_product($check_id)) {
                WC()->cart->calculate_totals();
                return;
            }
        }
    }

    /**
     * Prevent checkout, cart, and order-pay pages from being cached with stale
     * guest/account state. Block checkout depends on per-session Store API data.
     *
     * @return void
     */
    public function sendCheckoutNoCacheHeaders(): void
    {
        if (! $this->isCheckoutSessionSensitivePage()) {
            return;
        }

        if (! defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true);
        }

        if (! defined('DONOTCACHEOBJECT')) {
            define('DONOTCACHEOBJECT', true);
        }

        nocache_headers();
    }

    /**
     * Enqueue the block checkout session guard.
     *
     * @return void
     */
    public function enqueueCheckoutSessionGuard(): void
    {
        if (! $this->isCheckoutSessionSensitivePage() || ! $this->isBlockCheckoutPage()) {
            return;
        }

        $asset_file = Config::get('plugin.public_path') . 'build/checkout-session-guard.asset.php';
        $asset      = file_exists($asset_file)
            ? include $asset_file
            : ['dependencies' => [], 'version' => ARRAYSUBS_VERSION];

        wp_enqueue_script(
            'arraysubs-checkout-session-guard',
            Config::get('plugin.public_url') . 'build/checkout-session-guard.js',
            $asset['dependencies'] ?? [],
            $asset['version'] ?? ARRAYSUBS_VERSION,
            true
        );

        wp_add_inline_script(
            'arraysubs-checkout-session-guard',
            'window.ArraySubsCheckoutSessionGuard = ' . wp_json_encode([
                'ajaxUrl'      => admin_url('admin-ajax.php'),
                'currentUserId' => get_current_user_id(),
                'refreshParam' => 'arraysubs_checkout_session_refresh',
            ]) . ';',
            'before'
        );
    }

    /**
     * Return uncached login state for checkout session reconciliation.
     *
     * @return void
     */
    public function ajaxCheckoutSessionState(): void
    {
        nocache_headers();

        wp_send_json_success([
            'loggedIn' => is_user_logged_in(),
            'userId'   => get_current_user_id(),
        ]);
    }

    /**
     * Check whether the current request is session-sensitive checkout UI.
     *
     * @return bool
     */
    private function isCheckoutSessionSensitivePage(): bool
    {
        if (is_admin() || ! function_exists('is_checkout') || ! function_exists('is_cart')) {
            return false;
        }

        if (is_cart()) {
            return true;
        }

        if (! is_checkout()) {
            return false;
        }

        return ! function_exists('is_wc_endpoint_url') || ! is_wc_endpoint_url('order-received');
    }

    /**
     * Check whether the current request displays the WooCommerce Checkout Block.
     *
     * @return bool
     */
    private function isBlockCheckoutPage(): bool
    {
        if (! function_exists('has_block') || ! is_checkout() || is_wc_endpoint_url()) {
            return false;
        }

        $checkout_page = get_queried_object();

        return $checkout_page instanceof \WP_Post && has_block('woocommerce/checkout', $checkout_page);
    }
}
