<?php

/**
 * Stripe Order Context Bridge
 *
 * Copies official WooCommerce Stripe order metadata onto ArraySubs
 * subscriptions for renewals, reporting, and customer portal display.
 *
 * @package ArraySubs\Features\AutomaticPayments\Services
 */

namespace ArraySubs\Features\AutomaticPayments\Services;

defined('ABSPATH') || exit;

use ArraySubs\Supports\GatewayMetaStore;
use ArraySubs\Features\AutomaticPayments\Gateways\Stripe\StripeDelegate;
use ArraySubs\Features\BillingContextRecovery\Services\StripeContextResolver;
use ArraySubs\Features\PlanSwitching\Services\PlanManager;

/**
 * Stripe order context bridge.
 */
class StripeOrderContextBridge
{
    /**
     * Enable auto-loading.
     *
     * @var bool
     */
    public static $loadable = true;

    /**
     * Constructor.
     *
     * @param bool $register_hooks Whether hooks should be registered.
     */
    public function __construct(bool $register_hooks = true)
    {
        if (! $register_hooks) {
            return;
        }

        add_action('arraysubs_gateway_context_captured', [$this, 'captureFromLinkedOrder'], 20, 3);
        add_action('woocommerce_payment_complete', [$this, 'captureFromPaidOrder'], 20, 1);
    }

    /**
     * Capture context when core links a paid order to a subscription.
     *
     * @param int   $subscription_id Subscription ID.
     * @param int   $order_id        Order ID.
     * @param array $context         Context.
     * @return void
     */
    public function captureFromLinkedOrder(int $subscription_id, int $order_id, array $context = []): void
    {
        $order = wc_get_order($order_id);
        if ($order instanceof \WC_Order) {
            $this->capture($order, $subscription_id);
        }
    }

    /**
     * Capture context after WooCommerce marks an order paid.
     *
     * @param int $order_id Order ID.
     * @return void
     */
    public function captureFromPaidOrder(int $order_id): void
    {
        $order = wc_get_order($order_id);
        if (! $order instanceof \WC_Order || ! StripeDelegate::ownsGatewayId((string) $order->get_payment_method())) {
            return;
        }

        foreach (PaymentMetaNormalizer::findSubscriptionIdsForOrder($order_id) as $subscription_id) {
            $this->capture($order, (int) $subscription_id);
        }
    }

