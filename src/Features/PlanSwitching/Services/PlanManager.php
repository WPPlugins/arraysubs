<?php

/**
 * Plan Manager Service
 *
 * Handles subscription plan updates and switch execution logic.
 *
 * @package ArraySubs\Features\PlanSwitching\Services
 * @since 1.0.0
 */

namespace ArraySubs\Features\PlanSwitching\Services;

use ArraySubs\Features\RecurringBilling\Services\RenewalScheduler;
use ArraySubs\Supports\ActionScheduler;
use ArraySubs\Features\PlanSwitching\Services\Traits\PlanSwitchQuoteTrait;
use ArraySubs\Features\PlanSwitching\Services\Traits\PlanSwitchOrderCreationTrait;
use ArraySubs\Features\PlanSwitching\Services\Traits\PlanSwitchPaymentLifecycleTrait;
use ArraySubs\Features\PlanSwitching\Services\Traits\PlanSwitchCompensationRefundTrait;
use ArraySubs\Features\PlanSwitching\Services\Traits\PlanSwitchOrderContractTrait;
use ArraySubs\Features\PlanSwitching\Services\Traits\PlanSwitchFinalizationTrait;
use ArraySubs\Features\PlanSwitching\Services\Traits\PlanSwitchSubscriptionStateTrait;
use ArraySubs\Features\PlanSwitching\Services\Traits\PlanSwitchCreditReservationTrait;
use ArraySubs\Features\PlanSwitching\Services\Traits\PlanSwitchCreditSourceTrait;
use ArraySubs\Features\PlanSwitching\Services\Traits\PlanSwitchEvidenceStagesTrait;
use ArraySubs\Features\PlanSwitching\Services\Traits\PlanSwitchOrderHelpersTrait;

defined('ABSPATH') || exit;

/**
 * Plan Manager class
 */
class PlanManager
{
    use PlanSwitchQuoteTrait;
    use PlanSwitchOrderCreationTrait;
    use PlanSwitchPaymentLifecycleTrait;
    use PlanSwitchCompensationRefundTrait;
    use PlanSwitchOrderContractTrait;
    use PlanSwitchFinalizationTrait;
    use PlanSwitchSubscriptionStateTrait;
    use PlanSwitchCreditReservationTrait;
    use PlanSwitchCreditSourceTrait;
    use PlanSwitchEvidenceStagesTrait;
    use PlanSwitchOrderHelpersTrait;

    /**
     * Current signed plan-switch order contract version.
     */
    private const ORDER_CONTRACT_VERSION = 6;

    /**
     * Version and lifetime for customer-confirmed plan-switch quotes.
     */
    private const SWITCH_QUOTE_VERSION = 1;
    private const SWITCH_QUOTE_TTL = 900;

    /**
     * Non-payment terminal status for zero-total credit settlement records.
     *
     * This status is deliberately outside WooCommerce's paid statuses so a
     * credit audit cannot grant purchase/download access or mark a customer as
     * having paid.
     */
    public const CREDIT_ONLY_ORDER_STATUS = 'arraysubs-settled';

    /**
     * Order meta containing the immutable plan-switch contract.
     */
    private const ORDER_CONTRACT_META = '_arraysubs_switch_contract';

    /**
     * Order meta containing the contract HMAC.
     */
    private const ORDER_CONTRACT_SIGNATURE_META = '_arraysubs_switch_contract_signature';

    /**
     * Fee-item meta identifying an authenticated plan-switch charge.
     */
    private const ORDER_CHARGE_ROLE_META = '_arraysubs_switch_charge_role';

    /**
     * Proration charge role.
     */
    private const ORDER_CHARGE_ROLE_PRORATION = 'proration';

    /**
     * Switch-fee charge role.
     */
    private const ORDER_CHARGE_ROLE_SWITCH_FEE = 'switch_fee';

    /**
     * Signed settlement modes for plan-switch orders.
     */
    private const SETTLEMENT_MODE_PAYMENT = 'payment';
    private const SETTLEMENT_MODE_CREDIT_ONLY = 'credit_only';

    /**
     * Denormalized settlement mode used only for bounded order discovery/UI.
     * The signed contract remains authoritative.
     */
    private const SETTLEMENT_MODE_META = '_arraysubs_switch_settlement_mode';

    /**
     * Source-order meta holding authenticated paid-cycle credit reservations.
     */
    private const CREDIT_RESERVATIONS_META = '_arraysubs_plan_switch_credit_reservations';

    /**
     * Signed tombstone proving that a terminal, unapplied switch released its
     * source-order reservation.
     */
    private const CREDIT_RESERVATION_RELEASE_META = '_arraysubs_switch_credit_reservation_release';
    private const CREDIT_RESERVATION_RELEASE_SIGNATURE_META = '_arraysubs_switch_credit_reservation_release_signature';

    /**
     * Subscription meta pointing at its one canonical payable switch order.
     */
    private const PENDING_ORDER_META = '_arraysubs_pending_plan_switch_order_id';

    /**
     * Durable order-stage markers used by the retryable finalizer.
     */
    private const STAGE_LOCAL_META = '_arraysubs_switch_local_contract';
    private const STAGE_CREDIT_META = '_arraysubs_switch_credit_contract';
    private const STAGE_EVENT_META = '_arraysubs_switch_event_contract';

    /**
     * Signed, durable context shared by retryable completion listeners.
     */
    private const EVENT_CONTEXT_META = '_arraysubs_switch_event_context';

    /**
     * HMAC authenticating the terminal processed evidence.
     */
    private const PROCESSED_SIGNATURE_META = '_arraysubs_switch_processed_signature';

    /**
     * Version for signed finalization evidence stored outside the order contract.
     */
    private const FINALIZATION_EVIDENCE_VERSION = 1;

    /**
     * Terminal compensation markers for a paid, provider-refunded switch.
     */
    private const COMPENSATED_META = '_arraysubs_switch_compensated';
    private const COMPENSATION_PENDING_META = '_arraysubs_switch_compensation_pending';

    /**
     * Accounting-only refund markers for an already-finalized switch.
     *
     * Unlike compensation, this never rolls the subscription back. The paid
     * switch remains applied while WooCommerce mirrors one authoritative full
     * provider refund on its one-time charge order.
     */
    private const ACCOUNTING_REFUND_META = '_arraysubs_switch_accounting_refund';
    private const ACCOUNTING_REFUND_PENDING_META = '_arraysubs_switch_accounting_refund_pending';

    /**
     * Request-local lifecycle locks retained across gateway processing.
     *
     * Each depth owns one refund, subscription, and payment lock acquisition in
     * that canonical order. This lets a synchronous payment callback re-enter
     * the paid-order finalizer without opening a refund race.
     *
     * @var array<int, array{subscription_id: int, source_order_id: int, depth: int}>
     */
    private static array $paymentLocks = [];

    /**
     * Whether the payment-lock shutdown cleanup has been registered.
     */
    private static bool $paymentLockShutdownRegistered = false;


    /**
     * Create a WooCommerce order for proration charge
     *
     * @param int    $subscription_id Subscription ID
     * @param array  $proration       Proration details
     * @param int    $quantity        Quantity
     * @param string $payment_method  Payment method
     * @return int|\WP_Error Order ID or error
     */
    public static function createProrationOrder(int $subscription_id, array $proration, int $quantity, string $payment_method)
    {
        $subscription_id = absint($subscription_id);
        $proration_type = sanitize_key((string) ($proration['proration_type'] ?? ''));

        $cleanup_result = self::cleanupStaleProrationOrders($subscription_id);
        if (is_wp_error($cleanup_result)) {
            return $cleanup_result;
        }

        // Resolve before locking, then verify again while locked. If a renewal
        // commits between those reads, retry with its new source order. Refund
        // locks must always precede the subscription lock globally.
        for ($attempt = 0; $attempt < 3; ++$attempt) {
            $source_order_id = ProrationCalculator::PRORATE_IMMEDIATELY === $proration_type
                ? self::resolveCandidateCreditSourceOrderId($subscription_id)
                : 0;
            if (is_wp_error($source_order_id)) {
                return $source_order_id;
            }

            if (!self::acquireProrationCreationLocks($subscription_id, $source_order_id)) {
                return new \WP_Error(
                    'plan_switch_order_creation_locked',
                    __('This subscription or its paid cycle is already being updated. Please refresh and try again.', 'arraysubs')
                );
            }

            try {
                $result = self::createProrationOrderLocked(
                    $subscription_id,
                    $proration,
                    $quantity,
                    $payment_method,
                    $source_order_id
                );
            } finally {
                self::releaseProrationCreationLocks($subscription_id, $source_order_id);
            }

            if (!is_wp_error($result) || 'plan_switch_credit_source_changed' !== $result->get_error_code()) {
                return $result;
            }
        }

        return new \WP_Error(
            'plan_switch_credit_source_unstable',
            __('The current paid cycle changed while the plan switch was being prepared. Please try again.', 'arraysubs')
        );
    }


