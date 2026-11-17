<?php

/**
 * Renewal Processor
 *
 * Main service for processing subscription renewals.
 *
 * @package ArraySubs\Features\RecurringBilling\Services
 * @since 1.0.0
 */

namespace ArraySubs\Features\RecurringBilling\Services;

defined('ABSPATH') || exit;

use ArraySubs\Features\RecurringBilling\Services\OrderCreation;
use ArraySubs\Features\RecurringBilling\Services\PaymentProcessor;
use ArraySubs\Features\RecurringBilling\Services\ExpirationChecker;
use ArraySubs\Features\RecurringBilling\Services\RenewalScheduler;
use ArraySubs\Supports\ActionScheduler;

/**
 * Renewal processor service
 */
class RenewalProcessor
{
	/**
	 * Order meta naming the provider attempt whose failure was last recorded,
	 * so a gateway reporting the same failure again is not counted twice.
	 */
	public const RECORDED_FAILURE_META = '_arraysubs_recorded_failure_attempt';

	/**
	 * Subscription meta: the `_last_payment_failure` time and payment method of
	 * the renewal attempt's own failed charge that stopped the retries, and the
	 * `_next_payment_date` it was recorded for.
	 */
	public const RETRY_STOP_META = '_payment_retry_stopped';

	/**
	 * Subscription meta: the renewal attempt put back after it found the
	 * subscription busy: its scheduled time ('at') and the `_on_hold_date` of
	 * the hold it was put back during ('on_hold_date', '' when the subscription
	 * was not on hold).
	 */
	public const BUSY_REQUEUE_META = '_renewal_attempt_requeued_busy';

	/**
	 * Status of the result that left the renewal unpaid without a failure in
	 * the last process() run ('pending', 'requires_action' or
	 * 'manual_required'), or '' when there was none. manualRetry() reports it.
	 *
	 * @var string
	 */
	private string $lastUnpaidResultStatus = '';

	/**
	 * Whether the last process() run recorded a payment failure.
	 *
	 * @var bool
	 */
	private bool $lastAttemptFailed = false;

	/**
	 * Why the last process() run, or manualRetry() before it, stopped before
	 * any payment was asked for ('busy', 'not_due', 'settling',
	 * 'not_chargeable', 'trial_downgrade', 'trial_notice' or 'stopped'), or ''
	 * when it did not.
	 *
	 * @var string
	 */
	private string $lastNoAttemptReason = '';

	/**
	 * Who asked for the manual attempt now running ('admin:ID', 'customer',
	 * 'recovery'), or '' for a scheduled run. Admin and customer retries are
	 * deliberate charges; a recovery retry is not.
	 *
	 * @var string
	 */
	private string $attemptInitiator = '';

	/**
	 * Create a renewal invoice (pending order) for a subscription
	 * This is called 6 hours before the subscription is due
	 *
	 * @param int $subscription_id Subscription ID
	 * @return bool True on success, false on failure
	 */
	public function createRenewalInvoice(int $subscription_id): bool
	{
		// Get subscription
		$subscription = arraysubs_get_subscription($subscription_id);

		if (!$subscription) {
			return false;
		}

		// Lifetime subscriptions never generate renewal invoices
		if (arraysubs_is_lifetime_subscription($subscription_id)) {
			return false;
		}

		// Externally billed subscriptions are paid for by something else and
		// must never raise an invoice of their own. This is the single gate
		// every invoice path passes through, including the overdue sweep and
		// customer-initiated early renew, which do not consult
		// `arraysubs_should_generate_renewal_invoice`.
		if (arraysubs_is_subscription_externally_billed($subscription_id)) {
			return false;
		}

		// Validate subscription is active or trial
		$status = get_post_status($subscription_id);
		if (!in_array($status, ['arraysubs-active', 'arraysubs-trial'], true)) {
			return false;
		}

		// Pending-cancel guard. The bulk renewal cron and the per-sub
		// invoice scheduler both gate on the
		// arraysubs_should_generate_renewal_invoice filter, but
		// createRenewalInvoice() is also called directly by callers
		// outside the renewal pipeline (admin tools, plan-switch flow,
		// process() below as a fallback when no pending order exists).
		// Refusing here blocks every entry point uniformly.
		if (arraysubs_is_waiting_cancellation($subscription_id)) {
			return false;
		}

		// A trial that ends with its auto-downgrade is never invoiced for the
		// plan it was trialling; the charge leg downgrades it instead.
		if (arraysubs_trial_ends_with_downgrade($subscription_id)) {
			return false;
		}

		// Invoice-creation mutex. Four independently-locked paths can reach
		// this method (hourly batch, per-subscription invoice action, the
		// overdue sweep, and process() below), and their Action Scheduler
		// locks are keyed per-hook so they do not exclude each other. This
		// per-subscription lock is the single serialization point; the
		// pending-order re-check happens INSIDE it so two concurrent queue
		// runners can never both pass the check and create duplicate
		// renewal orders. Lock busy means another process is creating the
		// invoice right now — treat exactly like "already exists".
		// Lock ordering (documented in Supports\ActionScheduler): callers
		// may hold the subscription-mutation or order-paid lock when
		// entering here; the invoice lock is always acquired after those.
		if (
			!function_exists('arraysubs_acquire_subscription_mutation_lock')
			|| !function_exists('arraysubs_release_subscription_mutation_lock')
			|| !arraysubs_acquire_subscription_mutation_lock($subscription_id)
		) {
			return false;
		}

		try {
			if (!ActionScheduler::acquireLock(ActionScheduler::HOOK_RENEWAL_INVOICE_CREATION, [$subscription_id])) {
				return false;
			}

			try {
				// Re-read every mutable lifecycle gate inside the canonical lock.
				// A cancellation or status transition may have completed between
				// the inexpensive checks above and lock acquisition.
				$subscription = arraysubs_get_subscription($subscription_id);
				if (!$subscription instanceof \WP_Post) {
					return false;
				}

				if (
					arraysubs_is_lifetime_subscription($subscription_id)
					|| arraysubs_is_subscription_externally_billed($subscription_id)
					|| !in_array($subscription->post_status, ['arraysubs-active', 'arraysubs-trial'], true)
					|| arraysubs_is_waiting_cancellation($subscription_id)
					|| arraysubs_trial_ends_with_downgrade($subscription_id)
				) {
					return false;
				}

				// A trial told it would change plan, whose change can no longer
				// happen, is told about its first charge before any invoice for
				// it goes out. A charge due too soon for that moves out; the
				// moved invoice leg raises the invoice then.
				if (TrialChargeNotice::isOwed($subscription_id)) {
					$notice = TrialChargeNotice::giveNotice($subscription_id, $this->getPendingRenewalOrder($subscription_id));

					if ('deferred' === $notice || 'failed' === $notice) {
						return false;
					}
				}

				// CRITICAL: Check if a pending renewal order already exists to prevent duplicate orders.
				if ($this->hasPendingRenewalOrder($subscription_id) || $this->hasSettlingRenewalPayment($subscription_id)) {
					return false;
				}

				// Create renewal order.
				$order_creator = new OrderCreation();
				$order = $order_creator->createRenewalOrder($subscription_id);

				if (!$order) {
					return false;
				}

				// Add order to subscription history.
				arraysubs_add_subscription_order($subscription_id, $order->get_id());

				// IMPORTANT: Do NOT change subscription status here!
				// The subscription should remain ACTIVE during the grace period.
				// Status changes are handled by checkOverdueRenewals based on grace period constants:
				// - GRACE_DAYS_BEFORE_ON_HOLD: days after due date that subscription stays active
				// - GRACE_DAYS_BEFORE_CANCEL: days after on-hold before cancellation
				// This allows customers time to pay without immediately losing access.

				// Store the pending renewal order ID.
				update_post_meta($subscription_id, '_pending_renewal_order_id', $order->get_id());

				// Trigger action for email notifications and locked extensions.
				do_action('arraysubs_renewal_invoice_created', $subscription_id, $order->get_id());

				return true;
			} finally {
				ActionScheduler::releaseLock(ActionScheduler::HOOK_RENEWAL_INVOICE_CREATION, [$subscription_id]);
			}
		} finally {
			arraysubs_release_subscription_mutation_lock($subscription_id);
		}
	}

	/**
	 * Cancel subscription due to overdue unpaid invoice
	 *
	 * @param int $subscription_id Subscription ID
	 * @return bool True on success
	 */
	public function cancelOverdueSubscription(int $subscription_id): bool
	{
		// Update subscription status to cancelled
		wp_update_post([
			'ID' => $subscription_id,
			'post_status' => 'arraysubs-cancelled',
		]);

		$subscription = arraysubs_get_subscription($subscription_id);
		if (!$subscription instanceof \WP_Post) {
			return false;
		}

		// Auto-downgrade may immediately reactivate the subscription while the
		// status transition is being processed. Avoid clearing the new schedule.
		if ($subscription->post_status !== 'arraysubs-cancelled') {
			return true;
		}

		// Set end date
		update_post_meta($subscription_id, '_end_date', current_time('mysql', true));
		update_post_meta($subscription_id, '_cancelled_date', current_time('mysql', true));
		update_post_meta($subscription_id, '_cancelled_by', 'system');
		update_post_meta($subscription_id, '_cancellation_reason', 'overdue_payment');

		// The unpaid invoice that ran out of grace. Read it before the pending
		// orders are cancelled, because that clears the pointer.
		$overdue_order_id = (int) get_post_meta($subscription_id, '_pending_renewal_order_id', true);

		// Cancel any pending renewal orders
		$this->cancelPendingRenewalOrders($subscription_id);

		// Unschedule any future renewals, including a queued retry.
		RenewalScheduler::unschedule($subscription_id);
		delete_post_meta($subscription_id, '_payment_retry_next_attempt_at');

		/**
		 * Fires after a subscription is cancelled for non-payment.
		 *
		 * @param int $subscription_id  Subscription ID.
		 * @param int $overdue_order_id Unpaid renewal order that ran out of grace, or 0.
		 */
		do_action('arraysubs_data_cancelled_overdue', $subscription_id, $overdue_order_id);

		return true;
	}

