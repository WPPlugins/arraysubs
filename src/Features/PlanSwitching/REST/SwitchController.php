<?php

/**
 * Plan Switch Controller
 *
 * REST API endpoints for subscription plan switching.
 *
 * @package ArraySubs\Features\PlanSwitching\REST
 * @since 1.0.0
 */

namespace ArraySubs\Features\PlanSwitching\REST;

defined('ABSPATH') || exit;

use ArraySubs\Supports\BaseRestController;
use ArraySubs\Supports\ActionScheduler;
use ArraySubs\Features\PlanSwitching\Services\ProrationCalculator;
use ArraySubs\Features\PlanSwitching\Services\PlanManager;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Plan switching REST controller
 */
class SwitchController extends BaseRestController
{
    /**
     * Enable auto-loading
     *
     * @var bool
     */
    public static $loadable = true;

    /**
     * REST namespace
     *
     * @var string
     */
    protected $namespace = 'arraysubs/v1';

    /**
     * Constructor
     */
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Register REST routes
     */
    public function registerRoutes(): void
    {
        // Get switch options for a subscription
        register_rest_route($this->namespace, '/subscriptions/(?P<id>\d+)/switch-options', [
            [
                'methods' => WP_REST_Server::CREATABLE,
                'callback' => [$this, 'getSwitchOptions'],
                'permission_callback' => [$this, 'checkSubscriptionPermission'],
                'args' => [
                    'id' => [
                        'description' => __('Subscription ID', 'arraysubs'),
                        'type' => 'integer',
                        'required' => true,
                    ],
                ],
            ],
        ]);

        // Preview proration for a plan switch
        // Note: proration type is enforced server-side via the configured
        // `plan_switching.proration_type` setting; clients cannot override it.
        register_rest_route($this->namespace, '/subscriptions/(?P<id>\d+)/switch-preview', [
            [
                'methods' => WP_REST_Server::CREATABLE,
                'callback' => [$this, 'previewSwitch'],
                'permission_callback' => [$this, 'checkSubscriptionPermission'],
                'args' => [
                    'id' => [
                        'description' => __('Subscription ID', 'arraysubs'),
                        'type' => 'integer',
                        'required' => true,
                    ],
                    'new_product_id' => [
                        'description' => __('New product ID to switch to', 'arraysubs'),
                        'type' => 'integer',
                        'required' => true,
                    ],
                    'quantity' => [
                        'description' => __('New quantity', 'arraysubs'),
                        'type' => 'integer',
                    ],
                ],
            ],
        ]);

        // Execute a plan switch
        // Note: proration type is enforced server-side via the configured
        // `plan_switching.proration_type` setting; clients cannot override it.
        register_rest_route($this->namespace, '/subscriptions/(?P<id>\d+)/switch', [
            [
                'methods' => WP_REST_Server::CREATABLE,
                'callback' => [$this, 'executeSwitch'],
                'permission_callback' => [$this, 'checkSubscriptionPermission'],
                'args' => [
                    'id' => [
                        'description' => __('Subscription ID', 'arraysubs'),
                        'type' => 'integer',
                        'required' => true,
                    ],
                    'new_product_id' => [
                        'description' => __('New product ID to switch to', 'arraysubs'),
                        'type' => 'integer',
                        'required' => true,
                    ],
                    'quantity' => [
                        'description' => __('New quantity', 'arraysubs'),
                        'type' => 'integer',
                    ],
                    'quote' => [
                        'description' => __('Signed plan-switch quote from the preview endpoint.', 'arraysubs'),
                        'type' => 'string',
                        'required' => true,
                        'minLength' => 66,
                        'maxLength' => 8192,
                        'pattern' => '^[A-Za-z0-9_-]+\.[a-f0-9]{64}$',
                    ],
                    'payment_method' => [
                        'description' => __('Payment method for proration charge', 'arraysubs'),
                        'type' => 'string',
                        'default' => '',
                    ],
                    'replace_pending' => [
                        'description' => __('Explicitly replace an existing pending switch.', 'arraysubs'),
                        'type' => 'boolean',
                        'default' => false,
                    ],
                ],
            ],
        ]);

        // Cancel a pending (deferred) plan switch
        register_rest_route($this->namespace, '/subscriptions/(?P<id>\d+)/pending-switch/cancel', [
            [
                'methods' => WP_REST_Server::CREATABLE,
                'callback' => [$this, 'cancelPendingSwitch'],
                'permission_callback' => [$this, 'checkSubscriptionPermission'],
                'args' => [
                    'id' => [
                        'description' => __('Subscription ID', 'arraysubs'),
                        'type' => 'integer',
                        'required' => true,
                    ],
                ],
            ],
        ]);

        // Get switch history for a subscription
        register_rest_route($this->namespace, '/subscriptions/(?P<id>\d+)/switch-history', [
            [
                'methods' => WP_REST_Server::READABLE,
                'callback' => [$this, 'getSwitchHistory'],
                'permission_callback' => [$this, 'checkSubscriptionPermission'],
                'args' => [
                    'id' => [
                        'description' => __('Subscription ID', 'arraysubs'),
                        'type' => 'integer',
                        'required' => true,
                    ],
                ],
            ],
        ]);

        // Admin: Get plan switch settings
        register_rest_route($this->namespace, '/settings/plan-switching', [
            [
                'methods' => WP_REST_Server::READABLE,
                'callback' => [$this, 'getSettings'],
                'permission_callback' => [$this, 'checkAdminPermission'],
            ],
            [
                'methods' => WP_REST_Server::CREATABLE,
                'callback' => [$this, 'saveSettings'],
                'permission_callback' => [$this, 'checkAdminPermission'],
                'args' => [
                    'settings' => [
                        'description' => __('Plan switching settings', 'arraysubs'),
                        'type' => 'object',
                        'required' => true,
                    ],
                ],
            ],
        ]);

        // Calculate prorated refund for cancellation
        register_rest_route($this->namespace, '/subscriptions/(?P<id>\d+)/prorated-refund', [
            [
                'methods' => WP_REST_Server::READABLE,
                'callback' => [$this, 'getProratedRefund'],
                'permission_callback' => [$this, 'checkSubscriptionPermission'],
                'args' => [
                    'id' => [
                        'description' => __('Subscription ID', 'arraysubs'),
                        'type' => 'integer',
                        'required' => true,
                    ],
                ],
            ],
        ]);
    }

