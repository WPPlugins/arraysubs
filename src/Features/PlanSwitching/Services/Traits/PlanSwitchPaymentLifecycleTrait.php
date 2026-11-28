<?php

/**
 * Plan Switch Payment Lifecycle Trait
 *
 * Split from PlanManager.php — verbatim method moves only, no logic changes.
 *
 * @package ArraySubs\Features\PlanSwitching\Services\Traits
 */

namespace ArraySubs\Features\PlanSwitching\Services\Traits;

defined('ABSPATH') || exit;

use ArraySubs\Features\AutomaticPayments\Services\BillingClockOwnership;
use ArraySubs\Supports\ActionScheduler;

trait PlanSwitchPaymentLifecycleTrait
{
    /**
     * Keep proration orders on manual payment flow.
     *
     * ArraySubs currently operates subscription transactions through manual
     * WooCommerce payment handling. Orders stay payable by the customer or admin.
     *
     * @param \WC_Order $order Order object
     */
    public static function attemptAutoPayment(\WC_Order $order): void
    {
        $order->add_order_note(
            __('Proration order awaiting manual payment from customer or admin.', 'arraysubs')
        );
    }

    /**
     * Validate a proration order immediately before a gateway may charge it.
     *
     * Post-payment finalization repeats every check. This earlier boundary is
     * what prevents a stale, tampered, superseded, or provider-unapproved order
     * from taking money first and discovering the problem afterwards.
     *
     * @param \WC_Order $order          Candidate plan-switch order.
     * @param string    $payment_method Selected payment method, when known.
     * @return true|\WP_Error
     */
    public static function validateProrationOrderForPayment(\WC_Order $order, string $payment_method = '')
    {
        $result = self::beginProrationOrderPayment($order, $payment_method);
        if (is_wp_error($result)) {
            return $result;
        }

        try {
            return true;
        } finally {
            self::endProrationOrderPayment($order);
        }
    }

    /**
     * Validate a plan-switch order and retain its mutation lock for charging.
     *
     * Gateway adapters must pair every successful call with
     * endProrationOrderPayment() in a finally block. Core also registers a
     * shutdown cleanup so redirects and fatal exits cannot strand the lease.
     *
     * @param \WC_Order $order          Candidate plan-switch order.
     * @param string    $payment_method Selected payment method, when known.
     * @return true|\WP_Error
     */
    public static function beginProrationOrderPayment(\WC_Order $order, string $payment_method = '')
    {
        $order = self::reloadOrder($order->get_id());
        if (!$order instanceof \WC_Order) {
            return new \WP_Error(
                'plan_switch_order_missing',
                __('The plan-switch order could not be reloaded.', 'arraysubs')
            );
        }

        $contract = self::getProrationOrderContract($order);
        if (is_wp_error($contract)) {
            return $contract;
        }

        if (self::isCreditOnlySettlementContract($order, $contract)) {
            return new \WP_Error(
                'credit_only_plan_switch_not_payable',
                __('This downgrade settlement does not accept or require a payment.', 'arraysubs')
            );
        }

        $subscription_id = absint($contract['subscription_id']);
        $order_id = $order->get_id();
        $source_order_id = absint($contract['credit_source']['order_id'] ?? 0);
        if (!self::acquireProrationLifecycleLocks($order_id, $subscription_id, $source_order_id)) {
            return new \WP_Error(
                'plan_switch_payment_locked',
                __('This subscription is already being updated. Please try the payment again.', 'arraysubs')
            );
        }

        if (isset(self::$paymentLocks[$order_id])) {
            if (
                self::$paymentLocks[$order_id]['subscription_id'] !== $subscription_id
                || self::$paymentLocks[$order_id]['source_order_id'] !== $source_order_id
            ) {
                self::releaseProrationLifecycleLocks($order_id, $subscription_id, $source_order_id);

                return new \WP_Error(
                    'plan_switch_payment_contract_changed',
                    __('The plan-switch payment contract changed. Please reload and try again.', 'arraysubs')
                );
            }

            ++self::$paymentLocks[$order_id]['depth'];
        } else {
            self::$paymentLocks[$order_id] = [
                'subscription_id' => $subscription_id,
                'source_order_id' => $source_order_id,
                'depth' => 1,
            ];
        }

        if (!self::$paymentLockShutdownRegistered) {
            self::$paymentLockShutdownRegistered = true;
            register_shutdown_function([self::class, 'releaseAllProrationPaymentLocks']);
        }

        $result = self::validateProrationOrderForPaymentLocked($order, $payment_method);
        if (is_wp_error($result)) {
            self::endProrationOrderPayment($order);
            return $result;
        }

        return true;
    }