	/**
	 * Cancel pending renewal orders for a subscription
	 *
	 * @param int $subscription_id Subscription ID
	 * @return void
	 */
	private function cancelPendingRenewalOrders(int $subscription_id): void
	{
		$unpaid_statuses = ['pending', 'on-hold', 'failed'];

		// For HPOS compatibility
		if (
			class_exists('Automattic\WooCommerce\Utilities\OrderUtil') &&
			\Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled()
		) {
			$orders = wc_get_orders([
				'limit'      => -1,
				'status'     => $unpaid_statuses,
				'meta_query' => [
					'relation' => 'AND',
					[
						'key'   => '_is_renewal_order',
						'value' => 'yes',
					],
					[
						'key'   => '_subscription_id',
						'value' => $subscription_id,
					],
				],
			]);
		} else {
			$order_posts = get_posts([
				'post_type'      => 'shop_order',
				'post_status'    => ['wc-pending', 'wc-on-hold', 'wc-failed'],
				'posts_per_page' => -1,
				'meta_query'     => [
					'relation' => 'AND',
					[
						'key'   => '_is_renewal_order',
						'value' => 'yes',
					],
					[
						'key'   => '_subscription_id',
						'value' => $subscription_id,
					],
				],
			]);
			$orders = array_map('wc_get_order', wp_list_pluck($order_posts, 'ID'));
		}

		$pending_order_id = (int) get_post_meta($subscription_id, '_pending_renewal_order_id', true);
		if ($pending_order_id > 0) {
			$pending_order = wc_get_order($pending_order_id);

			if ($pending_order instanceof \WC_Order) {
				$orders[] = $pending_order;
			}
		}

		$orders_by_id = [];
		foreach ($orders as $order) {
			if ($order instanceof \WC_Order) {
				$orders_by_id[$order->get_id()] = $order;
			}
		}

		foreach ($orders_by_id as $order) {
			if (
				$order->has_status($unpaid_statuses)
				&& 'yes' === $order->get_meta('_is_renewal_order', true)
				&& (int) $order->get_meta('_subscription_id', true) === $subscription_id
			) {
				// Leave a charge that is still settling alone. Cancelling the
				// order would strand the payment: the gateway completes the
				// debit days later against an order nothing is watching.
				if (
					function_exists('arraysubs_is_awaiting_gateway_settlement')
					&& arraysubs_is_awaiting_gateway_settlement($subscription_id, $order)
				) {
					continue;
				}

				$order->update_status('cancelled', __('Subscription cancelled due to non-payment.', 'arraysubs'));
			}
		}

		delete_post_meta($subscription_id, '_pending_renewal_order_id');
	}

	/**
	 * Process a subscription renewal at the scheduled due time.
	 *
	 * @param int  $subscription_id Subscription ID
	 * @param bool $manual          Whether an admin, the customer, or recovery asked
	 *                              for this attempt ({@see self::manualRetry()}).
	 * @return bool True on success, false on failure
	 */
	public function process(int $subscription_id, bool $manual = false): bool
	{
		$this->lastUnpaidResultStatus = '';
		$this->lastAttemptFailed      = false;
		$this->lastNoAttemptReason    = '';

		if (!ActionScheduler::acquireLock(ActionScheduler::HOOK_SUBSCRIPTION_MUTATION, [$subscription_id])) {
			return $this->noAttempt('busy');
		}

		try {
			return $this->processUnderLock($subscription_id, $manual);
		} finally {
			ActionScheduler::releaseLock(ActionScheduler::HOOK_SUBSCRIPTION_MUTATION, [$subscription_id]);
		}
	}

	/**
	 * Record why a run stopped before any payment was asked for.
	 *
	 * @param string $reason 'busy', 'not_due', 'settling', 'not_chargeable',
	 *                       'trial_downgrade', 'trial_notice' or 'stopped'.
	 * @return bool Always false.
	 */
	private function noAttempt(string $reason): bool
	{
		$this->lastNoAttemptReason = $reason;

		return false;
	}

	/**
	 * Why the last {@see self::process()} call stopped before any payment was
	 * asked for: 'busy', 'not_due', 'settling', 'not_chargeable' (also an
	 * attempt put back after it found the subscription busy that a hold begun
	 * meanwhile withdraws), 'trial_downgrade' (a trial that changes to its
	 * auto-downgrade plan instead of being charged), 'trial_notice' (a trial
	 * whose promised plan change fell through, told about the charge first and
	 * the charge moved to its new due date), 'stopped' (an attempt put
	 * back after it found the subscription busy, while the request holding it
	 * stopped the retries), or '' when it went further.
	 *
	 * @return string
	 */
	public function lastNoAttemptReason(): string
	{
		return $this->lastNoAttemptReason;
	}

