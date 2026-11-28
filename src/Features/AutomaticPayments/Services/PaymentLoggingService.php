<?php

/**
 * Payment Logging Service
 *
 * Centralized logging for gateway operations. Adds subscription notes,
 * order notes, and WooCommerce logger entries with consistent formatting.
 *
 * @package ArraySubs\Features\AutomaticPayments\Services
 * @since 1.0.0
 */

namespace ArraySubs\Features\AutomaticPayments\Services;

defined('ABSPATH') || exit;

use ArraySubs\Supports\GatewayMetaStore;
use ArraySubs\Features\AutomaticPayments\Gateways\Stripe\StripeDelegate;

/**
 * Payment Logging Service
 */
class PaymentLoggingService
{
    /**
     * Note meta storing the hashed semantic payment effect key.
     *
     * @var string
     */
    const PAYMENT_NOTE_KEY_META = '_arraysubs_gateway_payment_note_key';

    /**
     * Note meta storing the exact provider-attempt failure effect key.
     *
     * @var string
     */
    const PAYMENT_FAILURE_NOTE_KEY_META = '_arraysubs_gateway_payment_failure_note_key';

    /**
     * WC Logger source name.
     *
     * @var string
     */
    const LOG_SOURCE = 'arraysubs-gateway';

    /**
     * Log a gateway operation to the WooCommerce logger.
     *
     * @param string $gateway_slug The gateway slug.
     * @param string $level        Log level: debug, info, notice, warning, error, critical.
     * @param string $message      The log message.
     * @param array  $context      Additional context data.
     * @return void
     */
    public static function log(string $gateway_slug, string $level, string $message, array $context = []): void
    {
        if (! function_exists('wc_get_logger')) {
            return;
        }

        $formatted = arraysubs_prefix_note_with_gateway($gateway_slug, $message);

        $logger = wc_get_logger();
        $logger->log(
            $level,
            $formatted,
            array_merge($context, ['source' => self::LOG_SOURCE])
        );
    }

    /**
     * Log a webhook event.
     *
     * @param string $gateway_slug The gateway slug.
     * @param string $level        Log level.
     * @param string $message      The log message.
     * @return void
     */
    public static function logWebhook(string $gateway_slug, string $level, string $message): void
    {
        self::log($gateway_slug, $level, '[Webhook] ' . $message);
    }

    /**
     * Log a payment operation and add subscription note.
     *
     * @param string $gateway_slug    The gateway slug.
     * @param int    $subscription_id The subscription post ID.
     * @param string $message         The message.
     * @param string $level           Log level.
     * @return void
     */
    public static function logPayment(string $gateway_slug, int $subscription_id, string $message, string $level = 'info'): void
    {
        $formatted = arraysubs_prefix_note_with_gateway($gateway_slug, $message);

        self::log($gateway_slug, $level, $message);

        if ($subscription_id > 0 && function_exists('arraysubs_add_subscription_note')) {
            arraysubs_add_subscription_note($subscription_id, $formatted, 'private', 0, [], 'subscription');
        }
    }

