<?php

/**
 * Pending Renewal Order Cancellation
 *
 * @package ArraySubs\Features\Subscriptions\Services
 */

namespace ArraySubs\Features\Subscriptions\Services;

defined('ABSPATH') || exit;

use ArraySubs\Features\AutomaticPayments\Services\ChargeAttemptGuard;
use ArraySubs\Features\AutomaticPayments\Services\PaymentLoggingService;
use ArraySubs\Features\AutomaticPayments\Services\PaymentMetaNormalizer;
use ArraySubs\Features\AutomaticPayments\Services\RenewalPaySettlementGuard;
use ArraySubs\Supports\ActionScheduler;

/**
 * Retire one exact unpaid renewal invoice before something replaces it:
 * an immediate cancellation, or a payment an administrator records or skips.
 */
final class PendingRenewalOrderCancellation
{
    /**
     * Stateless helper; do not instantiate through the feature loader.
     *
     * @var bool
     */
    public static $loadable = false;

    /**
     * The subscription is cancelled immediately after the invoice.
     */
    public const PURPOSE_IMMEDIATE_CANCELLATION = 'immediate_cancellation';

    /**
     * An administrator recorded a manual payment that replaces the invoice.
     */
    public const PURPOSE_MANUAL_PAYMENT = 'manual_payment';

    /**
     * An administrator skipped the renewal the invoice bills.
     */
    public const PURPOSE_SKIPPED_PAYMENT = 'skipped_payment';

    private const PURPOSES = [
        self::PURPOSE_IMMEDIATE_CANCELLATION,
        self::PURPOSE_MANUAL_PAYMENT,
        self::PURPOSE_SKIPPED_PAYMENT,
    ];

    /**
     * Payment methods whose on-hold invoice waits for money sent outside the
     * store, which only the merchant can confirm.
     */
    private const OFFLINE_GATEWAYS = ['bacs', 'cheque', 'cod'];

    /**
     * Customer-action markers. While one names the invoice, the customer can
     * still complete a payment for it.
     */
    private const PAYMENT_ACTION_META = [
        '_arraysubs_payment_action_intent_id',
        '_arraysubs_payment_action_url',
        '_arraysubs_stripe_retiring_authentication_intent_id',
    ];

    private const ERROR_META = '_arraysubs_immediate_cancellation_order_error';

    private const ERROR_HASH_META = '_arraysubs_immediate_cancellation_order_error_hash';

    /**
     * Invoice meta ('yes') a manual payment sets before the invoice is
     * retired: the payment covered only the invoice's total after store
     * credit, so the credit applied to it stays used. Removed again when the
     * retirement is refused.
     */
    public const KEEP_CREDIT_META = '_arraysubs_retire_keep_credit';

    /**
     * Invoice meta a retirement listener writes: store credit it gave back
     * because the invoice was retired. Core reports it with a manual payment.
     */
    public const CREDIT_RESTORED_META = '_arraysubs_retired_credit_restored';

    /**
     * Invoice meta a retirement listener writes: store credit it left used
     * because KEEP_CREDIT_META was set. Later reversals must not restore it.
     */
    public const CREDIT_KEPT_META = '_arraysubs_retired_credit_kept';

    /**
     * Whether prepare() could retire the invoice, without changing anything.
     *
     * Runs prepare()'s resolution read-only, so a caller can refuse before a
     * step that cannot be undone (closing a Stripe authentication request).
     * The traces such a customer action leaves on its invoice (its closed
     * attempt result and payment references) are left to that step and to
     * prepare(), which stays the authoritative check. No gateway is asked,
     * and a refusal is neither recorded nor logged.
     *
     * The caller owns the subscription mutation lock.
     *
     * @param int    $subscription_id Subscription post ID.
     * @param string $purpose         One of the PURPOSE_* constants.
     * @return int|\WP_Error The invoice prepare() would retire, 0 when none is open.
     */
    public static function check(int $subscription_id, string $purpose = self::PURPOSE_IMMEDIATE_CANCELLATION)
    {
        $subscription_id = absint($subscription_id);
        if (!in_array($purpose, self::PURPOSES, true)) {
            return self::error(
                'arraysubs_pending_renewal_order_purpose_invalid',
                __('The renewal order cannot be retired for this request.', 'arraysubs'),
                0,
                false
            );
        }

        if (
            $subscription_id <= 0
            || !ActionScheduler::ownsLock(
                ActionScheduler::HOOK_SUBSCRIPTION_MUTATION,
                [$subscription_id]
            )
        ) {
            return new \WP_Error(
                'arraysubs_pending_renewal_order_lifecycle_lock_missing',
                self::copy($purpose, 'lock_missing')
            );
        }

        $resolved = self::resolve($subscription_id, $purpose, true);
        if (true === $resolved) {
            return 0;
        }

        return is_wp_error($resolved) ? $resolved : $resolved->get_id();
    }

