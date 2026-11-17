<?php

/**
 * Manual Subscription Controller
 *
 * @package ArraySubs\Features\SubscriptionAdmin\REST
 */

namespace ArraySubs\Features\SubscriptionAdmin\REST;

defined('ABSPATH') || exit;

use ArraySubs\Supports\BaseRestController;
use ArraySubs\Features\AutomaticPayments\Services\PendingRenewalActionCancellation;
use ArraySubs\Features\AutomaticPayments\Services\RemoteBillingDateCoordinator;
use ArraySubs\Features\PlanSwitching\Services\AutoDowngradeHandler;
use ArraySubs\Features\RecurringBilling\Services\TrialChargeNotice;
use ArraySubs\Features\RecurringBilling\Services\TrialConverter;
use ArraySubs\Features\Subscriptions\Services\PendingRenewalOrderCancellation;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Manual subscription management REST API
 */
class ManualController extends BaseRestController
{
    public static $loadable = true;

    protected $namespace = 'arraysubs/v1';
    protected $rest_base = 'subscriptions/manual';

    public function __construct()
    {
        parent::__construct();
    }

    public function registerRoutes(): void
    {
        // Record manual payment
        register_rest_route($this->namespace, '/' . $this->rest_base . '/payment', [
            'methods' => 'POST',
            'callback' => [$this, 'recordPayment'],
            'permission_callback' => [$this, 'checkAdminPermission'],
            'args' => [
                'subscription_id' => [
                    'required' => true,
                    'type' => 'integer',
                ],
                'amount' => [
                    'required' => true,
                    'type' => 'number',
                ],
                'payment_method' => [
                    'required' => false,
                    'type' => 'string',
                ],
                'transaction_id' => [
                    'required' => false,
                    'type' => 'string',
                ],
                'note' => [
                    'required' => false,
                    'type' => 'string',
                ],
            ],
        ]);

        // Skip next payment
        register_rest_route($this->namespace, '/' . $this->rest_base . '/skip-payment', [
            'methods' => 'POST',
            'callback' => [$this, 'skipPayment'],
            'permission_callback' => [$this, 'checkAdminPermission'],
            'args' => [
                'subscription_id' => [
                    'required' => true,
                    'type' => 'integer',
                ],
            ],
        ]);

        // Change product
        register_rest_route($this->namespace, '/' . $this->rest_base . '/change-product', [
            'methods' => 'POST',
            'callback' => [$this, 'changeProduct'],
            'permission_callback' => [$this, 'checkAdminPermission'],
            'args' => [
                'subscription_id' => [
                    'required' => true,
                    'type' => 'integer',
                ],
                'new_product_id' => [
                    'required' => true,
                    'type' => 'integer',
                ],
                'prorate' => [
                    'required' => false,
                    'type' => 'boolean',
                    'default' => false,
                ],
            ],
        ]);

        // Update dates
        register_rest_route($this->namespace, '/' . $this->rest_base . '/update-dates', [
            'methods' => 'POST',
            'callback' => [$this, 'updateDates'],
            'permission_callback' => [$this, 'checkAdminPermission'],
            'args' => [
                'subscription_id' => [
                    'required' => true,
                    'type' => 'integer',
                ],
                'end_date' => [
                    'required' => false,
                    'type' => 'string',
                ],
            ],
        ]);

        // Add admin note
        register_rest_route($this->namespace, '/' . $this->rest_base . '/add-note', [
            'methods' => 'POST',
            'callback' => [$this, 'addNote'],
            'permission_callback' => [$this, 'checkAdminPermission'],
            'args' => [
                'subscription_id' => [
                    'required' => true,
                    'type' => 'integer',
                ],
                'note' => [
                    'required' => true,
                    'type' => 'string',
                ],
            ],
        ]);

        // Get subscription notes
        register_rest_route($this->namespace, '/' . $this->rest_base . '/(?P<id>\d+)/notes', [
            'methods' => 'GET',
            'callback' => [$this, 'getNotes'],
            'permission_callback' => [$this, 'checkAdminPermission'],
        ]);
    }

    /**
     * Check admin permission
     *
     * @return bool
     */
    public function checkAdminPermission(): bool
    {
        return current_user_can('manage_woocommerce') || current_user_can('manage_options');
    }

    /**
     * Record manual payment
     *
     * The payment pays the subscription's current renewal. The open renewal
     * invoice it replaces is cancelled first, so the customer cannot pay it
     * again and the next charge cannot collect it. When that invoice cannot
     * be retired safely (a payment for it is in flight, more than one invoice
     * is open, one is open but not linked, or its ownership does not match),
     * nothing is recorded and the response is a 409.
     *
     * Store credit applied to that invoice is restored (Pro), unless the
     * amount is no more than the invoice's total after the credit: the
     * customer then paid the balance and the credit stays used. The response
     * reports either amount as credit_restored or credit_kept.
     *
     * @param WP_REST_Request $request REST request.
     * @return WP_REST_Response
     */
    public function recordPayment(WP_REST_Request $request): WP_REST_Response
    {
        $subscription_id = (int) $request->get_param('subscription_id');
        $amount = (float) $request->get_param('amount');
        $payment_method = sanitize_text_field($request->get_param('payment_method') ?: 'manual');
        $transaction_id = sanitize_text_field($request->get_param('transaction_id') ?: '');
        $note = sanitize_textarea_field($request->get_param('note') ?: '');

        $subscription = arraysubs_get_subscription($subscription_id);
        if (!$subscription instanceof \WP_Post) {
            return arraysubs_rest_response(
                null,
                404,
                __('Subscription not found', 'arraysubs')
            );
        }

        if (!arraysubs_acquire_subscription_mutation_lock($subscription_id)) {
            return $this->refusalResponse($this->busyError(), 'record');
        }

        try {
            return $this->recordPaymentLocked($subscription_id, $amount, $payment_method, $transaction_id, $note);
        } finally {
            arraysubs_release_subscription_mutation_lock($subscription_id);
        }
    }

