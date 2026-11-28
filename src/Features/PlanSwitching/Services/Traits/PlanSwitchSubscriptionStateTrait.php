<?php

/**
 * Plan Switch Subscription State Trait
 *
 * Split from PlanManager.php — verbatim method moves only, no logic changes.
 *
 * @package ArraySubs\Features\PlanSwitching\Services\Traits
 */

namespace ArraySubs\Features\PlanSwitching\Services\Traits;

defined('ABSPATH') || exit;

use ArraySubs\Features\PlanSwitching\Services\ProrationCalculator;
use ArraySubs\Features\RecurringBilling\Services\RenewalScheduler;
use ArraySubs\Features\AutomaticPayments\Services\BillingClockOwnership;
use ArraySubs\Supports\ActionScheduler;

trait PlanSwitchSubscriptionStateTrait
{
    /**
     * Whether a gateway-owned recurring agreement must approve a plan switch.
     *
     * Stripe and Mollie store reusable payment credentials while ArraySubs owns
     * their renewal schedule, so local plan changes do not require a remote
     * recurring-contract mutation. Paddle and PayPal persist provider-owned
     * agreements whose product, price, or schedule can otherwise diverge.
     *
     * @param int $subscription_id Subscription ID.
     * @return bool
     */
    private static function hasRemoteBillingAgreement(int $subscription_id): bool
    {
        $billing_gateway = sanitize_key((string) get_post_meta(
            $subscription_id,
            '_payment_gateway',
            true
        ));

        // A provider that owns the billing clock owns the recurring contract
        // whose product, price, or schedule can diverge from a local switch.
        // A missing provider ID is not evidence that the agreement became
        // locally managed, so the predicate is asked about the gateway rather
        // than probed from meta; the provider's adapter then fails closed with
        // the precise missing-mapping error.
        $requires_approval = class_exists(BillingClockOwnership::class)
            && BillingClockOwnership::forSubscription($subscription_id);

        /**
         * Filter whether a recurring provider owns a remote switch contract.
         *
         * Providers returning true must implement the plan-switch approval
         * filters; core deliberately fails closed when they do not.
         *
         * @param bool   $requires_approval Whether remote approval is required.
         * @param int    $subscription_id   Subscription ID.
         * @param string $billing_gateway   Canonical recurring provider slug.
         */
        return (bool) apply_filters(
            'arraysubs_plan_switch_requires_gateway_approval',
            $requires_approval,
            $subscription_id,
            $billing_gateway
        );
    }

    /**
     * Whether an immediate plan-switch payment must use the subscription's own billing.
     *
     * Automatically billed subscriptions keep their provider: the provider
     * holds the stored credential or the recurring agreement the switch
     * changes. A manually billed subscription (bank transfer, cheque, cash on
     * delivery, or no saved method) is paid invoice by invoice, so its switch
     * payment may use any payment method the store offers.
     *
     * @param int $subscription_id Subscription ID.
     * @return bool
     */
    private static function requiresRecurringPaymentMethodForSwitch(int $subscription_id): bool
    {
        return self::hasRemoteBillingAgreement($subscription_id)
            || arraysubs_subscription_has_persisted_automatic_payment_context($subscription_id);
    }

    /**
     * Whether a plan change of this subscription needs its billing provider's approval.
     *
     * Plan changes that bypass the plan-switch order contract (checkout
     * migration) cannot obtain that approval and must refuse these
     * subscriptions.
     *
     * @param int $subscription_id Subscription ID.
     * @return bool
     */
    public static function requiresGatewayApprovalForSwitch(int $subscription_id): bool
    {
        return self::hasRemoteBillingAgreement($subscription_id);
    }

