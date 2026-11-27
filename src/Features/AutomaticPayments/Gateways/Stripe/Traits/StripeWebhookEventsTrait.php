<?php

/**
 * Stripe Webhook Events Trait
 *
 * Split from StripeDelegate.php.
 *
 * @package ArraySubs\Features\AutomaticPayments\Gateways\Stripe\Traits
 */

namespace ArraySubs\Features\AutomaticPayments\Gateways\Stripe\Traits;

defined('ABSPATH') || exit;

use ArraySubs\Supports\GatewayMetaStore;
use ArraySubs\Features\AutomaticPayments\Services\ChargeAttemptGuard;
use ArraySubs\Features\AutomaticPayments\Services\DisputeRecorder;
use ArraySubs\Features\AutomaticPayments\Services\PaymentLoggingService;
use ArraySubs\Features\AutomaticPayments\Services\PaymentMetaNormalizer;

trait StripeWebhookEventsTrait
{
    public function handlePaymentSucceeded(array $context): array
    {
        $subscription_id = (int) ($context['subscription_id'] ?? 0);
        $order           = $context['order'] ?? null;
        $payload         = $context['payload'] ?? [];

        if ($subscription_id <= 0) {
            return ['success' => true, 'message' => 'No unambiguous subscription for payment success'];
        }

        if (GatewayMetaStore::isDetached($subscription_id)) {
            return ['success' => true, 'message' => 'Detached subscription payment metadata ignored'];
        }

        if ($order instanceof \WC_Order && $subscription_id > 0) {
            $capture = $this->capturePaymentContext($order, $subscription_id);
            if (empty($capture['success'])) {
                return ['success' => false, 'message' => 'Stripe payment context could not be persisted.'];
            }

            $intent_id = $this->extractPaymentIntentId($payload);
            if ('' !== $intent_id) {
                $cleared = $this->clearRequiresActionContext(
                    $subscription_id,
                    $order,
                    $intent_id
                );
                if (is_wp_error($cleared)) {
                    return ['success' => false, 'message' => 'Stripe payment action context could not be cleared.'];
                }

                $this->retireAbandonedRenewalAttemptIntent($subscription_id, $order, $intent_id);
            }
        }

        if ($subscription_id > 0) {
            $order_id              = (int) ($context['order_id'] ?? 0);
            $transaction_reference = $this->extractTransactionReference($payload);
            $message               = sprintf(
                'Stripe payment confirmed via official webhook for order #%d.',
                $order_id
            );

            if ($order_id > 0) {
                PaymentLoggingService::logPaymentOnce(
                    self::GATEWAY_SLUG,
                    $subscription_id,
                    $message,
                    sprintf('payment_succeeded|order:%d|transaction:%s', $order_id, $transaction_reference)
                );
            } else {
                PaymentLoggingService::logPayment(self::GATEWAY_SLUG, $subscription_id, $message);
            }
        }

        $this->doAction('arraysubs_gateway_payment_succeeded', $subscription_id, (int) ($context['order_id'] ?? 0), $this->extractTransactionReference($payload), self::GATEWAY_SLUG);

        return ['success' => true, 'message' => 'Payment succeeded processed'];
    }