    /**
     * Release one retained plan-switch payment lock.
     *
     * @param \WC_Order|int $order Order instance or ID.
     * @return void
     */
    public static function endProrationOrderPayment($order): void
    {
        $order_id = $order instanceof \WC_Order ? $order->get_id() : absint($order);
        if ($order_id <= 0 || !isset(self::$paymentLocks[$order_id])) {
            return;
        }

        $subscription_id = self::$paymentLocks[$order_id]['subscription_id'];
        $source_order_id = self::$paymentLocks[$order_id]['source_order_id'];
        --self::$paymentLocks[$order_id]['depth'];
        if (self::$paymentLocks[$order_id]['depth'] <= 0) {
            unset(self::$paymentLocks[$order_id]);
        }

        self::releaseProrationLifecycleLocks($order_id, $subscription_id, $source_order_id);
    }

    /**
     * Release all request-local plan-switch payment locks on shutdown.
     *
     * @return void
     */
    public static function releaseAllProrationPaymentLocks(): void
    {
        foreach (self::$paymentLocks as $order_id => $lock) {
            while (($lock['depth'] ?? 0) > 0) {
                self::releaseProrationLifecycleLocks(
                    absint($order_id),
                    absint($lock['subscription_id']),
                    absint($lock['source_order_id'] ?? 0)
                );
                --$lock['depth'];
            }

            unset(self::$paymentLocks[$order_id]);
        }
    }

