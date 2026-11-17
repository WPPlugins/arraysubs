<?php

/**
 * Checkout Helpers Trait
 *
 * Shared utility methods used across multiple checkout traits.
 *
 * @package ArraySubs\Features\SubscriptionCheckout\Services\Traits
 */

namespace ArraySubs\Features\SubscriptionCheckout\Services\Traits;

defined('ABSPATH') || exit;

use ArraySubs\Features\AutomaticPayments\Services\BillingClockOwnership;
use ArraySubs\Features\SubscriptionProducts\Services\CartSummary;

/**
 * Shared checkout helper methods
 */
trait CheckoutHelpersTrait
{
    /**
     * Clock-owning gateways each run of the available-gateways filter hid for
     * a trial downgrade, innermost run last, so the late safety net can put
     * them back.
     *
     * @var array<int, array<string, \WC_Payment_Gateway>>
     */
    private static array $trial_downgrade_hidden_gateways = [];

    /**
     * Require a customer account for subscription purchases.
     *
     * @param bool $required Current registration requirement
     * @return bool Modified requirement
     */
    public function maybeRequireRegistration(bool $required): bool
    {
        // If already required or user already logged in, don't change
        if ($required || is_user_logged_in()) {
            return $required;
        }

        if ($this->shouldForceAccountCreationForSubscriptionCheckout()) {
            return true;
        }

        return $required;
    }

    /**
     * Enable checkout registration when subscription checkout requires an account.
     *
     * @param bool $enabled Current registration-enabled value.
     * @return bool
     */
    public function maybeEnableRegistrationForSubscriptionCheckout(bool $enabled): bool
    {
        if ($enabled || is_user_logged_in()) {
            return $enabled;
        }

        if ($this->shouldForceAccountCreationForSubscriptionCheckout()) {
            return true;
        }

        return $enabled;
    }

    /**
     * Enable WooCommerce credential generation only during subscription checkout.
     *
     * Checkout blocks read the password option directly when building their
     * frontend settings. Keep that UI aligned with classic checkout without
     * changing the saved options or My Account registration behavior.
     *
     * @param mixed $pre_option Existing short-circuit value for the option.
     * @return mixed
     */
    public function maybeGenerateCredentialsForSubscriptionCheckout($pre_option)
    {
        if (!is_checkout() || is_user_logged_in() || !$this->shouldForceAccountCreationForSubscriptionCheckout()) {
            return $pre_option;
        }

        return 'yes';
    }

    /**
     * Let WooCommerce generate credentials for new subscription customers.
     *
     * Removing the fields also excludes them from classic checkout validation and
     * posted data. WooCommerce receives empty credentials and generates them in
     * wc_create_new_customer(), preserving its password-setup email and login flow.
     * Keep other account fields intact, including Checkout Builder custom fields.
     *
     * @param array<string,array<string,mixed>> $fields Checkout fields.
     * @return array<string,array<string,mixed>>
     */
    public function maybeRemoveAccountCredentialsForSubscriptionCheckout(array $fields): array
    {
        if (is_user_logged_in() || !$this->shouldForceAccountCreationForSubscriptionCheckout()) {
            return $fields;
        }

        unset($fields['account']['account_password'], $fields['account']['account_username']);

        return $fields;
    }

    /**
     * Check whether checkout requires a customer account.
     *
     * @return bool
     */
    private function shouldForceAccountCreationForSubscriptionCheckout(): bool
    {
        return $this->cartHasSubscriptionCheckoutItems();
    }

    /**
     * Remove cash on delivery when the cart contains subscription checkout items.
     *
     * WooCommerce uses the same available-gateways pipeline for classic checkout,
     * checkout blocks, and Store API checkout sessions, so removing COD here keeps
     * the gateway hidden consistently whenever subscription-style checkout behavior
     * is active.
     *
     * @param array<string, \WC_Payment_Gateway> $available_gateways Available payment gateways.
     * @return array<string, \WC_Payment_Gateway>
     */
    public function maybeHideCashOnDeliveryForSubscriptionCheckout(array $available_gateways): array
    {
        if (empty($available_gateways['cod'])) {
            return $available_gateways;
        }

        if (!$this->cartHasSubscriptionCheckoutItems()) {
            return $available_gateways;
        }

        unset($available_gateways['cod']);

        return $available_gateways;
    }

