<?php

/**
 * Stripe Webhooks Trait
 *
 * Split from StripeDelegate.php.
 *
 * @package ArraySubs\Features\AutomaticPayments\Gateways\Stripe\Traits
 */

namespace ArraySubs\Features\AutomaticPayments\Gateways\Stripe\Traits;

defined('ABSPATH') || exit;

use ArraySubs\Supports\ActionScheduler;
use ArraySubs\Supports\GatewayMetaStore;
use ArraySubs\Features\AutomaticPayments\Services\DatabaseMigration;
use ArraySubs\Features\AutomaticPayments\Services\PaymentLoggingService;
use ArraySubs\Features\AutomaticPayments\Services\PaymentMetaNormalizer;
use ArraySubs\Features\AutomaticPayments\Services\StripeSettingsTab;

trait StripeWebhooksTrait
{
    public function verifyWebhookSignature(\WP_REST_Request $request): bool
    {
        $secret = StripeSettingsTab::getSecondaryWebhookSecret();
        if ('' === $secret) {
            return false;
        }

        $signature = $request->get_header('Stripe-Signature') ?: $request->get_header('stripe_signature');
        if ('' === (string) $signature) {
            return false;
        }

        return $this->verifyStripeSignature($request->get_body(), (string) $signature, $secret);
    }

    public function parseWebhook(\WP_REST_Request $request): array
    {
        $body  = $request->get_body();
        $event = json_decode($body, true);

        if (! is_array($event) || empty($event['id']) || empty($event['type'])) {
            return ['success' => false, 'gateway_event_id' => '', 'gateway_event_type' => '', 'normalized_event_type' => '', 'occurred_at' => 0, 'payload' => [], 'raw_body' => $body];
        }

        return [
            'success'               => true,
            'gateway_event_id'      => (string) $event['id'],
            'gateway_event_type'    => (string) $event['type'],
            'normalized_event_type' => $this->normalizeEventType((string) $event['type']),
            'occurred_at'           => (int) ($event['created'] ?? time()),
            'payload'               => is_array($event['data']['object'] ?? null) ? $event['data']['object'] : [],
            // What changed, for events such as customer.updated.
            'previous_attributes'   => is_array($event['data']['previous_attributes'] ?? null) ? $event['data']['previous_attributes'] : [],
            'raw_body'              => $body,
        ];
    }

