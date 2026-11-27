<?php

/**
 * Recovery Worker
 *
 * Repairs one subscription's billing context and, when a repaired
 * subscription owes an overdue renewal, hands that renewal to the ordinary
 * renewal path to charge.
 *
 * Ordering is deliberate:
 *   resolve -> verify remotely -> persist -> re-arm schedule -> charge
 * Nothing is persisted before Stripe has confirmed the binding, and nothing is
 * charged before the binding is persisted. A subscription that cannot complete
 * a step stops at that step with an explicit state rather than falling through
 * to a weaker one.
 *
 * @package ArraySubs\Features\BillingContextRecovery\Services
 */

namespace ArraySubs\Features\BillingContextRecovery\Services;

defined('ABSPATH') || exit;

use ArraySubs\Supports\ActionScheduler;
use ArraySubs\Supports\GatewayMetaStore;
use ArraySubs\Features\AutomaticPayments\Services\GatewayResolver;
use ArraySubs\Features\AutomaticPayments\Services\PaymentLoggingService;
use ArraySubs\Features\RecurringBilling\Services\RenewalProcessor;
use ArraySubs\Features\RecurringBilling\Services\RenewalScheduler;

class RecoveryWorker
{
    /**
     * Not auto-loadable: driven by the recovery hooks, not by the loader.
     *
     * @var bool
     */
    public static $loadable = false;

    /**
     * Repair one subscription and return its terminal state.
     *
     * @param int $subscription_id Subscription ID.
     * @return string One of the RecoveryState::STATE_* constants.
     */
    public static function run(int $subscription_id): string
    {
        if (RecoveryState::isSettled($subscription_id)) {
            return (string) get_post_meta($subscription_id, RecoveryState::META_STATE, true);
        }

        // The per-subscription mutation lock is the same namespace the rest of
        // the plugin uses, so recovery can never run beside a renewal, a
        // payment-method update, or a second recovery pass for this record.
        if (! ActionScheduler::acquireLock(ActionScheduler::HOOK_RECOVER_BILLING_CONTEXT, [$subscription_id], 120)) {
            return self::fail($subscription_id, RecoveryState::STATE_FAILED_RETRYABLE, 'recovery_locked');
        }

        try {
            return self::runWhileLocked($subscription_id);
        } catch (\Throwable $throwable) {
            return self::fail(
                $subscription_id,
                RecoveryState::STATE_FAILED_RETRYABLE,
                'recovery_exception',
                ['exception' => get_class($throwable)]
            );
        } finally {
            ActionScheduler::releaseLock(ActionScheduler::HOOK_RECOVER_BILLING_CONTEXT, [$subscription_id]);
        }
    }