    /**
     * Capture official Stripe order metadata.
     *
     * @param \WC_Order $order           Order object.
     * @param int       $subscription_id Subscription ID.
     * @return array
     */
    public function capture(\WC_Order $order, int $subscription_id): array
    {
        // The official plugin stamps non-card methods as their own gateway
        // (`stripe_sepa_debit`, …); all of them carry Stripe context.
        if (! StripeDelegate::ownsGatewayId((string) $order->get_payment_method())) {
            return [];
        }

        if (GatewayMetaStore::isDetached($subscription_id)) {
            return $this->buildDetachedCaptureResult();
        }

        // A plan change paid at checkout, or the plan-switch order of a
        // manually billed subscription, is a one-time charge. The card that
        // paid it is not the subscription's renewal method, which stays as it is.
        if (PlanManager::isOneTimePlanChangePayment($order)) {
            return $this->buildDetachedCaptureResult();
        }

        // A manual renewal invoice is a one-time payment: the Stripe payment
        // that settles it is not permission to turn automatic billing back on.
        // An automatic Stripe renewal may hand over its card, but only a card
        // saved for off-session use (checked below once it is retrieved).
        $is_renewal = 'yes' === (string) $order->get_meta('_is_renewal_order', true);
        if (
            $is_renewal
            && (
                ! StripeRecurringPaymentPolicy::isAutomaticRenewalOrder($order)
                || ! in_array(
                    $subscription_id,
                    PaymentMetaNormalizer::findSubscriptionIdsForOrder($order->get_id()),
                    true
                )
            )
        ) {
            return $this->buildDetachedCaptureResult();
        }

        if (! in_array($subscription_id, PaymentMetaNormalizer::findSubscriptionIdsForOrder($order->get_id()), true)) {
            return [];
        }

        // Order meta is only the FIRST authority for the customer. Checkout
        // Session and Store API orders routinely omit `_stripe_customer_id`,
        // and capturing a payment method without its customer produces a
        // subscription that renews with `missing_credentials`. Fall back to
        // the official gateway helper, the PaymentIntent, the Checkout
        // Session, and the WordPress user profile before giving up.
        $customer_id = (string) $order->get_meta('_stripe_customer_id', true);
        $pm_id       = (string) $order->get_meta('_stripe_source_id', true);

        if ('' === $customer_id) {
            $delegate = GatewayResolver::resolveBySlug('stripe');

            if (is_object($delegate)) {
                $resolved = StripeContextResolver::resolve($subscription_id, $delegate, $pm_id, false);
                $customer_id = (string) $resolved['customer_id'];
            }
        }
        $type        = (string) $order->get_meta('_stripe_upe_payment_type', true);
        $brand       = (string) $order->get_meta('_stripe_card_brand', true);
        $intent_id   = (string) $order->get_meta('_stripe_intent_id', true);
        $charge_id   = (string) $order->get_meta('_stripe_charge_id', true);

        // A card charge is `ch_`; a bank debit (SEPA, ACH, …) is `py_`.
        if ('' === $charge_id && 1 === preg_match('/^(?:ch|py)_[A-Za-z0-9_\-]+$/D', (string) $order->get_transaction_id())) {
            $charge_id = (string) $order->get_transaction_id();
        }

        $pm_details = [];
        if ('' !== $pm_id) {
            $pm_details = $this->getPaymentMethodDetails($pm_id);
            // Stripe's own type wins over the checkout method stamped on the
            // order: an iDEAL, Bancontact or Sofort checkout saves a generated
            // `sepa_debit` PaymentMethod, and that is what renewals charge.
            $type  = (string) ($pm_details['type'] ?? '') ?: self::renewalTypeForCheckoutType($type);
            $brand = $brand ?: (string) ($pm_details['brand'] ?? '');
        }

        $current_pm_id = (string) get_post_meta($subscription_id, '_gateway_payment_method_id', true);

        // A late or redelivered success event for an older payment must not put
        // back a card the customer has replaced since.
        if (
            '' !== $pm_id
            && '' !== $current_pm_id
            && $pm_id !== $current_pm_id
            && $this->bindingIsNewerThanPayment($subscription_id, $order)
        ) {
            return $this->buildDetachedCaptureResult();
        }

        // A renewal paid with the card ArraySubs charged it with (the attempt
        // snapshot) carries no new choice. The subscription has moved to
        // another card since, maybe while that charge was running; keep it.
        $attempt_pm_id = $is_renewal ? (string) $order->get_meta('_gateway_payment_method_id', true) : '';
        if (
            '' !== $pm_id
            && '' !== $current_pm_id
            && $pm_id !== $current_pm_id
            && '' !== $attempt_pm_id
            && hash_equals($attempt_pm_id, $pm_id)
        ) {
            return $this->buildDetachedCaptureResult();
        }

        // A renewal paid with a one-time card (not attached to the customer, or
        // of a type Stripe cannot charge off-session) settles this order only.
        // Binding it would make every later renewal fail closed.
        if ($is_renewal && '' === $pm_id) {
            return $this->buildDetachedCaptureResult();
        }

        // Without Stripe's answer the card can be neither trusted nor refused;
        // the failure lets the metadata repair try the capture again.
        if ($is_renewal && $pm_id !== $current_pm_id && [] === $pm_details) {
            return $this->buildCaptureFailure(
                __('Stripe could not confirm the payment method used for this renewal.', 'arraysubs')
            );
        }

        if (
            $is_renewal
            && $pm_id !== $current_pm_id
            && ! $this->isReusableForCustomer($pm_details, $customer_id)
        ) {
            PaymentLoggingService::logPaymentOnce(
                'stripe',
                $subscription_id,
                sprintf(
                    'Renewal order #%d was paid with a Stripe payment method that is not saved for future payments, so automatic renewals keep using the payment method on file.',
                    $order->get_id()
                ),
                sprintf('renewal_one_time_payment_method|order:%d|method:%s', $order->get_id(), $pm_id),
                'warning'
            );

            return $this->buildDetachedCaptureResult();
        }

        // Stripe's answer decides whether the checkout method can bill
        // renewals at all. One not attached to this customer, or of a type
        // Stripe cannot charge off-session (Klarna, a redirect method that
        // saved no SEPA mandate, …), must not become an automatic binding:
        // the subscription stays errored and invoiced until the customer
        // saves a reusable method. Without Stripe's answer the method is
        // neither trusted nor refused, as before.
        $pm_type        = sanitize_key((string) ($pm_details['type'] ?? ''));
        $pm_customer_id = (string) ($pm_details['customer'] ?? '');

        // Stripe's own attachment is the customer when nothing local names
        // one (Checkout Session and Store API orders routinely omit it).
        if (
            '' === $customer_id
            && '' !== $pm_id
            && [] !== $pm_details
            && str_starts_with($pm_customer_id, 'cus_')
            && StripeRecurringPaymentPolicy::isReusablePaymentType($pm_type)
        ) {
            $customer_id = $pm_customer_id;
        }

        // Only what Stripe said can refuse the method: a type it cannot
        // charge off-session, or a method attached to another customer. An
        // unresolved local customer is not a refusal (that stays the "half a
        // binding" errored shape below), and no answer is neither trust nor
        // refusal, as before.
        $stripe_refused = '' !== $pm_id
            && [] !== $pm_details
            && (
                ! StripeRecurringPaymentPolicy::isReusablePaymentType($pm_type)
                || ('' !== $customer_id && ! $this->isReusableForCustomer($pm_details, $customer_id))
            );

        if ($stripe_refused) {
            PaymentLoggingService::logPaymentOnce(
                'stripe',
                $subscription_id,
                sprintf(
                    'Order #%d was paid with a Stripe payment method that cannot be charged off-session, so renewals stay manual until the customer saves a reusable payment method.',
                    $order->get_id()
                ),
                sprintf('checkout_one_time_payment_method|order:%d|method:%s', $order->get_id(), $pm_id),
                'warning'
            );

            // A one-time payment on a linked order never replaces a binding
            // the subscription already has.
            if ('' !== $current_pm_id) {
                return $this->buildDetachedCaptureResult();
            }

            $pm_id = '';
        }

        $meta = [
            '_payment_gateway'             => 'stripe',
            '_payment_method'              => 'stripe',
            '_payment_method_title'        => 'Stripe',
            '_gateway_status'              => ('' !== $pm_id && '' !== $customer_id) ? 'active' : 'errored',
            '_gateway_customer_id'         => $customer_id,
            '_gateway_payment_method_id'   => $pm_id,
            '_payment_method_type'         => $type ?: 'card',
            '_payment_method_brand'        => $brand,
            '_payment_method_last4'        => (string) ($pm_details['last4'] ?? ''),
            '_payment_method_expiry_month' => (string) ($pm_details['exp_month'] ?? ''),
            '_payment_method_expiry_year'  => (string) ($pm_details['exp_year'] ?? ''),
            '_payment_method_wallet'       => (string) ($pm_details['wallet'] ?? ''),
        ];

        if ('' !== $charge_id) {
            $meta['_last_gateway_transaction_id'] = $charge_id;
        } elseif ('' !== $intent_id) {
            $meta['_last_gateway_transaction_id'] = $intent_id;
        }

        $is_rebind = '' !== $pm_id && '' !== $current_pm_id && $pm_id !== $current_pm_id;

        if ('' !== $pm_id && $pm_id !== $current_pm_id) {
            $meta['_payment_method_updated_at'] = current_time('mysql', true);
        }

        $set = array_filter($meta, static fn($value): bool => '' !== (string) $value);

        if ($is_rebind) {
            // Details the new card does not have must not survive from the old
            // one, and the swap happens only from the card this decision was
            // made on, so a binding that landed meanwhile wins.
            $delete = array_keys(array_diff_key(
                array_intersect_key($meta, array_flip([
                    '_payment_method_brand',
                    '_payment_method_last4',
                    '_payment_method_expiry_month',
                    '_payment_method_expiry_year',
                    '_payment_method_wallet',
                ])),
                $set
            ));
            // A mandate belongs to one PaymentMethod. Forwarding the old
            // one with the new method makes Stripe reject every renewal; the
            // new order's own mandate is cached again below.
            $delete[]  = '_gateway_mandate_id';
            $expected  = GatewayMetaStore::captureContext($subscription_id);
            $persisted = is_wp_error($expected)
                ? $expected
                : (
                    (string) ($expected['_gateway_payment_method_id']['value'] ?? '') === $current_pm_id
                        ? GatewayMetaStore::compareAndMutate($subscription_id, $expected, $set, $delete)
                        : new \WP_Error('arraysubs_gateway_meta_context_changed', __('The Stripe binding changed before the update.', 'arraysubs'))
                );
        } else {
            $persisted = GatewayMetaStore::persist($subscription_id, $set);
        }

        if (is_wp_error($persisted)) {
            if (GatewayMetaStore::isDetachedError($persisted)) {
                return $this->buildDetachedCaptureResult();
            }

            $this->logPersistenceError($subscription_id, $persisted);

            return $this->buildCaptureFailure($persisted->get_error_message());
        }

        // A subscription switching to Stripe from Mollie can carry a Mollie
        // mandate ID (mdt_…) in the shared registry key; Stripe would replay
        // it as a Stripe mandate and every renewal would be rejected.
        $stale_mandate = (string) get_post_meta($subscription_id, '_gateway_mandate_id', true);
        if (0 === strpos($stale_mandate, 'mdt_')) {
            $deleted = GatewayMetaStore::delete($subscription_id, ['_gateway_mandate_id']);
            if (is_wp_error($deleted)) {
                if (GatewayMetaStore::isDetachedError($deleted)) {
                    return $this->buildDetachedCaptureResult();
                }

                $this->logPersistenceError($subscription_id, $deleted);

                return $this->buildCaptureFailure($deleted->get_error_message());
            }
        }

        $mandate = MandateRegistry::cacheFromOrder($order, $subscription_id);
        if (is_wp_error($mandate)) {
            $this->logPersistenceError($subscription_id, $mandate);

            return $this->buildCaptureFailure($mandate->get_error_message());
        }

        if ('' === $pm_id && ! $stripe_refused) {
            PaymentLoggingService::logPayment(
                'stripe',
                $subscription_id,
                'Stripe checkout completed but no reusable payment method was saved. Auto-renewal requires the customer to update the payment method.',
                'error'
            );
        } elseif ('' !== $pm_id && '' === $customer_id) {
            // Half a binding is not a working one. Logging only the missing
            // payment method is what allowed these subscriptions to look
            // healthy until their first renewal.
            PaymentLoggingService::logPayment(
                'stripe',
                $subscription_id,
                'Stripe checkout saved a payment method but no customer could be resolved. Automatic renewals cannot run until the billing context is completed.',
                'error'
            );
        }

        return [
            'success'                  => true,
            'gateway_slug'             => 'stripe',
            'remote_customer_id'       => $customer_id,
            'remote_payment_method_id' => $pm_id,
            'remote_transaction_id'    => $charge_id ?: $intent_id,
            'brand'                    => $brand,
            'last4'                    => (string) ($pm_details['last4'] ?? ''),
            'payment_method_type'      => $type ?: 'card',
            'message'                  => __('Stripe payment context captured.', 'arraysubs'),
            'raw'                      => $meta,
        ];
    }