    /**
     * Record a manual payment while the shared subscription lock is held.
     *
     * @param int    $subscription_id Subscription ID.
     * @param float  $amount          Amount received.
     * @param string $payment_method  Payment method label.
     * @param string $transaction_id  Transaction ID, or ''.
     * @param string $note            Admin note, or ''.
     * @return WP_REST_Response
     */
    private function recordPaymentLocked(
        int $subscription_id,
        float $amount,
        string $payment_method,
        string $transaction_id,
        string $note
    ): WP_REST_Response {
        clean_post_cache($subscription_id);
        wp_cache_delete($subscription_id, 'post_meta');

        $subscription = arraysubs_get_subscription($subscription_id);
        if (!$subscription instanceof \WP_Post) {
            return arraysubs_rest_response(
                null,
                404,
                __('Subscription not found', 'arraysubs')
            );
        }
        $status = (string) $subscription->post_status;

        $refusal = $this->manualPaymentRefusal($subscription_id, $status);
        if ($refusal instanceof \WP_Error) {
            return $this->refusalResponse($refusal, 'record');
        }

        // A trial that would change to its downgrade plan takes the plan it
        // is trying once that plan is paid for. Read before the payment
        // decides the trial's end.
        $replaces_downgrade = 'arraysubs-trial' === $status && arraysubs_trial_ends_with_downgrade($subscription_id);
        $downgrade_target_name = $replaces_downgrade
            ? arraysubs_get_trial_downgrade_product_name($subscription_id)
            : '';

        // Nothing has been written yet. A refusal here leaves the subscription
        // and its invoice exactly as they were.
        $superseded_order_id = $this->retireSupersededInvoice(
            $subscription_id,
            PendingRenewalOrderCancellation::PURPOSE_MANUAL_PAYMENT,
            $amount
        );
        if (is_wp_error($superseded_order_id)) {
            return $this->refusalResponse($superseded_order_id, 'record');
        }
        $credit = $this->retiredInvoiceCredit($superseded_order_id);
        $credit_note = $this->retiredInvoiceCreditNote($superseded_order_id, $credit);

        // Create a manual payment order
        $order = wc_create_order([
            'customer_id' => (int) get_post_meta($subscription_id, '_customer_id', true),
            'status' => 'completed',
        ]);

        if (is_wp_error($order)) {
            if ($superseded_order_id > 0) {
                // The hourly overdue sweep invoices the renewal again.
                $failure_note = sprintf(
                    /* translators: %d: renewal order ID */
                    __('Renewal invoice #%d was cancelled, but the manual payment could not be recorded. A new invoice will be issued for this renewal.', 'arraysubs'),
                    $superseded_order_id
                );
                $this->addSubscriptionNote(
                    $subscription_id,
                    '' !== $credit_note ? $failure_note . ' ' . $credit_note : $failure_note
                );
            }

            return arraysubs_rest_response(
                [
                    'error_code' => $order->get_error_code(),
                    'superseded_order_id' => $superseded_order_id > 0 ? $superseded_order_id : null,
                    'credit_restored' => $credit['restored'],
                    'credit_kept' => $credit['kept'],
                ],
                500,
                $order->get_error_message()
            );
        }

        // Add order item
        $product_id = (int) get_post_meta($subscription_id, '_product_id', true);
        $product = wc_get_product($product_id);

        if ($product) {
            $order->add_product($product, 1, [
                'total' => $amount,
            ]);
        }

        // Set order meta
        $order->set_payment_method($payment_method);
        $order->update_meta_data('_subscription_id', $subscription_id);
        $order->update_meta_data('_is_manual_payment', 'yes');
        if ($superseded_order_id > 0) {
            $order->update_meta_data('_arraysubs_supersedes_renewal_order_id', $superseded_order_id);
        }
        if ($transaction_id) {
            $order->set_transaction_id($transaction_id);
        }

        $order->calculate_totals();
        $order->save();

        if ($superseded_order_id > 0) {
            $this->linkSupersededInvoice($superseded_order_id, $order->get_id());
        }

        // Update subscription
        $billing_interval = (int) get_post_meta($subscription_id, '_billing_interval', true);
        $billing_period = get_post_meta($subscription_id, '_billing_period', true);

        // For lifetime subscriptions, no next payment date
        if ($billing_period === 'lifetime') {
            $next_payment_date = '';
        } else {
            $next_payment_date = arraysubs_calculate_next_payment_date(
                current_time('mysql', true),
                $billing_interval,
                $billing_period
            );
        }

        update_post_meta($subscription_id, '_last_payment_date', current_time('mysql', true));

        // The payment has already happened outside the gateway. It is refused
        // only before anything is written, when the subscription cannot take
        // it or the invoice it replaces cannot be retired safely; past that
        // point it is always recorded. Advancing the billing date is a
        // separate question: when the provider owns the clock it has to
        // agree, or it will charge again on its own date. If it will not
        // move, the provider's date stands and the divergence is stated on
        // the subscription rather than hidden.
        $date_propagated = '' === $next_payment_date
            ? true
            : RemoteBillingDateCoordinator::propagate(
                $subscription_id,
                $next_payment_date,
                ['reason' => 'manual_payment_recorded', 'source' => 'admin']
            );

        if (is_wp_error($date_propagated)) {
            $next_payment_date = (string) get_post_meta($subscription_id, '_next_payment_date', true);

            $this->addSubscriptionNote(
                $subscription_id,
                sprintf(
                    /* translators: %s: reason the payment provider gave */
                    __('A manual payment was recorded but the next payment date was left unchanged because the payment provider controls it: %s', 'arraysubs'),
                    $date_propagated->get_error_message()
                )
            );
        } else {
            // The local write and its Action Scheduler legs always move
            // together — a bare date write orphans the renewal and invoice
            // actions and degrades the subscription to hourly-sweep recovery.
            RemoteBillingDateCoordinator::commitLocal($subscription_id, $next_payment_date);
        }

        // The renewal is settled: its dunning state goes, as when a renewal
        // invoice is paid (OrderIntegration::processRenewalPayment()). Queued
        // retries moved with the date above.
        delete_post_meta($subscription_id, '_on_hold_date');
        arraysubs_reset_payment_retry_attempts($subscription_id);

        // A payment recorded for a trial that never had a paid cycle pays
        // its trial-end renewal: the trial converts, once. Read before the
        // cycle pointer below advances.
        $converts_trial = in_array($status, ['arraysubs-trial', 'arraysubs-on-hold'], true)
            && TrialConverter::paidRenewalConvertsTrial($subscription_id, $order->get_id());
        $downgrade_cancelled = $converts_trial && $replaces_downgrade;

        if ($converts_trial) {
            if ($downgrade_cancelled) {
                // Paying for the trialled plan is the choice to keep it.
                $this->addSubscriptionNote(
                    $subscription_id,
                    sprintf(
                        /* translators: 1: plan the trial was going to change to, 2: plan being trialled */
                        __('The planned change to %1$s was cancelled because a payment for %2$s was recorded.', 'arraysubs'),
                        $downgrade_target_name ?: __('Unknown', 'arraysubs'),
                        arraysubs_get_subscription_product_name_by_subscription($subscription_id) ?: __('Unknown', 'arraysubs')
                    )
                );
                delete_post_meta($subscription_id, TrialChargeNotice::PROMISE_META);
            }

            // The paid-flip marker keeps the Reactivated and New
            // Subscription emails out of what is a trial conversion.
            update_post_meta($subscription_id, '_arraysubs_renewal_activation_in_progress', $order->get_id());
            update_post_meta($subscription_id, '_arraysubs_status_change_context', 'manual_payment');

            try {
                wp_update_post([
                    'ID' => $subscription_id,
                    'post_status' => 'arraysubs-active',
                ]);
            } finally {
                delete_post_meta($subscription_id, '_arraysubs_renewal_activation_in_progress');
                delete_post_meta($subscription_id, '_arraysubs_status_change_context');
            }
        } elseif ($status === 'arraysubs-on-hold') {
            // Activate subscription if on-hold
            wp_update_post([
                'ID' => $subscription_id,
                'post_status' => 'arraysubs-active',
            ]);

            do_action('arraysubs_subscription_reactivated', $subscription_id);
        }

        // Add order ID to subscription (stored as JSON)
        $order_ids_json = get_post_meta($subscription_id, '_order_ids', true);
        $order_ids = !empty($order_ids_json) ? json_decode($order_ids_json, true) : [];
        if (!is_array($order_ids)) {
            $order_ids = [];
        }
        if (!in_array($order->get_id(), $order_ids, true)) {
            $order_ids[] = $order->get_id();
            update_post_meta($subscription_id, '_order_ids', \wp_json_encode($order_ids));
        }

        // Add note
        $full_note = sprintf(
            /* translators: 1: payment amount, 2: payment method */
            __('Manual payment recorded. Amount: %1$s. Payment method: %2$s.', 'arraysubs'),
            wc_price($amount),
            esc_html($payment_method)
        );
        if ($transaction_id) {
            $full_note .= ' ' . sprintf(
                /* translators: %s: transaction ID */
                __('Transaction ID: %s', 'arraysubs'),
                esc_html($transaction_id)
            );
        }
        if ($superseded_order_id > 0) {
            $full_note .= ' ' . sprintf(
                /* translators: %d: renewal order ID */
                __('Renewal invoice #%d was cancelled because this payment replaces it.', 'arraysubs'),
                $superseded_order_id
            );
        }
        if ('' !== $credit_note) {
            $full_note .= ' ' . $credit_note;
        }
        if ($note) {
            $full_note .= ' ' . $note;
        }
        $this->addSubscriptionNote($subscription_id, $full_note);

        update_post_meta($subscription_id, '_current_cycle_order_id', max(
            (int) get_post_meta($subscription_id, '_current_cycle_order_id', true),
            $order->get_id()
        ));

        if ($converts_trial) {
            TrialConverter::announcePaidConversion($subscription_id, $order->get_id(), 'manual_payment');
        }

        /**
         * Fires after an administrator recorded a manual payment.
         *
         * @param int   $subscription_id     Subscription ID.
         * @param int   $order_id            Manual payment order ID.
         * @param float $amount              Amount recorded.
         * @param int   $superseded_order_id Renewal invoice it replaced and cancelled, or 0.
         */
        do_action('arraysubs_manual_payment_recorded', $subscription_id, $order->get_id(), $amount, $superseded_order_id);

        return arraysubs_rest_response(
            [
                'subscription_id' => $subscription_id,
                'order_id' => $order->get_id(),
                'next_payment_date' => $next_payment_date,
                'next_payment_date_moved' => !is_wp_error($date_propagated),
                'superseded_order_id' => $superseded_order_id > 0 ? $superseded_order_id : null,
                'downgrade_cancelled' => $downgrade_cancelled,
                'credit_restored' => $credit['restored'],
                'credit_kept' => $credit['kept'],
            ],
            200,
            __('Payment recorded successfully', 'arraysubs')
        );
    }