    /**
     * Repair one subscription while its mutation lock is held.
     *
     * @param int $subscription_id Subscription ID.
     * @return string
     */
    private static function runWhileLocked(int $subscription_id): string
    {
        $attempts = RecoveryState::recordAttempt($subscription_id);

        $ineligible = self::ineligibleReason($subscription_id);
        if ('' !== $ineligible) {
            return self::settle($subscription_id, RecoveryState::STATE_SKIPPED_INELIGIBLE, $ineligible);
        }

        $delegate = GatewayResolver::resolveForSubscription($subscription_id);

        if (! is_object($delegate) || ! method_exists($delegate, 'recoveryVerifyRenewalBinding')) {
            // Only Stripe carries the repair surface today. Another gateway's
            // subscription is out of scope rather than broken.
            return self::settle($subscription_id, RecoveryState::STATE_SKIPPED_INELIGIBLE, 'gateway_not_recoverable');
        }

        if (method_exists($delegate, 'recoveryGatewayReachable') && ! $delegate->recoveryGatewayReachable()) {
            return self::fail($subscription_id, RecoveryState::STATE_FAILED_RETRYABLE, 'gateway_unreachable');
        }

        $payment_method_id = (string) get_post_meta($subscription_id, '_gateway_payment_method_id', true);

        // A subscription whose checkout order was never captured (the order
        // carries a host sub-gateway ID the capture step did not recognise)
        // still holds Stripe's customer and saved method on that order. A
        // metadata-only re-capture restores both without touching any
        // payment, and canonicalises the subscription's routing.
        $recaptured = false;
        if ('' === $payment_method_id) {
            $payment_method_id = self::recaptureFromCheckoutOrder($subscription_id, $delegate);
            $recaptured        = '' !== $payment_method_id;
        }

        $resolved = StripeContextResolver::resolve($subscription_id, $delegate, $payment_method_id);

        if ('' === $resolved['customer_id']) {
            return self::settleCustomerActionRequired($subscription_id, $resolved['error'], $attempts, $recaptured);
        }

        $customer_id = $resolved['customer_id'];

        // No stored method, or one Stripe will not accept off-session: try the
        // customer's own reusable methods before giving up on the record.
        $binding = self::establishBinding($subscription_id, $delegate, $customer_id, $payment_method_id);

        if ('' !== $binding['error']) {
            return self::settleCustomerActionRequired($subscription_id, $binding['error'], $attempts, $recaptured);
        }

        $persisted = self::persistContext($subscription_id, $delegate, $customer_id, $binding['payment_method']);

        if (is_wp_error($persisted)) {
            return self::fail(
                $subscription_id,
                GatewayMetaStore::isDetachedError($persisted)
                    ? RecoveryState::STATE_SKIPPED_INELIGIBLE
                    : RecoveryState::STATE_FAILED_RETRYABLE,
                sanitize_key((string) $persisted->get_error_code())
            );
        }

        // Re-run the exact verification the renewal path runs before charging,
        // now against what was actually persisted. A binding that cannot pass
        // this must never reach a charge.
        $verified = $delegate->recoveryVerifyRenewalBinding($subscription_id, [
            'customer_id'       => $customer_id,
            'payment_method_id' => $binding['payment_method'],
        ]);

        if (is_wp_error($verified)) {
            return self::settleCustomerActionRequired(
                $subscription_id,
                sanitize_key((string) $verified->get_error_code()),
                $attempts,
                $recaptured
            );
        }

        PaymentLoggingService::logPayment(
            'stripe',
            $subscription_id,
            sprintf(
                'Billing context recovered: Stripe customer restored from %s.',
                $resolved['source']
            )
        );

        self::note(
            $subscription_id,
            __('Automatic billing was restored. The saved Stripe payment method has been re-verified for off-session renewals.', 'arraysubs')
        );

        return self::settleRepaired($subscription_id, $resolved['source']);
    }

    /**
     * Establish a payment method that Stripe will accept off-session.
     *
     * @param int    $subscription_id   Subscription ID.
     * @param object $delegate          Stripe delegate.
     * @param string $customer_id       Verified Stripe customer.
     * @param string $payment_method_id Stored payment method, if any.
     * @return array{payment_method: string, error: string}
     */
    private static function establishBinding(
        int $subscription_id,
        $delegate,
        string $customer_id,
        string $payment_method_id
    ): array {
        // The kind of method the customer saved. A bank debit (SEPA Direct
        // Debit, …) is only ever replaced by another bank debit: the customer
        // authorised a mandate, not a card.
        $payment_method_type = sanitize_key((string) get_post_meta($subscription_id, '_payment_method_type', true));
        $payment_method_type = '' !== $payment_method_type ? $payment_method_type : 'card';

        if ('' !== $payment_method_id) {
            $probe = $delegate->recoveryProbePaymentMethod($payment_method_id, $customer_id);

            if (! is_wp_error($probe)) {
                $attached = self::objectId($probe['customer'] ?? '');

                // Already attached to the verified customer: nothing to do.
                if ('' !== $attached && hash_equals($customer_id, $attached)) {
                    return ['payment_method' => $payment_method_id, 'error' => ''];
                }

                // Attached to somebody else. Never rebind across customers.
                if ('' !== $attached) {
                    return ['payment_method' => '', 'error' => 'payment_method_owned_by_other_customer'];
                }

                // Detached. A confirmed off-session SetupIntent both attaches
                // it and optimizes it for future payments, which a bare attach
                // would not do.
                $setup = $delegate->recoverySetupPaymentMethodOffSession(
                    $subscription_id,
                    $customer_id,
                    $payment_method_id,
                    sanitize_key((string) ($probe['type'] ?? $payment_method_type))
                );

                if (! is_wp_error($setup)) {
                    $status = (string) ($setup['status'] ?? '');

                    if ('succeeded' === $status) {
                        return ['payment_method' => $payment_method_id, 'error' => ''];
                    }

                    if (in_array($status, ['requires_action', 'requires_confirmation'], true)) {
                        return ['payment_method' => '', 'error' => 'setup_requires_action'];
                    }
                } elseif ('recovery_setup_requires_mandate' === $setup->get_error_code()) {
                    // A bank debit the customer no longer has on file is not
                    // replaced by another of their mandates on their behalf.
                    return ['payment_method' => '', 'error' => 'recovery_setup_requires_mandate'];
                }
            }
        }

        // Fall back to a reusable method of the same kind the customer
        // already has on file.
        if (method_exists($delegate, 'recoveryListCustomerPaymentMethods')) {
            foreach ($delegate->recoveryListCustomerPaymentMethods($customer_id, $payment_method_type) as $method) {
                $candidate = self::objectId($method['id'] ?? '');

                if ('' === $candidate || $candidate === $payment_method_id) {
                    continue;
                }

                if (hash_equals($customer_id, self::objectId($method['customer'] ?? ''))) {
                    return ['payment_method' => $candidate, 'error' => ''];
                }
            }
        }

        return ['payment_method' => '', 'error' => 'no_reusable_payment_method'];
    }

