<?php

/**
 * Pay Pal Sync Trait
 *
 * Split from PayPalGateway.php — verbatim method moves only, no logic changes.
 *
 * @package ArraySubs\Features\AutomaticPayments\Gateways\PayPal\Traits
 */

namespace ArraySubs\Features\AutomaticPayments\Gateways\PayPal\Traits;

defined('ABSPATH') || exit;


trait PayPalSyncTrait
{
    /**
     * The recurring shipping PayPal should add to every billing cycle.
     *
     * The amount is the **gross** — net shipping plus the tax WooCommerce will
     * charge on it — because PayPal applies the plan's tax percentage to the plan
     * price and setup fee only, and adds `shipping_amount` on top untouched. Any
     * other choice makes PayPal's cycle total differ from the renewal order's,
     * and the completion gate compares them exactly.
     *
     * @param \WC_Order $order           Checkout order (for the tax location and address).
     * @param int       $subscription_id Subscription post ID.
     * @return array{amount: float, address: array}
     */
    private function resolvePayPalRecurringShipping(\WC_Order $order, int $subscription_id): array
    {
        $none = ['amount' => 0.0, 'address' => []];

        if ('yes' !== (string) get_post_meta($subscription_id, '_arraysubs_needs_shipping', true)) {
            return $none;
        }

        // One-time shipping is charged on the first order only, so PayPal must
        // not repeat it every cycle.
        if ('one-time' === (string) get_post_meta($subscription_id, '_arraysubs_shipping_type', true)) {
            return $none;
        }

        $net = (float) get_post_meta($subscription_id, '_arraysubs_renewal_shipping_total', true);

        if ($net <= 0) {
            $net = (float) get_post_meta($subscription_id, '_arraysubs_shipping_total', true);
        }

        if ($net <= 0) {
            return $none;
        }

        $gross = round($net + $this->computeShippingTax($order, $net), wc_get_price_decimals());

        if ($gross <= 0) {
            return $none;
        }

        return [
            'amount'  => $gross,
            'address' => $this->buildPayPalShippingAddress($order),
        ];
    }

    /**
     * The WooCommerce tax that applies to a shipping amount.
     *
     * @param \WC_Order $order Order supplying the tax location.
     * @param float     $net   Net shipping amount.
     * @return float
     */
    private function computeShippingTax(\WC_Order $order, float $net): float
    {
        if (! function_exists('wc_tax_enabled') || ! wc_tax_enabled() || $net <= 0) {
            return 0.0;
        }

        if ('none' === (string) get_option('woocommerce_shipping_tax_class', '')) {
            return 0.0;
        }

        $location = $this->getTaxLocationFromOrder($order);
        $rates    = \WC_Tax::get_shipping_tax_rates(null, [
            'country'  => $location['country'],
            'state'    => $location['state'],
            'postcode' => $location['postcode'],
            'city'     => $location['city'],
        ]);

        if (empty($rates)) {
            return 0.0;
        }

        // Shipping amounts are stored net, so tax is added rather than extracted.
        return round((float) array_sum(\WC_Tax::calc_tax($net, $rates, false)), wc_get_price_decimals());
    }

    /**
     * Build PayPal's shipping-address shape from an order.
     *
     * @param \WC_Order $order Checkout order.
     * @return array
     */
    private function buildPayPalShippingAddress(\WC_Order $order): array
    {
        $country = (string) $order->get_shipping_country() ?: (string) $order->get_billing_country();

        if ('' === $country) {
            return [];
        }

        $name = trim(
            (string) ($order->get_shipping_first_name() ?: $order->get_billing_first_name())
            . ' '
            . (string) ($order->get_shipping_last_name() ?: $order->get_billing_last_name())
        );

        $address = [
            'address_line_1' => (string) ($order->get_shipping_address_1() ?: $order->get_billing_address_1()),
            'admin_area_2'   => (string) ($order->get_shipping_city() ?: $order->get_billing_city()),
            'admin_area_1'   => (string) ($order->get_shipping_state() ?: $order->get_billing_state()),
            'postal_code'    => (string) ($order->get_shipping_postcode() ?: $order->get_billing_postcode()),
            'country_code'   => $country,
        ];

        $line_2 = (string) ($order->get_shipping_address_2() ?: $order->get_billing_address_2());

        if ('' !== $line_2) {
            $address['address_line_2'] = $line_2;
        }

        return array_filter([
            'name'    => '' !== $name ? ['full_name' => $name] : null,
            'address' => array_filter($address, static fn ($value): bool => '' !== $value),
        ]);
    }

    /**
     * Parse PayPal's `YYYY-MM` card expiry into month and year parts.
     *
     * Returns empty strings for anything that is not that exact shape, because a
     * half-read expiry would drive a warning about a date we do not actually know.
     *
     * @param string $expiry Raw PayPal expiry value.
     * @return array{month: string, year: string}
     */
    private function parsePayPalCardExpiry(string $expiry): array
    {
        if (1 !== preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/D', trim($expiry), $matches)) {
            return ['month' => '', 'year' => ''];
        }

        return ['month' => (string) (int) $matches[2], 'year' => $matches[1]];
    }

