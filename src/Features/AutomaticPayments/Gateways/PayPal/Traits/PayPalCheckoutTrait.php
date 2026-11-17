<?php

/**
 * Pay Pal Checkout Trait
 *
 * Split from PayPalGateway.php — verbatim method moves only, no logic changes.
 *
 * @package ArraySubs\Features\AutomaticPayments\Gateways\PayPal\Traits
 */

namespace ArraySubs\Features\AutomaticPayments\Gateways\PayPal\Traits;

defined('ABSPATH') || exit;

use ArraySubs\Supports\GatewayMetaStore;
use ArraySubs\Supports\ActionScheduler;
use ArraySubs\Features\AutomaticPayments\Services\PaymentMetaNormalizer;
use ArraySubs\Features\AutomaticPayments\Services\ProviderPaymentCompletion;

trait PayPalCheckoutTrait
{
    /**
     * Process PayPal checkout while holding the per-order setup mutex.
     *
     * @param \WC_Order $order Fresh order.
     * @return array
     */
    private function processSubscriptionPaymentUnderLock(\WC_Order $order): array
    {
        $subscription_ids = $this->getSubscriptionsForOrder($order);

        if (empty($subscription_ids)) {
            wc_add_notice(__('No subscription found for this order.', 'arraysubs'), 'error');
            return ['result' => 'failure'];
        }

        $subscription_id = $subscription_ids[0];
        $subscription    = arraysubs_get_subscription($subscription_id);

        if (! $subscription instanceof \WP_Post) {
            wc_add_notice(__('Invalid subscription.', 'arraysubs'), 'error');
            return ['result' => 'failure'];
        }

        $stored_remote_id = (string) $order->get_meta('_gateway_session_id', true);
        if (1 === preg_match('/^I-[A-Za-z0-9_-]+$/', $stored_remote_id)) {
            $remote = $this->getApi()->getSubscription($stored_remote_id);

            if (
                ! is_wp_error($remote)
                && $this->paypalCheckoutObjectMatches(
                    $remote,
                    $order,
                    $subscription_id,
                    $stored_remote_id
                )
            ) {
                $approve_url = $this->extractPayPalApprovalUrl($remote);

                if ('' !== $approve_url) {
                    if (!$this->persistCanonicalGatewayMeta(
                        $subscription_id,
                        [self::META_PAYPAL_SUBSCRIPTION_ID => $stored_remote_id]
                    )) {
                        wc_add_notice(__('Payment setup could not be saved. Please try again.', 'arraysubs'), 'error');
                        return ['result' => 'failure'];
                    }

                    return ['result' => 'success', 'redirect' => $approve_url];
                }
            }

            // An unresolved recovery reference is never permission to create
            // another provider-owned recurring agreement.
            wc_add_notice(__('The existing PayPal payment setup could not be verified. Please contact support before retrying.', 'arraysubs'), 'error');
            return ['result' => 'failure'];
        }

        // Get or create the PayPal Billing Plan for this subscription product.
        $plan_id = $this->getOrCreatePayPalPlan($order, $subscription);

        if (is_wp_error($plan_id)) {
            $this->log('error', 'PayPal plan creation failed: ' . $plan_id->get_error_message());
            wc_add_notice(__('Payment setup failed. Please try again.', 'arraysubs'), 'error');
            return ['result' => 'failure'];
        }

        // Store plan ID on subscription
        if (! $this->persistCanonicalGatewayMeta($subscription_id, [self::META_PAYPAL_PLAN_ID => $plan_id])) {
            wc_add_notice(__('Payment setup could not be saved. Please try again.', 'arraysubs'), 'error');
            return ['result' => 'failure'];
        }

        // Create PayPal Subscription
        $return_url  = $this->get_return_url($order);
        $cancel_url  = wc_get_checkout_url();
        $custom_data = wp_json_encode([
            'order_id'        => $order->get_id(),
            'subscription_id' => $subscription_id,
            'site_key'        => substr(hash('sha256', arraysubs_get_site_identity_key()), 0, 16),
        ]);

        // custom_id is capped at 127 chars by PayPal; our JSON payload is far
        // shorter, but guard defensively.
        $custom_data = substr($custom_data, 0, 127);

        // The plan's regular price is the PER-UNIT price (ArraySubs stores
        // `_recurring_amount` per unit and multiplies by `_quantity` when it
        // builds a renewal order), so PayPal is told the quantity and does the
        // same multiplication. Getting this wrong strands every renewal: the
        // completion gate compares PayPal's amount to the order total exactly.
        $quantity = max(1, (int) get_post_meta($subscription_id, '_quantity', true));

        // Recurring shipping is a subscription-level amount PayPal adds to every
        // cycle's total, not something folded into the unit price — folding it in
        // would make the plan's price wrong for every other purpose, including
        // plan reuse across customers who ship to different places.
        $shipping = $this->resolvePayPalRecurringShipping($order, $subscription_id);

        $subscription_payload = [
            'plan_id'             => $plan_id,
            'quantity'            => (string) $quantity,
            'custom_id'           => $custom_data,
            'application_context' => [
                'brand_name'          => get_bloginfo('name'),
                'return_url'          => $return_url,
                'cancel_url'          => $cancel_url,
                // With shipping to charge, PayPal is given the address so it does
                // not ask the customer for one it would then ignore.
                'shipping_preference' => $shipping['amount'] > 0 ? 'SET_PROVIDED_ADDRESS' : 'NO_SHIPPING',
                'user_action'         => 'SUBSCRIBE_NOW',
            ],
        ];

        if ($shipping['amount'] > 0) {
            $subscription_payload['shipping_amount'] = [
                'currency_code' => $order->get_currency(),
                'value'         => $this->formatAmount($shipping['amount'], $order->get_currency()),
            ];
        }

        // Pre-fill subscriber details so PayPal can skip data entry and so the
        // email is reliably available for context capture.
        $subscriber = [];
        $given_name = $order->get_billing_first_name();
        $surname    = $order->get_billing_last_name();
        if ('' !== $given_name || '' !== $surname) {
            $subscriber['name'] = array_filter([
                'given_name' => $given_name,
                'surname'    => $surname,
            ]);
        }
        $billing_email = $order->get_billing_email();
        if (is_email($billing_email)) {
            $subscriber['email_address'] = $billing_email;
        }
        if ($shipping['amount'] > 0 && ! empty($shipping['address'])) {
            $subscriber['shipping_address'] = $shipping['address'];
        }

        if (! empty($subscriber)) {
            $subscription_payload['subscriber'] = $subscriber;
        }

        $paypal_sub = $this->getApi()->createSubscription($subscription_payload);

        if (is_wp_error($paypal_sub)) {
            $this->log('error', 'PayPal subscription creation failed: ' . $paypal_sub->get_error_message());
            wc_add_notice(__('Payment setup failed. Please try again.', 'arraysubs'), 'error');
            return ['result' => 'failure'];
        }

        $paypal_subscription_id = (string) ($paypal_sub['id'] ?? '');
        $approve_url            = $this->extractPayPalApprovalUrl($paypal_sub);

        if (1 !== preg_match('/^I-[A-Za-z0-9_-]+$/', $paypal_subscription_id)) {
            $this->log('error', 'PayPal subscription response missing a valid subscription ID');
            wc_add_notice(__('Payment setup failed. Please try again.', 'arraysubs'), 'error');
            return ['result' => 'failure'];
        }

        // Persist the recovery reference immediately after provider creation,
        // before validating non-essential response fields. A retry can then
        // reconcile this exact object instead of creating another agreement.
        $order->update_meta_data('_gateway_session_id', $paypal_subscription_id);
        $order->save();
        if (! hash_equals($paypal_subscription_id, (string) $order->get_meta('_gateway_session_id', true))) {
            $this->getApi()->cancelSubscription(
                $paypal_subscription_id,
                __('Local checkout recovery reference could not be saved.', 'arraysubs')
            );
            wc_add_notice(__('Payment setup could not be saved. Please try again.', 'arraysubs'), 'error');
            return ['result' => 'failure'];
        }

        if ('' === $approve_url) {
            $this->log('error', 'PayPal subscription response missing approval link');
            wc_add_notice(__('Payment setup failed. Please try again.', 'arraysubs'), 'error');
            return ['result' => 'failure'];
        }

        // Persist the remote binding only after its recovery reference exists
        // on the order. If the subscription write fails, the remote object can
        // still be reconciled without creating a second PayPal subscription.
        if (! $this->persistCanonicalGatewayMeta(
            $subscription_id,
            [self::META_PAYPAL_SUBSCRIPTION_ID => $paypal_subscription_id]
        )) {
            wc_add_notice(__('Payment setup could not be saved. Please try again.', 'arraysubs'), 'error');
            return ['result' => 'failure'];
        }

        $this->log('info', sprintf(
            'PayPal subscription %s created for order %d, subscription %d',
            $paypal_subscription_id,
            $order->get_id(),
            $subscription_id
        ));

        // Redirect customer to PayPal for approval
        return [
            'result'   => 'success',
            'redirect' => $approve_url,
        ];
    }