    /**
     * Check subscription permission
     *
     * @param WP_REST_Request $request Request object
     * @return bool
     */
    public function checkSubscriptionPermission(WP_REST_Request $request): bool
    {
        $subscription_id = absint($request->get_param('id'));

        // Admin can access all subscriptions
        if (current_user_can('manage_woocommerce') || current_user_can('manage_options')) {
            return true;
        }

        // Customer can only access their own subscription
        if (!is_user_logged_in()) {
            return false;
        }

        $subscription = arraysubs_get_subscription($subscription_id);
        if (!$subscription instanceof \WP_Post) {
            return false;
        }

        $customer_id = absint(get_post_meta($subscription_id, '_customer_id', true));

        if ($customer_id <= 0) {
            return false;
        }

        return $customer_id === get_current_user_id();
    }

    /**
     * Check admin permission
     *
     * @return bool
     */
    public function checkAdminPermission(): bool
    {
        return current_user_can('manage_woocommerce') || current_user_can('manage_options');
    }

    /**
     * Check whether the current request may initiate switch calculations/mutations.
     *
     * @param bool $enforce_customer_setting Whether to enforce customer switching for non-admin users.
     * @return WP_REST_Response|null
     */
    private function validateSwitchingAccess(bool $enforce_customer_setting = true): ?WP_REST_Response
    {
        if (!arraysubs_get_setting('plan_switching.enabled', true)) {
            return arraysubs_rest_response(
                [],
                403,
                __('Plan switching is disabled.', 'arraysubs')
            );
        }

        if (!$enforce_customer_setting || $this->checkAdminPermission()) {
            return null;
        }

        if (!function_exists('arraysubs_is_customer_switch_allowed') || !arraysubs_is_customer_switch_allowed()) {
            return arraysubs_rest_response(
                [],
                403,
                __('Customer plan switching is disabled.', 'arraysubs')
            );
        }

        return null;
    }

    /**
     * Verify the REST nonce for state-changing switch actions.
     *
     * @param WP_REST_Request $request Request object.
     * @return WP_REST_Response|null
     */
    private function verifyRestNonce(WP_REST_Request $request): ?WP_REST_Response
    {
        $nonce = (string) $request->get_header('X-WP-Nonce');
        if ($nonce === '') {
            $nonce = (string) $request->get_param('_wpnonce');
        }

        if ($nonce === '' || !wp_verify_nonce($nonce, 'wp_rest')) {
            return arraysubs_rest_response(
                [],
                403,
                __('Security check failed. Please refresh the page and try again.', 'arraysubs')
            );
        }

        return null;
    }

    /**
     * Resolve the proration type for a switch request.
     *
     * The proration type is sourced exclusively from the admin-configured
     * `plan_switching.proration_type` setting. Any value supplied in the REST
     * request is ignored so customers cannot bypass the configured policy by
     * crafting their own request.
     *
     * @param mixed $value Raw value from the REST request (ignored).
     * @return string
     */
    private function normalizeProrationType($value): string
    {
        unset($value);

        $allowed = [
            ProrationCalculator::PRORATE_IMMEDIATELY,
            ProrationCalculator::APPLY_AT_RENEWAL,
            ProrationCalculator::NO_PRORATION,
        ];

        $configured = (string) arraysubs_get_setting(
            'plan_switching.proration_type',
            ProrationCalculator::PRORATE_IMMEDIATELY
        );

        return in_array($configured, $allowed, true)
            ? $configured
            : ProrationCalculator::PRORATE_IMMEDIATELY;
    }

    /**
     * Check whether a switch type is currently allowed by settings.
     *
     * @param string $switch_type 'upgrade', 'downgrade' or 'crossgrade'.
     * @return bool
     */
    private function isSwitchTypeAllowed(string $switch_type): bool
    {
        $map = [
            'upgrade' => 'plan_switching.allow_upgrades',
            'downgrade' => 'plan_switching.allow_downgrades',
            'crossgrade' => 'plan_switching.allow_crossgrades',
        ];

        if (!isset($map[$switch_type])) {
            return false;
        }

        return (bool) arraysubs_get_setting($map[$switch_type], true);
    }

    /**
     * Validate a target plan quantity against its WooCommerce constraints.
     *
     * @param \WC_Product $product  Target product.
     * @param int         $quantity Requested quantity.
     * @return true|\WP_Error
     */
    private function validateSwitchQuantity(\WC_Product $product, int $quantity)
    {
        if ($quantity <= 0) {
            return new \WP_Error(
                'invalid_switch_quantity',
                __('The switch quantity is invalid.', 'arraysubs')
            );
        }

        if ($product->is_sold_individually() && $quantity !== 1) {
            return new \WP_Error(
                'invalid_switch_quantity',
                __('The target plan can only be purchased individually.', 'arraysubs')
            );
        }

        $maximum_quantity = (int) $product->get_max_purchase_quantity();
        if ($maximum_quantity >= 0 && $quantity > $maximum_quantity) {
            return new \WP_Error(
                'invalid_switch_quantity',
                __('The requested quantity is not available for the target plan.', 'arraysubs')
            );
        }

        return true;
    }