    /**
     * Create the proration order while the subscription mutation lock is held.
     *
     * @param int    $subscription_id Subscription ID.
     * @param array  $proration       Server-side proration input.
     * @param int    $quantity        Target quantity.
     * @param string $payment_method  Requested payment method.
     * @param int    $source_order_id Locked paid-cycle source order ID.
     * @return int|\WP_Error Order ID or error.
     */
    private static function createProrationOrderLocked(
        int $subscription_id,
        array $proration,
        int $quantity,
        string $payment_method,
        int $source_order_id
    ) {
        self::refreshSubscriptionState($subscription_id);
        $subscription = arraysubs_get_subscription($subscription_id);
        if (!$subscription instanceof \WP_Post) {
            return new \WP_Error('invalid_subscription', __('Subscription not found', 'arraysubs'));
        }

        if (!in_array($subscription->post_status, ['arraysubs-active', 'arraysubs-trial'], true)) {
            return new \WP_Error(
                'subscription_not_switchable',
                __('Only active or trial subscriptions can switch plans.', 'arraysubs')
            );
        }

        $customer_id = absint(get_post_meta($subscription_id, '_customer_id', true));
        if ($customer_id <= 0) {
            return new \WP_Error(
                'invalid_subscription_customer',
                __('The subscription does not have a valid customer.', 'arraysubs')
            );
        }

        $open_order = self::getOpenProrationOrder($subscription_id);
        if (is_wp_error($open_order)) {
            return $open_order;
        }

        if ($open_order instanceof \WC_Order) {
            return new \WP_Error(
                'plan_switch_payment_pending',
                __('A plan-switch payment is already pending for this subscription.', 'arraysubs'),
                [
                    'order_id' => $open_order->get_id(),
                    'checkout_url' => $open_order->get_checkout_payment_url(),
                ]
            );
        }

        $billing_gateway = sanitize_key((string) get_post_meta($subscription_id, '_payment_gateway', true));
        $saved_payment_method = sanitize_key((string) get_post_meta($subscription_id, '_payment_method', true));
        $subscription_payment_method = $saved_payment_method ?: $billing_gateway;
        $requested_payment_method = sanitize_key($payment_method);
        $requires_gateway_approval = self::hasRemoteBillingAgreement($subscription_id);
        // Automatic billing keeps its provider for the switch payment. Manual
        // billing pins nothing: the customer picks any offered method when
        // paying, and the subscription's own method stays unchanged.
        $payment_method_locked = self::requiresRecurringPaymentMethodForSwitch($subscription_id);

        if (
            $payment_method_locked
            && $requested_payment_method !== ''
            && $requested_payment_method !== $subscription_payment_method
        ) {
            return new \WP_Error(
                'plan_switch_gateway_mismatch',
                __('This subscription must use its recurring billing provider for the plan-switch payment.', 'arraysubs')
            );
        }

        // A gateway that owns the billing clock cannot pay a manual
        // subscription's switch (it would start a recurring agreement), so it
        // is never preselected.
        if (!$payment_method_locked && self::paymentMethodOwnsBillingClock($requested_payment_method)) {
            $requested_payment_method = '';
        }

        $order_payment_method = $payment_method_locked
            ? $subscription_payment_method
            : ($requested_payment_method ?: $subscription_payment_method);

        $new_product_id = absint($proration['new_product_id'] ?? 0);
        $eligibility = ProrationCalculator::validateSwitchTarget($subscription_id, $new_product_id);
        if (is_wp_error($eligibility)) {
            return $eligibility;
        }

        $proration_type = sanitize_key((string) ($proration['proration_type'] ?? ''));
        if (!in_array($proration_type, [ProrationCalculator::PRORATE_IMMEDIATELY, ProrationCalculator::NO_PRORATION], true)) {
            return new \WP_Error(
                'invalid_proration_type',
                __('This plan switch does not use an immediate payment mode.', 'arraysubs')
            );
        }

        if ($quantity <= 0) {
            return new \WP_Error('invalid_switch_quantity', __('The switch quantity is invalid.', 'arraysubs'));
        }
        $quantity = absint($quantity);

        // Recalculate under the caller's subscription mutation lock. The
        // resulting server-owned values are the only values frozen into the
        // payment order; never trust a preview payload supplied by a client.
        $expected_proration = $proration;
        $proration = ProrationCalculator::calculate(
            $subscription_id,
            $new_product_id,
            $proration_type,
            $quantity
        );
        if (empty($proration['success'])) {
            return new \WP_Error(
                'proration_calculation_failed',
                $proration['error'] ?? __('Failed to calculate proration.', 'arraysubs')
            );
        }

        // A cent boundary, price edit, refund, renewal, or other state change
        // may occur after the REST controller validates the customer's quote
        // but before this canonical lock scope begins. Never create an order
        // for terms other than the exact server result the controller accepted.
        if (!self::prorationQuoteTermsMatch(
            self::buildProrationQuoteTerms($expected_proration),
            $proration
        )) {
            return new \WP_Error(
                'plan_switch_quote_changed',
                __('The plan-switch price or terms changed.', 'arraysubs'),
                ['proration' => $proration]
            );
        }

        $credit_source = is_array($proration['credit_source'] ?? null)
            ? $proration['credit_source']
            : [];
        $calculated_source_order_id = absint($credit_source['order_id'] ?? 0);
        $calculated_credit_amount = (float) ($proration['credit_amount'] ?? 0);
        if (
            $calculated_credit_amount > 0
            && (
                $calculated_source_order_id <= 0
                || $calculated_source_order_id !== $source_order_id
                || !ActionScheduler::ownsLock(
                    ActionScheduler::HOOK_ORDER_REFUND_CREATION,
                    [$calculated_source_order_id],
                    HOUR_IN_SECONDS
                )
            )
        ) {
            return new \WP_Error(
                'plan_switch_credit_source_changed',
                __('The current paid cycle changed while the plan switch was being prepared.', 'arraysubs')
            );
        }

        if (
            absint($proration['subscription_id'] ?? 0) !== $subscription_id
            || absint($proration['current_product_id'] ?? 0) !== absint($eligibility['current_product_id'] ?? 0)
            || absint($proration['new_product_id'] ?? 0) !== $new_product_id
            || absint($proration['quantity'] ?? 0) !== $quantity
            || sanitize_key((string) ($proration['proration_type'] ?? '')) !== $proration_type
            || ($proration['switch_type'] ?? '') !== ($eligibility['switch_type'] ?? '')
            || !self::isFiniteNonNegativeAmount($proration['net_amount'] ?? null)
            || !self::isFiniteNonNegativeAmount($proration['credit_amount'] ?? null)
            || !self::isFiniteNonNegativeAmount($proration['charge_amount'] ?? null)
            || !self::isFiniteNonNegativeAmount($proration['switch_fee'] ?? 0)
            || !self::isFiniteNonNegativeAmount($proration['refund_amount'] ?? 0)
            || !self::isValidProrationCreditSource(
                $credit_source,
                $calculated_credit_amount,
                max(0, min(8, (int) wc_get_price_decimals()))
            )
            || !self::isValidProrationEconomics(
                $proration,
                max(0, min(8, (int) wc_get_price_decimals()))
            )
            || !is_array($proration['new_plan'] ?? null)
            || !self::isFiniteNonNegativeAmount($proration['new_plan']['price'] ?? null)
            || sanitize_key((string) ($proration['new_plan']['billing_period'] ?? '')) === ''
            || absint($proration['new_plan']['billing_interval'] ?? 0) <= 0
            || !preg_match('/^[A-Z]{3}$/', strtoupper((string) ($proration['currency'] ?? '')))
        ) {
            return new \WP_Error(
                'invalid_proration_contract',
                __('The calculated plan-switch contract is inconsistent.', 'arraysubs')
            );
        }

        $source_error = self::validateProrationCreditSourceBeforeReservation(
            $subscription_id,
            $proration,
            $source_order_id
        );
        if (is_wp_error($source_error)) {
            return $source_error;
        }

        // Get new product
        $new_product = wc_get_product($new_product_id);
        if (!$new_product instanceof \WC_Product) {
            return new \WP_Error('invalid_product', __('New product not found', 'arraysubs'));
        }

        if ($new_product->is_sold_individually() && $quantity !== 1) {
            return new \WP_Error(
                'invalid_switch_quantity',
                __('The target plan can only be purchased individually.', 'arraysubs')
            );
        }

        $maximum_quantity = (int) $new_product->get_max_purchase_quantity();
        if ($maximum_quantity >= 0 && $quantity > $maximum_quantity) {
            return new \WP_Error(
                'invalid_switch_quantity',
                __('The requested quantity is not available for the target plan.', 'arraysubs')
            );
        }

        if ((float) ($proration['refund_amount'] ?? 0) > 0 && !ProrationCalculator::isPlanSwitchCreditSupported()) {
            return new \WP_Error('plan_switch_credit_unavailable', __('Store credit is unavailable for this plan switch.', 'arraysubs'));
        }

        $net_amount = (float) ($proration['net_amount'] ?? 0);
        $refund_amount = (float) ($proration['refund_amount'] ?? 0);
        $switch_fee = (float) ($proration['switch_fee'] ?? 0);
        $settlement_mode = self::SETTLEMENT_MODE_PAYMENT;

        if ($net_amount <= 0) {
            if (
                ProrationCalculator::PRORATE_IMMEDIATELY !== $proration_type
                || (float) ($proration['credit_amount'] ?? 0) <= 0
                || $switch_fee > 0
            ) {
                return new \WP_Error(
                    'empty_proration_charge',
                    __('This plan switch does not require a settlement order.', 'arraysubs')
                );
            }

            if ($requires_gateway_approval) {
                return new \WP_Error(
                    'provider_owned_credit_only_switch',
                    __('This billing provider must approve the downgrade settlement before the plan can change.', 'arraysubs')
                );
            }

            $settlement_mode = self::SETTLEMENT_MODE_CREDIT_ONLY;
        }

        if (
            self::SETTLEMENT_MODE_PAYMENT === $settlement_mode
            && $payment_method_locked
            && $order_payment_method === ''
        ) {
            return new \WP_Error(
                'plan_switch_payment_method_missing',
                __('The subscription does not have a valid payment method for this plan switch.', 'arraysubs')
            );
        }

        $order = null;
        $contract = [];
        $credit_reservation_persisted = false;

        try {
            $order = wc_create_order([
                // A zero-payment settlement is an internal audit row, not a
                // customer purchase. Keeping it guest-owned prevents it from
                // inflating order counts or granting paid/download semantics.
                'customer_id' => self::SETTLEMENT_MODE_CREDIT_ONLY === $settlement_mode
                    ? 0
                    : $customer_id,
            ]);

            if (is_wp_error($order)) {
                return $order;
            }

            if (self::SETTLEMENT_MODE_CREDIT_ONLY === $settlement_mode) {
                // Keep the audit order guest-owned while retaining a verified
                // identity link for any later same-cycle value reservation.
                $customer_email = sanitize_email((string) get_post_meta(
                    $subscription_id,
                    '_customer_email',
                    true
                ));
                if ('' === $customer_email) {
                    $customer = get_userdata($customer_id);
                    $customer_email = $customer instanceof \WP_User
                        ? sanitize_email((string) $customer->user_email)
                        : '';
                }
                $order->set_billing_email($customer_email);
            }

            // Add line items for proration charge.
            //
            // The switch fee, when configured, is split out into its own
            // line item so the customer (and admin) can see how the total
            // breaks down between proration and the configured switch fee.
            $proration_amount = max(0, $net_amount - $switch_fee);

            if (
                self::SETTLEMENT_MODE_PAYMENT === $settlement_mode
                && ($proration_amount > 0 || $switch_fee <= 0)
            ) {
                $item = new \WC_Order_Item_Fee();
                $item->set_name(sprintf(
                    /* translators: 1: switch type, 2: new product name */
                    __('Plan %1$s to %2$s - Proration', 'arraysubs'),
                    ucfirst($proration['switch_type']),
                    arraysubs_get_subscription_product_name($new_product)
                ));
                $item->set_amount($proration_amount);
                $item->set_total($proration_amount);
                // The signed contract freezes the exact customer charge. Keep
                // its accounting-only proration adjustment outside product tax
                // rules so calculate_totals() cannot alter that amount later.
                $item->set_tax_status('none');
                $item->add_meta_data(self::ORDER_CHARGE_ROLE_META, self::ORDER_CHARGE_ROLE_PRORATION, true);
                $order->add_item($item);
            }

            if (self::SETTLEMENT_MODE_PAYMENT === $settlement_mode && $switch_fee > 0) {
                $fee_item = new \WC_Order_Item_Fee();
                $fee_item->set_name(sprintf(
                    /* translators: %s: switch type label */
                    __('Plan %s switch fee', 'arraysubs'),
                    ucfirst($proration['switch_type'])
                ));
                $fee_item->set_amount($switch_fee);
                $fee_item->set_total($switch_fee);
                $fee_item->set_tax_status('none');
                $fee_item->add_meta_data(self::ORDER_CHARGE_ROLE_META, self::ORDER_CHARGE_ROLE_SWITCH_FEE, true);
                $order->add_item($fee_item);
            }

            // Set order meta
            $order->set_currency($proration['currency']);
            $order->update_meta_data('_subscription_id', $subscription_id); // Standard key for subscription-related order lookups
            $order->update_meta_data('_arraysubs_subscription_id', $subscription_id); // For plan switch specific lookups
            $order->update_meta_data('_arraysubs_order_type', 'plan_switch');
            $order->update_meta_data('_arraysubs_switch_type', $proration['switch_type']);
            $order->update_meta_data('_arraysubs_old_product_id', $proration['current_product_id']);
            $order->update_meta_data('_arraysubs_new_product_id', $proration['new_product_id']);
            $order->update_meta_data('_arraysubs_proration_data', $proration); // Store full proration data
            $order->update_meta_data('_arraysubs_switch_quantity', $quantity);
            $order->update_meta_data(self::SETTLEMENT_MODE_META, $settlement_mode);
            $order->set_created_via('arraysubs_plan_switch');

            // Copy billing address from subscription's original order
            $original_order_id = get_post_meta($subscription_id, '_original_order_id', true);

            if (!$original_order_id) {
                $original_order_id = get_post_meta($subscription_id, '_parent_order_id', true);
            }

            if (
                self::SETTLEMENT_MODE_PAYMENT === $settlement_mode
                && $original_order_id
            ) {
                $original_order = wc_get_order($original_order_id);
                if ($original_order) {
                    $order->set_address($original_order->get_address('billing'), 'billing');
                    $order->set_address($original_order->get_address('shipping'), 'shipping');
                }
            }

            // An automatically billed subscription pays through its own
            // provider; a REST-supplied one-time gateway never bypasses it.
            // For manual billing this is only the preselected method.
            if (self::SETTLEMENT_MODE_PAYMENT === $settlement_mode) {
                $order->set_payment_method($order_payment_method);
            }
            $order->update_meta_data('_arraysubs_billing_gateway', $billing_gateway);

            // Calculate totals
            $order->calculate_totals();

            $contract = self::buildProrationOrderContract(
                $order,
                $subscription,
                $proration,
                $quantity,
                $proration_amount,
                $switch_fee,
                $billing_gateway,
                $subscription_payment_method,
                $payment_method_locked,
                $requires_gateway_approval,
                $settlement_mode
            );
            $order->update_meta_data(self::ORDER_CONTRACT_META, $contract);
            $order->update_meta_data(
                self::ORDER_CONTRACT_SIGNATURE_META,
                self::signProrationOrderContract($contract)
            );

            // Add order note
            $order->add_order_note(sprintf(
                /* translators: 1: subscription ID, 2: switch type */
                __('Plan switch proration order for subscription #%1$d (%2$s)', 'arraysubs'),
                $subscription_id,
                $proration['switch_type']
            ));

            $order->save();

            $reservation_result = self::persistProrationCreditReservation(
                $order,
                $contract
            );
            if (is_wp_error($reservation_result)) {
                $order->update_status(
                    'cancelled',
                    __('Plan-switch order cancelled because its paid-cycle credit could not be reserved.', 'arraysubs')
                );
                $order = self::reloadOrder($order->get_id()) ?: $order;
                self::releaseProrationCreditReservation(
                    $order,
                    $contract,
                    'creation_failed'
                );

                return $reservation_result;
            }
            $credit_reservation_persisted = (float) ($contract['proration']['credit_amount'] ?? 0) > 0;

            update_post_meta($subscription_id, self::PENDING_ORDER_META, $order->get_id());
            if (absint(get_post_meta($subscription_id, self::PENDING_ORDER_META, true)) !== $order->get_id()) {
                $order->update_status(
                    'cancelled',
                    __('Plan-switch order cancelled because its subscription claim could not be stored.', 'arraysubs')
                );
                $order = self::reloadOrder($order->get_id()) ?: $order;
                $release_result = self::releaseProrationCreditReservation(
                    $order,
                    $contract,
                    'creation_failed'
                );
                if (is_wp_error($release_result)) {
                    return $release_result;
                }
                $credit_reservation_persisted = false;

                return new \WP_Error(
                    'plan_switch_order_claim_failed',
                    __('The plan-switch payment could not be reserved safely. Please try again.', 'arraysubs')
                );
            }

            if (self::SETTLEMENT_MODE_PAYMENT === $settlement_mode) {
                // Keep charged proration on the standard manual WooCommerce flow.
                self::attemptAutoPayment($order);
            }

            return $order->get_id();
        } catch (\Throwable $throwable) {
            if (
                $credit_reservation_persisted
                && $order instanceof \WC_Order
                && is_array($contract)
            ) {
                if (!$order->has_status('cancelled')) {
                    $order->update_status(
                        'cancelled',
                        __('Plan-switch order cancelled after an incomplete creation attempt.', 'arraysubs')
                    );
                    $order = self::reloadOrder($order->get_id()) ?: $order;
                }
                $release_result = self::releaseProrationCreditReservation(
                    $order,
                    $contract,
                    'creation_failed'
                );
                if (is_wp_error($release_result)) {
                    self::logInternalFailure(
                        'Plan-switch paid-cycle reservation cleanup failed.',
                        $subscription_id,
                        new \RuntimeException($release_result->get_error_code())
                    );
                }
            }

            self::logInternalFailure(
                'Plan-switch order creation failed.',
                $subscription_id,
                $throwable
            );

            return new \WP_Error(
                'order_creation_failed',
                __('The plan-switch payment order could not be created.', 'arraysubs')
            );
        }
    }


