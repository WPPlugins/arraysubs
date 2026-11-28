<?php

/**
 * Gateway Helper Functions
 *
 * Helper functions for automatic payment gateway integration.
 * These functions provide the shared conditions and lookups used by the core
 * gateway system. Operational checks fail closed when a configured host
 * gateway is unavailable, while persisted provider context remains intact.
 *
 * @package ArraySubs\Functions
 * @since 1.0.0
 */

defined('ABSPATH') || exit;

/**
 * Check if a subscription uses an automatic payment gateway.
 *
 * Returns true when: (a) the subscription has a _payment_gateway meta key set,
 * AND (b) the payment engine responds to the arraysubs_is_automatic_payment filter
 * confirming the gateway is registered and enabled.
 *
 * @param int $subscription_id The subscription post ID.
 * @return bool True if the subscription uses an automatic payment gateway.
 */
function arraysubs_is_automatic_payment_subscription(int $subscription_id): bool
{
    if ($subscription_id <= 0) {
        return false;
    }

    $gateway_slug = get_post_meta($subscription_id, '_payment_gateway', true);

    if (empty($gateway_slug)) {
        return false;
    }

    /**
     * Filter whether a subscription uses automatic payments.
     *
     * The core payment engine responds by checking if the gateway slug
     * is registered and enabled in WooCommerce.
     *
     * @param bool $is_automatic Whether automatic payment is active for this subscription.
     * @param int  $subscription_id The subscription post ID.
     */
    return (bool) apply_filters('arraysubs_is_automatic_payment', false, $subscription_id);
}

/**
 * Get the payment gateway slug for a subscription.
 *
 * Returns the gateway slug stored in _payment_gateway meta, filtered
 * through arraysubs_gateway_resolution to allow integrations to override it.
 *
 * @param int $subscription_id The subscription post ID.
 * @return string Gateway slug (e.g. 'stripe') or empty string if manual.
 */
function arraysubs_get_subscription_gateway(int $subscription_id): string
{
    if ($subscription_id <= 0) {
        return '';
    }

    $gateway_slug = get_post_meta($subscription_id, '_payment_gateway', true);

    if (empty($gateway_slug)) {
        return '';
    }

    /**
     * Filter the resolved gateway slug for a subscription.
     *
     * @param string $gateway_slug    The gateway slug from meta.
     * @param int    $subscription_id The subscription post ID.
     */
    return (string) apply_filters('arraysubs_gateway_resolution', $gateway_slug, $subscription_id);
}

/**
 * Get the human-readable title of a subscription's payment gateway.
 *
 * Gateways with an ArraySubs adapter report their own title ("Stripe").
 * Manual gateways such as bacs, cheque and cod have no adapter, so this uses
 * the payment method title stored on the subscription, then the WooCommerce
 * gateway title, and only then the raw gateway ID.
 *
 * @param int    $subscription_id The subscription post ID.
 * @param string $gateway_slug    Gateway ID; defaults to the subscription's `_payment_gateway`.
 * @return string Gateway title, or '' when the subscription has no gateway.
 */
function arraysubs_get_subscription_gateway_title(int $subscription_id, string $gateway_slug = ''): string
{
    if ('' === $gateway_slug && $subscription_id > 0) {
        $gateway_slug = (string) get_post_meta($subscription_id, '_payment_gateway', true);
    }

    if ('' === $gateway_slug) {
        return '';
    }

    $registry = \ArraySubs\Features\AutomaticPayments\Services\GatewayRegistry::class;
    $gateway  = class_exists($registry) ? $registry::get($gateway_slug) : null;
    if ($gateway) {
        $title = trim(wp_strip_all_tags($gateway->getGatewayTitle()));
        if ('' !== $title) {
            return $title;
        }
    }

    $stored_title = $subscription_id > 0
        ? trim(wp_strip_all_tags((string) get_post_meta($subscription_id, '_payment_method_title', true)))
        : '';
    if ('' !== $stored_title) {
        return $stored_title;
    }

    if (function_exists('WC') && WC()->payment_gateways()) {
        $wc_gateway = WC()->payment_gateways()->payment_gateways()[$gateway_slug] ?? null;

        if (is_object($wc_gateway) && method_exists($wc_gateway, 'get_title')) {
            $wc_title = trim(wp_strip_all_tags((string) $wc_gateway->get_title()));
            if ('' !== $wc_title) {
                return $wc_title;
            }
        }
    }

    return $gateway_slug;
}