    public function handlePaymentFailed(array $context): array
    {
        $payload         = $context['payload'] ?? [];
        $subscription_id = (int) ($context['subscription_id'] ?? 0);
        $order           = $context['order'] ?? null;
        $error_code      = $this->stripeFailureCode(
            is_array($payload['last_payment_error'] ?? null) ? $payload['last_payment_error'] : [],
            'payment_failed'
        );
        $error_message   = (string) ($payload['last_payment_error']['message'] ?? __('Payment was declined.', 'arraysubs'));

        if ($subscription_id <= 0) {
            $this->releaseFailedSettlingIntent($order, $this->extractStripeObjectId(is_array($payload) ? ($payload['id'] ?? '') : ''));

            return ['success' => true, 'message' => 'No unambiguous subscription for payment failure'];
        }

        // Stripe reports an off-session SCA challenge as a
        // payment_intent.payment_failed event whose immutable error code is
        // authentication_required. It is not a declined renewal: the customer
        // can still confirm the exact PaymentIntent from the order-pay URL.
        // Woo Stripe runs before this listener and may already have moved the
        // unpaid order to failed, so restore only this exact canonical renewal
        // to pending before routing it through the customer-action path.
        if (
            $order instanceof \WC_Order
            && 'yes' === (string) $order->get_meta('_is_renewal_order', true)
            && self::GATEWAY_SLUG === (string) $order->get_meta(ChargeAttemptGuard::META_ATTEMPT_GATEWAY, true)
            && $this->isAuthenticationRequiredPaymentIntent($payload)
        ) {
            $intent_id      = (string) ($payload['id'] ?? '');
            $current_intent = (string) $order->get_meta('_arraysubs_payment_action_intent_id', true);
            if ($order->is_paid()) {
                return ['success' => true, 'message' => 'Late authentication-required event ignored for paid renewal'];
            }
            if (
                str_starts_with($current_intent, 'pi_')
                && ! hash_equals($current_intent, $intent_id)
            ) {
                return ['success' => true, 'message' => 'Superseded authentication-required event ignored'];
            }

            if (! $order->is_paid() && $order->has_status('failed')) {
                $order->set_status('pending');
                $order->add_order_note(
                    __('Stripe requires customer authentication; this renewal remains pending.', 'arraysubs')
                );
                $order->save();
            }

            $result = $this->handlePaymentRequiresAction($context);
            if (! empty($result['success'])) {
                $result['message'] = 'Authentication-required renewal kept pending';
            }

            return $result;
        }

        $intent_id = sanitize_text_field((string) ($payload['id'] ?? ''));
        if (
            $order instanceof \WC_Order
            && $this->isProviderProvenTerminalZeroMoneyIntent($payload)
            && $this->isExactRenewalAuthenticationIntent(
                $subscription_id,
                $order,
                $intent_id,
                $payload
            )
        ) {
            $cleared = $this->clearTerminalFailureActionContext(
                $subscription_id,
                $order,
                $intent_id
            );
            if (is_wp_error($cleared)) {
                PaymentLoggingService::log(
                    self::GATEWAY_SLUG,
                    'warning',
                    sprintf(
                        'Could not clear the terminal Stripe action context for order #%d: %s',
                        $order->get_id(),
                        $cleared->get_error_message()
                    )
                );
            }
        }

        // A renewal attempt's own intent that failed after the charge request
        // returned (a bank debit, for example) is recorded like a decline:
        // failure details, the retry schedule, and the failure emails.
        $async = $this->recordAsynchronousRenewalFailure($subscription_id, $order, is_array($payload) ? $payload : []);

        // A failure that is not recorded as the renewal attempt's still ends
        // the payment the Pay page was waiting for. A recorded one released
        // it already; one to retry later is looked at again then.
        if (! in_array($async, ['recorded', 'retry_later'], true)) {
            $this->releaseFailedSettlingIntent($order, $intent_id);
        }

        if ('retry_later' === $async) {
            // A decline returned while charging is reported while that run
            // still holds the subscription; it records the failure itself.
            // Look again shortly instead of failing the delivery.
            $event_id = (string) ($context['parsed']['gateway_event_id'] ?? '');
            if (empty($context['retry_worker']) && $order instanceof \WC_Order && '' !== $event_id) {
                $this->scheduleOfficialGatewayMetaRetry($subscription_id, $order->get_id(), $event_id);

                return ['success' => true, 'message' => 'Renewal payment failure deferred'];
            }

            return ['success' => false, 'message' => 'Renewal payment failure could not be recorded yet'];
        }

        if ('not_renewal_attempt' !== $async) {
            PaymentLoggingService::logWebhook(
                self::GATEWAY_SLUG,
                'info',
                sprintf('Stripe renewal payment failure %1$s for order #%2$d: %3$s.', $intent_id, $order instanceof \WC_Order ? $order->get_id() : 0, $async)
            );

            return ['success' => true, 'message' => 'Renewal payment failure ' . $async];
        }

        PaymentLoggingService::logPaymentFailure(self::GATEWAY_SLUG, $subscription_id, $order, $error_code, $error_message);
        $this->doAction(
            'arraysubs_gateway_payment_failed',
            $subscription_id,
            (int) ($context['order_id'] ?? 0),
            $error_message,
            self::GATEWAY_SLUG,
            (string) ($payload['id'] ?? '')
        );

        return ['success' => true, 'message' => 'Payment failure recorded'];
    }