    /**
     * Record a non-monetary context persistence failure for later repair.
     *
     * @param int       $subscription_id Subscription ID.
     * @param \WP_Error $error           Persistence error.
     * @return void
     */
    private function logPersistenceError(int $subscription_id, \WP_Error $error): void
    {
        PaymentLoggingService::logPayment(
            'stripe',
            $subscription_id,
            sprintf(
                'Could not persist Stripe gateway context (%s).',
                sanitize_key($error->get_error_code())
            ),
            'error'
        );
    }

    /**
     * Build a standardized context-capture failure.
     *
     * @param string $message Failure message.
     * @return array
     */
    private function buildCaptureFailure(string $message): array
    {
        return [
            'success'                  => false,
            'gateway_slug'             => 'stripe',
            'remote_customer_id'       => '',
            'remote_payment_method_id' => '',
            'remote_transaction_id'    => '',
            'brand'                    => '',
            'last4'                    => '',
            'payment_method_type'      => '',
            'message'                  => $message,
            'raw'                      => [],
        ];
    }

    /**
     * Build a non-retryable result for an intentionally blocked capture.
     *
     * @return array
     */
    private function buildDetachedCaptureResult(): array
    {
        return [
            'success'                  => true,
            'skipped'                  => true,
            'gateway_slug'             => 'stripe',
            'remote_customer_id'       => '',
            'remote_payment_method_id' => '',
            'remote_transaction_id'    => '',
            'brand'                    => '',
            'last4'                    => '',
            'payment_method_type'      => '',
            'message'                  => __('Stripe context capture was skipped because the subscription is detached, or the order is a manual renewal or a one-time plan-change payment.', 'arraysubs'),
            'raw'                      => [],
        ];
    }

