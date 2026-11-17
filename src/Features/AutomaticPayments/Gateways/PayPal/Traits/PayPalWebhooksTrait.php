<?php

/**
 * Pay Pal Webhooks Trait
 *
 * Split from PayPalGateway.php — verbatim method moves only, no logic changes.
 *
 * @package ArraySubs\Features\AutomaticPayments\Gateways\PayPal\Traits
 */

namespace ArraySubs\Features\AutomaticPayments\Gateways\PayPal\Traits;

defined('ABSPATH') || exit;

use ArraySubs\Supports\GatewayMetaStore;
use ArraySubs\Features\AutomaticPayments\Services\PaymentMetaNormalizer;
use ArraySubs\Features\AutomaticPayments\Services\PaymentLoggingService;
use ArraySubs\Features\AutomaticPayments\Services\DisputeRecorder;
use ArraySubs\Features\AutomaticPayments\Services\ExternalRefundRecorder;
use ArraySubs\Features\AutomaticPayments\Services\TwoWaySyncGuard;

trait PayPalWebhooksTrait
{
    /**
     * Verify the PayPal webhook signature via PayPal API.
     *
     * @param \WP_REST_Request $request Incoming webhook request.
     * @return bool
     */
    public function verifyWebhookSignature(\WP_REST_Request $request): bool
    {
        $webhook_id = $this->get_option('webhook_id', '');

        if (empty($webhook_id)) {
            $this->log('warning', 'PayPal webhook ID not configured — skipping verification.');
            return false;
        }

        $headers = [
            'PAYPAL-AUTH-ALGO'         => $request->get_header('paypal-auth-algo') ?? '',
            'PAYPAL-CERT-URL'          => $request->get_header('paypal-cert-url') ?? '',
            'PAYPAL-TRANSMISSION-ID'   => $request->get_header('paypal-transmission-id') ?? '',
            'PAYPAL-TRANSMISSION-SIG'  => $request->get_header('paypal-transmission-sig') ?? '',
            'PAYPAL-TRANSMISSION-TIME' => $request->get_header('paypal-transmission-time') ?? '',
        ];

        $raw_body = $request->get_body();

        $verification = $this->getApi()->verifyWebhookSignature($webhook_id, $headers, $raw_body);

        if (! $verification['valid']) {
            $this->log('error', 'PayPal webhook verification failed: ' . $verification['error']);
            return false;
        }

        return true;
    }

    /**
     * Parse raw PayPal webhook payload into normalized structure.
     *
     * @param \WP_REST_Request $request The incoming request.
     * @return array{success: bool, gateway_event_id: string, gateway_event_type: string, normalized_event_type: string, occurred_at: int, payload: array, raw_body: string}
     */
    public function parseWebhook(\WP_REST_Request $request): array
    {
        $raw_body = $request->get_body();
        $data     = json_decode($raw_body, true);

        if (empty($data) || ! is_array($data)) {
            return [
                'success'              => false,
                'gateway_event_id'     => '',
                'gateway_event_type'   => '',
                'normalized_event_type' => '',
                'occurred_at'          => 0,
                'payload'              => [],
                'raw_body'             => $raw_body,
            ];
        }

        $event_type = $data['event_type'] ?? '';
        $event_id   = $data['id'] ?? '';
        $resource   = $data['resource'] ?? [];

        if (
            !is_string($event_type)
            || '' === trim($event_type)
            || !is_string($event_id)
            || '' === trim($event_id)
            || !is_array($resource)
        ) {
            return [
                'success'               => false,
                'gateway_event_id'      => '',
                'gateway_event_type'    => '',
                'normalized_event_type' => '',
                'occurred_at'           => 0,
                'payload'               => [],
                'raw_body'              => $raw_body,
            ];
        }

        // Parse create time
        $occurred_at = 0;
        if (! empty($data['create_time'])) {
            $occurred_at = strtotime($data['create_time']);
        }

        if (false === $occurred_at || $occurred_at <= 0) {
            return [
                'success'               => false,
                'gateway_event_id'      => '',
                'gateway_event_type'    => '',
                'normalized_event_type' => '',
                'occurred_at'           => 0,
                'payload'               => [],
                'raw_body'              => $raw_body,
            ];
        }

        return [
            'success'              => true,
            'gateway_event_id'     => $event_id,
            'gateway_event_type'   => $event_type,
            'normalized_event_type' => $this->normalizeEventType($event_type),
            'occurred_at'          => $occurred_at,
            'payload'              => $resource,
            'raw_body'             => $raw_body,
        ];
    }

