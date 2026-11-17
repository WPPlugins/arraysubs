<?php

/**
 * Mollie Mandate Rebinder
 *
 * Re-resolves a subscription's Mollie mandate on request, and revokes one on
 * explicit request.
 *
 * Mollie holds no subscription object: renewals are charged against a mandate,
 * and a new mandate only comes from a new first payment. Mollie for WooCommerce
 * saves no WooCommerce payment tokens, so no WooCommerce token event says that
 * a Mollie customer changed their payment method.
 *
 * Rebinding always goes through `MollieMandateResolver`, which treats the stored
 * mandate as a hint and asks Mollie what it actually holds — Mollie rotates
 * mandate IDs when an iDEAL or Bancontact first payment produces a SEPA mandate,
 * so the new mandate's id is not predictable from the old one.
 *
 * @package ArraySubs\Features\AutomaticPayments\Services
 * @since 1.0.0
 */

namespace ArraySubs\Features\AutomaticPayments\Services;

defined('ABSPATH') || exit;

use ArraySubs\Supports\GatewayMetaStore;
use ArraySubs\Features\AutomaticPayments\Gateways\Mollie\MollieDelegate;

/**
 * Rebinds and revokes Mollie mandates on request.
 */
class MollieMandateRebinder
{
    /**
     * Enable auto-loading.
     *
     * @var bool
     */
    public static $loadable = true;

    /**
     * Constructor — register hooks.
     */
    public function __construct()
    {
        // The customer's rebind request (REST `/rebind`): ask Mollie which
        // mandate it holds for the customer now.
        add_filter('arraysubs_gateway_rebind_payment_method', [$this, 'filterRebindResult'], 10, 2);

        add_filter('arraysubs_gateway_revoke_payment_authorisation', [$this, 'filterRevokeResult'], 10, 3);
    }

    /**
     * Revoke a Mollie mandate on explicit request.
     *
     * Cancelling a subscription deliberately does **not** revoke the mandate: it
     * is the customer's standing authorisation and may back other subscriptions,
     * so revoking it as a side effect would stop billing on subscriptions nobody
     * asked about. That default stands. This is the explicit escape hatch for the
     * cases where a merchant genuinely wants it — a customer request, a GDPR
     * erasure, fraud — and it names every subscription it would affect first.
     *
     * @param mixed $result          Current result, or null when unhandled.
     * @param int   $subscription_id Subscription post ID.
     * @param bool  $confirmed       Whether the caller confirmed the impact.
     * @return mixed
     */
    public function filterRevokeResult($result, int $subscription_id, bool $confirmed = false)
    {
        if (is_array($result)) {
            return $result;
        }

        if (! hash_equals(
            MollieDelegate::GATEWAY_SLUG,
            sanitize_key((string) get_post_meta($subscription_id, '_payment_gateway', true))
        )) {
            return $result;
        }

        $customer_id = (string) get_post_meta($subscription_id, '_gateway_customer_id', true);
        $mandate_id  = (string) get_post_meta($subscription_id, '_gateway_mandate_id', true);

        if ('' === $customer_id || '' === $mandate_id) {
            return [
                'success' => false,
                'message' => __('This subscription has no Mollie mandate to revoke.', 'arraysubs'),
            ];
        }

        $affected = $this->getSubscriptionsSharingMandate($mandate_id, $subscription_id);

        if (! $confirmed) {
            return [
                'success'               => false,
                'requires_confirmation' => true,
                'affected_subscriptions' => $affected,
                'message'               => [] === $affected
                    ? __('Revoking this mandate stops automatic renewals for this subscription. The customer will have to authorise a new payment method.', 'arraysubs')
                    : sprintf(
                        /* translators: %s: comma-separated subscription IDs */
                        __('This mandate also authorises subscriptions %s. Revoking it stops automatic renewals for all of them, and each customer will have to authorise a new payment method.', 'arraysubs'),
                        implode(', ', array_map(static fn (int $id): string => '#' . $id, $affected))
                    ),
            ];
        }

        $client = MollieApiClient::forMode(MollieAvailability::getGlobalMode());

        if (! $client instanceof MollieApiClient) {
            return [
                'success' => false,
                'message' => __('No Mollie API key is configured for the store\'s current mode.', 'arraysubs'),
            ];
        }

        $revoked = $client->delete(
            'customers/' . rawurlencode($customer_id) . '/mandates/' . rawurlencode($mandate_id)
        );

        if (is_wp_error($revoked)) {
            $error_data = (array) $revoked->get_error_data();

            // Already gone at Mollie is the outcome we wanted.
            if (404 !== (int) ($error_data['status'] ?? 0)) {
                return [
                    'success' => false,
                    'message' => sprintf(
                        /* translators: %s: reason reported by Mollie */
                        __('Mollie did not revoke the mandate: %s', 'arraysubs'),
                        $revoked->get_error_message()
                    ),
                ];
            }
        }

        // Every subscription that mandate backed now has no way to charge, so all
        // of them are told — not just the one the request named.
        foreach (array_merge([$subscription_id], $affected) as $affected_id) {
            $this->recordMandateRevocation((int) $affected_id, $mandate_id);
        }

        return [
            'success' => true,
            'message' => __('The Mollie mandate was revoked. Affected subscriptions need a new payment method before they can renew.', 'arraysubs'),
        ];
    }