    /**
     * Re-capture the subscription's checkout order through the delegate's
     * own capture (metadata only: customer, saved method, display details,
     * mandate, canonical routing). No payment is created or moved.
     *
     * @param int    $subscription_id Subscription ID.
     * @param object $delegate        Gateway delegate.
     * @return string The payment method now stored, or '' when nothing was captured.
     */
    private static function recaptureFromCheckoutOrder(int $subscription_id, $delegate): string
    {
        if (! method_exists($delegate, 'capturePaymentContext')) {
            return '';
        }

        $order_id = (int) get_post_meta($subscription_id, '_parent_order_id', true);
        $order    = $order_id > 0 ? wc_get_order($order_id) : null;

        if (! $order instanceof \WC_Order || ! $order->is_paid()) {
            return '';
        }

        $capture = $delegate->capturePaymentContext($order, $subscription_id);

        if (! is_array($capture) || empty($capture['success'])) {
            return '';
        }

        wp_cache_delete($subscription_id, 'post_meta');

        $payment_method_id = (string) get_post_meta($subscription_id, '_gateway_payment_method_id', true);

        if ('' !== $payment_method_id) {
            PaymentLoggingService::logPayment(
                'stripe',
                $subscription_id,
                sprintf('Billing context re-captured from checkout order #%d.', $order_id)
            );
        }

        return $payment_method_id;
    }

    /**
     * Persist a verified binding through the guarded meta store.
     *
     * A subscription still routed through a host sub-gateway ID
     * (`stripe_sepa_debit`) is moved to the delegate's canonical slug, which
     * is what every renewal order copies.
     *
     * @param int    $subscription_id   Subscription ID.
     * @param object $delegate          Gateway delegate.
     * @param string $customer_id       Verified Stripe customer.
     * @param string $payment_method_id Verified payment method.
     * @return true|\WP_Error
     */
    private static function persistContext(int $subscription_id, $delegate, string $customer_id, string $payment_method_id)
    {
        $meta = [
            '_gateway_customer_id'       => $customer_id,
            '_gateway_payment_method_id' => $payment_method_id,
            '_gateway_status'            => 'active',
            '_payment_method_source'     => 'stripe',
            '_payment_method_updated_at' => current_time('mysql', true),
        ];

        $slug = method_exists($delegate, 'getGatewaySlug')
            ? sanitize_key((string) $delegate->getGatewaySlug())
            : '';

        if (
            '' !== $slug
            && $slug !== sanitize_key((string) get_post_meta($subscription_id, '_payment_gateway', true))
        ) {
            $meta['_payment_gateway']       = $slug;
            $meta['_payment_method']        = $slug;
            $meta['_payment_method_title']  = method_exists($delegate, 'getGatewayTitle')
                ? (string) $delegate->getGatewayTitle()
                : $slug;
        }

        return GatewayMetaStore::persist($subscription_id, $meta);
    }