    /**
     * Verify a stored PayPal setup object against its exact local order.
     *
     * @param array     $remote          PayPal subscription response.
     * @param \WC_Order $order           Checkout order.
     * @param int       $subscription_id Subscription ID.
     * @param string    $expected_remote_id Exact stored provider ID.
     * @return bool
     */
    private function paypalCheckoutObjectMatches(
        array $remote,
        \WC_Order $order,
        int $subscription_id,
        string $expected_remote_id
    ): bool {
        $custom = json_decode((string) ($remote['custom_id'] ?? ''), true);
        $remote_id = (string) ($remote['id'] ?? '');
        $stored_plan_id = (string) get_post_meta($subscription_id, self::META_PAYPAL_PLAN_ID, true);
        $remote_plan_id = (string) ($remote['plan_id'] ?? '');
        $remote_email   = sanitize_email((string) ($remote['subscriber']['email_address'] ?? ''));
        $order_email    = sanitize_email((string) $order->get_billing_email());

        return is_array($custom)
            && '' !== $remote_id
            && hash_equals($expected_remote_id, $remote_id)
            && (int) ($custom['order_id'] ?? 0) === $order->get_id()
            && (int) ($custom['subscription_id'] ?? 0) === $subscription_id
            && hash_equals(
                substr(hash('sha256', arraysubs_get_site_identity_key()), 0, 16),
                (string) ($custom['site_key'] ?? '')
            )
            && ('' === $stored_plan_id || hash_equals($stored_plan_id, $remote_plan_id))
            && ('' === $remote_email || hash_equals(strtolower($order_email), strtolower($remote_email)));
    }

