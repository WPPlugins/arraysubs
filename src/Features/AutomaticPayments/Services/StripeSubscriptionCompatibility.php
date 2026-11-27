<?php

/**
 * Stripe Subscription Compatibility
 *
 * Bridges ArraySubs subscription carts/orders into the official Stripe plugin's
 * reusable-payment-method capture flow.
 *
 * @package ArraySubs\Features\AutomaticPayments\Services
 */

namespace ArraySubs\Features\AutomaticPayments\Services;

defined('ABSPATH') || exit;

use ArraySubs\Features\AutomaticPayments\Gateways\Stripe\StripeDelegate;

/**
 * Stripe subscription compatibility service.
 */
class StripeSubscriptionCompatibility
{
    /**
     * Enable auto-loading.
     *
     * @var bool
     */
    public static $loadable = true;

    /**
     * Saved-card choice that means "the card this subscription is billed to".
     *
     * The verification page offers the subscription's own card even when no
     * WooCommerce token exists for it (Woo Stripe can drop that token, and
     * stores may hide saved cards). The PaymentIntent is confirmed with the
     * bound Stripe PaymentMethod itself, so no token is needed.
     */
    private const BOUND_PAYMENT_METHOD_TOKEN = 'arraysubs-bound';

    /**
     * Store API payment selections captured before order validation.
     *
     * @var array<int, array{gateway_id: string, payment_data: array}>
     */
    private array $storeApiPaymentSelections = [];

    /**
     * Stripe PaymentMethod details resolved during this PHP request.
     *
     * @var array<string, array{type: string, customer: string, attached: bool}|null>
     */
    private array $stripePaymentMethods = [];

    /**
     * Stripe ConfirmationToken details resolved during this PHP request.
     *
     * @var array<string, array{type: string, customer: string, attached: bool}|null>
     */
    private array $stripeConfirmationTokens = [];

    /**
     * Existing renewal intents confirmed during this PHP request.
     *
     * @var array<int, string>
     */
    private array $renewalActionConfirmations = [];

    /**
     * Provider intents validated by the authenticated order-pay preflight.
     *
     * @var array<int, object>
     */
    private array $validatedRenewalActionIntents = [];

    /**
     * Exact saved Stripe PaymentMethods validated for renewal action requests.
     *
     * @var array<int, string>
     */
    private array $validatedRenewalActionPaymentMethods = [];

    /**
     * Constructor.
     */
    public function __construct()
    {
        // Three generations of the same opt-out. Woo Stripe removed
        // `wc_stripe_is_checkout_sessions_available` in 10.9.0 and added
        // `wc_stripe_is_adaptive_pricing_supported` in its place, while
        // `wc_stripe_is_optimized_checkout_available` is deprecated and slated
        // for removal. All three only ever turn a Stripe-hosted flow off, so
        // registering every one is safe on any version: the hooks a given
        // release no longer fires are inert, and the ones it does fire agree.
        add_filter('wc_stripe_is_optimized_checkout_available', [$this, 'disableOptimizedCheckoutForSubscriptions'], 1, 3);
        add_filter('wc_stripe_is_checkout_sessions_available', [$this, 'disableCheckoutSessionsForSubscriptions'], 1);
        add_filter('wc_stripe_is_adaptive_pricing_supported', [$this, 'disableAdaptivePricingForSubscriptions'], 1, 2);
        add_filter('wc_stripe_params', [$this, 'filterStripeJavascriptParams'], 20);
        add_filter('wc_stripe_upe_params', [$this, 'filterStripeJavascriptParams'], 20);
        add_filter('woocommerce_available_payment_gateways', [$this, 'filterSubscriptionStripeGateways'], 30);
        add_filter('wc_stripe_force_save_payment_method', [$this, 'forceSavePaymentMethod'], 10, 2);
        add_filter('wc_stripe_generate_create_intent_request', [$this, 'forceIntentOffSessionSetup'], 10, 4);
        add_filter('wc_stripe_request_body', [$this, 'forceRequestBodyOffSessionSetup'], 10, 2);
        add_filter('woocommerce_get_customer_payment_tokens', [$this, 'filterUnavailableStripeTokens'], 20, 3);
        add_action('woocommerce_after_checkout_validation', [$this, 'validateClassicPaymentMethod'], 15, 2);
        add_action('woocommerce_checkout_order_processed', [$this, 'enableClassicCheckoutStripeVaulting'], 5, 3);
        add_filter('rest_dispatch_request', [$this, 'rejectStoreApiPaymentForRenewalVerification'], 10, 4);
        add_action('woocommerce_store_api_checkout_update_order_from_request', [$this, 'captureStoreApiPaymentSelection'], 5, 2);
        add_action('woocommerce_checkout_validate_order_before_payment', [$this, 'validateStoreApiPaymentMethod'], 5, 2);
        add_action('before_woocommerce_pay_form', [$this, 'prepareRenewalVerificationPaymentFields'], 5, 1);
        add_filter('wc_payment_gateway_form_saved_payment_methods_html', [$this, 'renderRenewalVerificationSavedMethod'], 20, 2);
        add_action('woocommerce_before_pay_action', [$this, 'validateOrderPayPaymentMethod'], 5);
        add_action('woocommerce_before_pay_action', [$this, 'resumeExistingRenewalAction'], 6);
        add_action('wc_gateway_stripe_process_payment_error', [$this, 'handleStripePaymentError'], 10, 2);
        add_filter('woocommerce_payment_successful_result', [$this, 'normalizeRenewalActionPaymentResult'], 99, 2);
        add_filter('wc_stripe_show_payment_request_on_checkout', [$this, 'hideExpressCheckoutOnRenewalPayment'], 20, 2);
    }

    /**
     * Disable Stripe Optimized Checkout when a reusable credential is needed.
     *
     * Checkout Sessions do not guarantee vaulting for every method or guest
     * checkout. The official deferred-intent elements do, so recurring
     * ArraySubs checkouts deliberately use that path.
     *
     * @param bool  $available   Current feature availability.
     * @param mixed $default_pmc Deprecated Stripe filter argument.
     * @param mixed $pmc_enabled Stripe PMC setting.
     * @return bool
     */
    public function disableOptimizedCheckoutForSubscriptions(bool $available, $default_pmc = null, $pmc_enabled = null): bool
    {
        unset($default_pmc, $pmc_enabled);

        return $available && ! $this->checkoutPageRequiresReusableMethod();
    }

    /**
     * Disable Checkout Sessions when a reusable credential is needed.
     *
     * Woo Stripe removed this filter in 10.9.0. Kept for older releases, where
     * it is still the only gate on the Checkout Sessions path; on 10.9.0+ it
     * simply never fires and `disableAdaptivePricingForSubscriptions()` covers
     * the same ground.
     *
     * @param bool $available Current feature availability.
     * @return bool
     */
    public function disableCheckoutSessionsForSubscriptions(bool $available): bool
    {
        return $available && ! $this->checkoutPageRequiresReusableMethod();
    }

    /**
     * Opt recurring carts out of Adaptive Pricing (Woo Stripe 10.9.0+).
     *
     * Adaptive Pricing runs the purchase through a Stripe Checkout Session in
     * `mode: payment` with no `setup_future_usage`, so the card is charged once
     * and never vaulted — the subscription is then born without a reusable
     * mandate and every renewal fails with `missing_credentials`.
     *
     * Decided from the cart rather than the page, because Stripe also evaluates
     * this filter on any page carrying the checkout block, where `is_checkout()`
     * is false. Returning false only steers the buyer to the deferred-intent
     * elements that do vault; it never starts or repeats a charge.
     *
     * @param bool  $supported Whether Stripe considers Adaptive Pricing supported.
     * @param mixed $cart      Cart passed by Stripe; ArraySubs reads WC()->cart itself.
     * @return bool
     */
    public function disableAdaptivePricingForSubscriptions(bool $supported, $cart = null): bool
    {
        unset($cart);

        return $supported && ! StripeRecurringPaymentPolicy::cartRequiresReusableMethod();
    }

    /**
     * Align official Stripe runtime data with ArraySubs recurring checkouts.
     *
     * @param array $params Stripe JavaScript parameters.
     * @return array
     */
    public function filterStripeJavascriptParams(array $params): array
    {
        if (
            ! StripeAvailability::isAvailable()
            || ! $this->runtimeParamsRequireReusableMethod($params)
        ) {
            return $params;
        }

        $order          = StripeRecurringPaymentPolicy::getContextOrder($params);
        $reusable_types = StripeRecurringPaymentPolicy::getAvailableReusablePaymentTypes($order);
        if ([] === $reusable_types) {
            $params['paymentMethodsConfig'] = [];
            return $params;
        }

        $params['cartContainsSubscription']      = true;
        $params['forceSavePaymentMethod']        = true;
        $params['isOCEnabled']                   = false;
        $params['shouldShowOptimizedCheckout']   = false;
        $params['shouldExpandOptimizedCheckout'] = false;
        $params['isAdaptivePricingEnabled']      = false;
        $params['paymentMethodsConfig']          = StripeRecurringPaymentPolicy::getStandardReusablePaymentMethodConfig($order);

        $excluded_types = isset($params['excludedPaymentMethodTypes']) && is_array($params['excludedPaymentMethodTypes'])
            ? array_map('sanitize_key', $params['excludedPaymentMethodTypes'])
            : [];

        $params['excludedPaymentMethodTypes'] = array_values(array_unique(array_merge(
            $excluded_types,
            array_diff(
                StripeRecurringPaymentPolicy::getExcludableNonReusablePaymentTypes(),
                $reusable_types
            )
        )));

        return $params;
    }

    /**
     * Remove direct non-reusable Stripe gateways from recurring checkout.
     *
     * @param array $gateways Available WooCommerce gateways.
     * @return array
     */
    public function filterSubscriptionStripeGateways(array $gateways): array
    {
        $context_order = StripeRecurringPaymentPolicy::getContextOrder();
        if (
            $context_order instanceof \WC_Order
            && $this->isRenewalActionRoute($context_order)
        ) {
            return $this->isRenewalActionConfirmationContext($context_order)
                && isset($gateways['stripe'])
                && StripeAvailability::isAvailable()
                ? ['stripe' => $gateways['stripe']]
                : [];
        }

        if (! StripeAvailability::isAvailable()) {
            return $gateways;
        }

        $order             = StripeRecurringPaymentPolicy::getContextOrder();
        $requires_reusable = null;

        if (defined('REST_REQUEST') && REST_REQUEST) {
            $route = $this->getCurrentRestRoute();
            $order = $this->getStoreApiOrderFromRoute($route);

            if ($order instanceof \WC_Order) {
                $requires_reusable = StripeRecurringPaymentPolicy::orderRequiresReusableMethod($order);
            } elseif ($this->isStoreApiCartCheckoutRoute($route)) {
                $requires_reusable = StripeRecurringPaymentPolicy::cartRequiresReusableMethod();
            }
        } else {
            $requires_reusable = $this->cartCheckoutContextRequiresReusableMethod();
        }

        if (true !== $requires_reusable) {
            return $gateways;
        }

        foreach ($gateways as $gateway_id => $gateway) {
            if (
                class_exists('\WC_Stripe_UPE_Payment_Method')
                && $gateway instanceof \WC_Stripe_UPE_Payment_Method
                && ! $gateway->is_reusable()
            ) {
                unset($gateways[$gateway_id]);
            }
        }

        if (
            isset($gateways['stripe'])
            && ! StripeRecurringPaymentPolicy::mainGatewayHasReusableMethod(
                $order
            )
            && ! StripeRecurringPaymentPolicy::customerHasReusableToken(
                $order
            )
        ) {
            unset($gateways['stripe']);
        }

        return $gateways;
    }

