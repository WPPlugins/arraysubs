<?php

/**
 * Stripe Context Recovery Trait
 *
 * Public probe/repair surface used by the billing-context recovery worker.
 *
 * The renewal path already owns the private primitives that decide whether a
 * stored credential pair is an exact reusable off-session match. Recovery must
 * reach the same verdict from outside the delegate, so this trait exposes the
 * existing checks rather than reimplementing weaker copies of them.
 *
 * Nothing here charges. The only POST it makes is a SetupIntent, which
 * prepares a payment method for future off-session use. Charging stays with
 * the renewal path so a repaired subscription is billed by exactly one
 * code path.
 *
 * @package ArraySubs\Features\AutomaticPayments\Gateways\Stripe\Traits
 */

namespace ArraySubs\Features\AutomaticPayments\Gateways\Stripe\Traits;

defined('ABSPATH') || exit;

use ArraySubs\Features\AutomaticPayments\Services\StripeAvailability;

trait StripeContextRecoveryTrait
{
    /**
     * Probe a payment method against the site's CURRENT Stripe keys.
     *
     * Mode separation is enforced by the wire, not by string inspection: a
     * live object retrieved with test keys (or the reverse) 404s, so an ID
     * belonging to the other mode can never be adopted.
     *
     * @param string $payment_method_id Stripe payment method / source / card ID.
     * @param string $customer_id       Stripe customer ID, required for card_ sources.
     * @return array|\WP_Error Normalized Stripe object, or error.
     */
    public function recoveryProbePaymentMethod(string $payment_method_id, string $customer_id = '')
    {
        $payment_method_id = sanitize_text_field($payment_method_id);
        $customer_id       = sanitize_text_field($customer_id);

        if (! preg_match('/^(?:pm|src|card)_[A-Za-z0-9_]+$/', $payment_method_id)) {
            return new \WP_Error(
                'recovery_payment_method_invalid',
                __('The stored Stripe payment method reference is not a usable ID.', 'arraysubs')
            );
        }

        if (str_starts_with($payment_method_id, 'card_') && '' === $customer_id) {
            return new \WP_Error(
                'recovery_payment_method_needs_customer',
                __('A legacy Stripe card source cannot be read without its customer.', 'arraysubs')
            );
        }

        return $this->retrieveAutomaticRenewalPaymentMethod($payment_method_id, $customer_id);
    }

    /**
     * Retrieve a Stripe customer with the current keys.
     *
     * @param string $customer_id Stripe customer ID.
     * @return array|\WP_Error
     */
    public function recoveryProbeCustomer(string $customer_id)
    {
        $customer_id = sanitize_text_field($customer_id);

        if (! preg_match('/^cus_[A-Za-z0-9_]+$/', $customer_id)) {
            return new \WP_Error(
                'recovery_customer_invalid',
                __('The resolved Stripe customer reference is not a usable ID.', 'arraysubs')
            );
        }

        $customer = $this->stripeRetrieve('customers/' . rawurlencode($customer_id));

        if (is_wp_error($customer)) {
            return $customer;
        }

        // A deleted customer still retrieves, with `deleted: true`. Charging it
        // would fail at the wire, so refuse it here instead of persisting it.
        if (! empty($customer['deleted'])) {
            return new \WP_Error(
                'recovery_customer_deleted',
                __('The resolved Stripe customer has been deleted.', 'arraysubs')
            );
        }

        return $customer;
    }

    /**
     * Run the exact binding verification the renewal path runs before charging.
     *
     * @param int   $subscription_id Subscription ID.
     * @param array $expected_meta   ['customer_id' => string, 'payment_method_id' => string].
     * @return array|\WP_Error Verified gateway meta, or error.
     */
    public function recoveryVerifyRenewalBinding(int $subscription_id, array $expected_meta)
    {
        return $this->verifyAutomaticRenewalPaymentMethod($subscription_id, $expected_meta);
    }