	/**
	 * Process a renewal while holding the subscription lifecycle mutex.
	 *
	 * @param int  $subscription_id Subscription ID.
	 * @param bool $manual          Whether the attempt was asked for by hand.
	 * @return bool
	 */
	private function processUnderLock(int $subscription_id, bool $manual = false): bool
	{
			if (\ArraySubs\Features\Subscriptions\Services\DeferredActivation::isWaiting($subscription_id)) {
				return $this->noAttempt('not_chargeable');
			}
		// Get subscription
		$subscription = arraysubs_get_subscription($subscription_id);

		if (!$subscription) {
			return $this->noAttempt('not_chargeable');
		}

		// Never charge a subscription that something else pays for.
		if (arraysubs_is_subscription_externally_billed($subscription_id)) {
			return $this->noAttempt('not_chargeable');
		}

		// Validate subscription is active, trial, or on-hold (retry)
		$status = get_post_status($subscription_id);
		if (!in_array($status, ['arraysubs-active', 'arraysubs-trial', 'arraysubs-on-hold'], true)) {
			return $this->noAttempt('not_chargeable');
		}

		// Pending-cancel guard. arraysubs_schedule_cancellation()
		// unschedules the queued HOOK_PROCESS_RENEWAL job, but a job
		// already firing when the cancel is scheduled, or one queued by
		// external code, could still reach this method. Refusing to
		// charge protects every gateway uniformly — this is the last
		// gate before PaymentProcessor calls into Stripe/PayPal/Paddle.
		if (arraysubs_is_waiting_cancellation($subscription_id)) {
			return $this->noAttempt('not_chargeable');
		}

		// Check if renewal is due
		if (!$this->isRenewalDue($subscription)) {
			return $this->noAttempt('not_due');
		}

		// The attempt put back after it found the subscription busy answers to
		// what the request holding it decided meanwhile.
		$requeued = $manual ? null : $this->takeBusyRequeueMark($subscription_id);

		if (null !== $requeued) {
			if ($this->holdBeganSinceBusyRequeue($subscription_id, $requeued)) {
				$this->forgetDroppedRetryTime($subscription_id);

				return $this->noAttempt('not_chargeable');
			}

			if ($this->busyRequeueWasStopped($subscription_id)) {
				return $this->noAttempt('stopped');
			}
		}

		$order = $this->getPendingRenewalOrder($subscription_id);
		$is_new_order = false;

		// The cycle's invoice may already be paid or settling, which
		// getPendingRenewalOrder() skips. Charging another order, or a new
		// one, would charge the cycle a second time.
		if ($this->hasSettlingRenewalPayment($subscription_id, $order)) {
			return $this->noAttempt('settling');
		}

		// The trial's end is due and it changes to its auto-downgrade plan
		// rather than being charged. Run that here, at the moment the charge
		// would have run, under the lock this run already holds (re-entrant).
		// Whether it completes or waits for its retry, nothing is charged; a
		// completed downgrade moves the billing date, so no re-queue follows.
		// A downgrade that finds it cannot happen (a plan switch was made, its
		// target became unusable) hands the trial back, and this run bills it.
		if (arraysubs_trial_ends_with_downgrade($subscription_id)) {
			\ArraySubs\Features\PlanSwitching\Services\AutoDowngradeHandler::processTrialExpiry($subscription_id);

			clean_post_cache($subscription_id);
			wp_cache_delete($subscription_id, 'post_meta');

			if (
				'arraysubs-trial' !== get_post_status($subscription_id)
				|| arraysubs_trial_ends_with_downgrade($subscription_id)
			) {
				return $this->noAttempt('trial_downgrade');
			}
		}

		// A trial that was told it would change plan, and whose change can no
		// longer happen, is told about this charge first (TrialChargeNotice).
		// An admin or customer retry is a deliberate charge and goes ahead.
		if (
			(!$manual || 'recovery' === $this->attemptInitiator)
			&& TrialChargeNotice::isOwed($subscription_id)
		) {
			$notice = TrialChargeNotice::giveNotice($subscription_id, $order ?: null);

			if ('deferred' === $notice) {
				return $this->noAttempt('trial_notice');
			}

			if ('failed' === $notice) {
				return $this->noAttempt('busy');
			}
		}

		if (!$order) {
			// Same invoice-creation mutex as createRenewalInvoice(): without
			// it this fallback races the invoice batch/action and creates a
			// second pending order for the cycle.
			if (!ActionScheduler::acquireLock(ActionScheduler::HOOK_RENEWAL_INVOICE_CREATION, [$subscription_id])) {
				// A concurrent creator is mid-flight. Do NOT treat this as a
				// payment failure (that would push a paying customer into
				// dunning). This scheduled action was the cycle's charge
				// attempt though — dropping it silently would leave the
				// renewal to slow sweep recovery. Re-queue ourselves a couple
				// of minutes out; scheduleSingle's dedupe keeps exactly one
				// pending charge action per subscription.
				ActionScheduler::scheduleSingle(
					ActionScheduler::HOOK_PROCESS_RENEWAL,
					time() + 2 * MINUTE_IN_SECONDS,
					[$subscription_id],
					ActionScheduler::GROUP_RENEWALS
				);

				return $this->noAttempt('busy');
			}

			try {
				// Re-check inside the lock — the concurrent creator may have
				// just finished.
				$order = $this->getPendingRenewalOrder($subscription_id);

				if (!$order && !$this->hasSettlingRenewalPayment($subscription_id)) {
					$order_creator = new OrderCreation();
					$order = $order_creator->createRenewalOrder($subscription_id);
					$is_new_order = (bool) $order;
				}
			} finally {
				ActionScheduler::releaseLock(ActionScheduler::HOOK_RENEWAL_INVOICE_CREATION, [$subscription_id]);
			}
		}

		if (!$order && $this->hasSettlingRenewalPayment($subscription_id)) {
			return $this->noAttempt('settling');
		}

		if (!$order) {
			return $this->handleFailure($subscription_id, __('Failed to create renewal order', 'arraysubs'));
		}

		if ($is_new_order) {
			arraysubs_add_subscription_order($subscription_id, $order->get_id());
			update_post_meta($subscription_id, '_pending_renewal_order_id', $order->get_id());
			do_action('arraysubs_renewal_invoice_created', $subscription_id, $order->get_id());
		}

		// Pre-retry charge verification: if this is a retry attempt (every
		// manual retry is one), confirm with the gateway that the customer was
		// not already charged by a missed webhook. The filter delegates to the
		// gateway adapter; default is a no-op for gateways that don't implement it.
		$retry_attempts = arraysubs_get_payment_retry_attempts($subscription_id);
		if ($retry_attempts > 0 || $manual) {
			$verification = apply_filters(
				'arraysubs_pre_retry_charge_verification',
				['found' => false, 'charged' => false, 'conclusive' => false, 'completed' => false, 'transaction_id' => '', 'message' => '', 'raw' => []],
				$subscription_id,
				$order
			);

			if (! empty($verification['charged'])) {
				$transaction_id = (string) ($verification['transaction_id'] ?? '');

				// The gateway integration is the only layer that can authenticate
				// provider evidence (exact customer, order/subscription, gateway,
				// amount, currency, site, and transaction). A filter return is not
				// itself authorization to complete money state. It must complete the
				// exact order under its payment lock and report that fact.
				$fresh_order = wc_get_order($order->get_id());
				if (
					empty($verification['completed'])
					|| '' === $transaction_id
					|| ! $fresh_order instanceof \WC_Order
					|| ! $fresh_order->is_paid()
					|| ! hash_equals((string) $fresh_order->get_transaction_id(), $transaction_id)
				) {
					return $this->handleManualPaymentPending(
						$subscription_id,
						$order,
						[
							'status'     => 'pending',
							'error_code' => 'gateway_verification_incomplete',
							'message'    => __('The gateway reported a possible prior charge but did not provide a verified order completion. No new charge was attempted.', 'arraysubs'),
						]
					);
				}

				$order = $fresh_order;
				$order->add_order_note(sprintf(
					/* translators: %s: transaction id */
					__('Renewal payment was already charged at the gateway (transaction %s); a webhook was missed. Marking order as paid without re-charging.', 'arraysubs'),
					$transaction_id
				));
				arraysubs_add_subscription_note(
					$subscription_id,
					sprintf(
						/* translators: 1: order id, 2: transaction id */
						__('Pre-retry verification found order #%1$d was already charged at the gateway (%2$s). Reconciled without re-charging.', 'arraysubs'),
						$order->get_id(),
						$transaction_id
					),
					'private',
					0,
					[],
					'subscription'
				);
				arraysubs_reset_payment_retry_attempts($subscription_id);
				return true;
			}
		}

		// The payment method this attempt starts with, read fresh: another
		// request can save a new one at any moment. A failure before the charge
		// records no method on the order, so this is the method it stopped on.
		wp_cache_delete($subscription_id, 'post_meta');
		$run_method      = (string) get_post_meta($subscription_id, '_gateway_payment_method_id', true);
		$recorded_method = (string) $order->get_meta('_gateway_payment_method_id', true);

		// Process payment (automatic when available, manual invoice otherwise)
		$payment_processor = new PaymentProcessor();
        $attempt = arraysubs_get_payment_retry_attempts($subscription_id);
        $attempt = $manual ? max(1, $attempt) : $attempt;
        do_action('arraysubs_renewal_payment_attempt', arraysubs_get_subscription($subscription_id), $order, $attempt);
		$result = $payment_processor->processPayment($subscription_id, $order);
		$fresh_order = $this->reloadOrder($order->get_id());

		if ($fresh_order instanceof \WC_Order && $fresh_order->is_paid()) {
            do_action('arraysubs_renewal_payment_attempt_result', arraysubs_get_subscription($subscription_id), $fresh_order, $attempt, 'paid');
			arraysubs_reset_payment_retry_attempts($subscription_id);
			return true;
		}

		if ($fresh_order instanceof \WC_Order) {
			$order = $fresh_order;
		}

		// The method this attempt verified or charged, when the gateway reports
		// it. Otherwise it is the one the attempt recorded on the order; a
		// record left unchanged may be an earlier attempt's, so this one then
		// stopped before its charge, on the method it started with.
		$reported_method = (string) ($result['attempt_payment_method_id'] ?? '');
		$charged_method  = (string) $order->get_meta('_gateway_payment_method_id', true);
		$attempt_method  = '' !== $reported_method
			? $reported_method
			: ('' !== $charged_method && $charged_method !== $recorded_method ? $charged_method : $run_method);

		// A gateway result alone cannot advance a subscription. PaymentProcessor
		// already normalizes this case, but keep the lifecycle boundary fail-safe
		// for third-party processors and a state change between the two reads.
		if ('paid' === ($result['status'] ?? '')) {
			$result['status'] = 'pending';
			$result['message'] = __(
				'The gateway reported success, but the renewal order is still awaiting confirmed payment.',
				'arraysubs'
			);
		}

        do_action('arraysubs_renewal_payment_attempt_result', arraysubs_get_subscription($subscription_id), $order, $attempt, (string) ($result['status'] ?? 'failed'));

		if (in_array(($result['status'] ?? ''), ['manual_required', 'pending', 'requires_action'], true)) {
			return $this->handleManualPaymentPending($subscription_id, $order, $result);
		}

		return $this->handlePaymentAttemptFailure(
			$subscription_id,
			$order,
			$result['message'] ?? __('Renewal payment failed.', 'arraysubs'),
			(string) ($result['error_code'] ?? ''),
			(string) ($result['transaction_id'] ?? ''),
			true,
			$attempt_method
		);
	}