    /**
     * Record a revoked mandate against a subscription.
     *
     * @param int    $subscription_id Subscription post ID.
     * @param string $mandate_id      Revoked mandate ID.
     * @return void
     */
    private function recordMandateRevocation(int $subscription_id, string $mandate_id): void
    {
        // The binding is cleared rather than kept: leaving it would let a renewal
        // attempt charge a mandate Mollie no longer honours, and read as a payment
        // failure rather than as a missing payment method.
        $persisted = GatewayMetaStore::persist($subscription_id, [
            '_gateway_mandate_id'        => '',
            '_gateway_payment_method_id' => '',
            '_gateway_status'            => 'needs_payment_method',
        ]);

        if (!is_wp_error($persisted)) {
            $subscription = arraysubs_get_subscription($subscription_id);
            if ($subscription instanceof \WP_Post) {
                /**
                 * Fires after a remotely revoked authorisation is saved locally.
                 *
                 * @param \WP_Post $subscription Subscription whose authorisation was revoked.
                 * @param string   $gateway      Canonical payment gateway slug.
                 */
                try {
                    do_action('arraysubs_payment_authorisation_revoked', $subscription, MollieDelegate::GATEWAY_SLUG);
                } catch (\Throwable $error) {
                    if (function_exists('wc_get_logger')) {
                        wc_get_logger()->error('A payment authorisation event listener failed.', [
                            'source' => 'arraysubs-payment-events',
                            'subscription_id' => $subscription_id,
                            'exception' => get_class($error),
                        ]);
                    }
                }
            }
        }

        if (function_exists('arraysubs_add_subscription_note')) {
            arraysubs_add_subscription_note(
                $subscription_id,
                sprintf(
                    /* translators: %s: Mollie mandate ID */
                    __('The Mollie mandate %s was revoked at the store\'s request. Automatic renewals cannot be charged until the customer authorises a new payment method.', 'arraysubs'),
                    $mandate_id
                ),
                'private',
                0,
                [],
                'subscription'
            );
        }

        PaymentLoggingService::logPayment(
            MollieDelegate::GATEWAY_SLUG,
            $subscription_id,
            sprintf('Mollie mandate %s revoked on explicit request.', $mandate_id),
            'warning'
        );
    }

    /**
     * Other subscriptions authorised by the same mandate.
     *
     * @param string $mandate_id      Mandate ID.
     * @param int    $exclude         Subscription to leave out.
     * @return array<int, int>
     */
    private function getSubscriptionsSharingMandate(string $mandate_id, int $exclude): array
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $ids = array_map('intval', (array) $wpdb->get_col(
            $wpdb->prepare(
                "SELECT p.ID
                   FROM {$wpdb->posts} p
                   INNER JOIN {$wpdb->postmeta} m
                     ON m.post_id = p.ID AND m.meta_key = '_gateway_mandate_id'
                  WHERE p.post_type = 'arraysubs_data'
                    AND p.post_status NOT IN ('arraysubs-cancelled', 'arraysubs-expired', 'trash')
                    AND m.meta_value = %s
                    AND p.ID != %d
                  LIMIT 100",
                $mandate_id,
                $exclude
            )
        ));