    /**
     * Acquire the complete plan-switch lifecycle lock scope in canonical order.
     *
     * A caller that already owns a later lock without every predecessor is
     * rejected. Acquiring the missing predecessor in that state would invert the
     * global refund -> subscription -> payment order and could deadlock another
     * request. Fully ordered provider scopes are acquired reentrantly.
     *
     * @param int $order_id        Exact plan-switch order ID.
     * @param int $subscription_id Authenticated subscription ID.
     * @param int $source_order_id Paid-cycle source order, when credit is used.
     * @return bool Whether every lock was acquired for this scope.
     */
    private static function acquireProrationLifecycleLocks(
        int $order_id,
        int $subscription_id,
        int $source_order_id = 0
    ): bool {
        if ($order_id <= 0 || $subscription_id <= 0) {
            return false;
        }

        $refund_order_ids = array_values(array_unique(array_filter([
            absint($source_order_id),
            $order_id,
        ])));
        sort($refund_order_ids, SORT_NUMERIC);
        $subscription_args = [$subscription_id];
        $payment_args = [$order_id];
        $owned_refund_count = 0;
        foreach ($refund_order_ids as $refund_order_id) {
            if (ActionScheduler::ownsLock(
                ActionScheduler::HOOK_ORDER_REFUND_CREATION,
                [$refund_order_id],
                HOUR_IN_SECONDS
            )) {
                ++$owned_refund_count;
            }
        }
        $owns_all_refunds = $owned_refund_count === count($refund_order_ids);
        $owns_subscription = ActionScheduler::ownsLock(
            ActionScheduler::HOOK_SUBSCRIPTION_MUTATION,
            $subscription_args,
            HOUR_IN_SECONDS
        );
        $owns_payment = ActionScheduler::ownsLock(
            ActionScheduler::HOOK_GATEWAY_ORDER_PAYMENT,
            $payment_args,
            HOUR_IN_SECONDS
        );

        if (
            (0 < $owned_refund_count && !$owns_all_refunds)
            || (!$owns_all_refunds && ($owns_subscription || $owns_payment))
            || (!$owns_subscription && $owns_payment)
        ) {
            return false;
        }

        $acquired_refund_ids = [];
        foreach ($refund_order_ids as $refund_order_id) {
            if (!ActionScheduler::acquireLock(
                ActionScheduler::HOOK_ORDER_REFUND_CREATION,
                [$refund_order_id],
                HOUR_IN_SECONDS
            )) {
                foreach (array_reverse($acquired_refund_ids) as $acquired_refund_id) {
                    ActionScheduler::releaseLock(
                        ActionScheduler::HOOK_ORDER_REFUND_CREATION,
                        [$acquired_refund_id]
                    );
                }
                return false;
            }
            $acquired_refund_ids[] = $refund_order_id;
        }

        if (!ActionScheduler::acquireLock(
            ActionScheduler::HOOK_SUBSCRIPTION_MUTATION,
            $subscription_args,
            HOUR_IN_SECONDS
        )) {
            foreach (array_reverse($acquired_refund_ids) as $acquired_refund_id) {
                ActionScheduler::releaseLock(
                    ActionScheduler::HOOK_ORDER_REFUND_CREATION,
                    [$acquired_refund_id]
                );
            }
            return false;
        }

        if (!ActionScheduler::acquireLock(
            ActionScheduler::HOOK_GATEWAY_ORDER_PAYMENT,
            $payment_args,
            HOUR_IN_SECONDS
        )) {
            ActionScheduler::releaseLock(
                ActionScheduler::HOOK_SUBSCRIPTION_MUTATION,
                $subscription_args
            );
            foreach (array_reverse($acquired_refund_ids) as $acquired_refund_id) {
                ActionScheduler::releaseLock(
                    ActionScheduler::HOOK_ORDER_REFUND_CREATION,
                    [$acquired_refund_id]
                );
            }
            return false;
        }

        return true;
    }

    /**
     * Release one complete plan-switch lifecycle scope in reverse order.
     *
     * @param int $order_id        Exact plan-switch order ID.
     * @param int $subscription_id Authenticated subscription ID.
     * @param int $source_order_id Paid-cycle source order, when credit is used.
     * @return void
     */
    private static function releaseProrationLifecycleLocks(
        int $order_id,
        int $subscription_id,
        int $source_order_id = 0
    ): void {
        if ($order_id <= 0 || $subscription_id <= 0) {
            return;
        }

        ActionScheduler::releaseLock(
            ActionScheduler::HOOK_GATEWAY_ORDER_PAYMENT,
            [$order_id]
        );
        ActionScheduler::releaseLock(
            ActionScheduler::HOOK_SUBSCRIPTION_MUTATION,
            [$subscription_id]
        );
        $refund_order_ids = array_values(array_unique(array_filter([
            absint($source_order_id),
            $order_id,
        ])));
        sort($refund_order_ids, SORT_NUMERIC);
        foreach (array_reverse($refund_order_ids) as $refund_order_id) {
            ActionScheduler::releaseLock(
                ActionScheduler::HOOK_ORDER_REFUND_CREATION,
                [$refund_order_id]
            );
        }
    }