    /**
     * Read PayPal's own status for a subscription.
     *
     * An empty string means the question could not be answered — a transport
     * error, a 5xx, or a malformed body. Callers must treat that as unknown and
     * park, never as a status.
     *
     * @param string $paypal_sub_id PayPal subscription ID.
     * @return string Uppercase PayPal status, or an empty string.
     */
    private function readPayPalSubscriptionStatus(string $paypal_sub_id): string
    {
        $subscription = $this->getApi()->getSubscription($paypal_sub_id);

        if (is_wp_error($subscription)) {
            return '';
        }

        $status = strtoupper((string) ($subscription['status'] ?? ''));

        return in_array(
            $status,
            ['APPROVAL_PENDING', 'APPROVED', 'ACTIVE', 'SUSPENDED', 'CANCELLED', 'EXPIRED'],
            true
        ) ? $status : '';
    }

    /**
     * Pull authoritative subscription state from PayPal.
     *
     * @param int $subscription_id Subscription ID.
     * @return array
     */
    public function syncFromGateway(int $subscription_id): array
    {
        $paypal_sub_id = (string) get_post_meta($subscription_id, self::META_PAYPAL_SUBSCRIPTION_ID, true);

        if ('' === $paypal_sub_id) {
            return [
                'success'           => false,
                'message'           => __('No PayPal subscription linked.', 'arraysubs'),
                'gateway_status'    => '',
                'next_payment_date' => '',
                'payment_method'    => [],
                'recent_charges'    => [],
                'raw'               => [],
            ];
        }

        $sub = $this->getApi()->getSubscription($paypal_sub_id);
        if (is_wp_error($sub)) {
            return [
                'success'           => false,
                'message'           => $sub->get_error_message(),
                'gateway_status'    => '',
                'next_payment_date' => '',
                'payment_method'    => [],
                'recent_charges'    => [],
                'raw'               => [],
            ];
        }

        $status            = strtoupper((string) ($sub['status'] ?? ''));
        $next_billing_time = (string) ($sub['billing_info']['next_billing_time'] ?? '');
        $next_payment_date = '';
        if ('' !== $next_billing_time) {
            $ts = strtotime($next_billing_time);
            if ($ts) {
                $next_payment_date = gmdate('Y-m-d H:i:s', $ts);
            }
        }

        $gateway_status = 'inactive';
        if ('ACTIVE' === $status) {
            $gateway_status = 'active';
        } elseif ('SUSPENDED' === $status) {
            $gateway_status = 'paused';
        } elseif ('CANCELLED' === $status || 'EXPIRED' === $status) {
            $gateway_status = 'inactive';
        }

        // Surface payment-method details so the admin "Sync from Gateway"
        // action can reconcile brand/last4 drift.
        $payment_method = [];
        $card_info      = $sub['subscriber']['payment_source']['card'] ?? [];
        if (! empty($card_info)) {
            $payment_method = [
                'brand' => $card_info['brand'] ?? '',
                'last4' => $card_info['last_digits'] ?? '',
            ];
        }

        return [
            'success'           => true,
            'message'           => __('PayPal state retrieved.', 'arraysubs'),
            'gateway_status'    => $gateway_status,
            'next_payment_date' => $next_payment_date,
            'payment_method'    => $payment_method,
            'recent_charges'    => [],
            'raw'               => $sub,
        ];
    }

    public function formatPaymentMethodForDisplay(int $subscription_id): array
    {
        $brand   = get_post_meta($subscription_id, '_payment_method_brand', true);
        $last4   = get_post_meta($subscription_id, '_payment_method_last4', true);
        $pm_type = get_post_meta($subscription_id, '_payment_method_type', true);

        $title = 'PayPal';
        if (! empty($brand) && ! empty($last4) && 'paypal' !== $pm_type) {
            $title = sprintf('%s ****%s', ucfirst($brand), $last4);
        }

        return [
            'gateway'     => $this->id,
            'title'       => $title,
            'brand'       => ! empty($brand) ? $brand : 'PayPal',
            'last4'       => $last4,
            'expiry'      => '',
            'is_expired'  => false,
            'can_update'  => true,
            'update_url'  => '',
            'update_type' => 'reauthorize',
        ];
    }

    /**
     * Get payment method update mechanism.
     *
     * PayPal requires a new Billing Agreement approval. The existing PayPal
     * subscription must be cancelled and a new one created, which is
     * a disruptive process.
     *
     * @param int   $subscription_id The subscription ID.
     * @param array $context         Update context.
     * @return array{success: bool, type: string, url: string, message: string, raw: array}
     */
    public function getPaymentMethodUpdateMechanism(int $subscription_id, array $context = []): array
    {
        return [
            'success' => true,
            'type'    => 'reauthorize',
            'url'     => '',
            'message' => __('To update your PayPal payment method, a new PayPal authorization is required. Your current subscription will be migrated to the new payment source.', 'arraysubs'),
            'raw'     => [],
        ];
    }
}