    /**
     * Resolve local subscription, order, and customer from PayPal webhook data.
     *
     * Strategy:
     * 1. Parse custom_id from resource for direct mapping
     * 2. Fall back to PayPal subscription ID → local subscription meta lookup
     * 3. Cross-resolve via PaymentMetaNormalizer
     *
     * @param array $parsed_webhook Output from parseWebhook().
     * @return array{subscription_id: int, order_id: int, customer_id: int}
     */
    public function resolveEntityIds(array $parsed_webhook): array
    {
        $result   = ['subscription_id' => 0, 'order_id' => 0, 'customer_id' => 0];
        $resource = $parsed_webhook['payload'] ?? [];

        // 1. Try custom_id (set during subscription creation)
        $custom_id = $resource['custom_id'] ?? '';

        if (! empty($custom_id)) {
            $custom_data = json_decode($custom_id, true);

            if (is_array($custom_data)) {
                $result['order_id']        = absint($custom_data['order_id'] ?? 0);
                $result['subscription_id'] = absint($custom_data['subscription_id'] ?? 0);
            }
        }

        // 2. Try PayPal subscription ID lookup
        if (empty($result['subscription_id'])) {
            $paypal_sub_id = $this->extractPayPalSubscriptionId($resource);

            if (! empty($paypal_sub_id)) {
                $found = $this->findSubscriptionByPayPalId($paypal_sub_id);
                if ($found > 0) {
                    $result['subscription_id'] = $found;
                }
            }
        }

        // 2b. Some events carry no subscription/agreement reference: disputes
        // (disputed_transactions[].seller_transaction_id) and refunds/reversals
        // (sale_id of the original charge). Resolve them via the related sale id
        // → WC order → subscription.
        if (empty($result['subscription_id'])) {
            $related_txn_id = $this->extractDisputeTransactionId($resource);

            if ('' === $related_txn_id) {
                $related_txn_id = (string) ($resource['sale_id'] ?? '');
            }

            if ('' !== $related_txn_id) {
                $order = $this->findOrderByGatewayTransactionId($related_txn_id);
                if ($order instanceof \WC_Order) {
                    if (0 === $result['order_id']) {
                        $result['order_id'] = $order->get_id();
                    }
                    $sub_ids = $this->getSubscriptionsForOrder($order);
                    if (1 === count($sub_ids)) {
                        $result['subscription_id'] = (int) $sub_ids[0];
                    }
                }
            }
        }

        // 3. Cross-resolve via PaymentMetaNormalizer
        if (0 === $result['subscription_id'] || 0 === $result['order_id']) {
            $normalizer = new PaymentMetaNormalizer();
            $resolved   = $normalizer->resolve($result);

            if (0 === $result['subscription_id'] && ! empty($resolved['subscription_id'])) {
                $result['subscription_id'] = $resolved['subscription_id'];
            }
            if (0 === $result['order_id'] && ! empty($resolved['order_id'])) {
                $result['order_id'] = $resolved['order_id'];
            }
        }

        // Resolve customer_id from subscription
        if ($result['subscription_id'] > 0 && 0 === $result['customer_id']) {
            $result['customer_id'] = (int) get_post_meta($result['subscription_id'], '_customer_id', true);
        }

        if ($result['subscription_id'] > 0) {
            $remote_id      = $this->extractPayPalSubscriptionId($resource);
            $stored_remote  = (string) get_post_meta($result['subscription_id'], self::META_PAYPAL_SUBSCRIPTION_ID, true);
            $stored_gateway = sanitize_key((string) get_post_meta($result['subscription_id'], '_payment_gateway', true));
            $normalized     = (string) ($parsed_webhook['normalized_event_type'] ?? '');
            $accounting     = in_array($normalized, [self::EVENT_REFUND_CREATED, self::EVENT_DISPUTE_CREATED, self::EVENT_DISPUTE_RESOLVED], true);
            $binding_valid  = '' !== $remote_id
                && '' !== $stored_remote
                && hash_equals($stored_remote, $remote_id)
                && hash_equals(sanitize_key($this->getGatewaySlug()), $stored_gateway);

            if ($result['order_id'] > 0) {
                $order_ids = PaymentMetaNormalizer::findSubscriptionIdsForOrder($result['order_id']);
                $binding_valid = $binding_valid
                    && in_array($result['subscription_id'], $order_ids, true);
            }

            if (
                (!$binding_valid && !$accounting)
                || (GatewayMetaStore::isDetached($result['subscription_id']) && !$accounting)
            ) {
                $result = ['subscription_id' => 0, 'order_id' => 0, 'customer_id' => 0];
            }
        }

        return $result;
    }