    /**
     * Decide what a repaired subscription still owes, and settle it.
     *
     * @param int    $subscription_id Subscription ID.
     * @param string $source          Where the customer came from.
     * @return string
     */
    private static function settleRepaired(int $subscription_id, string $source): string
    {
        $order = self::pendingRenewalOrder($subscription_id);

        if (! $order instanceof \WC_Order) {
            // Nothing outstanding. Make sure the clock is actually armed,
            // because an exhausted retry chain on the old version could leave
            // a repaired subscription with no scheduled renewal at all.
            self::rearmSchedule($subscription_id);

            return self::settle(
                $subscription_id,
                RecoveryState::STATE_REPAIRED_NO_CHARGE_NEEDED,
                'context_complete',
                ['source' => $source]
            );
        }

        // An invoice generated ahead of its due date is not an overdue
        // renewal. Charging it here would bill the customer early, and asking
        // the renewal path to charge it produces a refusal that must not be
        // read as a decline. Repair the credentials and let the scheduled
        // renewal charge it at its own time.
        if (! self::renewalIsChargeable($subscription_id, $order)) {
            self::rearmSchedule($subscription_id);

            return self::settle(
                $subscription_id,
                RecoveryState::STATE_REPAIRED_FUTURE_RENEWAL,
                'renewal_not_due',
                ['source' => $source]
            );
        }

        $processor = new RenewalProcessor();
        $result    = $processor->manualRetry($subscription_id, 'recovery');

        $status = (string) ($result['status'] ?? '');

        // manualRetry runs the pre-retry charge verification and the
        // reconcile-before-retry guard, so an order Stripe already charged is
        // completed rather than charged twice.
        if (! empty($result['success']) || 'paid' === $status) {
            $fresh = wc_get_order((int) ($result['order_id'] ?? 0));
            $state = $fresh instanceof \WC_Order && '' !== (string) $fresh->get_transaction_id()
                ? RecoveryState::STATE_REPAIRED_AND_RENEWAL_PAID
                : RecoveryState::STATE_RECONCILED_EXISTING_CHARGE;

            return self::settle($subscription_id, $state, 'renewal_settled', ['source' => $source]);
        }

        if ('requires_action' === $status) {
            return self::settle(
                $subscription_id,
                RecoveryState::STATE_REQUIRES_CUSTOMER_AUTHENTICATION,
                'renewal_requires_action'
            );
        }

        // Nothing was declined: the renewal payment is not complete yet (still
        // settling, perhaps a bank debit the retry just started, or waiting for
        // confirmation), another attempt is running, or the renewal could not
        // be charged now (not due, still settling, not chargeable). The
        // credentials are repaired; an armed clock brings the next attempt.
        $not_declined = [
            'pending'            => 'renewal_pending',
            'already_processing' => 'renewal_in_progress',
            'not_attempted'      => 'renewal_not_attempted',
        ];
        if (isset($not_declined[$status])) {
            self::rearmSchedule($subscription_id);

            return self::settle(
                $subscription_id,
                RecoveryState::STATE_REPAIRED_FUTURE_RENEWAL,
                $not_declined[$status],
                ['source' => $source]
            );
        }

        // A decline is not a recovery failure. The context is genuinely fixed;
        // ordinary dunning now owns the outcome. A failure this retry recorded
        // has already been through the retry settings, which queued the next
        // retry or, on purpose, none (a hard decline, the retry limit, retries
        // turned off): arming the clock then would charge the method again.
        if ('failed' !== $status) {
            self::rearmSchedule($subscription_id);
        }

        return self::settle(
            $subscription_id,
            RecoveryState::STATE_DECLINED_NORMAL_DUNNING,
            'renewal_declined',
            ['source' => $source]
        );
    }