	/**
	 * Manually retry a failed renewal, initiated by an admin or the customer
	 * via REST. Wraps {@see self::process()} with extra preflight checks and
	 * returns a structured result for the caller.
	 *
	 * @param int    $subscription_id Subscription ID.
	 * @param string $initiated_by    'admin' or 'customer'.
	 * @return array{success: bool, status: string, message: string, order_id: int}
	 */
	public function manualRetry(int $subscription_id, string $initiated_by = 'admin'): array
	{
		$subscription = arraysubs_get_subscription($subscription_id);
		if (! $subscription instanceof \WP_Post) {
			return [
				'success'  => false,
				'status'   => 'invalid_subscription',
				'message'  => __('Subscription not found.', 'arraysubs'),
				'order_id' => 0,
			];
		}

		if (arraysubs_is_waiting_cancellation($subscription_id)) {
			return [
				'success'  => false,
				'status'   => 'waiting_cancellation',
				'message'  => __('Cannot retry: subscription is pending cancellation.', 'arraysubs'),
				'order_id' => 0,
			];
		}

		if (arraysubs_trial_ends_with_downgrade($subscription_id)) {
			$this->lastNoAttemptReason = 'trial_downgrade';

			return [
				'success'  => false,
				'status'   => 'trial_downgrade',
				'message'  => $this->noAttemptMessage(),
				'order_id' => 0,
			];
		}

		$existing_order = $this->getPendingRenewalOrder($subscription_id);
		if (! $existing_order instanceof \WC_Order) {
			// The current invoice may be skipped because its payment is still
			// settling, such as a retry's bank debit on a failed invoice. That
			// renewal is not paid: say that nothing could be asked for yet.
			if ($this->hasSettlingRenewalPayment($subscription_id)) {
				$this->lastNoAttemptReason = 'settling';

				return [
					'success'  => false,
					'status'   => 'not_attempted',
					'message'  => $this->noAttemptMessage(),
					'order_id' => absint(get_post_meta($subscription_id, '_pending_renewal_order_id', true)),
				];
			}

			return [
				'success'  => false,
				'status'   => 'no_failed_renewal',
				'message'  => __('No failed renewal order to retry.', 'arraysubs'),
				'order_id' => 0,
			];
		}

		// Take the same lock the scheduled HOOK_PROCESS_RENEWAL handler holds
		// (RecurringBilling\Hooks::processRenewal) so a manual retry from
		// REST can never charge concurrently with the queued renewal action
		// — or with another manual retry — for this subscription.
		if (! ActionScheduler::acquireLock(ActionScheduler::HOOK_PROCESS_RENEWAL, [$subscription_id])) {
			return [
				'success'  => false,
				'status'   => 'already_processing',
				'message'  => __('A renewal attempt for this subscription is already running. Please wait a moment and refresh.', 'arraysubs'),
				'order_id' => $existing_order->get_id(),
			];
		}

		try {
			arraysubs_add_subscription_note(
				$subscription_id,
				sprintf(
					/* translators: 1: actor (admin or customer), 2: order id */
					__('Manual renewal retry initiated by %1$s for order #%2$d. Pre-retry charge verification will run before any new charge.', 'arraysubs'),
					$initiated_by,
					$existing_order->get_id()
				),
				'private',
				0,
				[],
				'subscription'
			);

			// A manual attempt always runs the pre-retry charge verification.
			$this->attemptInitiator = $initiated_by;
			try {
				$succeeded = $this->process($subscription_id, true);
			} finally {
				$this->attemptInitiator = '';
			}
			$order     = $this->reloadOrder($existing_order->get_id()) ?: $existing_order;

			if ($order->is_paid()) {
				return [
					'success'  => true,
					'status'   => 'paid',
					'message'  => __('Renewal payment successful.', 'arraysubs'),
					'order_id' => $order->get_id(),
				];
			}

			// process() also answers true when the renewal is not paid yet: a
			// payment still settling (possibly one this retry just started, such
			// as a bank debit), the customer paying on the Pay page right now, a
			// payment waiting for authentication, or no automatic payment.
			if ($succeeded || '' !== $this->lastUnpaidResultStatus) {
				if ('requires_action' === $this->lastUnpaidResultStatus) {
					return [
						'success'  => false,
						'status'   => 'requires_action',
						'message'  => 'customer' === $initiated_by
							? __('This renewal payment must be confirmed with your bank or card issuer. Pay the renewal order to confirm it.', 'arraysubs')
							: __('The customer needs to confirm this renewal payment with their bank or card issuer by paying the renewal order.', 'arraysubs'),
						'order_id' => $order->get_id(),
					];
				}

				return [
					'success'  => false,
					'status'   => 'pending',
					'message'  => 'manual_required' === $this->lastUnpaidResultStatus
						? __('Automatic payment is not available for this renewal. The renewal order can be paid manually.', 'arraysubs')
						: __('The renewal payment is not complete yet. It is still processing at the payment provider or waiting for confirmation.', 'arraysubs'),
					'order_id' => $order->get_id(),
				];
			}

			// Nothing was asked of the gateway, so nothing failed now: the reason
			// stored by an earlier attempt must not be reported as a new decline.
			if (! $this->lastAttemptFailed) {
				if ('busy' === $this->lastNoAttemptReason) {
					return [
						'success'  => false,
						'status'   => 'already_processing',
						'message'  => __('A renewal attempt for this subscription is already running. Please wait a moment and refresh.', 'arraysubs'),
						'order_id' => $order->get_id(),
					];
				}

				return [
					'success'  => false,
					'status'   => 'not_attempted',
					'message'  => $this->noAttemptMessage(),
					'order_id' => $order->get_id(),
				];
			}

			$last_failure_reason = (string) get_post_meta($subscription_id, '_last_payment_failure_reason', true);

			return [
				'success'  => false,
				'status'   => 'failed',
				'message'  => '' !== $last_failure_reason
					? sprintf(
						/* translators: %s: failure reason */
						__('Renewal payment failed: %s', 'arraysubs'),
						$last_failure_reason
					)
					: __('Renewal payment failed.', 'arraysubs'),
				'order_id' => $order instanceof \WC_Order ? $order->get_id() : 0,
			];
		} finally {
			ActionScheduler::releaseLock(ActionScheduler::HOOK_PROCESS_RENEWAL, [$subscription_id]);
		}
	}

	/**
	 * What a manual retry reports when the run stopped before any payment was
	 * asked for.
	 *
	 * @return string
	 */
	private function noAttemptMessage(): string
	{
		switch ($this->lastNoAttemptReason) {
			case 'not_due':
				return __('No payment was attempted because this renewal is not due yet. The renewal order can still be paid directly.', 'arraysubs');
			case 'settling':
				return __('No payment was attempted because a payment for this renewal is still being processed.', 'arraysubs');
			case 'trial_downgrade':
				return __('No payment was attempted because this trial changes to its downgrade plan when it ends instead of being charged.', 'arraysubs');
			case 'trial_notice':
				return __('No payment was attempted because the customer is first being told about this trial\'s first charge; it moved to its new due date.', 'arraysubs');
			default:
				return __('No payment was attempted because this subscription cannot be charged automatically in its current state.', 'arraysubs');
		}
	}

	/**
	 * Record a renewal payment failure that the gateway reported after the
	 * charge request had already returned, such as a webhook for a payment that
	 * was still settling.
	 *
	 * The failure gets exactly the treatment a decline returned during
	 * processing gets: classification, notes, the retry ladder, and the failure
	 * events and emails. Without it a payment that fails later is never retried.
	 *
	 * @param int       $subscription_id  Subscription ID.
	 * @param \WC_Order $order            Renewal order the failed payment belonged to.
	 * @param string    $error_message    Gateway failure message.
	 * @param string    $error_code       Gateway error code, used for classification.
	 * @param string    $provider_attempt Exact provider payment/attempt ID.
	 * @param bool      $is_own_attempt   Whether the failed payment is the renewal
	 *                                    attempt's own charge on the payment method
	 *                                    the order records, so that method failed.
	 *                                    False for a payment made another way, such
	 *                                    as with another method on the Pay page.
	 * @return string 'recorded', 'duplicate' when this provider attempt's
	 *                failure was already recorded, 'busy' when the subscription
	 *                lifecycle is locked, or 'not_applicable' when the order or
	 *                subscription no longer accepts a renewal failure.
	 */
	public function recordProviderPaymentFailure(
		int $subscription_id,
		\WC_Order $order,
		string $error_message,
		string $error_code = '',
		string $provider_attempt = '',
		bool $is_own_attempt = false
	): string
	{
		if (!ActionScheduler::acquireLock(ActionScheduler::HOOK_SUBSCRIPTION_MUTATION, [$subscription_id])) {
			return 'busy';
		}

		try {
			$order = $this->reloadOrder($order->get_id());

			if (
				$order instanceof \WC_Order
				&& '' !== $provider_attempt
				&& hash_equals($provider_attempt, (string) $order->get_meta(self::RECORDED_FAILURE_META, true))
			) {
				return 'duplicate';
			}

			$current_order_id = (int) get_post_meta($subscription_id, '_pending_renewal_order_id', true);

			if (
				!$order instanceof \WC_Order
				|| $order->is_paid()
				|| !$order->has_status(['pending', 'on-hold', 'failed'])
				|| 'yes' !== (string) $order->get_meta('_is_renewal_order', true)
				|| !function_exists('arraysubs_order_belongs_to_subscription')
				|| !arraysubs_order_belongs_to_subscription($order, $subscription_id)
				|| ($current_order_id > 0 && $current_order_id !== $order->get_id())
				|| arraysubs_is_subscription_externally_billed($subscription_id)
				|| arraysubs_is_waiting_cancellation($subscription_id)
				|| !in_array(get_post_status($subscription_id), ['arraysubs-active', 'arraysubs-trial', 'arraysubs-on-hold'], true)
			) {
				return 'not_applicable';
			}

			// The payment failed on the method the order records for the
			// attempt's charge. When the order records none, the method is
			// unknown: it is then the subscription's current method, the one a
			// queued attempt would charge again, read fresh.
			wp_cache_delete($subscription_id, 'post_meta');
			$attempt_method = (string) $order->get_meta('_gateway_payment_method_id', true);
			if ('' === $attempt_method) {
				$attempt_method = (string) get_post_meta($subscription_id, '_gateway_payment_method_id', true);
			}

			$this->handlePaymentAttemptFailure($subscription_id, $order, $error_message, $error_code, $provider_attempt, $is_own_attempt, $attempt_method);

			return 'recorded';
		} finally {
			ActionScheduler::releaseLock(ActionScheduler::HOOK_SUBSCRIPTION_MUTATION, [$subscription_id]);
		}
	}

	/**
	 * Check if renewal is due
	 *
	 * @param \WP_Post $subscription Subscription post object
	 * @return bool True if renewal is due
	 */
	private function isRenewalDue(\WP_Post $subscription): bool
	{
		$next_payment = get_post_meta($subscription->ID, '_next_payment_date', true);

		if (empty($next_payment)) {
			return false;
		}

		$next_payment_time = strtotime($next_payment);
		$now = time();

		return $next_payment_time <= $now;
	}