    /**
     * Log a payment operation while adding its subscription note exactly once.
     *
     * Raw provider events have their own event IDs, but multiple events can
     * describe the same successful payment. The subscription advisory lock
     * serializes the durable note check and insert across concurrent webhook
     * requests. The note itself is the recovery ledger: an exact-content
     * fallback recognizes notes created before this key existed or notes whose
     * key write was interrupted after the post insert.
     *
     * @param string $gateway_slug      The gateway slug.
     * @param int    $subscription_id   The subscription post ID.
     * @param string $message           The message.
     * @param string $business_reference Stable provider/order payment identity.
     * @param string $level             Log level.
     * @return void
     */
    public static function logPaymentOnce(
        string $gateway_slug,
        int $subscription_id,
        string $message,
        string $business_reference,
        string $level = 'info'
    ): void {
        $formatted = arraysubs_prefix_note_with_gateway($gateway_slug, $message);

        // Keep the WooCommerce log event-per-delivery for provider debugging.
        self::log($gateway_slug, $level, $message);

        if (
            $subscription_id <= 0
            || '' === $business_reference
            || ! function_exists('arraysubs_add_subscription_note')
        ) {
            return;
        }

        $idempotency_key = hash(
            'sha256',
            sanitize_key($gateway_slug) . '|' . $subscription_id . '|' . $business_reference
        );

        $result = self::withSubscriptionLock(
            $subscription_id,
            static function () use ($subscription_id, $formatted, $idempotency_key) {
                if (self::paymentNoteExists($subscription_id, $formatted, $idempotency_key)) {
                    return true;
                }

                $note_id = arraysubs_add_subscription_note(
                    $subscription_id,
                    $formatted,
                    'private',
                    0,
                    [],
                    'subscription',
                    'gateway_payment_succeeded'
                );

                if (is_wp_error($note_id)) {
                    return $note_id;
                }

                update_post_meta((int) $note_id, self::PAYMENT_NOTE_KEY_META, $idempotency_key);

                return true;
            }
        );

        if (is_wp_error($result)) {
            self::log(
                $gateway_slug,
                'warning',
                sprintf(
                    'Could not persist the idempotent payment note for subscription #%d: %s',
                    $subscription_id,
                    $result->get_error_message()
                )
            );
        }
    }

    /**
     * Run a gateway note or notification mutation under the shared
     * subscription advisory lock.
     *
     * @param int      $subscription_id Subscription post ID.
     * @param callable $callback        Locked mutation.
     * @return mixed|\WP_Error Callback result or lock error.
     */
    public static function withSubscriptionLock(int $subscription_id, callable $callback)
    {
        $callback_result = null;
        $lock_result     = GatewayMetaStore::withSubscriptionLock(
            $subscription_id,
            static function () use ($callback, &$callback_result) {
                $callback_result = $callback();

                // GatewayMetaStore deliberately accepts only true or WP_Error
                // so arbitrary callers cannot mistake a partial mutation for a
                // committed one. Adapt richer service-level return values here
                // without weakening that storage contract.
                return is_wp_error($callback_result) ? $callback_result : true;
            }
        );

        return is_wp_error($lock_result) ? $lock_result : $callback_result;
    }