    /**
     * Why the subscription cannot take a manual payment, or skip one, now.
     *
     * @param int    $subscription_id Subscription ID.
     * @param string $status          Status read under the lock.
     * @param string $operation       'record' or 'skip'.
     * @return \WP_Error|null
     */
    private function manualPaymentRefusal(int $subscription_id, string $status, string $operation = 'record'): ?\WP_Error
    {
        $skip = 'skip' === $operation;

        // The statuses a paid renewal may advance (OrderIntegration::processRenewalPayment()).
        if (!in_array($status, ['arraysubs-active', 'arraysubs-trial', 'arraysubs-on-hold'], true)) {
            return new \WP_Error(
                $skip ? 'skip_payment_lifecycle_blocked' : 'manual_payment_lifecycle_blocked',
                $skip
                    ? __('Only an active, trial or on-hold subscription can skip a payment.', 'arraysubs')
                    : __('Only an active, trial or on-hold subscription can take a manual payment.', 'arraysubs'),
                ['retryable' => false]
            );
        }

        // A trial-expiry downgrade that has started owns the trial's end:
        // activating the trial now, or moving its date, could leave it
        // half-way to its new plan.
        if (
            AutoDowngradeHandler::isTrialExpiryRetryPending($subscription_id)
            || (
                'arraysubs-trial' === $status
                && 0 === strpos(TrialConverter::trialEndOutcome($subscription_id), 'downgraded:')
            )
        ) {
            return new \WP_Error(
                $skip ? 'skip_payment_trial_downgrade_pending' : 'manual_payment_trial_downgrade_pending',
                $skip
                    ? __('This trial is already changing to its downgrade plan. Skip the payment after that change finishes.', 'arraysubs')
                    : __('This trial is already changing to its downgrade plan. Record the payment after that change finishes.', 'arraysubs'),
                ['retryable' => true]
            );
        }

        // A pending plan switch is applied by paying its renewal invoice,
        // which a manual payment replaces without applying it. A skip moves
        // the renewal date the switch is bound to, so no later invoice could
        // be created for it.
        if (null !== arraysubs_get_pending_switch($subscription_id)) {
            return new \WP_Error(
                $skip ? 'skip_payment_pending_switch' : 'manual_payment_pending_switch',
                $skip
                    ? __('A plan switch is waiting for this renewal, and skipping the renewal would leave the switch unable to apply. Cancel the scheduled switch first.', 'arraysubs')
                    : __('A plan switch is waiting for this renewal, and a manual payment cannot apply it. Cancel the scheduled switch, or have the renewal invoice paid.', 'arraysubs'),
                ['retryable' => false]
            );
        }

        return null;
    }