    /**
     * The still-payable renewal order this subscription owes, if any.
     *
     * @param int $subscription_id Subscription ID.
     * @return \WC_Order|null
     */
    private static function pendingRenewalOrder(int $subscription_id): ?\WC_Order
    {
        $order_id = (int) get_post_meta($subscription_id, '_pending_renewal_order_id', true);

        if ($order_id <= 0) {
            return null;
        }

        $order = wc_get_order($order_id);

        if (! $order instanceof \WC_Order || $order->is_paid()) {
            return null;
        }

        if (! $order->has_status(['pending', 'on-hold', 'failed'])) {
            return null;
        }

        if ((float) $order->get_total() <= 0) {
            return null;
        }

        if (! function_exists('arraysubs_order_belongs_to_subscription')
            || ! arraysubs_order_belongs_to_subscription($order, $subscription_id)
        ) {
            return null;
        }

        return $order;
    }

    /**
     * Whether an outstanding renewal order may be charged right now.
     *
     * A `failed` order is a renewal that already tried and lost its charge, so
     * retrying it is the whole point of recovery regardless of dates. A
     * `pending` or `on-hold` order may simply be an invoice raised ahead of
     * its due date, and is chargeable only once that date has passed.
     *
     * The due test mirrors RenewalProcessor::isRenewalDue() exactly, so
     * recovery and the scheduled renewal path can never disagree about
     * whether a cycle is owed.
     *
     * @param int       $subscription_id Subscription ID.
     * @param \WC_Order $order           Outstanding renewal order.
     * @return bool
     */
    private static function renewalIsChargeable(int $subscription_id, \WC_Order $order): bool
    {
        if ($order->has_status('failed')) {
            return true;
        }

        $next_payment = get_post_meta($subscription_id, '_next_payment_date', true);

        if (empty($next_payment)) {
            return false;
        }

        return strtotime((string) $next_payment) <= time();
    }

    /**
     * Re-arm the billing clock when nothing is scheduled.
     *
     * @param int $subscription_id Subscription ID.
     * @return void
     */
    private static function rearmSchedule(int $subscription_id): void
    {
        if (RenewalScheduler::isScheduled($subscription_id)) {
            return;
        }

        $next = (string) get_post_meta($subscription_id, '_next_payment_date', true);
        $timestamp = '' !== $next ? strtotime($next . ' UTC') : 0;

        if (! $timestamp) {
            return;
        }

        // A due date already in the past is charged on the next queue pass
        // rather than backdated, so the customer is never billed for a moment
        // that has already gone.
        RenewalScheduler::schedule($subscription_id, max($timestamp, time() + MINUTE_IN_SECONDS));
    }

    /**
     * Why this subscription is out of scope, or '' when it is in scope.
     *
     * @param int $subscription_id Subscription ID.
     * @return string
     */
    private static function ineligibleReason(int $subscription_id): string
    {
        $subscription = function_exists('arraysubs_get_subscription')
            ? arraysubs_get_subscription($subscription_id)
            : null;

        if (! $subscription instanceof \WP_Post) {
            return 'subscription_missing';
        }

        if (! in_array($subscription->post_status, RecoveryScanner::eligibleStatuses(), true)) {
            return 'status_out_of_scope';
        }

        if (GatewayMetaStore::isDetached($subscription_id)) {
            return 'detached';
        }

        if (function_exists('arraysubs_is_waiting_cancellation')
            && arraysubs_is_waiting_cancellation($subscription_id)
        ) {
            return 'waiting_cancellation';
        }

        if ('' !== (string) get_post_meta($subscription_id, '_gateway_customer_id', true)) {
            return 'context_already_complete';
        }

        return '';
    }

