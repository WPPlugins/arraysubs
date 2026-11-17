<?php

/**
 * Paddle checkout block payment method.
 *
 * @package ArraySubs\Features\AutomaticPayments\Gateways\Paddle
 * @since 1.0.0
 */

namespace ArraySubs\Features\AutomaticPayments\Gateways\Paddle;

defined('ABSPATH') || exit;

use ArraySubs\Supports\Config;
use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;
use Automattic\WooCommerce\StoreApi\Payments\PaymentContext;
use Automattic\WooCommerce\StoreApi\Payments\PaymentResult;

/**
 * Registers Paddle for WooCommerce block checkout.
 */
class PaddleBlocksPaymentMethod extends AbstractPaymentMethodType
{
    /**
     * Payment method name.
     *
     * @var string
     */
    protected $name = 'arraysubs_paddle';

    /**
     * Initialize settings.
     *
     * @return void
     */
    public function initialize(): void
    {
        $this->settings = get_option('woocommerce_arraysubs_paddle_settings', []);
    }

    /**
     * Whether this payment method should be shown in block checkout.
     *
     * @return bool
     */
    public function is_active(): bool
    {
        return 'yes' === ($this->settings['enabled'] ?? 'no')
            && ! empty($this->settings['api_key'] ?? '')
            && ! empty($this->settings['client_token'] ?? '');
    }

    /**
     * Register frontend script handles for block checkout.
     *
     * @return array
     */
    public function get_payment_method_script_handles(): array
    {
        PaddleGateway::registerCheckoutScripts();

        $asset_file = Config::get('plugin.public_path') . 'build/paddle-checkout-blocks.asset.php';
        $asset      = file_exists($asset_file)
            ? include $asset_file
            : ['dependencies' => [], 'version' => ARRAYSUBS_VERSION];

        wp_register_script(
            'arraysubspro-paddle-checkout-blocks',
            Config::get('plugin.public_url') . 'build/paddle-checkout-blocks.js',
            array_values(array_unique(array_merge(
                $asset['dependencies'] ?? [],
                [
                    'arraysubspro-paddle-checkout',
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

        return ['arraysubspro-paddle-checkout-blocks'];
    }

    /**
     * Data exposed to the block checkout frontend.
     *
     * @return array
     */
    public function get_payment_method_data(): array
    {
        return [
            'title'       => $this->settings['title'] ?? __('Paddle', 'arraysubs'),
            'description' => $this->settings['description'] ?? __('Pay securely via Paddle.', 'arraysubs'),
            'supports'    => ['products'],
            'enabled'     => $this->is_active(),
        ];
    }

    /**
     * Process Paddle checkout for the Store API before Woo's legacy bridge runs.
     *
     * @param PaymentContext $context Payment context.
     * @param PaymentResult  $result  Payment result.
     * @return void
     * @throws \Exception When Paddle checkout data cannot be prepared.
     */
    public static function processPaymentWithContext(PaymentContext $context, PaymentResult &$result): void
    {
        if ('arraysubs_paddle' !== $context->payment_method || $result->status) {
            return;
        }

        $gateway = self::getGateway();

        if (! $gateway instanceof PaddleGateway) {
            throw new \Exception(esc_html__('Paddle is not available. Please choose another payment method.', 'arraysubs'));
        }

        $checkout_result = $gateway->prepareCheckoutPayment($context->order);

        if ('success' !== ($checkout_result['result'] ?? 'failure')) {
            $message = self::getCheckoutNoticeMessage();
            throw new \Exception($message ?: esc_html__('Paddle checkout setup failed. Please try again.', 'arraysubs'));
        }

        $paddle_data = wp_json_encode($checkout_result['paddle_data'] ?? []);

        if (! is_string($paddle_data) || '' === $paddle_data) {
            throw new \Exception(esc_html__('Paddle checkout setup failed. Please try again.', 'arraysubs'));
        }

        $result->set_status('success');
        $result->set_payment_details([
            'gateway'     => 'arraysubs_paddle',
            'paddle_data' => $paddle_data,
        ]);
        $result->set_redirect_url('');
    }

    /**
     * Get the live Paddle gateway instance.
     *
     * @return PaddleGateway|null
     */
    private static function getGateway(): ?PaddleGateway
    {
        if (! function_exists('WC') || ! WC()->payment_gateways()) {
            return null;
        }

        $gateways = WC()->payment_gateways()->payment_gateways();

        if (! empty($gateways['arraysubs_paddle']) && $gateways['arraysubs_paddle'] instanceof PaddleGateway) {
            return $gateways['arraysubs_paddle'];
        }

        $gateway = new PaddleGateway();

        return $gateway->is_available() ? $gateway : null;
    }

    /**
     * Read and clear the first WooCommerce checkout error notice.
     *
     * @return string
     */
    private static function getCheckoutNoticeMessage(): string
    {
        $notices = function_exists('wc_get_notices') ? wc_get_notices('error') : [];
        $message = '';

        if (! empty($notices)) {
            $first   = reset($notices);
            $message = is_array($first) ? (string) ($first['notice'] ?? '') : (string) $first;
        }

        if (function_exists('wc_clear_notices')) {
            wc_clear_notices();
        }

        return wp_strip_all_tags($message);
    }
}
