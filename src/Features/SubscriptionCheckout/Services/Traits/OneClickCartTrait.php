<?php

namespace ArraySubs\Features\SubscriptionCheckout\Services\Traits;

defined('ABSPATH') || exit;

/**
 * Replace the previous cart only when Disable Cart Page is enabled.
 *
 * Stage the removal before validation so stock, trial and sold-individually
 * checks see the intended cart. Commit on a successful add; restore on failure.
 */
trait OneClickCartTrait
{
    private ?array $pendingOneClickCart = null;
    private bool $oneClickCartReplaced = false;
    private bool $addedOneClickProduct = false;

    /** Prepare classic, AJAX and builder requests before cart validation. */
    public function prepareOneClickCartValidation($passed, $product_id, $quantity = 1, $variation_id = 0): bool
    {
        if ($passed && $quantity > 0) {
            $this->prepareOneClickCart(absint($variation_id) ?: absint($product_id));
        }

        return (bool) $passed;
    }

    /** Prepare direct WC_Cart and Store API adds before stock/quantity checks. */
    public function prepareOneClickCartItemData($data, $product_id, $variation_id = 0, $quantity = 1)
    {
        if ($quantity === null || $quantity > 0) {
            $this->prepareOneClickCart(absint($variation_id) ?: absint($product_id));
        }

        return $data;
    }

    /** Restore immediately if a validation filter rejects the addition. */
    public function finishOneClickCartValidation($passed): bool
    {
        if (!$passed) {
            $this->restorePendingOneClickCart();
        }

        return (bool) $passed;
    }

    /** Commit before WooCommerce calculates totals and saves the cart. */
    public function recordOneClickCartAddition($cart_item_key, $product_id, $quantity, $variation_id = 0): void
    {
        if ($this->pendingOneClickCart !== null) {
            $this->pendingOneClickCart = null;
            $this->oneClickCartReplaced = true;
        }

        if (arraysubs_is_one_click_checkout_product(absint($variation_id) ?: absint($product_id))) {
            $this->addedOneClickProduct = true;
        }
    }

    /** Restore failed WC_Cart additions before rendering or session persistence. */
    public function restorePendingOneClickCart(): void
    {
        if ($this->pendingOneClickCart === null || !function_exists('WC') || !WC()->cart) {
            return;
        }

        $contents = $this->pendingOneClickCart;
        $this->pendingOneClickCart = null;
        WC()->cart->set_cart_contents($contents);
        WC()->cart->calculate_totals();
    }

    /** Finish each Store API request, including subrequests in a batch. */
    public function finishOneClickCartRestRequest($response, $handler, $request)
    {
        if (!preg_match('#^/wc/store/v[0-9]+/cart/add-item$#', $request->get_route())) {
            return $response;
        }

        $restore = $this->pendingOneClickCart !== null;
        $this->restorePendingOneClickCart();
        $this->oneClickCartReplaced = false;
        $this->addedOneClickProduct = false;

        // Conflict responses may already include a snapshot of the staged cart.
        if ($restore && $response instanceof \WP_REST_Response) {
            $data = $response->get_data();
            if (isset($data['data']['cart'])) {
                $schema = \Automattic\WooCommerce\StoreApi\StoreApi::container()
                    ->get(\Automattic\WooCommerce\StoreApi\SchemaController::class)
                    ->get('cart');
                $data['data']['cart'] = $schema->get_item_response(WC()->cart);
                $response->set_data($data);
            }
            $response->header('Cart-Hash', WC()->cart->get_cart_hash());
        }

        return $response;
    }

    private function prepareOneClickCart(int $product_id): void
    {
        if (
            $this->oneClickCartReplaced
            || $this->pendingOneClickCart !== null
            || !function_exists('WC') || !WC()->cart
            || !arraysubs_is_cart_page_disabled_for_one_click()
            || !$this->isOneClickCartRequest($product_id)
        ) {
            return;
        }

        $this->pendingOneClickCart = WC()->cart->get_cart();
        // Do not empty the WC session or delete the persistent cart on an attempt.
        // Keep coupons and customer data; normal total calculation revalidates them.
        WC()->cart->set_cart_contents([]);
    }

    /** A grouped form is one purchase; retain every successfully selected child. */
    private function isOneClickCartRequest(int $product_id): bool
    {
        if (arraysubs_is_one_click_checkout_product($product_id)) {
            return true;
        }

        $requested_id = $this->getRequestedProductId();
        $product = $requested_id > 0 ? wc_get_product($requested_id) : false;
        if (!$product || !$product->is_type('grouped') || !in_array($product_id, $product->get_children(), true)) {
            return false;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- WC's public grouped purchase form.
        $quantities = isset($_REQUEST['quantity']) && is_array($_REQUEST['quantity']) ? wp_unslash($_REQUEST['quantity']) : [];
        foreach ($product->get_children() as $child_id) {
            if (isset($quantities[$child_id]) && is_scalar($quantities[$child_id]) && wc_stock_amount($quantities[$child_id]) > 0
                && arraysubs_is_one_click_checkout_product($child_id)) {
                return true;
            }
        }

        return false;
    }
}