    /**
     * Resolve an explicit target quantity or preserve the subscription quantity.
     *
     * The customer portal historically omitted this field. Defaulting an
     * omitted value to one silently reduced multi-quantity subscriptions and
     * could turn an otherwise payable switch into a credit settlement.
     *
     * @param WP_REST_Request $request         Current REST request.
     * @param int             $subscription_id Subscription ID.
     * @return int Requested or current quantity.
     */
    private function resolveSwitchQuantity(WP_REST_Request $request, int $subscription_id): int
    {
        $requested_quantity = $request->get_param('quantity');

        if ($requested_quantity !== null && $requested_quantity !== '') {
            return (int) $requested_quantity;
        }

        return max(1, absint(get_post_meta($subscription_id, '_quantity', true)));
    }

    /**
     * Get available switch options for a subscription
     *
     * @param WP_REST_Request $request Request object
     * @return WP_REST_Response
     */
    public function getSwitchOptions(WP_REST_Request $request): WP_REST_Response
    {
        $subscription_id = absint($request->get_param('id'));

        $access_error = $this->validateSwitchingAccess(true);
        if ($access_error) {
            return $access_error;
        }

        // Check subscription status
        $subscription = arraysubs_get_subscription($subscription_id);
        if (!$subscription instanceof \WP_Post) {
            return arraysubs_rest_response(
                [],
                404,
                __('Subscription not found', 'arraysubs')
            );
        }

        $allowed_statuses = ['arraysubs-active', 'arraysubs-trial'];
        if (!in_array($subscription->post_status, $allowed_statuses, true)) {
            return arraysubs_rest_response(
                [],
                400,
                __('Plan switching is only available for active subscriptions', 'arraysubs')
            );
        }

        $options = ProrationCalculator::getAvailableSwitchOptions($subscription_id);

        $current_product_id = absint(
            get_post_meta($subscription_id, '_variation_id', true)
                ?: get_post_meta($subscription_id, '_product_id', true)
        );

        return arraysubs_rest_response(
            [
                'subscription_id' => $subscription_id,
                'current_product_id' => $current_product_id,
                'options' => $options,
                'pending_switch' => function_exists('arraysubs_get_pending_switch_details')
                    ? arraysubs_get_pending_switch_details($subscription_id)
                    : arraysubs_get_pending_switch($subscription_id),
                'settings' => [
                    'allow_upgrades' => (bool) arraysubs_get_setting('plan_switching.allow_upgrades', true),
                    'allow_downgrades' => (bool) arraysubs_get_setting('plan_switching.allow_downgrades', true),
                    'allow_crossgrades' => (bool) arraysubs_get_setting('plan_switching.allow_crossgrades', true),
                    'default_proration_type' => arraysubs_get_setting('plan_switching.proration_type', 'prorate_immediately'),
                ],
            ],
            200,
            __('Switch options retrieved', 'arraysubs')
        );
    }

    /**
     * Preview a plan switch
     *
     * @param WP_REST_Request $request Request object
     * @return WP_REST_Response
     */
    public function previewSwitch(WP_REST_Request $request): WP_REST_Response
    {
        $subscription_id = absint($request->get_param('id'));
        $new_product_id = (int) $request->get_param('new_product_id');
        // Proration type is sourced from settings, not the request payload.
        $proration_type = $this->normalizeProrationType(null);
        $quantity = $this->resolveSwitchQuantity($request, $subscription_id);

        $access_error = $this->validateSwitchingAccess(true);
        if ($access_error) {
            return $access_error;
        }

        // Validate product
        $new_product = wc_get_product($new_product_id);
        if (!$new_product) {
            return arraysubs_rest_response(
                [],
                404,
                __('Target product not found', 'arraysubs')
            );
        }

        $eligibility = ProrationCalculator::validateSwitchTarget($subscription_id, $new_product_id);
        if (is_wp_error($eligibility)) {
            return arraysubs_rest_response(
                [],
                $eligibility->get_error_code() === 'switch_type_disabled' ? 403 : 400,
                $eligibility->get_error_message()
            );
        }

        $quantity_error = $this->validateSwitchQuantity($new_product, $quantity);
        if (is_wp_error($quantity_error)) {
            return arraysubs_rest_response([], 400, $quantity_error->get_error_message());
        }

        // Calculate proration
        $proration = ProrationCalculator::calculate(
            $subscription_id,
            $new_product_id,
            $proration_type,
            $quantity
        );

        if (!empty($proration['success']) && !$this->isSwitchTypeAllowed($proration['switch_type'] ?? '')) {
            return arraysubs_rest_response(
                [],
                403,
                __('This switch type is currently disabled.', 'arraysubs')
            );
        }

        if (!$proration['success']) {
            return arraysubs_rest_response(
                [],
                400,
                $proration['error'] ?? __('Failed to calculate proration', 'arraysubs')
            );
        }

        $quote = PlanManager::createProrationQuote($proration);
        if ('' === $quote) {
            return arraysubs_rest_response(
                [],
                500,
                __('The plan-switch quote could not be created.', 'arraysubs')
            );
        }
        $proration['quote'] = $quote;

        return arraysubs_rest_response(
            $proration,
            200,
            __('Proration preview calculated', 'arraysubs')
        );
    }