    /**
     * Whether a raw Stripe PaymentIntent failure is actually an SCA request.
     */
    private function isAuthenticationRequiredPaymentIntent(array $payload): bool
    {
        if (
            'payment_intent' !== (string) ($payload['object'] ?? '')
            || ! str_starts_with((string) ($payload['id'] ?? ''), 'pi_')
        ) {
            return false;
        }

        $error = is_array($payload['last_payment_error'] ?? null)
            ? $payload['last_payment_error']
            : [];

        return 'authentication_required' === (string) ($error['code'] ?? '')
            || 'authentication_required' === (string) ($error['decline_code'] ?? '');
    }

    public function handlePaymentRequiresAction(array $context): array
    {
        $order           = $context['order'] ?? null;
        $subscription_id = (int) ($context['subscription_id'] ?? 0);
        $payload         = $context['payload'] ?? [];

        if ($order instanceof \WC_Order && $subscription_id > 0) {
            $intent_id = $this->extractStripeObjectId($payload['id'] ?? '');
            if (! str_starts_with($intent_id, 'pi_')) {
                return ['success' => false, 'message' => 'Stripe payment action identity is invalid'];
            }

            // Stripe transition webhooks can arrive out of order. Never
            // publish an authentication link from an old event snapshot after
            // the same PI has already become a normal decline or succeeded.
            $remote_intent = $this->stripeRetrieve(
                'payment_intents/' . rawurlencode($intent_id)
            );
            if (
                is_wp_error($remote_intent)
                || 'payment_intent' !== (string) ($remote_intent['object'] ?? '')
                || ! hash_equals(
                    $intent_id,
                    $this->extractStripeObjectId($remote_intent['id'] ?? '')
                )
            ) {
                return ['success' => false, 'message' => 'Stripe payment action could not be revalidated'];
            }

            if (! $this->isAuthenticationActionIntent($remote_intent)) {
                if (
                    $this->isProviderProvenTerminalZeroMoneyIntent($remote_intent)
                    && $this->isExactRenewalAuthenticationIntent(
                        $subscription_id,
                        $order,
                        $intent_id,
                        $remote_intent
                    )
                ) {
                    $cleared = $this->clearTerminalFailureActionContext(
                        $subscription_id,
                        $order,
                        $intent_id
                    );
                    if (is_wp_error($cleared)) {
                        return ['success' => false, 'message' => 'Obsolete Stripe payment action could not be cleared'];
                    }
                }

                return ['success' => true, 'message' => 'Stale Stripe payment action ignored'];
            }

            $payload = $remote_intent;
            $stored = $this->storeRequiresActionContext($subscription_id, $order, $payload);

            if (is_wp_error($stored)) {
                return ['success' => false, 'message' => 'Payment action requirement could not be recorded'];
            }
        }

        return ['success' => true, 'message' => 'Payment action requirement recorded'];
    }

