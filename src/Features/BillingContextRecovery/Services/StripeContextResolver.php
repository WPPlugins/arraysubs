<?php

/**
 * Stripe Context Resolver
 *
 * Resolves the Stripe customer a subscription should be billed against, from
 * every authority the original capture path ignored.
 *
 * StripeOrderContextBridge::capture() reads the customer from exactly one
 * place — order meta `_stripe_customer_id` — and silently drops it when empty.
 * Checkout Session and Store API orders frequently do not carry that key, so
 * subscriptions were created with a payment method and no customer, which the
 * renewal path then rejects as `missing_credentials`.
 *
 * This resolver consults the order, the official gateway's own helper, the
 * WordPress user profile, the immutable PaymentIntent, the Checkout Session,
 * and the payment method's own attachment — and refuses to guess when those
 * authorities disagree.
 *
 * @package ArraySubs\Features\BillingContextRecovery\Services
 */

namespace ArraySubs\Features\BillingContextRecovery\Services;

defined('ABSPATH') || exit;

use ArraySubs\Features\AutomaticPayments\Gateways\Stripe\StripeDelegate;
use ArraySubs\Features\AutomaticPayments\Services\PaymentMetaNormalizer;

class StripeContextResolver
{
    /**
     * Not auto-loadable: this is a static helper, not a hook consumer.
     *
     * @var bool
     */
    public static $loadable = false;

    /**
     * Resolve a Stripe customer for a subscription.
     *
     * @param int    $subscription_id   Subscription ID.
     * @param object $delegate          Stripe delegate exposing the recovery probes.
     * @param string $payment_method_id Stored payment method reference, if any.
     * @param bool   $allow_remote      Whether Stripe may be queried. The
     *                                  checkout capture path passes false so a
     *                                  purchase never waits on extra API round
     *                                  trips; the background recovery worker
     *                                  passes true because provider truth is
     *                                  exactly what it is there to consult.
     * @return array{customer_id: string, source: string, error: string}
     */
    public static function resolve(
        int $subscription_id,
        $delegate,
        string $payment_method_id = '',
        bool $allow_remote = true
    ): array {
        $candidates = [];

        foreach (self::relatedOrders($subscription_id) as $order) {
            $order_customer = self::customerFromOrderMeta($order);
            if ('' !== $order_customer) {
                $candidates[$order_customer][] = 'order_meta';
            }
        }

        // The payment method's own attachment is the strongest signal we can
        // read without guessing: Stripe itself says which customer owns it.
        if ($allow_remote && '' !== $payment_method_id && method_exists($delegate, 'recoveryProbePaymentMethod')) {
            $probe = $delegate->recoveryProbePaymentMethod($payment_method_id);

            if (! is_wp_error($probe)) {
                $attached = self::stripeId($probe['customer'] ?? '');
                if ('' !== $attached) {
                    $candidates[$attached][] = 'payment_method_attachment';
                }
            }
        }

        foreach ($allow_remote ? self::relatedOrders($subscription_id) : [] as $order) {
            if (method_exists($delegate, 'recoveryCustomerFromOrderIntent')) {
                $intent_customer = $delegate->recoveryCustomerFromOrderIntent($order);
                if ('' !== $intent_customer) {
                    $candidates[$intent_customer][] = 'payment_intent';
                }
            }

            if (method_exists($delegate, 'recoveryCustomerFromCheckoutSession')) {
                $session_customer = $delegate->recoveryCustomerFromCheckoutSession($order);
                if ('' !== $session_customer) {
                    $candidates[$session_customer][] = 'checkout_session';
                }
            }
        }

        $profile_customer = self::customerFromUserProfile($subscription_id);
        if ('' !== $profile_customer) {
            $candidates[$profile_customer][] = 'user_profile';
        }

        if ([] === $candidates) {
            return [
                'customer_id' => '',
                'source'      => '',
                'error'       => 'customer_unresolvable',
            ];
        }

        // Disagreement between authorities means we cannot prove ownership.
        // Binding the wrong customer would charge the wrong person, so this
        // fails closed and hands the subscription to a human instead.
        if (count($candidates) > 1) {
            return [
                'customer_id' => '',
                'source'      => '',
                'error'       => 'customer_ambiguous',
            ];
        }

        $customer_id = (string) array_key_first($candidates);
        $sources     = array_unique($candidates[$customer_id]);

        // Confirm the customer exists under the site's CURRENT Stripe keys.
        // A live ID retrieved with test keys 404s, so a record restored from
        // another mode or account can never be adopted here.
        if ($allow_remote && method_exists($delegate, 'recoveryProbeCustomer')) {
            $customer = $delegate->recoveryProbeCustomer($customer_id);

            if (is_wp_error($customer)) {
                return [
                    'customer_id' => '',
                    'source'      => implode(',', $sources),
                    'error'       => sanitize_key((string) $customer->get_error_code()),
                ];
            }
        }

        return [
            'customer_id' => $customer_id,
            'source'      => implode(',', $sources),
            'error'       => '',
        ];
    }

