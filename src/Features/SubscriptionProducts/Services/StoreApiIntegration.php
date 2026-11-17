<?php

/**
 * WooCommerce Store API integration for subscription cart items.
 *
 * @package ArraySubs\Features\SubscriptionProducts\Services
 */

namespace ArraySubs\Features\SubscriptionProducts\Services;

defined('ABSPATH') || exit;

use Automattic\WooCommerce\StoreApi\Schemas\V1\CartItemSchema;

/**
 * Expose subscription data needed by WooCommerce Blocks.
 */
class StoreApiIntegration
{
    /**
     * Enable auto-loading.
     *
     * @var bool
     */
    public static $loadable = true;

    /**
     * Constructor.
     */
    public function __construct()
    {
        if (did_action('woocommerce_blocks_loaded')) {
            $this->registerCartItemData();
            return;
        }

        add_action('woocommerce_blocks_loaded', [$this, 'registerCartItemData']);
    }

    /**
     * Register subscription cart item extension data.
     *
     * @return void
     */
    public function registerCartItemData(): void
    {
        if (!function_exists('woocommerce_store_api_register_endpoint_data')) {
            return;
        }

        if (!class_exists(CartItemSchema::class)) {
            return;
        }

        woocommerce_store_api_register_endpoint_data(
            [
                'endpoint'        => CartItemSchema::IDENTIFIER,
                'namespace'       => 'arraysubs_subscription',
                'schema_callback' => [$this, 'getCartItemSchema'],
                'data_callback'   => [$this, 'getCartItemData'],
                'schema_type'     => ARRAY_A,
            ]
        );
    }

    /**
     * Get Store API schema additions for subscription cart items.
     *
     * @return array
     */
    public function getCartItemSchema(): array
    {
        return [
            'has_trial' => [
                'description' => __('Whether the subscription cart item starts with a free trial.', 'arraysubs'),
                'type'        => 'boolean',
                'readonly'    => true,
                'context'     => ['view'],
            ],
        ];
    }

    /**
     * Get subscription extension data for a Store API cart item.
     *
     * The block cart only needs to know a line is a trial: its details are
     * the line's item data rows, and its price columns keep their amounts.
     *
     * @param array $cart_item WooCommerce cart item.
     * @return array
     */
    public function getCartItemData($cart_item): array
    {
        if (!is_array($cart_item)) {
            return ['has_trial' => false];
        }

        $subscription_data = arraysubs_get_cart_item_subscription_data($cart_item);

        if (!is_array($subscription_data)) {
            return ['has_trial' => false];
        }

        $trial_length = (int) ($subscription_data['trial_length'] ?? 0);
        $trial_period = (string) ($subscription_data['trial_period'] ?? '');
        $is_lifetime = ($subscription_data['period'] ?? '') === 'lifetime';

        return [
            'has_trial' => !$is_lifetime && $trial_length > 0 && $trial_period !== '' && CartSummary::hasTrial($subscription_data, $cart_item),
        ];
    }
}