    /**
     * Get and authenticate the frozen contract for a proration order.
     *
     * Payment gateways use this method while an order is pending, and the paid
     * order handler uses the same method before mutating the subscription. A
     * signed contract prevents editable order meta or fee rows from becoming a
     * different plan switch after the customer accepted the original charge.
     *
     * @param \WC_Order $order                       Proration order.
     * @param bool      $allow_cancelled             Whether an abandonment retry may authenticate a cancelled order.
     * @param bool      $validate_subscription_state Whether current subscription state must match the contract.
     * @param bool      $allow_compensation_refund   Whether a stamped full-refund recovery may authenticate.
     * @return array|\WP_Error Authenticated contract or validation error.
     */
    public static function getProrationOrderContract(
        \WC_Order $order,
        bool $allow_cancelled = false,
        bool $validate_subscription_state = true,
        bool $allow_compensation_refund = false
    ) {
        if ($order->get_meta('_arraysubs_order_type') !== 'plan_switch') {
            return new \WP_Error(
                'not_plan_switch_order',
                __('This order is not a plan-switch payment.', 'arraysubs')
            );
        }

        if ($order->get_created_via() !== 'arraysubs_plan_switch') {
            return new \WP_Error(
                'invalid_plan_switch_origin',
                __('The plan-switch order origin could not be verified.', 'arraysubs')
            );
        }

        $allowed_statuses = [
            'pending',
            'failed',
            'on-hold',
            'processing',
            'completed',
            self::CREDIT_ONLY_ORDER_STATUS,
        ];
        if ($allow_cancelled) {
            $allowed_statuses[] = 'cancelled';
        }
        if ($allow_compensation_refund) {
            $allowed_statuses[] = 'refunded';
        }

        if (!in_array($order->get_status(), $allowed_statuses, true)) {
            return new \WP_Error(
                'invalid_plan_switch_order_status',
                __('This plan-switch order is no longer payable.', 'arraysubs')
            );
        }

        if (!$allow_compensation_refund && self::hasProrationCompensationState($order)) {
            return new \WP_Error(
                'plan_switch_order_compensated',
                __('This plan-switch payment has entered terminal compensation.', 'arraysubs')
            );
        }

        $contract = $order->get_meta(self::ORDER_CONTRACT_META);
        $signature = (string) $order->get_meta(self::ORDER_CONTRACT_SIGNATURE_META);

        if (!is_array($contract) || $signature === '') {
            return new \WP_Error(
                'missing_plan_switch_contract',
                __('The plan-switch payment contract is missing.', 'arraysubs')
            );
        }

        $expected_signature = self::signProrationOrderContract($contract);
        if (!hash_equals($expected_signature, $signature)) {
            return new \WP_Error(
                'invalid_plan_switch_signature',
                __('The plan-switch payment contract could not be authenticated.', 'arraysubs')
            );
        }

        $required_keys = [
            'version',
            'order_id',
            'subscription_id',
            'customer_id',
            'old_product_id',
            'new_product_id',
            'quantity',
            'switch_type',
            'proration_type',
            'currency',
            'billing_gateway',
            'payment_method',
            'payment_method_locked',
            'requires_gateway_approval',
            'settlement_mode',
            'credit_destination',
            'price_decimals',
            'proration_amount',
            'switch_fee_amount',
            'order_total',
            'old_plan',
            'new_plan',
            'proration',
            'credit_source',
            'cycle_value',
            'proration_hash',
        ];

        foreach ($required_keys as $required_key) {
            if (!array_key_exists($required_key, $contract)) {
                return new \WP_Error(
                    'incomplete_plan_switch_contract',
                    __('The plan-switch payment contract is incomplete.', 'arraysubs')
                );
            }
        }

        if (
            absint($contract['version']) !== self::ORDER_CONTRACT_VERSION
            || absint($contract['order_id']) !== $order->get_id()
            || absint($contract['subscription_id']) <= 0
            || absint($contract['customer_id']) <= 0
            || absint($contract['old_product_id']) <= 0
            || absint($contract['new_product_id']) <= 0
            || absint($contract['quantity']) <= 0
            || !is_array($contract['old_plan'])
            || !is_array($contract['new_plan'])
            || !is_array($contract['proration'])
            || !is_array($contract['credit_source'])
            || !is_array($contract['cycle_value'])
        ) {
            return new \WP_Error(
                'invalid_plan_switch_contract',
                __('The plan-switch payment contract is invalid.', 'arraysubs')
            );
        }

        $required_old_plan_keys = ['status', 'product_id', 'variation_id', 'price', 'quantity', 'billing_period', 'billing_interval', 'currency', 'next_payment_date'];
        $required_new_plan_keys = ['product_id', 'variation_id', 'price', 'gross_price', 'billing_period', 'billing_interval', 'next_payment_date'];
        $required_proration_keys = ['value_basis', 'credit_amount', 'charge_amount', 'net_amount', 'switch_fee', 'refund_amount'];

        if (
            array_diff($required_old_plan_keys, array_keys($contract['old_plan']))
            || array_diff($required_new_plan_keys, array_keys($contract['new_plan']))
            || array_diff($required_proration_keys, array_keys($contract['proration']))
            || !in_array($contract['switch_type'], ['upgrade', 'downgrade', 'crossgrade'], true)
            || !in_array($contract['proration_type'], [ProrationCalculator::PRORATE_IMMEDIATELY, ProrationCalculator::NO_PRORATION], true)
            || !preg_match('/^[A-Z]{3}$/', (string) $contract['currency'])
            || ($contract['credit_destination'] ?? '') !== ((float) ($contract['proration']['refund_amount'] ?? 0) > 0 ? 'subscription' : 'none')
            || !is_bool($contract['requires_gateway_approval'])
            || !is_bool($contract['payment_method_locked'])
            || !in_array(
                $contract['settlement_mode'],
                [self::SETTLEMENT_MODE_PAYMENT, self::SETTLEMENT_MODE_CREDIT_ONLY],
                true
            )
            || (
                self::SETTLEMENT_MODE_PAYMENT === $contract['settlement_mode']
                && $contract['payment_method_locked']
                && sanitize_key((string) $contract['payment_method']) === ''
            )
            || ($contract['requires_gateway_approval'] && sanitize_key((string) $contract['billing_gateway']) === '')
            || ($contract['requires_gateway_approval'] && !$contract['payment_method_locked'])
            || !preg_match('/^[a-f0-9]{64}$/', (string) $contract['proration_hash'])
            || !self::isFiniteNonNegativeAmount($contract['proration_amount'])
            || !self::isFiniteNonNegativeAmount($contract['switch_fee_amount'])
            || !self::isFiniteNonNegativeAmount($contract['order_total'])
            || !self::isFiniteNonNegativeAmount($contract['old_plan']['price'])
            || !self::isFiniteNonNegativeAmount($contract['new_plan']['price'])
            || !self::isFiniteNonNegativeAmount($contract['new_plan']['gross_price'])
            || 'customer_gross' !== sanitize_key((string) $contract['proration']['value_basis'])
            || !self::isFiniteNonNegativeAmount($contract['proration']['credit_amount'])
            || !self::isFiniteNonNegativeAmount($contract['proration']['charge_amount'])
            || !self::isFiniteNonNegativeAmount($contract['proration']['net_amount'])
            || !self::isFiniteNonNegativeAmount($contract['proration']['switch_fee'])
            || !self::isFiniteNonNegativeAmount($contract['proration']['refund_amount'])
            || !self::isValidProrationCreditSource(
                $contract['credit_source'],
                (float) $contract['proration']['credit_amount'],
                absint($contract['price_decimals'])
            )
            || !self::isValidProrationEconomics(
                $contract['proration'],
                absint($contract['price_decimals'])
            )
            || !self::isValidProrationContractEconomics($contract)
            || !self::isValidProrationCycleValue($contract)
            || sanitize_key((string) $contract['old_plan']['status']) === ''
            || absint($contract['old_plan']['quantity']) <= 0
            || sanitize_key((string) $contract['old_plan']['billing_period']) === ''
            || absint($contract['old_plan']['billing_interval']) <= 0
            || sanitize_key((string) $contract['new_plan']['billing_period']) === ''
            || absint($contract['new_plan']['billing_interval']) <= 0
            || absint($contract['old_plan']['product_id']) <= 0
            || absint($contract['new_plan']['product_id']) <= 0
            || (
                self::SETTLEMENT_MODE_CREDIT_ONLY === $contract['settlement_mode']
                && (
                    !empty($contract['requires_gateway_approval'])
                    || ProrationCalculator::PRORATE_IMMEDIATELY !== $contract['proration_type']
                    || (float) $contract['proration']['credit_amount'] <= 0
                    || (float) $contract['proration']['net_amount'] !== 0.0
                    || (float) $contract['proration']['switch_fee'] !== 0.0
                    || (float) $contract['proration_amount'] !== 0.0
                    || (float) $contract['switch_fee_amount'] !== 0.0
                    || (float) $contract['order_total'] !== 0.0
                )
            )
            || (
                self::SETTLEMENT_MODE_PAYMENT === $contract['settlement_mode']
                && (float) $contract['order_total'] <= 0
            )
        ) {
            return new \WP_Error(
                'invalid_plan_switch_contract_values',
                __('The plan-switch payment contract values are invalid.', 'arraysubs')
            );
        }

        $subscription_id = absint($contract['subscription_id']);
        $new_product_id = absint($contract['new_product_id']);
        $quantity = absint($contract['quantity']);

        if (
            (
                self::SETTLEMENT_MODE_PAYMENT === $contract['settlement_mode']
                && absint($order->get_customer_id()) !== absint($contract['customer_id'])
            )
            || (
                self::SETTLEMENT_MODE_CREDIT_ONLY === $contract['settlement_mode']
                && absint($order->get_customer_id()) !== 0
            )
            || absint($order->get_meta('_subscription_id')) !== $subscription_id
            || absint($order->get_meta('_arraysubs_subscription_id')) !== $subscription_id
            || absint($order->get_meta('_arraysubs_old_product_id')) !== absint($contract['old_product_id'])
            || absint($order->get_meta('_arraysubs_new_product_id')) !== $new_product_id
            || absint($order->get_meta('_arraysubs_switch_quantity')) !== $quantity
            || sanitize_key((string) $order->get_meta('_arraysubs_switch_type')) !== $contract['switch_type']
            || strtoupper((string) $order->get_currency()) !== $contract['currency']
            || sanitize_key((string) $order->get_meta('_arraysubs_billing_gateway')) !== $contract['billing_gateway']
            || (
                self::SETTLEMENT_MODE_PAYMENT === $contract['settlement_mode']
                && $contract['payment_method_locked']
                && sanitize_key((string) $order->get_payment_method()) !== $contract['payment_method']
            )
            || (
                self::SETTLEMENT_MODE_CREDIT_ONLY === $contract['settlement_mode']
                && sanitize_key((string) $order->get_payment_method()) !== ''
            )
            || sanitize_key((string) $order->get_meta(self::SETTLEMENT_MODE_META)) !== $contract['settlement_mode']
        ) {
            return new \WP_Error(
                'plan_switch_order_meta_mismatch',
                __('The plan-switch order no longer matches its payment contract.', 'arraysubs')
            );
        }

        $stored_proration = $order->get_meta('_arraysubs_proration_data');
        if (
            !is_array($stored_proration)
            || !hash_equals(
                (string) $contract['proration_hash'],
                self::hashContractValue($stored_proration)
            )
        ) {
            return new \WP_Error(
                'plan_switch_proration_mismatch',
                __('The plan-switch proration data no longer matches the payment contract.', 'arraysubs')
            );
        }

        $layout_error = self::validateProrationOrderLayout(
            $order,
            $contract,
            $allow_compensation_refund
        );
        if (is_wp_error($layout_error)) {
            return $layout_error;
        }

        $reservation_error = self::validateProrationCreditReservation(
            $contract,
            self::hashContractValue($contract)
        );
        if (is_wp_error($reservation_error)) {
            return $reservation_error;
        }

        $contract_fingerprint = self::hashContractValue($contract);
        if (
            self::SETTLEMENT_MODE_CREDIT_ONLY === $contract['settlement_mode']
            && $order->has_status(self::CREDIT_ONLY_ORDER_STATUS)
            && !self::hasAuthenticatedProcessedMarker($order, $contract, $contract_fingerprint)
        ) {
            return new \WP_Error(
                'credit_only_plan_switch_settled_early',
                __('The credit-only settlement reached its terminal status before finalization evidence was stored.', 'arraysubs')
            );
        }

        // Only an HMAC-authenticated terminal marker may bypass live
        // subscription validation. A lone/torn `processed=yes` write is
        // deliberately treated as retryable state, not proof of completion.
        if (self::hasAuthenticatedProcessedMarker(
            $order,
            $contract,
            $contract_fingerprint
        )) {
            return $contract;
        }

        if (!$validate_subscription_state) {
            return $contract;
        }

        self::refreshSubscriptionState($subscription_id);
        $subscription = arraysubs_get_subscription($subscription_id);
        $state_error = self::validateSubscriptionAgainstContract($subscription, $contract);
        if (is_wp_error($state_error)) {
            $contract_fingerprint = self::hashContractValue($contract);
            $last_applied_contract = (string) get_post_meta(
                $subscription_id,
                '_arraysubs_last_plan_switch_contract',
                true
            );
            $final_state_error = self::validateSubscriptionFinalState($subscription, $contract);
            $recoverable_state_error = self::validateSubscriptionRecoverableState($subscription, $contract);

            if (
                $last_applied_contract !== ''
                && hash_equals($contract_fingerprint, $last_applied_contract)
                && (
                    !is_wp_error($final_state_error)
                    || !is_wp_error($recoverable_state_error)
                )
            ) {
                return $contract;
            }

            return $state_error;
        }

        return $contract;
    }


