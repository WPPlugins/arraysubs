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
        // Block cart, checkout and mini-cart read line prices from Store API
        // responses: live requests and the page's hydrated cart.
        add_filter('rest_request_after_callbacks', [$this, 'alignCartItemPrices'], 10, 3);
        add_filter('woocommerce_hydration_request_after_callbacks', [$this, 'alignCartItemPrices'], 10, 3);

        if (did_action('woocommerce_blocks_loaded')) {
            $this->registerCartItemData();
            return;
        }

        add_action('woocommerce_blocks_loaded', [$this, 'registerCartItemData']);
    }

    /**
     * Keep the block cart from presenting a subscription line's price as a sale.
     *
     * The Cart, Checkout and Mini-Cart blocks strike through a line's
     * `regular_price` and add a "Save" badge whenever it is above `price`.
     * The engine prices a subscription line on its product object: the
     * prorated first charge of a synced renewal, a free trial, a checkout
     * plan change, or a box or bundle total built from its contents. The product's
     * regular price stays the catalogue figure, so without this every such
     * line reads as a discount.
     *
     * The line's regular price is reported as its price unless the difference
     * is a real product sale (see showsSalePrice()). Only the Store API
     * payload changes: the product object, and with it totals, member prices
     * and coupons that exclude sale items, is left alone.
     *
     * @param mixed $response Route response.
     * @param mixed $handler  Route handler.
     * @param mixed $request  Request.
     * @return mixed
     */
    public function alignCartItemPrices($response, $handler, $request)
    {
        if (
            !$response instanceof \WP_REST_Response
            || $response->is_error()
            || !$request instanceof \WP_REST_Request
            || !preg_match('#^/wc/store(?:/v\d+)?/cart(?:/|$)#', (string) $request->get_route())
        ) {
            return $response;
        }

        $cart = function_exists('WC') ? WC()->cart : null;
        $data = $response->get_data();

        if (!$cart instanceof \WC_Cart || !is_array($data)) {
            return $response;
        }

        $changed = false;

        if (isset($data['items']) && is_array($data['items'])) {
            // Cart responses (cart, add/update/remove item, coupons, …).
            $data['items'] = $this->alignItemList($data['items'], $cart, $changed);
        } elseif (isset($data['key'], $data['prices'])) {
            // A single cart item.
            $data = $this->alignItem($data, $cart, $changed);
        } elseif ($data === array_values($data)) {
            // The cart items collection.
            $data = $this->alignItemList($data, $cart, $changed);
        }

        if ($changed) {
            $response->set_data($data);
        }

        return $response;
    }

    /**
     * Align every item of a Store API cart item list.
     *
     * @param array    $items   Item responses.
     * @param \WC_Cart $cart    Cart.
     * @param bool     $changed Set to true when any item changed.
     * @return array
     */
    private function alignItemList(array $items, \WC_Cart $cart, &$changed): array
    {
        foreach ($items as $index => $item) {
            if (is_array($item)) {
                $items[$index] = $this->alignItem($item, $cart, $changed);
            }
        }

        return $items;
    }

    /**
     * Report a cart item's charged price as its regular price when the gap
     * between them is not a product sale.
     *
     * @param array    $item    Item response.
     * @param \WC_Cart $cart    Cart.
     * @param bool     $changed Set to true when the item changed.
     * @return array
     */
    private function alignItem(array $item, \WC_Cart $cart, &$changed): array
    {
        $key = isset($item['key']) && is_string($item['key']) ? $item['key'] : '';
        $is_object = isset($item['prices']) && is_object($item['prices']);
        $prices = isset($item['prices']) ? (array) $item['prices'] : [];

        if ('' === $key || !isset($prices['price'], $prices['regular_price'])) {
            return $item;
        }

        $cart_item = $cart->get_cart_item($key);

        if (empty($cart_item) || $this->showsSalePrice($cart_item)) {
            return $item;
        }

        $prices['regular_price'] = $prices['price'];
        $prices['sale_price'] = $prices['price'];

        if (isset($prices['raw_prices'])) {
            $raw_is_object = is_object($prices['raw_prices']);
            $raw_prices = (array) $prices['raw_prices'];

            if (isset($raw_prices['price'])) {
                $raw_prices['regular_price'] = $raw_prices['price'];
                $raw_prices['sale_price'] = $raw_prices['price'];
            }

            $prices['raw_prices'] = $raw_is_object ? (object) $raw_prices : $raw_prices;
        }

        $item['prices'] = $is_object ? (object) $prices : $prices;
        $changed = true;

        return $item;
    }

    /**
     * Whether a cart line may show its regular price struck through.
     *
     * Lines the engine does not price are left to WooCommerce. A subscription
     * line keeps a struck-through regular price only for a real product sale:
     * the product is on sale (a WooCommerce sale price or a member price) and
     * the line charges the product's own subscription price. A prorated, trial
     * or plan-change first charge shows its charged price alone; its details
     * are the line's item data rows.
     *
     * A product type that prices itself at runtime from its contents (a
     * subscription box or bundle, see
     * arraysubs_get_subscription_engine_owner_product_types()) has no
     * product-level sale. Its line charges the total of its contents, which
     * is also its subscription price, so a regular or sale price left in its
     * product meta would otherwise pass for a sale.
     *
     * @param array $cart_item Cart item.
     * @return bool
     */
    private function showsSalePrice(array $cart_item): bool
    {
        $product = $cart_item['data'] ?? null;
        $subscription_data = $product instanceof \WC_Product
            ? arraysubs_get_cart_item_subscription_data($cart_item)
            : null;

        if (!is_array($subscription_data)) {
            return true;
        }

        $shows_sale_price = !in_array($product->get_type(), arraysubs_get_subscription_engine_owner_product_types(), true)
            && $product->is_on_sale()
            && arraysubs_currency_amount_to_minor_units((float) $product->get_price())
                === arraysubs_currency_amount_to_minor_units((float) ($subscription_data['price'] ?? 0));

        /**
         * Filters whether a subscription cart line shows its regular price
         * struck through, with a sale badge, in the block cart and checkout.
         *
         * The default is already false for a product type that prices itself
         * from its contents. Return false for any other line whose price is
         * not a product sale.
         *
         * @param bool  $shows_sale_price Whether the line shows a sale.
         * @param array $cart_item        Cart item.
         */
        return (bool) apply_filters('arraysubs_cart_item_shows_sale_price', $shows_sale_price, $cart_item);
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