    /**
     * Validate the target state used to recover after local mutation completed
     * but saving the order's processed marker was interrupted.
     *
     * @param mixed $subscription Subscription object.
     * @param array $contract     Authenticated order contract.
     * @return true|\WP_Error
     */
    private static function validateSubscriptionFinalState($subscription, array $contract)
    {
        if (!$subscription instanceof \WP_Post || $subscription->ID !== absint($contract['subscription_id'])) {
            return new \WP_Error('plan_switch_final_state_missing', __('The switched subscription could not be verified.', 'arraysubs'));
        }

        $subscription_id = $subscription->ID;
        $new_plan = $contract['new_plan'];
        $current_references = self::getSubscriptionProductReferences($subscription_id);
        $current_product_id = $current_references['variation_id'] ?: $current_references['product_id'];
        $price_decimals = absint($contract['price_decimals']);
        $current_currency = strtoupper(sanitize_text_field((string) get_post_meta($subscription_id, '_currency', true)));
        $current_billing_gateway = sanitize_key((string) get_post_meta($subscription_id, '_payment_gateway', true));
        $current_payment_method = sanitize_key((string) get_post_meta($subscription_id, '_payment_method', true));
        $current_payment_method = $current_payment_method ?: $current_billing_gateway;

        if ($current_currency === '') {
            $current_currency = strtoupper((string) get_woocommerce_currency());
        }

        if (
            absint(get_post_meta($subscription_id, '_customer_id', true)) !== absint($contract['customer_id'])
            || $current_product_id !== absint($contract['new_product_id'])
            || $current_references['product_id'] !== absint($new_plan['product_id'] ?? 0)
            || $current_references['variation_id'] !== absint($new_plan['variation_id'] ?? 0)
            || sanitize_key($subscription->post_status) !== (string) ($contract['old_plan']['status'] ?? '')
            || self::normalizeContractAmount(get_post_meta($subscription_id, '_recurring_amount', true), $price_decimals) !== (string) ($new_plan['price'] ?? '')
            || max(1, absint(get_post_meta($subscription_id, '_quantity', true))) !== absint($contract['quantity'])
            || sanitize_key((string) get_post_meta($subscription_id, '_billing_period', true)) !== (string) ($new_plan['billing_period'] ?? '')
            || max(1, absint(get_post_meta($subscription_id, '_billing_interval', true))) !== absint($new_plan['billing_interval'] ?? 0)
            || $current_currency !== (string) $contract['currency']
            || $current_billing_gateway !== sanitize_key((string) ($contract['billing_gateway'] ?? ''))
            || $current_payment_method !== sanitize_key((string) ($contract['payment_method'] ?? ''))
            || sanitize_text_field((string) get_post_meta($subscription_id, '_next_payment_date', true)) !== (string) (
                ($new_plan['next_payment_date'] ?? '') !== ''
                    ? $new_plan['next_payment_date']
                    : ($contract['old_plan']['next_payment_date'] ?? '')
            )
            || self::hasPendingCancellationState($subscription_id)
        ) {
            return new \WP_Error(
                'plan_switch_final_state_mismatch',
                __('The switched subscription final state could not be verified.', 'arraysubs')
            );
        }

        return true;
    }

    /**
     * Validate a marker-authenticated partial local update for safe replay.
     *
     * Every mutable billing field must be exactly its frozen source or target
     * value. Any third value is an unrelated mutation and remains fail-closed.
     * This lets a retry repair an interruption between the individual WordPress
     * meta writes performed by updateSubscriptionProduct().
     *
     * @param mixed $subscription Subscription object.
     * @param array $contract     Authenticated order contract.
     * @return true|\WP_Error
     */
    private static function validateSubscriptionRecoverableState($subscription, array $contract)
    {
        if (!$subscription instanceof \WP_Post || $subscription->ID !== absint($contract['subscription_id'])) {
            return new \WP_Error('plan_switch_recovery_state_missing', __('The switching subscription could not be verified.', 'arraysubs'));
        }

        $subscription_id = $subscription->ID;
        $old_plan = $contract['old_plan'];
        $new_plan = $contract['new_plan'];
        $price_decimals = absint($contract['price_decimals']);
        $current_references = self::getSubscriptionProductReferences($subscription_id);
        $old_references = [
            'product_id' => absint($old_plan['product_id'] ?? 0),
            'variation_id' => absint($old_plan['variation_id'] ?? 0),
        ];
        $target_references = [
            'product_id' => absint($new_plan['product_id'] ?? 0),
            'variation_id' => absint($new_plan['variation_id'] ?? 0),
        ];
        $intermediate_references = [
            'product_id' => $target_references['product_id'],
            'variation_id' => $old_references['variation_id'],
        ];
        $allowed_reference_states = [$old_references, $intermediate_references, $target_references];
        $current_price = self::normalizeContractAmount(
            get_post_meta($subscription_id, '_recurring_amount', true),
            $price_decimals
        );
        $current_quantity = max(1, absint(get_post_meta($subscription_id, '_quantity', true)));
        $current_period = sanitize_key((string) get_post_meta($subscription_id, '_billing_period', true));
        $current_interval = max(1, absint(get_post_meta($subscription_id, '_billing_interval', true)));
        $current_next_payment = sanitize_text_field((string) get_post_meta($subscription_id, '_next_payment_date', true));
        $target_next_payment = (string) (($new_plan['next_payment_date'] ?? '') !== ''
            ? $new_plan['next_payment_date']
            : ($old_plan['next_payment_date'] ?? ''));
        $current_currency = strtoupper(sanitize_text_field((string) get_post_meta($subscription_id, '_currency', true)));
        if ($current_currency === '') {
            $current_currency = strtoupper((string) get_woocommerce_currency());
        }

        if (
            absint(get_post_meta($subscription_id, '_customer_id', true)) !== absint($contract['customer_id'])
            || sanitize_key($subscription->post_status) !== (string) ($old_plan['status'] ?? '')
            || !in_array($current_references, $allowed_reference_states, true)
            || !in_array($current_price, [(string) $old_plan['price'], (string) $new_plan['price']], true)
            || !in_array($current_quantity, [absint($old_plan['quantity']), absint($contract['quantity'])], true)
            || !in_array($current_period, [(string) $old_plan['billing_period'], (string) $new_plan['billing_period']], true)
            || !in_array($current_interval, [absint($old_plan['billing_interval']), absint($new_plan['billing_interval'])], true)
            || !in_array($current_next_payment, [(string) $old_plan['next_payment_date'], $target_next_payment], true)
            || $current_currency !== (string) $contract['currency']
            || sanitize_key((string) get_post_meta($subscription_id, '_payment_gateway', true)) !== sanitize_key((string) ($contract['billing_gateway'] ?? ''))
            || (
                sanitize_key((string) get_post_meta($subscription_id, '_payment_method', true))
                    ?: sanitize_key((string) get_post_meta($subscription_id, '_payment_gateway', true))
            ) !== sanitize_key((string) ($contract['payment_method'] ?? ''))
            || self::hasPendingCancellationState($subscription_id)
        ) {
            return new \WP_Error(
                'plan_switch_recovery_state_mismatch',
                __('The partially switched subscription contains an unexpected value and cannot be recovered automatically.', 'arraysubs')
            );
        }

        return true;
    }

