<?php

/**
 * Payment Hooks Gateway Meta Trait
 *
 * Split from Hooks.php — verbatim method moves only, no logic changes.
 *
 * @package ArraySubs\Features\AutomaticPayments\Services\Traits
 */

namespace ArraySubs\Features\AutomaticPayments\Services\Traits;

defined('ABSPATH') || exit;

use ArraySubs\Supports\ActionScheduler;
use ArraySubs\Supports\GatewayMetaStore;
use ArraySubs\Features\AutomaticPayments\Gateways\Stripe\StripeDelegate;
use ArraySubs\Features\AutomaticPayments\Services\GatewayResolver;
use ArraySubs\Features\AutomaticPayments\Services\PaymentLoggingService;
use ArraySubs\Features\AutomaticPayments\Services\PaymentMetaNormalizer;

trait PaymentHooksGatewayMetaTrait
{
    /**
     * Persist gateway context (customer ID, payment method, brand/last4)
     * onto the subscription whenever a paid order links to it. Mirrors the
     * webhook capture path so the data is available even if the webhook
     * arrives late or not at all (e.g. server unreachable for 24h).
     *
     * Hook signature: arraysubs_gateway_context_captured ($subscription_id, $order_id, $context)
     *
     * @param int   $subscription_id The subscription post ID.
     * @param int   $order_id        The WC order ID that was just paid.
     * @param array $context         Lightweight payload from the firing hook.
     * @return void
     */
    public function onGatewayContextCaptured(int $subscription_id, int $order_id, array $context): void
    {
        if ($subscription_id <= 0 || $order_id <= 0) {
            return;
        }

        if (GatewayMetaStore::isDetached($subscription_id)) {
            ActionScheduler::unscheduleAllForSubscriptionArg(
                ActionScheduler::HOOK_GATEWAY_META_RETRY,
                $subscription_id,
                ActionScheduler::GROUP_GATEWAY
            );
            return;
        }

        $order = wc_get_order($order_id);
        if (!$order instanceof \WC_Order) {
            return;
        }

        $payment_method = $context['payment_method'] ?? $order->get_payment_method();
        if (empty($payment_method)) {
            return;
        }

        // Resolve the registered ArraySubs gateway for this payment method.
        // GatewayResolver uses the payment_method slug, falling back to
        // already-stored `_payment_gateway` meta when available.
        $persisted = GatewayMetaStore::persist(
            $subscription_id,
            ['_payment_gateway' => (string) $payment_method]
        );
        $needs_retry = is_wp_error($persisted);
        if (is_wp_error($persisted)) {
            PaymentLoggingService::logPayment(
                (string) $payment_method,
                $subscription_id,
                sprintf(
                    'Could not persist paid-order gateway metadata (%s).',
                    sanitize_key($persisted->get_error_code())
                ),
                'error'
            );
        }

        $gateway = GatewayResolver::resolveBySlug((string) $payment_method);

        if (!$gateway) {
            // Not one of our automatic gateways — nothing further to capture.
            return;
        }

        // The array-returning contract makes persistence failures observable.
        // The payment is already complete, so failure only queues a metadata
        // repair; it must never replay the monetary operation.
        $capture = $gateway->capturePaymentContext($order, $subscription_id);

        if (empty($capture['success'])) {
            $needs_retry = true;

            PaymentLoggingService::logPayment(
                (string) $payment_method,
                $subscription_id,
                'Paid-order gateway context capture failed; metadata-only repair is required.',
                'error'
            );
        }

        if ($needs_retry) {
            $this->queueGatewayMetaRetry(
                $subscription_id,
                $order_id,
                '',
                1,
                time() + 60,
                (string) $payment_method
            );
        }
    }

    /**
     * Queue a metadata-only retry after core could not persist paid-order context.
     *
     * @param int       $subscription_id Subscription ID.
     * @param int       $order_id        Linked order ID.
     * @param \WP_Error $error           Core persistence error.
     * @return void
     */
    public function onGatewayContextPersistFailed(int $subscription_id, int $order_id, \WP_Error $error): void
    {
        $subscription = arraysubs_get_subscription($subscription_id);
        $order        = wc_get_order($order_id);

        if (
            ! $subscription instanceof \WP_Post
            || ! $order instanceof \WC_Order
            || GatewayMetaStore::isDetached($subscription_id)
            || ! in_array(
                $subscription_id,
                PaymentMetaNormalizer::findSubscriptionIdsForOrder($order_id),
                true
            )
        ) {
            return;
        }

        PaymentLoggingService::logPayment(
            (string) $order->get_payment_method(),
            $subscription_id,
            sprintf(
                'Core paid-order gateway metadata failed (%s); scheduling metadata-only repair.',
                sanitize_key($error->get_error_code())
            ),
            'error'
        );

        $this->queueGatewayMetaRetry(
            $subscription_id,
            $order_id,
            '',
            1,
            time() + 60,
            (string) $order->get_payment_method()
        );
    }

