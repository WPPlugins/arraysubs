<?php

/**
 * Pending Renewal Action Cancellation
 *
 * Coordinates gateway-owned customer-action retirement before an immediate
 * subscription cancellation commits locally, or before an administrator's
 * manual or skipped payment retires the renewal invoice it replaces.
 *
 * @package ArraySubs\Features\AutomaticPayments\Services
 */

namespace ArraySubs\Features\AutomaticPayments\Services;

defined('ABSPATH') || exit;

use ArraySubs\Features\AutomaticPayments\Gateways\Stripe\StripeDelegate;
use ArraySubs\Features\Subscriptions\Services\PendingRenewalOrderCancellation;
use ArraySubs\Supports\ActionScheduler;

/**
 * Fail-closed lifecycle boundary for pending automatic-payment actions.
 */
final class PendingRenewalActionCancellation
{
    /**
     * Stateless helper; do not instantiate through the feature loader.
     *
     * @var bool
     */
    public static $loadable = false;

    /**
     * Purposes, shared with the invoice step that runs after this one.
     */
    public const PURPOSE_IMMEDIATE_CANCELLATION = PendingRenewalOrderCancellation::PURPOSE_IMMEDIATE_CANCELLATION;

    public const PURPOSE_MANUAL_PAYMENT = PendingRenewalOrderCancellation::PURPOSE_MANUAL_PAYMENT;

    public const PURPOSE_SKIPPED_PAYMENT = PendingRenewalOrderCancellation::PURPOSE_SKIPPED_PAYMENT;

    private const ERROR_META = '_arraysubs_immediate_cancellation_payment_error';

    private const ERROR_HASH_META = '_arraysubs_immediate_cancellation_payment_error_hash';

    /**
     * Retire a pending customer action before immediate cancellation, or
     * before an administrator's payment or skip replaces the invoice.
     *
     * Only immediate cancellation records a refusal on the subscription; the
     * other purposes return it for the caller to report.
     *
     * @param int    $subscription_id Subscription post ID.
     * @param string $purpose         One of the PURPOSE_* constants.
     * @return true|\WP_Error
     */
    public static function prepare(int $subscription_id, string $purpose = self::PURPOSE_IMMEDIATE_CANCELLATION)
    {
        $subscription_id = absint($subscription_id);
        $cancellation = self::PURPOSE_IMMEDIATE_CANCELLATION === $purpose;
        if (!in_array($purpose, [self::PURPOSE_IMMEDIATE_CANCELLATION, self::PURPOSE_MANUAL_PAYMENT, self::PURPOSE_SKIPPED_PAYMENT], true)) {
            return new \WP_Error(
                'arraysubs_pending_action_purpose_invalid',
                __('The renewal payment request cannot be closed for this request.', 'arraysubs'),
                ['retryable' => false, 'reconciliation_required' => false, 'order_id' => 0]
            );
        }

        if (
            $subscription_id <= 0
            || !ActionScheduler::ownsLock(
                ActionScheduler::HOOK_SUBSCRIPTION_MUTATION,
                [$subscription_id]
            )
        ) {
            return self::recordFailure(
                $subscription_id,
                new \WP_Error(
                    'arraysubs_pending_action_lifecycle_lock_missing',
                    $cancellation
                        ? __('Immediate cancellation could not safely lock the subscription payment state.', 'arraysubs')
                        : __('The subscription could not be locked to close its open Stripe payment request.', 'arraysubs')
                ),
                $purpose
            );
        }

        if (!self::hasStripeActionContext($subscription_id)) {
            if ($cancellation) {
                self::clearCurrentFailure($subscription_id);
            }
            return true;
        }

        $unverified = $cancellation
            ? __('The pending Stripe renewal payment could not be verified. No subscription status was changed.', 'arraysubs')
            : __('The open Stripe payment request for this renewal could not be checked. Try again shortly.', 'arraysubs');

        $gateway = self::resolveStripeGateway();
        if (
            !is_object($gateway)
            || !method_exists($gateway, 'cancelPendingRenewalActionForImmediateCancellation')
        ) {
            return self::recordFailure(
                $subscription_id,
                new \WP_Error('arraysubs_pending_action_gateway_unavailable', $unverified),
                $purpose
            );
        }

        try {
            $result = $gateway->cancelPendingRenewalActionForImmediateCancellation($subscription_id, $purpose);
        } catch (\Throwable $throwable) {
            $result = new \WP_Error('arraysubs_pending_action_gateway_exception', $unverified);
        }

        if (true !== $result) {
            if (!is_wp_error($result)) {
                $result = new \WP_Error(
                    'arraysubs_pending_action_gateway_response_invalid',
                    $cancellation
                        ? __('The pending Stripe renewal payment returned an invalid cancellation result.', 'arraysubs')
                        : $unverified
                );
            } elseif (!$cancellation) {
                $result = self::replacementError($result);
            }

            return self::recordFailure($subscription_id, $result, $purpose);
        }

        if ($cancellation) {
            self::clearCurrentFailure($subscription_id);
        }
        return true;
    }