    /**
     * Handle successful payment.
     *
     * Handles both initial activation (BILLING.SUBSCRIPTION.ACTIVATED)
     * and renewal payments (PAYMENT.SALE.COMPLETED).
     *
     * @param array $context Event context.
     * @return array{success: bool, message: string}
     */
    public function handlePaymentSucceeded(array $context): array
    {
        $subscription_id = $context['subscription_id'] ?? 0;
        $order_id        = $context['order_id'] ?? 0;
        $resource        = $context['payload'] ?? [];
        $event_type      = $context['gateway_event_type'] ?? '';

        if (0 === $subscription_id) {
            $this->log('warning', 'PayPal payment succeeded but no subscription resolved.');
            return ['success' => false, 'message' => 'No subscription resolved.'];
        }

        // BILLING.SUBSCRIPTION.ACTIVATED is a lifecycle/status event — it marks
        // the agreement active and is where we capture subscriber/payment
        // context. It does NOT carry a refundable sale id, so it never completes
        // an order. Order completion is driven exclusively by
        // PAYMENT.SALE.COMPLETED below, which keeps the order transaction id
        // correct regardless of the (non-deterministic) webhook delivery order.
        if ('BILLING.SUBSCRIPTION.ACTIVATED' === $event_type) {
            return $this->handleSubscriptionActivated($subscription_id, $order_id, $resource);
        }

        // PAYMENT.SALE.COMPLETED — the money-movement event. Decide initial vs
        // renewal from order state rather than the event type.
        return $this->handleSaleCompleted($subscription_id, $resource);
    }

