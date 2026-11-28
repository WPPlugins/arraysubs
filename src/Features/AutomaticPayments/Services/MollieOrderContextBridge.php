<?php

/**
 * Mollie Order Context Bridge
 *
 * Copies the Mollie customer and mandate behind a paid order onto the
 * ArraySubs subscription.
 *
 * The mandate ID is read back from the Mollie API rather than from order meta:
 * the host plugin only writes `_mollie_mandate_id` when WooCommerce
 * Subscriptions is installed, so on an ArraySubs-only store that meta never
 * appears and a subscription would look captured while being unchargeable.
 *
 * @package ArraySubs\Features\AutomaticPayments\Services
 */

namespace ArraySubs\Features\AutomaticPayments\Services;

defined('ABSPATH') || exit;

use ArraySubs\Supports\GatewayMetaStore;
use ArraySubs\Features\PlanSwitching\Services\PlanManager;

/**
 * Mollie order context bridge.
 */
class MollieOrderContextBridge
{
    /**
     * Enable auto-loading.
     *
     * @var bool
     */
    public static $loadable = true;

    /**
     * Canonical ArraySubs gateway slug.
     *
     * @var string
     */
    const GATEWAY_SLUG = 'mollie';

    /**
     * Order/subscription pairs already captured during this request.
     *
     * Both the linked-order hook and woocommerce_payment_complete fire for the
     * same checkout, and each capture costs up to three synchronous Mollie API
     * calls; running it twice doubles that on the customer's return request.
     *
     * @var array<string, bool>
     */
    private static array $captured = [];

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