    /**
     * Execute a plan switch
     *
     * @param WP_REST_Request $request Request object
     * @return WP_REST_Response
     */
    public function executeSwitch(WP_REST_Request $request): WP_REST_Response
    {
        $subscription_id = absint($request->get_param('id'));
        $new_product_id = (int) $request->get_param('new_product_id');
        // Proration type is sourced from settings, not the request payload.
        $proration_type = $this->normalizeProrationType(null);
        $quantity = $this->resolveSwitchQuantity($request, $subscription_id);
        $payment_method = sanitize_key((string) $request->get_param('payment_method'));
        $replace_pending = (bool) $request->get_param('replace_pending');

        $nonce_error = $this->verifyRestNonce($request);
        if ($nonce_error) {
            return $nonce_error;
        }

        $access_error = $this->validateSwitchingAccess(true);
        if ($access_error) {
            return $access_error;
        }

        // Get subscription
        $subscription = arraysubs_get_subscription($subscription_id);
        if (!$subscription instanceof \WP_Post) {
            return arraysubs_rest_response(
                [],
                404,
                __('Subscription not found', 'arraysubs')
            );
        }

        if (
            !function_exists('arraysubs_acquire_subscription_mutation_lock')
            || !arraysubs_acquire_subscription_mutation_lock($subscription_id)
        ) {
            return arraysubs_rest_response(
                [],
                409,
                __('This subscription is already being updated. Please refresh and try again.', 'arraysubs')
            );
        }
        $subscription_lock_owned = true;

        try {
            $subscription = arraysubs_get_subscription($subscription_id);
            if (!$subscription instanceof \WP_Post) {
                return arraysubs_rest_response(
                    [],
                    404,
                    __('Subscription not found', 'arraysubs')
                );
            }

            // Check status
            $allowed_statuses = ['arraysubs-active', 'arraysubs-trial'];
            if (!in_array($subscription->post_status, $allowed_statuses, true)) {
                return arraysubs_rest_response(
                    [],
                    400,
                    __('Plan switching is only available for active subscriptions', 'arraysubs')
                );
            }

            // Block all switching while a cancellation is pending. The renewal
            // that would apply a deferred switch is being cancelled, and an
            // immediate switch would conflict with the scheduled-cancel state.
            if (arraysubs_is_waiting_cancellation($subscription_id)) {
                return arraysubs_rest_response(
                    [],
                    409,
                    __('This subscription is scheduled for cancellation. Undo the cancellation first to switch plans.', 'arraysubs')
                );
            }

            $new_product = wc_get_product($new_product_id);
            if (!$new_product instanceof \WC_Product) {
                return arraysubs_rest_response(
                    [],
                    404,
                    __('Target product not found', 'arraysubs')
                );
            }

            $eligibility = ProrationCalculator::validateSwitchTarget($subscription_id, $new_product_id);
            if (is_wp_error($eligibility)) {
                return arraysubs_rest_response(
                    [],
                    $eligibility->get_error_code() === 'switch_type_disabled' ? 403 : 400,
                    $eligibility->get_error_message()
                );
            }

            $quantity_error = $this->validateSwitchQuantity($new_product, $quantity);
            if (is_wp_error($quantity_error)) {
                return arraysubs_rest_response([], 400, $quantity_error->get_error_message());
            }

            // Calculate proration
            $proration = ProrationCalculator::calculate(
                $subscription_id,
                $new_product_id,
                $proration_type,
                $quantity
            );

            if (!empty($proration['success']) && !$this->isSwitchTypeAllowed($proration['switch_type'] ?? '')) {
                return arraysubs_rest_response(
                    [],
                    403,
                    __('This switch type is currently disabled.', 'arraysubs')
                );
            }

            if (!$proration['success']) {
                return arraysubs_rest_response(
                    [],
                    400,
                    $proration['error'] ?? __('Failed to calculate proration', 'arraysubs')
                );
            }

            $quote_validation = PlanManager::validateProrationQuote(
                $request->get_param('quote'),
                $proration
            );
            if (is_wp_error($quote_validation)) {
                return $this->quoteConfirmationResponse($proration);
            }

            $proration_type = (string) $proration['proration_type'];

            $actor = $this->checkAdminPermission()
                ? 'admin:' . get_current_user_id()
                : 'customer';

            // APPLY_AT_RENEWAL — defer the entire switch to the next renewal.
            // We do NOT touch the product, recurring amount, or next payment
            // date here. The renewal order will be built using the target plan
            // (see OrderCreation::createRenewalOrder), and on payment success
            // OrderIntegration::processRenewalPayment will call PlanManager
            // to flip the subscription. Cancellation undoes the pending switch.
            if ($proration_type === ProrationCalculator::APPLY_AT_RENEWAL) {
                $new_product = wc_get_product($new_product_id);
                if (!$new_product) {
                    return arraysubs_rest_response(
                        [],
                        404,
                        __('Target product not found', 'arraysubs')
                    );
                }

                // Freeze the pending switch and its renewal invoice as one
                // lifecycle decision. A pending/on-hold/failed invoice may
                // still settle, so replacing its signed plan snapshot would
                // let the paid order apply different terms than it charged.
                if (!ActionScheduler::acquireLock(
                    ActionScheduler::HOOK_RENEWAL_INVOICE_CREATION,
                    [$subscription_id]
                )) {
                    return arraysubs_rest_response(
                        [],
                        409,
                        __('A renewal invoice is being created. Please refresh and try again.', 'arraysubs')
                    );
                }

                try {
                    $unresolved_order = arraysubs_get_unresolved_pending_switch_renewal_order($subscription_id);
                    if (is_wp_error($unresolved_order)) {
                        return arraysubs_rest_response([], 409, $unresolved_order->get_error_message());
                    }

                    if ($unresolved_order instanceof \WC_Order) {
                        return arraysubs_rest_response(
                            ['renewal_order_id' => $unresolved_order->get_id()],
                            409,
                            __('The renewal invoice has already been created, so this pending plan switch can no longer be changed.', 'arraysubs')
                        );
                    }

                $existing_pending = function_exists('arraysubs_get_pending_switch_details')
                    ? arraysubs_get_pending_switch_details($subscription_id)
                    : arraysubs_get_pending_switch($subscription_id);

                // Confirm replacement before any provider preparation. A
                // rejected confirmation must have zero remote side effects.
                if ($existing_pending !== null && !$replace_pending) {
                    return arraysubs_rest_response(
                        [
                            'subscription_id' => $subscription_id,
                            'pending_switch' => $existing_pending,
                            'requires_replace_confirmation' => true,
                        ],
                        409,
                        __('This subscription already has a pending plan switch. Confirm replacement to continue.', 'arraysubs')
                    );
                }

                $switch_context = PlanManager::buildSubscriptionSwitchContext(
                    $subscription,
                    $proration,
                    $quantity,
                    'deferred'
                );
                if (is_wp_error($switch_context)) {
                    return arraysubs_rest_response([], 409, $switch_context->get_error_message());
                }

                $preparation = PlanManager::prepareSubscriptionSwitch($subscription, $switch_context);
                if (is_wp_error($preparation)) {
                    return $this->respondToSwitchPreparationError($preparation);
                }

                $is_variation = $new_product->is_type('variation');
                $pending_proration = $proration;
                $stored = arraysubs_set_pending_switch($subscription_id, [
                    'target_product_id'    => $is_variation ? $new_product->get_parent_id() : $new_product_id,
                    'target_variation_id'  => $is_variation ? $new_product_id : 0,
                    'quantity'             => $quantity,
                    'switch_type'          => $pending_proration['switch_type'] ?? '',
                    'switch_fee'           => isset($pending_proration['switch_fee']) ? (float) $pending_proration['switch_fee'] : 0,
                    'new_price'            => ProrationCalculator::resolveProductPrice($new_product),
                    'new_billing_period'   => $pending_proration['new_plan']['billing_period'] ?? '',
                    'new_billing_interval' => (int) ($pending_proration['new_plan']['billing_interval'] ?? 0),
                    'requested_by'         => $actor,
                ]);

                if (!$stored) {
                    return arraysubs_rest_response(
                        [],
                        500,
                        __('Failed to store the pending plan switch.', 'arraysubs')
                    );
                }

                if (function_exists('arraysubs_add_subscription_note')) {
                    if ($existing_pending !== null) {
                        $old_target = $existing_pending['target_product_name']
                            ?? __('the previous pending plan', 'arraysubs');
                        arraysubs_add_subscription_note(
                            $subscription_id,
                            sprintf(
                                /* translators: 1: old target plan, 2: new target plan */
                                __('Pending plan switch replaced: %1$s → %2$s.', 'arraysubs'),
                                $old_target,
                                arraysubs_get_subscription_product_name($new_product)
                            ),
                            'customer',
                            0,
                            [],
                            'subscription'
                        );
                    }

                    arraysubs_add_subscription_note(
                        $subscription_id,
                        sprintf(
                            /* translators: 1: switch type, 2: new product name, 3: effective date */
                            __('Plan %1$s to %2$s scheduled to take effect on the next renewal (%3$s).', 'arraysubs'),
                            ucfirst($proration['switch_type'] ?? 'switch'),
                            arraysubs_get_subscription_product_name($new_product),
                            get_post_meta($subscription_id, '_next_payment_date', true) ?: __('next payment date', 'arraysubs')
                        ),
                        'customer',
                        0,
                        [],
                        'subscription'
                    );
                }

                return arraysubs_rest_response(
                    [
                        'subscription_id' => $subscription_id,
                        'switch_type' => $pending_proration['switch_type'],
                        'deferred' => true,
                        'pending_switch' => function_exists('arraysubs_get_pending_switch_details')
                            ? arraysubs_get_pending_switch_details($subscription_id)
                            : arraysubs_get_pending_switch($subscription_id),
                    ],
                    200,
                    __('Plan switch scheduled for next renewal.', 'arraysubs')
                );
                } finally {
                    ActionScheduler::releaseLock(
                        ActionScheduler::HOOK_RENEWAL_INVOICE_CREATION,
                        [$subscription_id]
                    );
                }
            }

            $net_amount = (float) $proration['net_amount'];

            // Store old product info before switch
            $old_product_id = get_post_meta($subscription_id, '_variation_id', true)
                ?: get_post_meta($subscription_id, '_product_id', true);

            // Create a signed settlement order for a payable charge or an
            // immediate downgrade credit. A zero-payable credit order is the
            // durable idempotency record for the local balance mutation; it is
            // never sent to checkout or a payment gateway.
            //
            // PRORATE_IMMEDIATELY and NO_PRORATION both produce an immediate
            // charge order (the latter charges the full new plan price plus any
            // switch fee). APPLY_AT_RENEWAL defers the charge to the next
            // renewal invoice, so no order is created here.
            $order_id = null;
            $immediate_charge_modes = [
                ProrationCalculator::PRORATE_IMMEDIATELY,
                ProrationCalculator::NO_PRORATION,
            ];

            $refund_amount = (float) ($proration['refund_amount'] ?? 0);
            $credit_amount = (float) ($proration['credit_amount'] ?? 0);
            if (
                ($net_amount > 0 || $refund_amount > 0 || $credit_amount > 0)
                && in_array($proration_type, $immediate_charge_modes, true)
            ) {
                // Order creation must acquire source-refund before subscription
                // mutation. Drop this request's outer subscription lock and let
                // PlanManager reload/recalculate under the canonical complete
                // scope; retaining it here would invert that global order.
                arraysubs_release_subscription_mutation_lock($subscription_id);
                $subscription_lock_owned = false;

                $order_id = PlanManager::createProrationOrder($subscription_id, $proration, $quantity, $payment_method);

                if (is_wp_error($order_id)) {
                    $error_data = $order_id->get_error_data();
                    if ('plan_switch_quote_changed' === $order_id->get_error_code()) {
                        $locked_proration = is_array($error_data)
                            && is_array($error_data['proration'] ?? null)
                            ? $error_data['proration']
                            : $proration;

                        return $this->quoteConfirmationResponse($locked_proration);
                    }

                    return arraysubs_rest_response(
                        is_array($error_data) ? $error_data : [],
                        $order_id->get_error_code() === 'plan_switch_payment_pending' ? 409 : 500,
                        $order_id->get_error_message()
                    );
                }

                $order = wc_get_order($order_id);
                $credit_only = $order instanceof \WC_Order
                    && PlanManager::isProrationOrderCreditOnlySettlement($order);

                if ($credit_only) {
                    do_action('arraysubs_plan_switch_credit_only_order_ready', $order_id);
                    $order = wc_get_order($order_id);
                    if (
                        !$order instanceof \WC_Order
                        || !PlanManager::isProrationOrderFinalized($order)
                    ) {
                        return arraysubs_rest_response(
                            [
                                'subscription_id' => $subscription_id,
                                'proration_order_id' => $order_id,
                                'requires_payment' => false,
                                'settlement_pending' => true,
                                'switch_type' => $proration['switch_type'],
                                'old_product_id' => absint($old_product_id),
                                'new_product_id' => $new_product_id,
                            ],
                            202,
                            __('The downgrade credit is recorded and awaiting safe finalization.', 'arraysubs')
                        );
                    }

                    return arraysubs_rest_response(
                        [
                            'subscription_id' => $subscription_id,
                            'switch_type' => $proration['switch_type'],
                            'old_product_id' => absint($old_product_id),
                            'new_product_id' => $new_product_id,
                            'proration_order_id' => $order_id,
                            'requires_payment' => false,
                            'settlement_mode' => 'credit_only',
                            'next_payment_date' => $proration['new_next_payment_date'] ?? null,
                            'proration' => [
                                'credit' => $proration['credit_amount'],
                                'charge' => $proration['charge_amount'] ?? 0,
                                'net' => $proration['net_amount'],
                                'refund' => $proration['refund_amount'] ?? 0,
                                'formatted' => $proration['formatted'],
                            ],
                        ],
                        200,
                        __('Plan downgrade and credit completed successfully.', 'arraysubs')
                    );
                }

                // Check if a charged order is paid (auto-payment might have succeeded).
                if (!$order || (!$order->is_paid() && !$order->has_status('completed'))) {
                    // Payment required, return checkout URL and stop here
                    return arraysubs_rest_response(
                        [
                            'subscription_id' => $subscription_id,
                            'proration_order_id' => $order_id,
                            'checkout_url' => $order ? $order->get_checkout_payment_url() : wc_get_checkout_url(),
                            'requires_payment' => true,
                            'switch_type' => $proration['switch_type'],
                            'old_product_id' => absint($old_product_id),
                            'new_product_id' => $new_product_id,
                        ],
                        200,
                        __('Proration order created. Please complete payment to finalize the plan switch.', 'arraysubs')
                    );
                }
                // A paid signed order is completed only by its staged finalizer.
                // Never re-run the legacy direct mutation path below.
                $finalized = PlanManager::finalizeProrationOrder($order);
                if (is_wp_error($finalized)) {
                    return arraysubs_rest_response([], 409, $finalized->get_error_message());
                }

                return arraysubs_rest_response(
                    [
                        'subscription_id' => $subscription_id,
                        'switch_type' => $proration['switch_type'],
                        'old_product_id' => absint($old_product_id),
                        'new_product_id' => $new_product_id,
                        'proration_order_id' => $order_id,
                        'next_payment_date' => $proration['new_next_payment_date'] ?? null,
                        'proration' => [
                            'credit' => $proration['credit_amount'],
                            'charge' => $proration['charge_amount'] ?? 0,
                            'net' => $proration['net_amount'],
                            'formatted' => $proration['formatted'],
                        ],
                    ],
                    200,
                    sprintf(
                        /* translators: %s: switch type. */
                        __('Plan %s completed successfully', 'arraysubs'),
                        $proration['switch_type']
                    )
                );
            }

            if (!$order_id) {
                $switch_context = PlanManager::buildSubscriptionSwitchContext(
                    $subscription,
                    $proration,
                    $quantity,
                    'immediate_no_payment'
                );
                if (is_wp_error($switch_context)) {
                    return arraysubs_rest_response([], 409, $switch_context->get_error_message());
                }

                $preparation = PlanManager::prepareSubscriptionSwitch($subscription, $switch_context);
                if (is_wp_error($preparation)) {
                    return $this->respondToSwitchPreparationError($preparation);
                }
            }

            // Update subscription with new product (only if no payment required or payment successful)
            $update_result = PlanManager::updateSubscriptionProduct($subscription_id, $new_product_id, $proration, $quantity);

            if (is_wp_error($update_result)) {
                return arraysubs_rest_response(
                    [],
                    500,
                    $update_result->get_error_message()
                );
            }

            // Note: Actions like arraysubs_plan_switch_completed/add_subscription_note are now inside PlanManager::updateSubscriptionProduct

            return arraysubs_rest_response(
                [
                    'subscription_id' => $subscription_id,
                    'switch_type' => $proration['switch_type'],
                    'old_product_id' => absint($old_product_id),
                    'new_product_id' => $new_product_id,
                    'proration_order_id' => $order_id,
                    'next_payment_date' => $proration['new_next_payment_date'] ?? null,
                    'proration' => [
                        'credit' => $proration['credit_amount'],
                        'charge' => $proration['charge_amount'] ?? 0,
                        'net' => $proration['net_amount'],
                        'formatted' => $proration['formatted'],
                    ],
                ],
                200,
                sprintf(
                    /* translators: %s: switch type */
                    __('Plan %s completed successfully', 'arraysubs'),
                    $proration['switch_type']
                )
            );
        } finally {
            if ($subscription_lock_owned) {
                arraysubs_release_subscription_mutation_lock($subscription_id);
            }
        }
    }