    /**
     * Handle payment failure.
     *
     * @param array $context Event context.
     * @return array{success: bool, message: string}
     */
    public function handlePaymentFailed(array $context): array
    {
        $subscription_id = $context['subscription_id'] ?? 0;
        $order_id        = $context['order_id'] ?? 0;
        $resource        = $context['payload'] ?? [];

        if (0 === $subscription_id) {
            return ['success' => false, 'message' => 'No subscription resolved for payment failure.'];
        }

        $reason = $resource['status_change_note'] ?? __('Payment failed at PayPal.', 'arraysubs');

        $this->addSubscriptionPrivateNote($subscription_id, sprintf(
            /* translators: %s: failure reason */
            __('PayPal payment failed: %s', 'arraysubs'),
            $reason
        ));

        // Record the failure against the unpaid renewal order only. PayPal's
        // subscription-level failure events resolve order_id to the initial
        // (already-paid) order via custom_id; failing that would corrupt a
        // completed order. Prefer the pending renewal order and never touch a
        // paid one.
        $fail_order_id = $this->findPendingRenewalOrder($subscription_id);
        if (0 === $fail_order_id && $order_id > 0) {
            $candidate = wc_get_order($order_id);
            if ($candidate instanceof \WC_Order && ! $candidate->is_paid()) {
                $fail_order_id = $order_id;
            }
        }

        if ($fail_order_id > 0) {
            $order = wc_get_order($fail_order_id);
            if ($order instanceof \WC_Order && ! $order->is_paid()) {
                $this->recordPaymentFailure($order, $subscription_id, 'payment_failed', $reason);
                $order_id = $fail_order_id;
            }
        }

        if (! $this->persistCanonicalGatewayMeta($subscription_id, ['_gateway_status' => 'errored'])) {
            return ['success' => false, 'message' => 'PayPal failure status could not be persisted.'];
        }
        $this->emitWebhookAction('arraysubs_gateway_payment_failed', [
            $subscription_id,
            $order_id,
            $this->id,
            $resource,
        ]);

        return ['success' => true, 'message' => 'Payment failure recorded.'];
    }

    /**
     * Handle payment requiring customer action.
     *
     * PayPal handles SCA/3DS internally. This is a no-op.
     *
     * @param array $context Event context.
     * @return array{success: bool, message: string}
     */
    public function handlePaymentRequiresAction(array $context): array
    {
        return ['success' => true, 'message' => 'PayPal handles authentication internally.'];
    }

    /**
     * Handle payment method updated.
     *
     * PayPal does not send card-update style webhooks. Payment method changes
     * require a full re-authorization. This is effectively a no-op for
     * ongoing subscriptions.
     *
     * @param array $context Event context.
     * @return array{success: bool, message: string}
     */
    public function handlePaymentMethodUpdated(array $context): array
    {
        return ['success' => true, 'message' => 'PayPal does not send payment method update webhooks.'];
    }

    /**
     * Handle card expiring notice.
     *
     * PayPal manages the payment source internally. No card expiry
     * notifications are sent.
     *
     * @param array $context Event context.
     * @return array{success: bool, message: string}
     */
    public function handleCardExpiring(array $context): array
    {
        return ['success' => true, 'message' => 'PayPal manages payment sources internally.'];
    }

    /**
     * Handle refund created externally at PayPal.
     *
     * @param array $context Event context.
     * @return array{success: bool, message: string}
     */
    public function handleRefundCreated(array $context): array
    {
        $subscription_id = $context['subscription_id'] ?? 0;
        $order_id        = $context['order_id'] ?? 0;
        $resource        = $context['payload'] ?? [];

        if (0 === $subscription_id) {
            return ['success' => false, 'message' => 'No subscription resolved for refund.'];
        }

        // Check for echo loop — was this refund initiated by us?
        if (TwoWaySyncGuard::wasInitiatedLocally('refund', $subscription_id)) {
            TwoWaySyncGuard::clear('refund', $subscription_id);
            return ['success' => true, 'message' => 'Skipped echo — refund was locally initiated.'];
        }

        $refund_amount = $resource['amount']['total'] ?? ($resource['total_refunded_amount']['value'] ?? '');

        $this->addSubscriptionPrivateNote($subscription_id, sprintf(
            /* translators: %s: refund amount */
            __('External refund received from PayPal: %s', 'arraysubs'),
            $refund_amount
        ));

        // Try to record the refund on the WC order
        if ($order_id > 0) {
            $order = wc_get_order($order_id);
            if ($order instanceof \WC_Order && ! empty($refund_amount)) {
                $order->add_order_note(sprintf(
                    /* translators: %s: refund amount */
                    __('PayPal refund processed externally: %s', 'arraysubs'),
                    $refund_amount
                ));

                // A note alone left the order reading fully paid, so a refund
                // issued in the PayPal dashboard never reached WooCommerce's
                // reports or the customer's account — and could be issued twice.
                ExternalRefundRecorder::record(
                    $this->id,
                    $order,
                    (int) $subscription_id,
                    [
                        'reference' => (string) ($resource['id'] ?? ''),
                        'amount'    => (float) ($resource['amount']['total'] ?? 0),
                        // PayPal reports the running total on a sale, which is a
                        // cumulative figure and must be differenced.
                        'cumulative_amount' => (float) ($resource['total_refunded_amount']['value'] ?? 0),
                        'currency'  => (string) ($resource['amount']['currency'] ?? $order->get_currency()),
                        'reason'    => __('Refunded at PayPal', 'arraysubs'),
                    ]
                );
            }
        }

        $this->emitWebhookAction('arraysubs_gateway_refund_created', [
            $subscription_id,
            $order_id,
            $this->id,
            $resource,
        ]);

        return ['success' => true, 'message' => 'External refund recorded.'];
    }

