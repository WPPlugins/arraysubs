<?php

/**
 * Stripe Mandate Registry
 *
 * Caches Stripe mandate IDs on subscriptions and exposes them for off-session
 * bank-debit renewals.
 *
 * @package ArraySubs\Features\AutomaticPayments\Services
 */

namespace ArraySubs\Features\AutomaticPayments\Services;

defined('ABSPATH') || exit;

use ArraySubs\Supports\GatewayMetaStore;

/**
 * Mandate registry.
 */
class MandateRegistry
{
    /**
     * Cache the mandate from a WooCommerce order.
     *
     * @param \WC_Order $order           Source order.
     * @param int       $subscription_id Subscription ID.
     * @return string|\WP_Error Sanitized mandate ID, or persistence error.
     */
    public static function cacheFromOrder(\WC_Order $order, int $subscription_id)
    {
        $mandate_id = (string) $order->get_meta('_stripe_mandate_id', true);

        if ('' === $mandate_id && class_exists('\WC_Stripe_Order_Helper')) {
            try {
                $helper     = \WC_Stripe_Order_Helper::get_instance();
                $mandate_id = (string) $helper->get_stripe_mandate_id($order);
            } catch (\Throwable $throwable) {
                $mandate_id = '';
            }
        }

        if ('' !== $mandate_id) {
            $mandate_id = sanitize_text_field($mandate_id);
            $result     = GatewayMetaStore::persist(
                $subscription_id,
                ['_gateway_mandate_id' => $mandate_id]
            );

            if (is_wp_error($result)) {
                return $result;
            }
        }

        return $mandate_id;
    }

    /**
     * Cache a mandate resolved from a gateway API.
     *
     * Gateways whose mandate does not live on the WooCommerce order — Mollie
     * only writes it when WooCommerce Subscriptions is installed — read theirs
     * back from the API and store it through here.
     *
     * @param int    $subscription_id Subscription ID.
     * @param string $mandate_id      Mandate ID.
     * @return string|\WP_Error Sanitized mandate ID, or persistence error.
     */
    public static function cacheMandate(int $subscription_id, string $mandate_id)
    {
        $mandate_id = sanitize_text_field($mandate_id);

        if ('' !== $mandate_id) {
            $result = GatewayMetaStore::persist(
                $subscription_id,
                ['_gateway_mandate_id' => $mandate_id]
            );

            if (is_wp_error($result)) {
                return $result;
            }
        }

        return $mandate_id;
    }

    /**
     * Get a cached mandate for a subscription.
     *
     * @param int $subscription_id Subscription ID.
     * @return string|null
     */
    public static function getMandateForSubscription(int $subscription_id): ?string
    {
        $mandate_id = (string) get_post_meta($subscription_id, '_gateway_mandate_id', true);

        return '' !== $mandate_id ? $mandate_id : null;
    }
}
