<?php

namespace ArraySubs\Features\Modules\Services;

defined('ABSPATH') || exit;

use ArraySubs\Features\Modules\Support\Registry;
use WC_Product;
use WC_Product_Factory;

/**
 * Refuse new purchases when the module owning a stored product type cannot run.
 * Product data and existing subscription/renewal records remain untouched.
 */
class ProductAvailability
{
    public static $loadable = true;

    public function __construct()
    {
        add_filter('woocommerce_is_purchasable', [$this, 'filterPurchasable'], 99, 2);
        add_filter('woocommerce_variation_is_purchasable', [$this, 'filterPurchasable'], 99, 2);
        add_filter('woocommerce_product_add_to_cart_text', [$this, 'filterCartButtonText'], 999, 2);
        add_filter('woocommerce_add_to_cart_validation', [$this, 'validateAddToCart'], 99, 4);
        add_action('woocommerce_check_cart_items', [$this, 'validateCart']);
        add_action('woocommerce_single_product_summary', [$this, 'renderUnavailableNotice'], 25);
        add_action('before_woocommerce_pay_form', [$this, 'refusePaymentForm']);
        add_action('woocommerce_before_pay_action', [$this, 'refuseClassicPayment'], 0);
        add_filter('rest_dispatch_request', [$this, 'refuseStoreApiPayment'], 8, 4);
        add_action('woocommerce_checkout_validate_order_before_payment', [$this, 'validateOrderPayment'], 5, 2);
        add_filter('woocommerce_my_account_my_orders_actions', [$this, 'filterOrderActions'], 20, 2);
    }

    /**
     * Resolve the stored type, since WooCommerce falls back to a Simple object
     * when a premium product class is absent.
     */
    public static function unavailableModule(WC_Product $product): string
    {
        $product_id = $product->get_parent_id() ?: $product->get_id();
        $type = WC_Product_Factory::get_product_type($product_id);
        if (!is_string($type)) {
            return '';
        }

        foreach (ModuleProducts::productTypes() as $module_id => $types) {
            if (!in_array($type, $types, true)) {
                continue;
            }

            $module = Registry::all()[$module_id] ?? null;
            if (!arraysubs_is_module_enabled($module_id) || (is_array($module) && !$module['available'])) {
                return $module_id;
            }

            break;
        }

        return '';
    }

    public function filterPurchasable($purchasable, $product): bool
    {
        return (bool) $purchasable
            && (!$product instanceof WC_Product || self::unavailableModule($product) === '');
    }

    public function filterCartButtonText($text, $product): string
    {
        return $product instanceof WC_Product && self::unavailableModule($product) !== ''
            ? __('Read more', 'arraysubs')
            : (string) $text;
    }

    public function validateAddToCart($passed, $product_id, $quantity = 1, $variation_id = 0): bool
    {
        if (!$passed) {
            return false;
        }

        $product = wc_get_product($variation_id ?: $product_id);
        if ($product instanceof WC_Product && self::unavailableModule($product) !== '') {
            wc_add_notice($this->unavailableMessage(), 'error');
            return false;
        }

        return true;
    }

    public function validateCart(): void
    {
        if (!WC()->cart) {
            return;
        }

        foreach (WC()->cart->get_cart() as $item) {
            $product = $item['data'] ?? null;
            if ($product instanceof WC_Product && self::unavailableModule($product) !== '') {
                $message = $this->unavailableMessage();
                if (!wc_has_notice($message, 'error')) {
                    wc_add_notice($message, 'error');
                }
                return;
            }
        }
    }

    public function renderUnavailableNotice(): void
    {
        global $product;
        if ($product instanceof WC_Product && self::unavailableModule($product) !== '') {
            wc_print_notice($this->unavailableMessage(), 'notice');
        }
    }

    /**
     * Only new premium purchases are blocked. Existing renewals and plan-change
     * invoices retain their established billing and settlement policies.
     */
    public static function blocksOrder($order): bool
    {
        if (!$order instanceof \WC_Order || $order->is_paid()
            || $order->get_date_paid('edit') !== null
            || $order->get_meta('_is_renewal_order', true) === 'yes'
            || in_array((string) $order->get_meta('_arraysubs_order_type', true), ['plan_switch', 'plan_switch_checkout'], true)) {
            return false;
        }

        foreach ($order->get_items() as $item) {
            if ($item->get_meta('_arraysubs_checkout_migration', true) === 'yes') {
                return false;
            }
        }
        foreach ($order->get_items() as $item) {
            $product = $item->get_product();
            if ($product instanceof WC_Product && self::unavailableModule($product) !== '') {
                return true;
            }
        }
        return false;
    }

    public function refusePaymentForm($order): void
    {
        if (self::blocksOrder($order)) {
            throw new \Exception($this->unavailableMessage());
        }
    }

    public function refuseClassicPayment($order): void
    {
        if (self::blocksOrder($order)) {
            wc_add_notice($this->unavailableMessage(), 'error');
            wp_safe_redirect($order->get_checkout_payment_url(), 303);
            exit;
        }
    }

    public function refuseStoreApiPayment($dispatch, $request, $route, $handler)
    {
        if ($dispatch !== null || !$request instanceof \WP_REST_Request
            || $request->get_method() !== 'POST'
            || !preg_match('#^/wc/store(?:/v[0-9]+)?/checkout/([0-9]+)(?:/|$)#', $request->get_route(), $matches)) {
            return $dispatch;
        }
        return self::blocksOrder(wc_get_order((int) $matches[1]))
            ? new \WP_Error('arraysubs_product_unavailable', $this->unavailableMessage(), ['status' => 409])
            : $dispatch;
    }

    public function validateOrderPayment($order, $errors): void
    {
        if ($errors instanceof \WP_Error && self::blocksOrder($order)) {
            $errors->add('arraysubs_product_unavailable', $this->unavailableMessage());
        }
    }

    public function filterOrderActions($actions, $order): array
    {
        if (self::blocksOrder($order)) {
            unset($actions['pay']);
        }
        return $actions;
    }

    private function unavailableMessage(): string
    {
        return __('This product is currently unavailable. Please choose another product or contact the store.', 'arraysubs');
    }
}