    /**
     * Turn a failed switch preparation into a response.
     *
     * Most failures are simply refusals. One is not: a provider that needs the
     * customer to approve the change hands back the URL where they do that, and
     * dropping it would leave the customer with an error and no way forward. The
     * subscription is deliberately unchanged either way.
     *
     * @param \WP_Error $error Preparation error.
     * @return WP_REST_Response
     */
    private function respondToSwitchPreparationError(\WP_Error $error): WP_REST_Response
    {
        $data         = $error->get_error_data();
        $approval_url = is_array($data) ? (string) ($data['approval_url'] ?? '') : '';

        if ('' === $approval_url) {
            return arraysubs_rest_response([], 409, $error->get_error_message());
        }

        return arraysubs_rest_response(
            [
                'requires_gateway_approval' => true,
                'approval_url'              => esc_url_raw($approval_url),
            ],
            409,
            $error->get_error_message()
        );
    }

    /**
     * Return a fresh quote without creating or mutating a plan-switch order.
     *
     * @param array $proration Fresh server-side proration result.
     * @return WP_REST_Response
     */
    private function quoteConfirmationResponse(array $proration): WP_REST_Response
    {
        $quote = PlanManager::createProrationQuote($proration);
        if ('' === $quote) {
            return arraysubs_rest_response(
                [],
                500,
                __('The updated plan-switch quote could not be created.', 'arraysubs')
            );
        }

        $proration['quote'] = $quote;

        return arraysubs_rest_response(
            [
                'requires_quote_confirmation' => true,
                'proration' => $proration,
            ],
            409,
            __('The plan-switch price or terms changed. Review the updated quote and confirm again.', 'arraysubs')
        );
    }