    public function resolveEntityIds(array $parsed_webhook): array
    {
        $payload = $parsed_webhook['payload'] ?? [];
        $result  = [
            'subscription_id' => 0,
            'order_id'        => 0,
            'customer_id'     => 0,
        ];

        $metadata = is_array($payload['metadata'] ?? null) ? $payload['metadata'] : [];
        if (! empty($metadata['order_id'])) {
            $result['order_id'] = absint($metadata['order_id']);
        }
        if (! empty($metadata['subscription_id'])) {
            $result['subscription_id'] = absint($metadata['subscription_id']);
        }

        if ($result['order_id'] <= 0 && ! empty($payload['payment_intent'])) {
            $pi_id = is_string($payload['payment_intent']) ? $payload['payment_intent'] : (string) ($payload['payment_intent']['id'] ?? '');
            $order = '' !== $pi_id ? $this->findOrderByGatewayTransactionId($pi_id) : null;
            if ($order instanceof \WC_Order) {
                $result['order_id'] = $order->get_id();
            }
        }

        if ($result['order_id'] > 0) {
            $order = wc_get_order($result['order_id']);
            $subscription_ids = $order instanceof \WC_Order && self::ownsGatewayId((string) $order->get_payment_method())
                ? PaymentMetaNormalizer::findSubscriptionIdsForOrder($order->get_id())
                : [];

            if (
                $result['subscription_id'] > 0
                && in_array($result['subscription_id'], $subscription_ids, true)
            ) {
                // Explicit metadata is safe only when the order confirms it.
                $result['subscription_id'] = (int) $result['subscription_id'];
            } elseif (1 === count($subscription_ids)) {
                // A unique canonical relationship overrides absent, stale, or
                // conflicting webhook metadata.
                $result['subscription_id'] = (int) $subscription_ids[0];
            } else {
                // Never choose the first subscription from an ambiguous order.
                $result['subscription_id'] = 0;
            }

            $gateway_customer_id = ! empty($payload['customer']) && is_string($payload['customer'])
                ? $payload['customer']
                : '';

            if ($result['subscription_id'] > 0 && '' !== $gateway_customer_id) {
                $order_customer_id = (string) $order->get_meta('_stripe_customer_id', true);
                $stored_customer_id = (string) get_post_meta(
                    $result['subscription_id'],
                    '_gateway_customer_id',
                    true
                );

                if (
                    ('' !== $order_customer_id && ! hash_equals($order_customer_id, $gateway_customer_id))
                    || ('' !== $stored_customer_id && ! hash_equals($stored_customer_id, $gateway_customer_id))
                ) {
                    $result['subscription_id'] = 0;
                }
            }
        } else {
            $gateway_customer_id = ! empty($payload['customer']) && is_string($payload['customer'])
                ? $payload['customer']
                : '';

            if (
                $result['subscription_id'] > 0
                && ! PaymentMetaNormalizer::subscriptionMatchesGatewayCustomer(
                    $result['subscription_id'],
                    $gateway_customer_id,
                    self::GATEWAY_SLUG
                )
            ) {
                $result['subscription_id'] = 0;
            }

            if ($result['subscription_id'] <= 0 && '' !== $gateway_customer_id) {
                $result['subscription_id'] = PaymentMetaNormalizer::findSubscriptionByGatewayCustomer(
                    $gateway_customer_id,
                    self::GATEWAY_SLUG
                );
            }
        }

        if ($result['order_id'] <= 0 && $result['subscription_id'] > 0) {
            $result['order_id'] = PaymentMetaNormalizer::findOrderForSubscription($result['subscription_id'], 'renewal')
                ?: PaymentMetaNormalizer::findOrderForSubscription($result['subscription_id'], 'initial');
        }

        if ($result['subscription_id'] > 0) {
            $result['customer_id'] = absint(get_post_meta($result['subscription_id'], '_customer_id', true));
        }

        return $result;
    }

    public function normalizeEventType(string $gateway_event_type): string
    {
        return $this->event_map[$gateway_event_type] ?? '';
    }

