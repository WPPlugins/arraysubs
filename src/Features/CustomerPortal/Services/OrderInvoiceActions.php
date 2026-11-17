<?php

namespace ArraySubs\Features\CustomerPortal\Services;

defined('ABSPATH') || exit;

/** Customer invoice links use the provider's ordinary WooCommerce account policy. */
final class OrderInvoiceActions
{
    public static function forOrder(\WC_Order $order): array
    {
        if (get_current_user_id() <= 0 || (int) $order->get_customer_id() !== get_current_user_id()) {
            return [];
        }

        try {
            // WP Overnight owns modern document lookup, availability, access keys,
            // labels and PDF/XML URLs. Listing actions does not initialize invoices.
            $order_actions = wc_get_account_orders_actions($order);
            $invoice_actions = [];
            foreach (['invoice', 'invoice_xml'] as $key) {
                $action = $order_actions[$key] ?? null;
                if (!is_array($action) || !is_string($action['name'] ?? null)
                    || !is_string($action['url'] ?? null) || trim($action['name']) === '') {
                    continue;
                }
                $url = esc_url_raw($action['url'], ['http', 'https']);
                if ($url !== '') {
                    $invoice_actions[$key] = ['name' => $action['name'], 'url' => $url];
                }
            }

            // Retain the alternative provider already supported by this portal.
            // Do not bypass WP Overnight's availability setting when it is active.
            if (!$invoice_actions && !function_exists('wcpdf_get_document')
                && is_callable(['WC_PDF_Invoices', 'get_invoice_url'])) {
                $url = \WC_PDF_Invoices::get_invoice_url($order->get_id());
                $url = is_string($url) ? esc_url_raw($url, ['http', 'https']) : '';
                if ($url !== '') {
                    $invoice_actions['invoice'] = ['name' => __('Invoice', 'arraysubs'), 'url' => $url];
                }
            }

            return $invoice_actions;
        } catch (\Throwable $error) {
            // An optional invoice integration must not hide order/payment history.
            try {
                wc_get_logger()->warning('Could not load customer order invoice actions.', [
                    'source' => 'arraysubs-customer-portal',
                    'order_id' => $order->get_id(),
                    'exception' => get_class($error),
                ]);
            } catch (\Throwable $logging_error) {
                // Preserve the portal even when the optional logger is unavailable.
            }
            return [];
        }
    }
}