    /**
     * Cancel a pending (deferred / apply-at-renewal) plan switch.
     *
     * The customer or admin can undo the scheduled switch any time
     * before the next renewal fires. No fee is charged.
     *
     * @param WP_REST_Request $request Request object
     * @return WP_REST_Response
     */
    public function cancelPendingSwitch(WP_REST_Request $request): WP_REST_Response
    {
        $subscription_id = absint($request->get_param('id'));

        $nonce_error = $this->verifyRestNonce($request);
        if ($nonce_error) {
            return $nonce_error;
        }

        if (
            !function_exists('arraysubs_acquire_subscription_mutation_lock')
            || !arraysubs_acquire_subscription_mutation_lock($subscription_id)
        ) {
            return arraysubs_rest_response(
                [],
                409,
                __('This subscription is already being updated. Please refresh and try again.', 'arraysubs')
            );
        }

        try {
            $subscription = arraysubs_get_subscription($subscription_id);
            if (!$subscription instanceof \WP_Post) {
                return arraysubs_rest_response(
                    [],
                    404,
                    __('Subscription not found', 'arraysubs')
                );
            }

            if (!ActionScheduler::acquireLock(
                ActionScheduler::HOOK_RENEWAL_INVOICE_CREATION,
                [$subscription_id]
            )) {
                return arraysubs_rest_response(
                    [],
                    409,
                    __('A renewal invoice is being created. Please refresh and try again.', 'arraysubs')
                );
            }

            try {
                $pending = arraysubs_get_pending_switch($subscription_id);
                if ($pending === null) {
                    return arraysubs_rest_response(
                        [],
                        404,
                        __('No pending plan switch to cancel.', 'arraysubs')
                    );
                }

                $pending_validation = arraysubs_validate_pending_switch_snapshot($subscription_id, $pending);
                if (is_wp_error($pending_validation)) {
                    return arraysubs_rest_response([], 409, $pending_validation->get_error_message());
                }

                $unresolved_order = arraysubs_get_unresolved_pending_switch_renewal_order($subscription_id);
                if (is_wp_error($unresolved_order)) {
                    return arraysubs_rest_response([], 409, $unresolved_order->get_error_message());
                }

                if ($unresolved_order instanceof \WC_Order) {
                    return arraysubs_rest_response(
                        ['renewal_order_id' => $unresolved_order->get_id()],
                        409,
                        __('The renewal invoice has already been created, so this pending plan switch can no longer be cancelled.', 'arraysubs')
                    );
                }

                if (!arraysubs_clear_pending_switch_if_matches($subscription_id, $pending, 'cancelled')) {
                    return arraysubs_rest_response(
                        [],
                        409,
                        __('The pending plan switch changed. Please refresh and try again.', 'arraysubs')
                    );
                }

                if (function_exists('arraysubs_add_subscription_note')) {
                    $actor_label = current_user_can('manage_woocommerce')
                        ? __('admin', 'arraysubs')
                        : __('customer', 'arraysubs');
                    arraysubs_add_subscription_note(
                        $subscription_id,
                        sprintf(
                            /* translators: %s: actor (admin or customer) */
                            __('Pending plan switch cancelled by %s. The next renewal will continue with the current plan.', 'arraysubs'),
                            $actor_label
                        ),
                        'customer',
                        0,
                        [],
                        'subscription'
                    );
                }

                return arraysubs_rest_response(
                    ['subscription_id' => $subscription_id],
                    200,
                    __('Pending plan switch cancelled.', 'arraysubs')
                );
            } finally {
                ActionScheduler::releaseLock(
                    ActionScheduler::HOOK_RENEWAL_INVOICE_CREATION,
                    [$subscription_id]
                );
            }
        } finally {
            arraysubs_release_subscription_mutation_lock($subscription_id);
        }
    }