    /**
     * Settle a record that needs a customer or admin to act.
     *
     * Transient-looking failures are retried up to the attempt ceiling before
     * being parked, so one bad Stripe response does not strand a subscription.
     *
     * @param int    $subscription_id Subscription ID.
     * @param string $reason          Reason key.
     * @param int    $attempts        Attempts made so far.
     * @param bool   $recaptured      Whether this run re-captured a binding from the checkout order.
     * @return string
     */
    private static function settleCustomerActionRequired(
        int $subscription_id,
        string $reason,
        int $attempts,
        bool $recaptured = false
    ): string {
        $needs_customer = in_array(
            $reason,
            [
                'no_reusable_payment_method',
                'payment_method_owned_by_other_customer',
                'recovery_customer_deleted',
                'customer_ambiguous',
                'customer_unresolvable',
                // A bank-debit mandate cannot be re-authorised off-session.
                'recovery_setup_requires_mandate',
            ],
            true
        );

        $retryable = ! $needs_customer
            && 'setup_requires_action' !== $reason
            && $attempts < RecoveryState::MAX_ATTEMPTS;

        // A binding this run re-captured from the checkout order but could
        // not verify must not bill. A transient failure rolls the re-capture
        // back, so the record stays visible to the scanner and the next pass
        // captures and verifies again from scratch; a final one leaves the
        // binding errored, which keeps the subscription on manual invoices,
        // where it was before recovery looked at it.
        if ($recaptured) {
            $undone = $retryable
                ? GatewayMetaStore::delete($subscription_id, ['_gateway_customer_id', '_gateway_payment_method_id', '_gateway_mandate_id'])
                : GatewayMetaStore::persist($subscription_id, ['_gateway_status' => 'errored']);

            if (is_wp_error($undone)) {
                PaymentLoggingService::logPayment(
                    'stripe',
                    $subscription_id,
                    'Recovery could not reset a re-captured but unverified Stripe binding: ' . $undone->get_error_message(),
                    'error'
                );
            }
        }

        if ('setup_requires_action' === $reason) {
            self::note(
                $subscription_id,
                __('Automatic billing could not be restored without customer authentication. The customer must confirm their saved payment method.', 'arraysubs')
            );

            return self::settle(
                $subscription_id,
                RecoveryState::STATE_REQUIRES_CUSTOMER_AUTHENTICATION,
                $reason
            );
        }

        if ($retryable) {
            return self::fail($subscription_id, RecoveryState::STATE_FAILED_RETRYABLE, $reason);
        }

        self::note(
            $subscription_id,
            __('Automatic billing could not be restored. The customer needs to add a payment method before renewals can resume.', 'arraysubs')
        );

        return self::settle(
            $subscription_id,
            RecoveryState::STATE_REQUIRES_NEW_PAYMENT_METHOD,
            $reason
        );
    }

    /**
     * Record a terminal state.
     *
     * @param int    $subscription_id Subscription ID.
     * @param string $state           State key.
     * @param string $reason          Reason key.
     * @param array  $context         Audit context.
     * @return string
     */
    private static function settle(int $subscription_id, string $state, string $reason, array $context = []): string
    {
        RecoveryState::record($subscription_id, $state, $reason, $context);

        return $state;
    }

    /**
     * Record a non-terminal failure without tallying it as an outcome.
     *
     * @param int    $subscription_id Subscription ID.
     * @param string $state           State key.
     * @param string $reason          Reason key.
     * @param array  $context         Audit context.
     * @return string
     */
    private static function fail(int $subscription_id, string $state, string $reason, array $context = []): string
    {
        if (RecoveryState::STATE_FAILED_RETRYABLE === $state
            && RecoveryState::attempts($subscription_id) >= RecoveryState::MAX_ATTEMPTS
        ) {
            return self::settle($subscription_id, RecoveryState::STATE_FAILED_PERMANENT, $reason, $context);
        }

        RecoveryState::record($subscription_id, $state, $reason, $context);

        return $state;
    }

    /**
     * Add a subscription note, when the notes API is present.
     *
     * @param int    $subscription_id Subscription ID.
     * @param string $message         Note body.
     * @return void
     */
    private static function note(int $subscription_id, string $message): void
    {
        if (! function_exists('arraysubs_add_subscription_note')) {
            return;
        }

        arraysubs_add_subscription_note($subscription_id, $message, 'private');
    }

    /**
     * Normalize a Stripe object reference to its bare ID.
     *
     * @param mixed $value Reference.
     * @return string
     */
    private static function objectId($value): string
    {
        if (is_object($value) && isset($value->id)) {
            $value = $value->id;
        }

        if (is_array($value) && isset($value['id'])) {
            $value = $value['id'];
        }

        return is_string($value) ? sanitize_text_field($value) : '';
    }
}