    /**
     * Get the PayPal approval URL from a represented subscription.
     *
     * @param array $remote PayPal subscription response.
     * @return string
     */
    private function extractPayPalApprovalUrl(array $remote): string
    {
        foreach (($remote['links'] ?? []) as $link) {
            if ('approve' === ($link['rel'] ?? '')) {
                return esc_url_raw((string) ($link['href'] ?? ''));
            }
        }

        return '';
    }

    /**
     * Process standard (non-subscription) payment.
     *
     * Non-subscription orders are not supported by this gateway.
     * Uses standard WC order flow — redirect to PayPal for one-time payment.
     *
     * @param \WC_Order $order The order.
     * @return array WC process_payment result.
     */
    protected function processStandardPayment(\WC_Order $order): array
    {
        wc_add_notice(__('PayPal (ArraySubs) only supports subscription products.', 'arraysubs'), 'error');
        return ['result' => 'failure'];
    }

    /**
     * Confirm and complete the order when the customer returns from PayPal.
     *
     * Runs on the order-received page so a slow or missed
     * PAYMENT.SALE.COMPLETED webhook does not leave the order stuck pending.
     * Idempotent: bails when the order is already paid and only completes once
     * PayPal reports an active subscription with a settled transaction.
     *
     * @param int $order_id The WC order ID.
     * @return void
     */
    public function confirmOrderOnReturn($order_id): void
    {
        $order = wc_get_order((int) $order_id);

        if (! $order instanceof \WC_Order) {
            return;
        }

        if ($order->get_payment_method() !== $this->id || $order->is_paid()) {
            return;
        }

        $subscription_ids = $this->getSubscriptionsForOrder($order);
        if (empty($subscription_ids)) {
            return;
        }

        $subscription_id = (int) $subscription_ids[0];
        if (!ActionScheduler::acquireLock(ActionScheduler::HOOK_SUBSCRIPTION_MUTATION, [$subscription_id])) {
            return;
        }

        try {
            $this->confirmOrderOnReturnUnderLock($order, $subscription_id);
        } finally {
            ActionScheduler::releaseLock(ActionScheduler::HOOK_SUBSCRIPTION_MUTATION, [$subscription_id]);
        }
    }