    /**
     * Retrieve normalized payment method details.
     *
     * @param string $pm_id Payment method ID.
     * @return array
     */
    private function getPaymentMethodDetails(string $pm_id): array
    {
        if (! StripeAvailability::isAvailable() || ! class_exists('\WC_Stripe_API')) {
            return [];
        }

        try {
            $pm = \WC_Stripe_API::retrieve('payment_methods/' . rawurlencode($pm_id));
        } catch (\Throwable $throwable) {
            return [];
        }

        $pm   = $this->objectToArray($pm);
        if (! empty($pm['error']) || $pm_id !== (string) ($pm['id'] ?? '')) {
            return [];
        }

        $type     = (string) ($pm['type'] ?? 'card');
        $card     = is_array($pm[$type] ?? null) ? $pm[$type] : ($pm['card'] ?? []);
        $customer = $pm['customer'] ?? '';

        return [
            'type'      => $type,
            'brand'     => (string) ($card['brand'] ?? ''),
            'last4'     => (string) ($card['last4'] ?? ''),
            'exp_month' => (string) ($card['exp_month'] ?? ''),
            'exp_year'  => (string) ($card['exp_year'] ?? ''),
            'wallet'    => (string) ($card['wallet']['type'] ?? ('link' === $type ? 'link' : '')),
            'customer'  => is_array($customer) ? (string) ($customer['id'] ?? '') : (string) $customer,
        ];
    }