    /**
     * Capture one signed official auth-required renewal before Woo Stripe runs.
     *
     * Woo Stripe treats every payment_intent.payment_failed webhook as a
     * terminal order failure. Stripe uses that event for an off-session card
     * that merely needs customer authentication, so record only the exact
     * canonical ArraySubs renewal here and let the status filter below keep
     * the order pending for ArraySubs' customer-action handler.
     */
    public function captureOfficialAuthenticationRequiredRenewalWebhook(): void
    {
        $body = (string) file_get_contents('php://input');
        if ('' === $body) {
            return;
        }

        $event = json_decode($body, true);
        if (
            ! is_array($event)
            || 'payment_intent.payment_failed' !== (string) ($event['type'] ?? '')
        ) {
            return;
        }

        $secret    = $this->getOfficialWebhookSecret();
        $signature = (string) ($_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '');
        if (
            '' === $secret
            || '' === $signature
            || ! $this->verifyStripeSignature($body, $signature, $secret)
        ) {
            return;
        }

        $payload  = is_array($event['data']['object'] ?? null) ? $event['data']['object'] : [];
        $metadata = is_array($payload['metadata'] ?? null) ? $payload['metadata'] : [];
        $order_id = absint($metadata['order_id'] ?? 0);
        $subscription_id = absint($metadata['subscription_id'] ?? 0);
        $intent_id = sanitize_text_field((string) ($payload['id'] ?? ''));
        $order = $order_id > 0 ? wc_get_order($order_id) : null;

        if (
            'requires_payment_method' !== (string) ($payload['status'] ?? '')
            || ! $this->isAuthenticationRequiredPaymentIntent($payload)
            || ! in_array(strtolower((string) ($metadata['renewal'] ?? '')), ['1', 'true', 'yes'], true)
            || ! $order instanceof \WC_Order
            || 'yes' !== (string) $order->get_meta('_is_renewal_order', true)
            || ! self::ownsGatewayId((string) $order->get_payment_method())
            || self::GATEWAY_SLUG !== (string) $order->get_meta(ChargeAttemptGuard::META_ATTEMPT_GATEWAY, true)
            || ! in_array(
                $subscription_id,
                PaymentMetaNormalizer::findSubscriptionIdsForOrder($order_id),
                true
            )
        ) {
            return;
        }

        $this->officialAuthenticationRequiredRenewals[$order_id] = $intent_id;
    }

    /**
     * Keep Woo Stripe from firing a false failed-order transition/email.
     *
     * @param array     $statuses Statuses Woo Stripe may process.
     * @param \WC_Order $order    Candidate Stripe order.
     * @return array
     */
    public function skipOfficialAuthenticationRequiredFailure(array $statuses, $order): array
    {
        if (! $order instanceof \WC_Order) {
            return $statuses;
        }

        $intent_id = $this->officialAuthenticationRequiredRenewals[$order->get_id()] ?? '';
        if (! str_starts_with($intent_id, 'pi_')) {
            return $statuses;
        }

        return [];
    }

