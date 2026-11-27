<?php

/**
 * Payment Hooks Payment Filters Trait
 *
 * Split from Hooks.php — verbatim method moves only, no logic changes.
 *
 * @package ArraySubs\Features\AutomaticPayments\Services\Traits
 */

namespace ArraySubs\Features\AutomaticPayments\Services\Traits;

defined('ABSPATH') || exit;

use ArraySubs\Supports\GatewayMetaStore;
use ArraySubs\Features\AutomaticPayments\Gateways\Stripe\StripeDelegate;
use ArraySubs\Features\AutomaticPayments\Services\GatewayRegistry;
use ArraySubs\Features\AutomaticPayments\Services\GatewayResolver;
use ArraySubs\Features\AutomaticPayments\Services\PaymentLoggingService;

trait PaymentHooksPaymentFiltersTrait
{
    /**
     * Respond to arraysubs_is_automatic_payment filter.
     * Returns true if the subscription has a registered and enabled gateway.
     *
     * @param bool $is_automatic Current filter value.
     * @param int  $subscription_id The subscription post ID.
     * @return bool
     */
    public function filterIsAutomaticPayment(bool $is_automatic, int $subscription_id): bool
    {
        // The verified detach tombstone wins over stale routing keys left by a
        // partially completed deletion. Returning true here would suppress the
        // manual invoice even though every automatic charge path rejects it.
        if (GatewayMetaStore::isDetached($subscription_id)) {
            return false;
        }

        if ($is_automatic) {
            return true;
        }

        $gateway_slug = get_post_meta($subscription_id, '_payment_gateway', true);

        if (empty($gateway_slug)) {
            return false;
        }

        if (! GatewayRegistry::isRegistered($gateway_slug)) {
            return false;
        }

        // A Mollie subscription without a stored credential cannot be charged:
        // either it predates the delegate (raw host-gateway slug resolved
        // through the alias map) or its checkout never created a mandate.
        // Calling it "automatic" would suppress the renewal invoice email
        // while no charge is ever attempted, so the customer would never be
        // asked to pay and the subscription would lapse in silence. It stays
        // manual until a credential is captured.
        //
        // Stripe/Paddle/PayPal deliberately keep their existing semantics.
        $credential_gated = GatewayRegistry::isAlias($gateway_slug)
            || 'mollie' === sanitize_key((string) $gateway_slug);

        if (
            $credential_gated
            && '' === (string) get_post_meta($subscription_id, '_gateway_payment_method_id', true)
        ) {
            return false;
        }

        // A credential the gateway refuses to charge (revoked token, vanished
        // or revoked mandate, a method Stripe cannot charge off-session) is
        // no credential: classifying the subscription as automatic would
        // suppress its renewal invoice email while every charge is refused,
        // so the customer would hear nothing until the grace machinery
        // cancels. Manual until it recovers. Stripe marks its own bindings
        // errored for exactly this (mandate revoked, non-reusable method);
        // Paddle and PayPal keep their existing semantics.
        if (
            ($credential_gated || StripeDelegate::ownsGatewayId((string) $gateway_slug))
            && 'errored' === strtolower((string) get_post_meta($subscription_id, '_gateway_status', true))
        ) {
            return false;
        }

        return true;
    }

    /**
     * Respond to arraysubs_should_process_automatic_payment filter.
     * Validates that the gateway is available and the subscription has valid tokens.
     *
     * @param bool      $should_process Current filter value.
     * @param int       $subscription_id The subscription post ID.
     * @param \WC_Order $order          The renewal order.
     * @return bool
     */
    public function filterShouldProcessPayment(bool $should_process, int $subscription_id, $order): bool
    {
        if (! $should_process) {
            return false;
        }

        $gateway = GatewayResolver::resolveForSubscription($subscription_id);

        if (! $gateway) {
            PaymentLoggingService::logPayment(
                'unknown',
                $subscription_id,
                'Cannot process automatic payment: gateway not found or disabled',
                'warning'
            );
            return false;
        }

        // Check if customer has disabled auto-renew for this subscription
        if (
            function_exists('arraysubs_is_auto_renew_enabled')
            && ! arraysubs_is_auto_renew_enabled($subscription_id)
        ) {
            PaymentLoggingService::logPayment(
                $gateway->getGatewaySlug(),
                $subscription_id,
                'Automatic payment skipped: customer disabled auto-renew. Falling back to manual renewal invoice.',
                'info'
            );
            return false;
        }

        // Only an active gateway billing context should auto-charge renewals.
        $gateway_status = strtolower((string) get_post_meta($subscription_id, '_gateway_status', true));
        if (! empty($gateway_status) && 'active' !== $gateway_status) {
            PaymentLoggingService::logPayment(
                $gateway->getGatewaySlug(),
                $subscription_id,
                sprintf('Cannot process automatic payment: gateway status is %s', $gateway_status),
                'warning'
            );
            return false;
        }

        // Check that payment method is stored
        $pm_id = get_post_meta($subscription_id, '_gateway_payment_method_id', true);
        if (empty($pm_id)) {
            PaymentLoggingService::logPayment(
                $gateway->getGatewaySlug(),
                $subscription_id,
                'Cannot process automatic payment: no payment method stored',
                'warning'
            );
            return false;
        }

        return true;
    }

    /**
     * Respond to arraysubs_has_automatic_gateways filter.
     *
     * @param bool $has_gateways Current filter value.
     * @return bool
     */
    public function filterHasAutomaticGateways(bool $has_gateways): bool
    {
        if ($has_gateways) {
            return true;
        }

        return GatewayRegistry::hasEnabledGateways();
    }

    /**
     * Check whether an automatic-payment subscription supports retention offers.
     *
     * Current support matrix:
     * - Manual renewals: supported in core (handled before this filter runs)
     * - Stripe: supported
     * - PayPal/Paddle: unsupported
     *
     * @param bool   $supports        Current support state.
     * @param int    $subscription_id Subscription post ID.
     * @param string $gateway_slug    Resolved gateway slug.
     * @return bool
     */
    public function filterRetentionOfferSupport(bool $supports, int $subscription_id, string $gateway_slug): bool
    {
        if ($supports) {
            return true;
        }

        $gateway = GatewayRegistry::get($gateway_slug);

        if (! $gateway || ! $gateway->isGatewayEnabled()) {
            return false;
        }

        return $gateway->supportsSubscriptionCapability('retention_amount_update');
    }
}