	/**
	 * Handle manual payment pending for renewal
	 *
	 * @param int       $subscription_id Subscription ID
	 * @param \WC_Order $order Renewal order
	 * @param array     $result Payment result
	 * @return bool True on success
	 */
	private function handleManualPaymentPending(int $subscription_id, $order, array $result): bool
	{
		$this->lastUnpaidResultStatus = (string) ($result['status'] ?? 'pending');

		$order = $this->reloadOrder($order->get_id());

		if (
			!$order instanceof \WC_Order
			|| 'yes' !== (string) $order->get_meta('_is_renewal_order', true)
			|| (int) $order->get_meta('_subscription_id', true) !== $subscription_id
			|| !function_exists('arraysubs_order_belongs_to_subscription')
			|| !arraysubs_order_belongs_to_subscription($order, $subscription_id)
		) {
			return false;
		}

		$order_id = $order->get_id();

		// Paid lifecycle processing removes this pointer. If a gateway completed
		// a separately loaded order, never resurrect the pointer from the stale
		// caller after that processing has finished. Keep a paid-but-unprocessed
		// order linked so the durable paid-order replay can recover it.
		if (
			$order->is_paid()
			&& 'yes' === (string) $order->get_meta('_subscription_payment_processed', true)
		) {
			delete_post_meta($subscription_id, '_pending_renewal_order_id', $order_id);
			arraysubs_reset_payment_retry_attempts($subscription_id);
			return true;
		}

		if (!$order->is_paid() && !$order->has_status(['pending', 'on-hold', 'failed'])) {
			return false;
		}

		$current_pending_order_id = (int) get_post_meta(
			$subscription_id,
			'_pending_renewal_order_id',
			true
		);

		// A delayed result for an older order must not overwrite a newer invoice.
		if ($current_pending_order_id > 0 && $current_pending_order_id !== $order_id) {
			return true;
		}

		// Add order to subscription history
		arraysubs_add_subscription_order($subscription_id, $order_id);

		// Store the pending renewal order ID
		update_post_meta($subscription_id, '_pending_renewal_order_id', $order_id);

		if ('requires_action' === ($result['status'] ?? '')) {
			$order->add_order_note(
				$result['message'] ?? __('Renewal payment requires customer authentication.', 'arraysubs')
			);
		}

		return true;
	}

	/**
	 * Handle a failed automatic payment attempt without ending the grace period early.
	 *
	 * @param int       $subscription_id Subscription ID.
	 * @param \WC_Order $order           Renewal order.
	 * @param string    $error_message   Error message.
	 * @param string    $error_code      Gateway error code.
	 * @param string    $provider_attempt Exact provider payment/attempt ID.
	 * @param bool      $is_own_attempt   Whether the failure is the renewal attempt's
	 *                                    own charge on the payment method it used (this
	 *                                    run's, or one the gateway reported later), so
	 *                                    that method failed.
	 * @param string    $attempt_method   Payment method the failed attempt charged or
	 *                                    stopped on: this run's, or for a failure
	 *                                    reported later the order's recorded method
	 *                                    (the subscription's current one when the
	 *                                    order records none).
	 * @return bool False to indicate failure.
	 */
	private function handlePaymentAttemptFailure(
		int $subscription_id,
		$order,
		string $error_message,
		string $error_code = '',
		string $provider_attempt = '',
		bool $is_own_attempt = true,
		string $attempt_method = ''
	): bool
	{
		$this->lastAttemptFailed = true;

		update_post_meta($subscription_id, '_last_payment_failure', current_time('mysql', true));
		update_post_meta($subscription_id, '_last_payment_failure_reason', $error_message);
		delete_post_meta($subscription_id, '_renewal_failure_resolved');
		delete_post_meta($subscription_id, '_renewal_failure_resolved_at');
		delete_post_meta($subscription_id, '_renewal_failure_resolved_by');

		// Classify the failure so notes, emails, and dunning logic can speak
		// in human language ("card declined (insufficient funds)") instead
		// of bouncing a raw gateway message at the customer.
		$category = function_exists('arraysubs_classify_payment_failure_reason')
			? arraysubs_classify_payment_failure_reason($error_code, $error_message)
			: 'unknown';
		update_post_meta($subscription_id, '_last_payment_failure_category', $category);

		// A gateway can report the same failed payment again later, such as a
		// webhook for a decline this run already returned.
		if ('' !== $provider_attempt && $order instanceof \WC_Order) {
			$order->update_meta_data(self::RECORDED_FAILURE_META, $provider_attempt);
			$order->save();
		}

		if ($order instanceof \WC_Order && !$order->has_status(['failed', 'cancelled'])) {
			/* translators: %s: Gateway payment failure message. */
			$order->update_status('failed', sprintf(__('Renewal payment failed: %s', 'arraysubs'), $error_message));
		}

		// Add a customer-readable note explaining why the payment failed,
		// derived from the classified category.
		if (function_exists('arraysubs_describe_payment_failure_category') && 'unknown' !== $category) {
			arraysubs_add_subscription_note(
				$subscription_id,
				sprintf(
					/* translators: 1: human-readable failure reason, 2: raw gateway message */
					__('Renewal payment failed: %1$s. Gateway message: "%2$s".', 'arraysubs'),
					arraysubs_describe_payment_failure_category($category),
					wp_strip_all_tags($error_message)
				),
				'private',
				0,
				[],
				'subscription',
				'renewal_payment_failed'
			);
		}

		$this->scheduleNextRetry($subscription_id, $order instanceof \WC_Order ? $order : null, $is_own_attempt, $attempt_method);

		do_action('arraysubs_renewal_payment_failed', $subscription_id, $order instanceof \WC_Order ? $order->get_id() : 0, $error_message);

		$gateway_slug = get_post_meta($subscription_id, '_payment_gateway', true);

		if (!empty($gateway_slug)) {
			do_action(
				'arraysubs_gateway_payment_failed',
				$subscription_id,
				$order instanceof \WC_Order ? $order->get_id() : 0,
				$error_message,
				$gateway_slug,
				$provider_attempt
			);
		}

		return false;
	}

	/**
	 * Schedule (or skip) the next automatic retry based on the gateway's
	 * retry config and the current attempt counter.
	 *
	 * A renewal attempt can still be queued here: the planned retry (a manual
	 * retry or a later-reported payment failed first), an attempt for a payment
	 * method chosen while this one ran, a recheck an earlier run queued
	 * because it could not proceed, or, before the due date, the cycle's own
	 * charge (an early renewal's payment failed). Only the recheck loses its
	 * place. When the renewal attempt's own charge failed (in this run, or
	 * reported later by the gateway), a stop also withdraws anything queued
	 * for the failed method once the renewal is due, so it cannot charge that
	 * method again.
	 *
	 * @param int            $subscription_id Subscription ID.
	 * @param \WC_Order|null $order           Renewal order of the failed attempt.
	 * @param bool           $is_own_attempt  Whether the failure is the renewal attempt's own charge.
	 * @param string         $attempt_method  Payment method this run's attempt charged or stopped on.
	 * @return void
	 */
	private function scheduleNextRetry(int $subscription_id, ?\WC_Order $order = null, bool $is_own_attempt = false, string $attempt_method = ''): void
	{
		$config   = arraysubs_get_payment_retry_config($subscription_id);
		$attempts = arraysubs_get_payment_retry_attempts($subscription_id);

		// An attempt whose method is unknown failed on the method the order
		// records for its charge, if any.
		if ('' === $attempt_method && null !== $order) {
			$attempt_method = (string) $order->get_meta('_gateway_payment_method_id', true);
		}

		$queued       = $this->queuedRenewalAttempt($subscription_id, $attempt_method);
		$subscription = arraysubs_get_subscription($subscription_id);
		$due          = $subscription instanceof \WP_Post && $this->isRenewalDue($subscription);

		// Every exit below that schedules nothing leaves no retry to come, so
		// the time recorded for the previous retry must not outlive it.
		delete_post_meta($subscription_id, '_payment_retry_next_attempt_at');
		delete_post_meta($subscription_id, self::RETRY_STOP_META);

		// A card that is expired, invalid, or hard-declined does not start working
		// because we asked again tomorrow. Retrying it burns the ladder and delays
		// the dunning email that actually tells the customer to fix their card.
		$category  = (string) get_post_meta($subscription_id, '_last_payment_failure_category', true);
		$hard_stop = '' !== $category
			&& function_exists('arraysubs_is_hard_payment_decline')
			&& arraysubs_is_hard_payment_decline($category);

		if (! $config['enabled']) {
			// A provider that keeps its own billing clock (PayPal, Paddle) also
			// runs its own retries. This is a gateway capability, never a
			// merchant-controlled switch.
			$gateway_owns_retries = class_exists(\ArraySubs\Features\AutomaticPayments\Services\BillingClockOwnership::class)
				&& \ArraySubs\Features\AutomaticPayments\Services\BillingClockOwnership::forSubscription($subscription_id);
			$kept = ! $gateway_owns_retries && $this->withdrawOrKeepQueuedAttempt($subscription_id, $queued, $is_own_attempt, $due);
			if (! $gateway_owns_retries && ! $kept) {
				$this->recordRetryStop($subscription_id, $is_own_attempt, $due, $attempt_method);
			}

			if ($gateway_owns_retries) {
				$note = __('No automatic retry was scheduled by ArraySubs because this payment gateway handles retries for failed payments on its own side.', 'arraysubs');
			} elseif ($kept) {
				$note = __('No new automatic retry was scheduled because this payment gateway does not support ArraySubs-managed retries. The renewal attempt that is already queued still runs.', 'arraysubs');
			} else {
				$note = __('No automatic retry was scheduled because this payment gateway does not support ArraySubs-managed retries. The next attempt requires a manual retry.', 'arraysubs');
			}

			arraysubs_add_subscription_note(
				$subscription_id,
				$note,
				'private',
				0,
				[],
				'subscription'
			);
			return;
		}

		if ($attempts >= $config['max_attempts']) {
			// The last planned retry is still queued: a manual retry or a payment
			// reported meanwhile failed first. That retry reports the limit if it
			// fails, unless a hard decline of the renewal's own charge rules the
			// method out.
			if (null !== $queued && $queued['planned'] && ! ($hard_stop && $is_own_attempt)) {
				update_post_meta($subscription_id, '_payment_retry_next_attempt_at', gmdate('Y-m-d H:i:s', $queued['timestamp']));
				return;
			}

			// So does an attempt kept for a method chosen since, or the cycle's
			// own charge before its due date.
			if ($this->withdrawOrKeepQueuedAttempt($subscription_id, $queued, $is_own_attempt, $due)) {
				return;
			}

			$this->recordRetryStop($subscription_id, $is_own_attempt, $due, $attempt_method);
			arraysubs_add_subscription_note(
				$subscription_id,
				sprintf(
					/* translators: %d: total attempts made */
					__('Reached the configured retry limit (%d). No further automatic retries will be scheduled. The subscription will continue through the standard grace period; an admin or customer can also trigger a manual retry.', 'arraysubs'),
					$config['max_attempts']
				),
				'private',
				0,
				[],
				'subscription'
			);
            do_action('arraysubs_payment_retry_exhausted', arraysubs_get_subscription($subscription_id), $attempts);
			return;
		}

		if ($hard_stop) {
			$kept = $this->withdrawOrKeepQueuedAttempt($subscription_id, $queued, $is_own_attempt, $due);
			if (! $kept) {
				$this->recordRetryStop($subscription_id, $is_own_attempt, $due, $attempt_method);
			}

			$reason = function_exists('arraysubs_describe_payment_failure_category')
				? arraysubs_describe_payment_failure_category($category)
				: $category;

			arraysubs_add_subscription_note(
				$subscription_id,
				$kept
					? sprintf(
						/* translators: %s: human-readable failure reason */
						__('No new automatic retry was scheduled because this failure will not resolve on its own: %s. The renewal attempt that is already queued still runs.', 'arraysubs'),
						$reason
					)
					: sprintf(
						/* translators: %s: human-readable failure reason */
						__('No automatic retry was scheduled because this failure will not resolve on its own: %s. The customer needs to update their payment method.', 'arraysubs'),
						$reason
					),
				'private',
				0,
				[],
				'subscription'
			);
			return;
		}

		$next_attempt = $attempts + 1;

		// Per-attempt intervals, so a ladder can widen (a day, then two, then a
		// week) instead of repeating one value. The last entry covers any attempt
		// beyond the list.
		$intervals = isset($config['intervals']) && is_array($config['intervals']) && [] !== $config['intervals']
			? array_values($config['intervals'])
			: [$config['interval_seconds']];
		$interval  = (int) ($intervals[$attempts] ?? end($intervals));

		$next_attempt_at = time() + max(HOUR_IN_SECONDS, $interval);

		// The planned retry, or an attempt queued while this one ran for a
		// payment method the customer just added, keeps its place when it comes
		// sooner and becomes this retry. Anything else queued (a recheck by an
		// earlier run that could not proceed) is replaced; the retry runs the
		// same checks before it charges.
		if (
			null !== $queued
			&& ($queued['planned'] || $queued['new_method'])
			&& $queued['timestamp'] < $next_attempt_at
		) {
			$next_attempt_at  = $queued['timestamp'];
			$scheduled_action = $queued['id'];
		} else {
			$scheduled_action = ActionScheduler::scheduleSingle(
				ActionScheduler::HOOK_PROCESS_RENEWAL,
				$next_attempt_at,
				[$subscription_id],
				ActionScheduler::GROUP_RENEWALS
			);
		}

		update_post_meta($subscription_id, '_payment_retry_attempts', $next_attempt);
		update_post_meta($subscription_id, '_payment_retry_last_attempt_at', current_time('mysql', true));
		update_post_meta($subscription_id, '_payment_retry_next_attempt_at', gmdate('Y-m-d H:i:s', $next_attempt_at));
        if ($scheduled_action) {
            do_action('arraysubs_payment_retry_scheduled', arraysubs_get_subscription($subscription_id), $next_attempt, $next_attempt_at, (int) $scheduled_action);
        }

		arraysubs_add_subscription_note(
			$subscription_id,
			sprintf(
				/* translators: 1: attempt number, 2: max attempts, 3: scheduled local time */
				__('Scheduled retry %1$d of %2$d at %3$s. Plugin verifies with the gateway before re-charging to avoid double charges.', 'arraysubs'),
				$next_attempt,
				$config['max_attempts'],
				arraysubs_format_timestamp_local($next_attempt_at, get_option('date_format') . ' ' . get_option('time_format'))
			),
			'private',
			0,
			[],
			'subscription',
			'retry_scheduled'
		);
	}