    /**
     * Apply a Stripe payment-method event to the subscriptions it concerns.
     *
     * A card becomes a subscription's renewal card only by explicit choice:
     * the customer's new default payment method (billing portal, or My Account
     * "Make default" through Woo Stripe), or the SetupIntent of the order that
     * created the subscription. Every other event names one card and only
     * refreshes the details of subscriptions already billed to it. No event
     * here settles or resets an open renewal failure or its retries.
     *
     * @param array $context Normalized webhook context.
     * @return array{success: bool, message: string}
     */
    public function handlePaymentMethodUpdated(array $context): array
    {
        $payload    = is_array($context['payload'] ?? null) ? $context['payload'] : [];
        $event_type = (string) ($context['gateway_event_type'] ?? '');

        if ('customer.updated' === $event_type) {
            $previous_pm_id = $this->previousDefaultPaymentMethod($context);
            if (null === $previous_pm_id) {
                return ['success' => true, 'message' => 'Customer update did not change the default payment method'];
            }

            return $this->bindStripeCustomerDefaultPaymentMethod(
                $this->extractStripeObjectId($payload['id'] ?? ''),
                $previous_pm_id
            );
        }

        $subscription_id = (int) ($context['subscription_id'] ?? 0);
        $customer_id     = $this->extractStripeObjectId($payload['customer'] ?? '');
        $pm_id           = $this->extractStripeObjectId(
            'setup_intent.succeeded' === $event_type
                ? ($payload['payment_method'] ?? '')
                : ($payload['id'] ?? ($payload['payment_method'] ?? ''))
        );

        if ('' === $pm_id) {
            return ['success' => true, 'message' => 'No payment method ID in event'];
        }

        $results = [];

        if ('setup_intent.succeeded' === $event_type) {
            // The SetupIntent's originating WooCommerce order is the
            // authoritative scope for the card it set up.
            $scoped_ids = $this->findSubscriptionIdsForStripeSetupIntent($payload, $customer_id);
            // A context subscription narrows the scope only when it is part of
            // it; the REST route may have guessed another of the customer's.
            if ($subscription_id > 0 && in_array($subscription_id, $scoped_ids, true)) {
                $scoped_ids = [$subscription_id];
            }

            foreach ($scoped_ids as $scoped_id) {
                $results[] = $this->applyOrderScopedStripePaymentMethod((int) $scoped_id, $customer_id, $pm_id);
            }
        }

        if ([] === $results) {
            $owner_ids = '' !== $customer_id
                ? PaymentMetaNormalizer::findSubscriptionIdsByGatewayPaymentMethod($customer_id, $pm_id, self::GATEWAY_SLUG)
                : [];

            if (
                [] === $owner_ids
                && $subscription_id > 0
                && $pm_id === (string) get_post_meta($subscription_id, '_gateway_payment_method_id', true)
            ) {
                $owner_ids = [$subscription_id];
            }

            $payment_method = 'payment_method' === (string) ($payload['object'] ?? '') ? $payload : null;
            foreach ($owner_ids as $owner_id) {
                $results[] = $this->refreshBoundStripePaymentMethod((int) $owner_id, $pm_id, $payment_method);
            }
        }

        if ([] === $results) {
            return ['success' => true, 'message' => 'Payment method is not bound to a subscription; nothing changed'];
        }

        $all_succeeded = ! in_array(false, array_map(
            static fn(array $result): bool => ! empty($result['success']),
            $results
        ), true);

        return [
            'success' => $all_succeeded,
            'message' => sprintf(
                'Payment method event applied to %d matching subscription(s)',
                count($results)
            ),
        ];
    }

    /**
     * Bind the card a subscription's own checkout SetupIntent set up.
     *
     * The order-context bridge usually binds the same card first. A different
     * card already on the subscription is newer than this checkout (a later
     * default-card change), so a late or redelivered SetupIntent never
     * replaces it.
     *
     * @param int    $subscription_id Subscription created by the SetupIntent's order.
     * @param string $customer_id     Stripe customer from the event.
     * @param string $pm_id           PaymentMethod the SetupIntent set up.
     * @return array{success: bool, message: string}
     */
    private function applyOrderScopedStripePaymentMethod(int $subscription_id, string $customer_id, string $pm_id): array
    {
        if (GatewayMetaStore::isDetached($subscription_id)) {
            return ['success' => true, 'message' => 'Detached subscription payment-method update ignored'];
        }

        $stored_customer_id = (string) get_post_meta($subscription_id, '_gateway_customer_id', true);
        if ('' !== $customer_id && '' !== $stored_customer_id && ! hash_equals($stored_customer_id, $customer_id)) {
            PaymentLoggingService::logWebhook(
                self::GATEWAY_SLUG,
                'warning',
                sprintf(
                    'Ignored a Stripe SetupIntent for subscription #%d because its customer does not match the subscription.',
                    $subscription_id
                )
            );

            return ['success' => true, 'message' => 'Stripe SetupIntent customer does not match the subscription.'];
        }

        $stored_pm_id = (string) get_post_meta($subscription_id, '_gateway_payment_method_id', true);
        if ($stored_pm_id === $pm_id) {
            return $this->refreshBoundStripePaymentMethod($subscription_id, $pm_id);
        }

        if ('' !== $stored_pm_id) {
            return ['success' => true, 'message' => 'Subscription already uses a newer payment method; SetupIntent ignored'];
        }

        $customer_id = $customer_id ?: $stored_customer_id;
        $verified    = $this->verifyStripePaymentMethodIsReusable($customer_id, $pm_id);
        if (is_wp_error($verified)) {
            PaymentLoggingService::logWebhook(
                self::GATEWAY_SLUG,
                'warning',
                sprintf(
                    'Refused to bind Stripe payment method %1$s to subscription #%2$d: %3$s',
                    $pm_id,
                    $subscription_id,
                    sanitize_key((string) $verified->get_error_code())
                )
            );

            return [
                'success' => 'renewal_payment_method_verification_failed' !== $verified->get_error_code(),
                'message' => 'Stripe payment method could not be verified as reusable for this subscription.',
            ];
        }

        return $this->bindStripePaymentMethod($subscription_id, $customer_id, $verified, '');
    }