    /**
     * Orders that can testify about a subscription's Stripe context.
     *
     * @param int $subscription_id Subscription ID.
     * @return \WC_Order[]
     */
    public static function relatedOrders(int $subscription_id): array
    {
        static $cache = [];

        if (isset($cache[$subscription_id])) {
            return $cache[$subscription_id];
        }

        $order_ids = [];

        $initial_id = PaymentMetaNormalizer::findOrderForSubscription($subscription_id, 'initial');
        if ($initial_id > 0) {
            $order_ids[] = $initial_id;
        }

        $pending_id = (int) get_post_meta($subscription_id, '_pending_renewal_order_id', true);
        if ($pending_id > 0) {
            $order_ids[] = $pending_id;
        }

        $orders = [];

        foreach (array_unique($order_ids) as $order_id) {
            $order = wc_get_order($order_id);

            if (! $order instanceof \WC_Order) {
                continue;
            }

            // Only a Stripe order (card gateway or a `stripe_<type>`
            // sub-gateway) can testify about a Stripe customer.
            if (! StripeDelegate::ownsGatewayId((string) $order->get_payment_method())) {
                continue;
            }

            $orders[] = $order;
        }

        $cache[$subscription_id] = $orders;

        return $orders;
    }

    /**
     * Read the Stripe customer the official gateway associates with an order.
     *
     * @param \WC_Order $order Order.
     * @return string
     */
    private static function customerFromOrderMeta(\WC_Order $order): string
    {
        if (class_exists('\WC_Stripe_Order_Helper')) {
            try {
                $helper = \WC_Stripe_Order_Helper::get_instance();

                if (is_object($helper) && method_exists($helper, 'get_stripe_customer_id')) {
                    $resolved = self::stripeId($helper->get_stripe_customer_id($order));

                    if ('' !== $resolved) {
                        return $resolved;
                    }
                }
            } catch (\Throwable $throwable) {
                // Fall through to raw meta below.
                unset($throwable);
            }
        }

        return self::stripeId($order->get_meta('_stripe_customer_id', true));
    }

    /**
     * Read the Stripe customer stored on the WordPress user profile.
     *
     * The official gateway keys this per mode on newer versions and without a
     * mode suffix on older ones, so all three keys are consulted. Any value it
     * returns is still verified against Stripe before it is adopted.
     *
     * @param int $subscription_id Subscription ID.
     * @return string
     */
    private static function customerFromUserProfile(int $subscription_id): string
    {
        $user_id = (int) get_post_meta($subscription_id, '_customer_id', true);

        if ($user_id <= 0) {
            foreach (self::relatedOrders($subscription_id) as $order) {
                if ($order->get_customer_id() > 0) {
                    $user_id = (int) $order->get_customer_id();
                    break;
                }
            }
        }

        if ($user_id <= 0) {
            return '';
        }

        $keys = self::testMode()
            ? ['_stripe_customer_id_test', '_stripe_customer_id']
            : ['_stripe_customer_id_live', '_stripe_customer_id'];

        foreach ($keys as $key) {
            $resolved = self::stripeId(get_user_option($key, $user_id));

            if ('' !== $resolved) {
                return $resolved;
            }
        }

        return '';
    }

    /**
     * Whether the official Stripe gateway is currently in test mode.
     *
     * @return bool
     */
    private static function testMode(): bool
    {
        $settings = get_option('woocommerce_stripe_settings', []);

        if (! is_array($settings)) {
            return false;
        }

        return 'yes' === (string) ($settings['testmode'] ?? 'no');
    }

    /**
     * Normalize a Stripe customer reference to its bare ID.
     *
     * @param mixed $value Raw reference: string, object, or array.
     * @return string
     */
    private static function stripeId($value): string
    {
        if (is_object($value) && isset($value->id)) {
            $value = $value->id;
        }

        if (is_array($value) && isset($value['id'])) {
            $value = $value['id'];
        }

        if (! is_string($value)) {
            return '';
        }

        $value = sanitize_text_field($value);

        return preg_match('/^cus_[A-Za-z0-9_]+$/', $value) ? $value : '';
    }
}
