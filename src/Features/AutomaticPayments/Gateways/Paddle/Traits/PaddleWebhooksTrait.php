<?php

/**
 * Paddle Webhooks Trait
 *
 * Split from PaddleGateway.php — verbatim method moves only, no logic changes.
 *
 * @package ArraySubs\Features\AutomaticPayments\Gateways\Paddle\Traits
 */

namespace ArraySubs\Features\AutomaticPayments\Gateways\Paddle\Traits;

defined('ABSPATH') || exit;

use ArraySubs\Features\AutomaticPayments\Services\PaymentMetaNormalizer;
use ArraySubs\Features\AutomaticPayments\Services\PaymentLoggingService;
use ArraySubs\Features\AutomaticPayments\Services\RemoteCancellationRetry;
use ArraySubs\Features\AutomaticPayments\Services\TwoWaySyncGuard;
use ArraySubs\Features\RecurringBilling\Services\RenewalScheduler;
use ArraySubs\Supports\ActionScheduler;
use ArraySubs\Supports\GatewayMetaStore;
use ArraySubs\Supports\GatewayRemoteCancellation;

trait PaddleWebhooksTrait
{
    /**
     * Format stored payment method for UI display.
     *
     * @param int $subscription_id The subscription ID.
     * @return array{gateway: string, title: string, brand: string, last4: string, expiry: string, is_expired: bool, can_update: bool, update_url: string, update_type: string}
     */
    public function formatPaymentMethodForDisplay(int $subscription_id): array
    {
        $meta = $this->getGatewayMeta($subscription_id);

        // The checkout transaction/session exists before the customer pays.
        // Only a remote Paddle subscription stored in the canonical binding
        // field represents a reusable billing authorization.
        if ('' === trim((string) $meta['payment_method_id'])) {
            return [];
        }

        $brand = $meta['brand'] ? ucfirst(strtolower($meta['brand'])) : '';
        $last4 = $meta['last4'];
        $type  = $meta['payment_method_type'] ?: __('Paddle', 'arraysubs');

        if (! empty($brand) && ! empty($last4)) {
            $title = sprintf(
                /* translators: 1: card brand, 2: last 4 digits */
                __('%1$s ending in %2$s', 'arraysubs'),
                $brand,
                $last4
            );
        } elseif (! empty($last4)) {
            $title = sprintf(
                /* translators: %s: last 4 digits */
                __('Card ending in %s', 'arraysubs'),
                $last4
            );
        } else {
            $title = sprintf(
                /* translators: %s: payment method type */
                __('Paddle (%s)', 'arraysubs'),
                $type
            );
        }

        return [
            'gateway'     => $this->id,
            'title'       => $title,
            'brand'       => $brand,
            'last4'       => $last4,
            'expiry'      => '',
            'is_expired'  => false,
            'can_update'  => true,
            'update_url'  => '',
            'update_type' => 'portal',
        ];
    }

    /**
     * Get the Paddle Customer Portal URL for payment method updates.
     *
     * @param int   $subscription_id The subscription ID.
     * @param array $context         Update context.
     * @return array{success: bool, type: string, url: string, message: string, raw: array}
     */
    public function getPaymentMethodUpdateMechanism(int $subscription_id, array $context = []): array
    {
        $customer_id = get_post_meta($subscription_id, '_gateway_customer_id', true);

        if (empty($customer_id)) {
            return [
                'success' => false,
                'type'    => 'portal',
                'url'     => '',
                'message' => __('No Paddle customer ID found.', 'arraysubs'),
                'raw'     => [],
            ];
        }

        $result = $this->getApi()->createPortalSession($customer_id);

        if (is_wp_error($result)) {
            return [
                'success' => false,
                'type'    => 'portal',
                'url'     => '',
                'message' => $result->get_error_message(),
                'raw'     => [],
            ];
        }

        $portal_url = $result['urls']['general']['overview'] ?? ($result['url'] ?? '');

        return [
            'success' => true,
            'type'    => 'portal',
            'url'     => $portal_url,
            'message' => __('Paddle customer portal session created.', 'arraysubs'),
            'raw'     => $result,
        ];
    }

    /**
     * Verify the Paddle webhook signature.
     *
     * @param \WP_REST_Request $request The incoming request.
     * @return bool
     */
    public function verifyWebhookSignature(\WP_REST_Request $request): bool
    {
        $this->verified_webhook_body_hash = '';
        $webhook_secret = $this->get_option('webhook_secret', '');

        if (empty($webhook_secret)) {
            $this->log('error', 'Paddle webhook secret not configured.');
            return false;
        }

        $signature = $request->get_header('Paddle-Signature');

        if (empty($signature)) {
            $this->log('error', 'Missing Paddle-Signature header.');
            return false;
        }

        $raw_body = $request->get_body();
        $result   = $this->getApi()->verifyWebhookSignature($raw_body, $signature, $webhook_secret);

        if (! $result['valid']) {
            $this->log('error', 'Paddle webhook signature verification failed: ' . $result['error']);
            return false;
        }

        $this->verified_webhook_body_hash = hash('sha256', $raw_body);

        return true;
    }