/**
 * Check if any automatic payment gateways are currently registered and enabled.
 *
 * Queries the core payment registry. Returns false when no automatic gateway
 * is configured and available.
 *
 * @return bool True if at least one automatic payment gateway is available.
 */
function arraysubs_has_automatic_gateways(): bool
{
    /**
     * Filter whether any automatic payment gateways are available.
     *
     * The core payment engine responds through its gateway registry.
     *
     * @param bool $has_gateways Whether any automatic gateways are available.
     */
    return (bool) apply_filters('arraysubs_has_automatic_gateways', false);
}

/**
 * Get the gateway status for a subscription.
 *
 * Returns the _gateway_status meta value which tracks the health of the
 * gateway integration for a specific subscription.
 *
 * @param int $subscription_id The subscription post ID.
 * @return string Status string: 'active', 'inactive', 'errored', 'detached', or empty.
 */
function arraysubs_get_gateway_status(int $subscription_id): string
{
    if ($subscription_id <= 0) {
        return '';
    }

    return (string) get_post_meta($subscription_id, '_gateway_status', true);
}

/**
 * Check for persisted evidence that a provider manages automatic billing.
 *
 * This is intentionally separate from arraysubs_is_automatic_payment_subscription(),
 * which answers whether an installed gateway can charge now. Lifecycle UI must
 * not treat a temporarily unavailable/deactivated provider as manual because a
 * remote schedule may still bill the customer.
 *
 * A bare third-party manual method such as bacs, cheque, or cod is not enough.
 * The identity must be an ArraySubs automatic gateway or be accompanied by
 * provider-owned routing/credential metadata. A bare host-gateway alias (for
 * example a Mollie checkout method without a captured mandate) remains manual.
 *
 * @param int $subscription_id The subscription post ID.
 * @return bool True when persisted automatic billing context exists.
 */
function arraysubs_subscription_has_persisted_automatic_payment_context(int $subscription_id): bool
{
    if ($subscription_id <= 0) {
        return false;
    }

    $known_gateway_slugs = [
        'stripe',
        'mollie',
        'arraysubs_stripe',
        'arraysubs_paypal',
        'arraysubs_paddle',
    ];
    $routing_values = [
        sanitize_key((string) get_post_meta($subscription_id, '_payment_gateway', true)),
        sanitize_key((string) get_post_meta($subscription_id, '_payment_method', true)),
    ];

    foreach (array_unique($routing_values) as $gateway_slug) {
        if (
            in_array($gateway_slug, $known_gateway_slugs, true)
            || strpos($gateway_slug, 'arraysubs_') === 0
        ) {
            return true;
        }
    }

    $managed_context_keys = [
        '_gateway_customer_id',
        '_gateway_payment_method_id',
        '_gateway_session_id',
        '_gateway_mandate_id',
        '_gateway_paypal_subscription_id',
        '_gateway_paypal_plan_id',
        '_gateway_paddle_subscription_id',
        '_gateway_paddle_price_id',
        '_gateway_remote_subscription_id',
        '_gateway_environment',
        '_gateway_host_plugin',
        '_payment_method_source',
    ];
    foreach ($managed_context_keys as $meta_key) {
        if ((string) get_post_meta($subscription_id, $meta_key, true) !== '') {
            return true;
        }
    }

    // A provider-written status (active, inactive, errored, ...) is evidence.
    // `unavailable` is not: core writes it on reactivation only after this
    // check already found an automatic gateway, and that gateway's routing
    // keys stay in place. On its own it would turn a bank transfer
    // subscription into an "automatic" one.
    $gateway_status = sanitize_key((string) get_post_meta($subscription_id, '_gateway_status', true));

    return $gateway_status !== '' && !in_array($gateway_status, ['detached', 'manual', 'unavailable'], true);
}

/**
 * Check if a subscription supports retention offers.
 *
 * Manual renewals are supported by default. Automatic-payment subscriptions
 * are opt-in via a filter so addon gateways can explicitly declare support.
 *
 * @param int $subscription_id The subscription post ID.
 * @return bool True if retention offers should be shown for this subscription.
 */
