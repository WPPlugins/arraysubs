<?php

/**
 * Subscription Admin REST Controller
 *
 * REST API endpoints for admin subscription actions.
 *
 * @package ArraySubs\Features\SubscriptionAdmin\REST
 * @since 1.0.0
 */

namespace ArraySubs\Features\SubscriptionAdmin\REST;

defined('ABSPATH') || exit;

use ArraySubs\Supports\BaseRestController;
use ArraySubs\Supports\GatewayMetaStore;
use ArraySubs\Features\PlanSwitching\Services\ProrationCalculator;
use ArraySubs\Features\Refunds\Services\RefundProcessor;
use WP_REST_Request;
use WP_REST_Response;
use WP_Error;

/**
 * Subscription admin REST controller
 */
class SubscriptionController extends BaseRestController
{
    use \ArraySubs\Features\SubscriptionAdmin\Services\SubscriptionAuditTrait;

    /**
     * Enable auto-loading
     *
     * @var bool
     */
    public static $loadable = true;

    /**
     * Initialize controller
     */
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Register REST routes
     *
     * @return void
     */
    public function registerRoutes(): void
    {
        // Get subscription products
        register_rest_route(
            $this->namespace,
            '/subscriptions/products',
            [
                'methods' => 'GET',
                'callback' => [$this, 'getSubscriptionProducts'],
                'permission_callback' => [$this, 'checkAdminPermission'],
            ]
        );

        // Get subscription detail
        register_rest_route(
            $this->namespace,
            '/subscriptions/(?P<id>\d+)/detail',
            [
                'methods' => 'GET',
                'callback' => [$this, 'getSubscriptionDetail'],
                'permission_callback' => [$this, 'checkAdminPermission'],
                'args' => [
                    'id' => [
                        'required' => true,
                        'type' => 'integer',
                        'sanitize_callback' => 'absint',
                    ],
                ],
            ]
        );

        // Inspect subscription metadata on demand.
        register_rest_route(
            $this->namespace,
            '/subscriptions/(?P<id>\d+)/metadata',
            [
                'methods' => 'GET',
                'callback' => [$this, 'getSubscriptionMetadata'],
                'permission_callback' => [$this, 'checkSubscriptionEditPermission'],
                'args' => [
                    'id' => [
                        'required' => true,
                        'type' => 'integer',
                        'sanitize_callback' => 'absint',
                    ],
                ],
            ]
        );

        // Update subscription
        register_rest_route(
            $this->namespace,
            '/subscriptions/(?P<id>\d+)/update',
            [
                'methods' => 'POST',
                'callback' => [$this, 'updateSubscription'],
                'permission_callback' => [$this, 'checkSubscriptionEditPermission'],
                'args' => [
                    'id' => [
                        'required' => true,
                        'type' => 'integer',
                        'sanitize_callback' => 'absint',
                    ],
                ],
            ]
        );

        // Change subscription status
        register_rest_route(
            $this->namespace,
            '/subscriptions/(?P<id>\d+)/status',
            [
                'methods' => 'POST',
                'callback' => [$this, 'changeStatus'],
                'permission_callback' => [$this, 'checkAdminPermission'],
                'args' => [
                    'id' => [
                        'required' => true,
                        'type' => 'integer',
                        'sanitize_callback' => 'absint',
                    ],
                    'status' => [
                        'required' => true,
                        'type' => 'string',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                ],
            ]
        );

        // Cancel subscription
        register_rest_route(
            $this->namespace,
            '/subscriptions/(?P<id>\d+)/cancel',
            [
                'methods' => 'POST',
                'callback' => [$this, 'cancelSubscription'],
                'permission_callback' => [$this, 'checkAdminPermission'],
                'args' => [
                    'id' => [
                        'required' => true,
                        'type' => 'integer',
                        'sanitize_callback' => 'absint',
                    ],
                    'cancel_type' => [
                        'required' => false,
                        'type' => 'string',
                        'default' => 'immediate',
                        'enum' => ['immediate', 'end_of_period'],
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'reason' => [
                        'required' => false,
                        'type' => 'string',
                        'sanitize_callback' => 'sanitize_textarea_field',
                    ],
                ],
            ]
        );

        // Undo scheduled cancellation
        register_rest_route(
            $this->namespace,
            '/subscriptions/(?P<id>\d+)/undo-cancellation',
            [
                'methods' => 'POST',
                'callback' => [$this, 'undoCancellation'],
                'permission_callback' => [$this, 'checkAdminPermission'],
                'args' => [
                    'id' => [
                        'required' => true,
                        'type' => 'integer',
                        'sanitize_callback' => 'absint',
                    ],
                ],
            ]
        );

        // Update shipping address
        register_rest_route(
            $this->namespace,
            '/subscriptions/(?P<id>\d+)/shipping',
            [
                'methods' => 'POST',
                'callback' => [$this, 'updateShippingAddress'],
                'permission_callback' => [$this, 'checkAdminPermission'],
                'args' => [
                    'id' => [
                        'required' => true,
                        'type' => 'integer',
                        'sanitize_callback' => 'absint',
                    ],
                    'shipping_address' => [
                        'required' => false,
                        'type' => 'object',
                    ],
                    'shipping_type' => [
                        'required' => false,
                        'type' => 'string',
                        'enum' => ['one-time', 'recurring'],
                    ],
                    'renewal_shipping_total' => [
                        'required' => false,
                        'type' => 'number',
                    ],
                ],
            ]
        );

        // Manually retry a failed renewal payment
        register_rest_route(
            $this->namespace,
            '/subscriptions/(?P<id>\d+)/retry-payment',
            [
                'methods' => 'POST',
                'callback' => [$this, 'retryPayment'],
                'permission_callback' => [$this, 'checkAdminPermission'],
                'args' => [
                    'id' => [
                        'required' => true,
                        'type' => 'integer',
                        'sanitize_callback' => 'absint',
                    ],
                ],
            ]
        );

        // Sync subscription state from gateway
        register_rest_route(
            $this->namespace,
            '/subscriptions/(?P<id>\d+)/gateway-sync',
            [
                'methods' => 'POST',
                'callback' => [$this, 'gatewaySync'],
                'permission_callback' => [$this, 'checkAdminPermission'],
                'args' => [
                    'id' => [
                        'required' => true,
                        'type' => 'integer',
                        'sanitize_callback' => 'absint',
                    ],
                ],
            ]
        );

        // Get a customer's profile (billing/shipping) for prefilling the form
        register_rest_route(
            $this->namespace,
            '/subscriptions/customer/(?P<id>\d+)',
            [
                'methods' => 'GET',
                'callback' => [$this, 'getCustomerProfile'],
                'permission_callback' => [$this, 'checkAdminPermission'],
                'args' => [
                    'id' => [
                        'required' => true,
                        'type' => 'integer',
                        'sanitize_callback' => 'absint',
                    ],
                ],
            ]
        );
    }

    /**
     * Get a customer's profile data (billing + shipping) for prefilling the
     * Add/Edit Subscription form.
     *
     * @param WP_REST_Request $request Request object
     * @return WP_REST_Response|WP_Error Response
     */
    public function getCustomerProfile(WP_REST_Request $request)
    {
        $customer_id = (int) $request->get_param('id');
        $user = get_userdata($customer_id);

        if (!$user) {
            return new WP_Error(
                'not_found',
                __('Customer not found', 'arraysubs'),
                ['status' => 404]
            );
        }

        $customer = new \WC_Customer($customer_id);

        $billing = [
            'first_name' => $customer->get_billing_first_name(),
            'last_name' => $customer->get_billing_last_name(),
            'company' => $customer->get_billing_company(),
            'address_1' => $customer->get_billing_address_1(),
            'address_2' => $customer->get_billing_address_2(),
            'city' => $customer->get_billing_city(),
            'state' => $customer->get_billing_state(),
            'postcode' => $customer->get_billing_postcode(),
            'country' => $customer->get_billing_country(),
            'email' => $customer->get_billing_email(),
            'phone' => $customer->get_billing_phone(),
        ];

        $shipping = [
            'first_name' => $customer->get_shipping_first_name(),
            'last_name' => $customer->get_shipping_last_name(),
            'company' => $customer->get_shipping_company(),
            'address_1' => $customer->get_shipping_address_1(),
            'address_2' => $customer->get_shipping_address_2(),
            'city' => $customer->get_shipping_city(),
            'state' => $customer->get_shipping_state(),
            'postcode' => $customer->get_shipping_postcode(),
            'country' => $customer->get_shipping_country(),
            'phone' => $customer->get_shipping_phone(),
        ];

        // Fall back to the account first/last name when billing names are empty.
        if ('' === $billing['first_name']) {
            $billing['first_name'] = $user->first_name;
        }
        if ('' === $billing['last_name']) {
            $billing['last_name'] = $user->last_name;
        }

        // Fall back to billing/account names so manual subscriptions start
        // with a complete editable address profile when shipping is empty.
        if ('' === $shipping['first_name']) {
            $shipping['first_name'] = $billing['first_name'];
        }
        if ('' === $shipping['last_name']) {
            $shipping['last_name'] = $billing['last_name'];
        }

        $email = $customer->get_billing_email();
        if ('' === $email) {
            $email = $user->user_email;
        }
        if ('' === $billing['email']) {
            $billing['email'] = $email;
        }

        $data = [
            'customer_id' => $customer_id,
            'email' => $email,
            'account' => [
                'first_name' => $user->first_name,
                'last_name' => $user->last_name,
                'display_name' => $user->display_name,
                'email' => $user->user_email,
                'username' => $user->user_login,
            ],
            'billing' => $billing,
            'shipping' => $shipping,
            'additional_shipping_addresses' => $this->getAdditionalShippingAddresses($customer_id),
        ];

        return arraysubs_rest_response(
            $data,
            200,
            __('Customer profile retrieved successfully', 'arraysubs')
        );
    }

    /**
     * Get additional shipping addresses saved by core member management.
     *
     * @param int $customer_id Customer/user ID.
     * @return array<int, array<string, string>>
     */
    private function getAdditionalShippingAddresses(int $customer_id): array
    {
        $addresses = get_user_meta($customer_id, '_arraysubs_additional_shipping_addresses', true);

        return is_array($addresses) ? array_values($addresses) : [];
    }

    /**
     * Check admin permission for subscription admin endpoints.
     *
     * @return bool
     */
    public function checkAdminPermission(): bool
    {
        return current_user_can('manage_woocommerce') || current_user_can('manage_options');
    }

    /** Resolve the record and its capability rather than authorizing arbitrary post IDs. */
    public function checkSubscriptionEditPermission(WP_REST_Request $request)
    {
        if (!$this->checkAdminPermission()) {
            return false;
        }
        $subscription = arraysubs_get_subscription(absint($request->get_param('id')));
        if (!$subscription instanceof \WP_Post) {
            return new WP_Error('not_found', __('Subscription not found.', 'arraysubs'), ['status' => 404]);
        }
        return current_user_can('edit_post', $subscription->ID);
    }

    /** Load all metadata only when the administrator expands its inspector. */
    public function getSubscriptionMetadata(WP_REST_Request $request)
    {
        $subscription = arraysubs_get_subscription(absint($request->get_param('id')));
        if (!$subscription instanceof \WP_Post) {
            return new WP_Error('not_found', __('Subscription not found.', 'arraysubs'), ['status' => 404]);
        }
        return arraysubs_rest_response([
            'metadata' => \ArraySubs\Features\SubscriptionAdmin\Services\SubscriptionMetadata::forSubscription($subscription->ID),
        ], 200);
    }

    /**
     * Get all subscription products
     *
     * @param WP_REST_Request $request Request object
     * @return WP_REST_Response|WP_Error Response
     */
    public function getSubscriptionProducts(WP_REST_Request $request)
    {
        $args = [
            'post_type' => 'product',
            'posts_per_page' => -1,
            'post_status' => 'publish',
        ];

        $query = new \WP_Query($args);
        $products = [];

        if ($query->have_posts()) {
            while ($query->have_posts()) {
                $query->the_post();
                $product_id = get_the_ID();
                $product = wc_get_product($product_id);

                if (!$product) {
                    continue;
                }

                $is_simple_subscription = false;
                $is_variable_with_subscriptions = false;

                // Check if simple/external product is a subscription
                if ($product->is_type('simple') || $product->is_type('external')) {
                    $is_simple_subscription = arraysubs_is_subscription_product($product);
                }

                // Check if variable product has subscription variations
                if ($product->is_type('variable')) {
                    $variation_ids = $product->get_children();
                    foreach ($variation_ids as $variation_id) {
                        if (arraysubs_is_subscription_product($variation_id)) {
                            $is_variable_with_subscriptions = true;
                            break;
                        }
                    }
                }

                // Skip if not a subscription product at all
                if (!$is_simple_subscription && !$is_variable_with_subscriptions) {
                    continue;
                }

                // Get subscription data for simple products
                $subscription_data = null;
                if ($is_simple_subscription) {
                    $subscription_data = arraysubs_get_product_subscription_data($product);
                }

                $product_data = [
                    'id' => $product_id,
                    'name' => $product->get_name(),
                    'type' => $product->get_type(),
                    'price' => $product->get_price(),
                    'subscription_data' => $subscription_data,
                ];

                // If variable product, get only subscription variations
                if ($product->is_type('variable') && $is_variable_with_subscriptions) {
                    $variations = [];
                    $variation_ids = $product->get_children();

                    foreach ($variation_ids as $variation_id) {
                        // Only include variations that are subscriptions
                        if (!arraysubs_is_subscription_product($variation_id)) {
                            continue;
                        }

                        $variation = wc_get_product($variation_id);
                        if ($variation) {
                            $variation_subscription_data = arraysubs_get_product_subscription_data($variation);
                            $variations[] = [
                                'id' => $variation_id,
                                'name' => $variation->get_name(),
                                'price' => $variation->get_price(),
                                'attributes' => $variation->get_variation_attributes(),
                                'subscription_data' => $variation_subscription_data,
                            ];
                        }
                    }
                    $product_data['variations'] = $variations;
                }

                $products[] = $product_data;
            }
            wp_reset_postdata();
        }

        return arraysubs_rest_response(
            $products,
            200,
            __('Subscription products retrieved successfully', 'arraysubs')
        );
    }

    /**
     * Get comprehensive subscription detail
     *
     * @param WP_REST_Request $request Request object
     * @return WP_REST_Response|WP_Error Response
     */
    public function getSubscriptionDetail(WP_REST_Request $request)
    {
        $subscription_id = $request->get_param('id');
        $subscription = arraysubs_get_subscription($subscription_id);

        if (!$subscription) {
            return new WP_Error(
                'not_found',
                __('Subscription not found', 'arraysubs'),
                ['status' => 404]
            );
        }

        // Gather all subscription data
        $effective_recurring_amount = function_exists('arraysubs_get_subscription_effective_recurring_amount')
            ? arraysubs_get_subscription_effective_recurring_amount($subscription_id)
            : (float) get_post_meta($subscription_id, '_recurring_amount', true);
        $active_retention_discount = function_exists('arraysubs_get_subscription_active_retention_discount')
            ? arraysubs_get_subscription_active_retention_discount($subscription_id)
            : null;
        $base_recurring_amount = (float) ($active_retention_discount['base_amount'] ?? get_post_meta($subscription_id, '_recurring_amount', true));
        $billing_period = (string) get_post_meta($subscription_id, '_billing_period', true);
        $billing_interval = (int) get_post_meta($subscription_id, '_billing_interval', true);
        $billing_schedule_display = 'lifetime' === $billing_period
            ? __('Lifetime Deal', 'arraysubs')
            : sprintf(
                /* translators: %s: translated billing duration such as "1 day" or "2 months". */
                __('Every %s', 'arraysubs'),
                arraysubs_get_duration_string(max(1, $billing_interval), $billing_period)
            );
        $created_date_gmt = $subscription->post_date_gmt;

        if (empty($created_date_gmt) || $created_date_gmt === '0000-00-00 00:00:00') {
            $created_date_gmt = get_gmt_from_date($subscription->post_date);
        }

        // Only a retry that is actually queued has a next attempt time.
        $next_retry_at = arraysubs_get_payment_retry_next_attempt_at((int) $subscription_id);

        $last_saved_at = (int) get_post_meta($subscription_id, '_arraysubs_details_last_saved_at', true);

        $data = [
            'id' => $subscription->ID,
            'details_last_saved_at' => $last_saved_at > 0 ? arraysubs_format_timestamp_local($last_saved_at) : '',
            'title' => $subscription->post_title,
            'status' => $subscription->post_status,
            'created_date' => $subscription->post_date,
            'created_date_gmt' => $created_date_gmt,
            'created_date_display' => $created_date_gmt ? arraysubs_format_date_local($created_date_gmt) : '',

            // Customer info
            'customer_id' => (int) get_post_meta($subscription_id, '_customer_id', true),
            'customer_email' => get_post_meta($subscription_id, '_customer_email', true),
            'invoice_email' => get_post_meta($subscription_id, '_invoice_email', true),

            // Product info
            'product_id' => (int) get_post_meta($subscription_id, '_product_id', true),
            'variation_id' => (int) get_post_meta($subscription_id, '_variation_id', true),
            'quantity' => (int) get_post_meta($subscription_id, '_quantity', true),

            // Billing info
            'billing_period' => $billing_period,
            'billing_interval' => $billing_interval,
            'billing_schedule_display' => $billing_schedule_display,
            'subscription_length' => (int) get_post_meta($subscription_id, '_subscription_length', true),

            // Pricing
            'subscription_price' => (float) get_post_meta($subscription_id, '_subscription_price', true),
            'recurring_amount' => (float) get_post_meta($subscription_id, '_recurring_amount', true),
            'base_recurring_amount' => $base_recurring_amount,
            'effective_recurring_amount' => (float) $effective_recurring_amount,
            'active_retention_discount' => $active_retention_discount,
            'signup_fee' => (float) get_post_meta($subscription_id, '_signup_fee', true),
            'currency' => get_post_meta($subscription_id, '_currency', true),
            'enable_different_renewal_price' => get_post_meta($subscription_id, '_enable_different_renewal_price', true) === 'yes',
            'different_renewal_price' => (float) get_post_meta($subscription_id, '_different_renewal_price', true),
            'different_renewal_price_after' => (int) get_post_meta($subscription_id, '_different_renewal_price_after', true),
            'completed_payments' => (int) get_post_meta($subscription_id, '_completed_payments', true),

            // Total paid — calculated from actual paid orders, not from the completed_payments counter.
            // The counter increments for trial starts (where the order total is $0), so multiplying
            // recurring_amount × completed_payments gives a wrong result for trial subscriptions.
            'total_paid' => $this->calculateTotalPaid($subscription_id),

            // Dates
            'start_date' => get_post_meta($subscription_id, '_start_date', true),
            'start_date_display' => arraysubs_format_date_local((string) get_post_meta($subscription_id, '_start_date', true)),
            'next_payment_date' => get_post_meta($subscription_id, '_next_payment_date', true),
            'next_payment_date_display' => arraysubs_format_date_local((string) get_post_meta($subscription_id, '_next_payment_date', true)),
            'last_payment_date' => get_post_meta($subscription_id, '_last_payment_date', true),
            'last_payment_date_display' => arraysubs_format_date_local((string) get_post_meta($subscription_id, '_last_payment_date', true)),
            'end_date' => get_post_meta($subscription_id, '_end_date', true),
            'end_date_display' => arraysubs_format_date_local((string) get_post_meta($subscription_id, '_end_date', true)),

            // Trial
            'trial_length' => (int) get_post_meta($subscription_id, '_trial_length', true),
            'trial_period' => get_post_meta($subscription_id, '_trial_period', true),
            'trial_end_date' => get_post_meta($subscription_id, '_trial_end_date', true),
            'trial_end_date_display' => arraysubs_format_date_local((string) get_post_meta($subscription_id, '_trial_end_date', true)),

            // Payment
            'payment_method' => get_post_meta($subscription_id, '_payment_method', true),
            'payment_method_title' => get_post_meta($subscription_id, '_payment_method_title', true),

            // Addresses
            'billing_address' => arraysubs_get_subscription_address($subscription_id, '_billing_address'),
            'shipping_address' => arraysubs_get_subscription_address($subscription_id, '_shipping_address'),

            // Related orders
            'parent_order_id' => (int) get_post_meta($subscription_id, '_parent_order_id', true),
            'order_ids' => json_decode(get_post_meta($subscription_id, '_order_ids', true) ?: '[]', true),

            // Meta flags
            'meta' => [
                '_waiting_cancellation' => (bool) get_post_meta($subscription_id, '_waiting_cancellation', true),
                '_cancellation_scheduled_date' => get_post_meta($subscription_id, '_cancellation_scheduled_date', true),
                '_cancellation_reason' => get_post_meta($subscription_id, '_cancellation_reason', true),
                '_last_payment_failure' => get_post_meta($subscription_id, '_last_payment_failure', true) ?: null,
                '_payment_gateway' => get_post_meta($subscription_id, '_payment_gateway', true) ?: null,
                '_payment_retry_attempts' => (int) get_post_meta($subscription_id, '_payment_retry_attempts', true),
                '_payment_retry_next_attempt_at' => null !== $next_retry_at ? gmdate('Y-m-d H:i:s', $next_retry_at) : null,
                '_pending_renewal_order_id' => (int) get_post_meta($subscription_id, '_pending_renewal_order_id', true),
                '_pending_switch' => get_post_meta($subscription_id, '_pending_switch', true) ?: null,
            ],

            // Cancellation details (full history)
            'cancellation' => $this->getCancellationDetails($subscription_id),
            'cancellation_reasons' => $this->getCancellationReasonsForResponse(),

            // Enriched deferred plan-switch data for admin/support visibility.
            'pending_switch' => function_exists('arraysubs_get_pending_switch_details')
                ? arraysubs_get_pending_switch_details($subscription_id)
                : null,

            // Computed action availability — explicit so the JSX does not
            // have to guess from raw meta keys. Pro can extend `gateway_info`
            // via the `arraysubs_subscription_detail_data` filter below to
            // describe whether the gateway supports automatic billing /
            // sync. `can_retry_payment` and `can_sync_gateway` are the
            // canonical signals the admin UI buttons should gate on.
            'actions' => $this->buildActionState($subscription_id),

            // Shipping details
            'shipping' => [
                'needs_shipping' => get_post_meta($subscription_id, '_arraysubs_needs_shipping', true) === 'yes',
                'shipping_type' => get_post_meta($subscription_id, '_arraysubs_shipping_type', true) ?: 'recurring',
                'shipping_method_id' => get_post_meta($subscription_id, '_arraysubs_shipping_method_id', true),
                'shipping_method_title' => get_post_meta($subscription_id, '_arraysubs_shipping_method_title', true),
                'shipping_total' => (float) get_post_meta($subscription_id, '_arraysubs_shipping_total', true),
                'renewal_shipping_total' => (float) get_post_meta($subscription_id, '_arraysubs_renewal_shipping_total', true),
                'initial_shipping_paid' => get_post_meta($subscription_id, '_arraysubs_initial_shipping_paid', true) === 'yes',
            ],
        ];

        // Get customer details
        if ($data['customer_id']) {
            $customer = get_userdata($data['customer_id']);
            if ($customer) {
                $data['customer'] = [
                    'id' => $customer->ID,
                    'display_name' => $customer->display_name,
                    'user_login' => $customer->user_login,
                    'email' => $customer->user_email,
                    'avatar_url' => get_avatar_url($customer->ID, ['size' => 96]),
                    'registered' => $customer->user_registered,
                    'registered_display' => arraysubs_format_date_local((string) $customer->user_registered),
                ];
            }
        }

        // Get product details
        if ($data['product_id']) {
            $product_id = $data['variation_id'] ?: $data['product_id'];
            $product = wc_get_product($product_id);
            if ($product) {
                $product_data = [
                    'id' => $product->get_id(),
                    'name' => $product->get_name(),
                    'sku' => $product->get_sku(),
                    'image' => wp_get_attachment_image_url($product->get_image_id(), 'thumbnail'),
                    'permalink' => $product->get_permalink(),
                    'type' => $product->get_type(),
                ];

                // If this is a variation, include parent product info and variation attributes
                if ($product->is_type('variation')) {
                    $parent_product = wc_get_product($product->get_parent_id());
                    if ($parent_product) {
                        $product_data['parent_id'] = $parent_product->get_id();
                        $product_data['parent_name'] = $parent_product->get_name();
                        // If variation image is missing, use parent image
                        if (!$product_data['image']) {
                            $product_data['image'] = wp_get_attachment_image_url($parent_product->get_image_id(), 'thumbnail');
                        }
                    }
                    // Get variation attributes
                    $attributes = $product->get_variation_attributes();
                    $product_data['variation_attributes'] = [];
                    foreach ($attributes as $attr_name => $attr_value) {
                        $taxonomy = str_replace('attribute_', '', $attr_name);
                        $term = get_term_by('slug', $attr_value, $taxonomy);
                        $product_data['variation_attributes'][] = [
                            'name' => wc_attribute_label($taxonomy),
                            'value' => $term ? $term->name : $attr_value,
                        ];
                    }
                }

                $data['product'] = $product_data;
            }
        }

        // Get all related orders
        $data['orders'] = [];
        $order_ids = array_filter(array_map('absint', $data['order_ids']));
        foreach ($order_ids as $order_id) {
            $order = wc_get_order($order_id);
            if ($order) {
                $order_created = $order->get_date_created();
                $order_timestamp = $order_created ? $order_created->getTimestamp() : 0;
                $order_data = [
                    'id' => $order->get_id(),
                    'date' => $order_timestamp > 0 ? gmdate('Y-m-d H:i:s', $order_timestamp) : '',
                    'date_timestamp' => $order_timestamp,
                    'date_display' => $order_timestamp > 0 ? arraysubs_format_timestamp_local($order_timestamp) : '',
                    'status' => $order->get_status(),
                    'total' => $order->get_total(),
                    'formatted_total' => wp_strip_all_tags(html_entity_decode($order->get_formatted_order_total())),
                    'is_renewal' => $order->get_meta('_is_renewal_order') === 'yes',
                ];

                // Add refund information
                $total_refunded = floatval($order->get_total_refunded());
                $order_data['total_refunded'] = $total_refunded;
                $order_data['formatted_refunded'] = $total_refunded > 0
                    ? wp_strip_all_tags(html_entity_decode(wc_price($total_refunded, ['currency' => $order->get_currency()])))
                    : '';
                $order_data['is_fully_refunded'] = ($order->get_total() - $total_refunded) < 0.01;
                $order_data['refunds'] = [];

                // Get individual refunds
                foreach ($order->get_refunds() as $refund) {
                    $refund_created = $refund->get_date_created();
                    $refund_timestamp = $refund_created ? $refund_created->getTimestamp() : 0;
                    $order_data['refunds'][] = [
                        'id' => $refund->get_id(),
                        'date' => $refund_timestamp > 0 ? gmdate('Y-m-d H:i:s', $refund_timestamp) : '',
                        'date_timestamp' => $refund_timestamp,
                        'date_display' => $refund_timestamp > 0 ? arraysubs_format_timestamp_local($refund_timestamp) : '',
                        'amount' => abs(floatval($refund->get_total())),
                        'formatted_amount' => wp_strip_all_tags(html_entity_decode(wc_price(abs($refund->get_total()), ['currency' => $order->get_currency()]))),
                        'reason' => $refund->get_reason(),
                    ];
                }

                $data['orders'][] = $order_data;
            }
        }

        // Add total refunded for the subscription
        $data['total_refunded'] = floatval(get_post_meta($subscription_id, '_total_refunded', true));
        $data['formatted_total_refunded'] = $data['total_refunded'] > 0
            ? wp_strip_all_tags(html_entity_decode(wc_price($data['total_refunded'], ['currency' => $data['currency']])))
            : '';

        // Sort orders by date descending (newest first)
        usort($data['orders'], function ($a, $b) {
            return $b['date_timestamp'] - $a['date_timestamp'];
        });

        /**
         * Filter subscription detail data before returning.
         *
         * Allows addons (e.g. pro) to append gateway, payment method,
         * or other extended information to the subscription detail response.
         *
         * @param array $data            The subscription detail data.
         * @param int   $subscription_id The subscription post ID.
         */
        $data = apply_filters('arraysubs_subscription_detail_data', $data, $subscription_id);

        return arraysubs_rest_response($data, 200);
    }

    /**
     * Calculate the total amount actually paid for a subscription.
     *
     * Sums this subscription's share of every paid (completed / processing)
     * order linked to it. This is the authoritative value — DO NOT use
     * recurring_amount × completed_payments because the completed_payments
     * counter is incremented for trial starts where the order total is $0.
     *
     * An order can be shared: a checkout with several subscriptions, or a
     * bundle or box order that its zero-priced child subscriptions keep in
     * their history. Only the lines that belong to this subscription count,
     * so a child never shows its parent's money.
     *
     * @param int $subscription_id The subscription post ID.
     * @return float Total amount paid.
     */
    private function calculateTotalPaid(int $subscription_id): float
    {
        $order_ids = arraysubs_normalize_subscription_order_ids(
            get_post_meta($subscription_id, '_order_ids', true)
        );

        $total_units = 0;

        foreach ($order_ids as $order_id) {
            $order = wc_get_order($order_id);

            if ($order instanceof \WC_Order && $order->is_paid()) {
                $total_units += arraysubs_currency_amount_to_minor_units(
                    $this->getOrderAmountPaidForSubscription($order, $subscription_id)
                );
            }
        }

        return $total_units / (10 ** max(0, wc_get_price_decimals()));
    }

    /**
     * The part of a paid order that belongs to one subscription.
     *
     * Uses the shared per-subscription charge attribution. When that cannot
     * split the order (a zero total, or a discount or credit no subscription
     * owns, which the refund-safe attribution refuses to split), the order
     * counts in full for its only charge owner, such as a bundle or box whose
     * zero-priced children never own the charge; an order shared by several
     * owners counts only the lines attributed to this subscription.
     *
     * @param \WC_Order $order           Paid order.
     * @param int       $subscription_id Subscription ID.
     * @return float Amount paid for the subscription on this order.
     */
    private function getOrderAmountPaidForSubscription(\WC_Order $order, int $subscription_id): float
    {
        $charges = arraysubs_get_subscription_order_charge_amounts($order);

        if (!empty($charges)) {
            return (float) ($charges[$subscription_id] ?? 0.0);
        }

        $owns_charge = static function (int $candidate_id) use ($order): bool {
            /** This filter is documented in arraysubs/src/functions/order-subscription-link.php */
            return (bool) apply_filters('arraysubs_subscription_owns_order_charge', true, $order, $candidate_id);
        };

        if (!$owns_charge($subscription_id)) {
            return 0.0;
        }

        $owner_ids = array_values(array_filter(
            array_unique(array_filter(array_map('absint', arraysubs_get_subscription_ids_for_order($order)))),
            $owns_charge
        ));

        if ($owner_ids === [$subscription_id]) {
            return max(0.0, (float) $order->get_total());
        }

        $amount = 0.0;

        foreach ($order->get_items(['line_item', 'fee', 'shipping']) as $item) {
            $item_amounts = arraysubs_get_order_item_subscription_charge_amounts($item, $order);
            $amount += (float) ($item_amounts[$subscription_id] ?? 0.0);
        }

        return max(0.0, $amount);
    }

    /** Update through the same validated domain service as PHP integrations. */
    public function updateSubscription(WP_REST_Request $request)
    {
        $result = (new \ArraySubs\Features\SubscriptionAdmin\Services\SubscriptionMutation())->update(
            absint($request->get_param('id')),
            is_array($request->get_json_params()) ? $request->get_json_params() : []
        );
        if (is_wp_error($result)) {
            return $result;
        }

        $last_saved_at = time();
        update_post_meta(absint($request->get_param('id')), '_arraysubs_details_last_saved_at', $last_saved_at);
        $result['details_last_saved_at'] = arraysubs_format_timestamp_local($last_saved_at);

        return arraysubs_rest_response($result, 200, __('Subscription updated successfully', 'arraysubs'));
    }

    /** Change status through the shared serialized lifecycle service. */
    public function changeStatus(WP_REST_Request $request)
    {
        $status = $request->get_param('status');
        if (!is_string($status)) {
            return new WP_Error('invalid_status', __('Invalid subscription status', 'arraysubs'), ['status' => 400]);
        }
        $result = (new \ArraySubs\Features\SubscriptionAdmin\Services\SubscriptionMutation())->update(
            absint($request->get_param('id')), ['status' => $status]
        );
        return is_wp_error($result) ? $result : arraysubs_rest_response($result, 200, __('Subscription status updated', 'arraysubs'));
    }

    /**
     * Cancel subscription
     *
     * Supports two cancellation modes:
     * - immediate: Cancels subscription right now
     * - end_of_period: Sets _waiting_cancellation meta, subscription remains active until next payment date
     *
     * @param WP_REST_Request $request Request object
     * @return WP_REST_Response|WP_Error Response
     */
    public function cancelSubscription(WP_REST_Request $request)
    {
        $subscription_id = (int) $request->get_param('id');
        $cancel_type = $request->get_param('cancel_type') ?: 'immediate';
        $reason = sanitize_key($request->get_param('reason') ?? '');
        $reason_details = $this->sanitizeCancellationReasonDetails($request->get_param('reason_details'));

        $subscription = arraysubs_get_subscription($subscription_id);
        if (!$subscription instanceof \WP_Post) {
            return new \WP_Error(
                'subscription_not_found',
                __('Subscription not found', 'arraysubs'),
                ['status' => 404]
            );
        }

        $current_status = $subscription->post_status;
        $cancellable_statuses = ['arraysubs-active', 'arraysubs-paused', 'arraysubs-on-hold', 'arraysubs-trial', 'arraysubs-pending'];
        if (!in_array($current_status, $cancellable_statuses, true)) {
            return new \WP_Error(
                'cannot_cancel',
                __('This subscription cannot be cancelled', 'arraysubs'),
                ['status' => 400]
            );
        }

        $cancelled_by = 'admin:' . get_current_user_id();

        // Delegate to the canonical helpers. They:
        //  - update lifecycle meta (_cancellation_type, _cancelled_by,
        //    _cancelled_date) BEFORE wp_update_post() so the
        //    transition_post_status listener (AutoNotes) sees the final
        //    state and produces the correct note;
        //  - clear _waiting_cancellation / _cancellation_scheduled_date
        //    when an immediate cancel overrides a scheduled one,
        //    eliminating the "Cancelled + Cancels at end of period"
        //    double-badge UI conflict;
        //  - mark _cancellation_override_scheduled when overriding so
        //    AutoNotes can describe the override accurately;
        //  - fire the canonical lifecycle actions
        //    (arraysubs_data_waiting_cancellation /
        //    arraysubs_data_cancelled) that emails, gateway sync, and
        //    the renewal-pipeline guards listen on.
        if ($cancel_type === 'end_of_period') {
            $ok = arraysubs_schedule_cancellation($subscription_id, $reason, $cancelled_by, $reason_details);
        } else {
            $ok = arraysubs_cancel_subscription_immediately($subscription_id, $reason, $cancelled_by, $reason_details);
        }

        if (!$ok) {
            return new \WP_Error(
                'cancel_failed',
                __('Failed to cancel subscription', 'arraysubs'),
                ['status' => 500]
            );
        }

        $is_scheduled = arraysubs_is_waiting_cancellation($subscription_id);
        $new_status = get_post_status($subscription_id) ?: $current_status;

        return arraysubs_rest_response(
            [
                'subscription_id' => $subscription_id,
                'status' => $new_status,
                'waiting_cancellation' => $is_scheduled,
                'cancel_type' => $is_scheduled ? 'end_of_period' : 'immediate',
            ],
            200,
            $is_scheduled
                ? __('Subscription scheduled for cancellation', 'arraysubs')
                : __('Subscription cancelled', 'arraysubs')
        );
    }

    /**
     * Undo a scheduled cancellation
     *
     * Removes the _waiting_cancellation meta flag, allowing the subscription
     * to continue renewing normally.
     *
     * @param WP_REST_Request $request Request object
     * @return WP_REST_Response|WP_Error Response
     */
    public function undoCancellation(WP_REST_Request $request)
    {
        $subscription_id = (int) $request->get_param('id');
        $subscription = arraysubs_get_subscription($subscription_id);

        if (!$subscription instanceof \WP_Post) {
            return new WP_Error(
                'not_found',
                __('Subscription not found', 'arraysubs'),
                ['status' => 404]
            );
        }

        if (!arraysubs_is_waiting_cancellation($subscription_id)) {
            return new WP_Error(
                'not_scheduled',
                __('This subscription is not scheduled for cancellation', 'arraysubs'),
                ['status' => 400]
            );
        }

        // Delegate to the canonical helper. It clears the scheduled-
        // cancel meta, unschedules the queued cancel job, adds the
        // appropriate note, and fires arraysubs_data_cancellation_undone
        // — which our renewal-pipeline listener uses to re-arm the
        // per-subscription renewal jobs that arraysubs_schedule_cancellation
        // had unscheduled.
        $undone_by = 'admin:' . get_current_user_id();
        $ok = arraysubs_undo_scheduled_cancellation($subscription_id, $undone_by);

        if (!$ok) {
            return new WP_Error(
                'undo_failed',
                __('Failed to remove scheduled cancellation', 'arraysubs'),
                ['status' => 500]
            );
        }

        return arraysubs_rest_response(
            [
                'subscription_id' => $subscription_id,
                'status' => get_post_status($subscription_id) ?: $subscription->post_status,
            ],
            200,
            __('Scheduled cancellation removed successfully', 'arraysubs')
        );
    }

    /**
     * Build the explicit action-availability state for the admin UI.
     *
     * The UI gates buttons (Retry payment, Sync from Gateway) on these
     * fields rather than guessing from raw meta keys. Pro should extend
     * this via the `arraysubs_subscription_detail_data` filter — adding
     * a `gateway_info` block (slug, supports_sync, supports_auto_renew,
     * etc.) without rewriting the actions block.
     *
     * @param int $subscription_id Subscription ID
     * @return array<string, mixed>
     */
    private function buildActionState(int $subscription_id): array
    {
        $subscription = get_post($subscription_id);
        $status = $subscription ? $subscription->post_status : '';

        $payment_gateway = (string) get_post_meta($subscription_id, '_payment_gateway', true);
        $last_failure = get_post_meta($subscription_id, '_last_payment_failure', true);
        $pending_renewal_id = (int) get_post_meta($subscription_id, '_pending_renewal_order_id', true);
        $waiting_cancel = (bool) get_post_meta($subscription_id, '_waiting_cancellation', true);

        $live_statuses = ['arraysubs-active', 'arraysubs-paused', 'arraysubs-on-hold', 'arraysubs-pending', 'arraysubs-trial'];
        $is_live = in_array($status, $live_statuses, true);

        // Manual retry is offered when there's a recorded failure AND the
        // subscription is in a state where retrying makes sense.
        $can_retry_payment = $is_live && 'arraysubs-paused' !== $status && !empty($last_failure);

        // Gateway sync is offered when the subscription is on a payment
        // gateway (pro-managed). The actual capability check for whether
        // the gateway supports sync lives in Pro and is exposed via
        // `gateway_info.supports_sync` — JSX should AND both flags.
        $can_sync_gateway = $is_live && $payment_gateway !== '';

        $prorated_refund = $this->buildProratedRefundActionState($subscription_id, $is_live);

        return [
            'status' => $status,
            'can_retry_payment' => $can_retry_payment,
            'can_sync_gateway' => $can_sync_gateway,
            'can_prorated_refund' => $prorated_refund['available'],
            'prorated_refund' => $prorated_refund,
            'payment_gateway' => $payment_gateway ?: null,
            'last_payment_failure' => $last_failure ?: null,
            'pending_renewal_order_id' => $pending_renewal_id ?: null,
            'waiting_cancellation' => $waiting_cancel,
        ];
    }

    /**
     * Build prorated refund action state for the React admin detail route.
     *
     * @param int  $subscription_id Subscription ID.
     * @param bool $is_live         Whether current status can be acted on.
     * @return array<string, mixed>
     */
    private function buildProratedRefundActionState(int $subscription_id, bool $is_live): array
    {
        $unavailable = [
            'available' => false,
            'reason' => '',
        ];

        if (!$is_live) {
            $unavailable['reason'] = __('Subscription is not active', 'arraysubs');
            return $unavailable;
        }

        if (function_exists('arraysubs_is_prorated_refund_allowed') && !arraysubs_is_prorated_refund_allowed()) {
            $unavailable['reason'] = __('Prorated refunds are disabled', 'arraysubs');
            return $unavailable;
        }

        $refund_status = RefundProcessor::canRefund($subscription_id);
        if (empty($refund_status['can_refund'])) {
            $unavailable['reason'] = $refund_status['reason'] ?? __('No refundable order found', 'arraysubs');
            return $unavailable;
        }

        $proration = ProrationCalculator::calculateProrationRefund($subscription_id);
        if (empty($proration['success']) || (float) ($proration['refund_amount'] ?? 0) <= 0) {
            $unavailable['reason'] = $proration['error'] ?? __('No unused days available', 'arraysubs');
            return $unavailable;
        }

        $refund_amount = min((float) $proration['refund_amount'], (float) ($refund_status['max_amount'] ?? 0));
        if ($refund_amount <= 0) {
            $unavailable['reason'] = __('Order already fully refunded', 'arraysubs');
            return $unavailable;
        }

        return [
            'available' => true,
            'amount' => $refund_amount,
            'calculated_amount' => (float) $proration['refund_amount'],
            'days_unused' => (float) $proration['days_unused'],
            'formatted_days_unused' => ProrationCalculator::formatDayCount((float) $proration['days_unused']),
            'days_used' => (float) $proration['days_used'],
            'cycle_days' => (int) $proration['cycle_days'],
            'daily_rate' => (float) $proration['daily_rate'],
            'refundable_order_id' => (int) ($refund_status['order_id'] ?? 0),
            'max_refundable_amount' => (float) ($refund_status['max_amount'] ?? 0),
        ];
    }

    /**
     * Get comprehensive cancellation details for a subscription
     *
     * @param int $subscription_id Subscription ID
     * @return array Cancellation details
     */
    private function getCancellationDetails(int $subscription_id): array
    {
        $waiting_cancellation = (bool) get_post_meta($subscription_id, '_waiting_cancellation', true);
        $scheduled_date = get_post_meta($subscription_id, '_cancellation_scheduled_date', true);
        $cancelled_date = get_post_meta($subscription_id, '_cancelled_date', true);
        $reason = get_post_meta($subscription_id, '_cancellation_reason', true);
        $reason_details = get_post_meta($subscription_id, '_cancellation_reason_details', true);

        // Parse reason details (stored as JSON)
        $reason_details_array = [];
        if (!empty($reason_details)) {
            $decoded = is_string($reason_details) ? json_decode($reason_details, true) : $reason_details;
            $reason_details_array = is_array($decoded) ? $decoded : [];
        }

        // Get human-readable reason label
        $reason_label = '';
        if (!empty($reason)) {
            $available_reasons = arraysubs_get_cancellation_reasons();
            $reason_label = $available_reasons[$reason] ?? ucfirst(str_replace('_', ' ', $reason));
        }

        // Retention offers data
        $retention_offers_shown = get_post_meta($subscription_id, '_retention_offers_shown', true);
        if (empty($retention_offers_shown)) {
            $retention_offers_shown = get_post_meta($subscription_id, '_retention_offer_shown', true);
        }
        $retention_offers_shown_date = get_post_meta($subscription_id, '_retention_offers_shown_date', true);
        if (empty($retention_offers_shown_date)) {
            $retention_offers_shown_date = get_post_meta($subscription_id, '_retention_offer_shown_date', true);
        }

        $accepted_retention_offer = get_post_meta($subscription_id, '_accepted_retention_offer', true);
        if (empty($accepted_retention_offer)) {
            $accepted_retention_offer = get_post_meta($subscription_id, '_retention_offer_id', true);
        }
        if (empty($accepted_retention_offer)) {
            $accepted_retention_offer = get_post_meta($subscription_id, '_retention_offer_type', true);
        }
        $retention_offer_accepted_date = get_post_meta($subscription_id, '_retention_offer_accepted_date', true);
        if (empty($retention_offer_accepted_date)) {
            $retention_offer_accepted_date = get_post_meta($subscription_id, '_retention_accepted_date', true);
        }

        // Parse retention offers shown (stored as JSON array)
        $offers_shown_array = [];
        if (!empty($retention_offers_shown)) {
            $decoded = is_string($retention_offers_shown) ? json_decode($retention_offers_shown, true) : $retention_offers_shown;
            if (is_array($decoded)) {
                $offers_shown_array = $decoded;
            } elseif ($retention_offers_shown) {
                $offers_shown_array = [sanitize_text_field((string) $retention_offers_shown)];
            }
        }

        // Get subscription status
        $subscription = arraysubs_get_subscription($subscription_id);
        $is_cancelled = $subscription && $subscription->post_status === 'arraysubs-cancelled';

        return [
            // Current state
            'is_cancelled' => $is_cancelled,
            'is_waiting_cancellation' => $waiting_cancellation,
            'scheduled_date' => $scheduled_date ?: null,
            'scheduled_date_display' => $scheduled_date ? arraysubs_format_date_local($scheduled_date) : null,
            'cancelled_date' => $cancelled_date ?: null,
            'cancelled_date_display' => $cancelled_date ? arraysubs_format_date_local($cancelled_date) : null,

            // Reason
            'reason' => $reason ?: null,
            'reason_label' => $reason_label ?: null,
            'reason_details' => $reason_details_array,
            'other_reason' => $reason_details_array['other_reason'] ?? null,

            // Retention offers
            'retention_offers' => [
                'shown' => $offers_shown_array,
                'shown_date' => $retention_offers_shown_date ?: null,
                'shown_date_display' => $retention_offers_shown_date ? arraysubs_format_date_local($retention_offers_shown_date) : null,
                'accepted' => $accepted_retention_offer ?: null,
                'accepted_date' => $retention_offer_accepted_date ?: null,
                'accepted_date_display' => $retention_offer_accepted_date ? arraysubs_format_date_local($retention_offer_accepted_date) : null,
            ],

            // Flags
            'has_retention_history' => !empty($offers_shown_array) || !empty($accepted_retention_offer),
        ];
    }

    /**
     * Format cancellation reasons for the admin cancellation modal.
     *
     * @return array<int, array{value: string, label: string}>
     */
    private function getCancellationReasonsForResponse(): array
    {
        $reasons = function_exists('arraysubs_get_cancellation_reasons')
            ? arraysubs_get_cancellation_reasons()
            : [];

        $formatted = [];
        foreach ($reasons as $value => $label) {
            $value = sanitize_key((string) $value);
            if ('' === $value) {
                continue;
            }

            $formatted[] = [
                'value' => $value,
                'label' => wp_strip_all_tags((string) $label),
            ];
        }

        return $formatted;
    }

    /**
     * Sanitize structured cancellation reason details.
     *
     * @param mixed $details Raw REST request value.
     * @return array<string, string>
     */
    private function sanitizeCancellationReasonDetails($details): array
    {
        if (is_string($details)) {
            $details = ['other_reason' => $details];
        }

        if (!is_array($details)) {
            return [];
        }

        $sanitized = [];
        foreach ($details as $key => $value) {
            if (!is_scalar($value)) {
                continue;
            }

            $key = sanitize_key((string) $key);
            if ('' === $key) {
                continue;
            }

            $value = sanitize_textarea_field((string) $value);
            if ('' === $value) {
                continue;
            }

            $sanitized[$key] = $value;
        }

        return $sanitized;
    }

    /**
     * Update shipping address for a subscription
     *
     * @param WP_REST_Request $request Request object
     * @return WP_REST_Response|WP_Error Response
     */
    public function updateShippingAddress(WP_REST_Request $request)
    {
        $subscription_id = $request->get_param('id');
        $subscription = arraysubs_get_subscription($subscription_id);

        if (!$subscription) {
            return new WP_Error(
                'not_found',
                __('Subscription not found', 'arraysubs'),
                ['status' => 404]
            );
        }

        // Check if subscription needs shipping
        $needs_shipping = get_post_meta($subscription_id, '_arraysubs_needs_shipping', true);
        if ($needs_shipping !== 'yes') {
            return new WP_Error(
                'invalid_subscription',
                __('This subscription does not require shipping', 'arraysubs'),
                ['status' => 400]
            );
        }

        $updated_fields = [];

        // Update shipping address if provided
        $shipping_address = $request->get_param('shipping_address');
        if (!empty($shipping_address) && is_array($shipping_address)) {
            // Sanitize address fields
            $allowed_fields = [
                'first_name',
                'last_name',
                'company',
                'address_1',
                'address_2',
                'city',
                'state',
                'postcode',
                'country',
                'phone'
            ];

            $sanitized_address = [];
            foreach ($allowed_fields as $field) {
                if (isset($shipping_address[$field])) {
                    $sanitized_address[$field] = sanitize_text_field($shipping_address[$field]);
                }
            }

            // Merge with existing address
            $existing_address = arraysubs_get_subscription_address($subscription_id, '_shipping_address');

            $merged_address = array_merge($existing_address, $sanitized_address);
            arraysubs_save_subscription_address($subscription_id, '_shipping_address', $merged_address);
            $updated_fields[] = 'shipping_address';

            // Add subscription note
            if (function_exists('arraysubs_add_subscription_note')) {
                $address_labels = [
                    'first_name' => __('Shipping first name', 'arraysubs'),
                    'last_name' => __('Shipping last name', 'arraysubs'),
                    'company' => __('Shipping company', 'arraysubs'),
                    'address_1' => __('Shipping address line 1', 'arraysubs'),
                    'address_2' => __('Shipping address line 2', 'arraysubs'),
                    'city' => __('Shipping city', 'arraysubs'),
                    'state' => __('Shipping state', 'arraysubs'),
                    'postcode' => __('Shipping postcode', 'arraysubs'),
                    'country' => __('Shipping country', 'arraysubs'),
                    'phone' => __('Shipping phone', 'arraysubs'),
                ];
                $address_changes = [];
                $audit_changes   = [];

                foreach ($address_labels as $field => $label) {
                    $old_value = arraysubs_format_audit_value($existing_address[$field] ?? '');
                    $new_value = arraysubs_format_audit_value($merged_address[$field] ?? '');

                    if ($old_value === $new_value) {
                        continue;
                    }

                    $address_changes[] = arraysubs_format_audit_change_sentence($label, $old_value, $new_value);
                    $audit_changes[] = arraysubs_create_audit_change_entry($label, $old_value, $new_value);
                }

                $note = __('Shipping address updated by admin.', 'arraysubs');

                if (!empty($address_changes)) {
                    $note .= '<br>' . implode(
                        '<br>',
                        array_map(
                            static fn(string $change): string => '• ' . esc_html($change),
                            $address_changes
                        )
                    );
                }

                arraysubs_add_subscription_note(
                    $subscription_id,
                    $note,
                    'private',
                    get_current_user_id(),
                    $audit_changes,
                    'subscription'
                );
            }
        }

        // Update shipping type if provided
        $shipping_type = $request->get_param('shipping_type');
        if (!empty($shipping_type) && in_array($shipping_type, ['one-time', 'recurring'], true)) {
            $old_type = get_post_meta($subscription_id, '_arraysubs_shipping_type', true);
            if ($old_type !== $shipping_type) {
                update_post_meta($subscription_id, '_arraysubs_shipping_type', $shipping_type);
                $updated_fields[] = 'shipping_type';

                if (function_exists('arraysubs_add_subscription_note')) {
                    arraysubs_add_subscription_note(
                        $subscription_id,
                        sprintf(
                            /* translators: 1: old shipping type, 2: new shipping type */
                            __('Shipping type changed from "%1$s" to "%2$s" by admin.', 'arraysubs'),
                            $old_type ?: 'recurring',
                            $shipping_type
                        ),
                        'private',
                        get_current_user_id(),
                        [
                            arraysubs_create_audit_change_entry(
                                __('Shipping type', 'arraysubs'),
                                arraysubs_format_audit_value($old_type ?: 'recurring'),
                                arraysubs_format_audit_value($shipping_type)
                            ),
                        ],
                        'subscription'
                    );
                }
            }
        }

        // Update renewal shipping total if provided
        $renewal_shipping_total = $request->get_param('renewal_shipping_total');
        if ($renewal_shipping_total !== null) {
            $renewal_shipping_total = floatval($renewal_shipping_total);
            $old_total = floatval(get_post_meta($subscription_id, '_arraysubs_renewal_shipping_total', true));

            if ($old_total !== $renewal_shipping_total) {
                update_post_meta($subscription_id, '_arraysubs_renewal_shipping_total', $renewal_shipping_total);
                $updated_fields[] = 'renewal_shipping_total';

                if (function_exists('arraysubs_add_subscription_note')) {
                    arraysubs_add_subscription_note(
                        $subscription_id,
                        sprintf(
                            /* translators: 1: old total, 2: new total */
                            __('Renewal shipping total changed from %1$s to %2$s by admin.', 'arraysubs'),
                            wc_price($old_total),
                            wc_price($renewal_shipping_total)
                        ),
                        'private',
                        get_current_user_id(),
                        [
                            arraysubs_create_audit_change_entry(
                                __('Renewal shipping total', 'arraysubs'),
                                arraysubs_format_audit_value($old_total, 'money'),
                                arraysubs_format_audit_value($renewal_shipping_total, 'money')
                            ),
                        ],
                        'subscription'
                    );
                }
            }
        }

        if (empty($updated_fields)) {
            return arraysubs_rest_response(
                ['updated' => []],
                200,
                __('No changes made', 'arraysubs')
            );
        }

        return arraysubs_rest_response(
            [
                'updated' => $updated_fields,
                'shipping' => [
                    'needs_shipping' => true,
                    'shipping_type' => get_post_meta($subscription_id, '_arraysubs_shipping_type', true),
                    'shipping_method_id' => get_post_meta($subscription_id, '_arraysubs_shipping_method_id', true),
                    'shipping_method_title' => get_post_meta($subscription_id, '_arraysubs_shipping_method_title', true),
                    'shipping_total' => (float) get_post_meta($subscription_id, '_arraysubs_shipping_total', true),
                    'renewal_shipping_total' => (float) get_post_meta($subscription_id, '_arraysubs_renewal_shipping_total', true),
                    'initial_shipping_paid' => get_post_meta($subscription_id, '_arraysubs_initial_shipping_paid', true) === 'yes',
                ],
            ],
            200,
            __('Shipping updated successfully', 'arraysubs')
        );
    }

    /**
     * Manually retry a failed renewal payment (admin action).
     *
     * @param WP_REST_Request $request Request object.
     * @return WP_REST_Response|WP_Error Response.
     */
    public function retryPayment(WP_REST_Request $request)
    {
        $subscription_id = (int) $request->get_param('id');
        $subscription    = arraysubs_get_subscription($subscription_id);

        if (! $subscription instanceof \WP_Post) {
            return new WP_Error('subscription_not_found', __('Subscription not found', 'arraysubs'), ['status' => 404]);
        }

        $processor = new \ArraySubs\Features\RecurringBilling\Services\RenewalProcessor();
        $result    = $processor->manualRetry($subscription_id, 'admin:' . get_current_user_id());

        if (! empty($result['success'])) {
            return arraysubs_rest_response(
                [
                    'subscription_id' => $subscription_id,
                    'status'          => $result['status'],
                    'order_id'        => $result['order_id'] ?? 0,
                ],
                200,
                $result['message']
            );
        }

        return new WP_Error(
            'retry_failed',
            $result['message'] ?? __('Renewal payment retry failed.', 'arraysubs'),
            [
                // already_processing = another renewal attempt holds the
                // per-subscription lock right now; pending = the renewal
                // payment is not complete yet; requires_action = it must be
                // confirmed with the bank; not_attempted = nothing could be
                // charged right now. Conflicts, not declines.
                'status'   => in_array($result['status'] ?? '', ['no_failed_renewal', 'already_processing', 'pending', 'requires_action', 'not_attempted'], true) ? 409 : 402,
                'order_id' => $result['order_id'] ?? 0,
            ]
        );
    }

    /**
     * Trigger a gateway-state sync for a subscription (admin action). Pulls
     * authoritative state from the gateway and applies safe corrections to
     * local meta. Pro provides the actual gateway integration via the
     * `arraysubs_gateway_sync_subscription` filter; without pro, this is a
     * no-op success.
     *
     * @param WP_REST_Request $request Request object.
     * @return WP_REST_Response|WP_Error Response.
     */
    public function gatewaySync(WP_REST_Request $request)
    {
        $subscription_id = (int) $request->get_param('id');
        $subscription    = arraysubs_get_subscription($subscription_id);

        if (! $subscription instanceof \WP_Post) {
            return new WP_Error('subscription_not_found', __('Subscription not found', 'arraysubs'), ['status' => 404]);
        }

        $default = [
            'success'          => false,
            'changes'          => [],
            'message'          => __('No gateway integration is active for this subscription.', 'arraysubs'),
            'gateway'          => '',
        ];

        /**
         * Filter triggered when the admin requests a gateway sync.
         *
         * Pro hooks this filter to pull authoritative state from the gateway
         * (Stripe, PayPal, Paddle), reconcile local meta, and reconcile any
         * orders that match a recent successful gateway charge.
         *
         * @param array $result          Default result shape.
         * @param int   $subscription_id Subscription ID.
         */
        $result = apply_filters('arraysubs_gateway_sync_subscription', $default, $subscription_id);

        if (! is_array($result)) {
            $result = $default;
        }

        if (empty($result['success'])) {
            $status = is_numeric($result['status'] ?? null) ? (int) $result['status'] : 422;
            $status = max(400, min(599, $status));

            return new WP_Error(
                'gateway_sync_failed',
                $result['message'] ?? __('Gateway sync failed.', 'arraysubs'),
                ['status' => $status]
            );
        }

        return arraysubs_rest_response(
            [
                'subscription_id' => $subscription_id,
                'changes'         => $result['changes'] ?? [],
                'gateway'         => $result['gateway'] ?? '',
            ],
            200,
            $result['message'] ?? __('Subscription synced from gateway.', 'arraysubs')
        );
    }


}