    /**
     * Hide unsupported automatic gateways when renewal sync is active for the cart.
     *
     * @param array<string, \WC_Payment_Gateway> $available_gateways Available payment gateways.
     * @return array<string, \WC_Payment_Gateway>
     */
    public function maybeHideUnsupportedRenewalSyncGateways(array $available_gateways): array
    {
        if (!$this->cartHasRenewalSyncCheckoutItems()) {
            return $available_gateways;
        }

        if (!function_exists('arraysubs_is_renewal_sync_supported_gateway')) {
            return $available_gateways;
        }

        $supported = [];

        foreach ($available_gateways as $gateway_id => $gateway) {
            if (arraysubs_is_renewal_sync_supported_gateway((string) $gateway_id, $gateway)) {
                $supported[$gateway_id] = $gateway;
            }
        }

        // Hiding every payment method leaves a checkout the customer cannot
        // complete at all — a worse outcome than not syncing this one order.
        // A store whose only gateway is temporarily not sync-capable (a lapsed
        // licence, a gateway plugin mid-reconfiguration) keeps selling; the
        // sync context independently reports `unsupported_gateway`, so the
        // order is charged in full on a normal schedule.
        if (empty($supported) && !empty($available_gateways)) {
            return $available_gateways;
        }

        foreach ($available_gateways as $gateway_id => $gateway) {
            if (!isset($supported[$gateway_id])) {
                unset($available_gateways[$gateway_id]);
            }
        }

        return $available_gateways;
    }

    /**
     * Hide gateways that own the billing clock when the payment starts a
     * trial that changes to its downgrade plan when it ends.
     *
     * PayPal and Paddle bill the trial end themselves, so the trialled plan
     * would be charged instead of changing as checkout says. The cart decides
     * at checkout; on the classic order-pay page and the Store API
     * pay-for-order route the order being paid decides, so an unrelated cart
     * never limits how an existing order is paid. Checks only the cart, the
     * order and the registered gateways, never the available ones, so it
     * cannot recurse into this filter.
     *
     * @param array<string, \WC_Payment_Gateway> $available_gateways Available payment gateways.
     * @return array<string, \WC_Payment_Gateway>
     */
    public function maybeHideBillingClockGatewaysForTrialDowngrade($available_gateways)
    {
        $hidden = [];
        $result = $this->hideBillingClockGatewaysForTrialDowngrade($available_gateways, $hidden);

        // Every run records what it hid, even nothing, so each late safety
        // net run restores its own run's gateways.
        self::$trial_downgrade_hidden_gateways[] = $hidden;

        return $result;
    }

    /**
     * Put back the clock-owning gateways a trial downgrade hid when later
     * filters left no payment method at all.
     *
     * The early filter keeps every gateway when only clock-owning ones
     * remain, but filters after it (a Stripe setup without a reusable
     * method, say) can still remove the rest. A checkout the customer cannot
     * complete is worse; the gateway put back then bills the trial end.
     *
     * @param array<string, \WC_Payment_Gateway> $available_gateways Available payment gateways.
     * @return array<string, \WC_Payment_Gateway>
     */
    public function restoreBillingClockGatewaysForTrialDowngrade($available_gateways)
    {
        $hidden = array_pop(self::$trial_downgrade_hidden_gateways);

        if (is_array($available_gateways) && empty($available_gateways) && !empty($hidden)) {
            return $hidden;
        }

        return $available_gateways;
    }

    /**
     * Remove clock-owning gateways for a trial-downgrade payment.
     *
     * @param mixed                               $available_gateways Available payment gateways.
     * @param array<string, \WC_Payment_Gateway> $hidden             Receives the gateways removed.
     * @return mixed
     */
    private function hideBillingClockGatewaysForTrialDowngrade($available_gateways, array &$hidden)
    {
        if (!is_array($available_gateways) || empty($available_gateways)) {
            return $available_gateways;
        }

        // Saving a card buys nothing.
        if (function_exists('is_add_payment_method_page') && is_add_payment_method_page()) {
            return $available_gateways;
        }

        $pay_order_id = $this->getPaymentOrderId();

        if ($pay_order_id > 0) {
            $pay_order = wc_get_order($pay_order_id);
            $starts_downgrade_trial = $pay_order instanceof \WC_Order && $this->orderStartsTrialDowngrade($pay_order);
        } else {
            $starts_downgrade_trial = $this->cartHasTrialDowngradeItems();
        }

        if (!$starts_downgrade_trial) {
            return $available_gateways;
        }

        $kept = [];
        $owners = [];

        foreach ($available_gateways as $gateway_id => $gateway) {
            if (BillingClockOwnership::forGateway($gateway)) {
                $owners[$gateway_id] = $gateway;
            } else {
                $kept[$gateway_id] = $gateway;
            }
        }

        // Hiding every payment method leaves a checkout the customer cannot
        // complete, so a payment only a clock-owning gateway can take keeps
        // it; that gateway then bills the trial end.
        if (empty($kept)) {
            return $available_gateways;
        }

        $hidden = $owners;

        return $kept;
    }