    /**
     * Get switch history for a subscription
     *
     * @param WP_REST_Request $request Request object
     * @return WP_REST_Response
     */
    public function getSwitchHistory(WP_REST_Request $request): WP_REST_Response
    {
        $subscription_id = absint($request->get_param('id'));

        $subscription = arraysubs_get_subscription($subscription_id);
        if (!$subscription instanceof \WP_Post) {
            return arraysubs_rest_response(
                [],
                404,
                __('Subscription not found', 'arraysubs')
            );
        }

        $history = get_post_meta($subscription_id, '_plan_switch_history', true) ?: [];

        // Enrich with product names
        foreach ($history as &$entry) {
            $old_product = wc_get_product($entry['old_product_id']);
            $new_product = wc_get_product($entry['new_product_id']);

            $entry['old_product_name'] = $old_product ? arraysubs_get_subscription_product_name($old_product) : __('Unknown', 'arraysubs');
            $entry['new_product_name'] = $new_product ? arraysubs_get_subscription_product_name($new_product) : __('Unknown', 'arraysubs');
        }

        return arraysubs_rest_response(
            [
                'subscription_id' => $subscription_id,
                'history' => $history,
            ],
            200,
            __('Switch history retrieved', 'arraysubs')
        );
    }

    /**
     * Get prorated refund amount for cancellation
     *
     * @param WP_REST_Request $request Request object
     * @return WP_REST_Response
     */
    public function getProratedRefund(WP_REST_Request $request): WP_REST_Response
    {
        $subscription_id = absint($request->get_param('id'));

        $refund = ProrationCalculator::calculateProrationRefund($subscription_id);

        if (!$refund['success']) {
            return arraysubs_rest_response(
                [],
                400,
                $refund['error'] ?? __('Failed to calculate refund', 'arraysubs')
            );
        }

        return arraysubs_rest_response(
            $refund,
            200,
            __('Prorated refund calculated', 'arraysubs')
        );
    }