    /**
     * Read the customer Stripe itself recorded on an order's PaymentIntent.
     *
     * The PaymentIntent is immutable provider truth for who was charged. It is
     * the authority the bridge never consulted.
     *
     * @param \WC_Order $order Order to resolve from.
     * @return string Stripe customer ID, or '' when unresolvable.
     */
    public function recoveryCustomerFromOrderIntent(\WC_Order $order): string
    {
        $intent_id = (string) $order->get_meta('_stripe_intent_id', true);

        if ('' === $intent_id) {
            $transaction_id = (string) $order->get_transaction_id();
            if (str_starts_with($transaction_id, 'pi_')) {
                $intent_id = $transaction_id;
            }
        }

        if (! preg_match('/^pi_[A-Za-z0-9_]+$/', $intent_id)) {
            return '';
        }

        $intent = $this->stripeRetrieve('payment_intents/' . rawurlencode($intent_id));

        if (is_wp_error($intent)) {
            return '';
        }

        return $this->extractStripeObjectId($intent['customer'] ?? '');
    }

    /**
     * Read the customer recorded on an order's Checkout Session.
     *
     * @param \WC_Order $order Order to resolve from.
     * @return string Stripe customer ID, or '' when unresolvable.
     */
    public function recoveryCustomerFromCheckoutSession(\WC_Order $order): string
    {
        $session_id = '';

        foreach (['_stripe_checkout_session_id', '_stripe_session_id'] as $meta_key) {
            $candidate = (string) $order->get_meta($meta_key, true);
            if (preg_match('/^cs_[A-Za-z0-9_]+$/', $candidate)) {
                $session_id = $candidate;
                break;
            }
        }

        if ('' === $session_id) {
            return '';
        }

        $session = $this->stripeRetrieve('checkout/sessions/' . rawurlencode($session_id));

        if (is_wp_error($session)) {
            return '';
        }

        return $this->extractStripeObjectId($session['customer'] ?? '');
    }

    /**
     * Prepare an existing payment method for off-session reuse.
     *
     * Stripe warns that attaching a method without a SetupIntent (or
     * `setup_future_usage`) does not optimize it for later payments and raises
     * decline and friction rates. Recovery therefore always goes through a
     * SetupIntent rather than a bare attach.
     *
     * @param int    $subscription_id     Subscription being repaired.
     * @param string $customer_id         Verified Stripe customer.
     * @param string $payment_method_id   Payment method to prepare.
     * @param string $payment_method_type Stripe PaymentMethod type (`card`, `sepa_debit`, …).
     * @return array|\WP_Error SetupIntent, or error.
     */
    public function recoverySetupPaymentMethodOffSession(
        int $subscription_id,
        string $customer_id,
        string $payment_method_id,
        string $payment_method_type = 'card'
    ) {
        $customer_id       = sanitize_text_field($customer_id);
        $payment_method_id = sanitize_text_field($payment_method_id);

        if (
            ! preg_match('/^cus_[A-Za-z0-9_]+$/', $customer_id)
            || ! preg_match('/^pm_[A-Za-z0-9_]+$/', $payment_method_id)
        ) {
            // Legacy src_/card_ references cannot be re-set-up; they either
            // already carry a usable customer binding or need the customer.
            return new \WP_Error(
                'recovery_setup_unsupported_reference',
                __('This stored Stripe reference cannot be prepared for off-session reuse.', 'arraysubs')
            );
        }

        $payment_method_type = sanitize_key($payment_method_type) ?: 'card';

        // A bank debit needs a mandate the customer accepts in person; an
        // off-session SetupIntent cannot mint one.
        if (in_array($payment_method_type, $this->mandate_methods, true)) {
            return new \WP_Error(
                'recovery_setup_requires_mandate',
                __('A bank-debit payment method needs a new mandate from the customer before it can be reused.', 'arraysubs')
            );
        }

        $params = [
            'customer'             => $customer_id,
            'payment_method'       => $payment_method_id,
            'confirm'              => 'true',
            'usage'                => 'off_session',
            'payment_method_types' => [$payment_method_type],
            'metadata'             => [
                'subscription_id'    => $subscription_id,
                'arraysubs_recovery' => 'true',
                'site_url'           => arraysubs_get_site_identity_url(),
            ],
        ];

        return $this->recoveryPost(
            $params,
            'setup_intents',
            $this->recoveryIdempotencyKey('setup', $subscription_id, $payment_method_id)
        );
    }