    /**
     * Confirm a PayPal checkout while the lifecycle mutex is held.
     *
     * @param \WC_Order $order           Initial checkout order.
     * @param int       $subscription_id Local subscription ID.
     * @return void
     */
    private function confirmOrderOnReturnUnderLock(\WC_Order $order, int $subscription_id): void
    {
        clean_post_cache($subscription_id);
        wp_cache_delete($subscription_id, 'post_meta');
        if (
            GatewayMetaStore::isDetached($subscription_id)
            || '1' === (string) get_post_meta($subscription_id, '_waiting_cancellation', true)
            || !in_array(
                (string) get_post_status($subscription_id),
                ['arraysubs-pending', 'arraysubs-active', 'arraysubs-trial'],
                true
            )
        ) {
            return;
        }

        $paypal_sub_id = (string) get_post_meta($subscription_id, self::META_PAYPAL_SUBSCRIPTION_ID, true);
        if ('' === $paypal_sub_id) {
            return;
        }

        $sub = $this->getApi()->getSubscription($paypal_sub_id);
        if (is_wp_error($sub)) {
            $this->log('warning', 'PayPal return confirmation: failed to fetch subscription ' . $paypal_sub_id);
            return;
        }

        $status = strtoupper((string) ($sub['status'] ?? ''));
        if (in_array($status, ['ACTIVE', 'APPROVED'], true)) {
            if ('' === (string) get_post_meta($subscription_id, '_gateway_customer_id', true)) {
                $this->capturePaymentContext($order, $subscription_id);
            }
        }

        if ('ACTIVE' === $status) {
            $persisted = $this->persistGatewayMeta($subscription_id, ['_gateway_status' => 'active']);
            if (is_wp_error($persisted)) {
                return;
            }
            $this->syncNextPaymentDate($subscription_id, $sub);
        }

        if ((float) $order->get_total() <= 0) {
            return;
        }

        $last_payment = $sub['billing_info']['last_payment'] ?? [];
        if (empty($last_payment)) {
            return;
        }

        $sale = $this->fetchLatestSale($paypal_sub_id);
        if (empty($sale)) {
            return;
        }

        $sale_id    = (string) ($sale['id'] ?? '');
        $completion = $this->completeProviderSale(
            $subscription_id,
            $order,
            $sale,
            'initial',
            $paypal_sub_id,
            $sub
        );
        if (empty($completion['completed'])) {
            return;
        }

        $this->persistOrderGatewayMeta($order, ['_last_gateway_transaction_id' => $sale_id]);
        $persisted = $this->persistGatewayMeta($subscription_id, ['_last_gateway_transaction_id' => $sale_id]);
        if (is_wp_error($persisted)) {
            $this->log(
                'error',
                sprintf(
                    'PayPal initial charge completed, but gateway transaction metadata failed for subscription %1$d (%2$s).',
                    $subscription_id,
                    sanitize_key($persisted->get_error_code())
                )
            );
            do_action(
                'arraysubs_gateway_context_persist_failed',
                $subscription_id,
                $order->get_id(),
                $persisted
            );
        }

        $this->addSubscriptionPrivateNote(
            $subscription_id,
            sprintf(
                /* translators: %s: sale/transaction ID */
                __('PayPal initial payment confirmed on return (Sale: %s).', 'arraysubs'),
                $sale_id
            )
        );
        $this->log(
            'info',
            sprintf(
                'PayPal order %d completed via return confirmation (sale: %s)',
                $order->get_id(),
                $sale_id
            )
        );
    }

    /**
     * Fetch the most recent completed sale for a PayPal subscription.
     *
     * @param string $paypal_sub_id PayPal subscription ID.
     * @return array Completed sale evidence, or an empty array.
     */
    private function fetchLatestSale(string $paypal_sub_id): array
    {
        $end   = time() + HOUR_IN_SECONDS;
        $start = $end - (35 * DAY_IN_SECONDS);

        $result = $this->getApi()->getSubscriptionTransactions(
            $paypal_sub_id,
            gmdate('Y-m-d\TH:i:s\Z', $start),
            gmdate('Y-m-d\TH:i:s\Z', $end)
        );

        if (is_wp_error($result)) {
            return [];
        }

        $transactions = $result['transactions'] ?? [];
        if (! is_array($transactions) || empty($transactions)) {
            return [];
        }

        // Walk from the most recent; return the first completed transaction id.
        foreach (array_reverse($transactions) as $txn) {
            if (! is_array($txn)) {
                continue;
            }
            $status = strtoupper((string) ($txn['status'] ?? ''));
            if (('COMPLETED' === $status || 'PARTIALLY_REFUNDED' === $status) && ! empty($txn['id'])) {
                return $txn;
            }
        }

        return [];
    }