    /**
     * The default payment method a customer.updated event replaced.
     *
     * Customer events fire for every profile edit. Only a change of the
     * default payment method is a choice of card.
     *
     * @param array $context Normalized webhook context.
     * @return string|null Previous default ('' when there was none), or null when the default did not change.
     */
    private function previousDefaultPaymentMethod(array $context): ?string
    {
        $previous = $context['parsed']['previous_attributes'] ?? null;

        if (
            ! is_array($previous)
            || ! is_array($previous['invoice_settings'] ?? null)
            || ! array_key_exists('default_payment_method', $previous['invoice_settings'])
        ) {
            return null;
        }

        return $this->extractStripeObjectId($previous['invoice_settings']['default_payment_method'] ?? '');
    }

    /**
     * A bank-debit mandate (SEPA Direct Debit, Bacs, …) changed state at Stripe.
     *
     * Stripe sends this when the customer revokes the mandate at their bank
     * or it lapses. A method whose mandate is inactive cannot be debited
     * again: the binding is marked errored so the next renewal raises an
     * invoice asking for a new payment method instead of failing in dunning,
     * and the stale mandate is dropped from the subscription.
     *
     * @param array $context Webhook context.
     * @return array{success: bool, message: string}
     */
    public function handleMandateUpdated(array $context): array
    {
        $payload = is_array($context['payload'] ?? null) ? $context['payload'] : [];

        if ('mandate' !== (string) ($payload['object'] ?? '')) {
            return ['success' => true, 'message' => 'Not a mandate payload'];
        }

        $mandate_id = $this->extractStripeObjectId($payload['id'] ?? '');
        $pm_id      = $this->extractStripeObjectId($payload['payment_method'] ?? '');
        $status     = sanitize_key((string) ($payload['status'] ?? ''));

        if ('' === $pm_id || 'inactive' !== $status) {
            return ['success' => true, 'message' => 'Mandate is still usable; nothing changed'];
        }

        // The mandate names its PaymentMethod but not the customer; the
        // method does, and the binding lookup is scoped by both.
        $payment_method = $this->stripeRetrieve('payment_methods/' . rawurlencode($pm_id));

        if (is_wp_error($payment_method)) {
            $error_data = $payment_method->get_error_data();

            // A method Stripe no longer knows is final: whatever is bound to
            // it cannot be debited either way. Anything else is transient, and
            // a failed delivery releases the claim so Stripe redelivers.
            if (! is_array($error_data) || 'resource_missing' !== (string) ($error_data['code'] ?? '')) {
                return [
                    'success' => false,
                    'message' => 'The mandate\'s Stripe payment method could not be read; the event will be retried.',
                ];
            }

            $subscription_ids = PaymentMetaNormalizer::findSubscriptionIdsByGatewayPaymentMethodId($pm_id, self::GATEWAY_SLUG);
        } else {
            // Stripe also issues mandates for cards; only a bank debit stops
            // being chargeable when its mandate ends.
            if (! in_array(sanitize_key((string) ($payment_method['type'] ?? '')), $this->mandate_methods, true)) {
                return ['success' => true, 'message' => 'Mandate is not for a bank-debit payment method; nothing changed'];
            }

            $customer_id      = $this->extractStripeObjectId($payment_method['customer'] ?? '');
            $subscription_ids = '' !== $customer_id
                ? PaymentMetaNormalizer::findSubscriptionIdsByGatewayPaymentMethod($customer_id, $pm_id, self::GATEWAY_SLUG)
                : PaymentMetaNormalizer::findSubscriptionIdsByGatewayPaymentMethodId($pm_id, self::GATEWAY_SLUG);
        }

        $context_subscription_id = (int) ($context['subscription_id'] ?? 0);
        if (
            [] === $subscription_ids
            && $context_subscription_id > 0
            && $pm_id === (string) get_post_meta($context_subscription_id, '_gateway_payment_method_id', true)
        ) {
            $subscription_ids = [$context_subscription_id];
        }

        $marked = 0;

        foreach ($subscription_ids as $subscription_id) {
            $subscription_id = (int) $subscription_id;

            if (GatewayMetaStore::isDetached($subscription_id)) {
                continue;
            }

            // A method can hold more than one mandate over time. When the
            // subscription knows which one it bills with, only that one
            // ending matters.
            $cached_mandate = (string) get_post_meta($subscription_id, '_gateway_mandate_id', true);
            if ('' !== $cached_mandate && '' !== $mandate_id && ! hash_equals($cached_mandate, $mandate_id)) {
                continue;
            }

            $persisted = GatewayMetaStore::persist($subscription_id, ['_gateway_status' => 'errored']);
            if (is_wp_error($persisted)) {
                $this->logGatewayMetaFailure($subscription_id, $persisted);
                continue;
            }

            if (
                '' !== $mandate_id
                && hash_equals($mandate_id, (string) get_post_meta($subscription_id, '_gateway_mandate_id', true))
            ) {
                $deleted = GatewayMetaStore::delete($subscription_id, ['_gateway_mandate_id']);
                if (is_wp_error($deleted)) {
                    $this->logGatewayMetaFailure($subscription_id, $deleted);
                }
            }

            PaymentLoggingService::logPayment(
                self::GATEWAY_SLUG,
                $subscription_id,
                sprintf(
                    'The bank-debit mandate %1$s for payment method %2$s is no longer active at Stripe. Renewals will ask the customer for a new payment method.',
                    $mandate_id ?: 'unknown',
                    $pm_id
                ),
                'warning'
            );

            if (function_exists('arraysubs_add_subscription_note')) {
                arraysubs_add_subscription_note(
                    $subscription_id,
                    __('The bank-debit mandate behind the saved payment method is no longer active at Stripe. The next renewal will be invoiced, and the customer must provide a new payment method.', 'arraysubs'),
                    'private'
                );
            }

            $marked++;
        }

        return [
            'success' => true,
            'message' => sprintf('Mandate revocation applied to %d subscription(s)', $marked),
        ];
    }