    /**
     * Handle dispute/chargeback opened.
     *
     * @param array $context Event context.
     * @return array{success: bool, message: string}
     */
    public function handleDisputeCreated(array $context): array
    {
        $subscription_id = $context['subscription_id'] ?? 0;
        $order_id        = $context['order_id'] ?? 0;
        $resource        = $context['payload'] ?? [];

        $dispute_id = $resource['dispute_id'] ?? '';
        $reason     = $resource['reason'] ?? '';

        // A dispute ArraySubs cannot map to a subscription is still a real
        // dispute. Acknowledging it keeps PayPal from retrying the delivery
        // forever and then disabling the endpoint for every other event.
        if (0 === $subscription_id) {
            PaymentLoggingService::logWebhook(
                $this->id,
                'warning',
                sprintf(
                    'PayPal dispute %s could not be matched to a subscription; recorded without one.',
                    sanitize_text_field((string) $dispute_id)
                )
            );
        }

        // Recorded as information, never as a status change. See DisputeRecorder
        // for why moving a paid order out of its paid status stops billing.
        DisputeRecorder::recordOpened(
            $this->id,
            $order_id > 0 ? wc_get_order((int) $order_id) : null,
            (int) $subscription_id,
            [
                'reference' => (string) $dispute_id,
                'reason'    => (string) $reason,
                'amount'    => (string) ($resource['disputed_transactions'][0]['gross_amount']['value'] ?? ''),
                'currency'  => (string) ($resource['disputed_transactions'][0]['gross_amount']['currency_code'] ?? ''),
                'note'      => __('Review it in the PayPal Resolution Center.', 'arraysubs'),
            ]
        );

        $this->emitWebhookAction('arraysubs_gateway_dispute_created', [
            $subscription_id,
            $order_id,
            $this->id,
            $resource,
        ]);

        return ['success' => true, 'message' => 'Dispute logged.'];
    }

    /**
     * Handle dispute resolved.
     *
     * @param array $context Event context.
     * @return array{success: bool, message: string}
     */
    public function handleDisputeResolved(array $context): array
    {
        $subscription_id = $context['subscription_id'] ?? 0;
        $order_id        = $context['order_id'] ?? 0;
        $resource        = $context['payload'] ?? [];

        $dispute_id = $resource['dispute_id'] ?? '';
        $outcome    = $resource['dispute_outcome']['outcome_code'] ?? 'unknown';

        if (0 === $subscription_id) {
            PaymentLoggingService::logWebhook(
                $this->id,
                'warning',
                sprintf(
                    'PayPal dispute resolution %s could not be matched to a subscription; recorded without one.',
                    sanitize_text_field((string) $dispute_id)
                )
            );
        }

        DisputeRecorder::recordResolved(
            $this->id,
            $order_id > 0 ? wc_get_order((int) $order_id) : null,
            (int) $subscription_id,
            [
                'reference' => (string) $dispute_id,
                // PayPal reports the seller's win as RESOLVED_SELLER_FAVOUR.
                'won'       => in_array(
                    (string) $outcome,
                    ['RESOLVED_SELLER_FAVOUR', 'CANCELED_BY_BUYER', 'NONE'],
                    true
                ),
                'status'    => (string) $outcome,
            ]
        );

        $this->emitWebhookAction('arraysubs_gateway_dispute_resolved', [
            $subscription_id,
            $order_id,
            $this->id,
            $resource,
        ]);

        return ['success' => true, 'message' => 'Dispute resolution recorded.'];
    }