    /**
     * Retire the open renewal invoice that an administrator's payment or skip
     * replaces. Runs under the subscription mutation lock, before anything is
     * written. An open Stripe authentication link for it is closed first:
     * WooCommerce still completes a cancelled order when its payment arrives.
     * Closing it cannot be undone, so the invoice step's refusals are checked
     * read-only before it.
     *
     * @param int        $subscription_id Subscription ID.
     * @param string     $purpose         PendingRenewalOrderCancellation::PURPOSE_* value.
     * @param float|null $paid_amount     Amount a manual payment recorded, or null for a skip.
     * @return int|\WP_Error Cancelled invoice ID, or 0 when none was open.
     */
    private function retireSupersededInvoice(int $subscription_id, string $purpose, ?float $paid_amount = null)
    {
        $retirable = PendingRenewalOrderCancellation::check($subscription_id, $purpose);
        if (is_wp_error($retirable)) {
            return $retirable;
        }

        $action = PendingRenewalActionCancellation::prepare($subscription_id, $purpose);
        if (is_wp_error($action)) {
            return $action;
        }

        // Read by the store-credit listener when the invoice is retired.
        $marked = null !== $paid_amount
            && $retirable > 0
            && $this->markCreditKept($retirable, $paid_amount);

        $retired = PendingRenewalOrderCancellation::prepare($subscription_id, $purpose);
        if ($marked && (is_wp_error($retired) || $retired !== $retirable)) {
            $this->unmarkCreditKept($retirable);
        }

        return $retired;
    }