    public function handleCardExpiring(array $context): array
    {
        $payload         = $context['payload'] ?? [];
        $subscription_id = (int) ($context['subscription_id'] ?? 0);

        $customer_id = ! empty($payload['customer']) && is_string($payload['customer'])
            ? $payload['customer']
            : '';
        $source_id = is_string($payload['id'] ?? null)
            ? $payload['id']
            : (string) ($payload['source']['id'] ?? '');

        if ($subscription_id <= 0 && '' !== $customer_id && '' !== $source_id) {
            $subscription_ids = PaymentMetaNormalizer::findSubscriptionIdsByGatewayPaymentMethod(
                $customer_id,
                $source_id,
                self::GATEWAY_SLUG
            );

            if (! empty($subscription_ids)) {
                foreach ($subscription_ids as $matched_subscription_id) {
                    $matched_context                    = $context;
                    $matched_context['subscription_id'] = (int) $matched_subscription_id;
                    $this->handleCardExpiring($matched_context);
                }

                return [
                    'success' => true,
                    'message' => sprintf(
                        'Card expiry notice applied to %d matching subscription(s)',
                        count($subscription_ids)
                    ),
                ];
            }
        }

        if ($subscription_id <= 0) {
            return ['success' => true, 'message' => 'No matching subscription for card expiry notice'];
        }

        PaymentLoggingService::logPayment(
            self::GATEWAY_SLUG,
            $subscription_id,
            __('Card on file is expiring soon. Customer notification queued.', 'arraysubs')
        );

        $this->doAction('arraysubs_card_expiring', $subscription_id, $payload, self::GATEWAY_SLUG);

        return ['success' => true, 'message' => 'Card expiry notice recorded'];
    }