    /**
     * Apply only deterministic local state from an authenticated contract.
     *
     * Every operation in this stage is assignment-based or unschedule-then-
     * schedule, so replay after an interrupted request is safe.
     *
     * @param array $contract Authenticated plan-switch contract.
     * @return true|\WP_Error
     */
    private static function applyContractLocalState(array $contract)
    {
        $subscription_id = absint($contract['subscription_id']);
        $target_product_id = absint($contract['new_product_id']);
        $target_product = wc_get_product($target_product_id);

        if (!$target_product instanceof \WC_Product) {
            return new \WP_Error(
                'invalid_product',
                __('The target subscription product no longer exists.', 'arraysubs')
            );
        }

        self::refreshSubscriptionState($subscription_id);
        $subscription = arraysubs_get_subscription($subscription_id);
        $state_error = self::validateSubscriptionRecoverableState($subscription, $contract);
        if (is_wp_error($state_error)) {
            return $state_error;
        }

        $new_plan = $contract['new_plan'];
        update_post_meta($subscription_id, '_product_id', absint($new_plan['product_id']));

        if (absint($new_plan['variation_id']) > 0) {
            update_post_meta($subscription_id, '_variation_id', absint($new_plan['variation_id']));
        } else {
            delete_post_meta($subscription_id, '_variation_id');
        }

        update_post_meta($subscription_id, '_recurring_amount', (string) $new_plan['price']);
        update_post_meta($subscription_id, '_quantity', absint($contract['quantity']));
        update_post_meta($subscription_id, '_billing_period', sanitize_key((string) $new_plan['billing_period']));
        update_post_meta($subscription_id, '_billing_interval', absint($new_plan['billing_interval']));

        $next_payment_date = sanitize_text_field((string) (
            $new_plan['next_payment_date'] !== ''
                ? $new_plan['next_payment_date']
                : $contract['old_plan']['next_payment_date']
        ));
        update_post_meta($subscription_id, '_next_payment_date', $next_payment_date);

        $new_title = sprintf(
            /* translators: 1: product name, 2: subscription ID. */
            __('%1$s - Subscription #%2$d', 'arraysubs'),
            arraysubs_get_subscription_product_name($target_product),
            $subscription_id
        );
        $title_result = wp_update_post([
            'ID' => $subscription_id,
            'post_title' => $new_title,
        ], true);
        if (is_wp_error($title_result)) {
            return new \WP_Error(
                'plan_switch_title_update_failed',
                __('The switched subscription title could not be updated.', 'arraysubs')
            );
        }

        delete_post_meta($subscription_id, '_cancellation_reason');
        delete_post_meta($subscription_id, '_cancellation_reason_details');
        delete_post_meta($subscription_id, '_schedule_end');
        delete_post_meta($subscription_id, '_end_date');
        delete_post_meta($subscription_id, '_retention_offer_accepted');

        if (class_exists(ActionScheduler::class)) {
            ActionScheduler::unscheduleAll(
                ActionScheduler::HOOK_CANCEL_SUBSCRIPTION,
                [$subscription_id],
                ActionScheduler::GROUP_STATUS
            );
            ActionScheduler::unscheduleAll(
                ActionScheduler::HOOK_EXPIRE_SUBSCRIPTION,
                [$subscription_id],
                ActionScheduler::GROUP_STATUS
            );
            ActionScheduler::unscheduleAll(
                ActionScheduler::HOOK_RESUME_SUBSCRIPTION,
                [$subscription_id],
                ActionScheduler::GROUP_STATUS
            );
        }

        if (class_exists(RenewalScheduler::class)) {
            $next_payment_timestamp = strtotime($next_payment_date . ' UTC');
            if (!$next_payment_timestamp) {
                return new \WP_Error(
                    'plan_switch_renewal_date_invalid',
                    __('The switched subscription renewal date is invalid.', 'arraysubs')
                );
            }

            RenewalScheduler::unschedule($subscription_id);
            if (!RenewalScheduler::schedule($subscription_id, $next_payment_timestamp)) {
                return new \WP_Error(
                    'plan_switch_renewal_schedule_failed',
                    __('The switched subscription renewal could not be scheduled.', 'arraysubs')
                );
            }
        }

        self::refreshSubscriptionState($subscription_id);
        $final_state_error = self::validateSubscriptionFinalState(
            arraysubs_get_subscription($subscription_id),
            $contract
        );

        return is_wp_error($final_state_error) ? $final_state_error : true;
    }