    /**
     * Recover an exact Stripe failure attempt from a legacy four-argument hook.
     *
     * Older Stripe owners did not pass the provider attempt as the fifth
     * `arraysubs_gateway_payment_failed` argument. Recovering by order ID alone
     * would merge unrelated retries, so this method fails closed unless the
     * current unpaid renewal, subscription, customer, gateway, sole charge
     * owner, and every durable PaymentIntent/attempt pointer agree exactly.
     *
     * @param string $gateway_slug    Gateway slug from the failure hook.
     * @param int    $subscription_id Subscription post ID from the hook.
     * @param int    $order_id        Renewal order ID from the hook.
     * @return string Exact Stripe PaymentIntent ID, or an empty string.
     */
    public static function resolveLegacyStripeFailureAttempt(
        string $gateway_slug,
        int $subscription_id,
        int $order_id
    ): string {
        if (
            'stripe' !== sanitize_key($gateway_slug)
            || $subscription_id <= 0
            || $order_id <= 0
            || ! function_exists('wc_get_order')
            || ! function_exists('arraysubs_get_subscription')
            || ! function_exists('arraysubs_subscription_matches_order_customer')
        ) {
            return '';
        }

        $subscription = arraysubs_get_subscription($subscription_id);
        $order        = wc_get_order($order_id);

        if (
            ! $subscription instanceof \WP_Post
            || $subscription_id !== (int) $subscription->ID
            || ! $order instanceof \WC_Order
            || $order_id !== $order->get_id()
            || $order->is_paid()
            || (float) $order->get_total() <= 0.0
            || 'yes' !== (string) $order->get_meta('_is_renewal_order', true)
            || $subscription_id !== absint($order->get_meta('_subscription_id', true))
            || $order_id !== absint(get_post_meta($subscription_id, '_pending_renewal_order_id', true))
            || ! StripeDelegate::ownsGatewayId((string) get_post_meta($subscription_id, '_payment_gateway', true))
            || ! StripeDelegate::ownsGatewayId((string) $order->get_payment_method())
            || 'stripe' !== sanitize_key((string) $order->get_meta('_payment_gateway', true))
            || 'stripe' !== sanitize_key((string) $order->get_meta(ChargeAttemptGuard::META_ATTEMPT_GATEWAY, true))
            || ! arraysubs_subscription_matches_order_customer($order, $subscription_id)
        ) {
            return '';
        }

        try {
            $linked_ids = PaymentMetaNormalizer::findSubscriptionIdsForOrder($order_id);
            $owner_ids  = PaymentMetaNormalizer::findChargeOwnerSubscriptionIdsForOrder($order_id);
        } catch (\Throwable $throwable) {
            return '';
        }

        $linked_ids = array_values(array_unique(array_filter(array_map('absint', $linked_ids))));
        $owner_ids  = array_values(array_unique(array_filter(array_map('absint', $owner_ids))));
        sort($linked_ids, SORT_NUMERIC);
        sort($owner_ids, SORT_NUMERIC);

        if (! in_array($subscription_id, $linked_ids, true) || [$subscription_id] !== $owner_ids) {
            return '';
        }

        $intent_id       = sanitize_text_field(trim((string) $order->get_meta('_stripe_intent_id', true)));
        $attempt_id      = sanitize_text_field(trim((string) $order->get_meta(ChargeAttemptGuard::META_ATTEMPT_ID, true)));
        $attempt_at      = trim((string) $order->get_meta(ChargeAttemptGuard::META_ATTEMPT_AT, true));
        $attempt_result  = sanitize_text_field(trim((string) $order->get_meta(ChargeAttemptGuard::META_ATTEMPT_RESULT, true)));
        $pending_intent  = sanitize_text_field(trim((string) $order->get_meta('_arraysubs_pending_transaction_id', true)));
        $last_transaction = sanitize_text_field(trim((string) $order->get_meta('_last_gateway_transaction_id', true)));

        if (
            '' === $attempt_id
            || '' === $attempt_at
            || false === strtotime($attempt_at . ' UTC')
            || 1 !== preg_match('/^pi_[A-Za-z0-9_-]+$/D', $intent_id)
            || ! hash_equals($intent_id, $attempt_result)
            || ! hash_equals($intent_id, $pending_intent)
            || ! hash_equals($intent_id, $last_transaction)
            || '' !== (string) $order->get_meta('_stripe_charge_id', true)
            || '' !== (string) $order->get_transaction_id()
        ) {
            return '';
        }

        foreach (
            [
                '_arraysubs_payment_action_intent_id',
                '_arraysubs_stripe_retiring_authentication_intent_id',
            ] as $optional_intent_meta
        ) {
            $optional_intent = sanitize_text_field(trim((string) $order->get_meta($optional_intent_meta, true)));
            if ('' !== $optional_intent && ! hash_equals($intent_id, $optional_intent)) {
                return '';
            }
        }

        return $intent_id;
    }

    /**
     * Build one semantic payment-failure effect key.
     *
     * The provider attempt is deliberately required. An order can be retried
     * with the same decline and message, so neither the order nor message is a
     * safe idempotency boundary by itself.
     *
     * @param string $effect             Consumer-specific effect name.
     * @param string $gateway_slug       Gateway slug.
     * @param int    $subscription_id    Subscription post ID.
     * @param int    $order_id           Renewal order ID.
     * @param string $provider_attempt   Exact provider payment/attempt ID.
     * @return string Hashed effect key, or an empty string without exact scope.
     */
    public static function paymentFailureEffectKey(
        string $effect,
        string $gateway_slug,
        int $subscription_id,
        int $order_id,
        string $provider_attempt
    ): string {
        $effect           = sanitize_key($effect);
        $gateway_slug     = sanitize_key($gateway_slug);
        $provider_attempt = sanitize_text_field(trim($provider_attempt));

        if (
            '' === $effect
            || '' === $gateway_slug
            || $subscription_id <= 0
            || '' === $provider_attempt
        ) {
            return '';
        }

        return hash(
            'sha256',
            implode(
                '|',
                [
                    'payment_failure',
                    $effect,
                    $gateway_slug,
                    (string) $subscription_id,
                    (string) max(0, $order_id),
                    $provider_attempt,
                ]
            )
        );
    }