function arraysubs_subscription_supports_retention_offers(int $subscription_id): bool
{
    if ($subscription_id <= 0) {
        return false;
    }

    $is_automatic = arraysubs_is_automatic_payment_subscription($subscription_id);
    $has_persisted_context = arraysubs_subscription_has_persisted_automatic_payment_context($subscription_id);

    if (!$is_automatic && !$has_persisted_context) {
        return true;
    }

    $gateway_slug = arraysubs_get_subscription_gateway($subscription_id);
    if ($gateway_slug === '') {
        $gateway_slug = sanitize_key((string) get_post_meta($subscription_id, '_payment_method', true));
    }

    /**
     * Filter whether retention offers are supported for a subscription.
     *
     * Addon gateways should explicitly opt in here. Returning false hides
     * retention offers and sends the customer straight to the final cancel
     * confirmation step.
     *
     * @param bool   $supports        Whether retention offers are supported.
     * @param int    $subscription_id The subscription post ID.
     * @param string $gateway_slug    The resolved gateway slug.
     */
    return (bool) apply_filters(
        'arraysubs_subscription_supports_retention_offers',
        false,
        $subscription_id,
        $gateway_slug
    );
}

/**
 * Get retry configuration for a subscription's renewal failures.
 *
 * Returns a normalized array describing how the renewal pipeline should retry
 * after a failed automatic charge. The store-level ladder comes from the
 * `payment_retry` settings (ArraySubs → Renewal Flow → Renewal Settings → Payment Retries).
 * Gateways adjust it per subscription through the `arraysubs_payment_retry_config`
 * filter: Stripe and Mollie publish the store ladder, while PayPal and Paddle
 * switch ArraySubs retries off because they retry on their own side.
 *
 * @param int $subscription_id The subscription post ID.
 * @return array{enabled: bool, max_attempts: int, interval_seconds: int, intervals: array<int, int>}
 */
function arraysubs_get_payment_retry_config(int $subscription_id): array
{
    $settings = \ArraySubs\Supports\Config::get('settings.payment_retry', []);
    $settings = is_array($settings) ? $settings : [];

    $intervals = arraysubs_normalize_retry_intervals($settings['interval_hours'] ?? [24, 24, 24]);

    $defaults = [
        'enabled'              => true,
        'max_attempts'         => count($intervals),
        // Kept for callers that only understand a single interval.
        'interval_seconds'     => $intervals[0],
        'intervals'            => $intervals,
    ];

    /**
     * Filter the retry configuration for a subscription.
     *
     * Gateways hook this to publish their per-gateway retry rules — chiefly to
     * switch retries off entirely when the provider runs its own dunning, so a
     * customer is not chased twice for one failed charge.
     *
     * @param array $config         Default retry configuration.
     * @param int   $subscription_id The subscription post ID.
     */
    $config = apply_filters('arraysubs_payment_retry_config', $defaults, $subscription_id);

    if (! is_array($config)) {
        return $defaults;
    }

    // Already in seconds by this point — both the defaults above and a gateway's
    // getRetryConfig() publish seconds. Re-running the hours normalizer here
    // would multiply them by 3600 a second time.
    $intervals = arraysubs_sanitize_retry_interval_seconds(
        $config['intervals'] ?? $defaults['intervals']
    );

    // A gateway may publish only max_attempts. Stretch or trim the ladder to it
    // rather than silently ignoring one of the two.
    $max_attempts = max(0, (int) ($config['max_attempts'] ?? count($intervals)));

    if ($max_attempts > count($intervals)) {
        $intervals = array_pad($intervals, $max_attempts, (int) end($intervals));
    } elseif ($max_attempts < count($intervals)) {
        $intervals = array_slice($intervals, 0, $max_attempts);
    }

    return [
        'enabled'              => ! empty($config['enabled']),
        'max_attempts'         => $max_attempts,
        'interval_seconds'     => $intervals[0] ?? max(
            HOUR_IN_SECONDS,
            (int) ($config['interval_seconds'] ?? DAY_IN_SECONDS)
        ),
        'intervals'            => $intervals,
    ];
}

/**
 * Normalize a retry ladder into a list of second counts.
 *
 * Store settings always provide three delays, each 6h, 12h, 24h, or 48h.
 * Gateway-filtered intervals are handled separately in seconds below.
 *
 * @param mixed $intervals Raw interval list, in hours.
 * @return array<int, int> Three retry delays in seconds.
 */
