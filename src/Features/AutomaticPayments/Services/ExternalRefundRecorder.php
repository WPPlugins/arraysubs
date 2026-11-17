<?php

/**
 * External Refund Recorder
 *
 * Mirrors a refund issued in the provider's own dashboard into WooCommerce.
 *
 * An order note is not a refund. WooCommerce only moves an order to Refunded once
 * a local refund record exists, so a refund made in the Paddle or PayPal
 * dashboard — the normal support workflow, especially for a merchant of record —
 * left the order reading fully paid: wrong in reports, wrong in the customer's
 * account, and it let the same money be refunded a second time.
 *
 * Two things make this safe to run from a webhook that can be redelivered:
 *
 * - the provider's refund id is stored on the local refund, so the same refund is
 *   never mirrored twice;
 * - the amount is a **delta** against `get_total_refunded()`, so a provider that
 *   reports cumulative totals (or sends the same adjustment twice with a changed
 *   status) cannot stack refunds past the order total.
 *
 * @package ArraySubs\Features\AutomaticPayments\Services
 * @since 1.0.0
 */

namespace ArraySubs\Features\AutomaticPayments\Services;

defined('ABSPATH') || exit;

/**
 * Records provider-side refunds as WooCommerce refunds.
 */
class ExternalRefundRecorder
{
    /**
     * Static recorder, not a hooked service.
     *
     * @var bool
     */
    public static $loadable = false;

    /**
     * Refund meta holding the provider's own refund identifier.
     *
     * @var string
     */
    public const REFUND_REFERENCE_META = '_arraysubs_gateway_refund_id';

    /**
     * Refund meta naming the gateway a mirrored refund came from.
     *
     * @var string
     */
    public const REFUND_SOURCE_META = '_arraysubs_external_gateway_refund';

    /**
     * Mirror a provider-side refund into WooCommerce.
     *
     * @param string    $gateway_slug    Canonical gateway slug.
     * @param \WC_Order $order           Refunded order.
     * @param int       $subscription_id Subscription post ID, when known.
     * @param array     $refund          `reference`, `amount`, `cumulative_amount`, `currency`, `reason`.
     * @return bool Whether a local refund was created.
     */
    public static function record(
        string $gateway_slug,
        \WC_Order $order,
        int $subscription_id,
        array $refund
    ): bool {
        $reference = sanitize_text_field((string) ($refund['reference'] ?? ''));

        if ('' !== $reference && self::orderHasRefundReference($order, $reference)) {
            return false;
        }

        $order_total = (float) $order->get_total();
        $refunded    = (float) $order->get_total_refunded();
        $remaining   = max(0.0, $order_total - $refunded);

        if ($order_total <= 0 || $remaining <= 0) {
            return false;
        }

        // A provider that reports the running total refunded is asking for a
        // delta; one that reports only this refund's amount already gives it.
        $cumulative = (float) ($refund['cumulative_amount'] ?? 0);
        $delta      = $cumulative > 0
            ? min($order_total, $cumulative) - $refunded
            : (float) ($refund['amount'] ?? 0);

        $amount = round(min($remaining, max(0.0, $delta)), wc_get_price_decimals());

        if ($amount <= 0) {
            return false;
        }

        $created = wc_create_refund([
            'amount'   => $amount,
            'reason'   => self::buildReason($refund, $reference),
            'order_id' => $order->get_id(),
            // The money already moved at the provider. Asking WooCommerce to
            // refund it again would send a second refund to the gateway.
            'refund_payment' => false,
            'restock_items'  => false,
        ]);

        if (is_wp_error($created)) {
            $order->add_order_note(sprintf(
                /* translators: 1: gateway slug, 2: error message */
                __('ArraySubs could not mirror a refund made at %1$s into WooCommerce: %2$s', 'arraysubs'),
                esc_html($gateway_slug),
                $created->get_error_message()
            ));

            PaymentLoggingService::logPayment(
                $gateway_slug,
                $subscription_id,
                sprintf(
                    'External refund %1$s could not be mirrored into WooCommerce (%2$s).',
                    $reference ?: 'unknown',
                    sanitize_key((string) $created->get_error_code())
                ),
                'error'
            );

            return false;
        }

        if ('' !== $reference) {
            $created->update_meta_data(self::REFUND_REFERENCE_META, $reference);
        }

        $created->update_meta_data(self::REFUND_SOURCE_META, sanitize_key($gateway_slug));
        $created->save();

        PaymentLoggingService::logPayment(
            $gateway_slug,
            $subscription_id,
            sprintf(
                'Refund made at the provider mirrored into WooCommerce: %1$s for %2$s.',
                $reference ?: 'unknown',
                wc_format_decimal((string) $amount, wc_get_price_decimals())
            )
        );

        return true;
    }

    /**
     * Whether a provider refund id already has a local refund record.
     *
     * @param \WC_Order $order     Order to inspect.
     * @param string    $reference Provider refund id.
     * @return bool
     */
    public static function orderHasRefundReference(\WC_Order $order, string $reference): bool
    {
        foreach ($order->get_refunds() as $refund) {
            if (hash_equals($reference, (string) $refund->get_meta(self::REFUND_REFERENCE_META, true))) {
                return true;
            }

            // Older Stripe-mirrored refunds carry the provider id under the
            // official plugin's key.
            if (hash_equals($reference, (string) $refund->get_meta('_stripe_refund_id', true))) {
                return true;
            }
        }

        return false;
    }

    /**
     * The reason recorded on the local refund.
     *
     * @param array  $refund    Refund descriptor.
     * @param string $reference Provider refund id.
     * @return string
     */
    private static function buildReason(array $refund, string $reference): string
    {
        $reason = trim((string) ($refund['reason'] ?? ''));

        if ('' === $reason) {
            $reason = __('Refunded at the payment provider', 'arraysubs');
        }

        if ('' === $reference) {
            return $reason;
        }

        return sprintf(
            /* translators: 1: reason, 2: provider refund reference */
            __('%1$s (reference: %2$s)', 'arraysubs'),
            $reason,
            $reference
        );
    }
}