    /**
     * Validate classic checkout gateway support for synced renewal signup pricing.
     *
     * @param array     $data   Posted checkout data.
     * @param \WP_Error $errors Checkout validation errors.
     * @return void
     */
    public function validateRenewalSyncGatewaySupport(array $data, \WP_Error $errors): void
    {
        if (!$this->cartHasRenewalSyncCheckoutItems()) {
            return;
        }

        $gateway_id = sanitize_key((string) ($data['payment_method'] ?? ''));
        if ('' === $gateway_id && isset($_POST['payment_method'])) {
            $gateway_id = sanitize_key(wp_unslash((string) $_POST['payment_method']));
        }

        if ($this->renewalSyncGatewayIsSupported($gateway_id)) {
            return;
        }

        $errors->add(
            'arraysubs_renewal_sync_gateway',
            __('Renewal sync is not available for the selected payment method. Choose a supported payment method to continue.', 'arraysubs')
        );
    }

    /**
     * Validate Store API checkout gateway support for synced renewal signup pricing.
     *
     * @param \WC_Order $order  Order object.
     * @param \WP_Error $errors Validation errors.
     * @return void
     */
    public function validateRenewalSyncGatewaySupportStoreApi($order, \WP_Error $errors): void
    {
        if (!$this->cartHasRenewalSyncCheckoutItems() || !$order instanceof \WC_Order) {
            return;
        }

        if ($this->renewalSyncGatewayIsSupported((string) $order->get_payment_method())) {
            return;
        }

        $errors->add(
            'arraysubs_renewal_sync_gateway',
            __('Renewal sync is not available for the selected payment method. Choose a supported payment method to continue.', 'arraysubs')
        );
    }