    /**
     * Cancel the exact canonical unpaid renewal order, if one exists.
     *
     * The caller owns the subscription mutation lock. This method nests the
     * canonical order-payment lock so provider completion and invoice
     * retirement cannot mutate the same order concurrently.
     *
     * Immediate cancellation records a refusal on the subscription. For an
     * administrator's manual or skipped payment the caller reports it and
     * nothing else changed, so it is only logged. Those two purposes also
     * refuse while the gateway reports the payment settling or already taken,
     * and may retire a failed invoice whose closed charge attempt left
     * provider references once its gateway confirms it took no money.
     *
     * @param int    $subscription_id Subscription post ID.
     * @param string $purpose         One of the PURPOSE_* constants.
     * @return int|\WP_Error Cancelled order ID, or 0 when no invoice was payable.
     */
    public static function prepare(int $subscription_id, string $purpose = self::PURPOSE_IMMEDIATE_CANCELLATION)
    {
        $subscription_id = absint($subscription_id);
        if (!in_array($purpose, self::PURPOSES, true)) {
            return self::error(
                'arraysubs_pending_renewal_order_purpose_invalid',
                __('The renewal order cannot be retired for this request.', 'arraysubs'),
                0,
                false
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
                    'arraysubs_pending_renewal_order_lifecycle_lock_missing',
                    self::copy($purpose, 'lock_missing')
                ),
                $purpose
            );
        }

        $resolved = self::resolve($subscription_id, $purpose);
        if (true === $resolved) {
            if (self::PURPOSE_IMMEDIATE_CANCELLATION === $purpose) {
                self::clearFailure($subscription_id);
            }
            return 0;
        }
        if (is_wp_error($resolved)) {
            return self::recordFailure($subscription_id, $resolved, $purpose);
        }

        $order_id = $resolved->get_id();
        if (!ActionScheduler::acquireLock(
            ActionScheduler::HOOK_GATEWAY_ORDER_PAYMENT,
            [$order_id]
        )) {
            return self::recordFailure(
                $subscription_id,
                self::error(
                    'arraysubs_pending_renewal_order_payment_lock_busy',
                    self::copy($purpose, 'payment_lock_busy', $order_id),
                    $order_id
                ),
                $purpose
            );
        }