    /** Fail before changing the plan when its promised credit cannot be granted. */
    private static function validateContractCreditAvailability(array $contract)
    {
        if (
            (float) $contract['proration']['refund_amount'] > 0
            && (!ProrationCalculator::isPlanSwitchCreditSupported() || !has_filter('arraysubs_plan_switch_grant_credit'))
        ) {
            return new \WP_Error(
                'plan_switch_credit_unavailable',
                __('The plan-switch credit ledger is unavailable. Finalization will be retried.', 'arraysubs')
            );
        }
        return true;
    }

    /** Delegate value creation to the owning ledger with a stable signed key. */
    private static function applyContractCredit(array $contract, string $contract_fingerprint)
    {
        $amount = (float) $contract['proration']['refund_amount'];
        if ($amount <= 0) {
            return true;
        }
        $result = apply_filters(
            'arraysubs_plan_switch_grant_credit',
            null,
            arraysubs_get_subscription(absint($contract['subscription_id'])),
            absint($contract['customer_id']),
            wc_get_order(absint($contract['order_id'])),
            $contract_fingerprint,
            $amount,
            (string) $contract['currency'],
            absint($contract['price_decimals']),
            (string) $contract['settlement_mode']
        );
        if (is_wp_error($result)) {
            return $result;
        }
        return true === $result ? true : new \WP_Error(
            'plan_switch_credit_unavailable',
            __('The plan-switch credit ledger is unavailable. Finalization will be retried.', 'arraysubs')
        );
    }

    /**
     * Update subscription with new product
     *
     * @param int   $subscription_id Subscription ID
     * @param int   $new_product_id  New product ID
     * @param array $proration       Proration details
     * @param int   $quantity        Quantity
     * @return bool|\WP_Error
     */
    public static function updateSubscriptionProduct(int $subscription_id, int $new_product_id, array $proration, int $quantity)
    {
        if (
            !function_exists('arraysubs_acquire_subscription_mutation_lock')
            || !function_exists('arraysubs_release_subscription_mutation_lock')
            || !arraysubs_acquire_subscription_mutation_lock($subscription_id)
        ) {
            return new \WP_Error(
                'subscription_update_locked',
                __('This subscription is already being updated. Please try again.', 'arraysubs')
            );
        }

        try {
            return self::updateSubscriptionProductLocked(
                $subscription_id,
                $new_product_id,
                $proration,
                $quantity
            );
        } finally {
            arraysubs_release_subscription_mutation_lock($subscription_id);
        }
    }
}