        return array_values(array_filter($ids));
    }

    /**
     * Answer the shared rebind filter for Mollie subscriptions.
     *
     * @param mixed $result          Current result, or null when unhandled.
     * @param int   $subscription_id Subscription post ID.
     * @return mixed
     */
    public function filterRebindResult($result, int $subscription_id)
    {
        if (is_array($result)) {
            return $result;
        }

        if (! hash_equals(
            MollieDelegate::GATEWAY_SLUG,
            sanitize_key((string) get_post_meta($subscription_id, '_payment_gateway', true))
        )) {
            return $result;
        }

        return $this->rebindSubscription($subscription_id);
    }

    /**
     * Rebind one subscription onto the customer's current Mollie mandate.
     *
     * @param int $subscription_id Subscription post ID.
     * @return array{success: bool, mandate_id: string, message: string}
     */
    public function rebindSubscription(int $subscription_id): array
    {
        $failure = ['success' => false, 'mandate_id' => '', 'message' => ''];

        if (GatewayMetaStore::isDetached($subscription_id)) {
            $failure['message'] = __('This subscription is no longer linked to Mollie.', 'arraysubs');

            return $failure;
        }

        $customer_id = (string) get_post_meta($subscription_id, '_gateway_customer_id', true);

        if ('' === $customer_id) {
            $failure['message'] = __('No Mollie customer is linked to this subscription.', 'arraysubs');

            return $failure;
        }

        $client = MollieApiClient::forMode(MollieAvailability::getGlobalMode());

        if (! $client instanceof MollieApiClient) {
            $failure['message'] = __('No Mollie API key is configured for the store\'s current mode.', 'arraysubs');

            return $failure;
        }

        $stored = (string) get_post_meta($subscription_id, '_gateway_mandate_id', true);
        $prefer = (string) get_post_meta($subscription_id, '_payment_method_type', true);

        $mandate = MollieMandateResolver::resolve($client, $customer_id, $stored, $prefer);

        // "error" means Mollie could not be asked. Treating that as "no mandate"
        // and clearing the binding would stop renewals on a working subscription.
        if ('error' === (string) $mandate['status']) {
            $failure['message'] = (string) $mandate['message'];

            return $failure;
        }

        if ('valid' !== (string) $mandate['status'] || '' === (string) $mandate['mandate_id']) {
            $failure['message'] = __('Mollie does not hold a usable mandate for this customer yet.', 'arraysubs');

            return $failure;
        }

        $mandate_id = (string) $mandate['mandate_id'];

        if ('' !== $stored && hash_equals($stored, $mandate_id)) {
            $this->restoreChargeableStatus($subscription_id);

            return [
                'success'    => true,
                'mandate_id' => $mandate_id,
                'message'    => __('This subscription already uses the current Mollie mandate.', 'arraysubs'),
            ];
        }

        $described = MollieMandateResolver::describe(
            is_array($mandate['details']) ? $mandate['details'] : [],
            (string) $mandate['method']
        );

        $persisted = GatewayMetaStore::persist($subscription_id, [
            '_gateway_mandate_id'          => $mandate_id,
            '_gateway_payment_method_id'   => $mandate_id,
            '_payment_method_type'         => (string) $mandate['method'],
            '_payment_method_brand'        => (string) $described['brand'],
            '_payment_method_last4'        => (string) $described['last4'],
            '_payment_method_expiry_month' => (string) $described['expiry_month'],
            '_payment_method_expiry_year'  => (string) $described['expiry_year'],
            '_payment_method_updated_at'   => current_time('mysql', true),
            '_payment_method_source'       => MollieDelegate::GATEWAY_SLUG,
        ]);

        if (is_wp_error($persisted)) {
            $failure['message'] = __('The new Mollie mandate could not be saved against this subscription.', 'arraysubs');

            return $failure;
        }

        $this->restoreChargeableStatus($subscription_id);

        // A new mandate is a new chance for a subscription that was waiting on
        // one, so the dunning counter starts clean.
        if (function_exists('arraysubs_reset_payment_retry_attempts')) {
            arraysubs_reset_payment_retry_attempts($subscription_id);
        }

        // A card expiry warning already sent applies to the old card.
        delete_post_meta($subscription_id, CardExpiryNotifier::NOTIFIED_META);

        if (function_exists('arraysubs_add_subscription_note')) {
            arraysubs_add_subscription_note(
                $subscription_id,
                sprintf(
                    /* translators: 1: Mollie method, 2: last four digits */
                    __('Renewals will now be charged against a new Mollie mandate (%1$s ending %2$s).', 'arraysubs'),
                    (string) $mandate['method'],
                    '' !== (string) $described['last4'] ? (string) $described['last4'] : __('n/a', 'arraysubs')
                ),
                'private',
                0,
                [],
                'subscription'
            );
        }

        PaymentLoggingService::logPayment(
            MollieDelegate::GATEWAY_SLUG,
            $subscription_id,
            sprintf('Rebound to Mollie mandate %s after a payment-method change.', $mandate_id)
        );

        /**
         * Fires after a subscription is rebound to a new payment credential.
         *
         * @param int    $subscription_id Subscription post ID.
         * @param string $credential_id   New credential identifier.
         * @param string $gateway_slug    Canonical gateway slug.
         */
        do_action(
            'arraysubs_gateway_payment_credential_rebound',
            $subscription_id,
            $mandate_id,
            MollieDelegate::GATEWAY_SLUG
        );

        return [
            'success'    => true,
            'mandate_id' => $mandate_id,
            'message'    => __('Your payment method has been updated for future renewals.', 'arraysubs'),
        ];
    }

    /**
     * A valid mandate makes automatic renewals chargeable again.
     *
     * A failed charge (`errored`) or a revoked mandate (`needs_payment_method`)
     * turns automatic renewals off; a cancelled subscription (`inactive`)
     * stays as it is.
     *
     * @param int $subscription_id Subscription post ID.
     * @return void
     */
    private function restoreChargeableStatus(int $subscription_id): void
    {
        if (in_array((string) get_post_meta($subscription_id, '_gateway_status', true), ['errored', 'needs_payment_method'], true)) {
            GatewayMetaStore::persist($subscription_id, ['_gateway_status' => 'active']);
        }
    }
}