	/**
	 * The renewal attempt still queued for a subscription, if any, and what it
	 * is: 'planned' when it is the retry this ladder scheduled (its time is the
	 * stored next-retry time), 'new_method' when the subscription is on another
	 * payment method than the one the failed attempt charged or stopped on, so
	 * the queued attempt charges a method that has not failed.
	 *
	 * @param int    $subscription_id Subscription ID.
	 * @param string $attempt_method  Payment method of the failed attempt.
	 * @return array{id: int, timestamp: int, planned: bool, new_method: bool}|null
	 */
	private function queuedRenewalAttempt(int $subscription_id, string $attempt_method): ?array
	{
		$queued = ActionScheduler::getNextPendingAction(
			ActionScheduler::HOOK_PROCESS_RENEWAL,
			[$subscription_id],
			ActionScheduler::GROUP_RENEWALS
		);

		if (null === $queued) {
			return null;
		}

		// Another request may have saved a new payment method while this
		// attempt ran.
		wp_cache_delete($subscription_id, 'post_meta');

		$planned_raw    = (string) get_post_meta($subscription_id, '_payment_retry_next_attempt_at', true);
		$planned_at     = '' !== $planned_raw ? strtotime($planned_raw . ' UTC') : false;
		$current_method = (string) get_post_meta($subscription_id, '_gateway_payment_method_id', true);

		return $queued + [
			'planned'    => false !== $planned_at && $queued['timestamp'] === $planned_at,
			'new_method' => '' !== $attempt_method && '' !== $current_method && ! hash_equals($attempt_method, $current_method),
		];
	}

	/**
	 * After a stop, withdraw the queued renewal attempt so it does not charge
	 * the payment method that just failed. An attempt for a method chosen since
	 * is kept, and so is the cycle's own charge before the due date: an early
	 * renewal whose payment failed leaves the renewal to run as scheduled. A
	 * failed payment that is not the renewal attempt's own charge (one made
	 * another way, such as with another method on the Pay page) says nothing
	 * about the method on file, so it withdraws nothing. A planned retry that
	 * is kept keeps its stored time.
	 *
	 * @param int        $subscription_id Subscription ID.
	 * @param array|null $queued          From {@see self::queuedRenewalAttempt()}.
	 * @param bool       $is_own_attempt  Whether the failure is the renewal attempt's own charge.
	 * @param bool       $due             Whether the renewal is due.
	 * @return bool Whether a queued attempt is kept.
	 */
	private function withdrawOrKeepQueuedAttempt(int $subscription_id, ?array $queued, bool $is_own_attempt, bool $due): bool
	{
		if (null === $queued) {
			return false;
		}

		if ($is_own_attempt && $due && ! $queued['new_method']) {
			// Pending actions only: the action running this attempt is untouched.
			ActionScheduler::unscheduleAll(
				ActionScheduler::HOOK_PROCESS_RENEWAL,
				[$subscription_id],
				ActionScheduler::GROUP_RENEWALS
			);
			delete_post_meta($subscription_id, self::BUSY_REQUEUE_META);

			return false;
		}

		if ($queued['planned']) {
			update_post_meta($subscription_id, '_payment_retry_next_attempt_at', gmdate('Y-m-d H:i:s', $queued['timestamp']));
		}

		return true;
	}

	/**
	 * Remember that the renewal attempt's own failure stopped the retries, for
	 * an attempt that was starting meanwhile and comes back after finding the
	 * subscription busy ({@see self::busyRequeueWasStopped()}). The stop holds
	 * for the due date it was recorded for, so it never ends a later cycle's
	 * attempt.
	 *
	 * @param int    $subscription_id Subscription ID.
	 * @param bool   $is_own_attempt  Whether the failure is the renewal attempt's own charge.
	 * @param bool   $due             Whether the renewal is due.
	 * @param string $attempt_method  Payment method of the failed attempt.
	 * @return void
	 */
	private function recordRetryStop(int $subscription_id, bool $is_own_attempt, bool $due, string $attempt_method): void
	{
		if (! $is_own_attempt || ! $due) {
			return;
		}

		update_post_meta(
			$subscription_id,
			self::RETRY_STOP_META,
			[
				'failure' => (string) get_post_meta($subscription_id, '_last_payment_failure', true),
				'method'  => $attempt_method,
				'due'     => (string) get_post_meta($subscription_id, '_next_payment_date', true),
			]
		);
	}