function arraysubs_normalize_retry_intervals($intervals): array
{
    $settings = arraysubs_sanitize_payment_retry_settings(['interval_hours' => $intervals]);

    return array_map(static function (int $hours): int {
        return $hours * HOUR_IN_SECONDS;
    }, $settings['interval_hours']);
}

/**
 * Clamp an already-in-seconds retry ladder.
 *
 * @param mixed $intervals Interval list, in seconds.
 * @return array<int, int> Interval seconds, at least one entry.
 */
function arraysubs_sanitize_retry_interval_seconds($intervals): array
{
    $normalized = [];

    foreach ((array) $intervals as $seconds) {
        if (! is_numeric($seconds)) {
            continue;
        }

        // At least an hour, at most a month.
        $normalized[] = max(HOUR_IN_SECONDS, min(30 * DAY_IN_SECONDS, (int) $seconds));
    }

    return [] === $normalized ? [DAY_IN_SECONDS] : array_values($normalized);
}

/**
 * Whether a classified payment failure is one retrying cannot fix.
 *
 * An expired or invalid card, or a decline the issuer will keep making, does not
 * start working because ArraySubs asked again a day later. Retrying it only
 * delays the message that tells the customer to fix their card. A subscription
 * with no stored payment method is the same shape: there is nothing to charge,
 * so the ladder can only burn attempts until the customer supplies one.
 *
 * @param string $category Failure category from arraysubs_classify_payment_failure_reason().
 * @return bool
 */
function arraysubs_is_hard_payment_decline(string $category): bool
{
    $hard = [
        'expired_card',
        'invalid_card',
        'incorrect_cvc',
        'card_declined',
        'authentication_required',
        'missing_payment_method',
    ];

    /**
     * Filter which failure categories count as hard declines.
     *
     * @param array<int, string> $hard     Hard-decline categories.
     * @param string             $category Category being classified.
     */
    $hard = (array) apply_filters('arraysubs_hard_payment_decline_categories', $hard, $category);

    return in_array($category, $hard, true);
}

/**
 * Get the current automatic-payment retry attempt counter for a subscription.
 *
 * Counter is incremented at the moment a retry is scheduled, so a value of N
 * means N retries have been queued or run; the first attempt is 0.
 *
 * @param int $subscription_id The subscription post ID.
 * @return int
 */
function arraysubs_get_payment_retry_attempts(int $subscription_id): int
{
    return (int) get_post_meta($subscription_id, '_payment_retry_attempts', true);
}

/**
 * When the next automatic payment retry will run, or null when none is queued.
 *
 * The retry itself is the queued renewal action; `_payment_retry_next_attempt_at`
 * only records when it was scheduled. An exhausted or stopped ladder, a
 * cancellation, or an unscheduled queue leaves no retry to come, so the time is
 * reported only while a retry action is actually pending.
 *
 * @param int $subscription_id The subscription post ID.
 * @return int|null Unix timestamp (UTC), or null.
 */
function arraysubs_get_payment_retry_next_attempt_at(int $subscription_id): ?int
{
    // Retries and the regular renewal charge share one queued action, so only
    // an open payment failure makes the queued action a retry.
    if (
        $subscription_id <= 0
        || arraysubs_get_payment_retry_attempts($subscription_id) <= 0
        || '' === (string) get_post_meta($subscription_id, '_last_payment_failure', true)
    ) {
        return null;
    }

    $next = \ArraySubs\Supports\ActionScheduler::getNextPendingTime(
        \ArraySubs\Supports\ActionScheduler::HOOK_PROCESS_RENEWAL,
        [$subscription_id],
        \ArraySubs\Supports\ActionScheduler::GROUP_RENEWALS
    );

    if (null !== $next) {
        return $next;
    }

    // Nothing pending, but the retry may be running right now.
    return \ArraySubs\Supports\ActionScheduler::isScheduled(
        \ArraySubs\Supports\ActionScheduler::HOOK_PROCESS_RENEWAL,
        [$subscription_id],
        \ArraySubs\Supports\ActionScheduler::GROUP_RENEWALS
    ) ? time() : null;
}