    /**
     * Get plan switching settings
     *
     * @return WP_REST_Response
     */
    public function getSettings(): WP_REST_Response
    {
        $settings = [
            'enabled' => arraysubs_get_setting('plan_switching.enabled', true),
            'allow_upgrades' => arraysubs_get_setting('plan_switching.allow_upgrades', true),
            'allow_downgrades' => arraysubs_get_setting('plan_switching.allow_downgrades', true),
            'allow_crossgrades' => arraysubs_get_setting('plan_switching.allow_crossgrades', true),
            'proration_type' => arraysubs_get_setting('plan_switching.proration_type', 'prorate_immediately'),
            'auto_downgrade_timing' => arraysubs_get_setting('plan_switching.auto_downgrade_timing', 'on_expire'),
            'switch_fees' => arraysubs_get_setting('proration.switch_fees', [
                'upgrade' => 0,
                'downgrade' => 0,
                'crossgrade' => 0,
            ]),
            'rounding_method' => arraysubs_get_setting('proration.rounding_method', 'round'),
        ];

        return arraysubs_rest_response(
            $settings,
            200,
            __('Settings retrieved', 'arraysubs')
        );
    }

    /**
     * Save plan switching settings
     *
     * @param WP_REST_Request $request Request object
     * @return WP_REST_Response
     */
    public function saveSettings(WP_REST_Request $request): WP_REST_Response
    {
        $settings = $request->get_param('settings');

        if (!is_array($settings)) {
            return arraysubs_rest_response(
                [],
                400,
                __('Invalid settings format', 'arraysubs')
            );
        }

        // Sanitize and save settings
        if (isset($settings['enabled'])) {
            arraysubs_update_setting('plan_switching.enabled', (bool) $settings['enabled']);
        }
        if (isset($settings['allow_upgrades'])) {
            arraysubs_update_setting('plan_switching.allow_upgrades', (bool) $settings['allow_upgrades']);
        }
        if (isset($settings['allow_downgrades'])) {
            arraysubs_update_setting('plan_switching.allow_downgrades', (bool) $settings['allow_downgrades']);
        }
        if (isset($settings['allow_crossgrades'])) {
            arraysubs_update_setting('plan_switching.allow_crossgrades', (bool) $settings['allow_crossgrades']);
        }
        if (isset($settings['proration_type'])) {
            $allowed_types = ['prorate_immediately', 'apply_at_renewal', 'no_proration'];
            $type = sanitize_text_field($settings['proration_type']);
            if (in_array($type, $allowed_types, true)) {
                arraysubs_update_setting('plan_switching.proration_type', $type);
            }
        }
        if (isset($settings['auto_downgrade_timing'])) {
            $allowed_timings = ['on_expire', 'on_cancel', 'on_trial_expire'];
            $timing = sanitize_text_field($settings['auto_downgrade_timing']);
            if (in_array($timing, $allowed_timings, true)) {
                arraysubs_update_setting('plan_switching.auto_downgrade_timing', $timing);
            }
        }
        if (isset($settings['switch_fees']) && is_array($settings['switch_fees'])) {
            $fees = [
                'upgrade' => floatval($settings['switch_fees']['upgrade'] ?? 0),
                'downgrade' => floatval($settings['switch_fees']['downgrade'] ?? 0),
                'crossgrade' => floatval($settings['switch_fees']['crossgrade'] ?? 0),
            ];
            arraysubs_update_setting('proration.switch_fees', $fees);
        }
        if (isset($settings['rounding_method'])) {
            $allowed_methods = ['round', 'round_up', 'round_down'];
            $method = sanitize_text_field($settings['rounding_method']);
            if (in_array($method, $allowed_methods, true)) {
                arraysubs_update_setting('proration.rounding_method', $method);
            }
        }

        return arraysubs_rest_response(
            ['saved' => true],
            200,
            __('Settings saved successfully', 'arraysubs')
        );
    }
}