    /**
     * The PaymentMethod type a checkout method saves for renewals, when
     * Stripe could not be asked.
     *
     * @param string $checkout_type `_stripe_upe_payment_type` stamped on the order.
     * @return string
     */
    private static function renewalTypeForCheckoutType(string $checkout_type): string
    {
        $checkout_type = sanitize_key($checkout_type);

        // These redirect methods save a generated SEPA Direct Debit
        // PaymentMethod for future payments.
        return in_array($checkout_type, ['ideal', 'bancontact', 'sofort'], true)
            ? 'sepa_debit'
            : $checkout_type;
    }

    /**
     * Whether the subscription's card was set after this order was paid.
     *
     * @param int       $subscription_id Subscription ID.
     * @param \WC_Order $order           Paid order being captured.
     * @return bool
     */
    private function bindingIsNewerThanPayment(int $subscription_id, \WC_Order $order): bool
    {
        // strtotime(' UTC') is "now", so an unstamped binding must be ruled out
        // first or it would look newer than every payment.
        $updated_raw = (string) get_post_meta($subscription_id, '_payment_method_updated_at', true);
        $updated_at  = '' !== $updated_raw ? strtotime($updated_raw . ' UTC') : false;
        $paid_at     = $order->get_date_paid() ?: $order->get_date_created();

        return false !== $updated_at
            && $paid_at instanceof \WC_DateTime
            && $updated_at > $paid_at->getTimestamp();
    }

    /**
     * Whether a retrieved PaymentMethod can be charged off-session for a customer.
     *
     * @param array  $pm_details  Details from getPaymentMethodDetails().
     * @param string $customer_id Stripe customer the renewal is billed to.
     * @return bool
     */
    private function isReusableForCustomer(array $pm_details, string $customer_id): bool
    {
        $type = sanitize_key((string) ($pm_details['type'] ?? ''));

        return '' !== $customer_id
            && '' !== $type
            && hash_equals($customer_id, (string) ($pm_details['customer'] ?? ''))
            && StripeRecurringPaymentPolicy::isReusablePaymentType($type);
    }

    /**
     * Convert API response objects recursively to arrays.
     *
     * @param mixed $value Value.
     * @return array
     */
    private function objectToArray($value): array
    {
        if (is_array($value)) {
            return array_map([$this, 'objectToArrayValue'], $value);
        }

        if (is_object($value)) {
            return $this->objectToArray(get_object_vars($value));
        }

        return [];
    }

    /**
     * Convert nested values.
     *
     * @param mixed $value Value.
     * @return mixed
     */
    private function objectToArrayValue($value)
    {
        if (is_array($value) || is_object($value)) {
            return $this->objectToArray($value);
        }

        return $value;
    }
}
