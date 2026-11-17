<?php

/**
 * PayPal checkout block payment method.
 *
 * Without this, PayPal simply does not appear in the WooCommerce Checkout block —
 * the block only lists payment methods that register themselves client-side, so a
 * gateway with no blocks integration is invisible to every store using the block
 * checkout, which is the default for new stores.
 *
 * The integration is deliberately thin. PayPal approval happens on PayPal's own
 * pages, so the gateway returns an approval URL as the checkout redirect and the
 * block follows it; there is no inline UI to drive, unlike Paddle's overlay.
 *
 * @package ArraySubs\Features\AutomaticPayments\Gateways\PayPal
 * @since 1.0.0
 */

namespace ArraySubs\Features\AutomaticPayments\Gateways\PayPal;

defined('ABSPATH') || exit;

use ArraySubs\Supports\Config;
use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

/**
 * Registers PayPal for WooCommerce block checkout.
 */
class PayPalBlocksPaymentMethod extends AbstractPaymentMethodType
{
    /**
     * Payment method name.
     *
     * @var string
     */
    protected $name = 'arraysubs_paypal';

    /**
     * Initialize settings.
     *
     * @return void
     */
    public function initialize(): void
    {
        $this->settings = get_option('woocommerce_arraysubs_paypal_settings', []);
    }

    /**
     * Whether this payment method should be shown in block checkout.
     *
     * The webhook id is checked alongside the credentials for the same reason the
     * gateway itself checks it: without it no PayPal notification can be
     * verified, so a completed checkout would strand the order.
     *
     * @return bool
     */
    public function is_active(): bool
    {
        return 'yes' === ($this->settings['enabled'] ?? 'no')
            && ! empty($this->settings['client_id'] ?? '')
            && ! empty($this->settings['client_secret'] ?? '')
            && ! empty($this->settings['webhook_id'] ?? '');
    }

    /**
     * Register frontend script handles for block checkout.
     *
     * @return array
     */
    public function get_payment_method_script_handles(): array
    {
        $asset_file = Config::get('plugin.public_path') . 'build/paypal-checkout-blocks.asset.php';
        $asset      = file_exists($asset_file)
            ? include $asset_file
            : ['dependencies' => [], 'version' => ARRAYSUBS_VERSION];

        wp_register_script(
            'arraysubs-paypal-checkout-blocks',
            Config::get('plugin.public_url') . 'build/paypal-checkout-blocks.js',
            array_values(array_unique(array_merge(
                $asset['dependencies'] ?? [],
                [
                    'wc-blocks-registry',
                    'wc-settings',
                    'wc-sanitize',
                    'wp-element',
                    'wp-html-entities',
                    'wp-i18n',
                ]
            ))),
            $asset['version'] ?? ARRAYSUBS_VERSION,
            true
        );

        return ['arraysubs-paypal-checkout-blocks'];
    }

    /**
     * Data exposed to the block checkout frontend.
     *
     * @return array
     */
    public function get_payment_method_data(): array
    {
        return [
            'title'       => $this->settings['title'] ?? __('PayPal', 'arraysubs'),
            'description' => $this->settings['description'] ?? __('Pay securely via PayPal.', 'arraysubs'),
            'supports'    => ['products'],
            'enabled'     => $this->is_active(),
        ];
    }
}