    /**
     * Check whether the current cart contains subscription checkout items.
     *
     * This uses the shared checkout-behavior helper so addon-defined items can
     * opt into the same restrictions without duplicating core gateway logic.
     *
     * @return bool
     */
    private function cartHasSubscriptionCheckoutItems(): bool
    {
        if (!function_exists('WC') || !WC()->cart || !function_exists('arraysubs_is_subscription_checkout_product')) {
            return false;
        }

        foreach (WC()->cart->get_cart() as $cart_item) {
            $product_id = !empty($cart_item['variation_id']) && $cart_item['variation_id'] > 0
                ? (int) $cart_item['variation_id']
                : (int) ($cart_item['product_id'] ?? 0);

            if ($product_id > 0 && arraysubs_is_subscription_checkout_product($product_id)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check whether the current cart has subscription items eligible for renewal sync.
     *
     * @return bool
     */
    private function cartHasRenewalSyncCheckoutItems(): bool
    {
        if (
            !function_exists('WC')
            || !WC()->cart
            || !function_exists('arraysubs_get_product_subscription_data')
            || !function_exists('arraysubs_subscription_data_supports_renewal_sync')
        ) {
            return false;
        }

        foreach (WC()->cart->get_cart() as $cart_item) {
            $product_id = !empty($cart_item['variation_id']) && $cart_item['variation_id'] > 0
                ? (int) $cart_item['variation_id']
                : (int) ($cart_item['product_id'] ?? 0);

            if ($product_id <= 0 || !arraysubs_is_subscription_product($product_id)) {
                continue;
            }

            $subscription_data = arraysubs_get_product_subscription_data($product_id);
            if (is_array($subscription_data) && arraysubs_subscription_data_supports_renewal_sync($subscription_data)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the cart has a line whose trial changes to its downgrade plan
     * when it ends.
     *
     * @return bool
     */
    private function cartHasTrialDowngradeItems(): bool
    {
        if (!function_exists('WC') || !WC()->cart || !function_exists('arraysubs_get_cart_item_subscription_data')) {
            return false;
        }

        foreach (WC()->cart->get_cart() as $cart_item) {
            $product_id = $this->getCartItemProductId($cart_item);

            if ($product_id <= 0 || !arraysubs_is_subscription_product($product_id)) {
                continue;
            }

            $data = arraysubs_get_cart_item_subscription_data($cart_item);

            if (is_array($data) && null !== CartSummary::trialDowngradeTarget($data, $cart_item)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether an order being paid is the initial order of a subscription
     * whose trial changes to its downgrade plan when it ends.
     *
     * Each line is judged by the product-level rule checkout promised, with
     * the trial its subscription was created with (One Trial per Customer
     * can remove it), or the product's trial when the line has no
     * subscription yet. Renewal and plan-switch orders start no trial.
     *
     * @param \WC_Order $order Order being paid.
     * @return bool
     */
    private function orderStartsTrialDowngrade(\WC_Order $order): bool
    {
        if (
            !function_exists('arraysubs_get_product_subscription_data')
            || 'yes' === (string) $order->get_meta('_is_renewal_order', true)
            || in_array((string) $order->get_meta('_arraysubs_order_type', true), ['plan_switch', 'plan_switch_checkout'], true)
        ) {
            return false;
        }

        foreach ($order->get_items() as $item) {
            if (!$item instanceof \WC_Order_Item_Product) {
                continue;
            }

            $product_id = $item->get_variation_id() > 0 ? (int) $item->get_variation_id() : (int) $item->get_product_id();

            if ($product_id <= 0 || !arraysubs_is_subscription_product($product_id)) {
                continue;
            }

            $data = arraysubs_get_product_subscription_data($product_id);

            if (!is_array($data)) {
                continue;
            }

            $subscription_id = absint($item->get_meta('_subscription_id', true));

            if ($subscription_id > 0) {
                if ($order->get_id() !== absint(get_post_meta($subscription_id, '_parent_order_id', true))) {
                    continue;
                }

                $data['trial_length'] = (int) get_post_meta($subscription_id, '_trial_length', true);
            }

            if (null !== CartSummary::trialDowngradeTarget($data)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check whether a selected gateway supports renewal sync.
     *
     * @param string $gateway_id Gateway ID.
     * @return bool
     */
    private function renewalSyncGatewayIsSupported(string $gateway_id): bool
    {
        if (!function_exists('arraysubs_is_renewal_sync_supported_gateway')) {
            return true;
        }

        $gateway = null;
        if (function_exists('WC') && WC()->payment_gateways()) {
            $gateways = WC()->payment_gateways()->payment_gateways();
            $gateway = $gateways[$gateway_id] ?? null;
        }

        if (arraysubs_is_renewal_sync_supported_gateway($gateway_id, $gateway)) {
            return true;
        }

        // Mirror of the display rule: when no available gateway supports sync,
        // none were hidden, so rejecting the customer's choice here would block
        // an order that checkout deliberately allowed through. The order is
        // simply not synced.
        if (function_exists('WC') && WC()->payment_gateways()) {
            $available = WC()->payment_gateways()->get_available_payment_gateways();

            foreach ($available as $available_id => $available_gateway) {
                if (arraysubs_is_renewal_sync_supported_gateway((string) $available_id, $available_gateway)) {
                    return false;
                }
            }

            if (!empty($available)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get the product ID from the current add-to-cart request.
     *
     * @return int
     */
    private function getRequestedProductId(): int
    {
        $variation_id = filter_input(INPUT_GET, 'variation_id', FILTER_VALIDATE_INT);

        if (!$variation_id) {
            $variation_id = filter_input(INPUT_POST, 'variation_id', FILTER_VALIDATE_INT);
        }

        if ($variation_id && $variation_id > 0) {
            return (int) $variation_id;
        }

        $product_id = filter_input(INPUT_GET, 'add-to-cart', FILTER_VALIDATE_INT);

        if (!$product_id) {
            $product_id = filter_input(INPUT_POST, 'add-to-cart', FILTER_VALIDATE_INT);
        }

        return $product_id && $product_id > 0 ? (int) $product_id : 0;
    }

    /**
     * Get the statuses considered live enough to block or migrate checkout.
     *
     * @return string[]
     */
    private function getRestrictedSubscriptionStatuses(): array
    {
        return ['arraysubs-active', 'arraysubs-paused', 'arraysubs-on-hold', 'arraysubs-trial', 'arraysubs-pending'];
    }

    /**
     * Resolve the checkout identity used for duplicate checks and migration lookups.
     *
     * `account_id` is the account placing the order (0 for a guest).
     * `customer_id` is that account, or for a guest the account registered
     * with the checkout email; trial-history checks use it to match a guest
     * to an earlier customer. It never grants access to that account's
     * subscriptions.
     *
     * @param array $overrides Optional identity overrides.
     * @return array{customer_id:int,account_id:int,email:string}
     */
    private function getCheckoutIdentity(array $overrides = []): array
    {
        $account_id = absint($overrides['customer_id'] ?? get_current_user_id());
        $customer_id = $account_id;
        $email = sanitize_email($overrides['email'] ?? '');

        if (empty($email) && function_exists('WC') && WC()->customer) {
            $email = sanitize_email((string) WC()->customer->get_billing_email());
        }

        if ($customer_id <= 0 && !empty($email)) {
            $matched_user = get_user_by('email', $email);
            if ($matched_user instanceof \WP_User) {
                $customer_id = (int) $matched_user->ID;
            }
        }

        if (empty($email) && $customer_id > 0) {
            $user = get_userdata($customer_id);
            if ($user instanceof \WP_User) {
                $email = sanitize_email($user->user_email);
            }
        }

        return [
            'customer_id' => $customer_id,
            'account_id'  => $account_id,
            'email'       => $email,
        ];
    }

    /**
     * Get the live subscriptions the checkout identity owns.
     *
     * One Subscription per Customer counts these subscriptions only, so an
     * email typed at checkout never reaches the subscription of another
     * account. Checkout migration replaces one of them only when it is on the
     * account placing the order (checkoutAccountOwnsSubscription()).
     *
     * @param array $identity Resolved checkout identity.
     * @return int[]
     */
    private function getCheckoutIdentityLiveSubscriptions(array $identity): array
    {
        $account_id = absint($identity['account_id'] ?? 0);
        $email = sanitize_email((string) ($identity['email'] ?? ''));
        $statuses = $this->getRestrictedSubscriptionStatuses();

        $candidates = array_merge(
            $account_id > 0 ? arraysubs_get_customer_subscriptions($account_id, $statuses) : [],
            '' !== $email ? arraysubs_get_customer_subscriptions_by_email($email, $statuses) : []
        );

        $owned = [];

        foreach (array_unique(array_map('absint', $candidates)) as $subscription_id) {
            if ($subscription_id > 0 && $this->checkoutIdentityOwnsSubscription($account_id, $email, $subscription_id)) {
                $owned[] = $subscription_id;
            }
        }

        return $owned;
    }

    /**
     * Whether a checkout identity owns a subscription.
     *
     * A subscription on an account belongs to that account only, whatever
     * email checkout uses. A subscription without an account (a guest
     * subscription) belongs to its email until an account claims it, the
     * rule order relationships use for guests
     * (arraysubs_subscription_matches_order_customer()).
     *
     * @param int    $account_id      Account placing the order, 0 for a guest.
     * @param string $email           Checkout billing email.
     * @param int    $subscription_id Subscription ID.
     * @return bool
     */
    private function checkoutIdentityOwnsSubscription(int $account_id, string $email, int $subscription_id): bool
    {
        $subscription_account_id = absint(get_post_meta($subscription_id, '_customer_id', true));

        if ($subscription_account_id > 0) {
            return $account_id > 0 && $account_id === $subscription_account_id;
        }

        $email = strtolower(sanitize_email($email));

        return '' !== $email
            && $email === strtolower(sanitize_email((string) get_post_meta($subscription_id, '_customer_email', true)));
    }

    /**
     * Whether a subscription is on the account placing the order.
     *
     * Checkout migration changes the subscription it replaces, so it needs
     * this stronger rule: an email typed at checkout identifies a guest
     * subscription for One Subscription per Customer, but never lets anyone
     * change it.
     *
     * @param int $account_id      Account placing the order, 0 for a guest.
     * @param int $subscription_id Subscription ID.
     * @return bool
     */
    private function checkoutAccountOwnsSubscription(int $account_id, int $subscription_id): bool
    {
        return $account_id > 0
            && $account_id === absint(get_post_meta($subscription_id, '_customer_id', true));
    }

    /**
     * Build a subscription-only summary of the current cart.
     *
     * @param \WC_Cart|null $cart Cart object.
     * @return array<string,mixed>
     */
    private function getSubscriptionCartSummary($cart = null): array
    {
        $cart = $cart ?: (function_exists('WC') ? WC()->cart : null);

        $summary = [
            'subscription_item_count' => 0,
            'distinct_subscription_count' => 0,
            'first_subscription_product_id' => 0,
            'quantities' => [],
            'trial_item_count' => 0,
            'distinct_trial_count' => 0,
            'trial_quantities' => [],
        ];

        if (!$cart || !method_exists($cart, 'get_cart')) {
            return $summary;
        }

        $distinct_ids = [];
        $trial_distinct_ids = [];

        foreach ($cart->get_cart() as $cart_item) {
            $check_id = $this->getCartItemProductId($cart_item);
            if ($check_id <= 0 || !arraysubs_is_subscription_product($check_id)) {
                continue;
            }

            ++$summary['subscription_item_count'];
            if ($summary['first_subscription_product_id'] <= 0) {
                $summary['first_subscription_product_id'] = $check_id;
            }

            $distinct_ids[$check_id] = true;
            $summary['quantities'][$check_id] = ($summary['quantities'][$check_id] ?? 0) + max(1, absint($cart_item['quantity'] ?? 1));

            if ($this->cartItemStartsTrial($cart_item)) {
                ++$summary['trial_item_count'];
                $trial_distinct_ids[$check_id] = true;
                $summary['trial_quantities'][$check_id] = ($summary['trial_quantities'][$check_id] ?? 0) + max(1, absint($cart_item['quantity'] ?? 1));
            }
        }

        $summary['distinct_subscription_count'] = count($distinct_ids);
        $summary['distinct_trial_count'] = count($trial_distinct_ids);

        return $summary;
    }

    /**
     * Check whether the requested cart state exceeds the single-trial limit.
     *
     * @param int         $check_id                Product or variation ID.
     * @param int         $quantity                Requested quantity.
     * @param string|null $excluded_cart_item_key  Optional cart item key to exclude.
     * @return bool
     */
    private function exceedsAllowedTrialCartQuantity(int $check_id, int $quantity, ?string $excluded_cart_item_key = null): bool
    {
        if (!function_exists('arraysubs_is_one_trial_per_customer') || !arraysubs_is_one_trial_per_customer()) {
            return false;
        }

        if (!function_exists('arraysubs_product_has_free_trial') || !arraysubs_product_has_free_trial($check_id)) {
            return false;
        }

        $total_trial_quantity = max(1, absint($quantity));

        if (!function_exists('WC') || !WC()->cart) {
            return $total_trial_quantity > 1;
        }

        foreach (WC()->cart->get_cart() as $cart_item_key => $cart_item) {
            if ($excluded_cart_item_key !== null && $cart_item_key === $excluded_cart_item_key) {
                continue;
            }

            if ($this->getCartItemProductId($cart_item) <= 0 || !$this->cartItemStartsTrial($cart_item)) {
                continue;
            }

            $total_trial_quantity += max(1, absint($cart_item['quantity'] ?? 1));
        }

        return $total_trial_quantity > 1;
    }

    /**
     * Whether a cart line starts a free trial, by the rule the cart shows.
     *
     * The line's own subscription data decides (a box or bundle line never
     * has a trial), and a line that replaces the customer's current
     * subscription (checkout migration) charges the plan change today and
     * starts no trial.
     *
     * @param array $cart_item Cart item.
     * @return bool
     */
    private function cartItemStartsTrial(array $cart_item): bool
    {
        $data = function_exists('arraysubs_get_cart_item_subscription_data')
            ? arraysubs_get_cart_item_subscription_data($cart_item)
            : null;

        return is_array($data) && CartSummary::hasTrial($data, $cart_item);
    }

    /**
     * Get the cart validation message for single-trial enforcement.
     *
     * @return string
     */
    private function getTrialCartValidationMessage(): string
    {
        return __('One Trial per Customer is enabled. Keep only one trial subscription in the cart and reduce its quantity to 1 before continuing.', 'arraysubs');
    }

    /**
     * Get the effective subscription product or variation ID from a cart item.
     *
     * @param array $cart_item Cart item data.
     * @return int
     */
    private function getCartItemProductId(array $cart_item): int
    {
        $product_id = (int) ($cart_item['product_id'] ?? 0);
        $variation_id = (int) ($cart_item['variation_id'] ?? 0);

        return $variation_id > 0 ? $variation_id : $product_id;
    }
}