    /**
     * Complete one exact PayPal sale through the shared provider boundary.
     *
     * @param int       $subscription_id Local subscription ID.
     * @param \WC_Order $order           Exact local order.
     * @param array     $sale            PayPal sale/transaction evidence.
     * @param string    $order_type      Initial or renewal.
     * @param string    $paypal_sub_id   Exact PayPal subscription ID when already fetched.
     * @param array     $paypal_sub      PayPal subscription representation when already fetched.
     * @return array
     */
    private function completeProviderSale(
        int $subscription_id,
        \WC_Order $order,
        array $sale,
        string $order_type,
        string $paypal_sub_id = '',
        array $paypal_sub = []
    ): array {
        $sale_status = strtoupper((string) ($sale['status'] ?? $sale['state'] ?? ''));
        $paypal_sub_id = '' !== $paypal_sub_id
            ? $paypal_sub_id
            : (string) ($sale['billing_agreement_id'] ?? '');
        $stored_sub_id = (string) get_post_meta(
            $subscription_id,
            self::META_PAYPAL_SUBSCRIPTION_ID,
            true
        );

        if (
            !in_array($sale_status, ['COMPLETED', 'PARTIALLY_REFUNDED'], true)
            || '' === $paypal_sub_id
            || '' === $stored_sub_id
            || !hash_equals($stored_sub_id, $paypal_sub_id)
        ) {
            return [
                'success'        => false,
                'completed'      => false,
                'transaction_id' => '',
                'error_code'     => 'provider_payment_binding_invalid',
            ];
        }

        if (empty($paypal_sub)) {
            $remote = $this->getApi()->getSubscription($paypal_sub_id);
            if (is_wp_error($remote) || !is_array($remote)) {
                return [
                    'success'        => false,
                    'completed'      => false,
                    'transaction_id' => '',
                    'error_code'     => 'provider_payment_remote_context_unavailable',
                ];
            }
            $paypal_sub = $remote;
        }

        $custom = json_decode((string) ($paypal_sub['custom_id'] ?? ''), true);
        if (
            !is_array($custom)
            || (int) ($custom['order_id'] ?? 0) !== PaymentMetaNormalizer::findOrderForSubscription(
                $subscription_id,
                'initial'
            )
            || (int) ($custom['subscription_id'] ?? 0) !== $subscription_id
            || !hash_equals(
                substr(hash('sha256', arraysubs_get_site_identity_key()), 0, 16),
                (string) ($custom['site_key'] ?? '')
            )
        ) {
            return [
                'success'        => false,
                'completed'      => false,
                'transaction_id' => '',
                'error_code'     => 'provider_payment_site_binding_invalid',
            ];
        }

        $subscriber = is_array($paypal_sub['subscriber'] ?? null)
            ? $paypal_sub['subscriber']
            : [];
        $remote_customer = (string) (
            $subscriber['payer_id']
            ?? $subscriber['email_address']
            ?? ''
        );
        $sale_total = $this->extractSaleTotal($sale);

        return ProviderPaymentCompletion::complete(
            $subscription_id,
            $order,
            [
                'transaction_id'                => (string) ($sale['id'] ?? ''),
                'order_id'                      => $order->get_id(),
                'subscription_id'               => $subscription_id,
                'order_type'                    => sanitize_key($order_type),
                'allowed_order_gateways'        => [$this->id],
                'allowed_subscription_gateways' => [$this->id],
                'site_url'                      => arraysubs_get_site_identity_url(),
                'amount'                        => $sale_total['amount'],
                'currency'                      => $sale_total['currency'],
                'remote_customer_id'            => $remote_customer,
                'remote_binding_key'            => self::META_PAYPAL_SUBSCRIPTION_ID,
                'remote_binding_value'          => $paypal_sub_id,
            ]
        );
    }

    /**
     * Normalize the two signed PayPal sale amount representations.
     *
     * PAYMENT.SALE.COMPLETED uses the v1 amount shape, while the subscription
     * transactions endpoint returns amount_with_breakdown.gross_amount.
     * Completion fails closed when neither exact representation is present.
     *
     * @param array $sale PayPal sale or subscription transaction.
     * @return array{amount: string, currency: string}
     */
    private function extractSaleTotal(array $sale): array
    {
        $v1_amount = is_array($sale['amount'] ?? null) ? $sale['amount'] : [];
        $gross     = is_array($sale['amount_with_breakdown']['gross_amount'] ?? null)
            ? $sale['amount_with_breakdown']['gross_amount']
            : [];

        return [
            'amount'   => (string) ($v1_amount['total'] ?? $gross['value'] ?? ''),
            'currency' => strtoupper((string) ($v1_amount['currency'] ?? $gross['currency_code'] ?? '')),
        ];
    }
}