	/**
	 * Put a due renewal attempt back when it found the subscription busy.
	 *
	 * A queued attempt is used up when its handler returns. When another
	 * request holds the renewal (a manual retry) or the subscription (a payment
	 * completing, a failure being recorded, an admin edit), nothing else brings
	 * it back, and the retries or the cycle's only automatic charge would
	 * quietly end. It runs again a couple of minutes later, unless an attempt is
	 * already queued or the subscription no longer takes automatic renewal
	 * charges. Putting a subscription on hold withdraws renewal attempts too,
	 * except a retry planned while it was on hold (a manual retry or a failure
	 * reported on hold kept the ladder going). What the holder decides
	 * meanwhile replaces it: the retry it schedules, the stop that withdraws
	 * it, or the paid renewal's next cycle. A stop recorded while this attempt
	 * was starting, too late to withdraw it, still holds: the attempt put back
	 * then charges nothing on the failed method. So does a hold that begins
	 * while it is put back, too late for the hold to withdraw it
	 * ({@see self::holdBeganSinceBusyRequeue()}). An attempt that is not put
	 * back takes its stored retry time with it.
	 *
	 * @param int $subscription_id Subscription ID.
	 * @return void
	 */
	public function requeueAttemptThatFoundBusy(int $subscription_id): void
	{
		if (
			null !== ActionScheduler::getNextPendingAction(
				ActionScheduler::HOOK_PROCESS_RENEWAL,
				[$subscription_id],
				ActionScheduler::GROUP_RENEWALS
			)
		) {
			return;
		}

		// The request holding the subscription may have just changed it.
		wp_cache_delete($subscription_id, 'posts');
		wp_cache_delete($subscription_id, 'post_meta');

		$status       = get_post_status($subscription_id);
		$on_hold_date = 'arraysubs-on-hold' === $status ? (string) get_post_meta($subscription_id, '_on_hold_date', true) : '';

		if (
			(
				!in_array($status, ['arraysubs-active', 'arraysubs-trial'], true)
				&& !('arraysubs-on-hold' === $status && $this->retryPlannedDuringHold($subscription_id, $on_hold_date))
			)
			|| arraysubs_is_waiting_cancellation($subscription_id)
			|| arraysubs_is_subscription_externally_billed($subscription_id)
		) {
			$this->forgetDroppedRetryTime($subscription_id);

			return;
		}

		$at = time() + 2 * MINUTE_IN_SECONDS;

		// Marked before it is queued: a stop that finds it queued withdraws it
		// and the mark with it. The mark keeps the hold this attempt was put
		// back during, if any, so a hold that begins meanwhile still ends it.
		update_post_meta(
			$subscription_id,
			self::BUSY_REQUEUE_META,
			[
				'at'           => $at,
				'on_hold_date' => $on_hold_date,
			]
		);

		ActionScheduler::scheduleSingle(
			ActionScheduler::HOOK_PROCESS_RENEWAL,
			$at,
			[$subscription_id],
			ActionScheduler::GROUP_RENEWALS
		);
	}

	/**
	 * Whether an on-hold subscription's next retry was planned after it was put
	 * on hold, by a manual retry or a failure reported while it was on hold. An
	 * attempt planned before the hold is one the hold withdraws.
	 *
	 * @param int    $subscription_id Subscription ID.
	 * @param string $on_hold_date    The subscription's `_on_hold_date` (UTC).
	 * @return bool
	 */
	private function retryPlannedDuringHold(int $subscription_id, string $on_hold_date): bool
	{
		if ('' === (string) get_post_meta($subscription_id, '_payment_retry_next_attempt_at', true)) {
			return false;
		}

		$held_at    = GracePolicy::timestamp($on_hold_date);
		$planned_at = GracePolicy::timestamp(get_post_meta($subscription_id, '_payment_retry_last_attempt_at', true));

		return null !== $held_at && null !== $planned_at && $planned_at >= $held_at;
	}

	/**
	 * Forget the stored time of a due retry that is used up without being put
	 * back, so no retry is assumed to come. A retry the request holding the
	 * subscription plans meanwhile lies ahead and keeps its time.
	 *
	 * @param int $subscription_id Subscription ID.
	 * @return void
	 */
	private function forgetDroppedRetryTime(int $subscription_id): void
	{
		$planned_raw = (string) get_post_meta($subscription_id, '_payment_retry_next_attempt_at', true);
		$planned_at  = '' !== $planned_raw ? strtotime($planned_raw . ' UTC') : false;

		if (false !== $planned_at && $planned_at <= time()) {
			delete_post_meta($subscription_id, '_payment_retry_next_attempt_at', $planned_raw);
		}
	}

	/**
	 * Use up the mark of the attempt put back after it found the subscription
	 * busy ({@see self::requeueAttemptThatFoundBusy()}). The first scheduled
	 * run uses it up, and it is returned only when this run is the marked
	 * attempt itself: the in-progress renewal action scheduled for the marked
	 * moment. A mark left behind after its attempt was replaced or removed (a
	 * retry scheduled since, a hold, the next cycle) says nothing about this
	 * run.
	 *
	 * @param int $subscription_id Subscription ID.
	 * @return array{at: int, on_hold_date: string}|null
	 */
	private function takeBusyRequeueMark(int $subscription_id): ?array
	{
		wp_cache_delete($subscription_id, 'post_meta');

		$mark = get_post_meta($subscription_id, self::BUSY_REQUEUE_META, true);
		if ('' === $mark || false === $mark) {
			return null;
		}

		delete_post_meta($subscription_id, self::BUSY_REQUEUE_META);

		$at = is_array($mark) ? (int) ($mark['at'] ?? 0) : 0;

		if (
			$at <= 0
			|| ! ActionScheduler::isRunningAt(
				ActionScheduler::HOOK_PROCESS_RENEWAL,
				[$subscription_id],
				ActionScheduler::GROUP_RENEWALS,
				$at
			)
		) {
			return null;
		}

		return [
			'at'           => $at,
			'on_hold_date' => (string) ($mark['on_hold_date'] ?? ''),
		];
	}

	/**
	 * Whether a hold began after the attempt was put back busy, too late for
	 * the hold to withdraw it: the subscription is on hold now and either was
	 * not on hold then, or was on an earlier hold's date (a hold records its
	 * own date only after it starts, so one beginning at that moment could
	 * look like a hold the retry was planned during). Entering on-hold
	 * withdraws renewal attempts, and such an attempt is no exception.
	 *
	 * @param int                                   $subscription_id Subscription ID.
	 * @param array{at: int, on_hold_date: string} $requeued        From {@see self::takeBusyRequeueMark()}.
	 * @return bool
	 */
	private function holdBeganSinceBusyRequeue(int $subscription_id, array $requeued): bool
	{
		// The request that held the subscription may have just changed it.
		wp_cache_delete($subscription_id, 'posts');

		if ('arraysubs-on-hold' !== get_post_status($subscription_id)) {
			return false;
		}

		$requeued_on_hold_date = (string) $requeued['on_hold_date'];

		return '' === $requeued_on_hold_date
			|| ! hash_equals($requeued_on_hold_date, (string) get_post_meta($subscription_id, '_on_hold_date', true));
	}

	/**
	 * Whether the request holding the subscription stopped the retries while
	 * the attempt put back busy was starting: the renewal attempt's own charge
	 * failed for good, at the retry limit, or with retries turned off, for the
	 * same due date, no retry is planned, and the subscription is still on the
	 * failed payment method. Asked only of the marked attempt
	 * ({@see self::takeBusyRequeueMark()}).
	 *
	 * @param int $subscription_id Subscription ID.
	 * @return bool
	 */
	private function busyRequeueWasStopped(int $subscription_id): bool
	{
		$stop    = get_post_meta($subscription_id, self::RETRY_STOP_META, true);
		$failure = (string) get_post_meta($subscription_id, '_last_payment_failure', true);
		$due     = (string) get_post_meta($subscription_id, '_next_payment_date', true);

		return is_array($stop)
			&& '' !== $failure
			&& hash_equals($failure, (string) ($stop['failure'] ?? ''))
			&& '' !== $due
			&& hash_equals($due, (string) ($stop['due'] ?? ''))
			&& '' === (string) get_post_meta($subscription_id, '_payment_retry_next_attempt_at', true)
			&& hash_equals((string) ($stop['method'] ?? ''), (string) get_post_meta($subscription_id, '_gateway_payment_method_id', true));
	}

	/**
	 * Handle failed renewal payment
	 *
	 * @param int            $subscription_id Subscription ID
	 * @param string         $error_message Error message
	 * @param \WC_Order|null $order Renewal order if created
	 * @return bool False to indicate failure
	 */
	private function handleFailure(int $subscription_id, string $error_message, $order = null): bool
	{
		$this->lastAttemptFailed = true;

		if ($order) {
			$order->update_status('failed', $error_message);
			$order->add_order_note(
				/* translators: %s: error message */
				sprintf(__('Renewal payment failed: %s', 'arraysubs'), $error_message)
			);
		}

		// Change subscription to on-hold
		wp_update_post([
			'ID' => $subscription_id,
			'post_status' => 'arraysubs-on-hold',
		]);

		// Log the failure
		update_post_meta($subscription_id, '_last_payment_failure', current_time('mysql', true));
		update_post_meta($subscription_id, '_last_payment_failure_reason', $error_message);
		delete_post_meta($subscription_id, '_renewal_failure_resolved');
		delete_post_meta($subscription_id, '_renewal_failure_resolved_at');
		delete_post_meta($subscription_id, '_renewal_failure_resolved_by');

		// Schedule next retry per gateway config
		$this->scheduleNextRetry($subscription_id);

		$gateway_slug = \get_post_meta($subscription_id, '_payment_gateway', true);

		// Trigger action for email notifications
		\do_action('arraysubs_renewal_payment_failed', $subscription_id, $order ? $order->get_id() : 0, $error_message);

		/**
		 * Fires after a payment failure on a subscription with a gateway attached.
		 * Pro uses this for gateway-specific failure logging.
		 *
		 * @param int    $subscription_id Subscription ID.
		 * @param int    $order_id        Order ID (0 if no order).
		 * @param string $error_code      Error code or message.
		 * @param string $gateway_slug    Payment gateway slug.
		 * @param string $provider_attempt Exact provider payment/attempt ID (empty for this legacy path).
		 */
		if (!empty($gateway_slug)) {
			\do_action(
				'arraysubs_gateway_payment_failed',
				$subscription_id,
				$order ? $order->get_id() : 0,
				$error_message,
				$gateway_slug,
				''
			);
		}

		return false;
	}

