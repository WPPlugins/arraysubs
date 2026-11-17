<?php

/**
 * Saved order context for initial subscription payment decisions.
 *
 * @package ArraySubs\Features\Subscriptions\Services
 */

namespace ArraySubs\Features\Subscriptions\Services;

defined('ABSPATH') || exit;

/**
 * Read checkout values that remain available during payment webhooks.
 */
final class InitialPaymentContext
{
    /**
     * Stateless helper; do not instantiate through the feature loader.
     *
     * @var bool
     */
    public static $loadable = false;

    /**
     * Build context without exposing gateway secrets or arbitrary order meta.
     *
     * Additional fields are grouped by billing, shipping and other, with
     * their original namespaced field IDs (for example, tec-logic/imei).
     * Values retain their saved data types, including arrays and zero values.
     * Custom fields are populated by integrations such as Checkout Builder.
     *
     * @param \WP_Post  $subscription Subscription post.
     * @param \WC_Order $order        Initial order.
     * @return array<string, mixed>
     */
    public static function build(\WP_Post $subscription, \WC_Order $order): array
    {
        $fields = [
            'billing'     => $order->get_address('billing'),
            'shipping'    => $order->get_address('shipping'),
            'order_notes' => $order->get_customer_note('edit'),
            'additional'  => self::getAdditionalFields($order),
            'custom'      => [],
        ];

        /**
         * Add saved checkout fields from third-party checkout integrations.
         *
         * Read from the order rather than the current HTTP request: payment
         * confirmation may arrive in a webhook without checkout POST data.
         * Return the complete fields array, preserving existing entries.
         *
         * @param array     $fields       Saved billing, shipping, order_notes,
         *                                additional and custom checkout data.
         * @param \WP_Post  $subscription Subscription post.
         * @param \WC_Order $order        Initial order.
         */
        $filtered_fields = apply_filters('arraysubs_initial_payment_checkout_fields', $fields, $subscription, $order);

        return [
            'gateway' => [
                'id'             => $order->get_payment_method('edit'),
                'title'          => $order->get_payment_method_title('edit'),
                'transaction_id' => $order->get_transaction_id('edit'),
            ],
            'checkout_fields' => is_array($filtered_fields) ? $filtered_fields : $fields,
        ];
    }

    /**
     * Read only persisted WooCommerce Additional Checkout Fields metadata.
     *
     * WooCommerce's field service also resolves defaults for missing fields.
     * Reading the documented storage prefixes avoids including values that
     * the customer never saved, and works after a field is unregistered.
     * WC_Order metadata access supports both HPOS and legacy order storage.
     *
     * @param \WC_Order $order Initial order.
     * @return array<string, array<string, mixed>>
     */
    private static function getAdditionalFields(\WC_Order $order): array
    {
        $fields = ['billing' => [], 'shipping' => [], 'other' => []];
        $prefixes = [
            'billing'  => '_wc_billing/',
            'shipping' => '_wc_shipping/',
            'other'    => '_wc_other/',
        ];

        foreach ($order->get_meta_data() as $meta) {
            $data = $meta->get_data();
            $key = $data['key'] ?? '';
            if (!is_string($key)) {
                continue;
            }

            foreach ($prefixes as $group => $prefix) {
                if (0 !== strpos($key, $prefix)) {
                    continue;
                }

                $field_id = substr($key, strlen($prefix));
                if ('' !== $field_id) {
                    $fields[$group][$field_id] = $data['value'];
                }
                break;
            }
        }

        return $fields;
    }
}