    /**
     * Whether a payment method starts its own recurring agreement when it pays.
     *
     * A manually billed subscription may pay a plan switch with any method,
     * but the switch payment is a one-time charge. A gateway that owns the
     * billing clock (PayPal, Paddle) would start a recurring agreement next to
     * the subscription's own manual billing.
     *
     * @param string $payment_method WooCommerce gateway ID.
     * @return bool
     */
    public static function paymentMethodOwnsBillingClock(string $payment_method): bool
    {
        $payment_method = sanitize_key($payment_method);
        if ('' === $payment_method || !class_exists(BillingClockOwnership::class) || !function_exists('WC') || !WC()) {
            return false;
        }

        $gateways = WC()->payment_gateways()->payment_gateways();

        return isset($gateways[$payment_method])
            && BillingClockOwnership::forGateway($gateways[$payment_method]);
    }

    /**
     * Run payment validation while the subscription mutation lock is retained.
     *
     * @param \WC_Order $order          Candidate plan-switch order.
     * @param string    $payment_method Selected payment method, when known.
     * @return true|\WP_Error
     */
    private static function validateProrationOrderForPaymentLocked(\WC_Order $order, string $payment_method = '')
    {
        $order = self::reloadOrder($order->get_id());
        if (!$order instanceof \WC_Order) {
            return new \WP_Error(
                'plan_switch_order_missing',
                __('The plan-switch order could not be reloaded.', 'arraysubs')
            );
        }

        $contract = self::getProrationOrderContract($order);
        if (is_wp_error($contract)) {
            return $contract;
        }

        $source_error = self::validateCurrentProrationCreditSource($contract);
        if (is_wp_error($source_error)) {
            return $source_error;
        }

        if ($order->get_meta('_arraysubs_switch_processed') === 'yes' || $order->is_paid()) {
            return new \WP_Error(
                'plan_switch_order_already_paid',
                __('This plan-switch order has already been paid.', 'arraysubs')
            );
        }

        $subscription_id = absint($contract['subscription_id']);
        if (absint(get_post_meta($subscription_id, self::PENDING_ORDER_META, true)) !== $order->get_id()) {
            return new \WP_Error(
                'plan_switch_order_claim_mismatch',
                __('This is not the subscription\'s current plan-switch payment.', 'arraysubs')
            );
        }

        $payment_method = sanitize_key($payment_method ?: (string) $order->get_payment_method());
        if (
            !empty($contract['payment_method_locked'])
            && $payment_method !== sanitize_key((string) $contract['payment_method'])
        ) {
            return new \WP_Error(
                'plan_switch_gateway_mismatch',
                __('This plan-switch payment must use the subscription\'s billing provider.', 'arraysubs')
            );
        }

        if (
            empty($contract['payment_method_locked'])
            && self::paymentMethodOwnsBillingClock($payment_method)
        ) {
            return new \WP_Error(
                'plan_switch_gateway_starts_agreement',
                __('This payment method cannot pay for a plan change because it would start a new recurring agreement. Please choose another payment method.', 'arraysubs')
            );
        }

        self::refreshSubscriptionState($subscription_id);
        $subscription = arraysubs_get_subscription($subscription_id);
        if (!$subscription instanceof \WP_Post) {
            return new \WP_Error(
                'plan_switch_subscription_missing',
                __('The source subscription could not be verified.', 'arraysubs')
            );
        }

        /**
         * Approve a signed plan-switch order before its gateway takes payment.
         *
         * Remote-managed subscriptions default to false. Their owning provider
         * must return strict true after validating mapping and readiness.
         *
         * @param bool|\WP_Error $approved     Current approval result.
         * @param \WC_Order      $order        Fresh authenticated order.
         * @param \WP_Post       $subscription Fresh source subscription.
         * @param array          $contract     Authenticated frozen contract.
         */
        $approved = apply_filters(
            'arraysubs_plan_switch_order_pre_payment',
            empty($contract['requires_gateway_approval']),
            $order,
            $subscription,
            $contract
        );

        if (is_wp_error($approved)) {
            return $approved;
        }

        if ($approved !== true) {
            return new \WP_Error(
                'plan_switch_gateway_approval_required',
                __('The recurring billing provider has not approved this plan-switch payment.', 'arraysubs')
            );
        }

        return true;
    }
}