    /**
     * Mark the invoice so that the store credit applied to it stays used,
     * when the payment is no more than the invoice's total after that credit:
     * the customer paid the balance the invoice showed. Clear the mark
     * otherwise.
     *
     * @param int   $order_id    Renewal invoice ID.
     * @param float $paid_amount Amount the manual payment recorded.
     * @return bool Whether the invoice is marked.
     */
    private function markCreditKept(int $order_id, float $paid_amount): bool
    {
        $invoice = $this->freshOrder($order_id);
        if (!$invoice instanceof \WC_Order) {
            return false;
        }

        $decimals = wc_get_price_decimals();
        $keep = round($paid_amount, $decimals) <= round((float) $invoice->get_total(), $decimals);
        $marked = 'yes' === (string) $invoice->get_meta(PendingRenewalOrderCancellation::KEEP_CREDIT_META, true);

        if ($keep !== $marked) {
            if ($keep) {
                $invoice->update_meta_data(PendingRenewalOrderCancellation::KEEP_CREDIT_META, 'yes');
            } else {
                $invoice->delete_meta_data(PendingRenewalOrderCancellation::KEEP_CREDIT_META);
            }
            $invoice->save();
        }

        return $keep;
    }

    /**
     * Remove the keep-credit mark from an invoice that was not retired.
     *
     * @param int $order_id Renewal invoice ID.
     * @return void
     */
    private function unmarkCreditKept(int $order_id): void
    {
        $invoice = $this->freshOrder($order_id);
        if (
            $invoice instanceof \WC_Order
            && '' !== (string) $invoice->get_meta(PendingRenewalOrderCancellation::KEEP_CREDIT_META, true)
        ) {
            $invoice->delete_meta_data(PendingRenewalOrderCancellation::KEEP_CREDIT_META);
            $invoice->save();
        }
    }

    /**
     * Store credit that the retired invoice's listener restored or left used.
     *
     * @param int $order_id Retired renewal invoice ID, or 0.
     * @return array{restored: float, kept: float, currency: string}
     */
    private function retiredInvoiceCredit(int $order_id): array
    {
        $credit = ['restored' => 0.0, 'kept' => 0.0, 'currency' => ''];
        $invoice = $order_id > 0 ? $this->freshOrder($order_id) : null;
        if (!$invoice instanceof \WC_Order) {
            return $credit;
        }

        $decimals = wc_get_price_decimals();
        $credit['restored'] = round(max(0.0, (float) $invoice->get_meta(PendingRenewalOrderCancellation::CREDIT_RESTORED_META, true)), $decimals);
        $credit['kept'] = round(max(0.0, (float) $invoice->get_meta(PendingRenewalOrderCancellation::CREDIT_KEPT_META, true)), $decimals);
        $credit['currency'] = (string) $invoice->get_currency();

        return $credit;
    }

    /**
     * The subscription-note sentence for the retired invoice's store credit.
     *
     * @param int   $order_id Retired renewal invoice ID.
     * @param array $credit   retiredInvoiceCredit() result.
     * @return string Sentence, or '' when the invoice used no credit.
     */
    private function retiredInvoiceCreditNote(int $order_id, array $credit): string
    {
        if ($credit['restored'] > 0) {
            return sprintf(
                /* translators: 1: store credit amount, 2: renewal order ID */
                __('Store credit of %1$s applied to invoice #%2$d was restored to the customer.', 'arraysubs'),
                wc_price($credit['restored'], ['currency' => $credit['currency']]),
                $order_id
            );
        }

        if ($credit['kept'] > 0) {
            return sprintf(
                /* translators: 1: store credit amount, 2: renewal order ID */
                __('Store credit of %1$s applied to invoice #%2$d stays used, because the payment covers the invoice total after that credit.', 'arraysubs'),
                wc_price($credit['kept'], ['currency' => $credit['currency']]),
                $order_id
            );
        }

        return '';
    }

    /**
     * Load an order with its data and meta read from the store.
     *
     * @param int $order_id Order ID.
     * @return \WC_Order|null
     */
    private function freshOrder(int $order_id): ?\WC_Order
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
     * Link a retired invoice to the manual payment order that replaced it.
     *
     * @param int $superseded_order_id Cancelled renewal invoice ID.
     * @param int $manual_order_id     Manual payment order ID.
     * @return void
     */
    private function linkSupersededInvoice(int $superseded_order_id, int $manual_order_id): void
    {
        $invoice = wc_get_order($superseded_order_id);
        if (!$invoice instanceof \WC_Order) {
            return;
        }

        $invoice->update_meta_data('_arraysubs_superseded_by_order_id', $manual_order_id);
        $invoice->save();
        $invoice->add_order_note(sprintf(
            /* translators: %d: manual payment order ID */
            __('Replaced by manual payment order #%d.', 'arraysubs'),
            $manual_order_id
        ));
    }

    /**
     * The refusal for a subscription another request is updating.
     *
     * @return \WP_Error
     */
    private function busyError(): \WP_Error
    {
        return new \WP_Error(
            'subscription_busy',
            __('The subscription is being updated. Please try again.', 'arraysubs'),
            ['retryable' => true]
        );
    }