    /**
     * Reword a delegate refusal, written for cancellation, for an
     * administrator's payment or skip. The code and data stay as they were.
     */
    private static function replacementError(\WP_Error $error): \WP_Error
    {
        $data = $error->get_error_data();
        $data = is_array($data) ? $data : [];

        return new \WP_Error(
            $error->get_error_code(),
            !empty($data['reconciliation_required'])
                ? __('Stripe reports that the payment for this renewal may already be taken or still processing, or it cannot be matched to one invoice. Check the renewal invoice in WooCommerce and Stripe first.', 'arraysubs')
                : __('The open Stripe payment request for this renewal could not be closed safely right now. Try again shortly.', 'arraysubs'),
            $data
        );
    }

    /**
     * Whether local state says a Stripe renewal action may still be usable.
     */
    private static function hasStripeActionContext(int $subscription_id): bool
    {
        wp_cache_delete($subscription_id, 'post_meta');

        $subscription_gateway = sanitize_key((string) (
            get_post_meta($subscription_id, '_payment_gateway', true)
            ?: get_post_meta($subscription_id, '_payment_method', true)
        ));
        // A subscription or order stamped with a `stripe_<type>` sub-gateway
        // is a Stripe one for every decision below.
        if (StripeDelegate::ownsGatewayId($subscription_gateway)) {
            $subscription_gateway = 'stripe';
        }
        $subscription_action = (string) get_post_meta(
            $subscription_id,
            '_arraysubs_payment_action_intent_id',
            true
        );
        $subscription_url = (string) get_post_meta(
            $subscription_id,
            '_arraysubs_payment_action_url',
            true
        );
        $order_id = absint(get_post_meta($subscription_id, '_pending_renewal_order_id', true));

        // Every Stripe cancellation goes through the delegate's bounded local
        // action-order lookup. Current subscription/order pointers are not
        // sufficient proof of absence: an interrupted pointer handoff could
        // otherwise leave an older usable authentication link undiscovered.
        if (
            'stripe' === $subscription_gateway
            || '' !== $subscription_action
            || '' !== $subscription_url
        ) {
            return true;
        }

        if ($order_id <= 0) {
            return false;
        }

        $order = wc_get_order($order_id);
        if (!$order instanceof \WC_Order) {
            // A Stripe subscription with an unreadable pending order must be
            // decided by the delegate and fail closed, not guessed absent.
            return 'stripe' === $subscription_gateway;
        }

        try {
            $order->get_data_store()->read($order);
            $order->read_meta_data(true);
        } catch (\Throwable $throwable) {
            return 'stripe' === $subscription_gateway;
        }

        $order_gateway = sanitize_key((string) $order->get_payment_method());
        if (! StripeDelegate::ownsGatewayId($order_gateway) && 'stripe' !== $subscription_gateway) {
            return false;
        }

        return '' !== (string) $order->get_meta('_arraysubs_payment_action_intent_id', true)
            || '' !== (string) $order->get_meta('_arraysubs_payment_action_url', true)
            || '' !== (string) $order->get_meta('_arraysubs_stripe_retiring_authentication_intent_id', true)
            || '' !== (string) $order->get_meta('_stripe_intent_id', true);
    }