    /**
     * List a customer's reusable payment methods of one type, newest first.
     *
     * @param string $customer_id         Stripe customer ID.
     * @param string $payment_method_type Stripe PaymentMethod type (`card`, `sepa_debit`, …).
     * @return array<int, array<string, mixed>>
     */
    public function recoveryListCustomerPaymentMethods(string $customer_id, string $payment_method_type = 'card'): array
    {
        $customer_id         = sanitize_text_field($customer_id);
        $payment_method_type = sanitize_key($payment_method_type) ?: 'card';

        if (! preg_match('/^cus_[A-Za-z0-9_]+$/', $customer_id)) {
            return [];
        }

        $response = $this->stripeRetrieve(
            'payment_methods?customer=' . rawurlencode($customer_id)
            . '&type=' . rawurlencode($payment_method_type) . '&limit=10'
        );

        if (is_wp_error($response) || ! is_array($response['data'] ?? null)) {
            return [];
        }

        return array_values(array_filter(
            $response['data'],
            static fn($method): bool => is_array($method) && ! empty($method['id'])
        ));
    }

    /**
     * Whether Stripe can currently be reached at all.
     *
     * @return bool
     */
    public function recoveryGatewayReachable(): bool
    {
        return StripeAvailability::isAvailable() && class_exists('\WC_Stripe_API');
    }

    /**
     * POST to Stripe with a deterministic idempotency key.
     *
     * The delegate's own key override is deliberately scoped to renewal
     * charges, so recovery installs its own filter and matches the exact
     * request body it sent. A concurrent unrelated Stripe call in the same
     * tick therefore cannot pick up this key.
     *
     * @param array  $params          Request body.
     * @param string $endpoint        Stripe endpoint.
     * @param string $idempotency_key Deterministic key.
     * @return array|\WP_Error
     */
    private function recoveryPost(array $params, string $endpoint, string $idempotency_key)
    {
        $fingerprint = $this->recoveryRequestFingerprint($params);
        $recovery    = $this;

        $key_filter = static function ($key, $request) use ($idempotency_key, $fingerprint, $recovery) {
            if ($recovery->recoveryRequestFingerprint((array) $request) === $fingerprint) {
                return $idempotency_key;
            }

            return $key;
        };

        add_filter('wc_stripe_idempotency_key', $key_filter, 99, 2);

        try {
            return $this->stripeRequest($params, $endpoint, 'POST');
        } finally {
            remove_filter('wc_stripe_idempotency_key', $key_filter, 99);
        }
    }

    /**
     * Order-independent fingerprint of a Stripe request body.
     *
     * @param array $request Request body.
     * @return string
     */
    public function recoveryRequestFingerprint(array $request): string
    {
        array_walk_recursive($request, static function (&$value): void {
            $value = (string) $value;
        });

        $this->recoveryDeepSortKeys($request);

        return hash('sha256', (string) wp_json_encode($request));
    }

    /**
     * Recursively sort array keys so key order cannot change a fingerprint.
     *
     * @param array $value Array to sort in place.
     * @return void
     */
    private function recoveryDeepSortKeys(array &$value): void
    {
        ksort($value);

        foreach ($value as &$item) {
            if (is_array($item)) {
                $this->recoveryDeepSortKeys($item);
            }
        }
    }

    /**
     * Build a stable idempotency key for a recovery operation.
     *
     * A repeated request after a lost response returns the original result
     * instead of creating a second remote object.
     *
     * @param string $operation         Operation name.
     * @param int    $subscription_id   Subscription ID.
     * @param string $payment_method_id Payment method ID.
     * @return string
     */
    private function recoveryIdempotencyKey(
        string $operation,
        int $subscription_id,
        string $payment_method_id
    ): string {
        return 'arraysubs_recovery_' . hash(
            'sha256',
            implode('|', [
                'v1',
                $operation,
                (string) $subscription_id,
                $payment_method_id,
                arraysubs_get_site_identity_key(),
            ])
        );
    }
}
