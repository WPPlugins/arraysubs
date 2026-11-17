<?php

namespace ArraySubs\Features\RecurringBilling\Services;

defined('ABSPATH') || exit;

/** Preserve invoice customer identification without copying document identity. */
final class PdfInvoiceCustomerMetadata
{
    public static $loadable = true;

    /** WP Overnight preserves these same original-order fields on renewals. */
    private const CUSTOMER_KEYS = [
        '_wpo_ips_checkout_field',
        '_peppol_endpoint_eas',
        '_peppol_endpoint_id',
    ];

    public function __construct()
    {
        add_action('arraysubs_renewal_order_built', [$this, 'copyCustomerMetadata'], 20, 2);
    }

    public function copyCustomerMetadata($order, int $subscription_id): void
    {
        if (!$order instanceof \WC_Order || $order->get_id() <= 0 || $subscription_id <= 0
            || $order->get_meta('_is_renewal_order', true) !== 'yes'
            || !arraysubs_order_belongs_to_subscription($order, $subscription_id)) {
            return;
        }

        $parent = arraysubs_get_subscription_parent_order($subscription_id);
        if (!$parent instanceof \WC_Order || $parent->get_id() === $order->get_id()
            || !arraysubs_order_belongs_to_subscription($parent, $subscription_id)) {
            return;
        }

        // Keep the original billing snapshot even when the invoice plugin is
        // temporarily disabled. No third-party runtime or customer-profile reads.
        $changed = false;
        foreach (self::CUSTOMER_KEYS as $key) {
            if ($order->meta_exists($key)) {
                continue;
            }

            $value = $parent->get_meta($key, true, 'edit');
            if (!is_scalar($value) || (string) $value === '') {
                continue;
            }

            $order->update_meta_data($key, $value);
            $changed = true;
        }

        if ($changed) {
            $order->save_meta_data();
        }
    }
}