        try {
            // Re-authorize after acquiring the order-payment lock. The first
            // read selected the exact lock target; this read permits mutation.
            $resolved = self::resolveLocked($subscription_id, $order_id, $purpose);
            if (is_wp_error($resolved)) {
                return self::recordFailure($subscription_id, $resolved, $purpose);
            }

            $order = $resolved;
            $provider_verified = false;
            if (self::needsProviderProof($subscription_id, $order, $purpose)) {
                $proof = self::verifyNoProviderCharge($subscription_id, $order, $purpose);
                if (is_wp_error($proof)) {
                    return self::recordFailure($subscription_id, $proof, $purpose);
                }
                $provider_verified = true;

                // The provider read can change the order: a charge it found
                // completes it, a payment it sees settling marks it.
                $resolved = self::resolveLocked($subscription_id, $order_id, $purpose);
                if (is_wp_error($resolved)) {
                    return self::recordFailure($subscription_id, $resolved, $purpose);
                }
                $order = $resolved;
            }

            if (!$order->has_status('cancelled')) {
                try {
                    $order->update_status(
                        'cancelled',
                        self::copy($purpose, 'order_note'),
                        true
                    );
                } catch (\Throwable $throwable) {
                    return self::recordFailure(
                        $subscription_id,
                        self::error(
                            'arraysubs_pending_renewal_order_cancel_failed',
                            self::copy($purpose, 'cancel_failed'),
                            $order_id
                        ),
                        $purpose
                    );
                }
            }

            $verified_order = self::reloadOrder($order_id);
            $verified_settlement = $verified_order instanceof \WC_Order
                ? self::validateNoSettlement($subscription_id, $verified_order, $purpose, $provider_verified)
                : self::error(
                    'arraysubs_pending_renewal_order_reload_failed',
                    self::copy($purpose, 'reload_failed'),
                    $order_id
                );
            if (
                !$verified_order instanceof \WC_Order
                || !$verified_order->has_status('cancelled')
                || $verified_order->is_paid()
                || $verified_order->get_date_paid()
                || is_wp_error(self::validateIdentity($subscription_id, $verified_order, $purpose))
                || is_wp_error($verified_settlement)
            ) {
                return self::recordFailure(
                    $subscription_id,
                    self::error(
                        'arraysubs_pending_renewal_order_cancel_not_confirmed',
                        self::copy($purpose, 'cancel_not_confirmed'),
                        $order_id
                    ),
                    $purpose
                );
            }

            $pointer = absint(get_post_meta(
                $subscription_id,
                '_pending_renewal_order_id',
                true
            ));
            if ($pointer > 0 && $pointer !== $order_id) {
                return self::recordFailure(
                    $subscription_id,
                    self::error(
                        'arraysubs_pending_renewal_order_pointer_changed',
                        self::copy($purpose, 'pointer_changed', $order_id),
                        $order_id
                    ),
                    $purpose
                );
            }

            // Compare-and-delete semantics: never remove a newer pointer.
            if ($pointer === $order_id) {
                delete_post_meta(
                    $subscription_id,
                    '_pending_renewal_order_id',
                    $order_id
                );
            }
            clean_post_cache($subscription_id);
            wp_cache_delete($subscription_id, 'post_meta');

            if (absint(get_post_meta($subscription_id, '_pending_renewal_order_id', true)) > 0) {
                return self::recordFailure(
                    $subscription_id,
                    self::error(
                        'arraysubs_pending_renewal_order_pointer_not_cleared',
                        self::copy($purpose, 'pointer_not_cleared'),
                        $order_id
                    ),
                    $purpose
                );
            }

            if (self::PURPOSE_IMMEDIATE_CANCELLATION === $purpose) {
                self::clearFailure($subscription_id);
            }

            // Observability is deliberately non-authoritative. A logger or
            // note-store failure after the confirmed order mutation must not
            // strand the subscription in its old lifecycle state.
            try {
                PaymentLoggingService::logPaymentOnce(
                    'system',
                    $subscription_id,
                    self::copy($purpose, 'log', $order_id),
                    sprintf('%1$s|order:%2$d', self::logKeyPrefix($purpose), $order_id)
                );
            } catch (\Throwable $throwable) {
                // The exact order cancellation and pointer read-back already
                // succeeded; logging cannot revoke that durable proof.
            }

            try {
                /**
                 * Fires after an unpaid renewal invoice was cancelled and
                 * unlinked from its subscription because something replaced it.
                 *
                 * Fires again when a retry finds the invoice already cancelled
                 * but still linked, so listeners must be idempotent. Store
                 * credit applied to the invoice is restored here (Pro), or
                 * kept used when a manual payment set KEEP_CREDIT_META; the
                 * listener records which in CREDIT_RESTORED_META or
                 * CREDIT_KEPT_META on the invoice.
                 *
                 * @param int    $subscription_id Subscription ID.
                 * @param int    $order_id        Cancelled renewal order ID.
                 * @param string $purpose         'immediate_cancellation', 'manual_payment' or 'skipped_payment'.
                 */
                do_action('arraysubs_pending_renewal_order_retired', $subscription_id, $order_id, $purpose);
            } catch (\Throwable $throwable) {
                // A listener cannot revoke the confirmed retirement.
            }

            return $order_id;
        } finally {
            ActionScheduler::releaseLock(
                ActionScheduler::HOOK_GATEWAY_ORDER_PAYMENT,
                [$order_id]
            );
        }
    }

    /**
     * Re-resolve under the order-payment lock and require the same order.
     *
     * @return \WC_Order|\WP_Error
     */
    private static function resolveLocked(int $subscription_id, int $order_id, string $purpose)
    {
        $resolved = self::resolve($subscription_id, $purpose);
        if (is_wp_error($resolved)) {
            return $resolved;
        }
        if (true === $resolved || $resolved->get_id() !== $order_id) {
            return self::error(
                'arraysubs_pending_renewal_order_context_changed',
                self::copy($purpose, 'context_changed', $order_id),
                $order_id
            );
        }

        return $resolved;
    }

    /**
     * Resolve no order or one exact, sole-owned renewal order.
     *
     * @param bool $before_action_close True for check(): an open customer
     *                                  action's provider traces are not
     *                                  judged yet.
     * @return true|\WC_Order|\WP_Error
     */
    private static function resolve(int $subscription_id, string $purpose, bool $before_action_close = false)
    {
        clean_post_cache($subscription_id);
        wp_cache_delete($subscription_id, 'post_meta');

        $subscription = function_exists('arraysubs_get_subscription')
            ? arraysubs_get_subscription($subscription_id)
            : null;
        if (!$subscription instanceof \WP_Post) {
            return self::error(
                'arraysubs_pending_renewal_order_subscription_missing',
                self::copy($purpose, 'subscription_missing')
            );
        }

        $pending_order_id = absint(get_post_meta(
            $subscription_id,
            '_pending_renewal_order_id',
            true
        ));
        $open_order_ids = self::findOpenRenewalOrderIds($subscription_id, $purpose);
        if (is_wp_error($open_order_ids)) {
            return $open_order_ids;
        }
        if (count($open_order_ids) > 1) {
            return self::error(
                'arraysubs_pending_renewal_order_ambiguous',
                self::copy($purpose, 'several_open'),
                $pending_order_id,
                false
            );
        }

        if ($pending_order_id <= 0) {
            return empty($open_order_ids)
                ? true
                : self::error(
                    'arraysubs_pending_renewal_order_pointer_missing',
                    self::copy($purpose, 'pointer_missing', (int) reset($open_order_ids)),
                    (int) reset($open_order_ids),
                    false
                );
        }

        $order = self::reloadOrder($pending_order_id);
        if (!$order instanceof \WC_Order) {
            return self::error(
                'arraysubs_pending_renewal_order_missing',
                self::copy($purpose, 'missing'),
                $pending_order_id,
                false
            );
        }

        $identity = self::validateIdentity($subscription_id, $order, $purpose);
        if (is_wp_error($identity)) {
            return $identity;
        }

        if ($order->is_paid() || $order->get_date_paid()) {
            return self::error(
                'arraysubs_pending_renewal_order_paid',
                self::copy($purpose, 'paid', $pending_order_id),
                $pending_order_id,
                false
            );
        }

        // An invoice whose gateway can prove it took no money passes here;
        // prepare() asks the gateway under the order-payment lock before it
        // cancels the invoice, and the read-back requires that answer.
        $settlement = self::validateNoSettlement(
            $subscription_id,
            $order,
            $purpose,
            self::providerProofApplies($subscription_id, $order, $purpose),
            $before_action_close && self::hasCustomerAction($subscription_id, $order)
        );
        if (is_wp_error($settlement)) {
            return $settlement;
        }

        if ($order->has_status('cancelled')) {
            return empty($open_order_ids)
                ? $order
                : self::error(
                    'arraysubs_pending_renewal_order_ambiguous',
                    self::copy($purpose, 'another_open', (int) reset($open_order_ids)),
                    (int) reset($open_order_ids),
                    false
                );
        }

        if (
            1 !== count($open_order_ids)
            || $pending_order_id !== (int) reset($open_order_ids)
        ) {
            return self::error(
                'arraysubs_pending_renewal_order_ambiguous',
                self::copy(
                    $purpose,
                    'not_exact',
                    empty($open_order_ids) ? $pending_order_id : (int) reset($open_order_ids)
                ),
                $pending_order_id,
                false
            );
        }

        if (!$order->has_status(['pending', 'failed'])) {
            $key = 'processing';
            if (self::PURPOSE_IMMEDIATE_CANCELLATION !== $purpose) {
                if (!$order->has_status('on-hold')) {
                    $key = 'not_replaceable';
                } elseif (in_array((string) $order->get_payment_method(), self::OFFLINE_GATEWAYS, true)) {
                    $key = 'offline_hold';
                } else {
                    $key = 'settling';
                }
            }

            return self::error(
                'arraysubs_pending_renewal_order_processing',
                self::copy($purpose, $key, $pending_order_id),
                $pending_order_id,
                false
            );
        }

        return $order;
    }

    /**
     * Prove canonical relationship, customer, and sole charge ownership.
     *
     * @return true|\WP_Error
     */
    private static function validateIdentity(int $subscription_id, \WC_Order $order, string $purpose)
    {
        try {
            $linked_ids = PaymentMetaNormalizer::findSubscriptionIdsForOrder($order->get_id());
            $owner_ids = PaymentMetaNormalizer::findChargeOwnerSubscriptionIdsForOrder($order->get_id());
        } catch (\Throwable $throwable) {
            return self::error(
                'arraysubs_pending_renewal_order_binding_unreadable',
                self::copy($purpose, 'binding_unreadable'),
                $order->get_id(),
                false
            );
        }

        sort($linked_ids, SORT_NUMERIC);
        sort($owner_ids, SORT_NUMERIC);

        $customer_matches = function_exists('arraysubs_subscription_matches_order_customer')
            ? arraysubs_subscription_matches_order_customer($order, $subscription_id)
            : absint(get_post_meta($subscription_id, '_customer_id', true)) === (int) $order->get_customer_id();

        if (
            'yes' !== (string) $order->get_meta('_is_renewal_order', true)
            || $subscription_id !== absint($order->get_meta('_subscription_id', true))
            || [$subscription_id] !== $owner_ids
            || !in_array($subscription_id, $linked_ids, true)
            || !$customer_matches
        ) {
            return self::error(
                'arraysubs_pending_renewal_order_binding_invalid',
                self::copy($purpose, 'binding_invalid'),
                $order->get_id(),
                false
            );
        }

        return true;
    }

    /**
     * Refuse every local sign that money is paid, moving, or unknown.
     *
     * A deadline or an open charge attempt always refuses. A closed attempt
     * with a provider result, or a stored provider reference, refuses unless
     * the gateway confirmed the invoice took no money ($provider_verified) and
     * providerProofApplies() allows that proof, or the caller judges them
     * later ($traces_judged_later: an open customer action not closed yet).
     *
     * @return true|\WP_Error
     */
    private static function validateNoSettlement(
        int $subscription_id,
        \WC_Order $order,
        string $purpose,
        bool $provider_verified = false,
        bool $traces_judged_later = false
    ) {
        if (self::PURPOSE_IMMEDIATE_CANCELLATION !== $purpose) {
            if ('' !== RenewalPaySettlementGuard::receivedPayment($order)) {
                return self::error(
                    'arraysubs_pending_renewal_order_payment_received',
                    self::copy($purpose, 'received', $order->get_id()),
                    $order->get_id(),
                    false
                );
            }

            if (
                (function_exists('arraysubs_is_awaiting_gateway_settlement')
                    && arraysubs_is_awaiting_gateway_settlement($subscription_id, $order))
                || RenewalPaySettlementGuard::isSettling($order)
            ) {
                return self::error(
                    'arraysubs_pending_renewal_order_settling',
                    self::copy($purpose, 'settling', $order->get_id()),
                    $order->get_id()
                );
            }
        }

        $proven = $traces_judged_later
            || ($provider_verified && self::providerProofApplies($subscription_id, $order, $purpose));
        $attempt_id = (string) $order->get_meta(ChargeAttemptGuard::META_ATTEMPT_ID, true);
        $attempt_result = (string) $order->get_meta(ChargeAttemptGuard::META_ATTEMPT_RESULT, true);

        if (
            '' !== (string) $order->get_meta('_arraysubs_pending_deadline', true)
            || ('' !== $attempt_id && '' === $attempt_result)
            || (self::hasClosedAttemptResult($order) && !$proven)
        ) {
            return self::error(
                'arraysubs_pending_renewal_order_settlement_unknown',
                self::copy($purpose, 'settlement_unknown', $order->get_id()),
                $order->get_id()
            );
        }

        if (self::hasPaymentReference($order) && !$proven) {
            return self::error(
                'arraysubs_pending_renewal_order_payment_reference_present',
                self::copy($purpose, 'reference_present', $order->get_id()),
                $order->get_id()
            );
        }

        return true;
    }

    /**
     * Whether the invoice's closed charge attempt recorded a provider result.
     */
    private static function hasClosedAttemptResult(\WC_Order $order): bool
    {
        return !in_array(
            (string) $order->get_meta(ChargeAttemptGuard::META_ATTEMPT_RESULT, true),
            ['', 'no_charge'],
            true
        );
    }

    /**
     * Whether the invoice still stores a provider payment reference.
     */
    private static function hasPaymentReference(\WC_Order $order): bool
    {
        $payment_references = [
            (string) $order->get_transaction_id(),
            (string) $order->get_meta('_arraysubs_pending_transaction_id', true),
            (string) $order->get_meta('_last_gateway_transaction_id', true),
            (string) $order->get_meta('_stripe_intent_id', true),
            (string) $order->get_meta('_stripe_charge_id', true),
            (string) $order->get_meta('_mollie_payment_id', true),
            (string) $order->get_meta('_paddle_transaction_id', true),
        ];

        return !empty(array_filter($payment_references, static fn($value): bool => '' !== $value));
    }

    /**
     * Whether a gateway's no-money answer may clear the invoice's provider
     * traces: only for an administrator's manual or skipped payment, only on
     * a failed invoice (or one a retry finds already cancelled), and never
     * while a customer action for it is open. A pending invoice with provider
     * references stays refused: its payment may be in flight.
     */
    private static function providerProofApplies(int $subscription_id, \WC_Order $order, string $purpose): bool
    {
        if (
            self::PURPOSE_IMMEDIATE_CANCELLATION === $purpose
            || !$order->has_status(['failed', 'cancelled'])
        ) {
            return false;
        }

        return !self::hasCustomerAction($subscription_id, $order);
    }

    /**
     * Whether a customer-action marker names the invoice or the subscription.
     */
    private static function hasCustomerAction(int $subscription_id, \WC_Order $order): bool
    {
        foreach (self::PAYMENT_ACTION_META as $meta_key) {
            if (
                '' !== (string) $order->get_meta($meta_key, true)
                || '' !== (string) get_post_meta($subscription_id, $meta_key, true)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the invoice may be retired only after its gateway confirms it
     * took no money.
     */
    private static function needsProviderProof(int $subscription_id, \WC_Order $order, string $purpose): bool
    {
        return self::providerProofApplies($subscription_id, $order, $purpose)
            && (self::hasClosedAttemptResult($order) || self::hasPaymentReference($order));
    }

    /**
     * Ask the gateway whether the invoice took money, through the pre-retry
     * verification the retry runner uses. Called under the order-payment
     * lock. A gateway that finds the charge may complete the invoice itself.
     *
     * @return true|\WP_Error True only for a conclusive no-charge answer.
     */
    private static function verifyNoProviderCharge(int $subscription_id, \WC_Order $order, string $purpose)
    {
        $defaults = [
            'found'          => false,
            'charged'        => false,
            'conclusive'     => false,
            'completed'      => false,
            'transaction_id' => '',
            'message'        => '',
            'raw'            => [],
        ];

        try {
            $verification = apply_filters(
                'arraysubs_pre_retry_charge_verification',
                $defaults,
                $subscription_id,
                $order
            );
        } catch (\Throwable $throwable) {
            $verification = $defaults;
        }
        $verification = is_array($verification) ? $verification : $defaults;

        if (!empty($verification['charged'])) {
            return self::error(
                'arraysubs_pending_renewal_order_paid_at_gateway',
                self::copy($purpose, 'paid_at_gateway', $order->get_id()),
                $order->get_id(),
                false
            );
        }

        if (empty($verification['conclusive'])) {
            return self::error(
                'arraysubs_pending_renewal_order_provider_unverified',
                self::copy($purpose, 'provider_unverified', $order->get_id()),
                $order->get_id()
            );
        }

        return true;
    }

    /**
     * Find bounded, nonterminal unpaid renewal orders for this subscription.
     *
     * @return int[]|\WP_Error
     */
    private static function findOpenRenewalOrderIds(int $subscription_id, string $purpose)
    {
        if (
            !function_exists('wc_get_order_statuses')
            || !function_exists('wc_get_orders')
        ) {
            return self::error(
                'arraysubs_pending_renewal_order_lookup_unavailable',
                self::copy($purpose, 'lookup')
            );
        }

        $paid_statuses = function_exists('wc_get_is_paid_statuses')
            ? (array) wc_get_is_paid_statuses()
            : ['processing', 'completed'];
        $statuses = array_map(
            static fn($status): string => str_replace('wc-', '', (string) $status),
            array_keys(wc_get_order_statuses())
        );
        $statuses = array_values(array_diff(
            $statuses,
            array_merge($paid_statuses, ['cancelled', 'refunded'])
        ));

        if (empty($statuses)) {
            return self::error(
                'arraysubs_pending_renewal_order_lookup_unavailable',
                self::copy($purpose, 'lookup')
            );
        }

        try {
            $orders = wc_get_orders([
                'limit'      => 3,
                'return'     => 'objects',
                'status'     => $statuses,
                'meta_query' => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
                    'relation' => 'AND',
                    [
                        'key'     => '_subscription_id',
                        'value'   => $subscription_id,
                        'compare' => '=',
                        'type'    => 'NUMERIC',
                    ],
                    [
                        'key'   => '_is_renewal_order',
                        'value' => 'yes',
                    ],
                ],
            ]);
        } catch (\Throwable $throwable) {
            return self::error(
                'arraysubs_pending_renewal_order_lookup_failed',
                self::copy($purpose, 'lookup')
            );
        }

        $order_ids = [];
        foreach ((array) $orders as $order) {
            if (
                !$order instanceof \WC_Order
                || $order->is_paid()
                || $order->has_status(['cancelled', 'refunded'])
                || 'yes' !== (string) $order->get_meta('_is_renewal_order', true)
                || $subscription_id !== absint($order->get_meta('_subscription_id', true))
            ) {
                continue;
            }

            $order_ids[$order->get_id()] = $order->get_id();
        }

        return array_values($order_ids);
    }

    /**
     * Authoritatively reload an HPOS or CPT-backed order.
     */
    private static function reloadOrder(int $order_id): ?\WC_Order
    {
        $order = wc_get_order($order_id);
        if (!$order instanceof \WC_Order) {
            return null;
        }

        try {
            $order->get_data_store()->read($order);
            $order->read_meta_data(true);
        } catch (\Throwable $throwable) {
            return null;
        }

        return $order;
    }

    /**
     * Build an operator-safe failure result.
     */
    private static function error(
        string $code,
        string $message,
        int $order_id = 0,
        bool $retryable = true
    ): \WP_Error {
        return new \WP_Error(
            sanitize_key($code),
            $message,
            [
                'retryable'               => $retryable,
                'reconciliation_required' => !$retryable,
                'order_id'                => absint($order_id),
            ]
        );
    }

    /**
     * Operator-facing copy for one step, worded for the purpose.
     *
     * @param string $purpose  One of the PURPOSE_* constants.
     * @param string $key      Copy key.
     * @param int    $order_id Renewal order ID, for copy that names it.
     */
    private static function copy(string $purpose, string $key, int $order_id = 0): string
    {
        if (self::PURPOSE_IMMEDIATE_CANCELLATION !== $purpose) {
            $message = self::replacementCopy($purpose, $key, $order_id);
            if (null !== $message) {
                return $message;
            }
        }

        return match ($key) {
            'lock_missing'         => __('Immediate cancellation could not safely lock the renewal order.', 'arraysubs'),
            'payment_lock_busy'    => __('The renewal order is currently being resolved. Please retry cancellation shortly.', 'arraysubs'),
            'context_changed'      => __('The pending renewal order changed during cancellation.', 'arraysubs'),
            'order_note'           => __('Renewal invoice cancelled before immediate subscription cancellation.', 'arraysubs'),
            'cancel_failed'        => __('The pending renewal order could not be cancelled safely.', 'arraysubs'),
            'reload_failed'        => __('The cancelled renewal order could not be refreshed.', 'arraysubs'),
            'cancel_not_confirmed' => __('The pending renewal order cancellation could not be confirmed.', 'arraysubs'),
            'pointer_changed'      => __('The subscription pending-order pointer changed during cancellation.', 'arraysubs'),
            'pointer_not_cleared'  => __('The cancelled renewal order is still linked as payable.', 'arraysubs'),
            'log'                  => sprintf(
                /* translators: %d: renewal order ID. */
                __('Cancelled unpaid renewal order #%d before immediate subscription cancellation.', 'arraysubs'),
                $order_id
            ),
            'subscription_missing' => __('The subscription could not be refreshed before cancelling its renewal order.', 'arraysubs'),
            'several_open'         => __('More than one unpaid renewal order may be payable for this subscription.', 'arraysubs'),
            'pointer_missing'      => __('An unpaid renewal order exists without the subscription pending-order pointer.', 'arraysubs'),
            'missing'              => __('The subscription pending renewal order could not be loaded.', 'arraysubs'),
            'paid'                 => __('The linked renewal order is already paid and requires operator reconciliation.', 'arraysubs'),
            'another_open'         => __('Another unpaid renewal order remains payable for this subscription.', 'arraysubs'),
            'not_exact'            => __('The pending renewal order is not the one exact payable invoice for this subscription.', 'arraysubs'),
            'processing'           => __('The renewal order is processing or is no longer safely cancellable.', 'arraysubs'),
            'binding_unreadable'   => __('The pending renewal order ownership could not be verified.', 'arraysubs'),
            'binding_invalid'      => __('The pending renewal order does not have one exact subscription owner.', 'arraysubs'),
            'settlement_unknown'   => __('The renewal payment may still be processing and cannot be cancelled safely.', 'arraysubs'),
            'reference_present'    => __('The renewal order still has a provider payment reference and cannot be cancelled safely.', 'arraysubs'),
            default                => __('Renewal orders could not be checked safely.', 'arraysubs'),
        };
    }

    /**
     * Copy for an administrator's manual or skipped payment, or null where
     * the shared wording fits.
     */
    private static function replacementCopy(string $purpose, string $key, int $order_id): ?string
    {
        $manual = self::PURPOSE_MANUAL_PAYMENT === $purpose;

        switch ($key) {
            case 'lock_missing':
                return __('The subscription could not be locked to retire its renewal invoice.', 'arraysubs');
            case 'payment_lock_busy':
                return sprintf(
                    /* translators: %d: renewal order ID. */
                    __('Renewal invoice #%d is being paid or updated right now. Try again shortly.', 'arraysubs'),
                    $order_id
                );
            case 'context_changed':
                return sprintf(
                    /* translators: %d: renewal order ID. */
                    __('Renewal invoice #%d changed while it was being retired. Try again.', 'arraysubs'),
                    $order_id
                );
            case 'pointer_changed':
                return sprintf(
                    /* translators: %d: renewal order ID. */
                    __('The subscription was linked to another renewal invoice while invoice #%d was being retired. Try again.', 'arraysubs'),
                    $order_id
                );
            case 'order_note':
                return $manual
                    ? __('Renewal invoice cancelled: an administrator recorded a manual payment that replaces it.', 'arraysubs')
                    : __('Renewal invoice cancelled: an administrator skipped this renewal payment.', 'arraysubs');
            case 'log':
                return $manual
                    ? sprintf(
                        /* translators: %d: renewal order ID. */
                        __('Cancelled unpaid renewal order #%d because a recorded manual payment replaces it.', 'arraysubs'),
                        $order_id
                    )
                    : sprintf(
                        /* translators: %d: renewal order ID. */
                        __('Cancelled unpaid renewal order #%d because an administrator skipped its payment.', 'arraysubs'),
                        $order_id
                    );
            case 'several_open':
                return __('More than one unpaid renewal invoice is open for this subscription. Cancel or settle the extra invoices in WooCommerce, then try again.', 'arraysubs');
            case 'pointer_missing':
            case 'another_open':
            case 'not_exact':
                return sprintf(
                    /* translators: %d: renewal order ID. */
                    __('Cancel or settle unpaid renewal invoice #%d in WooCommerce, then try again.', 'arraysubs'),
                    $order_id
                );
            case 'paid':
                return $manual
                    ? sprintf(
                        /* translators: %d: renewal order ID. */
                        __('Renewal invoice #%d is already paid; recording this payment would collect this renewal twice.', 'arraysubs'),
                        $order_id
                    )
                    : sprintf(
                        /* translators: %d: renewal order ID. */
                        __('Renewal invoice #%d is already paid, so its renewal cannot be skipped.', 'arraysubs'),
                        $order_id
                    );
            case 'paid_at_gateway':
                return $manual
                    ? sprintf(
                        /* translators: %d: renewal order ID. */
                        __('The payment provider reports that renewal invoice #%d is already paid; recording this payment would collect this renewal twice.', 'arraysubs'),
                        $order_id
                    )
                    : sprintf(
                        /* translators: %d: renewal order ID. */
                        __('The payment provider reports that renewal invoice #%d is already paid, so its renewal cannot be skipped.', 'arraysubs'),
                        $order_id
                    );
            case 'offline_hold':
                return $manual
                    ? sprintf(
                        /* translators: %d: renewal order ID. */
                        __('Invoice #%d is on hold awaiting an offline payment. If this is that payment, mark the invoice paid in WooCommerce instead.', 'arraysubs'),
                        $order_id
                    )
                    : sprintf(
                        /* translators: %d: renewal order ID. */
                        __('Invoice #%d is on hold awaiting an offline payment. Mark it paid or cancel it in WooCommerce first.', 'arraysubs'),
                        $order_id
                    );
            case 'settling':
            case 'settlement_unknown':
                return sprintf(
                    /* translators: %d: renewal order ID. */
                    __('A payment for renewal invoice #%d is still being processed. Wait until it settles or fails, then try again.', 'arraysubs'),
                    $order_id
                );
            case 'not_replaceable':
                return sprintf(
                    /* translators: %d: renewal order ID. */
                    __('Renewal invoice #%d cannot be replaced safely in its current status. Resolve it in WooCommerce first.', 'arraysubs'),
                    $order_id
                );
            case 'received':
                return sprintf(
                    /* translators: %d: renewal order ID. */
                    __('The payment provider already took a payment for renewal invoice #%d that is not applied to it yet. Mark the invoice paid in WooCommerce instead.', 'arraysubs'),
                    $order_id
                );
            case 'reference_present':
                return sprintf(
                    /* translators: %d: renewal order ID. */
                    __('Renewal invoice #%d still has a payment reference from the payment provider, so it cannot be replaced safely.', 'arraysubs'),
                    $order_id
                );
            case 'provider_unverified':
                return sprintf(
                    /* translators: %d: renewal order ID. */
                    __('The payment provider could not confirm that renewal invoice #%d took no money. Try again shortly, or cancel the invoice in WooCommerce once you have checked it with the provider.', 'arraysubs'),
                    $order_id
                );
        }

        return null;
    }

    /**
     * De-duplication key prefix for the retirement log entry.
     */
    private static function logKeyPrefix(string $purpose): string
    {
        return match ($purpose) {
            self::PURPOSE_MANUAL_PAYMENT  => 'manual_payment_supersede',
            self::PURPOSE_SKIPPED_PAYMENT => 'skipped_payment_supersede',
            default                       => 'immediate_cancellation_order',
        };
    }

    /**
     * Persist a de-duplicated operator-visible failure.
     *
     * Only immediate cancellation records it on the subscription. An
     * administrator's manual or skipped payment gets the reason in its REST
     * response and changed nothing, so it is only logged.
     */
    private static function recordFailure(int $subscription_id, \WP_Error $error, string $purpose): \WP_Error
    {
        if ($subscription_id <= 0) {
            return $error;
        }

        $data = $error->get_error_data();
        $data = is_array($data) ? $data : [];
        $order_id = absint($data['order_id'] ?? 0);
        $code = sanitize_key($error->get_error_code());

        if (self::PURPOSE_IMMEDIATE_CANCELLATION !== $purpose) {
            try {
                PaymentLoggingService::log(
                    'system',
                    'warning',
                    sprintf(
                        '%1$s stopped at renewal-order retirement for subscription #%2$d (%3$s, order #%4$d).',
                        self::PURPOSE_MANUAL_PAYMENT === $purpose ? 'Manual payment' : 'Skipped payment',
                        $subscription_id,
                        $code,
                        $order_id
                    )
                );
            } catch (\Throwable $throwable) {
                // The refusal itself is what the caller needs.
            }

            return $error;
        }

        $fingerprint = hash('sha256', implode('|', [$subscription_id, $order_id, $code]));

        update_post_meta(
            $subscription_id,
            self::ERROR_META,
            [
                'error_code'      => $code,
                'message'         => sanitize_text_field($error->get_error_message()),
                'order_id'        => $order_id,
                'recorded_at_utc' => current_time('mysql', true),
                'fingerprint'     => $fingerprint,
            ]
        );

        $previous = (string) get_post_meta($subscription_id, self::ERROR_HASH_META, true);
        if (!hash_equals($fingerprint, $previous)) {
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
                        /* translators: 1: explanation, 2: optional order reference. */
                        __('Immediate cancellation stopped before lifecycle mutation: %1$s%2$s', 'arraysubs'),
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

        try {
            PaymentLoggingService::log(
                'system',
                'warning',
                sprintf(
                    'Immediate cancellation stopped at renewal-order retirement for subscription #%1$d (%2$s, order #%3$d).',
                    $subscription_id,
                    $code,
                    $order_id
                )
            );
        } catch (\Throwable $throwable) {
            // Returning the original fail-closed error is more important than
            // a secondary logger failure.
        }

        return $error;
    }

    private static function clearFailure(int $subscription_id): void
    {
        delete_post_meta($subscription_id, self::ERROR_META);
        delete_post_meta($subscription_id, self::ERROR_HASH_META);
    }
}