    /**
     * Let billing extensions approve a non-order plan-switch mutation.
     *
     * This contract is used only for switch modes without a paid proration
     * order. Remote-billed gateways must explicitly approve or return WP_Error;
     * core will not schedule or apply the local switch when any extension fails.
     * Callers must hold the subscription mutation lock for the full prepare and
     * persistence sequence.
     *
     * @param \WP_Post $subscription Source subscription.
     * @param array    $context      Server-owned switch context.
     * @return true|\WP_Error
     */
    public static function prepareSubscriptionSwitch(\WP_Post $subscription, array $context)
    {
        $subscription_id = $subscription->ID;
        $required_keys = [
            'mode',
            'subscription_id',
            'customer_id',
            'old_product_id',
            'new_product_id',
            'quantity',
            'switch_type',
            'proration_type',
            'currency',
            'billing_gateway',
            'payment_method',
            'requires_gateway_approval',
            'old_plan',
            'new_plan',
            'proration',
        ];

        foreach ($required_keys as $required_key) {
            if (!array_key_exists($required_key, $context)) {
                return new \WP_Error(
                    'incomplete_plan_switch_context',
                    __('The plan-switch context is incomplete.', 'arraysubs')
                );
            }
        }

        if (
            !in_array($context['mode'], ['deferred', 'immediate_no_payment'], true)
            || absint($context['subscription_id']) !== $subscription_id
            || absint($context['customer_id']) <= 0
            || absint($context['old_product_id']) <= 0
            || absint($context['new_product_id']) <= 0
            || absint($context['quantity']) <= 0
            || !in_array($context['switch_type'], ['upgrade', 'downgrade', 'crossgrade'], true)
            || !in_array($context['proration_type'], [ProrationCalculator::APPLY_AT_RENEWAL, ProrationCalculator::PRORATE_IMMEDIATELY, ProrationCalculator::NO_PRORATION], true)
            || !preg_match('/^[A-Z]{3}$/', (string) $context['currency'])
            || !is_bool($context['requires_gateway_approval'])
            || (
                $context['requires_gateway_approval']
                && (
                    sanitize_key((string) $context['billing_gateway']) === ''
                    || sanitize_key((string) $context['payment_method']) === ''
                )
            )
            || !is_array($context['old_plan'])
            || !is_array($context['new_plan'])
            || !is_array($context['proration'])
        ) {
            return new \WP_Error(
                'invalid_plan_switch_context',
                __('The plan-switch context is invalid.', 'arraysubs')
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


        $required_old_plan_keys = ['status', 'product_id', 'variation_id', 'price', 'quantity', 'billing_period', 'billing_interval', 'currency', 'next_payment_date'];
        $required_new_plan_keys = ['product_id', 'variation_id', 'price', 'gross_price', 'billing_period', 'billing_interval', 'next_payment_date'];
        $required_proration_keys = ['value_basis', 'credit_amount', 'charge_amount', 'net_amount', 'switch_fee', 'refund_amount'];
        if (
            array_diff($required_old_plan_keys, array_keys($context['old_plan']))
            || array_diff($required_new_plan_keys, array_keys($context['new_plan']))
            || array_diff($required_proration_keys, array_keys($context['proration']))
            || !self::isFiniteNonNegativeAmount($context['old_plan']['price'])
            || !self::isFiniteNonNegativeAmount($context['new_plan']['price'])
            || !self::isFiniteNonNegativeAmount($context['new_plan']['gross_price'])
            || 'customer_gross' !== sanitize_key((string) $context['proration']['value_basis'])
            || !self::isFiniteNonNegativeAmount($context['proration']['credit_amount'])
            || !self::isFiniteNonNegativeAmount($context['proration']['charge_amount'])
            || !self::isFiniteNonNegativeAmount($context['proration']['net_amount'])
            || !self::isFiniteNonNegativeAmount($context['proration']['switch_fee'])
            || !self::isFiniteNonNegativeAmount($context['proration']['refund_amount'])
            || absint($context['old_plan']['quantity']) <= 0
            || sanitize_key((string) $context['old_plan']['billing_period']) === ''
            || absint($context['old_plan']['billing_interval']) <= 0
            || sanitize_key((string) $context['new_plan']['billing_period']) === ''
            || absint($context['new_plan']['billing_interval']) <= 0
            || absint($context['old_plan']['product_id']) <= 0
            || absint($context['new_plan']['product_id']) <= 0
        ) {
            return new \WP_Error(
                'invalid_plan_switch_context_values',
                __('The plan-switch billing context is invalid.', 'arraysubs')
            );
        }

        if (
            ('deferred' === $context['mode'] && ProrationCalculator::APPLY_AT_RENEWAL !== $context['proration_type'])
            || ('immediate_no_payment' === $context['mode'] && ProrationCalculator::APPLY_AT_RENEWAL === $context['proration_type'])
        ) {
            return new \WP_Error(
                'invalid_plan_switch_context_mode',
                __('The plan-switch mode does not match its billing policy.', 'arraysubs')
            );
        }

        $state_contract = [
            'subscription_id' => $subscription_id,
            'customer_id' => absint($context['customer_id']),
            'old_product_id' => absint($context['old_product_id']),
            'new_product_id' => absint($context['new_product_id']),
            'quantity' => absint($context['quantity']),
            'switch_type' => sanitize_key((string) $context['switch_type']),
            'price_decimals' => max(0, min(8, absint($context['price_decimals'] ?? wc_get_price_decimals()))),
            'currency' => strtoupper(sanitize_text_field((string) $context['currency'])),
            'billing_gateway' => sanitize_key((string) $context['billing_gateway']),
            'payment_method' => sanitize_key((string) $context['payment_method']),
            'requires_gateway_approval' => (bool) $context['requires_gateway_approval'],
            'old_plan' => $context['old_plan'],
            'new_plan' => $context['new_plan'],
            'proration' => $context['proration'],
        ];
        $state_error = self::validateSubscriptionAgainstContract($subscription, $state_contract);
        if (is_wp_error($state_error)) {
            return $state_error;
        }

        /**
         * Approve a plan switch that has no paid proration order.
         *
         * Remote-billed gateways should return WP_Error until the requested
         * mode is safe for their provider. Core propagates the message to the
         * REST response and performs no local mutation on failure.
         *
         * @param true|\WP_Error $result       Current preparation result.
         * @param \WP_Post       $subscription Source subscription.
         * @param array          $context      Server-owned switch context.
         */
        $result = apply_filters(
            'arraysubs_plan_switch_pre_mutation',
            empty($context['requires_gateway_approval']),
            $subscription,
            $context
        );

        if (is_wp_error($result)) {
            return $result;
        }

        if ($result !== true) {
            return new \WP_Error(
                'plan_switch_gateway_not_ready',
                __('The billing gateway has not approved this plan switch.', 'arraysubs')
            );
        }

        return true;
    }

    /**
     * Build the server-owned context for a switch without a payment order.
     *
     * @param \WP_Post $subscription Source subscription.
     * @param array    $proration    Server-calculated proration.
     * @param int      $quantity     Target quantity.
     * @param string   $mode         deferred or immediate_no_payment.
     * @return array|\WP_Error
     */
    public static function buildSubscriptionSwitchContext(
        \WP_Post $subscription,
        array $proration,
        int $quantity,
        string $mode
    ) {
        $subscription_id = $subscription->ID;
        $target_product_id = absint($proration['new_product_id'] ?? 0);
        $eligibility = ProrationCalculator::validateSwitchTarget($subscription_id, $target_product_id);
        if (is_wp_error($eligibility)) {
            return $eligibility;
        }

        if (
            $quantity <= 0
            || absint($proration['quantity'] ?? 0) !== absint($quantity)
            || !in_array($mode, ['deferred', 'immediate_no_payment'], true)
        ) {
            return new \WP_Error(
                'invalid_plan_switch_context',
                __('The plan-switch context could not be created.', 'arraysubs')
            );
        }

        $price_decimals = max(0, min(8, (int) wc_get_price_decimals()));
        $new_plan = is_array($proration['new_plan'] ?? null) ? $proration['new_plan'] : [];
        $billing_gateway = sanitize_key((string) get_post_meta($subscription_id, '_payment_gateway', true));
        $payment_method = sanitize_key((string) get_post_meta($subscription_id, '_payment_method', true));
        $old_product_references = self::getSubscriptionProductReferences($subscription_id);
        $new_product_references = self::getTargetProductReferences($target_product_id);

        return [
            'version' => 1,
            'mode' => $mode,
            'subscription_id' => $subscription_id,
            'customer_id' => absint(get_post_meta($subscription_id, '_customer_id', true)),
            'old_product_id' => absint($eligibility['current_product_id']),
            'new_product_id' => $target_product_id,
            'quantity' => $quantity,
            'switch_type' => sanitize_key((string) ($proration['switch_type'] ?? '')),
            'proration_type' => sanitize_key((string) ($proration['proration_type'] ?? '')),
            'currency' => strtoupper(sanitize_text_field((string) ($proration['currency'] ?? ''))),
            'billing_gateway' => $billing_gateway,
            'payment_method' => $payment_method ?: $billing_gateway,
            'requires_gateway_approval' => self::hasRemoteBillingAgreement($subscription_id),
            'price_decimals' => $price_decimals,
            'old_plan' => [
                'status' => sanitize_key($subscription->post_status),
                'product_id' => $old_product_references['product_id'],
                'variation_id' => $old_product_references['variation_id'],
                'price' => self::normalizeContractAmount(
                    get_post_meta($subscription_id, '_recurring_amount', true),
                    $price_decimals
                ),
                'quantity' => max(1, absint(get_post_meta($subscription_id, '_quantity', true))),
                'billing_period' => sanitize_key((string) get_post_meta($subscription_id, '_billing_period', true)),
                'billing_interval' => max(1, absint(get_post_meta($subscription_id, '_billing_interval', true))),
                'currency' => strtoupper(sanitize_text_field((string) get_post_meta($subscription_id, '_currency', true))),
                'next_payment_date' => sanitize_text_field((string) get_post_meta($subscription_id, '_next_payment_date', true)),
            ],
            'new_plan' => [
                'product_id' => $new_product_references['product_id'],
                'variation_id' => $new_product_references['variation_id'],
                'price' => self::normalizeContractAmount($new_plan['price'] ?? 0, $price_decimals),
                'gross_price' => self::normalizeContractAmount(
                    $new_plan['gross_price'] ?? 0,
                    $price_decimals
                ),
                'billing_period' => sanitize_key((string) ($new_plan['billing_period'] ?? '')),
                'billing_interval' => max(1, absint($new_plan['billing_interval'] ?? 0)),
                'next_payment_date' => sanitize_text_field((string) ($proration['new_next_payment_date'] ?? '')),
            ],
            'proration' => [
                'value_basis' => sanitize_key((string) ($proration['value_basis'] ?? '')),
                'credit_amount' => self::normalizeContractAmount($proration['credit_amount'] ?? 0, $price_decimals),
                'charge_amount' => self::normalizeContractAmount($proration['charge_amount'] ?? 0, $price_decimals),
                'net_amount' => self::normalizeContractAmount($proration['net_amount'] ?? 0, $price_decimals),
                'switch_fee' => self::normalizeContractAmount($proration['switch_fee'] ?? 0, $price_decimals),
                'refund_amount' => self::normalizeContractAmount($proration['refund_amount'] ?? 0, $price_decimals),
            ],
        ];
    }


    /**
     * Validate the signed shape of a zero-payable downgrade settlement.
     *
     * This predicate never infers authorization from the WooCommerce total
     * alone. Every zero-settlement invariant is covered by the order-contract
     * HMAC before the finalizer may bypass ordinary payment evidence.
     *
     * @param \WC_Order $order    Authenticated plan-switch order.
     * @param array     $contract Authenticated plan-switch contract.
     * @return bool
     */
    private static function isCreditOnlySettlementContract(
        \WC_Order $order,
        array $contract
    ): bool {
        return self::SETTLEMENT_MODE_CREDIT_ONLY === ($contract['settlement_mode'] ?? '')
            && empty($contract['requires_gateway_approval'])
            && ProrationCalculator::PRORATE_IMMEDIATELY === ($contract['proration_type'] ?? '')
            && (float) ($contract['proration']['credit_amount'] ?? 0) > 0
            && (float) ($contract['proration']['net_amount'] ?? -1) === 0.0
            && (float) ($contract['proration']['switch_fee'] ?? -1) === 0.0
            && (float) ($contract['proration_amount'] ?? -1) === 0.0
            && (float) ($contract['switch_fee_amount'] ?? -1) === 0.0
            && (float) ($contract['order_total'] ?? -1) === 0.0
            && (float) $order->get_total() === 0.0
            && '' === sanitize_key((string) $order->get_payment_method())
            && '' === trim((string) $order->get_transaction_id())
            && !($order->get_date_paid('edit') instanceof \WC_DateTime);
    }


    /**
     * Validate the still-unprocessed source subscription against the contract.
     *
     * @param mixed $subscription Subscription object.
     * @param array $contract     Authenticated order contract.
     * @return true|\WP_Error
     */
    private static function validateSubscriptionAgainstContract($subscription, array $contract)
    {
        if (!$subscription instanceof \WP_Post || $subscription->ID !== absint($contract['subscription_id'])) {
            return new \WP_Error(
                'plan_switch_subscription_missing',
                __('The source subscription could not be verified.', 'arraysubs')
            );
        }

        $subscription_id = $subscription->ID;
        $old_plan = $contract['old_plan'];
        $current_references = self::getSubscriptionProductReferences($subscription_id);
        $current_product_id = $current_references['variation_id'] ?: $current_references['product_id'];
        $price_decimals = absint($contract['price_decimals']);
        $current_currency = strtoupper(sanitize_text_field((string) get_post_meta($subscription_id, '_currency', true)));
        $current_billing_gateway = sanitize_key((string) get_post_meta($subscription_id, '_payment_gateway', true));
        $current_payment_method = sanitize_key((string) get_post_meta($subscription_id, '_payment_method', true));
        $current_payment_method = $current_payment_method ?: $current_billing_gateway;
        $target_product = wc_get_product(absint($contract['new_product_id']));
        $target_references = self::getTargetProductReferences(absint($contract['new_product_id']));
        $eligibility = ProrationCalculator::validateSwitchTarget(
            $subscription_id,
            absint($contract['new_product_id'])
        );

        if ($current_currency === '') {
            $current_currency = strtoupper((string) get_woocommerce_currency());
        }

        if (
            !$target_product instanceof \WC_Product
            || $target_product->get_status() !== 'publish'
            || !function_exists('arraysubs_is_subscription_product')
            || !arraysubs_is_subscription_product($target_product)
            || !$target_product->is_in_stock()
            || is_wp_error($eligibility)
            || ($eligibility['switch_type'] ?? '') !== ($contract['switch_type'] ?? '')
            || absint(get_post_meta($subscription_id, '_customer_id', true)) !== absint($contract['customer_id'])
            || $current_product_id !== absint($contract['old_product_id'])
            || $current_references['product_id'] !== absint($old_plan['product_id'] ?? 0)
            || $current_references['variation_id'] !== absint($old_plan['variation_id'] ?? 0)
            || $target_references['product_id'] !== absint($contract['new_plan']['product_id'] ?? 0)
            || $target_references['variation_id'] !== absint($contract['new_plan']['variation_id'] ?? 0)
            || sanitize_key($subscription->post_status) !== (string) ($old_plan['status'] ?? '')
            || !in_array($subscription->post_status, ['arraysubs-active', 'arraysubs-trial'], true)
            || self::normalizeContractAmount(get_post_meta($subscription_id, '_recurring_amount', true), $price_decimals) !== (string) ($old_plan['price'] ?? '')
            || max(1, absint(get_post_meta($subscription_id, '_quantity', true))) !== absint($old_plan['quantity'] ?? 0)
            || sanitize_key((string) get_post_meta($subscription_id, '_billing_period', true)) !== (string) ($old_plan['billing_period'] ?? '')
            || max(1, absint(get_post_meta($subscription_id, '_billing_interval', true))) !== absint($old_plan['billing_interval'] ?? 0)
            || $current_currency !== (string) (($old_plan['currency'] ?? '') ?: $contract['currency'])
            || $current_billing_gateway !== sanitize_key((string) ($contract['billing_gateway'] ?? ''))
            || $current_payment_method !== sanitize_key((string) ($contract['payment_method'] ?? ''))
            || (bool) ($contract['requires_gateway_approval'] ?? false) !== self::hasRemoteBillingAgreement($subscription_id)
            || sanitize_text_field((string) get_post_meta($subscription_id, '_next_payment_date', true)) !== (string) ($old_plan['next_payment_date'] ?? '')
            || self::hasPendingCancellationState($subscription_id)
            || ($target_product->is_sold_individually() && absint($contract['quantity']) !== 1)
            || (
                (int) $target_product->get_max_purchase_quantity() >= 0
                && absint($contract['quantity']) > (int) $target_product->get_max_purchase_quantity()
            )
        ) {
            return new \WP_Error(
                'stale_plan_switch_order',
                __('The subscription changed after this plan-switch order was created. Create a new switch order.', 'arraysubs')
            );
        }

        return true;
    }


    /**
     * Update a subscription while its canonical mutation lock is held.
     *
     * @param int   $subscription_id Subscription ID.
     * @param int   $new_product_id  New product ID.
     * @param array $proration       Proration details.
     * @param int   $quantity        Quantity.
     * @return bool|\WP_Error
     */
    private static function updateSubscriptionProductLocked(
        int $subscription_id,
        int $new_product_id,
        array $proration,
        int $quantity
    )
    {
        $new_product = wc_get_product($new_product_id);
        if (!$new_product) {
            return new \WP_Error('invalid_product', __('New product not found', 'arraysubs'));
        }

        // Store old product info for action hook
        $old_product_id = get_post_meta($subscription_id, '_variation_id', true)
            ?: get_post_meta($subscription_id, '_product_id', true);

        // A no-order credit mutation has no stable external operation identity.
        // Refuse it before any subscription fields change; paid switches use
        // the authenticated, immutable order contract instead.
        if ((float) ($proration['refund_amount'] ?? 0) > 0) {
            return new \WP_Error(
                'downgrade_credit_requires_order',
                __('This downgrade credit requires a paid plan-switch order.', 'arraysubs')
            );
        }

        // Determine if variation or simple product
        $is_variation = $new_product->is_type('variation');
        $parent_product_id = $is_variation ? $new_product->get_parent_id() : $new_product_id;

        // Update product reference
        update_post_meta($subscription_id, '_product_id', $parent_product_id);

        if ($is_variation) {
            update_post_meta($subscription_id, '_variation_id', $new_product_id);
        } else {
            delete_post_meta($subscription_id, '_variation_id');
        }

        // Update recurring amount as PER-UNIT price. Renewal-order code in
        // RecurringBilling\Services\OrderCreation::createRenewalOrder()
        // multiplies by `_quantity` when building the order, so storing
        // `price * quantity` here would produce a quantity² charge on renewal.
        $new_price = isset($proration['new_plan']['price'])
            ? max(0.0, (float) $proration['new_plan']['price'])
            : ProrationCalculator::resolveProductPrice($new_product);
        update_post_meta($subscription_id, '_recurring_amount', $new_price);

        // Update quantity
        update_post_meta($subscription_id, '_quantity', $quantity);

        // Update billing period/interval if changed
        if (isset($proration['new_plan'])) {
            update_post_meta($subscription_id, '_billing_period', $proration['new_plan']['billing_period']);
            update_post_meta($subscription_id, '_billing_interval', $proration['new_plan']['billing_interval']);
        }

        // Update next payment date if provided
        if (!empty($proration['new_next_payment_date'])) {
            update_post_meta($subscription_id, '_next_payment_date', $proration['new_next_payment_date']);

            // Reschedule renewal if RenewalScheduler is available
            if (class_exists(RenewalScheduler::class)) {
                $next_payment_timestamp = strtotime($proration['new_next_payment_date']);
                if ($next_payment_timestamp) {
                    RenewalScheduler::unschedule($subscription_id);
                    RenewalScheduler::schedule($subscription_id, $next_payment_timestamp);
                }
            }
        }

        // Update subscription title
        $new_title = sprintf(
            /* translators: 1: product name, 2: subscription ID */
            __('%1$s - Subscription #%2$d', 'arraysubs'),
            arraysubs_get_subscription_product_name($new_product),
            $subscription_id
        );

        wp_update_post([
            'ID' => $subscription_id,
            'post_title' => $new_title,
        ]);

        // Clear cancellation/pause data if any (effectively reactivating if pending cancellation)
        delete_post_meta($subscription_id, '_cancellation_reason');
        delete_post_meta($subscription_id, '_cancellation_reason_details');
        delete_post_meta($subscription_id, '_schedule_end');
        delete_post_meta($subscription_id, '_end_date');
        delete_post_meta($subscription_id, '_retention_offer_accepted'); // Clear retention state if switching plan

        // Unschedule any pending cancellations, expirations, or resume actions
        if (class_exists(ActionScheduler::class)) {
            ActionScheduler::unscheduleAll(ActionScheduler::HOOK_CANCEL_SUBSCRIPTION, [$subscription_id], ActionScheduler::GROUP_STATUS);
            ActionScheduler::unscheduleAll(ActionScheduler::HOOK_EXPIRE_SUBSCRIPTION, [$subscription_id], ActionScheduler::GROUP_STATUS);
            ActionScheduler::unscheduleAll(ActionScheduler::HOOK_RESUME_SUBSCRIPTION, [$subscription_id], ActionScheduler::GROUP_STATUS);
        }

        // Fire update action
        do_action('arraysubs_plan_switch_completed', $subscription_id, absint($old_product_id), $new_product_id, $proration['switch_type']);

        return true;
    }

}