    /**
     * 409 for a manual payment or skip refused before anything was written.
     *
     * @param \WP_Error $error     Refusal; its data may carry order_id, retryable and reconciliation_required.
     * @param string    $operation 'record' or 'skip'.
     * @param array     $content   Extra response content.
     * @return WP_REST_Response
     */
    private function refusalResponse(\WP_Error $error, string $operation, array $content = []): WP_REST_Response
    {
        $data = $error->get_error_data();
        $data = is_array($data) ? $data : [];
        $order_id = absint($data['order_id'] ?? 0);

        $message = 'skip' === $operation
            ? sprintf(
                /* translators: %s: reason */
                __('The payment was not skipped. %s', 'arraysubs'),
                $error->get_error_message()
            )
            : sprintf(
                /* translators: %s: reason */
                __('The payment was not recorded. %s', 'arraysubs'),
                $error->get_error_message()
            );

        return arraysubs_rest_response(
            array_merge(
                [
                    'error_code' => $error->get_error_code(),
                    'order_id' => $order_id > 0 ? $order_id : null,
                    'retryable' => !empty($data['retryable']),
                    'reconciliation_required' => !empty($data['reconciliation_required']),
                ],
                $content
            ),
            409,
            $message
        );
    }

    /**
     * Skip next payment
     *
     * The open renewal invoice for the skipped cycle is cancelled first, with
     * the same refusals as a recorded manual payment. The skipped renewal is
     * settled like a paid one: its dunning state is cleared and an on-hold
     * subscription is reactivated.
     *
     * @param WP_REST_Request $request REST request.
     * @return WP_REST_Response
     */
    public function skipPayment(WP_REST_Request $request): WP_REST_Response
    {
        $subscription_id = (int) $request->get_param('subscription_id');

        $subscription = arraysubs_get_subscription($subscription_id);
        if (!$subscription) {
            return arraysubs_rest_response(
                null,
                404,
                __('Subscription not found', 'arraysubs')
            );
        }

        if (!arraysubs_acquire_subscription_mutation_lock($subscription_id)) {
            return $this->refusalResponse($this->busyError(), 'skip');
        }

        try {
            return $this->skipPaymentLocked($subscription_id);
        } finally {
            arraysubs_release_subscription_mutation_lock($subscription_id);
        }
    }

    /**
     * Skip the next payment while the shared subscription lock is held.
     *
     * @param int $subscription_id Subscription ID.
     * @return WP_REST_Response
     */
    private function skipPaymentLocked(int $subscription_id): WP_REST_Response
    {
        clean_post_cache($subscription_id);
        wp_cache_delete($subscription_id, 'post_meta');

        $subscription = arraysubs_get_subscription($subscription_id);
        if (!$subscription instanceof \WP_Post) {
            return arraysubs_rest_response(
                null,
                404,
                __('Subscription not found', 'arraysubs')
            );
        }
        $status = (string) $subscription->post_status;

        // Calculate new next payment date (skip one billing cycle)
        $current_next_date = get_post_meta($subscription_id, '_next_payment_date', true);
        $billing_interval = (int) get_post_meta($subscription_id, '_billing_interval', true);
        $billing_period = get_post_meta($subscription_id, '_billing_period', true);

        // Lifetime subscriptions cannot skip payments
        if ($billing_period === 'lifetime') {
            return arraysubs_rest_response(
                null,
                400,
                __('Lifetime subscriptions do not have recurring payments to skip', 'arraysubs')
            );
        }

        $refusal = $this->manualPaymentRefusal($subscription_id, $status, 'skip');
        if ($refusal instanceof \WP_Error) {
            return $this->refusalResponse($refusal, 'skip');
        }

        $new_next_date = arraysubs_calculate_next_payment_date(
            $current_next_date ?: current_time('mysql', true),
            $billing_interval,
            $billing_period
        );

        // When the payment provider owns the billing clock, skipping locally
        // does not stop it charging on the original date. A provider that will
        // never move it refuses the skip before the invoice is touched.
        $refusal_reason = RemoteBillingDateCoordinator::refusalReason($subscription_id);
        if (null !== $refusal_reason) {
            return $this->refusalResponse(
                new \WP_Error('remote_billing_date_unsupported', $refusal_reason),
                'skip'
            );
        }

        $superseded_order_id = $this->retireSupersededInvoice(
            $subscription_id,
            PendingRenewalOrderCancellation::PURPOSE_SKIPPED_PAYMENT
        );
        if (is_wp_error($superseded_order_id)) {
            return $this->refusalResponse($superseded_order_id, 'skip');
        }

        // Push the new date to the provider first and refuse the skip if it
        // will not take it.
        $propagated = RemoteBillingDateCoordinator::propagate(
            $subscription_id,
            $new_next_date,
            ['reason' => 'admin_skip_payment', 'source' => 'admin']
        );

        if (is_wp_error($propagated)) {
            if ($superseded_order_id > 0) {
                $this->addSubscriptionNote(
                    $subscription_id,
                    sprintf(
                        /* translators: 1: renewal order ID, 2: reason the payment provider gave */
                        __('Renewal invoice #%1$d was cancelled, but the payment was not skipped because the payment provider did not move the billing date: %2$s', 'arraysubs'),
                        $superseded_order_id,
                        $propagated->get_error_message()
                    )
                );
            }

            return $this->refusalResponse(
                $propagated,
                'skip',
                ['superseded_order_id' => $superseded_order_id > 0 ? $superseded_order_id : null]
            );
        }

        // The local write and its Action Scheduler legs always move together —
        // a bare date write orphans the renewal and invoice actions.
        RemoteBillingDateCoordinator::commitLocal($subscription_id, $new_next_date);

        // The skipped renewal is settled: its dunning state goes, as when a
        // manual payment is recorded. Queued retries moved with the date
        // above, and the next cycle's retry ladder starts at zero.
        delete_post_meta($subscription_id, '_on_hold_date');
        arraysubs_reset_payment_retry_attempts($subscription_id);

        // Nothing is left unpaid, so an on-hold subscription gets its access
        // back until the new date.
        $reactivated = 'arraysubs-on-hold' === $status;
        if ($reactivated) {
            wp_update_post([
                'ID' => $subscription_id,
                'post_status' => 'arraysubs-active',
            ]);

            do_action('arraysubs_subscription_reactivated', $subscription_id);
        }

        // Add note
        $skip_note = sprintf(
            /* translators: %s: new payment date */
            __('Next payment skipped. New payment date: %s', 'arraysubs'),
            arraysubs_format_date_local($new_next_date)
        );
        if ($superseded_order_id > 0) {
            $skip_note .= ' ' . sprintf(
                /* translators: %d: renewal order ID */
                __('Renewal invoice #%d was cancelled because its payment was skipped.', 'arraysubs'),
                $superseded_order_id
            );
        }
        if ($reactivated) {
            $skip_note .= ' ' . __('The on-hold subscription was reactivated.', 'arraysubs');
        }
        $this->addSubscriptionNote($subscription_id, $skip_note);

        do_action('arraysubs_payment_skipped', $subscription_id);

        return arraysubs_rest_response(
            [
                'next_payment_date' => $new_next_date,
                'superseded_order_id' => $superseded_order_id > 0 ? $superseded_order_id : null,
                'reactivated' => $reactivated,
            ],
            200,
            __('Payment skipped successfully', 'arraysubs')
        );
    }