	/**
	 * Calculate next payment date using standard interval arithmetic.
	 *
	 * @param int $subscription_id Subscription ID
	 * @return string Next payment date in MySQL format (UTC)
	 */
	private function calculateNextPaymentDate(int $subscription_id): string
	{
		$current_next = get_post_meta($subscription_id, '_next_payment_date', true);
		$interval = (int) get_post_meta($subscription_id, '_billing_interval', true);
		$period = get_post_meta($subscription_id, '_billing_period', true);

		// Start from current next payment date
		$next_date = !empty($current_next) ? strtotime($current_next) : time();

		// Add the billing interval
		switch ($period) {
			case 'day':
				$next_date = strtotime("+{$interval} days", $next_date);
				break;
			case 'week':
				$next_date = strtotime("+{$interval} weeks", $next_date);
				break;
			case 'month':
				$next_date = strtotime("+{$interval} months", $next_date);
				break;
			case 'year':
				$next_date = strtotime("+{$interval} years", $next_date);
				break;
			default:
				$next_date = strtotime('+1 month', $next_date);
		}

		return gmdate('Y-m-d H:i:s', $next_date);
	}

	/**
	 * Check if subscription has a pending renewal order
	 *
	 * @param int $subscription_id Subscription ID
	 * @return bool True if pending renewal order exists
	 */
	private function hasPendingRenewalOrder(int $subscription_id): bool
	{
		return $this->getPendingRenewalOrder($subscription_id) instanceof \WC_Order;
	}

	/**
	 * Get the current unpaid renewal order for a subscription.
	 *
	 * "Unpaid" is decided by the order itself, not only by its status. An order
	 * that already carries a gateway transaction id or a paid date has been
	 * settled, and something else moved it back into a non-processing status —
	 * a dispute hold, an admin correction, a partial refund workflow. Reusing
	 * such an order as the next cycle's invoice is how a subscription stops
	 * billing forever with no failure, no dunning, and no email: the cycle keeps
	 * finding the same already-paid order and never mints a new one.
	 *
	 * @param int $subscription_id Subscription ID.
	 * @return \WC_Order|null Renewal order or null.
	 */
	private function getPendingRenewalOrder(int $subscription_id): ?\WC_Order
	{
		// Several candidates are fetched because the newest one may already be
		// settled; the query cannot express "unpaid" portably across HPOS and
		// the legacy post store, so the decision is made on the order object.
		$candidate_limit = 10;

		// For HPOS compatibility
		if (
			class_exists('Automattic\WooCommerce\Utilities\OrderUtil') &&
			\Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled()
		) {
			$orders = wc_get_orders([
				'limit'      => $candidate_limit,
				'status'     => ['pending', 'on-hold', 'failed'],
				'orderby'    => 'date',
				'order'      => 'DESC',
				'meta_query' => [
					'relation' => 'AND',
					[
						'key'   => '_is_renewal_order',
						'value' => 'yes',
					],
					[
						'key'   => '_subscription_id',
						'value' => $subscription_id,
					],
				],
			]);

			return $this->firstUnsettledRenewalOrder(is_array($orders) ? $orders : []);
		}

		$args = [
			'post_type'      => 'shop_order',
			'post_status'    => ['wc-pending', 'wc-on-hold', 'wc-failed'],
			'posts_per_page' => $candidate_limit,
			'orderby'        => 'date',
			'order'          => 'DESC',
			'meta_query'     => [
				'relation' => 'AND',
				[
					'key'   => '_is_renewal_order',
					'value' => 'yes',
				],
				[
					'key'   => '_subscription_id',
					'value' => $subscription_id,
				],
			],
		];

		$candidates = [];

		foreach (get_posts($args) as $post) {
			$order = wc_get_order((int) $post->ID);

			if ($order instanceof \WC_Order) {
				$candidates[] = $order;
			}
		}

		return $this->firstUnsettledRenewalOrder($candidates);
	}

	/**
	 * The newest candidate that has not already been settled.
	 *
	 * @param array<int, mixed> $candidates Candidate orders, newest first.
	 * @return \WC_Order|null
	 */
	private function firstUnsettledRenewalOrder(array $candidates): ?\WC_Order
	{
		foreach ($candidates as $order) {
			if (! $order instanceof \WC_Order) {
				continue;
			}

			if ($this->renewalOrderIsSettled($order)) {
				continue;
			}

			return $order;
		}

		return null;
	}

	/**
	 * Whether money for the subscription's current invoice is on its way.
	 *
	 * A bank debit or a card payment held for review leaves the invoice unpaid
	 * but carrying a gateway transaction, or inside a gateway settlement
	 * window. A paid invoice whose renewal processing has not run yet still
	 * owns the cycle until the paid-order replay finishes it.
	 * getPendingRenewalOrder() skips both as settled, so the cycle must not get
	 * a second invoice until that payment finishes.
	 *
	 * @param int            $subscription_id Subscription ID.
	 * @param \WC_Order|null $found           Order about to be charged, if any. When it is the
	 *                                        current invoice, the gateway resolves that
	 *                                        invoice's own payment before charging.
	 * @return bool
	 */
	private function hasSettlingRenewalPayment(int $subscription_id, ?\WC_Order $found = null): bool
	{
		// The gateway already took this invoice's own payment without it being
		// applied: charging it again, also on another gateway, would take the
		// cycle twice.
		if (
			$found instanceof \WC_Order
			&& class_exists(\ArraySubs\Features\AutomaticPayments\Services\RenewalPaySettlementGuard::class)
			&& '' !== \ArraySubs\Features\AutomaticPayments\Services\RenewalPaySettlementGuard::receivedPayment($found)
		) {
			return true;
		}

		$order_id = absint(get_post_meta($subscription_id, '_pending_renewal_order_id', true));
		if ($found instanceof \WC_Order && $found->get_id() === $order_id) {
			return false;
		}

		$order = $order_id > 0 ? wc_get_order($order_id) : null;

		if (
			!$order instanceof \WC_Order
			|| 'yes' !== (string) $order->get_meta('_is_renewal_order', true)
			|| (int) $order->get_meta('_subscription_id', true) !== $subscription_id
		) {
			return false;
		}

		// The same for the current invoice, also when it is skipped as settled
		// because the payment taken for it stands as its transaction.
		if (
			class_exists(\ArraySubs\Features\AutomaticPayments\Services\RenewalPaySettlementGuard::class)
			&& '' !== \ArraySubs\Features\AutomaticPayments\Services\RenewalPaySettlementGuard::receivedPayment($order)
		) {
			return true;
		}

		if (null !== $order->get_date_paid()) {
			if (
				$order->has_status(['refunded', 'cancelled'])
				|| 'yes' === (string) $order->get_meta('_subscription_payment_processed', true)
			) {
				return false;
			}

			$this->noteUnprocessedRenewalPayment($subscription_id, $order);

			return true;
		}

		if ($order->has_status('failed')) {
			// A retry of a failed invoice can start a bank debit that leaves the
			// order failed while the debit settles (Mollie SEPA Direct Debit).
			// The debit owns the cycle until the reconcile sweep resolves it,
			// also after its deadline: that pass deletes the deadline and clears
			// an unconfirmed transaction in the same save.
			return '' !== (string) $order->get_transaction_id()
				&& '' !== (string) $order->get_meta('_arraysubs_pending_deadline', true);
		}

		return $order->has_status(['pending', 'on-hold'])
			&& (
				'' !== (string) $order->get_transaction_id()
				|| (
					function_exists('arraysubs_is_awaiting_gateway_settlement')
					&& arraysubs_is_awaiting_gateway_settlement($subscription_id, $order)
				)
			);
	}

	/**
	 * Say once why a subscription is not charged while its paid invoice waits
	 * for renewal processing that has not run for an hour.
	 *
	 * @param int       $subscription_id Subscription ID.
	 * @param \WC_Order $order           Paid, unprocessed renewal order.
	 * @return void
	 */
	private function noteUnprocessedRenewalPayment(int $subscription_id, \WC_Order $order): void
	{
		$paid_at = $order->get_date_paid();

		if (
			!$paid_at instanceof \WC_DateTime
			|| time() - $paid_at->getTimestamp() < HOUR_IN_SECONDS
			|| (int) get_post_meta($subscription_id, '_arraysubs_unprocessed_payment_noted', true) === $order->get_id()
		) {
			return;
		}

		update_post_meta($subscription_id, '_arraysubs_unprocessed_payment_noted', $order->get_id());

		arraysubs_add_subscription_note(
			$subscription_id,
			sprintf(
				/* translators: %d: renewal order ID */
				__('Renewal order #%d is paid, but its renewal processing has not finished, so this subscription is not charged again. Billing continues once that processing completes or the order is refunded or cancelled.', 'arraysubs'),
				$order->get_id()
			),
			'private',
			0,
			[],
			'subscription'
		);
	}

	/**
	 * Whether a renewal order has already been paid at the gateway.
	 *
	 * @param \WC_Order $order Renewal order.
	 * @return bool
	 */
	private function renewalOrderIsSettled(\WC_Order $order): bool
	{
		if ('' !== (string) $order->get_transaction_id()) {
			return true;
		}

		if (null !== $order->get_date_paid()) {
			return true;
		}

		return '' !== (string) $order->get_meta('_arraysubs_renewal_settled_at', true);
	}

	/**
	 * Reload an order from its authoritative WooCommerce data store.
	 *
	 * @param int $order_id Order ID.
	 * @return \WC_Order|null Fresh order or null when it cannot be loaded.
	 */
	private function reloadOrder(int $order_id): ?\WC_Order
	{
		if ($order_id <= 0) {
			return null;
		}

		$order = wc_get_order($order_id);
		if (!$order instanceof \WC_Order) {
			return null;
		}

		try {
			$order->get_data_store()->read($order);
			$order->read_meta_data(true);
		} catch (\Throwable) {
			return null;
		}

		return $order;
	}
}