/**
 * Reset the automatic-payment retry attempt counter and clear the
 * recorded failure state so the admin Retry button disappears.
 *
 * Called after a successful charge (automatic or manual retry), after a
 * gateway-sync reconciliation, or whenever the subscription transitions
 * out of a state where retries make sense.
 *
 * @param int $subscription_id The subscription post ID.
 * @return void
 */
function arraysubs_reset_payment_retry_attempts(int $subscription_id): void
{
    delete_post_meta($subscription_id, '_payment_retry_attempts');
    delete_post_meta($subscription_id, '_payment_retry_last_attempt_at');
    delete_post_meta($subscription_id, '_payment_retry_next_attempt_at');
    delete_post_meta($subscription_id, '_payment_retry_stopped');
    // Mark of a renewal attempt put back after it found the subscription busy
    // (RenewalProcessor::BUSY_REQUEUE_META).
    delete_post_meta($subscription_id, '_renewal_attempt_requeued_busy');
    delete_post_meta($subscription_id, '_last_payment_failure');
    delete_post_meta($subscription_id, '_last_payment_failure_reason');
    delete_post_meta($subscription_id, '_last_payment_failure_category');
    delete_post_meta($subscription_id, '_renewal_failure_resolved');
    delete_post_meta($subscription_id, '_renewal_failure_resolved_at');
    delete_post_meta($subscription_id, '_renewal_failure_resolved_by');
}

/**
 * Get the cancellation source for a subscription.
 *
 * Returns who initiated the cancellation: 'admin', 'customer', 'system',
 * 'gateway' (from webhook), or 'refund'.
 *
 * @param int $subscription_id The subscription post ID.
 * @return string Cancellation source or empty string.
 */
function arraysubs_get_cancellation_source(int $subscription_id): string
{
    if ($subscription_id <= 0) {
        return '';
    }

    return (string) get_post_meta($subscription_id, '_cancellation_source', true);
}

/**
 * Check if auto-renew is enabled for a subscription.
 *
 * Returns true (default) when the subscription has not explicitly
 * disabled auto-renew. Only subscriptions using automatic payment
 * gateways should be checked against this function.
 *
 * When the meta key '_auto_renew' is absent or set to 'on', the function
 * returns true (normal automatic payment behavior). When set to 'off',
 * the subscription will fall back to manual renewal invoices.
 *
 * @param int $subscription_id The subscription post ID.
 * @return bool True if auto-renew is enabled or not explicitly disabled.
 */
function arraysubs_is_auto_renew_enabled(int $subscription_id): bool
{
    if ($subscription_id <= 0) {
        return true;
    }

    $auto_renew = get_post_meta($subscription_id, '_auto_renew', true);

    // Default behavior: auto-renew is enabled when meta is absent or set to 'on'
    return empty($auto_renew) || 'on' === $auto_renew;
}

/**
 * Check if the auto-renew toggle feature is enabled in settings.
 *
 * This is a store-level setting that controls whether customers are
 * allowed to toggle auto-renew on/off from the customer portal.
 *
 * @return bool True if the auto-renew toggle feature is enabled.
 */
function arraysubs_is_auto_renew_toggle_allowed(): bool
{
    if (!function_exists('arraysubs_get_setting')) {
        return false;
    }

    return (bool) arraysubs_get_setting('automatic_payments.allow_auto_renew_toggle', false);
}

/**
 * Classify a payment failure reason into a stable internal category.
 *
 * Gateways pass their most specific code — Stripe's `decline_code` steered by
 * its `advice_code` (see the Stripe delegate's stripeFailureCode()), or the
 * adjacent payload code (Mollie / Paddle / PayPal) — and an optional
 * human-readable message. The category is used to drive consistent customer-facing copy
 * and to gate retry / dunning behavior — e.g. an `expired_card` failure
 * is not worth automatic retries, while `processing_error` usually is.
 *
 * Categories returned (stable identifiers — do not rename without an
 * audit of consumers):
 *  - insufficient_funds
 *  - card_declined
 *  - expired_card
 *  - incorrect_cvc
 *  - authentication_required
 *  - processing_error
 *  - invalid_card
 *  - generic_decline
 *  - missing_payment_method
 *  - unknown
 *
 * @param string $code    Gateway code (e.g. Stripe `decline_code` or `error.code`).
 * @param string $message Optional human message used as a fallback signal.
 * @return string One of the category identifiers above.
 */