    /**
     * Change product
     *
     * @param WP_REST_Request $request REST request.
     * @return WP_REST_Response
     */
    public function changeProduct(WP_REST_Request $request): WP_REST_Response
    {
        $subscription_id = (int) $request->get_param('subscription_id');
        $new_product_id = (int) $request->get_param('new_product_id');
        $prorate = (bool) $request->get_param('prorate');

        $subscription = arraysubs_get_subscription($subscription_id);
        if (!$subscription) {
            return arraysubs_rest_response(
                null,
                404,
                __('Subscription not found', 'arraysubs'),
                false
            );
        }

        // Preserve the existing validation order before attempting a lock.
        $new_product = wc_get_product($new_product_id);
        if (!$new_product) {
            return arraysubs_rest_response(
                null,
                404,
                __('New product not found', 'arraysubs'),
                false
            );
        }

        if (!arraysubs_get_product_subscription_data($new_product_id)) {
            return arraysubs_rest_response(
                null,
                400,
                __('New product is not a subscription product', 'arraysubs'),
                false
            );
        }

        if (
            !function_exists('arraysubs_acquire_subscription_mutation_lock')
            || !function_exists('arraysubs_release_subscription_mutation_lock')
            || !arraysubs_acquire_subscription_mutation_lock($subscription_id)
        ) {
            return arraysubs_rest_response(
                null,
                409,
                __('This subscription is already being updated. Please refresh and try again.', 'arraysubs'),
                false
            );
        }

        try {
            return $this->changeProductLocked($subscription_id, $new_product_id);
        } finally {
            arraysubs_release_subscription_mutation_lock($subscription_id);
        }
    }