    /**
     * Parse raw Paddle webhook payload into normalized structure.
     *
     * @param \WP_REST_Request $request The incoming request.
     * @return array{success: bool, gateway_event_id: string, gateway_event_type: string, normalized_event_type: string, occurred_at: int, payload: array, raw_body: string}
     */
    public function parseWebhook(\WP_REST_Request $request): array
    {
        $raw_body = $request->get_body();
        $data     = json_decode($raw_body, true);

        if (
            empty($data)
            || ! is_array($data)
            || ! is_string($data['event_id'] ?? null)
            || '' === trim($data['event_id'])
            || ! is_string($data['event_type'] ?? null)
            || '' === trim($data['event_type'])
            || ! is_array($data['data'] ?? null)
            || (
                str_starts_with((string) $data['event_type'], 'transaction.')
                && (
                    ! is_string($data['data']['id'] ?? null)
                    || '' === trim($data['data']['id'])
                )
            )
        ) {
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

        $event_type  = $data['event_type'] ?? '';
        $event_id    = $data['event_id'] ?? '';
        $occurred_at = $this->parseEventTimestamp($data['occurred_at'] ?? null);
        $payload     = $data['data'] ?? [];

        if (0 === $occurred_at) {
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

        $normalized_event_type = $this->normalizeEventType($event_type);

        if (
            'transaction.completed' === $event_type
            && self::ORIGIN_PAYMENT_METHOD_CHANGE === ($payload['origin'] ?? '')
        ) {
            $normalized_event_type = self::EVENT_PAYMENT_METHOD_UPDATED;
        }

        return [
            'success'              => true,
            'gateway_event_id'     => $event_id,
            'gateway_event_type'   => $event_type,
            'normalized_event_type' => $normalized_event_type,
            'occurred_at'          => $occurred_at,
            'payload'              => $payload,
            'raw_body'             => $raw_body,
        ];
    }

    /**
     * Parse Paddle's RFC3339 event time without losing fractional precision.
     *
     * Paddle can deliver different events within the same Unix second and
     * does not guarantee delivery order. A seconds-only watermark therefore
     * cannot reliably reject an older same-second schedule mutation.
     *
     * @param mixed $occurred_at Raw occurred_at value.
     * @return int Unix timestamp in nanoseconds, or zero when invalid.
     */
    private function parseEventTimestamp($occurred_at): int
    {
        if (
            ! is_string($occurred_at)
            || ! preg_match(
                '/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(?:\.(\d{1,9}))?(Z|[+-]\d{2}:\d{2})$/D',
                trim($occurred_at),
                $matches
            )
        ) {
            return 0;
        }

        $year            = (int) $matches[1];
        $month           = (int) $matches[2];
        $day             = (int) $matches[3];
        $hour            = (int) $matches[4];
        $minute          = (int) $matches[5];
        $second          = (int) $matches[6];
        $fraction        = (string) ($matches[7] ?? '');
        $timezone        = (string) $matches[8];
        $timezone_hour   = 'Z' === $timezone ? 0 : (int) substr($timezone, 1, 2);
        $timezone_minute = 'Z' === $timezone ? 0 : (int) substr($timezone, 4, 2);

        if (
            ! checkdate($month, $day, $year)
            || $hour > 23
            || $minute > 59
            || $second > 59
            || $timezone_hour > 23
            || $timezone_minute > 59
        ) {
            return 0;
        }

        try {
            $event_time = new \DateTimeImmutable(
                sprintf(
                    '%04d-%02d-%02dT%02d:%02d:%02d%s',
                    $year,
                    $month,
                    $day,
                    $hour,
                    $minute,
                    $second,
                    $timezone
                )
            );
        } catch (\Exception $exception) {
            return 0;
        }

        $parse_errors = \DateTimeImmutable::getLastErrors();
        if (
            is_array($parse_errors)
            && ($parse_errors['warning_count'] > 0 || $parse_errors['error_count'] > 0)
        ) {
            return 0;
        }

        $seconds = (int) $event_time->format('U');

        if ($seconds <= 0) {
            return 0;
        }

        $nanoseconds = (int) str_pad($fraction, 9, '0');

        if ($seconds > intdiv(PHP_INT_MAX - $nanoseconds, 1000000000)) {
            return 0;
        }

        return ($seconds * 1000000000) + $nanoseconds;
    }

    /**
     * Resolve subscription, order, and customer IDs from a Paddle webhook.
     *
     * @param array $parsed_webhook Output from parseWebhook().
     * @return array{subscription_id: int, order_id: int, customer_id: int}
     */
    public function resolveEntityIds(array $parsed_webhook): array
    {
        $payload = $parsed_webhook['payload'] ?? [];
        $result  = [
            'subscription_id' => 0,
            'order_id'        => 0,
            'customer_id'     => 0,
        ];

        $event_type = (string) ($parsed_webhook['gateway_event_type'] ?? '');

        // Adjustment payloads do not carry transaction custom_data. Resolve a
        // one-time plan-switch refund through its exact transaction and unique
        // signed local order before the generic subscription path.
        if (str_starts_with($event_type, 'adjustment.')) {
            $adjustment_entities = $this->resolvePaddlePlanSwitchAdjustmentEntityIds(
                $payload
            );
            if ($adjustment_entities['order_id'] > 0) {
                return $adjustment_entities;
            }
        }

        // 1. Try custom_data first (set during checkout)
        $custom_data = $payload['custom_data'] ?? [];

        if (
            is_array($custom_data)
            && 'plan_switch' === (string) ($custom_data['order_type'] ?? '')
        ) {
            return $this->resolvePaddlePlanSwitchEntityIds($payload);
        }

        if (! empty($custom_data['subscription_id'])) {
            $result['subscription_id'] = (int) $custom_data['subscription_id'];
        }

        if (! empty($custom_data['order_id'])) {
            $result['order_id'] = (int) $custom_data['order_id'];
        }

        // 2. Try to resolve via Paddle subscription ID
        $paddle_sub_id = $payload['subscription_id'] ?? ($payload['id'] ?? '');
        // For subscription.* events, the data IS the subscription object
        if (str_starts_with($event_type, 'subscription.') && empty($paddle_sub_id)) {
            $paddle_sub_id = $payload['id'] ?? '';
        }

        if (! empty($paddle_sub_id) && 0 === $result['subscription_id']) {
            $result['subscription_id'] = $this->findSubscriptionByPaddleId($paddle_sub_id);
        }

        // 3. Cross-resolve: subscription → order or order → subscription
        if ($result['subscription_id'] > 0 && 0 === $result['order_id']) {
            $result['order_id'] = PaymentMetaNormalizer::findOrderForSubscription($result['subscription_id']);
        }

        if ($result['order_id'] > 0 && 0 === $result['subscription_id']) {
            $sub_ids = PaymentMetaNormalizer::findSubscriptionIdsForOrder($result['order_id']);
            if (1 === count($sub_ids)) {
                $result['subscription_id'] = (int) $sub_ids[0];
            }
        }

        // 4. Resolve WP customer user ID
        if ($result['subscription_id'] > 0) {
            $wp_customer_id = get_post_meta($result['subscription_id'], '_customer_id', true);
            if ($wp_customer_id) {
                $result['customer_id'] = (int) $wp_customer_id;
            }

            $remote_id      = (string) ($payload['subscription_id'] ?? '');
            if (str_starts_with($event_type, 'subscription.')) {
                $remote_id = (string) ($payload['id'] ?? '');
            }

            $stored_remote  = (string) get_post_meta($result['subscription_id'], self::META_PADDLE_SUBSCRIPTION_ID, true);
            $stored_gateway = sanitize_key((string) get_post_meta($result['subscription_id'], '_payment_gateway', true));
            $normalized     = (string) ($parsed_webhook['normalized_event_type'] ?? '');
            $accounting     = in_array($normalized, [self::EVENT_REFUND_CREATED, self::EVENT_DISPUTE_CREATED, self::EVENT_DISPUTE_RESOLVED], true);

            // The first signed Paddle events necessarily arrive before the
            // remote subscription ID exists locally. Permit that bootstrap
            // only through the exact checkout transaction/order/customer
            // proof. A temporary provider read failure keeps the candidate
            // IDs so the handler returns failure and Paddle retries; any
            // forged or conflicting field clears the candidate below.
            $bootstrap_transient = false;
            if ('' === $stored_remote && ! $accounting) {
                $bootstrap = $this->bootstrapInitialPaddleBinding(
                    $parsed_webhook,
                    $result['subscription_id'],
                    $result['order_id']
                );

                if (true === $bootstrap) {
                    clean_post_cache($result['subscription_id']);
                    wp_cache_delete($result['subscription_id'], 'post_meta');
                    $stored_remote = (string) get_post_meta(
                        $result['subscription_id'],
                        self::META_PADDLE_SUBSCRIPTION_ID,
                        true
                    );
                } elseif (
                    is_wp_error($bootstrap)
                    && 'paddle_binding_bootstrap_transient' === $bootstrap->get_error_code()
                ) {
                    $bootstrap_transient = true;
                }
            }

            $binding_valid  = '' !== $remote_id
                && '' !== $stored_remote
                && hash_equals($stored_remote, $remote_id)
                && hash_equals(sanitize_key($this->getGatewaySlug()), $stored_gateway);

            if ($bootstrap_transient) {
                $binding_valid = true;
            }

            if ($result['order_id'] > 0) {
                $linked_ids = PaymentMetaNormalizer::findSubscriptionIdsForOrder($result['order_id']);
                $binding_valid = $binding_valid
                    && in_array($result['subscription_id'], $linked_ids, true);
            }

            $remote_customer = (string) ($payload['customer_id'] ?? '');
            $stored_customer = (string) get_post_meta($result['subscription_id'], '_gateway_customer_id', true);
            if (
                $binding_valid
                && '' !== $remote_customer
                && '' !== $stored_customer
                && ! hash_equals($stored_customer, $remote_customer)
            ) {
                $binding_valid = false;
            }

            if (
                (! $binding_valid && ! $accounting)
                || (GatewayMetaStore::isDetached($result['subscription_id']) && ! $accounting)
            ) {
                $result = ['subscription_id' => 0, 'order_id' => 0, 'customer_id' => 0];
            }
        }

        return $result;
    }

    /**
     * Resolve a signed one-time plan-switch transaction to its order only.
     *
     * A plan-switch order is linked to an existing local subscription, but its
     * Paddle transaction is deliberately non-recurring. Returning the linked
     * subscription here would route it through initial-subscription bootstrap
     * and could create or overwrite a provider agreement.
     *
     * @param array $payload Signed Paddle transaction payload.
     * @return array{subscription_id: int, order_id: int, customer_id: int}
     */
    private function resolvePaddlePlanSwitchEntityIds(array $payload): array
    {
        $invalid = ['subscription_id' => 0, 'order_id' => 0, 'customer_id' => 0];
        $custom = is_array($payload['custom_data'] ?? null)
            ? $payload['custom_data']
            : [];
        $order_id = (int) ($custom['order_id'] ?? 0);
        $transaction_id = trim((string) ($payload['id'] ?? ''));
        $order = $order_id > 0 ? $this->reloadOrder($order_id) : null;
        $context = $order instanceof \WC_Order
            ? $this->getPaddlePlanSwitchContext($order, false, true)
            : [];

        if (
            ! $order instanceof \WC_Order
            || empty($context['valid'])
            || 1 !== preg_match('/^txn_[A-Za-z0-9_-]+$/D', $transaction_id)
            || ! $this->orderMatchesPaddleTransaction($order, $transaction_id)
            || ! $this->paddlePlanSwitchCheckoutObjectMatches(
                $payload,
                $order,
                0,
                $context
            )
        ) {
            return $invalid;
        }

        if (
            (int) $order->get_customer_id() <= 0
            || (int) $order->get_customer_id() !== (int) ($context['contract']['customer_id'] ?? 0)
        ) {
            return $invalid;
        }

        return [
            'subscription_id' => 0,
            'order_id'        => $order_id,
            'customer_id'     => (int) $order->get_customer_id(),
        ];
    }

    /**
     * Resolve a plan-switch compensation adjustment through its exact
     * transaction and authenticated local order.
     *
     * @param array $payload Signed Paddle adjustment payload.
     * @return array{subscription_id: int, order_id: int, customer_id: int}
     */
    private function resolvePaddlePlanSwitchAdjustmentEntityIds(array $payload): array
    {
        $invalid = ['subscription_id' => 0, 'order_id' => 0, 'customer_id' => 0];
        $transaction_id = trim((string) ($payload['transaction_id'] ?? ''));
        if (1 !== preg_match('/^txn_[A-Za-z0-9_-]+$/D', $transaction_id)) {
            return $invalid;
        }

        if ('refund' !== sanitize_key((string) ($payload['action'] ?? ''))) {
            return $invalid;
        }

        $orders = $this->findOrdersByPaddleTransaction($transaction_id);
        if (1 !== count($orders)) {
            return $invalid;
        }

        $order = $this->reloadOrder((int) $orders[0]->get_id());
        if (! $order instanceof \WC_Order || ! $this->isPaddlePlanSwitchOrder($order)) {
            return $invalid;
        }

        $context = $this->getPaddlePlanSwitchContext($order, false, true);
        if (
            empty($context['valid'])
            || ! $this->orderMatchesPaddleTransaction($order, $transaction_id)
        ) {
            return $invalid;
        }

        return [
            // Keep generic subscription-refund lifecycle disabled. This is a
            // one-time charge whose approved compensation is finalized by the
            // signed plan-switch recovery boundary.
            'subscription_id' => 0,
            'order_id'        => $order->get_id(),
            'customer_id'     => (int) $order->get_customer_id(),
        ];
    }

    /**
     * Bootstrap the first Paddle remote subscription binding from a signed
     * webhook and an independently fetched exact checkout transaction.
     *
     * custom_data is only an index. The local relation, stored checkout ID,
     * gateway, totals, currency, customer ownership, provider object, and
     * authenticated request body must all agree before any binding is stored.
     *
     * @param array $parsed_webhook Parsed signed webhook.
     * @param int   $subscription_id Local subscription ID.
     * @param int   $order_id        Local initial order ID.
     * @return true|\WP_Error
     */
    private function bootstrapInitialPaddleBinding(
        array $parsed_webhook,
        int $subscription_id,
        int $order_id
    ) {
        $raw_body = (string) ($parsed_webhook['raw_body'] ?? '');
        if (
            '' === $raw_body
            || '' === $this->verified_webhook_body_hash
            || ! hash_equals($this->verified_webhook_body_hash, hash('sha256', $raw_body))
        ) {
            return new \WP_Error('paddle_binding_bootstrap_invalid', __('Webhook authentication context is unavailable.', 'arraysubs'));
        }

        $this->acquireSubscriptionMutationLock($subscription_id);

        try {
            clean_post_cache($subscription_id);
            wp_cache_delete($subscription_id, 'post_meta');

            $stored_remote = (string) get_post_meta(
                $subscription_id,
                self::META_PADDLE_SUBSCRIPTION_ID,
                true
            );
            if ('' !== $stored_remote) {
                return true;
            }

            $subscription = arraysubs_get_subscription($subscription_id);
            $order        = $this->reloadOrder($order_id);
            if (
                ! $subscription instanceof \WP_Post
                || 'arraysubs_data' !== $subscription->post_type
                || ! $order instanceof \WC_Order
                || $this->id !== $order->get_payment_method()
                || GatewayMetaStore::isDetached($subscription_id)
                || ! $this->orderContainsSubscription($order, $subscription_id)
                || PaymentMetaNormalizer::findOrderForSubscription($subscription_id, 'initial') !== $order_id
            ) {
                return new \WP_Error('paddle_binding_bootstrap_invalid', __('Local checkout binding is invalid.', 'arraysubs'));
            }

            $lifecycle = $this->getInitialPaddleLifecycleDisposition($subscription_id);
            if ('invalid' === $lifecycle) {
                return new \WP_Error(
                    'paddle_binding_bootstrap_invalid',
                    __('The local subscription lifecycle cannot accept a Paddle checkout binding.', 'arraysubs')
                );
            }

            $stored_gateway = sanitize_key((string) get_post_meta($subscription_id, '_payment_gateway', true));
            $stored_txn     = (string) $order->get_meta('_paddle_transaction_id', true);
            $payload        = is_array($parsed_webhook['payload'] ?? null)
                ? $parsed_webhook['payload']
                : [];
            $event_type     = (string) ($parsed_webhook['gateway_event_type'] ?? '');
            $event_remote   = str_starts_with($event_type, 'subscription.')
                ? (string) ($payload['id'] ?? '')
                : (string) ($payload['subscription_id'] ?? '');
            $event_txn      = 'transaction.completed' === $event_type
                ? (string) ($payload['id'] ?? '')
                : '';

            if (
                ! hash_equals($this->id, $stored_gateway)
                || 1 !== preg_match('/^txn_[A-Za-z0-9_-]+$/', $stored_txn)
                || 1 !== preg_match('/^sub_[A-Za-z0-9_-]+$/', $event_remote)
                || ('' !== $event_txn && ! hash_equals($stored_txn, $event_txn))
            ) {
                return new \WP_Error('paddle_binding_bootstrap_invalid', __('Provider identifiers do not match checkout.', 'arraysubs'));
            }

            $transaction = $this->getApi()->getTransaction($stored_txn);
            if (is_wp_error($transaction)) {
                return new \WP_Error('paddle_binding_bootstrap_transient', __('Paddle transaction is temporarily unavailable.', 'arraysubs'));
            }

            $custom = is_array($transaction['custom_data'] ?? null)
                ? $transaction['custom_data']
                : [];
            $event_custom = is_array($payload['custom_data'] ?? null)
                ? $payload['custom_data']
                : [];
            $remote_customer = (string) ($transaction['customer_id'] ?? '');
            $remote_sub      = (string) ($transaction['subscription_id'] ?? '');
            $currency        = strtoupper((string) ($transaction['currency_code'] ?? ''));
            $minor_total     = (string) (
                $transaction['details']['totals']['grand_total']
                ?? $transaction['details']['totals']['total']
                ?? ''
            );
            $customer = 1 === preg_match('/^ctm_[A-Za-z0-9_-]+$/', $remote_customer)
                ? $this->getApi()->getCustomer($remote_customer)
                : new \WP_Error('invalid_customer', __('Invalid Paddle customer.', 'arraysubs'));
            $customer_email = ! is_wp_error($customer)
                ? sanitize_email((string) ($customer['email'] ?? ''))
                : '';
            $order_email = sanitize_email((string) $order->get_billing_email());
            $event_customer = (string) ($payload['customer_id'] ?? '');
            $event_currency = strtoupper((string) ($payload['currency_code'] ?? ''));
            $event_total    = (string) (
                $payload['details']['totals']['grand_total']
                ?? $payload['details']['totals']['total']
                ?? ''
            );
            $transaction_evidence = $this->validateInitialPaddlePaymentEvidence(
                $subscription_id,
                $order,
                (array) $transaction,
                false
            );
            $event_evidence = 'transaction.completed' === $event_type
                ? $this->validateInitialPaddlePaymentEvidence(
                    $subscription_id,
                    $order,
                    $payload,
                    true
                )
                : ['valid' => true];

            if (
                empty($transaction_evidence['valid'])
                || empty($event_evidence['valid'])
                || (
                    'transaction.completed' === $event_type
                    && (string) ($transaction_evidence['billing_owner_mode'] ?? '')
                        !== (string) ($event_evidence['billing_owner_mode'] ?? '')
                )
                || ! hash_equals($stored_txn, (string) ($transaction['id'] ?? ''))
                || ! in_array((string) ($transaction['status'] ?? ''), ['ready', 'billed', 'paid', 'completed'], true)
                || ! hash_equals($event_remote, $remote_sub)
                || (int) ($custom['order_id'] ?? 0) !== $order_id
                || (int) ($custom['subscription_id'] ?? 0) !== $subscription_id
                || ! arraysubs_is_this_site_url((string) ($custom['site_url'] ?? ''))
                || ! hash_equals(
                    $this->getCheckoutCreationKey($order_id, $subscription_id),
                    (string) ($custom['checkout_key'] ?? '')
                )
                || (int) ($event_custom['order_id'] ?? 0) !== $order_id
                || (int) ($event_custom['subscription_id'] ?? 0) !== $subscription_id
                || ! arraysubs_is_this_site_url((string) ($event_custom['site_url'] ?? ''))
                || ! hash_equals(
                    (string) ($custom['checkout_key'] ?? ''),
                    (string) ($event_custom['checkout_key'] ?? '')
                )
                || '' === $currency
                || ! hash_equals(strtoupper((string) $order->get_currency()), $currency)
                || '' === $minor_total
                || ! hash_equals(
                    $this->formatAmountForPaddle((string) $order->get_total(), $currency),
                    $minor_total
                )
                || ! $this->paddleInitialEvidenceMatchesCommittedOrder(
                    $order,
                    $transaction
                )
                || '' === $remote_customer
                || ('' !== $event_customer && ! hash_equals($remote_customer, $event_customer))
                || (
                    'transaction.completed' === $event_type
                    && (
                        ! hash_equals($currency, $event_currency)
                        || ! hash_equals($minor_total, $event_total)
                    )
                )
                || '' === $customer_email
                || '' === $order_email
                || ! hash_equals(strtolower($order_email), strtolower($customer_email))
            ) {
                return new \WP_Error('paddle_binding_bootstrap_invalid', __('Paddle checkout proof is invalid.', 'arraysubs'));
            }

            $persisted = GatewayMetaStore::persist(
                $subscription_id,
                [
                    self::META_PADDLE_SUBSCRIPTION_ID => $remote_sub,
                    '_gateway_customer_id'            => $remote_customer,
                ]
            );

            if (is_wp_error($persisted)) {
                return new \WP_Error(
                    'paddle_binding_bootstrap_transient',
                    __('Paddle checkout binding could not be stored.', 'arraysubs')
                );
            }

            // A provider subscription can materialize after the customer or
            // an administrator cancelled the local subscription. Retain the
            // exact, authenticated binding so the strict cancellation retry
            // service can fingerprint it, but never turn that late object
            // into an active local billing context.
            if ('initial' !== $lifecycle) {
                $cancellation = $this->cancelLateInitialPaddleBinding(
                    $subscription_id,
                    $lifecycle
                );

                if (empty($cancellation['success'])) {
                    return new \WP_Error(
                        'paddle_binding_bootstrap_transient',
                        __('The late Paddle subscription has not yet been conclusively cancelled.', 'arraysubs')
                    );
                }
            }

            return true;
        } finally {
            ActionScheduler::releaseLock(ActionScheduler::HOOK_SUBSCRIPTION_MUTATION, [$subscription_id]);
        }
    }

    /**
     * Classify whether an initial Paddle object may affect local lifecycle.
     *
     * The initial checkout may legitimately complete while the subscription
     * is pending, active, or trialing. Terminal and explicit pending-cancel
     * records may retain a late exact provider binding only for cancellation.
     * Every other state fails closed.
     *
     * @param int $subscription_id Local subscription ID.
     * @return string Initial, lifecycle_cancel, pending_cancel, or invalid.
     */
    private function getInitialPaddleLifecycleDisposition(int $subscription_id): string
    {
        clean_post_cache($subscription_id);
        wp_cache_delete($subscription_id, 'post_meta');

        $status  = (string) get_post_status($subscription_id);
        $waiting = '1' === (string) get_post_meta(
            $subscription_id,
            '_waiting_cancellation',
            true
        );

        if (
            in_array(
                $status,
                ['arraysubs-cancelled', 'arraysubs-expired', 'arraysubs-trial-expired'],
                true
            )
        ) {
            return 'lifecycle_cancel';
        }

        if ($waiting && in_array($status, ['arraysubs-active', 'arraysubs-trial'], true)) {
            return 'pending_cancel';
        }

        if (
            ! $waiting
            && in_array(
                $status,
                ['arraysubs-pending', 'arraysubs-active', 'arraysubs-trial'],
                true
            )
        ) {
            return 'initial';
        }

        return 'invalid';
    }

    /**
     * Conclusively cancel an authenticated Paddle object that arrived after
     * the local lifecycle stopped accepting an initial payment.
     *
     * @param int    $subscription_id Local subscription ID.
     * @param string $purpose         Strict cancellation lifecycle purpose.
     * @return array Strict cancellation result.
     */
    private function cancelLateInitialPaddleBinding(
        int $subscription_id,
        string $purpose
    ): array {
        // Terminal and pending-cancel local lifecycles must have no local
        // invoice or payment leg, even while a transient provider failure is
        // waiting for the bounded cancellation retry.
        RenewalScheduler::unschedule($subscription_id);

        return RemoteCancellationRetry::request(
            $subscription_id,
            $this->id,
            [
                'purpose'              => $purpose,
                'reason'               => 'late_paddle_checkout_materialization',
                'source'               => 'paddle_webhook',
                'effective_from'       => 'immediately',
                'persist_local_status' => true,
            ],
            true
        );
    }

    /**
     * Gate initial-payment and subscription-created mutations under the
     * caller's subscription lifecycle mutex.
     *
     * @param int $subscription_id Local subscription ID.
     * @return array{allowed: bool, success: bool, message: string}
     */
    private function guardInitialPaddleMutation(int $subscription_id): array
    {
        $lifecycle = $this->getInitialPaddleLifecycleDisposition($subscription_id);
        if ('initial' === $lifecycle) {
            return [
                'allowed' => true,
                'success' => true,
                'message' => '',
            ];
        }

        if (in_array($lifecycle, ['lifecycle_cancel', 'pending_cancel'], true)) {
            $cancellation = $this->cancelLateInitialPaddleBinding(
                $subscription_id,
                $lifecycle
            );
            $cancelled = GatewayRemoteCancellation::isSuccessful($cancellation);

            return [
                'allowed' => false,
                'success' => $cancelled,
                'message' => $cancelled
                    ? 'Late Paddle subscription cancelled; initial lifecycle mutation skipped.'
                    : 'Late Paddle subscription cancellation is still pending.',
            ];
        }

        return [
            'allowed' => false,
            'success' => false,
            'message' => 'Local subscription lifecycle rejected the initial Paddle mutation.',
        ];
    }

    /**
     * Handle successful payment (initial checkout or renewal).
     *
     * Triggered by transaction.completed webhook.
     *
     * @param array $context Event context with parsed webhook + resolved entities.
     * @return array{success: bool, message: string}
     */
    public function handlePaymentSucceeded(array $context): array
    {
        $subscription_id = (int) ($context['subscription_id'] ?? 0);
        $order_id        = (int) ($context['order_id'] ?? 0);
        $payload         = $context['payload'] ?? [];
        $origin          = (string) ($payload['origin'] ?? '');
        $transaction_id  = (string) ($payload['id'] ?? '');
        $occurred_at     = (int) ($context['parsed']['occurred_at'] ?? 0);

        // Paddle emits transaction.completed after an active customer updates
        // their payment method. That transaction has no amount due and must
        // never enter renewal accounting, create an order, send a payment
        // receipt, or advance the local schedule.
        if (self::ORIGIN_PAYMENT_METHOD_CHANGE === $origin) {
            return ['success' => true, 'message' => 'Paddle payment method change acknowledged.'];
        }

        if (
            $subscription_id > 0
            && '' === (string) get_post_meta(
                $subscription_id,
                self::META_PADDLE_SUBSCRIPTION_ID,
                true
            )
        ) {
            $bootstrap = $this->bootstrapInitialPaddleBinding(
                (array) ($context['parsed'] ?? []),
                $subscription_id,
                $order_id
            );
            if (true !== $bootstrap) {
                return ['success' => false, 'message' => 'Paddle checkout binding could not be authenticated.'];
            }
        }

        if (0 === $subscription_id) {
            if ($order_id <= 0) {
                $custom_data = is_array($payload['custom_data'] ?? null)
                    ? $payload['custom_data']
                    : [];
                if ('plan_switch' === (string) ($custom_data['order_type'] ?? '')) {
                    return ['success' => false, 'message' => 'Paddle plan-switch checkout could not be resolved safely.'];
                }

                return ['success' => true, 'message' => 'No local checkout order resolved.'];
            }

            return $this->processCheckoutPayment($order_id, 0, $transaction_id, $payload);
        }

        $order = $order_id > 0 ? wc_get_order($order_id) : null;

        // Capture payment context on initial checkout
        if ($order && ! $order->is_paid()) {
            return $this->processCheckoutPayment(
                $order_id,
                $subscription_id,
                $transaction_id,
                $payload
            );
        }

        // A completed checkout transaction can be delivered again with a new
        // event ID. Once its exact local order is paid, acknowledge it rather
        // than falling through and misclassifying it as a renewal.
        if ($order && $order->is_paid() && $this->orderMatchesPaddleTransaction($order, $transaction_id)) {
            return $this->processCheckoutPayment(
                $order_id,
                $subscription_id,
                $transaction_id,
                $payload
            );
        }

        // Only Paddle's provider-owned recurring origin is allowed to enter
        // renewal accounting. Subscription updates, one-time subscription
        // charges, imports, web transactions, and unknown origins require an
        // exact local checkout order and must never synthesize a renewal.
        if (
            '' === $transaction_id
            || 'subscription_recurring' !== $origin
            || ! $this->payloadMatchesPaddleSubscription($subscription_id, $payload)
        ) {
            return ['success' => true, 'message' => 'Transaction is not a subscription renewal.'];
        }

        return $this->processRecurringPaymentSuccess(
            $subscription_id,
            $transaction_id,
            $payload,
            $occurred_at
        );
    }

    /**
     * Handle payment failure.
     *
     * Triggered by transaction.payment_failed webhook.
     *
     * @param array $context Event context.
     * @return array{success: bool, message: string}
     */
    public function handlePaymentFailed(array $context): array
    {
        $subscription_id = (int) ($context['subscription_id'] ?? 0);
        $order_id        = (int) ($context['order_id'] ?? 0);
        $payload         = $context['payload'] ?? [];
        $origin          = (string) ($payload['origin'] ?? '');
        $transaction_id  = (string) ($payload['id'] ?? '');

        // A failed hosted card update is not a failed renewal. It must not
        // fail a pending invoice, start dunning, or change subscription state.
        if (self::ORIGIN_PAYMENT_METHOD_CHANGE === $origin) {
            return ['success' => true, 'message' => 'Failed payment method change acknowledged.'];
        }

        if (0 === $subscription_id) {
            $order = $order_id > 0 ? $this->reloadOrder($order_id) : null;
            if (
                $order instanceof \WC_Order
                && $this->isPaddlePlanSwitchOrder($order)
            ) {
                return $this->acknowledgeFailedPaddlePlanSwitch(
                    $order,
                    is_array($payload) ? $payload : [],
                    $transaction_id
                );
            }

            $custom_data = is_array($payload['custom_data'] ?? null)
                ? $payload['custom_data']
                : [];
            if ('plan_switch' === (string) ($custom_data['order_type'] ?? '')) {
                return ['success' => false, 'message' => 'Failed Paddle plan-switch checkout could not be resolved safely.'];
            }

            return ['success' => false, 'message' => 'No subscription found for failed payment.'];
        }

        if (
            '' === $transaction_id
            || 'subscription_recurring' !== $origin
            || ! $this->payloadMatchesPaddleSubscription($subscription_id, $payload)
        ) {
            return ['success' => true, 'message' => 'Failed transaction is not a subscription renewal.'];
        }

        return $this->processRecurringPaymentFailure($subscription_id, $transaction_id, $payload);
    }

    /**
     * Handle payment requiring customer action.
     *
     * Paddle handles SCA/3DS internally — this is a no-op.
     *
     * @param array $context Event context.
     * @return array{success: bool, message: string}
     */
    public function handlePaymentRequiresAction(array $context): array
    {
        // Paddle handles SCA/3DS internally at checkout
        return ['success' => true, 'message' => 'Paddle handles SCA internally.'];
    }

    /**
     * Handle payment method updated.
     *
     * Triggered by subscription.updated webhook (which can include PM changes).
     *
     * @param array $context Event context.
     * @return array{success: bool, message: string}
     */
    public function handlePaymentMethodUpdated(array $context): array
    {
        $subscription_id = (int) ($context['subscription_id'] ?? 0);
        $payload         = $context['payload'] ?? [];
        $occurred_at     = (int) ($context['parsed']['occurred_at'] ?? 0);

        if (self::ORIGIN_PAYMENT_METHOD_CHANGE === ($payload['origin'] ?? '')) {
            return $this->processPaymentMethodChange($context);
        }

        if (0 === $subscription_id) {
            return ['success' => false, 'message' => 'No subscription found for payment method update.'];
        }

        $this->acquireSubscriptionMutationLock($subscription_id);

        try {
            // subscription.updated carries many state changes — check for next_billed_at
            $this->syncNextPaymentDate(
                $subscription_id,
                $payload,
                false,
                false,
                $occurred_at
            );

            // Sync subscription status
            $paddle_status = $payload['status'] ?? '';
            if (! empty($paddle_status)) {
                if (! $this->syncStatusFromPaddle($subscription_id, $paddle_status)) {
                    return ['success' => false, 'message' => 'Paddle subscription status could not be persisted.'];
                }
            }

            $this->addSubscriptionPrivateNote(
                $subscription_id,
                __('Paddle subscription updated — state synchronized.', 'arraysubs')
            );

            return ['success' => true, 'message' => 'Subscription state synced.'];
        } finally {
            ActionScheduler::releaseLock(ActionScheduler::HOOK_SUBSCRIPTION_MUTATION, [$subscription_id]);
        }
    }

    /**
     * Persist safe card-display metadata from a completed Paddle update.
     *
     * The signed transaction is authoritative for the card that Paddle put on
     * file. Identity, schema, and event ordering are revalidated while the
     * subscription mutation lock is held before any local metadata changes.
     *
     * @param array $context Verified webhook event context.
     * @return array{success: bool, message: string}
     */
    private function processPaymentMethodChange(array $context): array
    {
        $subscription_id = (int) ($context['subscription_id'] ?? 0);
        $payload         = is_array($context['payload'] ?? null) ? $context['payload'] : [];
        $transaction_id  = trim((string) ($payload['id'] ?? ''));
        $occurred_at     = (int) ($context['parsed']['occurred_at'] ?? 0);

        if (GatewayMetaStore::isDetached($subscription_id)) {
            return ['success' => true, 'message' => 'Detached Paddle payment method update ignored.'];
        }

        if (
            $subscription_id <= 0
            || $occurred_at <= 0
            || 1 !== preg_match('/^txn_[A-Za-z0-9_-]+$/D', $transaction_id)
            || self::ORIGIN_PAYMENT_METHOD_CHANGE !== (string) ($payload['origin'] ?? '')
            || 'completed' !== sanitize_key((string) ($payload['status'] ?? ''))
            || ! $this->payloadMatchesPaddleSubscription($subscription_id, $payload)
            || ! $this->paddlePaymentMethodCustomerMatches($subscription_id, $payload)
        ) {
            return ['success' => false, 'message' => 'Paddle payment method update identity is invalid.'];
        }

        $payment_method = $this->extractPaddleCardDisplay($payload);
        if (empty($payment_method)) {
            return ['success' => false, 'message' => 'Paddle payment method update has invalid card details.'];
        }

        $this->acquireSubscriptionMutationLock($subscription_id);

        try {
            if (GatewayMetaStore::isDetached($subscription_id)) {
                return ['success' => true, 'message' => 'Detached Paddle payment method update ignored.'];
            }

            if (
                ! $this->payloadMatchesPaddleSubscription($subscription_id, $payload)
                || ! $this->paddlePaymentMethodCustomerMatches($subscription_id, $payload)
            ) {
                return ['success' => false, 'message' => 'Paddle payment method binding changed before persistence.'];
            }

            $stored_event_timestamp = (int) get_post_meta(
                $subscription_id,
                self::META_PADDLE_PAYMENT_METHOD_EVENT_TIMESTAMP,
                true
            );
            if ($stored_event_timestamp > 0 && $stored_event_timestamp < 1000000000000) {
                $stored_event_timestamp *= 1000000000;
            }

            if ($stored_event_timestamp > 0 && $occurred_at <= $stored_event_timestamp) {
                return ['success' => true, 'message' => 'Stale Paddle payment method update ignored.'];
            }

            $old_data = $this->getGatewayMeta($subscription_id);
            $meta     = [
                '_payment_method_type'         => $payment_method['type'],
                '_payment_method_brand'        => $payment_method['brand'],
                '_payment_method_last4'        => $payment_method['last4'],
                '_payment_method_expiry_month' => $payment_method['expiry_month'],
                '_payment_method_expiry_year'  => $payment_method['expiry_year'],
                '_payment_method_updated_at'   => gmdate(
                    'Y-m-d H:i:s',
                    intdiv($occurred_at, 1000000000)
                ),
                '_payment_method_source'       => $this->id,
                self::META_PADDLE_PAYMENT_METHOD_EVENT_TIMESTAMP => (string) $occurred_at,
            ];

            if (! $this->persistCanonicalGatewayMeta($subscription_id, $meta)) {
                return ['success' => false, 'message' => 'Paddle payment method metadata could not be persisted.'];
            }

            if (function_exists('arraysubs_reset_payment_retry_attempts')) {
                arraysubs_reset_payment_retry_attempts($subscription_id);
            }

            PaymentLoggingService::logPayment(
                $this->id,
                $subscription_id,
                sprintf(
                    /* translators: 1: card brand, 2: last four digits */
                    __('Payment method updated by Paddle: %1$s ending in %2$s', 'arraysubs'),
                    ucfirst($payment_method['brand']),
                    $payment_method['last4']
                )
            );

            $this->emitWebhookAction(
                'arraysubs_payment_method_updated',
                [$subscription_id, $old_data, $this->getGatewayMeta($subscription_id)]
            );

            return ['success' => true, 'message' => 'Paddle payment method updated.'];
        } finally {
            ActionScheduler::releaseLock(ActionScheduler::HOOK_SUBSCRIPTION_MUTATION, [$subscription_id]);
        }
    }

    /**
     * Verify the signed transaction customer against the stored Paddle owner.
     *
     * @param int   $subscription_id Subscription ID.
     * @param array $payload         Paddle transaction payload.
     * @return bool
     */
    private function paddlePaymentMethodCustomerMatches(int $subscription_id, array $payload): bool
    {
        $payload_customer_id = trim((string) ($payload['customer_id'] ?? ''));
        $stored_customer_id  = trim((string) get_post_meta(
            $subscription_id,
            '_gateway_customer_id',
            true
        ));

        return '' !== $payload_customer_id
            && '' !== $stored_customer_id
            && hash_equals($stored_customer_id, $payload_customer_id);
    }

    /**
     * Extract and validate safe card-display values from a Paddle transaction.
     *
     * @param array $payload Paddle transaction payload.
     * @return array{type: string, brand: string, last4: string, expiry_month: string, expiry_year: string}|array{}
     */
    private function extractPaddleCardDisplay(array $payload): array
    {
        $payments = is_array($payload['payments'] ?? null) ? $payload['payments'] : [];

        foreach ($payments as $payment) {
            if (! is_array($payment)) {
                continue;
            }

            $method_details = is_array($payment['method_details'] ?? null)
                ? $payment['method_details']
                : [];
            $type = sanitize_key((string) ($method_details['type'] ?? ''));
            $card = is_array($method_details['card'] ?? null)
                ? $method_details['card']
                : [];
            $brand        = sanitize_key((string) ($card['type'] ?? $card['brand'] ?? ''));
            $last4        = trim((string) ($card['last4'] ?? ''));
            $expiry_month = (int) ($card['expiry_month'] ?? 0);
            $expiry_year  = (int) ($card['expiry_year'] ?? 0);

            if (
                'card' !== $type
                || '' === $brand
                || 1 !== preg_match('/^\d{4}$/D', $last4)
                || $expiry_month < 1
                || $expiry_month > 12
                || $expiry_year < 2000
                || $expiry_year > 9999
            ) {
                continue;
            }

            return [
                'type'         => $type,
                'brand'        => $brand,
                'last4'        => $last4,
                'expiry_month' => (string) $expiry_month,
                'expiry_year'  => (string) $expiry_year,
            ];
        }

        return [];
    }

    /**
     * Handle card expiration notice.
     *
     * Paddle handles card updates internally — no expiring event is sent.
     *
     * @param array $context Event context.
     * @return array{success: bool, message: string}
     */
    public function handleCardExpiring(array $context): array
    {
        return ['success' => true, 'message' => 'Paddle manages card updates internally.'];
    }

    /**
     * Handle external subscription cancellation from Paddle.
     *
     * Triggered by subscription.canceled webhook.
     *
     * @param array $context Event context.
     * @return array{success: bool, message: string}
     */
    public function handleSubscriptionCancelled(array $context): array
    {
        $subscription_id = $context['subscription_id'] ?? 0;
        $payload         = $context['payload'] ?? [];

        if (0 === $subscription_id) {
            return ['success' => false, 'message' => 'No subscription found for cancellation.'];
        }

        // Two-way sync guard (skip if plugin-initiated)
        if (TwoWaySyncGuard::wasInitiatedLocally('cancel', $subscription_id)) {
            TwoWaySyncGuard::clear('cancel', $subscription_id);
            return ['success' => true, 'message' => 'Cancellation was plugin-initiated — skipping echo.'];
        }

        if (! $this->persistCanonicalGatewayMeta($subscription_id, [
            '_gateway_status'      => 'cancelled',
            '_cancellation_source' => 'gateway',
        ])) {
            return ['success' => false, 'message' => 'Paddle cancellation metadata could not be persisted.'];
        }

        $this->addSubscriptionPrivateNote(
            $subscription_id,
            __('Subscription cancelled externally from Paddle Dashboard.', 'arraysubs')
        );

        $this->emitWebhookAction('arraysubs_gateway_subscription_cancelled', [
            $subscription_id,
            $this->id,
            $payload,
        ]);

        return ['success' => true, 'message' => 'External cancellation processed.'];
    }

    /**
     * Handle subscription.created webhook.
     *
     * Stores the Paddle subscription ID on the local subscription.
     *
     * @param array $context Event context.
     * @return array{success: bool, message: string}
     */
    public function handleSubscriptionCreated(array $context): array
    {
        $subscription_id = (int) ($context['subscription_id'] ?? 0);
        $payload         = $context['payload'] ?? [];
        $occurred_at     = (int) ($context['parsed']['occurred_at'] ?? 0);

        if (0 === $subscription_id) {
            return ['success' => false, 'message' => 'No subscription found for subscription.created.'];
        }

        if (
            '' === (string) get_post_meta(
                $subscription_id,
                self::META_PADDLE_SUBSCRIPTION_ID,
                true
            )
        ) {
            $bootstrap = $this->bootstrapInitialPaddleBinding(
                (array) ($context['parsed'] ?? []),
                $subscription_id,
                (int) ($context['order_id'] ?? 0)
            );
            if (true !== $bootstrap) {
                return ['success' => false, 'message' => 'Paddle subscription binding could not be authenticated.'];
            }
        }

        $this->acquireSubscriptionMutationLock($subscription_id);

        try {
            $lifecycle = $this->guardInitialPaddleMutation($subscription_id);
            if (empty($lifecycle['allowed'])) {
                return [
                    'success' => ! empty($lifecycle['success']),
                    'message' => (string) $lifecycle['message'],
                ];
            }

            $paddle_sub_id = $payload['id'] ?? '';

            if (
                ! empty($paddle_sub_id)
                && ! $this->persistCanonicalGatewayMeta(
                    $subscription_id,
                    [self::META_PADDLE_SUBSCRIPTION_ID => $paddle_sub_id]
                )
            ) {
                return ['success' => false, 'message' => 'Paddle subscription binding could not be persisted.'];
            }

            // Sync next payment date from Paddle.
            $this->syncNextPaymentDate(
                $subscription_id,
                $payload,
                false,
                false,
                $occurred_at
            );

            $this->addSubscriptionPrivateNote(
                $subscription_id,
                sprintf(
                    /* translators: %s: Paddle subscription ID */
                    __('Paddle subscription created: %s', 'arraysubs'),
                    $paddle_sub_id
                )
            );

            return ['success' => true, 'message' => 'Paddle subscription ID stored.'];
        } finally {
            ActionScheduler::releaseLock(ActionScheduler::HOOK_SUBSCRIPTION_MUTATION, [$subscription_id]);
        }
    }

    /**
     * Handle subscription.paused webhook.
     *
     * @param array $context Event context.
     * @return array{success: bool, message: string}
     */
    public function handleSubscriptionPaused(array $context): array
    {
        $subscription_id = $context['subscription_id'] ?? 0;

        if (0 === $subscription_id) {
            return ['success' => false, 'message' => 'No subscription found for pause.'];
        }

        if (TwoWaySyncGuard::wasInitiatedLocally('pause', $subscription_id)) {
            TwoWaySyncGuard::clear('pause', $subscription_id);
            return ['success' => true, 'message' => 'Pause was plugin-initiated — skipping echo.'];
        }

        if (! $this->persistCanonicalGatewayMeta($subscription_id, ['_gateway_status' => 'paused'])) {
            return ['success' => false, 'message' => 'Paddle pause status could not be persisted.'];
        }

        $this->addSubscriptionPrivateNote(
            $subscription_id,
            __('Subscription paused externally from Paddle Dashboard.', 'arraysubs')
        );

        $this->emitWebhookAction('arraysubs_gateway_subscription_paused', [
            $subscription_id,
            $this->id,
        ]);

        return ['success' => true, 'message' => 'Pause synced from Paddle.'];
    }

    /**
     * Handle subscription.resumed webhook.
     *
     * @param array $context Event context.
     * @return array{success: bool, message: string}
     */
    public function handleSubscriptionResumed(array $context): array
    {
        $subscription_id = $context['subscription_id'] ?? 0;

        if (0 === $subscription_id) {
            return ['success' => false, 'message' => 'No subscription found for resume.'];
        }

        if (TwoWaySyncGuard::wasInitiatedLocally('resume', $subscription_id)) {
            TwoWaySyncGuard::clear('resume', $subscription_id);
            return ['success' => true, 'message' => 'Resume was plugin-initiated — skipping echo.'];
        }

        if (! $this->persistCanonicalGatewayMeta($subscription_id, ['_gateway_status' => 'active'])) {
            return ['success' => false, 'message' => 'Paddle resume status could not be persisted.'];
        }

        $this->addSubscriptionPrivateNote(
            $subscription_id,
            __('Subscription resumed externally from Paddle Dashboard.', 'arraysubs')
        );

        $this->emitWebhookAction('arraysubs_gateway_subscription_resumed', [
            $subscription_id,
            $this->id,
        ]);

        return ['success' => true, 'message' => 'Resume synced from Paddle.'];
    }

    /**
     * Find a local subscription by Paddle subscription ID.
     *
     * @param string $paddle_sub_id Paddle subscription ID (sub_xxx).
     * @return int Subscription post ID or 0.
     */
    private function findSubscriptionByPaddleId(string $paddle_sub_id): int
    {
        $subscriptions = get_posts([
            'post_type'   => 'arraysubs_data',
            'post_status' => 'any',
            'fields'      => 'ids',
            'numberposts' => 2,
            'meta_query'  => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
                'relation' => 'AND',
                [
                    'key'   => self::META_PADDLE_SUBSCRIPTION_ID,
                    'value' => $paddle_sub_id,
                ],
                [
                    'key'   => '_payment_gateway',
                    'value' => $this->id,
                ],
            ],
        ]);

        return 1 === count($subscriptions) ? (int) $subscriptions[0] : 0;
    }
}