    public function isDuplicateEvent(string $event_id): bool
    {
        if (! DatabaseMigration::tableExists()) {
            return false;
        }

        global $wpdb;
        $table = $wpdb->prefix . 'arraysubs_webhook_events';

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM {$table} WHERE gateway_slug = %s AND event_id = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                self::SECONDARY_WEBHOOK_SLUG,
                $event_id
            )
        ) > 0;
    }

    public function rememberEvent(string $event_id, string $event_type = ''): void
    {
        if (! DatabaseMigration::tableExists()) {
            return;
        }

        global $wpdb;
        $table = $wpdb->prefix . 'arraysubs_webhook_events';

        // INSERT IGNORE keeps this idempotent when the same event arrives on
        // multiple webhook routes (ArraySubs REST + official Woo Stripe wc-api)
        // and both pass the isDuplicateEvent() check before either row lands.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
        $wpdb->query(
            $wpdb->prepare(
                "INSERT IGNORE INTO {$table} (gateway_slug, event_id, event_type, processed_at) VALUES (%s, %s, %s, %s)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                self::SECONDARY_WEBHOOK_SLUG,
                sanitize_text_field($event_id),
                sanitize_text_field($event_type),
                current_time('mysql', true)
            )
        );
    }

    /**
     * Atomically claim a webhook event before its handler runs. See
     * WebhookRouter::process() — exactly one concurrent delivery wins the
     * INSERT IGNORE against the UNIQUE (gateway_slug, event_id) key.
     *
     * @param string $event_id   Gateway event ID.
     * @param string $event_type Gateway event type.
     * @return bool|null True = claimed; false = duplicate; null = table
     *                   unavailable/DB error (caller falls back to legacy flow).
     */
    public function claimEvent(string $event_id, string $event_type = ''): ?bool
    {
        if (! DatabaseMigration::tableExists()) {
            return null;
        }

        global $wpdb;
        $table = $wpdb->prefix . 'arraysubs_webhook_events';

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
        $result = $wpdb->query(
            $wpdb->prepare(
                "INSERT IGNORE INTO {$table} (gateway_slug, event_id, event_type, processed_at) VALUES (%s, %s, %s, %s)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                self::SECONDARY_WEBHOOK_SLUG,
                sanitize_text_field($event_id),
                sanitize_text_field($event_type),
                current_time('mysql', true)
            )
        );

        if (false === $result) {
            return null;
        }

        return $result > 0;
    }

    /**
     * Release a claimed webhook event so the gateway's redelivery can be
     * processed after a handler failure.
     *
     * @param string $event_id Gateway event ID.
     * @return void
     */
    public function releaseEvent(string $event_id): void
    {
        if (! DatabaseMigration::tableExists()) {
            return;
        }

        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
        $wpdb->delete(
            $wpdb->prefix . 'arraysubs_webhook_events',
            [
                'gateway_slug' => self::SECONDARY_WEBHOOK_SLUG,
                'event_id'     => sanitize_text_field($event_id),
            ],
            ['%s', '%s']
        );
    }

    public function handleOfficialStripeWebhook(string $event_type, $notification, $resolved_order = null): void
    {
        $normalized_event_type = $this->normalizeOfficialEventType($event_type);
        if ('' === $normalized_event_type) {
            return;
        }

        $payload = $this->extractObjectFromNotification($notification);
        $parsed  = [
            'success'               => true,
            'gateway_event_id'      => (string) ($notification->id ?? ($notification['id'] ?? '')),
            'gateway_event_type'    => $event_type,
            'normalized_event_type' => $normalized_event_type,
            'occurred_at'           => (int) ($notification->created ?? ($notification['created'] ?? time())),
            'payload'               => $payload,
            'raw_body'              => '',
        ];

        $event_id = (string) $parsed['gateway_event_id'];
        $claimed  = null;

        if ('' !== $event_id) {
            $claimed = $this->claimEvent($event_id, $event_type);
            if (false === $claimed) {
                return;
            }

            if (null === $claimed && $this->isDuplicateEvent($event_id)) {
                return;
            }
        }

        // Official Woo Stripe deliveries can overlap with ArraySubs' REST
        // route. Keep the atomic claim armed until dispatch succeeds; fatal
        // shutdown or a failed handler releases it for a later repair.
        $claim_guard = null;
        if (true === $claimed) {
            $claim_guard        = new \stdClass();
            $claim_guard->armed = true;
            $gateway            = $this;
            register_shutdown_function(static function () use ($claim_guard, $event_id, $gateway): void {
                if ($claim_guard->armed) {
                    $gateway->releaseEvent($event_id);
                }
            });
        }

        if ($resolved_order instanceof \WC_Order) {
            // Woo Stripe's resolved order is more authoritative than the
            // webhook's optional metadata. Feed that exact order back through
            // the canonical resolver so order_id and subscription_id can never
            // describe two different contracts.
            $resolution_input = $parsed;
            if (! is_array($resolution_input['payload']['metadata'] ?? null)) {
                $resolution_input['payload']['metadata'] = [];
            }
            $resolution_input['payload']['metadata']['order_id'] = $resolved_order->get_id();
            $entities = $this->resolveEntityIds($resolution_input);
        } else {
            $entities = $this->resolveEntityIds($parsed);
        }

        $context = [
            'parsed'             => $parsed,
            'payload'            => $payload,
            'gateway_event_type' => $event_type,
            'subscription_id'    => $entities['subscription_id'],
            'order_id'           => $entities['order_id'],
            'customer_id'        => $entities['customer_id'],
            'order'              => $resolved_order instanceof \WC_Order ? $resolved_order : ($entities['order_id'] ? wc_get_order($entities['order_id']) : null),
            'subscription'       => $entities['subscription_id'] && function_exists('arraysubs_get_subscription') ? arraysubs_get_subscription($entities['subscription_id']) : null,
            'gateway_slug'       => self::GATEWAY_SLUG,
        ];

        $result = $this->dispatchNormalizedEvent($parsed['normalized_event_type'], $context);

        if (empty($result['success'])) {
            // Successful-payment metadata can be reconstructed from the exact
            // paid order. SetupIntent metadata is reconstructed by the retry
            // worker from Stripe's immutable event object, so neither path
            // replays a payment or trusts a mutable local payload.
            if (in_array(
                $parsed['normalized_event_type'],
                [
                    self::EVENT_PAYMENT_SUCCEEDED,
                    self::EVENT_PAYMENT_FAILED,
                    self::EVENT_PAYMENT_METHOD_UPDATED,
                    self::EVENT_PAYMENT_REQUIRES_ACTION,
                ],
                true
            )) {
                $this->scheduleOfficialGatewayMetaRetry(
                    (int) $entities['subscription_id'],
                    (int) $entities['order_id'],
                    (string) $parsed['gateway_event_id']
                );
            }

            if (true === $claimed) {
                $this->releaseEvent($event_id);
                $claim_guard->armed = false;
            }

            // Woo Stripe catches listener exceptions, so throwing cannot make
            // this provider delivery retry. Leave our event unremembered until
            // the bounded Action Scheduler repair succeeds.
            return;
        }

        if (true === $claimed) {
            $claim_guard->armed = false;
        } elseif ('' !== $event_id) {
            $this->rememberEvent($event_id, $event_type);
        }
    }

    /**
     * Process Woo Stripe deferred webhooks after the official handler has run.
     *
     * Woo Stripe defers payment_intent.succeeded events and can return early
     * for already-complete orders before firing wc_stripe_webhook_received.
     * This hook preserves ArraySubs logging for those successful events.
     *
     * @param string $webhook_type    Stripe event type.
     * @param array  $additional_data Deferred action metadata.
     * @param mixed  $notification    Stripe event payload.
     * @return void
     */
    public function handleDeferredOfficialStripeWebhook(string $webhook_type, array $additional_data = [], $notification = null): void
    {
        if (null === $notification || '' === $this->normalizeOfficialEventType($webhook_type)) {
            return;
        }

        $order = null;
        if (! empty($additional_data['order_id'])) {
            $resolved_order = wc_get_order(absint($additional_data['order_id']));
            $order          = $resolved_order instanceof \WC_Order ? $resolved_order : null;
        }

        $this->handleOfficialStripeWebhook($webhook_type, $notification, $order);
    }

    /**
     * Remember official Stripe payment_intent.succeeded webhooks Woo Stripe skips.
     *
     * Woo Stripe does not emit wc_stripe_webhook_received for successful
     * PaymentIntent events when no order is found or the order is already paid.
     * Gateway Logs still need to show that Stripe delivered the event.
     *
     * @return void
     */
    public function rememberSkippedOfficialPaymentIntentWebhook(): void
    {
        $body = (string) file_get_contents('php://input');
        if ('' === $body) {
            return;
        }

        $event = json_decode($body, true);
        if (
            ! is_array($event)
            || 'payment_intent.succeeded' !== (string) ($event['type'] ?? '')
            || empty($event['id'])
        ) {
            return;
        }

        $secret = $this->getOfficialWebhookSecret();
        $signature = (string) ($_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '');
        if ('' === $secret || '' === $signature || ! $this->verifyStripeSignature($body, $signature, $secret)) {
            return;
        }

        if ($this->isDuplicateEvent((string) $event['id'])) {
            return;
        }

        $payload = is_array($event['data']['object'] ?? null) ? $event['data']['object'] : [];
        $order   = $this->resolveOrderFromPaymentIntentPayload($payload);

        if ($order instanceof \WC_Order) {
            $allowed_statuses = apply_filters('wc_stripe_allowed_payment_processing_statuses', ['pending', 'failed'], $order);
            if ($order->has_status(is_array($allowed_statuses) ? $allowed_statuses : ['pending', 'failed'])) {
                return;
            }
        }

        $this->rememberEvent((string) $event['id'], 'payment_intent.succeeded');
    }

    /**
     * Normalize events received from the official WooCommerce Stripe webhook.
     *
     * @param string $event_type Stripe event type.
     * @return string
     */
    private function normalizeOfficialEventType(string $event_type): string
    {
        $official_map = [
            'payment_intent.succeeded'       => self::EVENT_PAYMENT_SUCCEEDED,
            'payment_intent.payment_failed'  => self::EVENT_PAYMENT_FAILED,
            'payment_intent.requires_action' => self::EVENT_PAYMENT_REQUIRES_ACTION,
            'invoice.payment_succeeded'      => self::EVENT_PAYMENT_SUCCEEDED,
            'invoice.payment_failed'         => self::EVENT_PAYMENT_FAILED,
            'charge.succeeded'               => self::EVENT_PAYMENT_SUCCEEDED,
            'charge.refunded'                => self::EVENT_REFUND_CREATED,
            'charge.dispute.created'         => self::EVENT_DISPUTE_CREATED,
            'charge.dispute.closed'          => self::EVENT_DISPUTE_RESOLVED,
            'setup_intent.succeeded'         => self::EVENT_PAYMENT_METHOD_UPDATED,
        ];

        return $official_map[$event_type] ?? '';
    }

    private function hasOfficialCredentials(): bool
    {
        if (class_exists('\WC_Stripe_API') && method_exists('\WC_Stripe_API', 'get_secret_key')) {
            return '' !== (string) \WC_Stripe_API::get_secret_key();
        }

        $settings = get_option('woocommerce_stripe_settings', []);
        if (! is_array($settings)) {
            return false;
        }

        $test_mode = 'yes' === ($settings['testmode'] ?? 'no');
        $key       = $test_mode ? ($settings['test_secret_key'] ?? '') : ($settings['secret_key'] ?? '');

        return '' !== (string) $key;
    }

    private function dispatchNormalizedEvent(string $event, array $context): array
    {
        $order           = $context['order'] ?? null;
        $subscription_id = (int) ($context['subscription_id'] ?? 0);

        if (
            $order instanceof \WC_Order
            && $subscription_id > 0
            && ! in_array(
                $subscription_id,
                PaymentMetaNormalizer::findSubscriptionIdsForOrder($order->get_id()),
                true
            )
        ) {
            PaymentLoggingService::logWebhook(
                self::GATEWAY_SLUG,
                'warning',
                sprintf(
                    'Rejected mismatched webhook context for subscription #%d and order #%d.',
                    $subscription_id,
                    $order->get_id()
                )
            );

            $context['subscription_id'] = 0;
            $context['subscription']    = null;
            $context['customer_id']     = 0;
        }

        $map = [
            self::EVENT_PAYMENT_SUCCEEDED       => 'handlePaymentSucceeded',
            self::EVENT_PAYMENT_FAILED          => 'handlePaymentFailed',
            self::EVENT_PAYMENT_REQUIRES_ACTION => 'handlePaymentRequiresAction',
            self::EVENT_PAYMENT_METHOD_UPDATED  => 'handlePaymentMethodUpdated',
            self::EVENT_CARD_EXPIRING           => 'handleCardExpiring',
            self::EVENT_REFUND_CREATED          => 'handleRefundCreated',
            self::EVENT_DISPUTE_CREATED         => 'handleDisputeCreated',
            self::EVENT_DISPUTE_RESOLVED        => 'handleDisputeResolved',
        ];

        if (! isset($map[$event])) {
            // Not a failure. Reporting an unmapped event as failed leaves the
            // event unremembered and queues repair work for something ArraySubs
            // deliberately does not act on.
            PaymentLoggingService::logWebhook(
                self::GATEWAY_SLUG,
                'debug',
                sprintf(
                    'Webhook event ignored because it is not mapped: %s',
                    (string) ($context['gateway_event_type'] ?? 'unknown')
                )
            );

            return ['success' => true, 'ignored' => true, 'message' => 'Event acknowledged without action.'];
        }

        return $this->{$map[$event]}($context);
    }

    /**
     * Queue a bounded metadata-only retry for an official Stripe event.
     *
     * @param int    $subscription_id Subscription ID.
     * @param int    $order_id        Exact linked order ID.
     * @param string $event_id        Official Stripe event ID.
     * @return void
     */
    private function scheduleOfficialGatewayMetaRetry(int $subscription_id, int $order_id, string $event_id): void
    {
        $event_id = sanitize_text_field($event_id);
        $order    = $order_id > 0 ? wc_get_order($order_id) : null;

        if (
            $subscription_id <= 0
            || ! $order instanceof \WC_Order
            || ! self::ownsGatewayId((string) $order->get_payment_method())
            || '' === $event_id
            || ! preg_match('/^evt_[A-Za-z0-9_\-]+$/', $event_id)
            || ! in_array(
                $subscription_id,
                PaymentMetaNormalizer::findSubscriptionIdsForOrder($order_id),
                true
            )
        ) {
            PaymentLoggingService::logWebhook(
                self::GATEWAY_SLUG,
                'error',
                sprintf(
                    'Official Stripe gateway metadata failed without a retryable exact binding (subscription #%1$d, order #%2$d).',
                    $subscription_id,
                    $order_id
                )
            );
            return;
        }

        $args      = [$subscription_id, $order_id, $event_id, 1];
        $scheduled = ActionScheduler::scheduleIfNotExists(
            ActionScheduler::HOOK_GATEWAY_META_RETRY,
            time() + 60,
            $args,
            ActionScheduler::GROUP_GATEWAY
        );

        if (
            false === $scheduled
            && ! ActionScheduler::isScheduled(
                ActionScheduler::HOOK_GATEWAY_META_RETRY,
                $args,
                ActionScheduler::GROUP_GATEWAY
            )
        ) {
            PaymentLoggingService::logWebhook(
                self::GATEWAY_SLUG,
                'error',
                'Could not schedule the Stripe metadata-only repair action.'
            );
        }
    }

    /**
     * Re-apply a failed official Stripe event using provider-authenticated data.
     *
     * Payment success falls back to the exact local order capture. A
     * SetupIntent retry retrieves the immutable event and payment-method
     * objects and invokes only the metadata update handler.
     *
     * @param string    $event_id       Official Stripe event ID.
     * @param int       $subscription_id Subscription post ID.
     * @param \WC_Order $order           Exact linked order.
     * @return array{success: bool, message: string}
     */
    public function retryOfficialMetadataEvent(
        string $event_id,
        int $subscription_id,
        \WC_Order $order
    ): array {
        if (
            GatewayMetaStore::isDetached($subscription_id)
            || 1 !== preg_match('/^evt_[A-Za-z0-9_\-]+$/', $event_id)
            || ! self::ownsGatewayId((string) $order->get_payment_method())
            || ! in_array(
                $subscription_id,
                PaymentMetaNormalizer::findSubscriptionIdsForOrder($order->get_id()),
                true
            )
        ) {
            return ['success' => false, 'message' => 'Official Stripe retry binding is invalid.'];
        }

        $event = $this->stripeRetrieve('events/' . rawurlencode($event_id));
        if (is_wp_error($event)) {
            return ['success' => false, 'message' => 'Official Stripe event could not be retrieved.'];
        }

        $event_type       = (string) ($event['type'] ?? '');
        $normalized_event = $this->normalizeOfficialEventType($event_type);
        $payload          = is_array($event['data']['object'] ?? null) ? $event['data']['object'] : [];

        $parsed = [
            'payload' => $payload,
        ];
        $resolved = $this->resolveEntityIds($parsed);

        if (
            (int) ($resolved['subscription_id'] ?? 0) !== $subscription_id
            || (int) ($resolved['order_id'] ?? 0) !== $order->get_id()
        ) {
            return ['success' => false, 'message' => 'Official Stripe event does not match the queued order binding.'];
        }

        if (self::EVENT_PAYMENT_METHOD_UPDATED === $normalized_event) {
            $customer_id = is_string($payload['customer'] ?? null) ? (string) $payload['customer'] : '';

            if (! in_array(
                $subscription_id,
                $this->findSubscriptionIdsForStripeSetupIntent($payload, $customer_id),
                true
            )) {
                return ['success' => false, 'message' => 'Official Stripe setup event does not match the queued subscription.'];
            }

            return $this->handlePaymentMethodUpdated([
                'gateway_event_type' => $event_type,
                'subscription_id'    => $subscription_id,
                'order_id'           => $order->get_id(),
                'order'              => $order,
                'payload'            => $payload,
            ]);
        }

        if (self::EVENT_PAYMENT_REQUIRES_ACTION === $normalized_event) {
            return $this->handlePaymentRequiresAction([
                'gateway_event_type' => $event_type,
                'subscription_id'    => $subscription_id,
                'order_id'           => $order->get_id(),
                'order'              => $order,
                'payload'            => $payload,
            ]);
        }

        if (self::EVENT_PAYMENT_FAILED === $normalized_event) {
            return $this->handlePaymentFailed([
                'gateway_event_type' => $event_type,
                'subscription_id'    => $subscription_id,
                'order_id'           => $order->get_id(),
                'order'              => $order,
                'payload'            => $payload,
                'retry_worker'       => true,
            ]);
        }

        if (self::EVENT_PAYMENT_SUCCEEDED === $normalized_event) {
            $capture = $this->capturePaymentContext($order, $subscription_id);

            return [
                'success' => ! empty($capture['success']),
                'message' => ! empty($capture['success'])
                    ? 'Stripe order metadata recaptured.'
                    : 'Stripe order metadata recapture failed.',
            ];
        }

        return ['success' => false, 'message' => 'Official Stripe event is not metadata-retryable.'];
    }

    /**
     * Queue an exact metadata-only repair after a known renewal outcome.
     *
     * @param int       $subscription_id Subscription ID.
     * @param \WC_Order $order           Exact Stripe renewal order.
     * @return void
     */
    private function scheduleGatewayMetaRepair(int $subscription_id, \WC_Order $order): void
    {
        if (
            ! self::ownsGatewayId((string) $order->get_payment_method())
            || ! in_array(
                $subscription_id,
                PaymentMetaNormalizer::findSubscriptionIdsForOrder($order->get_id()),
                true
            )
        ) {
            PaymentLoggingService::logWebhook(
                self::GATEWAY_SLUG,
                'error',
                'Could not queue Stripe metadata repair because the order binding was invalid.'
            );
            return;
        }

        $args = [$subscription_id, $order->get_id(), '', 1];
        if (
            ActionScheduler::isScheduled(
                ActionScheduler::HOOK_GATEWAY_META_RETRY,
                $args,
                ActionScheduler::GROUP_GATEWAY
            )
        ) {
            return;
        }

        $scheduled = ActionScheduler::scheduleIfNotExists(
            ActionScheduler::HOOK_GATEWAY_META_RETRY,
            time() + 60,
            $args,
            ActionScheduler::GROUP_GATEWAY
        );

        if (
            false === $scheduled
            && ! ActionScheduler::isScheduled(
                ActionScheduler::HOOK_GATEWAY_META_RETRY,
                $args,
                ActionScheduler::GROUP_GATEWAY
            )
        ) {
            PaymentLoggingService::logWebhook(
                self::GATEWAY_SLUG,
                'error',
                'Could not schedule the Stripe metadata-only repair action.'
            );
        }
    }

    private function extractObjectFromNotification($notification): array
    {
        $data = $this->objectToArray($notification);
        return is_array($data['data']['object'] ?? null) ? $data['data']['object'] : $data;
    }

    private function extractTransactionReference(array $payload): string
    {
        $candidates = [
            $payload['payment_intent'] ?? '',
            $payload['id'] ?? '',
        ];

        foreach ($candidates as $candidate) {
            if (is_array($candidate) && ! empty($candidate['id'])) {
                return (string) $candidate['id'];
            }
            if (is_string($candidate) && '' !== $candidate) {
                return $candidate;
            }
        }

        return '';
    }

    /**
     * Extract the PaymentIntent ID from a successful Stripe object.
     */
    private function extractPaymentIntentId(array $payload): string
    {
        $candidate = 'payment_intent' === (string) ($payload['object'] ?? '')
            ? ($payload['id'] ?? '')
            : ($payload['payment_intent'] ?? '');

        if (is_array($candidate)) {
            $candidate = $candidate['id'] ?? '';
        }

        $intent_id = is_string($candidate) ? sanitize_text_field($candidate) : '';

        return str_starts_with($intent_id, 'pi_') ? $intent_id : '';
    }

    private function findOrderByGatewayTransactionId(string $transaction_id): ?\WC_Order
    {
        if ('' === $transaction_id) {
            return null;
        }

        $orders = wc_get_orders([
            'transaction_id' => $transaction_id,
            'limit'          => 1,
        ]);

        if (! empty($orders)) {
            return $orders[0];
        }

        $orders = wc_get_orders([
            'limit'      => 1,
            'meta_key'   => '_stripe_intent_id',
            'meta_value' => $transaction_id,
        ]);

        if (! empty($orders)) {
            return $orders[0];
        }

        // A payment recorded as taken for an unpaid renewal is kept off the
        // order (detachTakenRenewalPayment()); only ArraySubs' markers name
        // it. One marker holds the PaymentIntent, the other its charge, so
        // one indexed lookup suffices.
        if (str_starts_with($transaction_id, 'pi_')) {
            $marker = self::PAID_AFTER_ORDER_META;
        } elseif (1 === preg_match('/^(?:ch|py)_/', $transaction_id)) {
            $marker = self::TAKEN_CHARGE_META;
        } else {
            return null;
        }

        $orders = wc_get_orders([
            'limit'      => 1,
            'meta_key'   => $marker,
            'meta_value' => $transaction_id,
        ]);

        return ! empty($orders) ? $orders[0] : null;
    }

    /**
     * Resolve an order from a PaymentIntent webhook object.
     *
     * @param array<string, mixed> $payload PaymentIntent object.
     * @return \WC_Order|null
     */
    private function resolveOrderFromPaymentIntentPayload(array $payload): ?\WC_Order
    {
        $metadata = is_array($payload['metadata'] ?? null) ? $payload['metadata'] : [];
        if (! empty($metadata['order_id'])) {
            $order = wc_get_order(absint($metadata['order_id']));
            if ($order instanceof \WC_Order) {
                return $order;
            }
        }

        $intent_id = (string) ($payload['id'] ?? '');
        if ('' !== $intent_id) {
            $order = $this->findOrderByGatewayTransactionId($intent_id);
            if ($order instanceof \WC_Order) {
                return $order;
            }
        }

        $charge_id = $this->extractChargeIdFromIntent($payload);
        if ('' !== $charge_id) {
            return $this->findOrderByGatewayTransactionId($charge_id);
        }

        return null;
    }

    /**
     * Get the active official Woo Stripe webhook secret.
     *
     * @return string
     */
    private function getOfficialWebhookSecret(): string
    {
        $settings = get_option('woocommerce_stripe_settings', []);
        if (! is_array($settings)) {
            return '';
        }

        $test_mode = 'yes' === (string) ($settings['testmode'] ?? 'no');
        $primary   = $test_mode ? 'test_webhook_secret' : 'webhook_secret';
        $fallback  = $test_mode ? 'webhook_secret' : 'test_webhook_secret';

        return (string) ($settings[$primary] ?? $settings[$fallback] ?? '');
    }

    private function verifyStripeSignature(string $payload, string $signature, string $secret): bool
    {
        $parts = [];
        foreach (explode(',', $signature) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');
            if ('' !== $key && '' !== $value) {
                $parts[$key][] = $value;
            }
        }

        $timestamp = (int) ($parts['t'][0] ?? 0);
        if ($timestamp <= 0 || abs(time() - $timestamp) > 300) {
            return false;
        }

        $expected = hash_hmac('sha256', $timestamp . '.' . $payload, $secret);
        foreach ($parts['v1'] ?? [] as $candidate) {
            if (hash_equals($expected, $candidate)) {
                return true;
            }
        }

        return false;
    }

    private function isExpired(int $month, int $year): bool
    {
        if ($month <= 0 || $year <= 0) {
            return false;
        }

        if ($year < 100) {
            $year += 2000;
        }

        $now_year  = (int) gmdate('Y');
        $now_month = (int) gmdate('m');

        return $year < $now_year || ($year === $now_year && $month < $now_month);
    }

    /**
     * Log a gateway metadata failure without changing an already-known charge outcome.
     *
     * @param int       $subscription_id Subscription ID.
     * @param \WP_Error $error           Persistence error.
     * @return void
     */
    private function logGatewayMetaFailure(int $subscription_id, \WP_Error $error): void
    {
        PaymentLoggingService::logPayment(
            self::GATEWAY_SLUG,
            $subscription_id,
            sprintf(
                'Could not persist Stripe gateway metadata (%s).',
                sanitize_key($error->get_error_code())
            ),
            'error'
        );
    }
}