    /**
     * Handle external subscription cancellation from PayPal.
     *
     * @param array $context Event context.
     * @return array{success: bool, message: string}
     */
    public function handleSubscriptionCancelled(array $context): array
    {
        $subscription_id = $context['subscription_id'] ?? 0;
        $resource        = $context['payload'] ?? [];

        if (0 === $subscription_id) {
            return ['success' => false, 'message' => 'No subscription resolved for cancellation.'];
        }

        // Check echo loop — was the cancellation initiated by us?
        if (TwoWaySyncGuard::wasInitiatedLocally('cancel', $subscription_id)) {
            TwoWaySyncGuard::clear('cancel', $subscription_id);
            return ['success' => true, 'message' => 'Skipped echo — cancellation was locally initiated.'];
        }

        if (! $this->persistCanonicalGatewayMeta($subscription_id, [
            '_gateway_status'      => 'inactive',
            '_cancellation_source' => 'gateway',
        ])) {
            return ['success' => false, 'message' => 'PayPal cancellation status could not be persisted.'];
        }

        $this->addSubscriptionPrivateNote($subscription_id, __('Subscription cancelled externally at PayPal.', 'arraysubs'));
        $this->emitWebhookAction('arraysubs_gateway_subscription_cancelled', [
            $subscription_id,
            $this->id,
            $resource,
        ]);

        return ['success' => true, 'message' => 'External cancellation processed.'];
    }

    /**
     * Handle subscription suspension (BILLING.SUBSCRIPTION.SUSPENDED).
     *
     * A suspension is a hold — it may be merchant-initiated or follow repeated
     * payment failures. Mark the gateway billing context paused so the renewal
     * pipeline stops auto-charging, without flipping the subscription to the
     * "errored" state used for hard payment failures.
     *
     * Dispatched by name (handle + BillingSubscriptionSuspended) since the raw
     * event type is intentionally not in the normalized event map.
     *
     * @param array $context Event context.
     * @return array{success: bool, message: string}
     */
    public function handleBillingSubscriptionSuspended(array $context): array
    {
        $subscription_id = $context['subscription_id'] ?? 0;

        if (0 === $subscription_id) {
            return ['success' => false, 'message' => 'No subscription resolved for suspension.'];
        }

        if (! $this->persistCanonicalGatewayMeta($subscription_id, ['_gateway_status' => 'paused'])) {
            return ['success' => false, 'message' => 'PayPal suspension status could not be persisted.'];
        }

        // ArraySubs suspended this subscription itself, so PayPal is echoing our
        // own action back. Recording the status is right; treating it as a
        // customer-initiated pause would double-count the pause and fight the
        // scheduled resume.
        if (TwoWaySyncGuard::wasInitiatedLocally('pause', $subscription_id)) {
            return ['success' => true, 'message' => 'Locally initiated suspension acknowledged.'];
        }

        $this->addSubscriptionPrivateNote(
            $subscription_id,
            __('PayPal subscription suspended. Automatic renewals are on hold until it is reactivated.', 'arraysubs')
        );

        /**
         * Fires when a provider suspended billing without ArraySubs asking.
         *
         * @param int    $subscription_id Subscription post ID.
         * @param string $gateway_slug    Canonical gateway slug.
         */
        do_action('arraysubs_gateway_billing_suspended_externally', $subscription_id, $this->id);

        return ['success' => true, 'message' => 'Suspension recorded.'];
    }
}