    /**
     * Resolve a SetupIntent update to the subscription order that created it.
     *
     * Stripe's setup-intent object identifies its originating WooCommerce
     * order. That order is the authoritative scope for a newly selected payment
     * method; existing subscription payment-method meta still contains the old
     * value and cannot identify the target yet.
     *
     * @param array  $payload     Stripe SetupIntent payload.
     * @param string $customer_id Remote Stripe customer ID.
     * @return int[] Canonically linked subscription IDs.
     */
    private function findSubscriptionIdsForStripeSetupIntent(array $payload, string $customer_id): array
    {
        $setup_intent_id = (string) ($payload['id'] ?? '');
        if ('' === $setup_intent_id || ! class_exists('\WC_Stripe_Helper')) {
            return [];
        }

        $order = \WC_Stripe_Helper::get_order_by_setup_intent_id($setup_intent_id);
        if (! $order instanceof \WC_Order || ! self::ownsGatewayId((string) $order->get_payment_method())) {
            return [];
        }

        $order_customer_id = (string) $order->get_meta('_stripe_customer_id', true);
        if (
            '' !== $customer_id
            && '' !== $order_customer_id
            && ! hash_equals($order_customer_id, $customer_id)
        ) {
            return [];
        }

        return PaymentMetaNormalizer::findSubscriptionIdsForOrder($order->get_id());
    }

    public function handleDisputeCreated(array $context): array
    {
        $payload         = $context['payload'] ?? [];
        $subscription_id = (int) ($context['subscription_id'] ?? 0);
        $order           = $context['order'] ?? null;
        $reason          = (string) ($payload['reason'] ?? __('unknown', 'arraysubs'));
        $currency        = strtoupper((string) ($payload['currency'] ?? 'USD'));
        $amount          = isset($payload['amount']) ? self::fromSmallestUnit((int) $payload['amount'], $currency) : 0.0;

        // Recorded as information, never as a status change. See DisputeRecorder
        // for why moving a paid order out of its paid status stops billing.
        DisputeRecorder::recordOpened(
            self::GATEWAY_SLUG,
            $order instanceof \WC_Order ? $order : null,
            $subscription_id,
            [
                'reference'  => (string) ($payload['id'] ?? ''),
                'reason'     => $reason,
                'amount'     => number_format($amount, 2, '.', ''),
                'currency'   => $currency,
                'is_warning' => in_array(
                    (string) ($payload['status'] ?? ''),
                    ['warning_needs_response', 'warning_under_review'],
                    true
                ),
                'note'       => __('Review it in your Stripe Dashboard.', 'arraysubs'),
            ]
        );

        $this->doAction('arraysubs_gateway_dispute_created', $subscription_id, (int) ($context['order_id'] ?? 0), self::GATEWAY_SLUG, $payload);

        return ['success' => true, 'message' => 'Dispute created notice recorded'];
    }

    public function handleDisputeResolved(array $context): array
    {
        $payload         = $context['payload'] ?? [];
        $subscription_id = (int) ($context['subscription_id'] ?? 0);
        $order           = $context['order'] ?? null;
        $status          = (string) ($payload['status'] ?? 'unknown');
        $won             = in_array($status, ['won', 'warning_closed'], true);

        DisputeRecorder::recordResolved(
            self::GATEWAY_SLUG,
            $order instanceof \WC_Order ? $order : null,
            $subscription_id,
            [
                'reference' => (string) ($payload['id'] ?? ''),
                'won'       => $won,
                'status'    => $status,
            ]
        );

        $this->doAction('arraysubs_gateway_dispute_resolved', $subscription_id, (int) ($context['order_id'] ?? 0), self::GATEWAY_SLUG, $payload);

        return ['success' => true, 'message' => 'Dispute resolved processed'];
    }

    public function handleSubscriptionCancelled(array $context): array
    {
        return ['success' => true, 'message' => 'Stripe Subscriptions are not used by ArraySubs'];
    }
}