    /**
     * Retry an official Stripe gateway-context capture without moving money.
     *
     * @param int    $subscription_id Subscription ID.
     * @param int    $order_id        Exact linked WooCommerce order ID.
     * @param string $event_id        Official Stripe event ID.
     * @param int    $attempt         One-based retry attempt.
     * @return void
     */
    public function retryGatewayMetaCapture(int $subscription_id, int $order_id, string $event_id, int $attempt): void
    {
        $event_id                   = sanitize_text_field($event_id);
        $subscription               = arraysubs_get_subscription($subscription_id);
        $order                      = wc_get_order($order_id);
        $attempt                    = max(1, $attempt);
        $is_official_stripe_retry = '' !== $event_id;

        $log_gateway = $is_official_stripe_retry
            ? 'stripe'
            : ($order instanceof \WC_Order ? (string) $order->get_payment_method() : 'system');

        if (
            ! $subscription instanceof \WP_Post
            || ! $order instanceof \WC_Order
            || GatewayMetaStore::isDetached($subscription_id)
            || ($is_official_stripe_retry && ! StripeDelegate::ownsGatewayId((string) $order->get_payment_method()))
            || ('' !== $event_id && ! preg_match('/^evt_[A-Za-z0-9_\-]+$/', $event_id))
            || ! in_array(
                $subscription_id,
                PaymentMetaNormalizer::findSubscriptionIdsForOrder($order_id),
                true
            )
        ) {
            PaymentLoggingService::logWebhook(
                $log_gateway,
                'error',
                sprintf(
                    'Rejected gateway metadata retry for subscription #%1$d, order #%2$d, attempt %3$d.',
                    $subscription_id,
                    $order_id,
                    $attempt
                )
            );
            return;
        }

        $gateway = $is_official_stripe_retry
            ? GatewayResolver::resolveBySlug('stripe')
            : GatewayResolver::resolveForOrder($order_id);
        if (! $gateway) {
            $this->scheduleGatewayMetaRetry($subscription_id, $order_id, $event_id, $attempt);
            return;
        }

        $capture = $is_official_stripe_retry
            ? $gateway->retryOfficialMetadataEvent($event_id, $subscription_id, $order)
            : $gateway->capturePaymentContext($order, $subscription_id);

        if (! empty($capture['success'])) {
            if ($is_official_stripe_retry) {
                $gateway->rememberEvent($event_id, 'gateway_meta_retry');
            }
            return;
        }

        $this->scheduleGatewayMetaRetry($subscription_id, $order_id, $event_id, $attempt);
    }

    /**
     * Schedule the next bounded metadata-only capture attempt.
     *
     * @param int    $subscription_id Subscription ID.
     * @param int    $order_id        Order ID.
     * @param string $event_id        Official Stripe event ID.
     * @param int    $attempt         Attempt that just failed.
     * @return void
     */
    private function scheduleGatewayMetaRetry(int $subscription_id, int $order_id, string $event_id, int $attempt): void
    {
        $max_attempts = 3;

        if ($attempt >= $max_attempts) {
            $order   = wc_get_order($order_id);
            $gateway = '' !== $event_id
                ? 'stripe'
                : ($order instanceof \WC_Order ? (string) $order->get_payment_method() : 'system');

            PaymentLoggingService::logWebhook(
                $gateway,
                'error',
                sprintf(
                    'Gateway metadata retry exhausted for subscription #%1$d and order #%2$d.',
                    $subscription_id,
                    $order_id
                )
            );
            return;
        }

        $next_attempt = $attempt + 1;
        $delay        = 60 * (2 ** $attempt);

        $order   = wc_get_order($order_id);
        $gateway = '' !== $event_id
            ? 'stripe'
            : ($order instanceof \WC_Order ? (string) $order->get_payment_method() : 'system');

        $this->queueGatewayMetaRetry(
            $subscription_id,
            $order_id,
            $event_id,
            $next_attempt,
            time() + $delay,
            $gateway
        );
    }

    /**
     * Queue one metadata-only repair and make scheduler failures observable.
     *
     * @param int    $subscription_id Subscription ID.
     * @param int    $order_id        Exact linked order ID.
     * @param string $event_id        Official Stripe event ID, or empty.
     * @param int    $attempt         Attempt that will run.
     * @param int    $timestamp       Scheduled UTC timestamp.
     * @param string $gateway_slug    Gateway slug for safe logging.
     * @return bool True when queued or already queued.
     */
    private function queueGatewayMetaRetry(
        int $subscription_id,
        int $order_id,
        string $event_id,
        int $attempt,
        int $timestamp,
        string $gateway_slug
    ): bool {
        if (GatewayMetaStore::isDetached($subscription_id)) {
            return false;
        }

        $args = [$subscription_id, $order_id, $event_id, $attempt];

        if (
            ActionScheduler::isScheduled(
                ActionScheduler::HOOK_GATEWAY_META_RETRY,
                $args,
                ActionScheduler::GROUP_GATEWAY
            )
        ) {
            return true;
        }

        $scheduled = ActionScheduler::scheduleIfNotExists(
            ActionScheduler::HOOK_GATEWAY_META_RETRY,
            $timestamp,
            $args,
            ActionScheduler::GROUP_GATEWAY
        );

        if (
            false !== $scheduled
            || ActionScheduler::isScheduled(
                ActionScheduler::HOOK_GATEWAY_META_RETRY,
                $args,
                ActionScheduler::GROUP_GATEWAY
            )
        ) {
            return true;
        }

        PaymentLoggingService::logWebhook(
            '' !== $gateway_slug ? $gateway_slug : 'system',
            'error',
            'Could not schedule a gateway metadata-only repair action.'
        );

        return false;
    }

    /**
     * Persist lifecycle gateway metadata and record a recoverable failure.
     *
     * @param int   $subscription_id Subscription ID.
     * @param array $meta            Canonical metadata values.
     * @return bool True when the metadata was persisted.
     */
    private function persistGatewayMetaOrLog(int $subscription_id, array $meta): bool
    {
        $result = GatewayMetaStore::persist($subscription_id, $meta);

        if (! is_wp_error($result) || GatewayMetaStore::isDetachedError($result)) {
            return true;
        }

        PaymentLoggingService::logPayment(
            (string) get_post_meta($subscription_id, '_payment_gateway', true),
            $subscription_id,
            sprintf(
                'Could not persist subscription gateway status (%s).',
                sanitize_key($result->get_error_code())
            ),
            'error'
        );

        return false;
    }
}