        // Belt and braces for stores that also run WooCommerce Subscriptions:
        // this fires the moment the host plugin persists a mandate.
        add_action('mollie-payments-for-woocommerce_after_mandate_created', [$this, 'captureFromMandateCreated'], 20, 4);
    }

    /**
     * Capture when core links a paid order to a subscription.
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
     * Capture after WooCommerce marks an order paid.
     *
     * @param int $order_id Order ID.
     * @return void
     */
    public function captureFromPaidOrder(int $order_id): void
    {
        $order = wc_get_order($order_id);

        if (! $order instanceof \WC_Order || ! $this->isMollieOrder($order)) {
            return;
        }

        foreach (PaymentMetaNormalizer::findSubscriptionIdsForOrder($order_id) as $subscription_id) {
            $this->capture($order, (int) $subscription_id);
        }
    }

    /**
     * Capture directly off the host plugin's mandate-created action.
     *
     * @param mixed $payment     Mollie payment object.
     * @param mixed $order       WooCommerce order.
     * @param mixed $customer_id Mollie customer ID.
     * @param mixed $mandate_id  Mollie mandate ID.
     * @return void
     */
    public function captureFromMandateCreated($payment = null, $order = null, $customer_id = '', $mandate_id = ''): void
    {
        if (! $order instanceof \WC_Order) {
            return;
        }

        foreach (PaymentMetaNormalizer::findSubscriptionIdsForOrder($order->get_id()) as $subscription_id) {
            $this->capture($order, (int) $subscription_id);
        }
    }

    /**
     * Copy Mollie order context onto a subscription.
     *
     * @param \WC_Order $order           Order object.
     * @param int       $subscription_id Subscription ID.
     * @return array
     */
    public function capture(\WC_Order $order, int $subscription_id): array
    {
        if ($subscription_id <= 0 || ! $this->isMollieOrder($order)) {
            return [];
        }

        if (GatewayMetaStore::isDetached($subscription_id)) {
            return $this->buildBlockedCaptureResult();
        }

        // A plan change paid at checkout, or the plan-switch order of a
        // manually billed subscription, is a one-time payment. It is not the
        // subscription's renewal mandate, which stays as it is.
        if (PlanManager::isOneTimePlanChangePayment($order)) {
            return $this->buildBlockedCaptureResult();
        }

        // Never capture off a renewal order. Renewals we charge already carry
        // their context, and a renewal invoice the customer pays MANUALLY is
        // mandate-less by design — capturing it would flip a healthy
        // subscription's gateway status to errored and cut off auto-renewal.
        if ('yes' === (string) $order->get_meta('_is_renewal_order', true)) {
            return [];
        }

        $dedupe_key = $order->get_id() . ':' . $subscription_id;
        if (isset(self::$captured[$dedupe_key])) {
            return $this->buildCaptureSuccess(
                $subscription_id,
                (string) $order->get_meta('_mollie_payment_id', true),
                []
            );
        }
        self::$captured[$dedupe_key] = true;

        // The order's own mode is authoritative. A test-mode subscription must
        // keep using the test key even after the store goes live, or every
        // lookup 404s.
        $mode = (string) $order->get_meta('_mollie_payment_mode', true);
        $mode = in_array($mode, ['test', 'live'], true) ? $mode : MollieAvailability::getGlobalMode();

        $client = MollieApiClient::forMode($mode);
        if (! $client) {
            unset(self::$captured[$dedupe_key]);
            return [];
        }

        $payment_id  = (string) $order->get_meta('_mollie_payment_id', true);
        $customer_id = (string) $order->get_meta('_mollie_customer_id', true);
        $mandate_id  = (string) $order->get_meta('_mollie_mandate_id', true);
        $method      = '';
        $sequence    = '';

        if ('' !== $payment_id) {
            $payment = $client->get('payments/' . rawurlencode($payment_id));

            if (is_wp_error($payment)) {
                unset(self::$captured[$dedupe_key]);

                return $this->buildCaptureFailure(
                    __('Mollie payment details could not be retrieved.', 'arraysubs')
                );
            }

            $customer_id = (string) ($payment['customerId'] ?? $customer_id);
            $mandate_id  = (string) ($payment['mandateId'] ?? $mandate_id);
            $method      = (string) ($payment['method'] ?? '');
            $sequence    = (string) ($payment['sequenceType'] ?? '');
        }

        if ('' === $customer_id) {
            $customer_id = $this->customerIdFromUser($order);
        }

        $card = ['brand' => '', 'last4' => '', 'expiry_month' => '', 'expiry_year' => ''];

        // Only ever adopt the mandate this payment itself established. Asking
        // the resolver with an empty mandate ID would return the customer's
        // first valid mandate of ANY method — possibly a card vaulted for an
        // unrelated purchase, which the customer never authorised for this
        // subscription.
        if ('' !== $customer_id && '' !== $mandate_id) {
            $resolved = MollieMandateResolver::resolve($client, $customer_id, $mandate_id, $method);

            if ('error' === $resolved['status']) {
                unset(self::$captured[$dedupe_key]);

                return $this->buildCaptureFailure(
                    __('Mollie mandate details could not be retrieved.', 'arraysubs')
                );
            }

            if ('valid' === $resolved['status'] && $resolved['mandate_id'] === $mandate_id) {
                $method = $resolved['method'] ?: $method;
                $card   = MollieMandateResolver::describe($resolved['details'], $method);
            } elseif ('valid' !== $resolved['status']) {
                // The mandate this payment minted is gone or not yet valid.
                $mandate_id = '';
            }
        }

        $meta = [
            '_payment_gateway'             => self::GATEWAY_SLUG,
            '_payment_method_title'        => $order->get_payment_method_title() ?: __('Mollie', 'arraysubs'),
            '_gateway_customer_id'         => $customer_id,
            // Mollie exposes no payment-method object, so the mandate is the
            // chargeable credential and doubles as the payment method ID that
            // the renewal pipeline requires to be non-empty.
            '_gateway_payment_method_id'   => $mandate_id,
            '_gateway_mandate_id'          => $mandate_id,
            '_payment_method_type'         => $method,
            '_payment_method_brand'        => $card['brand'],
            '_payment_method_last4'        => $card['last4'],
            '_payment_method_expiry_month' => $card['expiry_month'],
            '_payment_method_expiry_year'  => $card['expiry_year'],
            '_gateway_environment'         => $mode,
            '_gateway_host_plugin'         => self::GATEWAY_SLUG,
            '_gateway_status'              => ('' !== $mandate_id && '' !== $customer_id) ? 'active' : 'errored',
        ];

        if ('' !== $payment_id) {
            $meta['_last_gateway_transaction_id'] = $payment_id;
        }

        $persisted = GatewayMetaStore::persist(
            $subscription_id,
            array_filter($meta, static fn($value): bool => '' !== (string) $value)
        );

        if (is_wp_error($persisted)) {
            unset(self::$captured[$dedupe_key]);

            if (GatewayMetaStore::isDetachedError($persisted)) {
                return $this->buildBlockedCaptureResult();
            }

            PaymentLoggingService::logPayment(
                self::GATEWAY_SLUG,
                $subscription_id,
                sprintf(
                    'Could not persist Mollie gateway context (%s).',
                    sanitize_key($persisted->get_error_code())
                ),
                'error'
            );

            return $this->buildCaptureFailure(
                __('Mollie payment context could not be saved.', 'arraysubs')
            );
        }

        if ('' === $mandate_id || '' === $customer_id) {
            // Surface this now rather than at the first renewal.
            $reason = 'oneoff' === $sequence
                ? __('The Mollie payment for this subscription was taken as a one-off, so no mandate was created and renewals cannot be charged automatically.', 'arraysubs')
                : __('Mollie did not return a reusable mandate for this subscription, so renewals cannot be charged automatically.', 'arraysubs');

            PaymentLoggingService::logPayment(self::GATEWAY_SLUG, $subscription_id, $reason, 'error');

            do_action('arraysubs_gateway_payment_method_required', $subscription_id, self::GATEWAY_SLUG);
        }

        return $this->buildCaptureSuccess($subscription_id, $payment_id, $meta);
    }

    /**
     * Build a standardized successful context-capture response.
     *
     * @param int    $subscription_id Subscription ID.
     * @param string $payment_id      Mollie payment ID.
     * @param array  $raw             Captured gateway metadata.
     * @return array
     */
    private function buildCaptureSuccess(int $subscription_id, string $payment_id, array $raw): array
    {
        return [
            'success'                  => true,
            'gateway_slug'             => self::GATEWAY_SLUG,
            'remote_customer_id'       => (string) get_post_meta($subscription_id, '_gateway_customer_id', true),
            'remote_payment_method_id' => (string) get_post_meta($subscription_id, '_gateway_payment_method_id', true),
            'remote_transaction_id'    => $payment_id,
            'brand'                    => (string) get_post_meta($subscription_id, '_payment_method_brand', true),
            'last4'                    => (string) get_post_meta($subscription_id, '_payment_method_last4', true),
            'payment_method_type'      => (string) get_post_meta($subscription_id, '_payment_method_type', true),
            'message'                  => __('Mollie payment context captured.', 'arraysubs'),
            'raw'                      => $raw,
        ];
    }

    /**
     * Build a standardized failed context-capture response.
     *
     * @param string $message Failure message.
     * @return array
     */
    private function buildCaptureFailure(string $message): array
    {
        return [
            'success'                  => false,
            'gateway_slug'             => self::GATEWAY_SLUG,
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
     * Build a successful no-op for a capture blocked by lifecycle policy.
     *
     * @return array
     */
    private function buildBlockedCaptureResult(): array
    {
        return [
            'success'                  => true,
            'skipped'                  => true,
            'gateway_slug'             => self::GATEWAY_SLUG,
            'remote_customer_id'       => '',
            'remote_payment_method_id' => '',
            'remote_transaction_id'    => '',
            'brand'                    => '',
            'last4'                    => '',
            'payment_method_type'      => '',
            'message'                  => __('Mollie context capture was skipped because the subscription is detached or the order is a one-time plan-change payment.', 'arraysubs'),
            'raw'                      => [],
        ];
    }

    /**
     * Whether an order was paid through a Mollie gateway.
     *
     * @param \WC_Order $order Order.
     * @return bool
     */
    private function isMollieOrder(\WC_Order $order): bool
    {
        return 0 === strpos((string) $order->get_payment_method(), MollieAvailability::GATEWAY_ID_PREFIX);
    }

    /**
     * Read the Mollie customer ID the host plugin stores against the WP user.
     *
     * @param \WC_Order $order Order.
     * @return string
     */
    private function customerIdFromUser(\WC_Order $order): string
    {
        $user_id = (int) $order->get_customer_id();

        if ($user_id <= 0) {
            return '';
        }

        return (string) get_user_meta($user_id, 'mollie_customer_id', true);
    }
}