    /**
     * Resolve the live core delegate, with a hook-free core instance as the
     * core-first/older-Pro rolling-update fallback.
     *
     * @return object|null
     */
    private static function resolveStripeGateway(): ?object
    {
        $resolver_classes = [
            GatewayResolver::class,
            'ArraySubsPro\\Features\\AutomaticPayments\\Services\\GatewayResolver',
        ];

        foreach (array_unique($resolver_classes) as $resolver_class) {
            if (!class_exists($resolver_class) || !is_callable([$resolver_class, 'resolveBySlug'])) {
                continue;
            }

            try {
                $gateway = $resolver_class::resolveBySlug('stripe');
            } catch (\Throwable $throwable) {
                continue;
            }

            if (
                is_object($gateway)
                && method_exists($gateway, 'getGatewaySlug')
                && 'stripe' === sanitize_key((string) $gateway->getGatewaySlug())
                && method_exists($gateway, 'cancelPendingRenewalActionForImmediateCancellation')
            ) {
                return $gateway;
            }
        }

        // Reuse an already-registered capable core delegate when available.
        global $wp_filter;

        $hook = $wp_filter['arraysubs_register_automatic_gateway'] ?? null;
        $callbacks = $hook instanceof \WP_Hook && is_array($hook->callbacks)
            ? $hook->callbacks
            : [];

        foreach ($callbacks as $priority_callbacks) {
            foreach ((array) $priority_callbacks as $callback) {
                $function = $callback['function'] ?? null;
                $gateway  = is_array($function) && is_object($function[0] ?? null)
                    ? $function[0]
                    : null;

                if (
                    is_object($gateway)
                    && method_exists($gateway, 'getGatewaySlug')
                    && 'stripe' === sanitize_key((string) $gateway->getGatewaySlug())
                    && method_exists($gateway, 'cancelPendingRenewalActionForImmediateCancellation')
                ) {
                    return $gateway;
                }
            }
        }

        // Core-first rolling update: an older Pro provider can be the sole
        // hook-graph owner and lack the cancellation method entirely. Create a
        // deliberately inert core delegate for this one lifecycle operation;
        // its constructor flag prevents every gateway/webhook/retry/refund
        // callback from being registered, so the legacy graph stays the sole
        // runtime owner while immediate cancellation remains safe.
        try {
            $gateway = new StripeDelegate(false);
        } catch (\Throwable $throwable) {
            return null;
        }

        if (
            'stripe' === sanitize_key((string) $gateway->getGatewaySlug())
            && method_exists($gateway, 'cancelPendingRenewalActionForImmediateCancellation')
        ) {
            return $gateway;
        }

        return null;
    }

    /**
     * Persist an operator-visible, de-duplicated failure before returning it.
     *
     * Only immediate cancellation records it on the subscription. An
     * administrator's payment or skip reports the reason in its REST response
     * and changed nothing, so it is only logged.
     */
    private static function recordFailure(int $subscription_id, \WP_Error $error, string $purpose): \WP_Error
    {
        if ($subscription_id <= 0) {
            return $error;
        }

        $error_code = sanitize_key($error->get_error_code());
        $error_data = $error->get_error_data();
        $error_data = is_array($error_data) ? $error_data : [];
        $order_id   = absint($error_data['order_id'] ?? 0);
        $intent_id  = sanitize_text_field((string) ($error_data['intent_id'] ?? ''));

        if (self::PURPOSE_IMMEDIATE_CANCELLATION !== $purpose) {
            PaymentLoggingService::log(
                'stripe',
                'warning',
                sprintf(
                    '%1$s stopped before the renewal invoice was retired for subscription #%2$d (%3$s, order #%4$d).',
                    self::PURPOSE_MANUAL_PAYMENT === $purpose ? 'Manual payment' : 'Skipped payment',
                    $subscription_id,
                    $error_code,
                    $order_id
                )
            );

            return $error;
        }

        $fingerprint = hash(
            'sha256',
            implode('|', [$subscription_id, $order_id, $intent_id, $error_code])
        );
        $record = [
            'error_code'      => $error_code,
            'message'         => sanitize_text_field($error->get_error_message()),
            'order_id'        => $order_id,
            'intent_id'       => $intent_id,
            'recorded_at_utc' => current_time('mysql', true),
            'fingerprint'     => $fingerprint,
        ];

        update_post_meta($subscription_id, self::ERROR_META, $record);

        $previous_hash = (string) get_post_meta($subscription_id, self::ERROR_HASH_META, true);
        if (!hash_equals($fingerprint, $previous_hash)) {
            if (function_exists('arraysubs_add_subscription_note')) {
                $order_reference = $order_id > 0
                    ? sprintf(
                        /* translators: %d: renewal order ID. */
                        __(' Renewal order: #%d.', 'arraysubs'),
                        $order_id
                    )
                    : '';

                arraysubs_add_subscription_note(
                    $subscription_id,
                    sprintf(
                        /* translators: 1: failure explanation, 2: optional order reference. */
                        __('Immediate cancellation stopped safely before the subscription status changed: %1$s%2$s', 'arraysubs'),
                        $error->get_error_message(),
                        $order_reference
                    ),
                    'private',
                    0,
                    [],
                    'subscription'
                );
            }

            update_post_meta($subscription_id, self::ERROR_HASH_META, $fingerprint);
        }

        PaymentLoggingService::log(
            'stripe',
            'warning',
            sprintf(
                'Immediate cancellation stopped before lifecycle mutation for subscription #%1$d (%2$s, order #%3$d).',
                $subscription_id,
                $error_code,
                $order_id
            )
        );

        return $error;
    }

    private static function clearCurrentFailure(int $subscription_id): void
    {
        delete_post_meta($subscription_id, self::ERROR_META);
        delete_post_meta($subscription_id, self::ERROR_HASH_META);
    }
}