    /**
     * Add one customer-visible failure note for an exact provider attempt.
     *
     * Synchronous renewal handling and the later provider webhook can emit the
     * same lifecycle action concurrently. The shared subscription lock makes
     * the durable note-key check and insert one serialized mutation while still
     * allowing a different provider attempt on the same order to add a note.
     *
     * Existing four-argument hook emitters have no exact provider attempt. They
     * retain the historical append behavior rather than being incorrectly
     * deduplicated by order, time, or message.
     *
     * @param string $gateway_slug       Gateway slug.
     * @param int    $subscription_id    Subscription post ID.
     * @param int    $order_id           Renewal order ID.
     * @param string $provider_attempt   Exact provider payment/attempt ID.
     * @param string $content            Customer-visible note content.
     * @param string $event_type         Structured note event type.
     * @return true|\WP_Error
     */
    public static function addPaymentFailureNoteOnce(
        string $gateway_slug,
        int $subscription_id,
        int $order_id,
        string $provider_attempt,
        string $content,
        string $event_type
    ) {
        if (! function_exists('arraysubs_add_system_note')) {
            return new \WP_Error(
                'arraysubs_payment_failure_note_unavailable',
                __('Subscription notes are not available.', 'arraysubs')
            );
        }

        $effect_key = self::paymentFailureEffectKey(
            'customer_note',
            $gateway_slug,
            $subscription_id,
            $order_id,
            $provider_attempt
        );

        if ('' === $effect_key) {
            $note_id = arraysubs_add_system_note(
                $subscription_id,
                $content,
                'customer',
                'order',
                $event_type
            );

            return is_wp_error($note_id) ? $note_id : true;
        }

        return self::withSubscriptionLock(
            $subscription_id,
            static function () use ($subscription_id, $content, $event_type, $effect_key) {
                if (self::paymentFailureNoteExists($subscription_id, $effect_key)) {
                    return true;
                }

                $note_id = arraysubs_add_system_note(
                    $subscription_id,
                    $content,
                    'customer',
                    'order',
                    $event_type
                );
                if (is_wp_error($note_id)) {
                    return $note_id;
                }

                // Entity-level logging can intentionally suppress note creation.
                // In that case there is no visible side effect to claim.
                if ((int) $note_id <= 0) {
                    return true;
                }

                $stored = add_post_meta(
                    (int) $note_id,
                    self::PAYMENT_FAILURE_NOTE_KEY_META,
                    $effect_key,
                    true
                );
                if (
                    ! $stored
                    && ! hash_equals(
                        $effect_key,
                        (string) get_post_meta(
                            (int) $note_id,
                            self::PAYMENT_FAILURE_NOTE_KEY_META,
                            true
                        )
                    )
                ) {
                    wp_delete_post((int) $note_id, true);

                    return new \WP_Error(
                        'arraysubs_payment_failure_note_key_not_saved',
                        __('The payment failure note could not be recorded safely.', 'arraysubs')
                    );
                }

                return true;
            }
        );
    }

    /**
     * Log a payment failure with subscription and order notes.
     *
     * @param string         $gateway_slug    The gateway slug.
     * @param int            $subscription_id The subscription post ID.
     * @param \WC_Order|null $order           The WooCommerce order.
     * @param string         $error_code      Error code.
     * @param string         $error_message   Error message.
     * @return void
     */
    public static function logPaymentFailure(
        string $gateway_slug,
        int $subscription_id,
        $order,
        string $error_code,
        string $error_message
    ): void {
        $note = arraysubs_prefix_note_with_gateway(
            esc_html($gateway_slug),
            sprintf(
                /* translators: 1: error code, 2: error message */
                __('Payment failed — %1$s: %2$s', 'arraysubs'),
                esc_html($error_code),
                esc_html($error_message)
            )
        );

        // Always log to WC logger (cheap and good for debugging).
        self::log($gateway_slug, 'error', $note);

        // De-duplicate the subscription note so a tight retry/webhook
        // loop does not spam the timeline. The same exact message within
        // the dedupe window is suppressed; a different error code or
        // message goes through.
        if ($subscription_id > 0 && function_exists('arraysubs_add_subscription_note')) {
            if (!self::recentDuplicateNote($subscription_id, $note)) {
                arraysubs_add_subscription_note($subscription_id, $note, 'private', 0, [], 'subscription');
            }
        }

        if ($order instanceof \WC_Order) {
            $order->add_order_note($note);
        }
    }