    /**
     * Resolve the current REST route without trusting arbitrary request data.
     *
     * @return string
     */
    private function getCurrentRestRoute(): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only route context; owning REST endpoint authenticates the request.
        if (isset($_GET['rest_route']) && is_scalar($_GET['rest_route'])) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only route context; owning REST endpoint authenticates the request.
            return '/' . ltrim(sanitize_text_field(wp_unslash((string) $_GET['rest_route'])), '/');
        }

        $request_uri = isset($_SERVER['REQUEST_URI']) && is_scalar($_SERVER['REQUEST_URI'])
            ? wp_unslash((string) $_SERVER['REQUEST_URI'])
            : '';
        $path        = (string) wp_parse_url($request_uri, PHP_URL_PATH);
        $prefix      = '/' . rest_get_url_prefix() . '/';
        $position    = strpos($path, $prefix);

        if (false === $position) {
            return '';
        }

        return '/' . ltrim(substr($path, $position + strlen($prefix)), '/');
    }

    /**
     * Resolve an exact Store API checkout order from the route.
     *
     * @param string $route REST route.
     * @return \WC_Order|null
     */
    private function getStoreApiOrderFromRoute(string $route): ?\WC_Order
    {
        // WordPress matches REST routes case-insensitively.
        if (! preg_match('#^/wc/store(?:/v1)?/checkout/(\d+)(?:/|$)#i', $route, $matches)) {
            return null;
        }

        $order = wc_get_order(absint($matches[1]));

        return $order instanceof \WC_Order ? $order : null;
    }

    /**
     * Check whether Store API gateway discovery represents the active cart.
     *
     * @param string $route REST route.
     * @return bool
     */
    private function isStoreApiCartCheckoutRoute(string $route): bool
    {
        return 1 === preg_match('#^/wc/store(?:/v1)?/(?:cart(?:/|$)|checkout/?$)#i', $route);
    }

    /**
     * Validate the selected Stripe method during classic checkout.
     *
     * @param array     $data   Posted checkout data.
     * @param \WP_Error $errors Validation errors.
     * @return void
     */
    public function validateClassicPaymentMethod(array $data, \WP_Error $errors): void
    {
        if (! StripeRecurringPaymentPolicy::cartRequiresReusableMethod()) {
            return;
        }

        $gateway_id   = sanitize_key((string) ($data['payment_method'] ?? ''));
        $payment_data = $this->getPostedPaymentData();

        if (! $this->isValidStripeSelection($gateway_id, $payment_data)) {
            $errors->add('arraysubs_stripe_method_not_reusable', $this->getReusableMethodErrorMessage());
        }
    }

    /**
     * Enable Stripe's server-side token persistence for this classic checkout.
     *
     * Woo Stripe checks its saved-cards setting before its force-save filter.
     * ArraySubs automatic renewals still require the resulting credential when
     * that optional customer-facing setting is disabled. Changing the gateway
     * property here is request-scoped and leaves the saved setting untouched.
     *
     * @param int       $order_id    Checkout order ID.
     * @param array     $posted_data Sanitized checkout data.
     * @param \WC_Order $order       Checkout order.
     * @return void
     */
    public function enableClassicCheckoutStripeVaulting($order_id, array $posted_data, $order): void
    {
        if (! $order instanceof \WC_Order) {
            $order = wc_get_order(absint($order_id));
        }

        if (! $order instanceof \WC_Order) {
            return;
        }

        $gateway_id = sanitize_key((string) ($posted_data['payment_method'] ?? $order->get_payment_method()));
        $this->enableRequiredStripeVaulting($gateway_id, $order);
    }

    /**
     * Capture Store API payment data before WooCommerce's validation phase.
     *
     * @param \WC_Order       $order   Draft order.
     * @param \WP_REST_Request $request Store API request.
     * @return void
     */
    public function captureStoreApiPaymentSelection($order, $request): void
    {
        if (! $order instanceof \WC_Order || ! $request instanceof \WP_REST_Request) {
            return;
        }

        $gateway_id   = sanitize_key((string) $request->get_param('payment_method'));
        $payment_data = $this->normalizeStoreApiPaymentData($request->get_param('payment_data'));

        if ('' !== $gateway_id) {
            $payment_data['payment_method'] = $gateway_id;
        }

        $this->storeApiPaymentSelections[$order->get_id()] = [
            'gateway_id'   => $gateway_id,
            'payment_data' => $payment_data,
        ];
    }

    /**
     * Validate Store API Stripe data before ArraySubs creates subscriptions.
     *
     * @param \WC_Order $order  Draft order.
     * @param \WP_Error $errors Validation errors.
     * @return void
     */
    public function validateStoreApiPaymentMethod($order, \WP_Error $errors): void
    {
        if ($order instanceof \WC_Order && $this->hasLiveRenewalVerification($order)) {
            $errors->add('arraysubs_renewal_verification_required', $this->getRenewalVerificationRequiredMessage());
            return;
        }

        if (
            ! $order instanceof \WC_Order
            || ! StripeRecurringPaymentPolicy::orderRequiresReusableMethod($order)
        ) {
            return;
        }

        $selection    = $this->storeApiPaymentSelections[$order->get_id()] ?? [];
        $gateway_id   = sanitize_key((string) ($selection['gateway_id'] ?? $order->get_payment_method()));
        $payment_data = is_array($selection['payment_data'] ?? null) ? $selection['payment_data'] : [];

        $this->enableRequiredStripeVaulting($gateway_id, $order);

        if (! $this->isValidStripeSelection($gateway_id, $payment_data, $order)) {
            $errors->add('arraysubs_stripe_method_not_reusable', $this->getReusableMethodErrorMessage());
        }
    }

    /**
     * Refuse a Store API payment for a renewal waiting for card authentication.
     *
     * Express checkout (Link, Apple Pay, Google Pay, Amazon Pay) pays an order
     * through the Store API, which never runs the Pay form's verification
     * rules. A renewal whose exact PaymentIntent still awaits authentication is
     * completed through that PaymentIntent only: paying it a second way could
     * collect twice. The check runs after WordPress verified the order owner
     * and before the route writes anything, so a refused request changes
     * neither the order nor the customer.
     *
     * @param mixed            $result  Response from an earlier filter, or null.
     * @param \WP_REST_Request $request Current request.
     * @param string           $route   Matched route.
     * @param array            $handler Route handler.
     * @return mixed
     */
    public function rejectStoreApiPaymentForRenewalVerification($result, $request, $route = '', $handler = [])
    {
        unset($route, $handler);

        if (
            null !== $result
            || ! $request instanceof \WP_REST_Request
            || 'POST' !== strtoupper((string) $request->get_method())
        ) {
            return $result;
        }

        $order = $this->getStoreApiOrderFromRoute((string) $request->get_route());
        if (! $order instanceof \WC_Order || ! $this->hasLiveRenewalVerification($order)) {
            return $result;
        }

        return new \WP_Error(
            'arraysubs_renewal_verification_required',
            $this->getRenewalVerificationRequiredMessage(),
            ['status' => 409]
        );
    }

    /**
     * Hide express checkout buttons on automatic renewal order-pay pages.
     *
     * A verification page completes one existing PaymentIntent with the
     * subscription's card, so a wallet would pay the renewal a second way.
     * Any other automatic renewal is paid with the card later renewals use;
     * the Payment Element (which still offers Link) saves it, while the express
     * buttons skip the terms checkbox and overwrite the order's and the
     * customer's billing details with the wallet's.
     *
     * @param mixed $show Whether Woo Stripe shows express checkout on checkout pages.
     * @param mixed $post Current post.
     * @return bool
     */
    public function hideExpressCheckoutOnRenewalPayment($show, $post = null): bool
    {
        unset($post);

        $order = StripeRecurringPaymentPolicy::getContextOrder();
        if (
            $order instanceof \WC_Order
            && 'yes' === (string) $order->get_meta('_is_renewal_order', true)
            && (
                $this->isRenewalActionRoute($order)
                || StripeRecurringPaymentPolicy::isAutomaticRenewalOrder($order)
            )
        ) {
            return false;
        }

        return (bool) $show;
    }

    /**
     * Whether a renewal's PaymentIntent is still waiting for card authentication.
     *
     * Works without the order-pay page context, so the Store API can ask too.
     * A Stripe read failure counts as waiting: refusing a payment is safe,
     * collecting twice is not.
     *
     * @param \WC_Order $order Renewal order.
     * @return bool
     */
    private function hasLiveRenewalVerification(\WC_Order $order): bool
    {
        $intent_id = (string) $order->get_meta('_stripe_intent_id', true);

        if (
            $order->is_paid()
            || 'yes' !== (string) $order->get_meta('_is_renewal_order', true)
            || 'stripe' !== (string) $order->get_meta(ChargeAttemptGuard::META_ATTEMPT_GATEWAY, true)
            || 1 !== preg_match('/^pi_[A-Za-z0-9_]+$/', $intent_id)
            || $intent_id !== (string) $order->get_meta('_arraysubs_payment_action_intent_id', true)
            || ! class_exists('\WC_Stripe_API')
        ) {
            return false;
        }

        try {
            $intent = \WC_Stripe_API::retrieve('payment_intents/' . rawurlencode($intent_id));
        } catch (\Throwable $throwable) {
            return true;
        }

        if (! is_object($intent) || isset($intent->error) || $intent_id !== (string) ($intent->id ?? '')) {
            return true;
        }

        return 'requires_action' === (string) ($intent->status ?? '')
            || $this->intentFailedForAuthentication($intent);
    }

    /**
     * Whether a PaymentIntent failed off-session only because the card needs authentication.
     *
     * Stripe reports this as the error code or, for issuer soft declines, as the
     * decline code. Both are completed on the verification page.
     *
     * @param object $intent Stripe PaymentIntent.
     * @return bool
     */
    private function intentFailedForAuthentication(object $intent): bool
    {
        $error  = $intent->last_payment_error ?? null;
        $status = (string) ($intent->status ?? '');

        // An intent left unconfirmed is completed the same way: confirmed
        // on-session with the bound card.
        return 'requires_confirmation' === $status
            || (
                'requires_payment_method' === $status
                && is_object($error)
                && (
                    'authentication_required' === (string) ($error->code ?? '')
                    || 'authentication_required' === (string) ($error->decline_code ?? '')
                )
            );
    }

    /**
     * Customer-facing reason a renewal must be paid on its verification page.
     *
     * @return string
     */
    private function getRenewalVerificationRequiredMessage(): string
    {
        return __('This renewal payment is waiting for your bank to confirm it. Open the verification link we emailed you, or the Pay button in your account, to complete it with the card on file.', 'arraysubs');
    }

    /**
     * Validate Stripe data on the keyed order-pay route.
     *
     * WooCommerce has already verified its pay nonce and order key before this
     * hook runs. An error notice prevents process_payment() from being called.
     *
     * @param \WC_Order $order Order being paid.
     * @return void
     */
    public function validateOrderPayPaymentMethod($order): void
    {
        if (! $order instanceof \WC_Order) {
            return;
        }

        if ($this->isRenewalActionRoute($order)) {
            if (! $this->isRenewalActionConfirmationContext($order)) {
                wc_add_notice(
                    __('This renewal verification link is no longer available. Please contact support if you need help.', 'arraysubs'),
                    'error'
                );
                return;
            }

            $this->validateRenewalActionPaymentMethod($order);
            return;
        }

        if (! StripeRecurringPaymentPolicy::orderRequiresReusableMethod($order)) {
            return;
        }

        $payment_data = $this->getPostedPaymentData();
        $gateway_id   = sanitize_key((string) (
            $payment_data['payment_method'] ?? $order->get_payment_method()
        ));

        $this->enableRequiredStripeVaulting($gateway_id, $order);

        if (! $this->isValidStripeSelection($gateway_id, $payment_data, $order)) {
            wc_add_notice($this->getReusableMethodErrorMessage(), 'error');
        }
    }

    /**
     * Force Stripe to save reusable payment methods for ArraySubs subscriptions.
     *
     * @param bool     $force_save Current force-save value.
     * @param int|null $order_id   Order ID.
     * @return bool
     */
    public function forceSavePaymentMethod(bool $force_save, $order_id = null): bool
    {
        if ($force_save || ! StripeAvailability::isAvailable()) {
            return $force_save;
        }

        if (! empty($order_id)) {
            $order = wc_get_order(absint($order_id));
            return StripeRecurringPaymentPolicy::orderRequiresReusableMethod($order);
        }

        return $this->cartCheckoutContextRequiresReusableMethod();
    }

    /**
     * Ensure PaymentIntent create/update requests request off-session reuse.
     *
     * @param array     $request         Request body.
     * @param \WC_Order $order           Order object.
     * @param mixed     $prepared_source Prepared source data.
     * @param bool      $is_setup_intent Whether this request creates a SetupIntent.
     * @return array
     */
    public function forceIntentOffSessionSetup(array $request, $order, $prepared_source = null, bool $is_setup_intent = false): array
    {
        if (! $order instanceof \WC_Order) {
            return $request;
        }

        // Automatic renewal invoices are deliberately not classified as a
        // new subscription checkout. Their exact customer-action retry still
        // needs the existing-intent compatibility path below.
        if (! $is_setup_intent && ! array_key_exists('amount', $request)) {
            return $this->addRenewalActionConfirmationReturnUrl($request, $order);
        }

        if (! StripeRecurringPaymentPolicy::orderRequiresReusableMethod($order)) {
            return $request;
        }

        $this->assertCurrentStripeSelectionIsReusable((string) $order->get_payment_method(), $order);

        $request = $this->filterRequestPaymentMethodTypes(
            $request,
            $order,
            $this->currentRequestUsesSavedToken($order)
        );

        if (! $is_setup_intent) {
            $request = $this->applyOffSessionSetup($request);
        }

        $request['metadata']['save_payment_method']       = 'true';
        $request['metadata']['arraysubs_subscription_cart'] = 'true';

        return $request;
    }

    /**
     * Supply the redirect fallback required to confirm an existing renewal PI.
     *
     * Older automatic renewal PaymentIntents can have Stripe automatic payment
     * methods enabled. Stripe requires a return_url when those intents are
     * confirmed on-session, even when the customer selected a saved card. Keep
     * this compatibility path bound to the exact pending ArraySubs action
     * intent so ordinary checkouts and unrelated order-pay requests are never
     * changed.
     *
     * @param array     $request Stripe confirmation request.
     * @param \WC_Order $order   Renewal order.
     * @return array
     */
    private function addRenewalActionConfirmationReturnUrl(array $request, \WC_Order $order): array
    {
        if (! $this->isRenewalActionConfirmationContext($order)) {
            return $request;
        }

        if (! empty($request['return_url'])) {
            return $request;
        }

        $request['return_url'] = $this->getRenewalActionReturnUrl($order);
        $this->renewalActionConfirmations[$order->get_id()] = (string) $order->get_meta('_stripe_intent_id', true);

        return $request;
    }

    /**
     * Build the official Stripe return URL for the exact renewal order.
     *
     * @param \WC_Order $order Renewal order.
     * @return string
     */
    private function getRenewalActionReturnUrl(\WC_Order $order): string
    {
        $gateway    = StripeRecurringPaymentPolicy::getMainGateway();
        $return_url = $gateway
            ? $gateway->get_return_url($order)
            : $order->get_checkout_order_received_url();

        return wp_sanitize_redirect(
            esc_url_raw(
                add_query_arg(
                    [
                        'order_id'            => $order->get_id(),
                        'wc_payment_method'   => 'stripe',
                        '_wpnonce'            => wp_create_nonce('wc_stripe_process_redirect_order_nonce'),
                        'save_payment_method' => 'no',
                        'pay_for_order'       => 'yes',
                    ],
                    $return_url
                )
            )
        );
    }

    /**
     * Recognize the signed renewal-action route before lifecycle authorization.
     *
     * Keeping route recognition separate makes corrupted, canceled, expired,
     * or pending-cancellation links fail closed instead of falling through to
     * Woo Stripe's ordinary order-pay handler.
     *
     * @param \WC_Order $order Renewal order.
     * @return bool
     */
    private function isRenewalActionRoute(\WC_Order $order): bool
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- WooCommerce verifies the keyed order-pay request before this payment hook.
        $confirmation = isset($_GET['wc-stripe-confirmation']) && is_scalar($_GET['wc-stripe-confirmation'])
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- See above.
            ? sanitize_text_field(wp_unslash((string) $_GET['wc-stripe-confirmation']))
            : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- WooCommerce validates this order key before processing payment; it is also required for read-only page filtering.
        $order_key = isset($_GET['key']) && is_scalar($_GET['key'])
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- See above.
            ? wc_clean(wp_unslash((string) $_GET['key']))
            : '';
        $is_order_pay    = function_exists('is_wc_endpoint_url')
            && is_wc_endpoint_url('order-pay')
            && absint(get_query_var('order-pay')) === $order->get_id();
        $order_key_valid = '' !== $order_key && hash_equals((string) $order->get_order_key(), $order_key);

        if (! $is_order_pay || ! $order_key_valid) {
            return false;
        }

        if (
            'yes' !== (string) $order->get_meta('_is_renewal_order', true)
            || ! StripeDelegate::ownsGatewayId((string) $order->get_payment_method())
        ) {
            return false;
        }

        // The emailed verification URL carries the explicit marker, but
        // WooCommerce also exposes its own My Account > Orders > Pay link.
        // That ordinary link omits the marker. Inspect both sides of the exact
        // order/subscription binding so an interrupted save cannot fall through
        // to Woo Stripe's generic handler and create a second PaymentIntent.
        // Partial or corrupted markers deliberately enter the guarded route and
        // fail closed in isRenewalActionConfirmationContext().
        $subscription_id = $this->getRenewalActionSubscriptionId($order);
        if ($subscription_id > 0) {
            clean_post_cache($subscription_id);
            wp_cache_delete($subscription_id, 'post_meta');
        }

        $has_action_context = '' !== (string) $order->get_meta('_arraysubs_payment_action_intent_id', true)
            || '' !== (string) $order->get_meta('_arraysubs_payment_action_url', true)
            || '' !== (string) $order->get_meta('_arraysubs_payment_action_required_at', true)
            || '' !== (string) $order->get_meta('_arraysubs_stripe_retiring_authentication_intent_id', true)
            || $this->subscriptionActionContextNamesOrder($subscription_id, $order);

        return '1' === $confirmation || $has_action_context;
    }

    /**
     * Whether the subscription's verification markers belong to this order.
     *
     * The subscription keeps only the latest verification link. Markers that
     * name another renewal's link or PaymentIntent say nothing about this order,
     * so they must not lock its Pay page.
     *
     * @param int       $subscription_id Linked subscription ID, or 0.
     * @param \WC_Order $order           Renewal order.
     * @return bool
     */
    private function subscriptionActionContextNamesOrder(int $subscription_id, \WC_Order $order): bool
    {
        if ($subscription_id <= 0) {
            return false;
        }

        $subscription_url    = (string) get_post_meta($subscription_id, '_arraysubs_payment_action_url', true);
        $subscription_intent = (string) get_post_meta($subscription_id, '_arraysubs_payment_action_intent_id', true);

        if ('' !== $subscription_url) {
            $expected_url = esc_url_raw(
                add_query_arg('wc-stripe-confirmation', 1, $order->get_checkout_payment_url(false))
            );

            if (arraysubs_site_urls_match($expected_url, $subscription_url)) {
                return true;
            }
        }

        if ('' === $subscription_intent) {
            return false;
        }

        $order_intents = array_filter([
            (string) $order->get_meta('_stripe_intent_id', true),
            (string) $order->get_meta('_arraysubs_pending_transaction_id', true),
            ChargeAttemptGuard::attemptResult($order),
        ]);

        return in_array($subscription_intent, $order_intents, true);
    }

    /**
     * Verify the exact, keyed customer-action retry context.
     *
     * @param \WC_Order $order Renewal order.
     * @return bool
     */
    private function isRenewalActionConfirmationContext(\WC_Order $order): bool
    {
        if (
            ! $this->isRenewalActionRoute($order)
            || $order->is_paid()
        ) {
            return false;
        }

        $intent_id        = (string) $order->get_meta('_stripe_intent_id', true);
        $order_action_url = (string) $order->get_meta('_arraysubs_payment_action_url', true);
        $expected_url     = esc_url_raw(
            add_query_arg(
                'wc-stripe-confirmation',
                1,
                $order->get_checkout_payment_url(false)
            )
        );
        if (
            'stripe' !== (string) $order->get_meta(ChargeAttemptGuard::META_ATTEMPT_GATEWAY, true)
            || ! ChargeAttemptGuard::hasOpenAttempt($order)
            || 1 !== preg_match('/^pi_[A-Za-z0-9_]+$/', $intent_id)
            || $intent_id !== (string) $order->get_meta(ChargeAttemptGuard::META_ATTEMPT_RESULT, true)
            || $intent_id !== (string) $order->get_meta('_arraysubs_payment_action_intent_id', true)
            || $intent_id !== (string) $order->get_meta('_arraysubs_pending_transaction_id', true)
            || '' === (string) $order->get_meta('_arraysubs_payment_action_required_at', true)
            || '' === $order_action_url
            || ! arraysubs_site_urls_match($expected_url, $order_action_url)
        ) {
            return false;
        }

        $subscription_id = $this->getRenewalActionSubscriptionId($order);
        if ($subscription_id <= 0) {
            return false;
        }

        clean_post_cache($subscription_id);
        wp_cache_delete($subscription_id, 'post_meta');

        $subscription_action_url = (string) get_post_meta(
            $subscription_id,
            '_arraysubs_payment_action_url',
            true
        );

        if (
            $order->get_id() !== absint(get_post_meta($subscription_id, '_pending_renewal_order_id', true))
            || ! hash_equals(
                $intent_id,
                (string) get_post_meta($subscription_id, '_arraysubs_payment_action_intent_id', true)
            )
            || '' === $subscription_action_url
            || ! hash_equals($order_action_url, $subscription_action_url)
        ) {
            return false;
        }

        return ! $order->is_paid()
            && '1' !== (string) get_post_meta($subscription_id, '_waiting_cancellation', true)
            && in_array(
                (string) get_post_status($subscription_id),
                ['arraysubs-active', 'arraysubs-trial', 'arraysubs-on-hold'],
                true
            );
    }

    /**
     * Resolve the only subscription linked to a renewal action order.
     *
     * @param \WC_Order $order Renewal order.
     * @return int
     */
    private function getRenewalActionSubscriptionId(\WC_Order $order): int
    {
        $linked_ids = array_values(array_unique(array_map(
            'absint',
            PaymentMetaNormalizer::findSubscriptionIdsForOrder($order->get_id())
        )));

        return 1 === count($linked_ids) ? (int) reset($linked_ids) : 0;
    }

    /**
     * Validate the exact saved-card retry and current provider state.
     *
     * @param \WC_Order $order Renewal order.
     * @return void
     */
    private function validateRenewalActionPaymentMethod(\WC_Order $order): void
    {
        $payment_data = $this->getPostedPaymentData();
        $gateway_id   = sanitize_key((string) ($payment_data['payment_method'] ?? ''));
        $subscription_id = $this->getRenewalActionSubscriptionId($order);
        $expected_pm     = $subscription_id > 0
            ? (string) get_post_meta($subscription_id, '_gateway_payment_method_id', true)
            : '';

        if (self::BOUND_PAYMENT_METHOD_TOKEN === $this->getSelectedTokenValue('stripe', $payment_data)) {
            $valid_selection = 'stripe' === $gateway_id
                && $this->isBoundPaymentMethodSelectionValid($order, $payment_data, $expected_pm);
        } else {
            $selected_token  = $this->getValidatedSavedToken($payment_data, $order);
            $valid_selection = 'stripe' === $gateway_id
                && $this->isValidStripeSelection('stripe', $payment_data, $order)
                && $selected_token instanceof \WC_Payment_Token
                && '' !== $expected_pm
                && $expected_pm === (string) $selected_token->get_token();
        }

        if (! $valid_selection) {
            wc_add_notice(
                __('Use the saved Stripe payment method shown for this renewal verification.', 'arraysubs'),
                'error'
            );
            return;
        }

        $intent = $this->getBoundRenewalActionIntent($order);
        if (! $intent) {
            wc_add_notice(
                __('We could not safely verify this renewal payment. Please refresh the link or contact support.', 'arraysubs'),
                'error'
            );
            return;
        }

        if (
            'requires_action' !== (string) ($intent->status ?? '')
            && ! $this->intentFailedForAuthentication($intent)
        ) {
            wc_add_notice(
                __('This renewal payment is no longer awaiting card authentication. Refresh the page before trying again.', 'arraysubs'),
                'error'
            );
            return;
        }

        $this->validatedRenewalActionIntents[$order->get_id()] = $intent;
        $this->validatedRenewalActionPaymentMethods[$order->get_id()] = $expected_pm;
    }

    /**
     * Validate the token-free choice of the subscription's own card.
     *
     * Only the order's own signed-in customer may use it, nothing else may be
     * posted with it, and Stripe must confirm the bound card is still attached
     * to the customer and reusable.
     *
     * @param \WC_Order $order        Renewal order.
     * @param array     $payment_data Posted payment data.
     * @param string    $expected_pm  The subscription's bound PaymentMethod.
     * @return bool
     */
    private function isBoundPaymentMethodSelectionValid(\WC_Order $order, array $payment_data, string $expected_pm): bool
    {
        if (
            '' === $expected_pm
            || ! is_user_logged_in()
            || get_current_user_id() !== (int) $order->get_customer_id()
        ) {
            return false;
        }

        foreach (['wc-stripe-payment-method', 'wc-stripe-confirmation-token', 'wc_stripe_checkout_session_id', 'express_payment_type'] as $key) {
            if ('' !== (string) ($payment_data[$key] ?? '')) {
                return false;
            }
        }

        $details = $this->resolveStripePaymentMethodDetails($expected_pm);

        return null !== $details
            && $details['attached']
            && $this->isStripeCredentialCustomerCompatible($details, $order, false)
            && StripeRecurringPaymentPolicy::isReusablePaymentType($details['type']);
    }

    /**
     * Let the verification page list the subscription's card.
     *
     * Woo Stripe lists saved cards only when the store allows them. The
     * verification page always needs the subscription's own card, so this
     * request lists it regardless; the merchant setting is not changed.
     *
     * @param mixed $order Order being paid.
     * @return void
     */
    public function prepareRenewalVerificationPaymentFields($order): void
    {
        if (! $order instanceof \WC_Order || ! $this->isRenewalActionConfirmationContext($order)) {
            return;
        }

        $gateway = StripeRecurringPaymentPolicy::getMainGateway();
        if (! $gateway || ! property_exists($gateway, 'saved_cards')) {
            return;
        }

        $property = new \ReflectionProperty($gateway, 'saved_cards');
        if ($property->isPublic()) {
            $gateway->saved_cards = true;
        }
    }

    /**
     * Offer exactly the subscription's card on the verification page.
     *
     * The page confirms the existing renewal PaymentIntent with the bound
     * card, so it lists that card alone (as its WooCommerce token when one
     * exists, otherwise as the bound card itself) and hides the new-card form,
     * which this page cannot accept.
     *
     * @param string $html    Saved payment methods markup.
     * @param mixed  $gateway Payment gateway.
     * @return string
     */
    public function renderRenewalVerificationSavedMethod($html, $gateway): string
    {
        $order = StripeRecurringPaymentPolicy::getContextOrder();
        if (
            ! $gateway instanceof \WC_Payment_Gateway
            || 'stripe' !== $gateway->id
            || ! $order instanceof \WC_Order
            || ! is_user_logged_in()
            || get_current_user_id() !== (int) $order->get_customer_id()
            || ! $this->isRenewalActionConfirmationContext($order)
        ) {
            return (string) $html;
        }

        $subscription_id = $this->getRenewalActionSubscriptionId($order);
        $bound_pm        = (string) get_post_meta($subscription_id, '_gateway_payment_method_id', true);
        if ('' === $bound_pm) {
            return (string) $html;
        }

        $value = self::BOUND_PAYMENT_METHOD_TOKEN;
        foreach ($gateway->get_tokens() as $token) {
            if ($token instanceof \WC_Payment_Token && $bound_pm === (string) $token->get_token()) {
                $value = (string) $token->get_id();
                break;
            }
        }

        $display = PaymentMethodCoordinator::getDisplayData($subscription_id);
        $label   = (string) ($display['title'] ?? '') ?: __('The card on file for this subscription', 'arraysubs');

        return sprintf(
            '<ul class="woocommerce-SavedPaymentMethods wc-saved-payment-methods" data-count="1">
				<li class="woocommerce-SavedPaymentMethods-token">
					<input id="wc-stripe-payment-token-%1$s" type="radio" name="wc-stripe-payment-token" value="%1$s" style="width:auto;" class="woocommerce-SavedPaymentMethods-tokenInput" checked="checked" />
					<label for="wc-stripe-payment-token-%1$s">%2$s</label>
				</li>
				<li class="woocommerce-SavedPaymentMethods-new" hidden>
					<input id="wc-stripe-payment-token-new" type="radio" name="wc-stripe-payment-token" value="new" style="width:auto;" class="woocommerce-SavedPaymentMethods-tokenInput" />
					<label for="wc-stripe-payment-token-new">%3$s</label>
				</li>
			</ul>',
            esc_attr($value),
            esc_html($label),
            esc_html__('Use a new payment method', 'arraysubs')
        );
    }

    /**
     * Resume an already-confirmed intent instead of allowing a second PI.
     *
     * @param \WC_Order $order Renewal order.
     * @return void
     */
    public function resumeExistingRenewalAction($order): void
    {
        if (
            ! $order instanceof \WC_Order
            || ! $this->isRenewalActionConfirmationContext($order)
            || wc_notice_count('error') > 0
        ) {
            return;
        }

        $intent = $this->validatedRenewalActionIntents[$order->get_id()] ?? null;
        if (! is_object($intent)) {
            wc_add_notice(
                __('We could not safely resume card authentication. Please refresh the link or contact support.', 'arraysubs'),
                'error'
            );
            return;
        }

        $status = (string) ($intent->status ?? '');
        if ($this->intentFailedForAuthentication($intent)) {
            $payment_method_id = $this->validatedRenewalActionPaymentMethods[$order->get_id()] ?? '';
            $intent            = $this->confirmBoundRenewalActionIntent($order, $intent, $payment_method_id);
            if (! is_object($intent)) {
                wc_add_notice(
                    __('We could not safely resume payment authentication. Please try again or contact support.', 'arraysubs'),
                    'error'
                );
                return;
            }

            $status = (string) ($intent->status ?? '');
        }

        if (in_array($status, ['succeeded', 'processing', 'requires_capture'], true)) {
            $completion_url = $this->getRenewalCompletionReturnUrl($order, $intent);
            if ('' === $completion_url) {
                wc_add_notice(
                    __('We could not safely finish this renewal payment. Please refresh the page or contact support.', 'arraysubs'),
                    'error'
                );
                return;
            }

            wp_safe_redirect($completion_url, 303, 'ArraySubs');
            exit;
        }

        if ('requires_action' !== $status) {
            wc_add_notice(
                __('This renewal payment cannot be retried in its current state. Refresh the page before trying again.', 'arraysubs'),
                'error'
            );
            return;
        }

        $redirect = $this->getRenewalActionRedirect($order, $intent);
        if ('' === $redirect) {
            wc_add_notice(
                __('We could not safely resume card authentication. Please refresh the link or contact support.', 'arraysubs'),
                'error'
            );
            return;
        }

        $this->markRenewalActionAwaitingRedirect($order);

        wp_redirect($redirect, 303, 'ArraySubs'); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- Exact URL came from the validated Stripe PI or the local keyed order URL.
        exit;
    }

    /**
     * Set the official Stripe action flags for the exact existing intent.
     *
     * @param \WC_Order $order Renewal order.
     * @return void
     */
    private function markRenewalActionAwaitingRedirect(\WC_Order $order): void
    {
        if (! class_exists('\WC_Stripe_Order_Helper')) {
            return;
        }

        $order_helper = \WC_Stripe_Order_Helper::get_instance();
        $order_helper->set_payment_awaiting_action($order, false);
        $order_helper->update_stripe_upe_waiting_for_redirect($order, true);
        $order->save();
    }

    /**
     * Confirm one exact provider-bound renewal intent on-session.
     *
     * This bypasses Woo Stripe's generic order-pay intent selection, which may
     * replace a card-only renewal intent when Link is enabled. The deterministic
     * key makes a timeout retry resolve the same confirmation operation.
     *
     * @param \WC_Order $order             Renewal order.
     * @param object    $intent            Validated Stripe PaymentIntent.
     * @param string    $payment_method_id Exact saved PaymentMethod ID.
     * @return object|null
     */
    private function confirmBoundRenewalActionIntent(
        \WC_Order $order,
        object $intent,
        string $payment_method_id
    ): ?object {
        if (
            ! class_exists('\WC_Stripe_API')
            || 1 !== preg_match('/^pi_[A-Za-z0-9_]+$/', (string) ($intent->id ?? ''))
            || 1 !== preg_match('/^(?:pm|src)_[A-Za-z0-9_]+$/', $payment_method_id)
        ) {
            return null;
        }

        $intent_id  = (string) $intent->id;
        $return_url = $this->getRenewalActionReturnUrl($order);
        if ('' === $return_url) {
            return null;
        }

        $request = [
            'return_url'     => $return_url,
            'use_stripe_sdk' => 'true',
        ];
        if (str_starts_with($payment_method_id, 'src_')) {
            $request['source'] = $payment_method_id;
        } else {
            $request['payment_method'] = $payment_method_id;
        }
        $idempotency_key = sprintf(
            'arraysubs-renewal-confirm-%d-%s-%s',
            $order->get_id(),
            $intent_id,
            substr(hash('sha256', wp_json_encode($request)), 0, 16)
        );
        $idempotency_filter = static function ($key, $filtered_request) use ($request, $idempotency_key) {
            return is_array($filtered_request)
                && $request === array_intersect_key($filtered_request, $request)
                ? $idempotency_key
                : $key;
        };

        add_filter('wc_stripe_idempotency_key', $idempotency_filter, 99, 2);
        try {
            \WC_Stripe_API::request(
                $request,
                'payment_intents/' . rawurlencode($intent_id) . '/confirm'
            );
        } catch (\Throwable $throwable) {
            // A transport timeout may happen after Stripe accepted the exact
            // operation, so the authoritative read below decides what is safe.
        } finally {
            remove_filter('wc_stripe_idempotency_key', $idempotency_filter, 99);
        }

        $confirmed_intent = $this->getBoundRenewalActionIntent($order);
        if (! is_object($confirmed_intent) || $intent_id !== (string) ($confirmed_intent->id ?? '')) {
            return null;
        }

        return $confirmed_intent;
    }

    /**
     * Build the local official-Stripe completion dispatcher URL.
     *
     * @param \WC_Order $order  Renewal order.
     * @param object    $intent Confirmed PaymentIntent.
     * @return string
     */
    private function getRenewalCompletionReturnUrl(\WC_Order $order, object $intent): string
    {
        $intent_id     = (string) ($intent->id ?? '');
        $client_secret = (string) ($intent->client_secret ?? '');
        if (
            1 !== preg_match('/^pi_[A-Za-z0-9_]+$/', $intent_id)
            || ! str_starts_with($client_secret, $intent_id . '_secret_')
        ) {
            return '';
        }

        return wp_sanitize_redirect(
            esc_url_raw(
                add_query_arg(
                    [
                        'payment_intent'               => $intent_id,
                        'payment_intent_client_secret' => $client_secret,
                    ],
                    $this->getRenewalActionReturnUrl($order)
                )
            )
        );
    }

    /**
     * Retrieve and authorize the one provider intent bound to this renewal.
     *
     * @param \WC_Order $order Renewal order.
     * @return object|null
     */
    private function getBoundRenewalActionIntent(\WC_Order $order): ?object
    {
        if (! class_exists('\WC_Stripe_API')) {
            return null;
        }

        $intent_id = (string) $order->get_meta('_stripe_intent_id', true);
        try {
            $intent = \WC_Stripe_API::retrieve('payment_intents/' . rawurlencode($intent_id));
        } catch (\Throwable $throwable) {
            return null;
        }

        if (
            ! is_object($intent)
            || isset($intent->error)
            || $intent_id !== (string) ($intent->id ?? '')
            || 'payment_intent' !== (string) ($intent->object ?? '')
        ) {
            return null;
        }

        $metadata         = is_object($intent->metadata ?? null)
            ? get_object_vars($intent->metadata)
            : (array) ($intent->metadata ?? []);
        $subscription_id  = absint($metadata['subscription_id'] ?? 0);
        $linked_ids       = PaymentMetaNormalizer::findSubscriptionIdsForOrder($order->get_id());
        $client_secret    = (string) ($intent->client_secret ?? '');
        $expected_pm      = (string) get_post_meta($subscription_id, '_gateway_payment_method_id', true);
        $expected_customer = (string) get_post_meta($subscription_id, '_gateway_customer_id', true);
        $remote_pm        = $intent->payment_method ?? '';

        if (is_object($remote_pm)) {
            $remote_pm = (string) ($remote_pm->id ?? '');
        }
        if ('' === (string) $remote_pm && isset($intent->last_payment_error->payment_method)) {
            $failed_pm = $intent->last_payment_error->payment_method;
            $remote_pm = is_object($failed_pm)
                ? (string) ($failed_pm->id ?? '')
                : (string) $failed_pm;
        }

        $remote_customer = $this->normalizeStripeCustomerId($intent->customer ?? '');
        $expected_amount = class_exists('\WC_Stripe_Helper')
            ? \WC_Stripe_Helper::get_stripe_amount($order->get_total(), $order->get_currency())
            : null;

        if (
            $order->get_id() !== absint($metadata['order_id'] ?? 0)
            || 'true' !== strtolower((string) ($metadata['renewal'] ?? ''))
            || ! in_array($subscription_id, $linked_ids, true)
            || ! str_starts_with($client_secret, $intent_id . '_secret_')
            || '' === $expected_pm
            || $expected_pm !== (string) $remote_pm
            || '' === $expected_customer
            || $expected_customer !== $remote_customer
            || null === $expected_amount
            || (int) $expected_amount !== (int) ($intent->amount ?? -1)
            || strtolower($order->get_currency()) !== strtolower((string) ($intent->currency ?? ''))
            || ! arraysubs_is_this_site_url((string) ($metadata['site_url'] ?? ''))
        ) {
            return null;
        }

        return $intent;
    }

    /**
     * Resolve the provider or local Stripe.js continuation for one exact PI.
     *
     * @param \WC_Order $order  Renewal order.
     * @param object    $intent Stripe PaymentIntent.
     * @return string
     */
    private function getRenewalActionRedirect(\WC_Order $order, object $intent): string
    {
        $next_action = $intent->next_action ?? null;
        if (
            is_object($next_action)
            && 'redirect_to_url' === (string) ($next_action->type ?? '')
            && isset($next_action->redirect_to_url->url)
        ) {
            $next_url = esc_url_raw((string) $next_action->redirect_to_url->url);
            $host     = strtolower((string) wp_parse_url($next_url, PHP_URL_HOST));

            if (
                'https' === wp_parse_url($next_url, PHP_URL_SCHEME)
                && ('stripe.com' === $host || str_ends_with($host, '.stripe.com'))
            ) {
                return $next_url;
            }
        }

        if (! is_object($next_action) || 'use_stripe_sdk' !== (string) ($next_action->type ?? '')) {
            return '';
        }

        $intent_id     = (string) ($intent->id ?? '');
        $client_secret = (string) ($intent->client_secret ?? '');
        if (! str_starts_with($client_secret, $intent_id . '_secret_')) {
            return '';
        }

        $action_url = add_query_arg(
            'wc-stripe-confirmation',
            1,
            $order->get_checkout_payment_url(false)
        );

        return $action_url . sprintf(
            '#wc-stripe-confirm-pi:%d:%s:%s',
            $order->get_id(),
            $client_secret,
            wp_create_nonce('wc_stripe_update_order_status_nonce')
        );
    }

    /**
     * Correct Woo Stripe's wallet redirect classification for legacy renewal PIs.
     *
     * Older ArraySubs renewal intents inherited every dashboard-enabled payment
     * type. Woo Stripe sees one of those unused wallet types and emits a wallet
     * hash even though this exact attempt uses a saved card. Resolve the same
     * provider-bound intent and return its real next action; never create or
     * substitute another PaymentIntent.
     *
     * @param array $result   WooCommerce payment result.
     * @param int   $order_id Order ID.
     * @return array
     */
    public function normalizeRenewalActionPaymentResult(array $result, int $order_id): array
    {
        $order    = wc_get_order($order_id);
        $redirect = (string) ($result['redirect'] ?? '');

        if (
            'success' !== (string) ($result['result'] ?? '')
            || ! $order instanceof \WC_Order
            || ! $this->isRenewalActionConfirmationContext($order)
        ) {
            return $result;
        }

        $intent_id = (string) $order->get_meta('_stripe_intent_id', true);
        if (($this->renewalActionConfirmations[$order_id] ?? '') !== $intent_id) {
            return $result;
        }

        $payment_data = $this->getPostedPaymentData();
        if ('stripe' !== sanitize_key((string) ($payment_data['payment_method'] ?? ''))) {
            return $result;
        }

        $intent = $this->getBoundRenewalActionIntent($order);
        if (! $intent || 'requires_action' !== (string) ($intent->status ?? '')) {
            return $result;
        }

        $client_secret = (string) ($intent->client_secret ?? '');
        $wallet_pattern = sprintf(
            '/^#wc-stripe-wallet-%d:card:payment_intent:%s:[^:]+:[A-Za-z0-9_-]+$/',
            $order_id,
            preg_quote($client_secret, '/')
        );
        if (1 !== preg_match($wallet_pattern, $redirect)) {
            return $result;
        }

        $next_redirect = $this->getRenewalActionRedirect($order, $intent);
        if ('' !== $next_redirect) {
            $result['redirect'] = $next_redirect;
        }

        return $result;
    }

    /**
     * Last-resort official Stripe request body fallback.
     *
     * @param array  $request Request body.
     * @param string $api     Stripe API endpoint.
     * @return array
     */
    public function forceRequestBodyOffSessionSetup(array $request, string $api): array
    {
        if (1 === preg_match('#^payment_intents/[^/]+/confirm$#', $api)) {
            return $request;
        }

        if (! $this->isSupportedStripeEndpoint($api)) {
            return $request;
        }

        $order          = StripeRecurringPaymentPolicy::getRequestOrder($request);
        $marked_request = $this->isMarkedArraySubsStripeRequest($request);
        $pre_order      = $this->isStripePreOrderCheckoutRequest($api);

        if (! $marked_request && ! $pre_order) {
            return $request;
        }

        $requires_reusable = $order instanceof \WC_Order
            ? StripeRecurringPaymentPolicy::orderRequiresReusableMethod($order)
            : ($pre_order && StripeRecurringPaymentPolicy::cartRequiresReusableMethod());

        if (! $requires_reusable) {
            return $request;
        }

        if (0 === strpos($api, 'checkout/sessions')) {
            throw new \Exception($this->getReusableMethodErrorMessage());
        }

        if ($order instanceof \WC_Order) {
            $this->assertCurrentStripeSelectionIsReusable(
                (string) $order->get_payment_method(),
                $order
            );
        }

        $request = $this->filterRequestPaymentMethodTypes(
            $request,
            $order,
            $order instanceof \WC_Order && $this->currentRequestUsesSavedToken($order)
        );

        if (0 === strpos($api, 'payment_intents')) {
            $request = $this->applyOffSessionSetup($request);
        }

        $request['metadata']['save_payment_method'] = 'true';
        $request['metadata']['arraysubs_subscription_cart'] = 'true';

        return $request;
    }

    /**
     * Reject a non-reusable Stripe selection before an API request is sent.
     *
     * @param string         $fallback_gateway Gateway recorded on the order.
     * @param \WC_Order|null $order            Exact checkout order.
     * @return void
     * @throws \Exception When the selected Stripe method is not reusable.
     */
    private function assertCurrentStripeSelectionIsReusable(string $fallback_gateway = '', ?\WC_Order $order = null): void
    {
        $payment_data = $this->getPostedPaymentData();
        $gateway_id   = sanitize_key((string) ($payment_data['payment_method'] ?? $fallback_gateway));

        if ('' === $gateway_id && $this->hasExplicitStripeType($payment_data)) {
            $gateway_id = 'stripe';
        }

        if (! $this->isValidStripeSelection($gateway_id, $payment_data, $order)) {
            throw new \Exception($this->getReusableMethodErrorMessage());
        }
    }

    /**
     * Remove unknown/non-reusable method types from a Stripe API request.
     *
     * @param array          $request           Stripe API request.
     * @param \WC_Order|null $order             Exact checkout order.
     * @param bool           $allow_saved_token Whether a validated saved token is used.
     * @return array
     * @throws \Exception When no requested method can be reused.
     */
    private function filterRequestPaymentMethodTypes(
        array $request,
        ?\WC_Order $order = null,
        bool $allow_saved_token = false
    ): array
    {
        if (! isset($request['payment_method_types']) || ! is_array($request['payment_method_types'])) {
            return $request;
        }

        $requested_types = array_values(array_unique(array_filter(array_map(
            'sanitize_key',
            $request['payment_method_types']
        ))));

        if ([] === $requested_types) {
            return $request;
        }

        $allowed_types  = $allow_saved_token
            ? StripeRecurringPaymentPolicy::getReusablePaymentTypes()
            : StripeRecurringPaymentPolicy::getAvailableReusablePaymentTypes($order);
        $reusable_types = array_values(array_intersect($requested_types, $allowed_types));

        if ([] === $reusable_types) {
            throw new \Exception($this->getReusableMethodErrorMessage());
        }

        $request['payment_method_types'] = $reusable_types;

        return $request;
    }

    /**
     * Apply Stripe's off-session reuse shape without corrupting ConfirmationTokens.
     *
     * @param array $request Stripe PaymentIntent request.
     * @return array
     */
    private function applyOffSessionSetup(array $request): array
    {
        if (empty($request['confirmation_token'])) {
            $request['setup_future_usage'] = 'off_session';
            return $request;
        }

        unset($request['setup_future_usage']);

        $payment_types = isset($request['payment_method_types']) && is_array($request['payment_method_types'])
            ? $request['payment_method_types']
            : [];

        if ([] === $payment_types) {
            throw new \Exception($this->getReusableMethodErrorMessage());
        }

        if (! isset($request['payment_method_options']) || ! is_array($request['payment_method_options'])) {
            $request['payment_method_options'] = [];
        }

        foreach ($payment_types as $payment_type) {
            $payment_type = sanitize_key((string) $payment_type);
            if ('' === $payment_type) {
                continue;
            }

            if (
                ! isset($request['payment_method_options'][$payment_type])
                || ! is_array($request['payment_method_options'][$payment_type])
            ) {
                $request['payment_method_options'][$payment_type] = [];
            }

            $request['payment_method_options'][$payment_type]['setup_future_usage'] = 'off_session';
        }

        return $request;
    }

    /**
     * Check whether an API endpoint can carry payment reuse parameters.
     *
     * @param string $api Stripe API endpoint.
     * @return bool
     */
    private function isSupportedStripeEndpoint(string $api): bool
    {
        return in_array($api, ['payment_intents', 'setup_intents', 'checkout/sessions'], true);
    }

    /**
     * Check whether a Stripe body was already marked by the exact order hook.
     *
     * @param array $request Stripe API request body.
     * @return bool
     */
    private function isMarkedArraySubsStripeRequest(array $request): bool
    {
        $metadata = isset($request['metadata']) && is_array($request['metadata'])
            ? $request['metadata']
            : [];

        return 'true' === (string) ($metadata['arraysubs_subscription_cart'] ?? '');
    }

    /**
     * Check for Woo Stripe's exact pre-order intent/session AJAX endpoints.
     *
     * This is the only safe place for the global Stripe request filter to use
     * cart state. My Account and order-pay requests must never inherit policy
     * from an unrelated cart held in the same customer session.
     *
     * @param string $api Stripe API endpoint.
     * @return bool
     */
    private function isStripePreOrderCheckoutRequest(string $api): bool
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The owning Stripe AJAX handler verifies its nonce.
        $wc_ajax = isset($_GET['wc-ajax']) && is_scalar($_GET['wc-ajax'])
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The owning Stripe AJAX handler verifies its nonce.
            ? sanitize_key(wp_unslash((string) $_GET['wc-ajax']))
            : '';

        if ('checkout/sessions' === $api) {
            return 'wc_stripe_create_checkout_session' === $wc_ajax;
        }

        if ('payment_intents' === $api) {
            return 'wc_stripe_create_payment_intent' === $wc_ajax;
        }

        return false;
    }

    /**
     * Check only the actual checkout/order-pay page represented by this request.
     *
     * Feature-flag filters can run while Woo Stripe constructs gateways, before
     * WooCommerce has initialized a cart. Runtime parameter filtering remains
     * the authoritative backstop once checkout context is available.
     *
     * @return bool
     */
    private function checkoutPageRequiresReusableMethod(): bool
    {
        if (! function_exists('is_checkout') || ! is_checkout()) {
            return false;
        }

        return $this->cartCheckoutContextRequiresReusableMethod();
    }

    /**
     * Check only an actual cart, checkout, or exact order-pay context.
     *
     * @return bool
     */
    private function cartCheckoutContextRequiresReusableMethod(): bool
    {
        if (function_exists('is_wc_endpoint_url') && is_wc_endpoint_url('order-pay')) {
            $order = StripeRecurringPaymentPolicy::getContextOrder();

            // A verification page confirms the existing PaymentIntent with the
            // saved card; it has its own rules and must not switch to the
            // new-card saving flow.
            return $order instanceof \WC_Order
                && ! $this->isRenewalActionRoute($order)
                && StripeRecurringPaymentPolicy::orderRequiresReusableMethod($order);
        }

        $is_cart     = function_exists('is_cart') && is_cart();
        $is_checkout = function_exists('is_checkout') && is_checkout();

        if (! $is_cart && ! $is_checkout) {
            return false;
        }

        if (
            function_exists('is_wc_endpoint_url')
            && (
                is_wc_endpoint_url('order-received')
                || is_wc_endpoint_url('add-payment-method')
            )
        ) {
            return false;
        }

        return StripeRecurringPaymentPolicy::cartRequiresReusableMethod();
    }

    /**
     * Check the exact frontend context represented by Stripe runtime params.
     *
     * @param array $params Stripe JavaScript parameters.
     * @return bool
     */
    private function runtimeParamsRequireReusableMethod(array $params): bool
    {
        if (! $this->cartCheckoutContextRequiresReusableMethod()) {
            return false;
        }

        return StripeRecurringPaymentPolicy::contextRequiresReusableMethod($params);
    }

    /**
     * Allow Woo Stripe to persist the required renewal credential this request.
     *
     * The official gateway stores this setting in a public runtime property.
     * We intentionally do not update the merchant option and do not expose
     * saved-payment UI outside this exact automatic-renewal payment request.
     *
     * @param string         $gateway_id Selected WooCommerce gateway ID.
     * @param \WC_Order|null $order      Exact checkout order.
     * @return bool Whether server-side Stripe vaulting was enabled.
     */
    private function enableRequiredStripeVaulting(string $gateway_id, ?\WC_Order $order = null): bool
    {
        $gateway_id = sanitize_key($gateway_id);
        if (
            ('stripe' !== $gateway_id && 0 !== strpos($gateway_id, 'stripe_'))
            || ! $order instanceof \WC_Order
            || ! StripeRecurringPaymentPolicy::orderRequiresReusableMethod($order)
        ) {
            return false;
        }

        $gateway = StripeRecurringPaymentPolicy::getMainGateway();
        if (! $gateway || ! property_exists($gateway, 'saved_cards')) {
            return false;
        }

        $property = new \ReflectionProperty($gateway, 'saved_cards');
        if (! $property->isPublic()) {
            return false;
        }

        $gateway->saved_cards = true;

        return $gateway->is_saved_cards_enabled();
    }

    /**
     * Check whether a selected WooCommerce gateway/type is reusable.
     *
     * Non-Stripe gateways are outside this adapter and remain valid. For the
     * main Stripe gateway, an omitted type means its default Card method.
     *
     * @param string         $gateway_id   WooCommerce gateway ID.
     * @param array          $payment_data Sanitized payment request data.
     * @param \WC_Order|null $order        Exact checkout order.
     * @return bool
     */
    private function isValidStripeSelection(
        string $gateway_id,
        array $payment_data,
        ?\WC_Order $order = null
    ): bool
    {
        $gateway_id = sanitize_key($gateway_id);

        if ('stripe' !== $gateway_id && 0 !== strpos($gateway_id, 'stripe_')) {
            return true;
        }

        $posted_gateway = sanitize_key((string) ($payment_data['payment_method'] ?? ''));
        if ('' !== $posted_gateway && $posted_gateway !== $gateway_id) {
            return false;
        }

        $token_value       = $this->getSelectedTokenValue($gateway_id, $payment_data);
        $payment_method_id = isset($payment_data['wc-stripe-payment-method'])
            ? sanitize_text_field((string) $payment_data['wc-stripe-payment-method'])
            : '';
        $confirmation_token = isset($payment_data['wc-stripe-confirmation-token'])
            ? sanitize_text_field((string) $payment_data['wc-stripe-confirmation-token'])
            : '';
        $express_type = sanitize_key((string) ($payment_data['express_payment_type'] ?? ''));

        if (! empty($payment_data['wc_stripe_checkout_session_id'])) {
            return false;
        }

        if (null !== $token_value && 'new' !== $token_value) {
            if ('' !== $payment_method_id || '' !== $confirmation_token || '' !== $express_type) {
                return false;
            }

            $token = $this->getValidatedSavedToken($payment_data, $order);
            if (! $token instanceof \WC_Payment_Token) {
                return false;
            }

            $payment_method_id = (string) $token->get_token();
            $method_details    = $this->resolveStripePaymentMethodDetails($payment_method_id);

            return null !== $method_details
                && $this->isStripeCredentialCustomerCompatible($method_details, $order, false)
                && StripeRecurringPaymentPolicy::isReusablePaymentType($method_details['type']);
        }

        if ('' !== $payment_method_id && '' !== $confirmation_token) {
            return false;
        }

        if ('' !== $payment_method_id) {
            if (! preg_match('/^(?:pm|src)_[A-Za-z0-9_]+$/', $payment_method_id)) {
                return false;
            }

            $method_details = $this->resolveStripePaymentMethodDetails($payment_method_id);
            if (
                null === $method_details
                || ! $this->isStripeCredentialCustomerCompatible($method_details, $order)
            ) {
                return false;
            }

            return $this->isActualTypeCompatibleWithSelection(
                $gateway_id,
                $payment_data,
                $method_details['type'],
                $order
            );
        }

        if ('' !== $confirmation_token) {
            if (! preg_match('/^ctoken_[A-Za-z0-9_]+$/', $confirmation_token)) {
                return false;
            }

            // Woo Stripe cannot use a ConfirmationToken in its zero-total
            // SetupIntent branch because that endpoint requires a PaymentMethod.
            if (! $this->contextNeedsImmediatePayment($order)) {
                return false;
            }

            $token_details = $this->resolveStripeConfirmationTokenDetails($confirmation_token);
            if (
                null === $token_details
                || ! $this->isStripeCredentialCustomerCompatible($token_details, $order)
            ) {
                return false;
            }

            return $this->isActualTypeCompatibleWithSelection(
                $gateway_id,
                $payment_data,
                $token_details['type'],
                $order
            );
        }

        return false;
    }

    /**
     * Check whether the current order/cart will create a PaymentIntent.
     *
     * @param \WC_Order|null $order Exact checkout order.
     * @return bool
     */
    private function contextNeedsImmediatePayment(?\WC_Order $order = null): bool
    {
        if ($order instanceof \WC_Order) {
            return (float) $order->get_total() > 0;
        }

        return function_exists('WC')
            && WC()->cart
            && (float) WC()->cart->get_total('edit') > 0;
    }

    /**
     * Check an API-resolved Stripe type against the submitted checkout choice.
     *
     * Stripe Link can be produced by the main Card Payment Element, so Card to
     * Link is the one supported type transition. All other type mismatches fail
     * closed before ArraySubs creates a subscription.
     *
     * @param string         $gateway_id   WooCommerce gateway ID.
     * @param array          $payment_data Sanitized payment request data.
     * @param string         $actual_type  Provider-resolved Stripe type.
     * @param \WC_Order|null $order        Exact checkout order.
     * @return bool
     */
    private function isActualTypeCompatibleWithSelection(
        string $gateway_id,
        array $payment_data,
        string $actual_type,
        ?\WC_Order $order = null
    ): bool
    {
        $actual_type  = sanitize_key($actual_type);
        $claimed_type = $this->getClaimedStripeType($gateway_id, $payment_data);

        if (
            '' === $actual_type
            || '' === $claimed_type
            || ($actual_type !== $claimed_type && ! ('card' === $claimed_type && 'link' === $actual_type))
        ) {
            return false;
        }

        return in_array(
            $actual_type,
            StripeRecurringPaymentPolicy::getAvailableReusablePaymentTypes($order),
            true
        );
    }

    /**
     * Resolve the provider type claimed by the gateway and request fields.
     *
     * @param string $gateway_id   WooCommerce gateway ID.
     * @param array  $payment_data Sanitized payment request data.
     * @return string
     */
    private function getClaimedStripeType(string $gateway_id, array $payment_data): string
    {
        $gateway_id   = sanitize_key($gateway_id);
        $express_type = sanitize_key((string) ($payment_data['express_payment_type'] ?? ''));

        if ('' !== $express_type) {
            if ('stripe' !== $gateway_id) {
                return '';
            }

            $express_types = [
                'apple_pay'  => 'card',
                'google_pay' => 'card',
                'link'       => 'link',
                'amazon_pay' => 'amazon_pay',
            ];

            return $express_types[$express_type] ?? '';
        }

        $explicit_type = $this->getExplicitStripeType($payment_data);

        if ('stripe' === $gateway_id) {
            if ('' === $explicit_type) {
                return 'card';
            }

            return in_array($explicit_type, ['card', 'link'], true)
                ? $explicit_type
                : '';
        }

        $gateway_type = 0 === strpos($gateway_id, 'stripe_')
            ? substr($gateway_id, 7)
            : '';

        if ('' !== $explicit_type && $explicit_type !== $gateway_type) {
            return '';
        }

        return $gateway_type;
    }

    /**
     * Get the selected token value for the submitted gateway.
     *
     * @param string $gateway_id   WooCommerce gateway ID.
     * @param array  $payment_data Sanitized payment request data.
     * @return string|null
     */
    private function getSelectedTokenValue(string $gateway_id, array $payment_data): ?string
    {
        $key = 'wc-' . sanitize_key($gateway_id) . '-payment-token';

        if (! isset($payment_data[$key]) || ! is_scalar($payment_data[$key])) {
            return null;
        }

        return sanitize_text_field((string) $payment_data[$key]);
    }

    /**
     * Resolve a saved token through Woo Stripe's ownership checks.
     *
     * @param array          $payment_data Sanitized payment request data.
     * @param \WC_Order|null $order        Exact checkout order.
     * @return \WC_Payment_Token|null
     */
    private function getValidatedSavedToken(
        array $payment_data,
        ?\WC_Order $order = null
    ): ?\WC_Payment_Token
    {
        if (
            ! class_exists('\WC_Stripe_Payment_Tokens')
            || ! isset($payment_data['payment_method'])
        ) {
            return null;
        }

        try {
            $token = \WC_Stripe_Payment_Tokens::get_token_from_request($payment_data);
        } catch (\Throwable $throwable) {
            return null;
        }

        if (! $token instanceof \WC_Payment_Token) {
            return null;
        }

        $expected_customer_id = $order instanceof \WC_Order && $order->get_customer_id() > 0
            ? (int) $order->get_customer_id()
            : get_current_user_id();

        return $expected_customer_id > 0 && $token->get_user_id() === $expected_customer_id
            ? $token
            : null;
    }

    /**
     * Resolve a Stripe PaymentMethod to provider-controlled details.
     *
     * Failed lookups return null and are rejected by the caller. This prevents
     * a submitted Card label from disguising a non-reusable PaymentMethod and
     * lets exact order validation bind attached methods to the right customer.
     *
     * @param string $payment_method_id Stripe PaymentMethod or Source ID.
     * @return array{type: string, customer: string, attached: bool}|null
     */
    private function resolveStripePaymentMethodDetails(string $payment_method_id): ?array
    {
        if (array_key_exists($payment_method_id, $this->stripePaymentMethods)) {
            return $this->stripePaymentMethods[$payment_method_id];
        }

        $this->stripePaymentMethods[$payment_method_id] = null;

        if (
            ! class_exists('\WC_Stripe_API')
            || ! preg_match('/^(?:pm|src)_[A-Za-z0-9_]+$/', $payment_method_id)
        ) {
            return null;
        }

        try {
            $payment_method = \WC_Stripe_API::get_payment_method($payment_method_id);
        } catch (\Throwable $throwable) {
            return null;
        }

        if (
            ! is_object($payment_method)
            || isset($payment_method->error)
            || ! isset($payment_method->type)
        ) {
            return null;
        }

        $payment_type = sanitize_key((string) $payment_method->type);
        if ('' === $payment_type) {
            return null;
        }

        $customer_value = $payment_method->customer ?? null;
        $details        = [
            'type'     => $payment_type,
            'customer' => $this->normalizeStripeCustomerId($customer_value),
            'attached' => ! empty($customer_value),
        ];

        $this->stripePaymentMethods[$payment_method_id] = $details;

        return $details;
    }

    /**
     * Resolve a ConfirmationToken before ArraySubs creates lifecycle records.
     *
     * @param string $confirmation_token_id Stripe ConfirmationToken ID.
     * @return array{type: string, customer: string, attached: bool}|null
     */
    private function resolveStripeConfirmationTokenDetails(string $confirmation_token_id): ?array
    {
        if (array_key_exists($confirmation_token_id, $this->stripeConfirmationTokens)) {
            return $this->stripeConfirmationTokens[$confirmation_token_id];
        }

        $this->stripeConfirmationTokens[$confirmation_token_id] = null;

        if (
            ! class_exists('\WC_Stripe_API')
            || ! preg_match('/^ctoken_[A-Za-z0-9_]+$/', $confirmation_token_id)
        ) {
            return null;
        }

        try {
            $confirmation_token = \WC_Stripe_API::retrieve(
                'confirmation_tokens/' . $confirmation_token_id
            );
        } catch (\Throwable $throwable) {
            return null;
        }

        $details = $this->parseStripeConfirmationTokenDetails(
            $confirmation_token,
            $confirmation_token_id
        );

        $this->stripeConfirmationTokens[$confirmation_token_id] = $details;

        return $details;
    }

    /**
     * Validate a retrieved ConfirmationToken's one-time-use state.
     *
     * @param mixed  $confirmation_token Stripe API response.
     * @param string $expected_id        Requested ConfirmationToken ID.
     * @return array{type: string, customer: string, attached: bool}|null
     */
    private function parseStripeConfirmationTokenDetails(
        $confirmation_token,
        string $expected_id
    ): ?array
    {
        $preview = is_object($confirmation_token)
            ? ($confirmation_token->payment_method_preview ?? null)
            : null;

        if (
            ! is_object($confirmation_token)
            || isset($confirmation_token->error)
            || ! isset($confirmation_token->id)
            || $expected_id !== (string) $confirmation_token->id
            || ! isset($confirmation_token->expires_at)
            || ! is_numeric($confirmation_token->expires_at)
            || (int) $confirmation_token->expires_at <= time()
            || ! empty($confirmation_token->payment_intent)
            || ! empty($confirmation_token->setup_intent)
            || ! is_object($preview)
            || ! isset($preview->type)
        ) {
            return null;
        }

        $payment_type = sanitize_key((string) $preview->type);
        if ('' === $payment_type) {
            return null;
        }

        $customer_value = $preview->customer ?? ($confirmation_token->customer ?? null);
        $details        = [
            'type'     => $payment_type,
            'customer' => $this->normalizeStripeCustomerId($customer_value),
            'attached' => ! empty($customer_value),
        ];

        return $details;
    }

    /**
     * Check an attached Stripe credential against the customer for this order.
     *
     * Newly-created PaymentMethods and ConfirmationTokens are not attached yet
     * and are valid for the gateway to attach. Saved tokens must already belong
     * to the exact customer that Woo Stripe will place on the intent.
     *
     * @param array{type: string, customer: string, attached: bool} $details          Provider details.
     * @param \WC_Order|null                                        $order            Exact checkout order.
     * @param bool                                                   $allow_unattached Whether an unattached credential is valid.
     * @return bool
     */
    private function isStripeCredentialCustomerCompatible(
        array $details,
        ?\WC_Order $order = null,
        bool $allow_unattached = true
    ): bool
    {
        if (! $details['attached']) {
            return $allow_unattached;
        }

        $expected_customer = $this->getExpectedStripeCustomerId($order);

        return '' !== $details['customer']
            && '' !== $expected_customer
            && hash_equals($expected_customer, $details['customer']);
    }

    /**
     * Resolve the customer ID Woo Stripe will use for an exact order.
     *
     * @param \WC_Order|null $order Exact checkout order.
     * @return string
     */
    private function getExpectedStripeCustomerId(?\WC_Order $order = null): string
    {
        $wordpress_customer_id = get_current_user_id();

        if ($order instanceof \WC_Order) {
            $order_customer = '';

            if (class_exists('\WC_Stripe_Order_Helper')) {
                $order_customer = \WC_Stripe_Order_Helper::get_instance()->get_stripe_customer_id($order);
            } else {
                $order_customer = $order->get_meta('_stripe_customer_id', true);
            }

            $order_customer = $this->normalizeStripeCustomerId($order_customer);
            if ('' !== $order_customer) {
                return $order_customer;
            }

            if ($order->get_customer_id() > 0) {
                $wordpress_customer_id = (int) $order->get_customer_id();
            }
        }

        if ($wordpress_customer_id <= 0) {
            return '';
        }

        return $this->normalizeStripeCustomerId(
            get_user_option('_stripe_customer_id', $wordpress_customer_id)
        );
    }

    /**
     * Normalize a Stripe customer reference from an API response or meta value.
     *
     * @param mixed $customer Stripe customer reference.
     * @return string
     */
    private function normalizeStripeCustomerId($customer): string
    {
        if (is_object($customer) && isset($customer->id)) {
            $customer = $customer->id;
        } elseif (is_array($customer) && isset($customer['id'])) {
            $customer = $customer['id'];
        }

        if (! is_scalar($customer)) {
            return '';
        }

        $customer = sanitize_text_field((string) $customer);

        return 1 === preg_match('/^cus_[A-Za-z0-9_]+$/', $customer)
            ? $customer
            : '';
    }

    /**
     * Check whether the current request uses a validated saved token.
     *
     * @return bool
     */
    private function currentRequestUsesSavedToken(?\WC_Order $order = null): bool
    {
        $payment_data = $this->getPostedPaymentData();
        $gateway_id   = sanitize_key((string) ($payment_data['payment_method'] ?? ''));
        $token_value  = $this->getSelectedTokenValue($gateway_id, $payment_data);

        return null !== $token_value
            && 'new' !== $token_value
            && $this->getValidatedSavedToken($payment_data, $order) instanceof \WC_Payment_Token;
    }

    /**
     * Get the explicit Stripe type carried by classic or Store API requests.
     *
     * @param array $payment_data Sanitized payment request data.
     * @return string
     */
    private function getExplicitStripeType(array $payment_data): string
    {
        foreach (
            [
                'wc_stripe_selected_upe_payment_type',
                'selected_upe_payment_type',
                'payment_method_type',
                'wc-stripe-payment-type',
            ] as $key
        ) {
            if (! isset($payment_data[$key]) || ! is_scalar($payment_data[$key])) {
                continue;
            }

            $payment_type = sanitize_key((string) $payment_data[$key]);
            if ('' !== $payment_type) {
                return $payment_type;
            }
        }

        return '';
    }

    /**
     * Check whether request data carries a Stripe-specific type.
     *
     * @param array $payment_data Sanitized payment request data.
     * @return bool
     */
    private function hasExplicitStripeType(array $payment_data): bool
    {
        return '' !== $this->getExplicitStripeType($payment_data);
    }

    /**
     * Read the small allowlisted Stripe portion of the current POST body.
     *
     * Checkout/order-pay nonces are verified by WooCommerce before the
     * validation hooks, while Stripe's own AJAX endpoints verify their nonce.
     *
     * @return array
     */
    private function getPostedPaymentData(): array
    {
        $payment_data = [];

        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by the owning WooCommerce/Stripe request handler.
        foreach ($_POST as $raw_key => $raw_value) {
            $key = sanitize_key((string) $raw_key);

            if (! $this->isAllowedPaymentDataKey($key)) {
                continue;
            }

            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by the owning WooCommerce/Stripe request handler.
            if (! is_scalar($raw_value)) {
                continue;
            }

            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by the owning WooCommerce/Stripe request handler.
            $payment_data[$key] = sanitize_text_field(wp_unslash((string) $raw_value));
        }

        return $payment_data;
    }

    /**
     * Normalize Store API key/value payment data.
     *
     * @param mixed $raw_payment_data Store API payment data.
     * @return array
     */
    private function normalizeStoreApiPaymentData($raw_payment_data): array
    {
        if (! is_array($raw_payment_data)) {
            return [];
        }

        $payment_data = [];

        foreach ($raw_payment_data as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $key = sanitize_key((string) ($entry['key'] ?? ''));
            if (! $this->isAllowedPaymentDataKey($key) || ! is_scalar($entry['value'] ?? null)) {
                continue;
            }

            $payment_data[$key] = sanitize_text_field((string) $entry['value']);
        }

        return $payment_data;
    }

    /**
     * Check the strict allowlist of Stripe checkout credential fields.
     *
     * @param string $key Sanitized request key.
     * @return bool
     */
    private function isAllowedPaymentDataKey(string $key): bool
    {
        if (
            in_array(
                $key,
                [
                    'payment_method',
                    'wc_stripe_selected_upe_payment_type',
                    'selected_upe_payment_type',
                    'payment_method_type',
                    'wc-stripe-payment-type',
                    'wc-stripe-payment-method',
                    'wc-stripe-confirmation-token',
                    'wc_stripe_checkout_session_id',
                    'express_payment_type',
                ],
                true
            )
        ) {
            return true;
        }

        return 1 === preg_match('/^wc-stripe(?:_[a-z0-9_]+)?-payment-token$/', $key);
    }

    /**
     * Customer-facing reusable-method validation error.
     *
     * @return string
     */
    private function getReusableMethodErrorMessage(): string
    {
        return __('This subscription requires a payment method that supports future automatic renewals. Please choose another payment method.', 'arraysubs');
    }

    /**
     * Remove saved Stripe tokens that no longer exist in the connected Stripe account.
     *
     * @param array  $tokens      Customer payment tokens.
     * @param int    $customer_id Customer ID.
     * @param string $gateway_id  Gateway ID.
     * @return array
     */
    public function filterUnavailableStripeTokens(array $tokens, int $customer_id, string $gateway_id): array
    {
        $context_order = StripeRecurringPaymentPolicy::getContextOrder();
        if (
            'stripe' === $gateway_id
            && $context_order instanceof \WC_Order
            && $customer_id === (int) $context_order->get_customer_id()
            && $this->isRenewalActionConfirmationContext($context_order)
        ) {
            $linked_ids  = PaymentMetaNormalizer::findSubscriptionIdsForOrder($context_order->get_id());
            $expected_pm = 1 === count($linked_ids)
                ? (string) get_post_meta((int) reset($linked_ids), '_gateway_payment_method_id', true)
                : '';

            return array_filter(
                $tokens,
                static fn($token): bool => $token instanceof \WC_Payment_Token
                    && 'stripe' === $token->get_gateway_id()
                    && '' !== $expected_pm
                    && $expected_pm === (string) $token->get_token()
            );
        }

        if (
            'stripe' !== $gateway_id
            || $customer_id <= 0
            || ! $this->shouldValidateSavedTokens()
            || ! StripeAvailability::isAvailable()
            || ! class_exists('\WC_Stripe_API')
            || ! class_exists('\WC_Payment_Tokens')
        ) {
            return $tokens;
        }

        foreach ($tokens as $token_key => $token) {
            if (! $token instanceof \WC_Payment_Token || 'stripe' !== $token->get_gateway_id()) {
                continue;
            }

            $payment_method_id = (string) $token->get_token();
            if ('' === $payment_method_id || $this->stripePaymentMethodExists($payment_method_id)) {
                continue;
            }

            $this->deleteStripeToken($token, $customer_id, $payment_method_id, 0);
            unset($tokens[$token_key]);
        }

        return $tokens;
    }

    /**
     * Clean up stale saved payment methods when Stripe rejects them during checkout.
     *
     * @param \WC_Stripe_Exception|\Exception $exception Stripe exception.
     * @param \WC_Order                       $order     Order object.
     * @return void
     */
    public function handleStripePaymentError($exception, $order): void
    {
        if (
            ! $order instanceof \WC_Order
            || ! StripeDelegate::ownsGatewayId((string) $order->get_payment_method())
            || ! class_exists('\WC_Payment_Tokens')
        ) {
            return;
        }

        $message           = method_exists($exception, 'getMessage') ? (string) $exception->getMessage() : '';
        $payment_method_id = $this->extractMissingPaymentMethodId($message);
        if ('' === $payment_method_id) {
            return;
        }

        $customer_id = (int) $order->get_customer_id();
        if ($customer_id <= 0) {
            return;
        }

        $tokens = \WC_Payment_Tokens::get_tokens([
            'user_id'    => $customer_id,
            'gateway_id' => 'stripe',
        ]);

        foreach ($tokens as $token) {
            if (! $token instanceof \WC_Payment_Token || $payment_method_id !== (string) $token->get_token()) {
                continue;
            }

            $this->deleteStripeToken($token, $customer_id, $payment_method_id, $order->get_id());
            $this->clearOrderStripePaymentMethod($order, $payment_method_id);
            break;
        }
    }

    /**
     * Check whether saved token validation should run for the current request.
     *
     * @return bool
     */
    private function shouldValidateSavedTokens(): bool
    {
        return $this->cartCheckoutContextRequiresReusableMethod();
    }

    /**
     * Check whether a Stripe payment method exists in the currently connected account.
     *
     * @param string $payment_method_id Payment method ID.
     * @return bool
     */
    private function stripePaymentMethodExists(string $payment_method_id): bool
    {
        try {
            $response = \WC_Stripe_API::get_payment_method($payment_method_id);
        } catch (\Throwable $throwable) {
            return true;
        }

        $response = $this->objectToArray($response);
        if (! isset($response['error']) || ! is_array($response['error'])) {
            return true;
        }

        return ! $this->isMissingPaymentMethodError($response['error'], $payment_method_id);
    }

    /**
     * Delete a stale WooCommerce Stripe token and clear its stale customer context.
     *
     * @param \WC_Payment_Token $token             Token object.
     * @param int               $customer_id       Customer ID.
     * @param string            $payment_method_id Stripe payment method ID.
     * @param int               $order_id          Related order ID.
     * @return void
     */
    private function deleteStripeToken(\WC_Payment_Token $token, int $customer_id, string $payment_method_id, int $order_id = 0): void
    {
        \WC_Payment_Tokens::delete($token->get_id());
        $this->clearUserStripeCustomerContext($customer_id);

        PaymentLoggingService::log(
            'stripe',
            'warning',
            sprintf(
                'Removed stale saved Stripe payment method %s because it does not exist in the connected Stripe account.',
                $this->maskStripeId($payment_method_id)
            ),
            [
                'customer_id' => $customer_id,
                'order_id'    => $order_id,
                'token_id'    => $token->get_id(),
            ]
        );
    }

    /**
     * Clear stale Stripe customer IDs so the official gateway can create a fresh customer.
     *
     * @param int $customer_id Customer ID.
     * @return void
     */
    private function clearUserStripeCustomerContext(int $customer_id): void
    {
        if ($customer_id <= 0) {
            return;
        }

        delete_user_option($customer_id, '_stripe_customer_id');
        delete_user_option($customer_id, '_stripe_customer_id_test');
        delete_user_option($customer_id, '_stripe_customer_id_live');
    }

    /**
     * Remove stale Stripe method metadata from the failed order.
     *
     * @param \WC_Order $order             Order object.
     * @param string    $payment_method_id Payment method ID.
     * @return void
     */
    private function clearOrderStripePaymentMethod(\WC_Order $order, string $payment_method_id): void
    {
        if ($payment_method_id !== (string) $order->get_meta('_stripe_source_id', true)) {
            return;
        }

        $order->delete_meta_data('_stripe_source_id');
        $order->delete_meta_data('_gateway_payment_method_id');
        $order->save();
    }

    /**
     * Extract a missing PaymentMethod ID from an official Stripe exception payload.
     *
     * @param string $message Exception message.
     * @return string
     */
    private function extractMissingPaymentMethodId(string $message): string
    {
        if (
            false === stripos($message, 'resource_missing')
            && false === stripos($message, 'No such PaymentMethod')
        ) {
            return '';
        }

        if (preg_match("/No such PaymentMethod:\\s*'([^']+)'/i", $message, $matches)) {
            return sanitize_text_field($matches[1]);
        }

        if (preg_match('/No such PaymentMethod:\s*([A-Za-z0-9_]+)/i', $message, $matches)) {
            return sanitize_text_field($matches[1]);
        }

        return '';
    }

    /**
     * Check whether a Stripe API error means the stored method is missing.
     *
     * @param array  $error             Stripe error array.
     * @param string $payment_method_id Payment method ID.
     * @return bool
     */
    private function isMissingPaymentMethodError(array $error, string $payment_method_id): bool
    {
        $code    = (string) ($error['code'] ?? '');
        $param   = (string) ($error['param'] ?? '');
        $message = (string) ($error['message'] ?? '');

        return 'resource_missing' === $code
            && 'payment_method' === $param
            && false !== strpos($message, $payment_method_id);
    }

    /**
     * Convert API response objects recursively to arrays.
     *
     * @param mixed $value Value.
     * @return array
     */
    private function objectToArray($value): array
    {
        if (is_array($value)) {
            return array_map([$this, 'objectToArrayValue'], $value);
        }

        if (is_object($value)) {
            return $this->objectToArray(get_object_vars($value));
        }

        return [];
    }

    /**
     * Convert nested response values.
     *
     * @param mixed $value Value.
     * @return mixed
     */
    private function objectToArrayValue($value)
    {
        if (is_array($value) || is_object($value)) {
            return $this->objectToArray($value);
        }

        return $value;
    }

    /**
     * Mask Stripe IDs before writing logs.
     *
     * @param string $id Stripe object ID.
     * @return string
     */
    private function maskStripeId(string $id): string
    {
        if (strlen($id) <= 12) {
            return $id;
        }

        return substr($id, 0, 8) . '...' . substr($id, -4);
    }
}
