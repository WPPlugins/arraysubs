<?php

/**
 * Subscriptions Core Initialization
 *
 * @package ArraySubs\Features\Subscriptions\Services
 */

namespace ArraySubs\Features\Subscriptions\Services;

use ArraySubs\Supports\SubscriptionAttention;

defined('ABSPATH') || exit;

/**
 * Initialize subscription Custom Post Type and core infrastructure
 */
class SubscriptionCPT
{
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
        add_action('init', [$this, 'registerSubscriptionCPT'], 10);
        add_action('init', [$this, 'registerSubscriptionStatuses'], 10);
        add_action('init', [$this, 'registerMetaFields'], 10);

        // Add admin list filters for REST API
        add_filter('rest_arraysubs_data_query', [$this, 'handleCustomerSearchQuery'], 10, 2);
        add_filter('rest_arraysubs_data_query', [$this, 'handleGatewayQuery'], 10, 2);
        add_filter('rest_arraysubs_data_query', [$this, 'handleAttentionQuery'], 10, 2);
        add_filter('rest_arraysubs_data_query', [$this, 'handleRenewalWindowQuery'], 10, 2);
        add_filter('rest_arraysubs_data_collection_params', [$this, 'addAdminListCollectionParams']);
    }

    /**
     * Register the Subscription Custom Post Type
     */
    public function registerSubscriptionCPT(): void
    {
        $labels = [
            'name'                  => __('Subscriptions', 'arraysubs'),
            'singular_name'         => __('Subscription', 'arraysubs'),
            'menu_name'             => __('Subscriptions', 'arraysubs'),
            'name_admin_bar'        => __('Subscription', 'arraysubs'),
            'add_new'               => __('Add New', 'arraysubs'),
            'add_new_item'          => __('Add New Subscription', 'arraysubs'),
            'new_item'              => __('New Subscription', 'arraysubs'),
            'edit_item'             => __('Edit Subscription', 'arraysubs'),
            'view_item'             => __('View Subscription', 'arraysubs'),
            'all_items'             => __('All Subscriptions', 'arraysubs'),
            'search_items'          => __('Search Subscriptions', 'arraysubs'),
            'parent_item_colon'     => __('Parent Subscriptions:', 'arraysubs'),
            'not_found'             => __('No subscriptions found.', 'arraysubs'),
            'not_found_in_trash'    => __('No subscriptions found in Trash.', 'arraysubs'),
            'filter_items_list'     => __('Filter subscriptions list', 'arraysubs'),
            'items_list_navigation' => __('Subscriptions list navigation', 'arraysubs'),
            'items_list'            => __('Subscriptions list', 'arraysubs'),
        ];

        $args = [
            'labels'              => $labels,
            'description'         => __('Customer subscription orders', 'arraysubs'),
            'public'              => false,
            'publicly_queryable'  => false,
            'show_ui'             => false,
            'show_in_menu'        => false, // We'll use custom admin UI
            'query_var'           => true,
            'rewrite'             => ['slug' => 'subscription'],
            'capability_type'     => 'post',
            // Subscriptions are store records, not editorial content, and
            // post_author is the customer. Resolve every primitive cap to the
            // store-manager cap so Editors, Authors and the owning customer
            // cannot list, read, edit or delete them through core post caps
            // or /wp/v2/arraysubs_data. Customers reach their subscriptions
            // only through the customer-portal endpoints (_customer_id check).
            'capabilities'        => [
                'read'                   => 'manage_woocommerce',
                'edit_posts'             => 'manage_woocommerce',
                'edit_others_posts'      => 'manage_woocommerce',
                'edit_private_posts'     => 'manage_woocommerce',
                'edit_published_posts'   => 'manage_woocommerce',
                'publish_posts'          => 'manage_woocommerce',
                'read_private_posts'     => 'manage_woocommerce',
                'delete_posts'           => 'manage_woocommerce',
                'delete_private_posts'   => 'manage_woocommerce',
                'delete_published_posts' => 'manage_woocommerce',
                'delete_others_posts'    => 'manage_woocommerce',
                'create_posts'           => 'manage_options', // Only admins can create
            ],
            'map_meta_cap'        => true,
            'has_archive'         => false,
            'hierarchical'        => false,
            'menu_position'       => 56, // After WooCommerce
            'show_in_rest'        => true, // Enable REST API
            'rest_base'           => 'arraysubs_data',
            // Gates every /wp/v2/arraysubs_data route to store managers before
            // the query runs, so X-WP-Total cannot leak counts to other users.
            'rest_controller_class' => SubscriptionRestController::class,
            'supports'            => ['title', 'custom-fields'],
        ];

        register_post_type('arraysubs_data', $args);
    }

    /**
     * Register custom subscription statuses
     */
    public function registerSubscriptionStatuses(): void
    {
        $statuses = [
            'arraysubs-pending' => [
                'label'                     => _x('Pending', 'Subscription status', 'arraysubs'),
                'public'                    => false,
                'exclude_from_search'       => false,
                'show_in_admin_all_list'    => true,
                'show_in_admin_status_list' => true,
                /* translators: %s: count of subscriptions */
                'label_count'               => _n_noop('Pending <span class="count">(%s)</span>', 'Pending <span class="count">(%s)</span>', 'arraysubs'),
            ],
            'arraysubs-active' => [
                'label'                     => _x('Active', 'Subscription status', 'arraysubs'),
                'public'                    => false,
                'exclude_from_search'       => false,
                'show_in_admin_all_list'    => true,
                'show_in_admin_status_list' => true,
                /* translators: %s: count of subscriptions */
                'label_count'               => _n_noop('Active <span class="count">(%s)</span>', 'Active <span class="count">(%s)</span>', 'arraysubs'),
            ],
            'arraysubs-paused' => [
                'label'                     => _x('Paused', 'Subscription status', 'arraysubs'),
                'public'                    => false,
                'exclude_from_search'       => false,
                'show_in_admin_all_list'    => true,
                'show_in_admin_status_list' => true,
                /* translators: %s: count of subscriptions */
                'label_count'               => _n_noop('Paused <span class="count">(%s)</span>', 'Paused <span class="count">(%s)</span>', 'arraysubs'),
            ],
            'arraysubs-on-hold' => [
                'label'                     => _x('On Hold', 'Subscription status', 'arraysubs'),
                'public'                    => false,
                'exclude_from_search'       => false,
                'show_in_admin_all_list'    => true,
                'show_in_admin_status_list' => true,
                /* translators: %s: count of subscriptions */
                'label_count'               => _n_noop('On Hold <span class="count">(%s)</span>', 'On Hold <span class="count">(%s)</span>', 'arraysubs'),
            ],
            'arraysubs-cancelled' => [
                'label'                     => _x('Cancelled', 'Subscription status', 'arraysubs'),
                'public'                    => false,
                'exclude_from_search'       => false,
                'show_in_admin_all_list'    => true,
                'show_in_admin_status_list' => true,
                /* translators: %s: count of subscriptions */
                'label_count'               => _n_noop('Cancelled <span class="count">(%s)</span>', 'Cancelled <span class="count">(%s)</span>', 'arraysubs'),
            ],
            'arraysubs-expired' => [
                'label'                     => _x('Expired', 'Subscription status', 'arraysubs'),
                'public'                    => false,
                'exclude_from_search'       => false,
                'show_in_admin_all_list'    => true,
                'show_in_admin_status_list' => true,
                /* translators: %s: count of subscriptions */
                'label_count'               => _n_noop('Expired <span class="count">(%s)</span>', 'Expired <span class="count">(%s)</span>', 'arraysubs'),
            ],
            'arraysubs-trial' => [
                'label'                     => _x('Trial', 'Subscription status', 'arraysubs'),
                'public'                    => false,
                'exclude_from_search'       => false,
                'show_in_admin_all_list'    => true,
                'show_in_admin_status_list' => true,
                /* translators: %s: count of subscriptions */
                'label_count'               => _n_noop('Trial <span class="count">(%s)</span>', 'Trial <span class="count">(%s)</span>', 'arraysubs'),
            ],
        ];

        foreach ($statuses as $status => $args) {
            register_post_status($status, $args);
        }
    }

    /**
     * Register subscription meta fields
     */
    public function registerMetaFields(): void
    {
        $post_type = 'arraysubs_data';

        // Core billing fields
        register_post_meta($post_type, '_billing_period', [
            'type'              => 'string',
            'description'       => 'Billing period (day, week, month, year)',
            'single'            => true,
            'show_in_rest'      => true,
            'default'           => 'month',
            'sanitize_callback' => 'sanitize_text_field',
            'auth_callback'     => fn() => current_user_can('edit_posts'),
        ]);

        register_post_meta($post_type, '_billing_interval', [
            'type'              => 'integer',
            'description'       => 'Billing interval (every X periods)',
            'single'            => true,
            'show_in_rest'      => true,
            'default'           => 1,
            'sanitize_callback' => fn($value) => absint($value),
            'auth_callback'     => fn() => current_user_can('edit_posts'),
        ]);

        register_post_meta($post_type, '_subscription_length', [
            'type'              => 'integer',
            'description'       => 'Subscription length (0 = unlimited)',
            'single'            => true,
            'show_in_rest'      => true,
            'default'           => 0,
            'sanitize_callback' => fn($value) => absint($value),
            'auth_callback'     => fn() => current_user_can('edit_posts'),
        ]);

        // Trial fields
        register_post_meta($post_type, '_trial_length', [
            'type'              => 'integer',
            'description'       => 'Trial length (0 = no trial)',
            'single'            => true,
            'show_in_rest'      => true,
            'default'           => 0,
            'sanitize_callback' => fn($value) => absint($value),
            'auth_callback'     => fn() => current_user_can('edit_posts'),
        ]);

        register_post_meta($post_type, '_trial_period', [
            'type'              => 'string',
            'description'       => 'Trial period (day, week, month, year)',
            'single'            => true,
            'show_in_rest'      => true,
            'default'           => 'day',
            'sanitize_callback' => 'sanitize_text_field',
            'auth_callback'     => fn() => current_user_can('edit_posts'),
        ]);

        // Date fields
        register_post_meta($post_type, '_start_date', [
            'type'              => 'string',
            'description'       => 'Subscription start date (Y-m-d H:i:s)',
            'single'            => true,
            'show_in_rest'      => true,
            'default'           => '',
            'sanitize_callback' => 'sanitize_text_field',
            'auth_callback'     => fn() => current_user_can('edit_posts'),
        ]);

        register_post_meta($post_type, '_next_payment_date', [
            'type'              => 'string',
            'description'       => 'Next payment date (Y-m-d H:i:s)',
            'single'            => true,
            'show_in_rest'      => true,
            'default'           => '',
            'sanitize_callback' => 'sanitize_text_field',
            'auth_callback'     => fn() => current_user_can('edit_posts'),
        ]);

        register_post_meta($post_type, '_end_date', [
            'type'              => 'string',
            'description'       => 'Subscription end date (Y-m-d H:i:s)',
            'single'            => true,
            'show_in_rest'      => true,
            'default'           => '',
            'sanitize_callback' => 'sanitize_text_field',
            'auth_callback'     => fn() => current_user_can('edit_posts'),
        ]);

        foreach (['_grace_days_before_on_hold', '_grace_days_before_cancel'] as $grace_key) {
            register_post_meta($post_type, $grace_key, [
                'type' => 'integer', 'single' => true, 'show_in_rest' => false,
                'sanitize_callback' => 'absint',
                'auth_callback' => fn() => current_user_can('manage_woocommerce'),
            ]);
        }

        register_post_meta($post_type, '_current_cycle_order_id', [
            'type'              => 'integer',
            'single'            => true,
            'default'           => 0,
            'show_in_rest'      => false,
            'sanitize_callback' => 'absint',
            'auth_callback'     => function () {
                return current_user_can('manage_woocommerce');
            },
        ]);

        register_post_meta($post_type, '_last_payment_date', [
            'type'              => 'string',
            'description'       => 'Last payment date (Y-m-d H:i:s)',
            'single'            => true,
            'show_in_rest'      => true,
            'default'           => '',
            'sanitize_callback' => 'sanitize_text_field',
            'auth_callback'     => fn() => current_user_can('edit_posts'),
        ]);

        // Customer & Payment
        register_post_meta($post_type, '_customer_id', [
            'type'              => 'integer',
            'description'       => 'WordPress user ID',
            'single'            => true,
            'show_in_rest'      => true,
            'default'           => 0,
            'sanitize_callback' => fn($value) => absint($value),
            'auth_callback'     => fn() => current_user_can('edit_posts'),
        ]);

        register_post_meta($post_type, '_customer_email', [
            'type'              => 'string',
            'description'       => 'Customer email address',
            'single'            => true,
            'show_in_rest'      => true,
            'default'           => '',
            'sanitize_callback' => 'sanitize_email',
            'auth_callback'     => fn() => current_user_can('edit_posts'),
        ]);

        register_post_meta($post_type, '_payment_method', [
            'type'              => 'string',
            'description'       => 'Payment gateway ID',
            'single'            => true,
            // Custom subscription REST routes serialize gateway-meta writes.
            'show_in_rest'      => false,
            'default'           => '',
            'sanitize_callback' => 'sanitize_text_field',
            'auth_callback'     => fn() => current_user_can('manage_woocommerce') || current_user_can('manage_options'),
        ]);

        register_post_meta($post_type, '_payment_method_title', [
            'type'              => 'string',
            'description'       => 'Payment method display name',
            'single'            => true,
            // Custom subscription REST routes serialize gateway-meta writes.
            'show_in_rest'      => false,
            'default'           => '',
            'sanitize_callback' => 'sanitize_text_field',
            'auth_callback'     => fn() => current_user_can('manage_woocommerce') || current_user_can('manage_options'),
        ]);

        register_post_meta($post_type, '_payment_method_token', [
            'type'              => 'string',
            'description'       => 'Payment method token (encrypted)',
            'single'            => true,
            'show_in_rest'      => false, // Never expose token via REST
            'default'           => '',
            'sanitize_callback' => 'sanitize_text_field',
            'auth_callback'     => fn() => current_user_can('manage_options'),
        ]);

        // Pricing
        register_post_meta($post_type, '_subscription_price', [
            'type'              => 'number',
            'description'       => 'Recurring amount',
            'single'            => true,
            'show_in_rest'      => true,
            'default'           => 0,
            'sanitize_callback' => fn($value) => floatval($value),
            'auth_callback'     => fn() => current_user_can('edit_posts'),
        ]);

        register_post_meta($post_type, '_recurring_amount', [
            'type'              => 'number',
            'description'       => 'Renewal price',
            'single'            => true,
            'show_in_rest'      => true,
            'default'           => 0,
            'sanitize_callback' => fn($value) => floatval($value),
            'auth_callback'     => fn() => current_user_can('edit_posts'),
        ]);

        register_post_meta($post_type, '_signup_fee', [
            'type'              => 'number',
            'description'       => 'One-time signup fee',
            'single'            => true,
            'show_in_rest'      => true,
            'default'           => 0,
            'sanitize_callback' => fn($value) => floatval($value),
            'auth_callback'     => fn() => current_user_can('edit_posts'),
        ]);

        register_post_meta($post_type, '_currency', [
            'type'              => 'string',
            'description'       => 'Currency code (USD, EUR, etc.)',
            'single'            => true,
            'show_in_rest'      => true,
            'default'           => 'USD',
            'sanitize_callback' => 'sanitize_text_field',
            'auth_callback'     => fn() => current_user_can('edit_posts'),
        ]);

        // Trial fields
        register_post_meta($post_type, '_trial_length', [
            'type'              => 'integer',
            'description'       => 'Trial length (days)',
            'single'            => true,
            'show_in_rest'      => true,
            'default'           => 0,
            'sanitize_callback' => fn($value) => absint($value),
            'auth_callback'     => fn() => current_user_can('edit_posts'),
        ]);

        register_post_meta($post_type, '_trial_period', [
            'type'              => 'string',
            'description'       => 'Trial period (day, week, month)',
            'single'            => true,
            'show_in_rest'      => true,
            'default'           => 'day',
            'sanitize_callback' => 'sanitize_text_field',
            'auth_callback'     => fn() => current_user_can('edit_posts'),
        ]);

        register_post_meta($post_type, '_trial_end_date', [
            'type'              => 'string',
            'description'       => 'Trial end date (Y-m-d H:i:s)',
            'single'            => true,
            'show_in_rest'      => true,
            'default'           => '',
            'sanitize_callback' => 'sanitize_text_field',
            'auth_callback'     => fn() => current_user_can('edit_posts'),
        ]);

        // Product info
        register_post_meta($post_type, '_product_id', [
            'type'              => 'integer',
            'description'       => 'WooCommerce product ID',
            'single'            => true,
            'show_in_rest'      => true,
            'default'           => 0,
            'sanitize_callback' => fn($value) => absint($value),
            'auth_callback'     => fn() => current_user_can('edit_posts'),
        ]);

        register_post_meta($post_type, '_variation_id', [
            'type'              => 'integer',
            'description'       => 'Variation ID if applicable',
            'single'            => true,
            'show_in_rest'      => true,
            'default'           => 0,
            'sanitize_callback' => fn($value) => absint($value),
            'auth_callback'     => fn() => current_user_can('edit_posts'),
        ]);

        register_post_meta($post_type, '_quantity', [
            'type'              => 'integer',
            'description'       => 'Subscription quantity',
            'single'            => true,
            'show_in_rest'      => true,
            'default'           => 1,
            'sanitize_callback' => fn($value) => absint($value),
            'auth_callback'     => fn() => current_user_can('edit_posts'),
        ]);

        // Related orders
        register_post_meta($post_type, '_parent_order_id', [
            'type'              => 'integer',
            'description'       => 'Initial order ID',
            'single'            => true,
            'show_in_rest'      => true,
            'default'           => 0,
            'sanitize_callback' => fn($value) => absint($value),
            'auth_callback'     => fn() => current_user_can('edit_posts'),
        ]);

        register_post_meta($post_type, '_order_ids', [
            'type'              => 'string',
            'description'       => 'JSON array of all related order IDs',
            'single'            => true,
            'show_in_rest'      => true,
            'default'           => '[]',
            'sanitize_callback' => 'sanitize_text_field',
            'auth_callback'     => fn() => current_user_can('edit_posts'),
        ]);

        // Flags
        register_post_meta($post_type, '_requires_manual_renewal', [
            'type'              => 'boolean',
            'description'       => 'Requires manual renewal',
            'single'            => true,
            'show_in_rest'      => true,
            'default'           => false,
            'sanitize_callback' => fn($value) => (bool) $value,
            'auth_callback'     => fn() => current_user_can('edit_posts'),
        ]);

        // Addresses (stored as JSON)
        register_post_meta($post_type, '_billing_address', [
            'type'              => 'string',
            'description'       => 'Billing address (JSON)',
            'single'            => true,
            'show_in_rest'      => true,
            'default'           => '{}',
            // A JSON blob is not a text field: sanitizing it whole truncates
            // it at the first `<` tag and eats percent-octets out of the
            // middle. This callback sanitizes the decoded fields instead.
            'sanitize_callback' => 'arraysubs_sanitize_subscription_address_meta',
            'auth_callback'     => fn() => current_user_can('edit_posts'),
        ]);

        register_post_meta($post_type, '_shipping_address', [
            'type'              => 'string',
            'description'       => 'Shipping address (JSON)',
            'single'            => true,
            'show_in_rest'      => true,
            'default'           => '{}',
            'sanitize_callback' => 'arraysubs_sanitize_subscription_address_meta',
            'auth_callback'     => fn() => current_user_can('edit_posts'),
        ]);

        // Invoice email (can differ from customer email)
        register_post_meta($post_type, '_invoice_email', [
            'type'              => 'string',
            'description'       => 'Invoice email address',
            'single'            => true,
            'show_in_rest'      => true,
            'default'           => '',
            'sanitize_callback' => 'sanitize_email',
            'auth_callback'     => fn() => current_user_can('edit_posts'),
        ]);

        // Admin remarks/notes
        register_post_meta($post_type, '_admin_remarks', [
            'type'              => 'string',
            'description'       => 'Admin internal notes',
            'single'            => true,
            'show_in_rest'      => true,
            'default'           => '',
            'sanitize_callback' => 'wp_kses_post',
            'auth_callback'     => fn() => current_user_can('manage_options'), // Admin only
        ]);

        // Different renewal price fields
        register_post_meta($post_type, '_enable_different_renewal_price', [
            'type'              => 'string',
            'description'       => 'Whether a different renewal price is enabled (yes/no)',
            'single'            => true,
            'show_in_rest'      => true,
            'default'           => 'no',
            'sanitize_callback' => fn($value) => $value === 'yes' ? 'yes' : 'no',
            'auth_callback'     => fn() => current_user_can('manage_woocommerce') || current_user_can('manage_options'),
        ]);

        register_post_meta($post_type, '_different_renewal_price', [
            'type'              => 'number',
            'description'       => 'Different renewal price after threshold',
            'single'            => true,
            'show_in_rest'      => true,
            'default'           => 0,
            'sanitize_callback' => fn($value) => floatval($value),
            'auth_callback'     => fn() => current_user_can('edit_posts'),
        ]);

        register_post_meta($post_type, '_different_renewal_price_after', [
            'type'              => 'integer',
            'description'       => 'Apply different renewal price after N periods',
            'single'            => true,
            'show_in_rest'      => true,
            'default'           => 1,
            'sanitize_callback' => fn($value) => absint($value),
            'auth_callback'     => fn() => current_user_can('edit_posts'),
        ]);

        register_post_meta($post_type, '_completed_payments', [
            'type'              => 'integer',
            'description'       => 'Number of completed billing cycles',
            'single'            => true,
            'show_in_rest'      => true,
            'default'           => 0,
            'sanitize_callback' => fn($value) => absint($value),
            'auth_callback'     => fn() => current_user_can('edit_posts'),
        ]);

        // Shipping meta fields (for physical products only)
        register_post_meta($post_type, '_arraysubs_needs_shipping', [
            'type'              => 'string',
            'description'       => 'Whether subscription needs shipping (yes/no)',
            'single'            => true,
            'show_in_rest'      => true,
            'default'           => '',
            'sanitize_callback' => 'sanitize_text_field',
            'auth_callback'     => fn() => current_user_can('edit_posts'),
        ]);

        register_post_meta($post_type, '_arraysubs_shipping_type', [
            'type'              => 'string',
            'description'       => 'Shipping type: one-time or recurring',
            'single'            => true,
            'show_in_rest'      => true,
            'default'           => 'recurring',
            'sanitize_callback' => fn($value) => in_array($value, ['one-time', 'recurring'], true) ? $value : 'recurring',
            'auth_callback'     => fn() => current_user_can('edit_posts'),
        ]);

        register_post_meta($post_type, '_arraysubs_shipping_method_id', [
            'type'              => 'string',
            'description'       => 'Shipping method ID from WooCommerce',
            'single'            => true,
            'show_in_rest'      => true,
            'default'           => '',
            'sanitize_callback' => 'sanitize_text_field',
            'auth_callback'     => fn() => current_user_can('edit_posts'),
        ]);

        register_post_meta($post_type, '_arraysubs_shipping_method_title', [
            'type'              => 'string',
            'description'       => 'Shipping method display title',
            'single'            => true,
            'show_in_rest'      => true,
            'default'           => '',
            'sanitize_callback' => 'sanitize_text_field',
            'auth_callback'     => fn() => current_user_can('edit_posts'),
        ]);

        register_post_meta($post_type, '_arraysubs_shipping_total', [
            'type'              => 'number',
            'description'       => 'Initial order shipping total',
            'single'            => true,
            'show_in_rest'      => true,
            'default'           => 0,
            'sanitize_callback' => fn($value) => floatval($value),
            'auth_callback'     => fn() => current_user_can('edit_posts'),
        ]);

        register_post_meta($post_type, '_arraysubs_renewal_shipping_total', [
            'type'              => 'number',
            'description'       => 'Renewal order shipping total',
            'single'            => true,
            'show_in_rest'      => true,
            'default'           => 0,
            'sanitize_callback' => fn($value) => floatval($value),
            'auth_callback'     => fn() => current_user_can('edit_posts'),
        ]);

        register_post_meta($post_type, '_arraysubs_initial_shipping_paid', [
            'type'              => 'string',
            'description'       => 'Whether initial shipping has been paid (yes/no)',
            'single'            => true,
            'show_in_rest'      => true,
            'default'           => '',
            'sanitize_callback' => 'sanitize_text_field',
            'auth_callback'     => fn() => current_user_can('edit_posts'),
        ]);

        // =====================================================================
        // Skip Renewal Meta Fields
        // =====================================================================

        register_post_meta($post_type, '_skip_cycles_count', [
            'type'              => 'integer',
            'description'       => 'Total number of cycles being skipped (0 = not skipping)',
            'single'            => true,
            'show_in_rest'      => true,
            'default'           => 0,
            'sanitize_callback' => fn($value) => absint($value),
            'auth_callback'     => fn() => current_user_can('edit_posts'),
        ]);

        register_post_meta($post_type, '_skip_cycles_remaining', [
            'type'              => 'integer',
            'description'       => 'Remaining cycles to skip',
            'single'            => true,
            'show_in_rest'      => true,
            'default'           => 0,
            'sanitize_callback' => fn($value) => absint($value),
            'auth_callback'     => fn() => current_user_can('edit_posts'),
        ]);

        register_post_meta($post_type, '_original_next_payment_date', [
            'type'              => 'string',
            'description'       => 'Stored original next payment date before skip (Y-m-d H:i:s)',
            'single'            => true,
            'show_in_rest'      => true,
            'default'           => '',
            'sanitize_callback' => 'sanitize_text_field',
            'auth_callback'     => fn() => current_user_can('edit_posts'),
        ]);

        register_post_meta($post_type, '_skip_requested_at', [
            'type'              => 'string',
            'description'       => 'Timestamp when skip was requested (Y-m-d H:i:s)',
            'single'            => true,
            'show_in_rest'      => true,
            'default'           => '',
            'sanitize_callback' => 'sanitize_text_field',
            'auth_callback'     => fn() => current_user_can('edit_posts'),
        ]);

        register_post_meta($post_type, '_skip_requested_by', [
            'type'              => 'integer',
            'description'       => 'User ID who requested the skip (0 = system)',
            'single'            => true,
            'show_in_rest'      => true,
            'default'           => 0,
            'sanitize_callback' => fn($value) => absint($value),
            'auth_callback'     => fn() => current_user_can('edit_posts'),
        ]);

        register_post_meta($post_type, '_skip_reason', [
            'type'              => 'string',
            'description'       => 'Optional reason recorded when skip renewal was requested',
            'single'            => true,
            'show_in_rest'      => true,
            'default'           => '',
            'sanitize_callback' => 'sanitize_textarea_field',
            'auth_callback'     => fn() => current_user_can('edit_posts'),
        ]);

        register_post_meta($post_type, '_skip_history', [
            'type'              => 'string',
            'description'       => 'JSON array of past skip actions',
            'single'            => true,
            'show_in_rest'      => true,
            'default'           => '[]',
            'sanitize_callback' => 'sanitize_text_field',
            'auth_callback'     => fn() => current_user_can('edit_posts'),
        ]);

        // =====================================================================
        // Pause Subscription Meta Fields
        // =====================================================================

        register_post_meta($post_type, '_pause_start_date', [
            'type'              => 'string',
            'description'       => 'When pause started (Y-m-d H:i:s)',
            'single'            => true,
            'show_in_rest'      => true,
            'default'           => '',
            'sanitize_callback' => 'sanitize_text_field',
            'auth_callback'     => fn() => current_user_can('edit_posts'),
        ]);

        register_post_meta($post_type, '_pause_end_date', [
            'type'              => 'string',
            'description'       => 'Scheduled pause end date (Y-m-d H:i:s)',
            'single'            => true,
            'show_in_rest'      => true,
            'default'           => '',
            'sanitize_callback' => 'sanitize_text_field',
            'auth_callback'     => fn() => current_user_can('edit_posts'),
        ]);

        register_post_meta($post_type, '_pause_duration_days', [
            'type'              => 'integer',
            'description'       => 'Pause duration in days',
            'single'            => true,
            'show_in_rest'      => true,
            'default'           => 0,
            'sanitize_callback' => fn($value) => absint($value),
            'auth_callback'     => fn() => current_user_can('edit_posts'),
        ]);

        register_post_meta($post_type, '_pause_reason', [
            'type'              => 'string',
            'description'       => 'Optional reason for pausing',
            'single'            => true,
            'show_in_rest'      => true,
            'default'           => '',
            'sanitize_callback' => 'sanitize_text_field',
            'auth_callback'     => fn() => current_user_can('edit_posts'),
        ]);

        register_post_meta($post_type, '_pause_requested_by', [
            'type'              => 'integer',
            'description'       => 'User ID who requested the pause (0 = system)',
            'single'            => true,
            'show_in_rest'      => true,
            'default'           => 0,
            'sanitize_callback' => fn($value) => absint($value),
            'auth_callback'     => fn() => current_user_can('edit_posts'),
        ]);

        register_post_meta($post_type, '_pre_pause_status', [
            'type'              => 'string',
            'description'       => 'Subscription status before pause (for restoration)',
            'single'            => true,
            'show_in_rest'      => true,
            'default'           => '',
            'sanitize_callback' => 'sanitize_text_field',
            'auth_callback'     => fn() => current_user_can('edit_posts'),
        ]);

        register_post_meta($post_type, '_pause_count', [
            'type'              => 'integer',
            'description'       => 'Total number of times this subscription has been paused',
            'single'            => true,
            'show_in_rest'      => true,
            'default'           => 0,
            'sanitize_callback' => fn($value) => absint($value),
            'auth_callback'     => fn() => current_user_can('edit_posts'),
        ]);

        register_post_meta($post_type, '_last_pause_date', [
            'type'              => 'string',
            'description'       => 'Last time subscription was paused (Y-m-d H:i:s)',
            'single'            => true,
            'show_in_rest'      => true,
            'default'           => '',
            'sanitize_callback' => 'sanitize_text_field',
            'auth_callback'     => fn() => current_user_can('edit_posts'),
        ]);

        register_post_meta($post_type, '_pause_history', [
            'type'              => 'string',
            'description'       => 'JSON array of past pause actions',
            'single'            => true,
            'show_in_rest'      => true,
            'default'           => '[]',
            'sanitize_callback' => 'sanitize_text_field',
            'auth_callback'     => fn() => current_user_can('edit_posts'),
        ]);
    }

    /**
     * Add customer_search parameter to REST API collection params
     *
     * @param array $params Existing collection parameters
     * @return array Modified parameters
     */
    public function addAdminListCollectionParams(array $params): array
    {
        $params['customer_search'] = [
            'description'       => __('Search by subscription ID, customer name, email, username, or product', 'arraysubs'),
            'type'              => 'string',
            'sanitize_callback' => 'sanitize_text_field',
        ];

        $params['gateway'] = [
            'description'       => __('Filter subscriptions by stored payment gateway slug', 'arraysubs'),
            'type'              => 'string',
            'sanitize_callback' => 'sanitize_key',
        ];

        $params['attention'] = [
            'description'       => __('Filter subscriptions to one overview attention signal, or "all" for every signal.', 'arraysubs'),
            'type'              => 'string',
            'enum'              => array_merge(['all'], SubscriptionAttention::keys()),
            'sanitize_callback' => 'sanitize_key',
        ];

        $params['renewal_within'] = [
            'description' => __('Filter to live subscriptions whose next payment falls within this many days.', 'arraysubs'),
            'type'        => 'integer',
            'minimum'     => 1,
            'maximum'     => 365,
        ];

        return $params;
    }

    /**
     * Whether the current user may run the admin-list query filters.
     *
     * The subscription REST controller already rejects other users before the
     * query runs; this keeps the filters inert if they are ever reached from
     * another path. It matches the export endpoint's check, which reuses them.
     *
     * @return bool
     */
    private function canFilterAdminList(): bool
    {
        return current_user_can('manage_woocommerce') || current_user_can('manage_options');
    }

    /**
     * Handle customer search in REST API queries
     *
     * Matches the term against the subscription ID (with or without a leading
     * "#"), customer fields, and linked product titles.
     *
     * @param array            $args    Query arguments
     * @param \WP_REST_Request $request REST request object
     * @return array Modified query arguments
     */
    public function handleCustomerSearchQuery(array $args, \WP_REST_Request $request): array
    {
        $customer_search = $request->get_param('customer_search');

        if (empty($customer_search) || !$this->canFilterAdminList()) {
            return $args;
        }

        $customer_search = trim((string) $customer_search);

        if ($customer_search === '') {
            return $args;
        }

        // A "#123" or "123" term can point at a subscription ID directly.
        $subscription_ids = [];
        $id_candidate     = ltrim($customer_search, '#');

        if ($id_candidate !== '' && ctype_digit($id_candidate)) {
            $candidate_post = get_post((int) $id_candidate);

            if ($candidate_post && $candidate_post->post_type === 'arraysubs_data') {
                $subscription_ids[] = (int) $candidate_post->ID;
            }
        }

        // Search for users matching the search term
        $users = get_users([
            'search'         => '*' . $customer_search . '*',
            'search_columns' => ['user_login', 'user_email', 'display_name', 'user_nicename'],
            'fields'         => 'ID',
            'number'         => 100, // Limit to prevent performance issues
        ]);

        // Also search in user meta for first/last name
        $meta_users = get_users([
            'meta_query' => [
                'relation' => 'OR',
                [
                    'key'     => 'first_name',
                    'value'   => $customer_search,
                    'compare' => 'LIKE',
                ],
                [
                    'key'     => 'last_name',
                    'value'   => $customer_search,
                    'compare' => 'LIKE',
                ],
                [
                    'key'     => 'billing_first_name',
                    'value'   => $customer_search,
                    'compare' => 'LIKE',
                ],
                [
                    'key'     => 'billing_last_name',
                    'value'   => $customer_search,
                    'compare' => 'LIKE',
                ],
                [
                    'key'     => 'billing_email',
                    'value'   => $customer_search,
                    'compare' => 'LIKE',
                ],
            ],
            'fields' => 'ID',
            'number' => 100,
        ]);

        // Merge unique user IDs
        $user_ids = array_unique(array_merge($users, $meta_users));

        // Search product and variation titles, then match their stored links.
        $product_query = new \WP_Query([
            'post_type'              => ['product', 'product_variation'],
            'post_status'            => 'any',
            's'                      => $customer_search,
            'search_columns'         => ['post_title'],
            'fields'                 => 'ids',
            'posts_per_page'         => 100,
            'no_found_rows'          => true,
            'update_post_meta_cache' => false,
            'update_post_term_cache' => false,
        ]);
        $product_ids = array_values(array_unique(array_map('absint', $product_query->posts)));

        $search_meta_query = ['relation' => 'OR'];

        if (!empty($user_ids)) {
            $search_meta_query[] = [
                'key'     => '_customer_id',
                'value'   => $user_ids,
                'compare' => 'IN',
                'type'    => 'NUMERIC',
            ];
        }

        if (!empty($product_ids)) {
            $search_meta_query[] = [
                'key'     => '_product_id',
                'value'   => $product_ids,
                'compare' => 'IN',
                'type'    => 'NUMERIC',
            ];
            $search_meta_query[] = [
                'key'     => '_variation_id',
                'value'   => $product_ids,
                'compare' => 'IN',
                'type'    => 'NUMERIC',
            ];
        }

        if (count($search_meta_query) === 1) {
            // Only the ID match (if any) can satisfy this search. An empty list
            // becomes post__in => [0] so the query returns no results.
            $args['post__in'] = $subscription_ids ?: [0];
            return $args;
        }

        if (empty($subscription_ids)) {
            // Keep this group nested so gateway and other collection filters
            // can add their own clauses without changing the search OR logic.
            if (!isset($args['meta_query'])) {
                $args['meta_query'] = [];
            }

            $args['meta_query'][] = $search_meta_query;

            return $args;
        }

        // WP_Query cannot OR post__in against a meta query. For numeric terms,
        // resolve metadata matches up front and union them with the exact ID.
        $metadata_matches = get_posts([
            'post_type'              => 'arraysubs_data',
            'post_status'            => 'any',
            'fields'                 => 'ids',
            'posts_per_page'         => 500,
            'no_found_rows'          => true,
            'update_post_meta_cache' => false,
            'update_post_term_cache' => false,
            'meta_query'             => $search_meta_query,
        ]);

        $args['post__in'] = array_values(
            array_unique(array_merge($subscription_ids, array_map('intval', $metadata_matches)))
        );

        return $args;
    }

    /**
     * Handle payment gateway filtering in REST API queries.
     *
     * @param array            $args    Query arguments
     * @param \WP_REST_Request $request REST request object
     * @return array Modified query arguments
     */
    public function handleGatewayQuery(array $args, \WP_REST_Request $request): array
    {
        $gateway = sanitize_key((string) $request->get_param('gateway'));

        if ($gateway === '' || $gateway === 'all' || !$this->canFilterAdminList()) {
            return $args;
        }

        if (!isset($args['meta_query'])) {
            $args['meta_query'] = [];
        }

        $args['meta_query'][] = [
            'key'     => '_payment_gateway',
            'value'   => $gateway,
            'compare' => '=',
        ];

        return $args;
    }

    /**
     * Apply an overview attention signal to the admin list query.
     *
     * The dashboard's Action Center links here, so the rules have to come from
     * SubscriptionAttention rather than being restated: a count that does not
     * match the list it opens is worse than no count at all.
     *
     * @param array            $args    Query arguments.
     * @param \WP_REST_Request $request Incoming request.
     * @return array
     */
    public function handleAttentionQuery(array $args, \WP_REST_Request $request): array
    {
        $attention = sanitize_key((string) $request->get_param('attention'));

        if ($attention === '' || $attention === 'none' || !$this->canFilterAdminList()) {
            return $args;
        }

        if ($attention !== 'all' && !in_array($attention, SubscriptionAttention::keys(), true)) {
            return $args;
        }

        return SubscriptionAttention::applyToQueryArgs($args, $attention);
    }

    /**
     * Restrict the list to renewals falling due inside a window.
     *
     * The overview dashboard's renewal outlook links here, so the window has to
     * match the one it counted: live subscriptions whose next payment is in the
     * future and no more than N days away.
     *
     * @param array            $args    Query arguments.
     * @param \WP_REST_Request $request Incoming request.
     * @return array
     */
    public function handleRenewalWindowQuery(array $args, \WP_REST_Request $request): array
    {
        $days = (int) $request->get_param('renewal_within');

        if ($days <= 0 || !$this->canFilterAdminList()) {
            return $args;
        }

        $args['post_status'] = ['arraysubs-active', 'arraysubs-trial'];

        if (!isset($args['meta_query']) || !is_array($args['meta_query'])) {
            $args['meta_query'] = [];
        }

        $args['meta_query'][] = [
            'key'     => '_next_payment_date',
            'value'   => [
                gmdate('Y-m-d H:i:s'),
                gmdate('Y-m-d H:i:s', time() + ($days * DAY_IN_SECONDS)),
            ],
            'compare' => 'BETWEEN',
            'type'    => 'DATETIME',
        ];

        return $args;
    }
}