    /**
     * Apply a manual product change while the shared subscription lock is held.
     *
     * @param int $subscription_id Subscription ID.
     * @param int $new_product_id  New product ID.
     * @return WP_REST_Response
     */
    private function changeProductLocked(int $subscription_id, int $new_product_id): WP_REST_Response
    {
        clean_post_cache($subscription_id);
        wp_cache_delete($subscription_id, 'post_meta');

        $subscription = arraysubs_get_subscription($subscription_id);
        if (!$subscription instanceof \WP_Post) {
            return arraysubs_rest_response(
                null,
                404,
                __('Subscription not found', 'arraysubs'),
                false
            );
        }

        // Read the target terms inside the same serialized mutation window.
        $new_product = wc_get_product($new_product_id);
        if (!$new_product) {
            return arraysubs_rest_response(
                null,
                404,
                __('New product not found', 'arraysubs'),
                false
            );
        }

        $new_product_name = arraysubs_get_subscription_product_name($new_product);
        $new_subscription_data = arraysubs_get_product_subscription_data($new_product_id);
        if (!$new_subscription_data) {
            return arraysubs_rest_response(
                null,
                400,
                __('New product is not a subscription product', 'arraysubs'),
                false
            );
        }

        // Read the comparison values only after lock acquisition.
        $old_product_id = (int) get_post_meta($subscription_id, '_product_id', true);
        $old_product_name = arraysubs_get_subscription_product_name_by_subscription($subscription_id)
            ?: __('Unknown', 'arraysubs');

        // Update subscription
        update_post_meta($subscription_id, '_product_id', $new_product_id);
        update_post_meta($subscription_id, '_recurring_amount', $new_subscription_data['price']);
        update_post_meta($subscription_id, '_billing_period', $new_subscription_data['period']);
        update_post_meta($subscription_id, '_billing_interval', $new_subscription_data['interval']);

        // Update post title
        wp_update_post([
            'ID' => $subscription_id,
            'post_title' => sprintf(
                /* translators: %s: product name */
                __('Subscription to %s', 'arraysubs'),
                $new_product_name
            ),
        ]);

        // Add note
        $this->addSubscriptionNote(
            $subscription_id,
            sprintf(
                /* translators: 1: old product name, 2: new product name, 3: new recurring amount */
                __('Product changed from "%1$s" to "%2$s". New recurring amount: %3$s', 'arraysubs'),
                $old_product_name,
                $new_product_name,
                wc_price($new_subscription_data['price'])
            )
        );

        do_action('arraysubs_product_changed', $subscription_id, $old_product_id, $new_product_id);

        return arraysubs_rest_response(
            ['subscription' => arraysubs_get_subscription($subscription_id)],
            200,
            __('Product changed successfully', 'arraysubs')
        );
    }

    /**
     * Update dates
     *
     * @param WP_REST_Request $request REST request.
     * @return WP_REST_Response
     */
    public function updateDates(WP_REST_Request $request): WP_REST_Response
    {
        $subscription_id = (int) $request->get_param('subscription_id');
        $end_date        = $request->get_param('end_date');

        $subscription = arraysubs_get_subscription($subscription_id);
        if (!$subscription) {
            return arraysubs_rest_response(
                null,
                404,
                __('Subscription not found', 'arraysubs'),
                false
            );
        }

        if ($request->has_param('next_payment_date')) {
            return arraysubs_rest_response(
                null,
                400,
                __('Manual next payment date changes are no longer supported. ArraySubs calculates this automatically from the billing schedule.', 'arraysubs'),
                false
            );
        }

        $changes = [];

        if ($end_date) {
            update_post_meta($subscription_id, '_end_date', sanitize_text_field($end_date));
            $changes[] = sprintf(
                /* translators: %s: end date */
                __('End date: %s', 'arraysubs'),
                arraysubs_format_date_local($end_date)
            );
        }

        if (!empty($changes)) {
            $this->addSubscriptionNote(
                $subscription_id,
                __('Subscription dates updated: ', 'arraysubs') . implode(', ', $changes)
            );
        }

        if (empty($changes)) {
            return arraysubs_rest_response(
                ['subscription' => arraysubs_get_subscription($subscription_id)],
                200,
                __('No date changes were applied', 'arraysubs')
            );
        }

        do_action('arraysubs_dates_updated', $subscription_id);

        return arraysubs_rest_response(
            ['subscription' => arraysubs_get_subscription($subscription_id)],
            200,
            __('Dates updated successfully', 'arraysubs')
        );
    }

    /**
     * Add admin note
     *
     * @param WP_REST_Request $request REST request.
     * @return WP_REST_Response
     */
    public function addNote(WP_REST_Request $request): WP_REST_Response
    {
        $subscription_id = (int) $request->get_param('subscription_id');
        $note_text       = trim(wp_strip_all_tags((string) $request->get_param('note')));

        $subscription = arraysubs_get_subscription($subscription_id);
        if (!$subscription) {
            return arraysubs_rest_response(
                null,
                404,
                __('Subscription not found', 'arraysubs'),
                false
            );
        }

        $note_id = $this->addSubscriptionNote($subscription_id, $note_text);

        return arraysubs_rest_response(
            ['note_id' => $note_id],
            200,
            __('Note added successfully', 'arraysubs')
        );
    }

    /**
     * Get subscription notes
     *
     * @param WP_REST_Request $request REST request.
     * @return WP_REST_Response
     */
    public function getNotes(WP_REST_Request $request): WP_REST_Response
    {
        $subscription_id = (int) $request->get_param('id');

        $subscription = arraysubs_get_subscription($subscription_id);
        if (!$subscription) {
            return arraysubs_rest_response(
                null,
                404,
                __('Subscription not found', 'arraysubs'),
                false
            );
        }

        $notes     = arraysubs_get_subscription_notes($subscription_id);
        $formatted = array_map('arraysubs_format_note', $notes);

        return arraysubs_rest_response(
            ['notes' => $formatted],
            200
        );
    }

    /**
     * Add a note to subscription using the canonical notes CPT
     *
     * @param int    $subscription_id Subscription ID.
     * @param string $note            Note text.
     * @return int Note ID or 0 on failure.
     */
    private function addSubscriptionNote(int $subscription_id, string $note): int
    {
        $current_user = isset($GLOBALS['current_user']) ? $GLOBALS['current_user'] : null;

        $note_id = arraysubs_add_subscription_note(
            $subscription_id,
            $note,
            'private',
            isset($current_user->ID) ? (int) $current_user->ID : 0,
            [],
            'subscription'
        );

        return is_int($note_id) ? $note_id : 0;
    }
}