    /**
     * Whether an identical subscription note was added in the recent
     * past. Used by logPaymentFailure() to avoid duplicate failure notes
     * when a webhook + AS retry both fire for the same payment attempt.
     *
     * Window is short (60s) so legitimate "still failing on next retry"
     * notes a few minutes apart still appear.
     *
     * @param int    $subscription_id Subscription ID.
     * @param string $note            The candidate note text.
     * @param int    $window_seconds  Dedupe window. Default 60s.
     * @return bool True if the same note exists within the window.
     */
    private static function recentDuplicateNote(int $subscription_id, string $note, int $window_seconds = 60): bool
    {
        if (!function_exists('arraysubs_get_subscription_notes')) {
            return false;
        }

        $recent = arraysubs_get_subscription_notes($subscription_id, [
            'per_page' => 5,
            'page'     => 1,
            'orderby'  => 'date',
            'order'    => 'DESC',
        ]);

        if (empty($recent) || !is_array($recent)) {
            return false;
        }

        $cutoff = time() - max(1, $window_seconds);

        foreach ($recent as $existing_note) {
            if (!$existing_note instanceof \WP_Post) {
                continue;
            }
            $note_time = strtotime((string) $existing_note->post_date_gmt);
            if (!$note_time || $note_time < $cutoff) {
                continue;
            }
            // Compare on raw content; sanitization is consistent.
            if (trim((string) $existing_note->post_content) === trim($note)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the semantic payment note already exists for this subscription.
     *
     * @param int    $subscription_id Subscription ID.
     * @param string $note            Fully formatted note content.
     * @param string $idempotency_key Hashed semantic payment key.
     * @return bool
     */
    private static function paymentNoteExists(int $subscription_id, string $note, string $idempotency_key): bool
    {
        if (! function_exists('arraysubs_get_subscription_notes')) {
            return false;
        }

        $notes = arraysubs_get_subscription_notes($subscription_id, [
            'per_page' => -1,
            'page'     => 1,
            'orderby'  => 'date',
            'order'    => 'DESC',
        ]);

        foreach ($notes as $existing_note) {
            if (! $existing_note instanceof \WP_Post) {
                continue;
            }

            $existing_key = (string) get_post_meta(
                $existing_note->ID,
                self::PAYMENT_NOTE_KEY_META,
                true
            );

            if ('' !== $existing_key && hash_equals($idempotency_key, $existing_key)) {
                return true;
            }

            if (trim((string) $existing_note->post_content) === trim($note)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check for a customer failure note with one exact semantic effect key.
     *
     * @param int    $subscription_id Subscription post ID.
     * @param string $effect_key      Hashed provider-attempt effect key.
     * @return bool
     */
    private static function paymentFailureNoteExists(int $subscription_id, string $effect_key): bool
    {
        $note_ids = get_posts([
            'post_type'      => 'arraysubs_sub_note',
            'post_status'    => 'publish',
            'posts_per_page' => 1,
            'fields'         => 'ids',
            'no_found_rows'  => true,
            'meta_query'     => [
                'relation' => 'AND',
                [
                    'key'     => '_subscription_id',
                    'value'   => $subscription_id,
                    'compare' => '=',
                    'type'    => 'NUMERIC',
                ],
                [
                    'key'     => self::PAYMENT_FAILURE_NOTE_KEY_META,
                    'value'   => $effect_key,
                    'compare' => '=',
                ],
            ],
        ]);

        return ! empty($note_ids);
    }
}