function arraysubs_classify_payment_failure_reason(string $code, string $message = ''): string
{
    $code = strtolower(trim($code));
    $message_lower = strtolower($message);

    $direct = [
        'insufficient_funds'              => 'insufficient_funds',
        'card_declined'                   => 'card_declined',
        // Issuer refusals that do not change on their own: the card is
        // lost, stolen, blocked, or the issuer asked not to retry it.
        'lost_card'                       => 'card_declined',
        'stolen_card'                     => 'card_declined',
        'pickup_card'                     => 'card_declined',
        'restricted_card'                 => 'card_declined',
        'fraudulent'                      => 'card_declined',
        'merchant_blacklist'              => 'card_declined',
        'security_violation'              => 'card_declined',
        'card_not_supported'              => 'card_declined',
        'currency_not_supported'          => 'card_declined',
        'invalid_account'                 => 'card_declined',
        'not_permitted'                   => 'card_declined',
        'service_not_allowed'             => 'card_declined',
        'transaction_not_allowed'         => 'card_declined',
        'stop_payment_order'              => 'card_declined',
        'revocation_of_authorization'     => 'card_declined',
        'revocation_of_all_authorizations' => 'card_declined',
        'pin_try_exceeded'                => 'card_declined',
        'do_not_try_again'                => 'card_declined',
        // Bank debits (Stripe ACH, SEPA and other debits) the account holder
        // or their bank refused: asking again does not change the answer.
        'debit_not_authorized'            => 'card_declined',
        'debit_authorization_not_match'   => 'card_declined',
        'debit_blocked'                   => 'card_declined',
        'debit_disputed'                  => 'card_declined',
        'refer_to_customer'               => 'card_declined',
        // Generic issuer declines. They often succeed on a later attempt, so
        // they stay retryable.
        'generic_decline'                 => 'generic_decline',
        'do_not_honor'                    => 'generic_decline',
        // Over the card's credit, balance, or withdrawal limits: the same
        // card can succeed once the limit resets.
        'card_velocity_exceeded'          => 'generic_decline',
        'withdrawal_count_limit_exceeded' => 'generic_decline',
        // Too many declines on this card in a short time; Stripe lets it be
        // charged again after a day.
        'card_decline_rate_limit_exceeded' => 'generic_decline',
        // Over a bank account's debit limits, which reset.
        'charge_exceeds_source_limit'     => 'generic_decline',
        'charge_exceeds_weekly_limit'     => 'generic_decline',
        'call_issuer'                     => 'generic_decline',
        'no_action_taken'                 => 'generic_decline',
        'approve_with_id'                 => 'generic_decline',
        'expired_card'                    => 'expired_card',
        'card_expired'                    => 'expired_card',
        'incorrect_cvc'                   => 'incorrect_cvc',
        'invalid_cvc'                     => 'incorrect_cvc',
        'incorrect_number'                => 'invalid_card',
        'invalid_number'                  => 'invalid_card',
        'invalid_expiry_month'            => 'invalid_card',
        'invalid_expiry_year'             => 'invalid_card',
        'incorrect_zip'                   => 'invalid_card',
        'incorrect_pin'                   => 'invalid_card',
        'invalid_pin'                     => 'invalid_card',
        'new_account_information_available' => 'invalid_card',
        'confirm_card_data'               => 'invalid_card',
        // A bank account that can no longer be debited: closed, missing,
        // frozen, restricted, or now owned by someone else.
        'account_closed'                  => 'invalid_card',
        'no_account'                      => 'invalid_card',
        'invalid_account_number'          => 'invalid_card',
        'account_frozen'                  => 'invalid_card',
        'bank_account_restricted'         => 'invalid_card',
        'bank_account_unusable'           => 'invalid_card',
        'bank_ownership_changed'          => 'invalid_card',
        'authentication_required'         => 'authentication_required',
        'requires_action'                 => 'authentication_required',
        'offline_pin_required'            => 'authentication_required',
        'online_or_offline_pin_required'  => 'authentication_required',
        'processing_error'                => 'processing_error',
        'issuer_not_available'            => 'processing_error',
        'reenter_transaction'             => 'processing_error',
        'duplicate_transaction'           => 'processing_error',
        'rate_limit'                      => 'processing_error',
        'try_again_later'                 => 'processing_error',
        'generic_could_not_process'       => 'processing_error',
        // Stripe pre-charge verification could not reach or re-read the
        // provider. Nothing was charged and a later attempt can succeed.
        'renewal_payment_method_verification_failed' => 'processing_error',
        'renewal_payment_method_binding_changed'     => 'processing_error',
        'renewal_payment_method_type_sync_failed'    => 'processing_error',
        // Not a decline: the subscription has no reusable customer/method to
        // charge at all. Left unclassified it reads as `unknown`, which keeps
        // the retry ladder running against a charge that can never be sent and
        // suppresses the note telling the customer to add a payment method.
        'missing_credentials'             => 'missing_payment_method',
        // The stored Stripe method is not an attached, reusable credential of
        // the subscription's customer, so no charge can be sent with it.
        'renewal_payment_method_binding_invalid' => 'missing_payment_method',
    ];

    if (isset($direct[$code])) {
        return $direct[$code];
    }

    // Fallback: sniff common phrases when only a free-text message is available.
    if ($message_lower !== '') {
        if (str_contains($message_lower, 'insufficient')) {
            return 'insufficient_funds';
        }
        if (str_contains($message_lower, 'expired')) {
            return 'expired_card';
        }
        if (str_contains($message_lower, 'cvc') || str_contains($message_lower, 'security code')) {
            return 'incorrect_cvc';
        }
        if (str_contains($message_lower, 'authenticate') || str_contains($message_lower, '3d secure')) {
            return 'authentication_required';
        }
        if (str_contains($message_lower, 'declined')) {
            return 'card_declined';
        }
    }

    return 'unknown';
}

/**
 * Map a payment failure category to a customer-facing description.
 *
 * @param string $category Category from arraysubs_classify_payment_failure_reason().
 * @return string Translated short description suitable for emails and notes.
 */
function arraysubs_describe_payment_failure_category(string $category): string
{
    switch ($category) {
        case 'insufficient_funds':
            return __('insufficient funds', 'arraysubs');
        case 'card_declined':
            return __('the card issuer or bank refused the payment', 'arraysubs');
        case 'generic_decline':
            return __('the card was declined', 'arraysubs');
        case 'expired_card':
            return __('the card has expired', 'arraysubs');
        case 'incorrect_cvc':
            return __('the card security code (CVC) was incorrect', 'arraysubs');
        case 'invalid_card':
            return __('the payment details on file are invalid', 'arraysubs');
        case 'authentication_required':
            return __('the bank requires customer authentication (3D Secure)', 'arraysubs');
        case 'processing_error':
            return __('a temporary processing error occurred at the gateway', 'arraysubs');
        case 'missing_payment_method':
            return __('no reusable payment method is stored for this subscription', 'arraysubs');
        case 'unknown':
        default:
            return __('an unknown error', 'arraysubs');
    }
}

/**
 * Whether a subscription is waiting on a gateway charge that is still settling.
 *
 * Some payment instruments do not settle in the request that submits them.
 * SEPA Direct Debit through Mollie is the current example: the debit is
 * accepted immediately but can take days to clear, and the renewal order sits
 * unpaid the whole time. That is money in flight, not a failed payment.
 *
 * Dunning must not run its clock against such an order — putting the
 * subscription on hold, and later cancelling it, while the customer's bank is
 * still processing the debit means the money arrives after the subscription is
 * gone. Every grace-period sweep therefore asks this question first.
 *
 * The free core has no way to know a gateway's settlement semantics, so it
 * answers false and lets the gateway integration (Pro) speak for itself.
 *
 * @param int           $subscription_id Subscription ID.
 * @param \WC_Order|null $order          Optional renewal order under consideration.
 * @return bool True while a charge is still legitimately in flight.
 */
function arraysubs_is_awaiting_gateway_settlement(int $subscription_id, $order = null): bool
{
    /**
     * Filter whether a subscription is waiting on a gateway charge to settle.
     *
     * Returning true pauses the grace-period and cancellation sweeps for this
     * subscription. Implementations must return false once the settlement
     * window has passed, or the subscription would never be dunned at all.
     *
     * @param bool           $awaiting        Current decision (false in core).
     * @param int            $subscription_id Subscription ID.
     * @param \WC_Order|null $order           Renewal order, when known.
     */
    return (bool) apply_filters(
        'arraysubs_is_awaiting_gateway_settlement',
        false,
        $subscription_id,
        $order
    );
}
