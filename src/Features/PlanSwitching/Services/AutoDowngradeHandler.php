<?php

/**
 * Auto-Downgrade Handler
 *
 * Listens to subscription status transitions and automatically
 * switches the subscription to a fallback plan when it expires
 * or is cancelled, based on product-level and global settings.
 *
 * @package ArraySubs\Features\PlanSwitching\Services
 * @since 1.7.0
 */

namespace ArraySubs\Features\PlanSwitching\Services;

use ArraySubs\Features\AutomaticPayments\Services\BillingClockOwnership;
use ArraySubs\Features\RecurringBilling\Services\GracePolicy;
use ArraySubs\Features\RecurringBilling\Services\RenewalScheduler;
use ArraySubs\Features\RecurringBilling\Services\TrialConverter;
use ArraySubs\Supports\ActionScheduler;
use ArraySubs\Supports\GatewayMetaStore;
use ArraySubs\Supports\GatewayRemoteCancellation;

defined('ABSPATH') || exit;

/**
 * Auto-downgrade handler
 */
class AutoDowngradeHandler
{
    /**
     * Durable state for the bounded auto-downgrade retry chain.
     */
    private const RETRY_STATE_META_KEY = '_arraysubs_auto_downgrade_retry';

    /**
     * Maximum number of asynchronous attempts after the synchronous attempt.
     */
    private const MAX_RETRY_ATTEMPTS = 5;

    /**
     * Backoff delays keyed by asynchronous attempt number.
     */
    private const RETRY_DELAYS = [
        1 => MINUTE_IN_SECONDS,
        2 => 5 * MINUTE_IN_SECONDS,
        3 => 15 * MINUTE_IN_SECONDS,
        4 => HOUR_IN_SECONDS,
        5 => 6 * HOUR_IN_SECONDS,
    ];

    /**
     * Non-hook instance used for static execution helpers.
     *
     * @var self|null
     */
    private static ?self $processor = null;

    /**
     * Enable auto-loading via AbstractLoader
     *
     * @var bool
     */
    public static $loadable = true;

    /**
     * Guard flag to prevent chained auto-downgrades
     *
     * @var bool
     */
    private static bool $processing = false;

    /**
     * Check whether an auto-downgrade is currently being processed.
     *
     * @return bool
     */
    public static function isProcessing(): bool
    {
        return self::$processing;
    }

    /**
     * Constructor - Register hooks.
     *
     * @param bool $register_hooks Whether to register WordPress hooks on construction.
     */
    public function __construct(bool $register_hooks = true)
    {
        if (!$register_hooks) {
            return;
        }

        add_action('arraysubs_data_status_changed', [$this, 'onStatusChanged'], 20, 3);
        add_action(ActionScheduler::HOOK_RETRY_AUTO_DOWNGRADE, [$this, 'retryAutoDowngrade'], 10, 4);
    }

    /**
     * Get a non-hook processor instance.
     *
     * @return self
     */
    private static function getProcessor(): self
    {
        if (null === self::$processor) {
            self::$processor = new self(false);
        }

        return self::$processor;
    }

    /**
     * Handle subscription status change
     *
     * Executes synchronously on `arraysubs_data_status_changed` to avoid
     * race conditions with `ActionScheduler::unscheduleAllForSubscription()`.
     *
     * @param int    $subscription_id Subscription ID.
     * @param string $new_status      New status (e.g. 'arraysubs-expired').
     * @param string $old_status      Old status.
     */
    public function onStatusChanged(int $subscription_id, string $new_status, string $old_status): void
    {
        if (self::$processing) {
            return;
        }

        if (!self::shouldHandleLifecycleTransition($subscription_id, $new_status, $old_status)) {
            return;
        }

        $this->executeAutoDowngrade($subscription_id, $new_status, $old_status);
    }

    /**
     * Resume a fail-closed auto-downgrade after a transient failure.
     *
     * The action is metadata/lifecycle only apart from the same idempotent
     * remote recurring-billing cancellation gate used by the synchronous
     * path. It never invokes a payment operation.
     *
     * @param int    $subscription_id Subscription ID.
     * @param string $new_status      Original triggering status.
     * @param string $old_status      Original preceding status.
     * @param int    $attempt         One-based asynchronous attempt number.
     * @return void
     */
    public function retryAutoDowngrade(
        int $subscription_id,
        string $new_status,
        string $old_status,
        int $attempt
    ): void {
        $new_status = sanitize_key($new_status);
        $old_status = sanitize_key($old_status);
        $attempt    = absint($attempt);

        if (
            $subscription_id <= 0
            || $attempt < 1
            || $attempt > self::MAX_RETRY_ATTEMPTS
            || !in_array($new_status, ['arraysubs-expired', 'arraysubs-cancelled', 'arraysubs-trial-expired'], true)
        ) {
            return;
        }

        $state = $this->getRetryState($subscription_id);

        if (
            ($state['outcome'] ?? '') !== 'pending'
            || (int) ($state['scheduled_attempt'] ?? 0) !== $attempt
            || ($state['new_status'] ?? '') !== $new_status
            || ($state['old_status'] ?? '') !== $old_status
        ) {
            return;
        }

        if (!$this->isRetryContextStillConfigured($subscription_id, $new_status, $state)) {
            $this->finishRetryState($subscription_id, 'abandoned', 'configuration_changed');
            if ('arraysubs-trial-expired' === $new_status) {
                self::rearmTrialEndCharge($subscription_id);
            }
            return;
        }

        $this->executeAutoDowngrade($subscription_id, $new_status, $old_status, $attempt, $state);
    }

    /**
     * Determine whether a lifecycle transition qualifies for auto-downgrade.
     *
     * @param int    $subscription_id Subscription ID.
     * @param string $new_status      New status.
     * @param string $old_status      Old status.
     * @return bool
     */
    public static function shouldHandleLifecycleTransition(int $subscription_id, string $new_status, string $old_status): bool
    {
        $timing = (string) arraysubs_get_setting('plan_switching.auto_downgrade_timing', 'on_expire');

        switch ($timing) {
            case 'on_expire':
                if ($new_status !== 'arraysubs-expired') {
                    return false;
                }
                break;

            case 'on_cancel':
                if (!self::isEligibleCancellationTransition($subscription_id, $new_status, $old_status)) {
                    return false;
                }
                break;

            case 'on_trial_expire':
            default:
                return false;
        }

        // Skip if retention offer was accepted during cancellation
        if ($new_status === 'arraysubs-cancelled') {
            $retention_accepted = get_post_meta($subscription_id, '_retention_offer_accepted', true);
            if ($retention_accepted) {
                return false;
            }
        }

        // Verify a valid target product is configured
        $target_product_id = self::getTargetProductId($subscription_id);
        if (!$target_product_id) {
            return false;
        }

        return true;
    }

    /**
     * Determine whether trial conversion should trigger auto-downgrade.
     *
     * @param int $subscription_id Subscription ID.
     * @return bool
     */
    public static function shouldHandleTrialConversion(int $subscription_id): bool
    {
        $timing = (string) arraysubs_get_setting('plan_switching.auto_downgrade_timing', 'on_expire');

        if ($timing !== 'on_trial_expire') {
            return false;
        }

        return self::getTargetProductId($subscription_id) > 0;
    }

    /**
     * Whether this trial ends by changing to its downgrade plan instead of
     * being charged for the plan it is trialling.
     *
     * The single answer every billing, email and sweep path consults, read
     * fresh so callers that hold the subscription lock see current state. It
     * is false whenever something else owns the trial's end, so that path
     * keeps billing or cancelling as usual:
     * - a cancellation scheduled for the period end cancels the trial;
     * - a pending plan switch is billed at the trial-end renewal;
     * - a provider that owns the billing clock (PayPal, Paddle) charges on
     *   its own, which no local gate can stop;
     * - box and bundle items follow the subscription that bills them;
     * - a missing or unusable target would leave the trial with nothing to
     *   become, as would a downgrade whose retries are exhausted;
     * - a trial already converted or downgraded has no end left to decide.
     *
     * A paused trial is answered as the trial it returns to when
     * $as_paused_trial is set, for displays only: billing never acts on it.
     *
     * @param int  $subscription_id Subscription ID.
     * @param bool $as_paused_trial Treat a paused trial as the trial it resumes as.
     * @return bool
     */
    public static function trialEndsWithDowngrade(int $subscription_id, bool $as_paused_trial = false): bool
    {
        $status = $subscription_id > 0 ? get_post_status($subscription_id) : '';
        $paused_trial = $as_paused_trial
            && 'arraysubs-paused' === $status
            && 'arraysubs-trial' === (string) get_post_meta($subscription_id, '_pre_pause_status', true);

        if ('arraysubs-trial' !== $status && !$paused_trial) {
            return false;
        }

        if ('' !== TrialConverter::trialEndOutcome($subscription_id)) {
            return false;
        }

        // A downgrade waiting for its retry owns the end even when a
        // half-finished run already switched the product to the target.
        $retry_pending = self::isTrialExpiryRetryPending($subscription_id);

        if (!$retry_pending && !self::shouldHandleTrialConversion($subscription_id)) {
            return false;
        }

        // A payment already started for the trial-end invoice owns the trial's
        // end: its completion or settlement paths must stay open.
        if (self::hasTrialEndPaymentInFlight($subscription_id)) {
            return false;
        }

        if ($retry_pending) {
            return true;
        }

        if (
            arraysubs_is_waiting_cancellation($subscription_id)
            || null !== arraysubs_get_pending_switch($subscription_id)
            || arraysubs_is_subscription_externally_billed($subscription_id)
            || BillingClockOwnership::forSubscription($subscription_id)
        ) {
            return false;
        }

        $state = get_post_meta($subscription_id, self::RETRY_STATE_META_KEY, true);
        if (
            is_array($state)
            && 'exhausted' === ($state['outcome'] ?? '')
            && 'arraysubs-trial-expired' === ($state['new_status'] ?? '')
        ) {
            return false;
        }

        return self::isValidTarget(wc_get_product(self::getTargetProductId($subscription_id)), false);
    }

    /**
     * Finish a trial-expiry downgrade that recorded the trial's end and then
     * stopped before activating the new plan (its retries exhausted).
     *
     * Such a subscription is still a Trial on the target product, so neither
     * the downgrade predicate (the target has no target of its own) nor End
     * Trial (the end is recorded) could otherwise move it on. Called by the
     * daily sweep and End Trial.
     *
     * @param int $subscription_id Subscription ID.
     * @return bool True when the downgrade completed now.
     */
    public static function resumeTrialExpiry(int $subscription_id): bool
    {
        if (
            self::$processing
            || 'arraysubs-trial' !== get_post_status($subscription_id)
            || 0 !== strpos(TrialConverter::trialEndOutcome($subscription_id), 'downgraded:')
        ) {
            return false;
        }

        $state = get_post_meta($subscription_id, self::RETRY_STATE_META_KEY, true);

        if (
            !is_array($state)
            || 'arraysubs-trial-expired' !== ($state['new_status'] ?? '')
            || 'pending' === ($state['outcome'] ?? '')
            || absint($state['target_product_id'] ?? 0) !== self::getCurrentProductId($subscription_id)
        ) {
            return false;
        }

        return self::getProcessor()->executeAutoDowngrade(
            $subscription_id,
            'arraysubs-trial-expired',
            'arraysubs-trial',
            0,
            $state
        );
    }

    /**
     * Whether a trial-expiry downgrade attempt is waiting for its retry.
     *
     * @param int $subscription_id Subscription ID.
     * @return bool
     */
    public static function isTrialExpiryRetryPending(int $subscription_id): bool
    {
        $state = get_post_meta($subscription_id, self::RETRY_STATE_META_KEY, true);

        return is_array($state)
            && 'pending' === ($state['outcome'] ?? '')
            && 'arraysubs-trial-expired' === ($state['new_status'] ?? '');
    }

    /**
     * Process a trial-expiry auto-downgrade before the subscription is converted
     * to the regular paid plan.
     *
     * @param int $subscription_id Subscription ID.
     * @return bool True when the auto-downgrade completed successfully.
     */
    public static function processTrialExpiry(int $subscription_id): bool
    {
        if (self::$processing || !self::shouldHandleTrialConversion($subscription_id)) {
            return false;
        }

        return self::getProcessor()->executeAutoDowngrade(
            $subscription_id,
            'arraysubs-trial-expired',
            'arraysubs-trial'
        );
    }

    /**
     * Determine whether lifecycle emails should be suppressed because the
     * subscription will immediately auto-downgrade.
     *
     * A trial moving to Active is never predicted here: the downgrade moves
     * it while isProcessing() is true, which callers check alongside, and
     * any other Trial to Active move is a real conversion to the paid plan.
     *
     * @param int    $subscription_id Subscription ID.
     * @param string $new_status      New status.
     * @param string $old_status      Old status.
     * @return bool
     */
    public static function shouldSuppressLifecycleEmail(int $subscription_id, string $new_status, string $old_status): bool
    {
        return self::shouldHandleLifecycleTransition($subscription_id, $new_status, $old_status);
    }

    /**
     * Determine whether a cancellation transition is eligible for auto-downgrade.
     *
     * Immediate cancellations are excluded because the feature targets the
     * grace-period and overdue-cancellation paths.
     *
     * @param int    $subscription_id Subscription ID.
     * @param string $new_status      New status.
     * @param string $old_status      Old status.
     * @return bool
     */
    private static function isEligibleCancellationTransition(int $subscription_id, string $new_status, string $old_status): bool
    {
        if ($new_status !== 'arraysubs-cancelled') {
            return false;
        }

        $cancellation_type = (string) get_post_meta($subscription_id, '_cancellation_type', true);

        if ($cancellation_type === 'immediate') {
            return false;
        }

        if ($old_status === 'arraysubs-on-hold') {
            return true;
        }

        return $cancellation_type === 'end_of_period';
    }

    /**
     * Execute the auto-downgrade
     *
     * @param int    $subscription_id Subscription ID.
     * @param string $new_status      New status that triggered the downgrade.
     * @param string $old_status      Previous status.
     * @param int    $attempt         Current asynchronous attempt, or zero for synchronous execution.
     * @param array  $retry_state     Persisted retry state supplied by the scheduled handler.
     * @return bool True when the downgrade completed successfully.
     */
    private function executeAutoDowngrade(
        int $subscription_id,
        string $new_status,
        string $old_status,
        int $attempt = 0,
        array $retry_state = []
    ): bool {
        self::$processing = true;

        if (!ActionScheduler::acquireLock(ActionScheduler::HOOK_SUBSCRIPTION_MUTATION, [$subscription_id])) {
            $captured_gateway_slug = sanitize_key(
                (string) get_post_meta($subscription_id, '_payment_gateway', true)
            );
            $this->armNextRetry(
                $subscription_id,
                $new_status,
                $old_status,
                $attempt,
                [
                    'target_product_id' => self::getTargetProductId($subscription_id),
                    'old_product_id'    => self::getCurrentProductId($subscription_id),
                    'old_trial_length'  => (string) get_post_meta($subscription_id, '_trial_length', true),
                    'gateway_slug'      => $captured_gateway_slug,
                    'remote_binding'    => GatewayRemoteCancellation::getRemoteBinding(
                        $subscription_id,
                        $captured_gateway_slug
                    ),
                    'detach_context'    => GatewayMetaStore::captureDetachContext($subscription_id),
                ],
                'lock_wait'
            );
            self::$processing = false;
            return false;
        }

        try {
            if (empty($retry_state)) {
                $candidate_state = $this->getRetryState($subscription_id);

                if (
                    ($candidate_state['outcome'] ?? '') === 'pending'
                    && ($candidate_state['new_status'] ?? '') === sanitize_key($new_status)
                    && ($candidate_state['old_status'] ?? '') === sanitize_key($old_status)
                ) {
                    $retry_state = $candidate_state;
                }
            }

            $configured_target_id = self::getTargetProductId($subscription_id);
            $persisted_target_id  = absint($retry_state['target_product_id'] ?? 0);
            $current_product_id   = self::getCurrentProductId($subscription_id);
            $target_product_id    = $configured_target_id;

            // A previous attempt can complete the plan mutation and then fail
            // while finalizing local lifecycle state. Retain the original
            // target so a retry completes that operation rather than applying
            // the target plan's own downgrade setting.
            if (
                $persisted_target_id > 0
                && ($configured_target_id === $persisted_target_id || $current_product_id === $persisted_target_id)
            ) {
                $target_product_id = $persisted_target_id;
            }

            if (!$target_product_id) {
                $this->finishRetryState($subscription_id, 'abandoned', 'target_missing');
                if ('arraysubs-trial-expired' === $new_status) {
                    self::rearmTrialEndCharge($subscription_id);
                }
                return false;
            }

            // The sweep, the charge leg and retries decide outside this lock,
            // and a paid trial-end renewal, a scheduled cancellation or a plan
            // switch may have committed since. A run that already switched
            // the plan is finishing its own work, so only a fresh one stops.
            if ('arraysubs-trial-expired' === $new_status) {
                // A trial the payment path or End Trial already converted is
                // never downgraded, even by a run that switched the plan.
                $outcome     = TrialConverter::trialEndOutcome($subscription_id);
                $stop_reason = '' !== $outcome && 0 !== strpos($outcome, 'downgraded:') ? 'trial_already_ended' : '';

                if ('' === $stop_reason && $current_product_id !== $target_product_id) {
                    $stop_reason = $this->trialExpiryStopReason($subscription_id);
                }

                if ('' !== $stop_reason) {
                    $this->finishRetryState($subscription_id, 'abandoned', $stop_reason);
                    // Only a plan switch leaves a renewal to bill; a payment in
                    // flight or a scheduled cancellation owns the end itself.
                    if ('pending_switch' === $stop_reason) {
                        self::rearmTrialEndCharge($subscription_id);
                    }
                    return false;
                }
            }

            $target_product = wc_get_product($target_product_id);

            // A plan change consumes no stock, so a trial-expiry downgrade
            // does not depend on it; other timings keep their stock check.
            if (!self::isValidTarget($target_product, 'arraysubs-trial-expired' !== $new_status)) {
                arraysubs_add_subscription_note(
                    $subscription_id,
                    __('Auto-downgrade skipped: target product is unavailable or invalid.', 'arraysubs'),
                    'private',
                    0,
                    [],
                    'subscription'
                );
                $this->finishRetryState($subscription_id, 'abandoned', 'target_invalid');
                if ('arraysubs-trial-expired' === $new_status) {
                    self::rearmTrialEndCharge($subscription_id);
                }
                return false;
            }

            $old_product_id = absint($retry_state['old_product_id'] ?? 0) ?: $current_product_id;
            $old_product = wc_get_product($old_product_id);
            $old_trial_length = array_key_exists('old_trial_length', $retry_state)
                ? (string) $retry_state['old_trial_length']
                : (string) get_post_meta($subscription_id, '_trial_length', true);
            $gateway_slug = sanitize_key(
                (string) get_post_meta($subscription_id, '_payment_gateway', true)
            );
            $remote_binding = GatewayRemoteCancellation::getRemoteBinding(
                $subscription_id,
                $gateway_slug
            );
            $detach_context = GatewayMetaStore::captureDetachContext($subscription_id);

            $retry_state = array_merge(
                $retry_state,
                [
                    'target_product_id' => $target_product_id,
                    'old_product_id'    => $old_product_id,
                    'old_trial_length'  => $old_trial_length,
                    'gateway_slug'      => sanitize_key((string) ($retry_state['gateway_slug'] ?? $gateway_slug)),
                    'remote_binding'    => is_array($retry_state['remote_binding'] ?? null)
                        ? $retry_state['remote_binding']
                        : $remote_binding,
                    'detach_context'    => is_array($retry_state['detach_context'] ?? null)
                        ? $retry_state['detach_context']
                        : $detach_context,
                ]
            );
            if (!$this->armNextRetry(
                $subscription_id,
                $new_status,
                $old_status,
                $attempt,
                $retry_state,
                'remote_cancellation'
            )) {
                arraysubs_add_subscription_note(
                    $subscription_id,
                    __('Auto-downgrade paused before any mutation because its recovery action could not be queued.', 'arraysubs'),
                    'private',
                    0,
                    [],
                    'subscription'
                );
                return false;
            }

            // The remote cancellation still needs the locally stored provider
            // IDs, so it must succeed before detach. Capture the slug
            // explicitly; both this proof and the detach below gate every
            // pending-order, plan, trial, and lifecycle mutation.
            $remote_already_satisfied = !empty($retry_state['remote_cancellation_satisfied'])
                && GatewayMetaStore::matchesDetachProgress(
                    $subscription_id,
                    (array) $retry_state['detach_context']
                );

            if (
                !$remote_already_satisfied
                && ! $this->cancelGatewaySubscription(
                    $subscription_id,
                    (string) $retry_state['gateway_slug'],
                    $new_status,
                    $old_status,
                    (array) $retry_state['remote_binding']
                )
            ) {
                arraysubs_add_subscription_note(
                    $subscription_id,
                    __('Auto-downgrade paused because remote automatic billing could not be confirmed as cancelled. No local payment identifiers, pending renewal order, plan, trial, or lifecycle data were changed.', 'arraysubs'),
                    'private',
                    0,
                    [],
                    'subscription'
                );
                $this->recordRetryFailure($subscription_id, $attempt, 'remote_cancellation_failed');
                return false;
            }

            $retry_state['remote_cancellation_satisfied'] = true;
            if (!$this->setRetryStateValues(
                $subscription_id,
                ['remote_cancellation_satisfied' => true]
            )) {
                $this->recordRetryFailure($subscription_id, $attempt, 'remote_outcome_persistence_failed');
                return false;
            }

            if (
                !GatewayRemoteCancellation::remoteBindingMatches(
                    $subscription_id,
                    (array) $retry_state['remote_binding'],
                    (string) $retry_state['gateway_slug']
                )
                && !GatewayMetaStore::matchesDetachProgress(
                    $subscription_id,
                    (array) $retry_state['detach_context']
                )
            ) {
                $this->finishRetryState($subscription_id, 'abandoned', 'remote_binding_changed');
                if ('arraysubs-trial-expired' === $new_status) {
                    self::rearmTrialEndCharge($subscription_id);
                }
                return false;
            }

            $this->updateRetryPhase($subscription_id, 'gateway_detach');

            if (!$this->detachAutomaticPaymentContext($subscription_id)) {
                arraysubs_add_subscription_note(
                    $subscription_id,
                    __('Auto-downgrade paused because automatic payment metadata could not be detached. No local plan or lifecycle changes were applied.', 'arraysubs'),
                    'private',
                    0,
                    [],
                    'subscription'
                );
                $this->recordRetryFailure($subscription_id, $attempt, 'gateway_detach_failed');
                return false;
            }

            $this->updateRetryPhase($subscription_id, 'plan_switch');

            // Cancel any stale unpaid renewal invoice from the previous plan.
            $this->cancelPendingRenewalOrder($subscription_id);

            $existing_target_subscription_id = $this->findExistingTargetSubscription($subscription_id, $target_product_id);

            if ($existing_target_subscription_id > 0) {
                $this->reuseExistingTargetSubscription(
                    $subscription_id,
                    $existing_target_subscription_id,
                    $target_product,
                    $new_status
                );

                $this->finishRetryState($subscription_id, 'completed', 'existing_target_reused');
                return true;
            }

            if (self::getCurrentProductId($subscription_id) !== $target_product_id) {
                // Build minimal proration data for updateSubscriptionProduct.
                $proration = $this->buildProrationData($target_product, $subscription_id);

                $result = PlanManager::updateSubscriptionProduct(
                    $subscription_id,
                    $target_product_id,
                    $proration,
                    1
                );

                if (is_wp_error($result)) {
                    arraysubs_add_subscription_note(
                        $subscription_id,
                        sprintf(
                            /* translators: %s: error message */
                            __('Auto-downgrade failed: %s', 'arraysubs'),
                            $result->get_error_message()
                        ),
                        'private',
                        0,
                        [],
                        'subscription'
                    );
                    $this->recordRetryFailure($subscription_id, $attempt, 'plan_switch_failed');
                    return false;
                }
            }

            $this->applyTargetPlanTerms($subscription_id, $target_product);

            $this->updateRetryPhase($subscription_id, 'lifecycle_finalize');

            if ($new_status === 'arraysubs-trial-expired') {
                $this->clearTrialState($subscription_id);
            } else {
                $this->recordTrialEndedByDowngrade($subscription_id);
            }

            // Clear stale cancellation state before reactivating the subscription.
            // A trial-expiry run started with no cancellation scheduled (its
            // in-lock guard), so one present now was made since and is kept.
            $keep_cancellation = 'arraysubs-trial-expired' === $new_status
                && arraysubs_is_waiting_cancellation($subscription_id);

            if (!$this->clearEndedStateMeta($subscription_id, $keep_cancellation)) {
                $this->recordRetryFailure($subscription_id, $attempt, 'lifecycle_meta_failed');
                return false;
            }

            // Reactivate the subscription
            $status_result = wp_update_post(
                [
                    'ID'          => $subscription_id,
                    'post_status' => 'arraysubs-active',
                ],
                true
            );

            if (is_wp_error($status_result) || !$status_result) {
                $this->recordRetryFailure($subscription_id, $attempt, 'status_update_failed');
                return false;
            }

            // Schedule renewal for the new plan
            if (!$this->scheduleNewRenewal($subscription_id, $target_product)) {
                $this->recordRetryFailure($subscription_id, $attempt, 'renewal_schedule_failed');
                return false;
            }

            // Add subscription notes
            $old_name = $old_product
                ? arraysubs_get_subscription_product_name($old_product)
                : '#' . $old_product_id;
            $new_name = arraysubs_get_subscription_product_name($target_product);
            $reason   = $this->getReasonLabel($new_status);
            $audit_changes = $this->buildAutoDowngradeAuditChanges(
                $old_product_id,
                $target_product_id,
                $old_status,
                'arraysubs-active',
                $old_trial_length,
                (string) get_post_meta($subscription_id, '_trial_length', true)
            );

            arraysubs_add_subscription_note(
                $subscription_id,
                sprintf(
                    /* translators: %s: new plan name */
                    __('Your subscription has been automatically changed to %s.', 'arraysubs'),
                    $new_name
                ),
                'customer',
                0,
                [],
                'subscription'
            );

            arraysubs_add_subscription_note(
                $subscription_id,
                sprintf(
                    /* translators: 1: old plan name, 2: new plan name, 3: reason */
                    __('Auto-downgraded from %1$s to %2$s due to %3$s.', 'arraysubs'),
                    $old_name,
                    $new_name,
                    $reason
                ),
                'private',
                0,
                $audit_changes,
                'subscription',
                'auto_downgrade'
            );

            // Fire email action
            do_action(
                'arraysubs_auto_downgrade_completed',
                $subscription_id,
                $old_product_id,
                $target_product_id
            );

            $this->finishRetryState($subscription_id, 'completed', 'downgrade_completed');
            return true;
        } finally {
            ActionScheduler::releaseLock(ActionScheduler::HOOK_SUBSCRIPTION_MUTATION, [$subscription_id]);
            self::$processing = false;
        }
    }

    /**
     * Get the auto-downgrade target product ID for a subscription
     *
     * Looks up `_arraysubs_auto_downgrade_product` on the subscription's
     * current product (variation first, then parent).
     *
     * @param int $subscription_id Subscription ID.
     * @return int Target product ID, or 0 if not configured.
     */
    public static function getTargetProductId(int $subscription_id): int
    {
        return self::getProductTargetProductId(
            absint(get_post_meta($subscription_id, '_product_id', true)),
            absint(get_post_meta($subscription_id, '_variation_id', true))
        );
    }

    /**
     * Get the auto-downgrade target configured on a product or variation.
     *
     * Shared by the subscription lookup above and the checkout display, so a
     * cart can never promise a different target than the downgrade uses.
     *
     * @param int $product_id   Parent product ID.
     * @param int $variation_id Variation ID, or 0.
     * @return int Target product ID, or 0 if not configured.
     */
    public static function getProductTargetProductId(int $product_id, int $variation_id = 0): int
    {
        $current_product_id = $variation_id ?: $product_id;

        if (!$current_product_id) {
            return 0;
        }

        $target = absint(get_post_meta($current_product_id, '_arraysubs_auto_downgrade_product', true));

        // If no target on variation, check the parent product
        if (!$target && $product_id && $product_id !== $current_product_id) {
            $target = absint(get_post_meta($product_id, '_arraysubs_auto_downgrade_product', true));
        }

        // Prevent self-downgrade loop
        if ($target === $current_product_id) {
            return 0;
        }

        return $target;
    }

    /**
     * The plan a product's trial changes to when it ends, before a
     * subscription exists (product page, cart, checkout).
     *
     * Mirrors trialEndsWithDowngrade() for what can be known before purchase:
     * the trial-expiry timing, a usable target (stock is not required), and a
     * payment method able to honour it. PayPal and Paddle bill the trial end
     * themselves; checkout hides them for such carts, so the downgrade only
     * fails to apply in a store where every enabled payment method is one of
     * them. Callers check that the product has a trial.
     *
     * @param int $product_id   Parent product ID.
     * @param int $variation_id Variation ID, or 0.
     * @return \WC_Product|null Target product, or null when the trial is charged as usual.
     */
    public static function productTrialDowngradeTarget(int $product_id, int $variation_id = 0): ?\WC_Product
    {
        $timing = (string) arraysubs_get_setting('plan_switching.auto_downgrade_timing', 'on_expire');

        if ('on_trial_expire' !== $timing) {
            return null;
        }

        // A trial that starts without a payment method has no gateway, so
        // ArraySubs owns its clock whatever gateways the store offers.
        if (
            (!self::storeCanHonourTrialDowngrade() || self::checkoutOffersOnlyClockOwners())
            && !self::trialStartsWithoutPayment($product_id, $variation_id)
        ) {
            return null;
        }

        $target = wc_get_product(self::getProductTargetProductId($product_id, $variation_id));

        return self::isValidTarget($target, false) ? $target : null;
    }

    /**
     * Set while this class reads checkout gateways or cart payment state, so
     * the filters those reads run (which ask productTrialDowngradeTarget()
     * again) answer from settings alone instead of recursing.
     *
     * @var bool
     */
    private static bool $readingCheckout = false;

    /**
     * Whether this class is reading checkout gateways or cart payment state
     * right now (answers given meanwhile come from settings alone).
     *
     * @return bool
     */
    public static function isReadingCheckout(): bool
    {
        return self::$readingCheckout;
    }

    /**
     * Whether the payment methods checkout would offer this request are all
     * ones that bill the trial end themselves (PayPal, Paddle), after every
     * availability filter (a gateway can drop out after the downgrade hiding
     * ran, and the safety net then restores the clock owners).
     *
     * @return bool
     */
    private static function checkoutOffersOnlyClockOwners(): bool
    {
        static $only = null;

        if (self::$readingCheckout || !function_exists('WC') || !WC() || !WC()->payment_gateways()) {
            return false;
        }

        if (null !== $only) {
            return $only;
        }

        self::$readingCheckout = true;

        try {
            $gateways = (array) WC()->payment_gateways()->get_available_payment_gateways();
        } catch (\Throwable $error) {
            $gateways = [];
        } finally {
            self::$readingCheckout = false;
        }

        if (empty($gateways)) {
            return $only = false;
        }

        foreach ($gateways as $gateway) {
            if (!BillingClockOwnership::forGateway($gateway)) {
                return $only = false;
            }
        }

        return $only = true;
    }

    /**
     * Whether at least one enabled payment method lets ArraySubs own the
     * billing clock, so a trial can end with a downgrade instead of a charge.
     *
     * Reads the registered gateways directly (no availability filters), so it
     * is safe to call from a woocommerce_available_payment_gateways callback.
     *
     * @return bool
     */
    public static function storeCanHonourTrialDowngrade(): bool
    {
        static $can = null;

        if (null !== $can) {
            return $can;
        }

        if (!function_exists('WC') || !WC()->payment_gateways()) {
            return $can = true;
        }

        // Cash on delivery is never offered for subscription carts, and a
        // gateway that is enabled but unavailable (missing keys, currency)
        // never reaches checkout, so neither counts.
        $usable = array_filter(
            (array) WC()->payment_gateways()->payment_gateways(),
            static function ($gateway): bool {
                if (!is_object($gateway) || 'yes' !== ($gateway->enabled ?? 'no') || 'cod' === ($gateway->id ?? '')) {
                    return false;
                }

                try {
                    return !method_exists($gateway, 'is_available') || (bool) $gateway->is_available();
                } catch (\Throwable $error) {
                    return false;
                }
            }
        );

        foreach ($usable as $gateway) {
            if (!BillingClockOwnership::forGateway($gateway)) {
                return $can = true;
            }
        }

        // No usable gateway at all: checkout cannot collect a payment method,
        // so a trial can only start without one.
        return $can = empty($usable);
    }

    /**
     * Whether a product's trial starts without a payment method: no signup
     * fee to pay and the store does not require a method for trials.
     *
     * @param int $product_id   Parent product ID.
     * @param int $variation_id Variation ID, or 0.
     * @return bool
     */
    private static function trialStartsWithoutPayment(int $product_id, int $variation_id = 0): bool
    {
        if (function_exists('arraysubs_trial_requires_payment_method') && arraysubs_trial_requires_payment_method()) {
            return false;
        }

        $data = function_exists('arraysubs_get_product_subscription_data')
            ? arraysubs_get_product_subscription_data($variation_id ?: $product_id)
            : null;

        if (!is_array($data) || (float) ($data['signup_fee'] ?? 0) > 0) {
            return false;
        }

        // Another line in the cart that needs paying brings a gateway with it.
        if (self::$readingCheckout || !function_exists('WC') || !WC() || !WC()->cart || WC()->cart->is_empty()) {
            return true;
        }

        self::$readingCheckout = true;

        try {
            return !WC()->cart->needs_payment();
        } catch (\Throwable $error) {
            return true;
        } finally {
            self::$readingCheckout = false;
        }
    }

    /**
     * Whether a trial-expiry downgrade would end this trial by expiring it in
     * favour of a subscription the customer already has on the target plan.
     *
     * @param int $subscription_id Subscription ID.
     * @return bool
     */
    public static function wouldReuseExistingTarget(int $subscription_id): bool
    {
        $target_id = self::getTargetProductId($subscription_id);

        return $target_id > 0 && self::getProcessor()->findExistingTargetSubscription($subscription_id, $target_id) > 0;
    }

    /**
     * The plan a trial changes to when it ends, for display, or null when it
     * is charged as usual.
     *
     * @param int  $subscription_id Subscription ID.
     * @param bool $as_paused_trial Answer for a paused trial as the trial it resumes as.
     * @return \WC_Product|null
     */
    public static function trialDowngradeTarget(int $subscription_id, bool $as_paused_trial = false): ?\WC_Product
    {
        $ends_with_downgrade = $as_paused_trial && 'arraysubs-paused' === get_post_status($subscription_id)
            ? self::trialEndsWithDowngrade($subscription_id, true)
            : arraysubs_trial_ends_with_downgrade($subscription_id);

        if (!$ends_with_downgrade) {
            return null;
        }

        $target = wc_get_product(self::getTargetProductId($subscription_id));

        return $target instanceof \WC_Product ? $target : null;
    }

    /**
     * Why a configured trial-expiry downgrade can no longer replace the
     * trial-end charge, for notes and the notice record.
     *
     * @param int $subscription_id Subscription ID.
     * @return string 'timing_changed', 'target_removed', 'target_unavailable',
     *                'retries_exhausted', or '' when nothing in the downgrade
     *                configuration stops it.
     */
    public static function trialDowngradeUnavailableReason(int $subscription_id): string
    {
        if ('on_trial_expire' !== (string) arraysubs_get_setting('plan_switching.auto_downgrade_timing', 'on_expire')) {
            return 'timing_changed';
        }

        $target_id = self::getTargetProductId($subscription_id);
        if ($target_id <= 0) {
            return 'target_removed';
        }

        if (!self::isValidTarget(wc_get_product($target_id), false)) {
            return 'target_unavailable';
        }

        $state = get_post_meta($subscription_id, self::RETRY_STATE_META_KEY, true);
        if (
            is_array($state)
            && 'exhausted' === ($state['outcome'] ?? '')
            && 'arraysubs-trial-expired' === ($state['new_status'] ?? '')
        ) {
            return 'retries_exhausted';
        }

        return '';
    }

    /**
     * Get the current effective product ID for the subscription
     *
     * @param int $subscription_id Subscription ID.
     * @return int
     */
    private static function getCurrentProductId(int $subscription_id): int
    {
        $variation_id = absint(get_post_meta($subscription_id, '_variation_id', true));
        if ($variation_id) {
            return $variation_id;
        }

        return absint(get_post_meta($subscription_id, '_product_id', true));
    }

    /**
     * Validate that the target product is a usable subscription product
     *
     * @param \WC_Product|false|null $product       Product object.
     * @param bool                   $require_stock Whether the target must be in stock.
     * @return bool
     */
    private static function isValidTarget($product, bool $require_stock = true): bool
    {
        if (!$product || !($product instanceof \WC_Product)) {
            return false;
        }

        // Must be published
        if ($product->get_status() !== 'publish') {
            return false;
        }

        // Must be a subscription product
        $is_subscription = get_post_meta($product->get_id(), '_is_subscription', true);
        if ($is_subscription !== 'yes') {
            return false;
        }

        // Must not be out of stock.
        if ($require_stock && method_exists($product, 'is_in_stock') && !$product->is_in_stock()) {
            return false;
        }

        return true;
    }

    /**
     * Cancel the stale pending renewal order left by the previous plan, if any.
     *
     * @param int $subscription_id Subscription ID.
     * @return void
     */
    private function cancelPendingRenewalOrder(int $subscription_id): void
    {
        $pending_order_id = (int) get_post_meta($subscription_id, '_pending_renewal_order_id', true);

        if ($pending_order_id > 0) {
            $order = wc_get_order($pending_order_id);

            if ($order && $order->has_status(['pending', 'on-hold', 'failed'])) {
                $order->update_status(
                    'cancelled',
                    __('Pending renewal invoice cancelled after automatic plan downgrade.', 'arraysubs')
                );
            }
        }

        delete_post_meta($subscription_id, '_pending_renewal_order_id');
    }

    /**
     * Why a fresh trial-expiry downgrade must not run now, read under the lock.
     *
     * @param int $subscription_id Subscription ID.
     * @return string Abandon reason, or an empty string when it may run.
     */
    private function trialExpiryStopReason(int $subscription_id): string
    {
        clean_post_cache($subscription_id);
        wp_cache_delete($subscription_id, 'post_meta');

        if (
            'arraysubs-trial' !== get_post_status($subscription_id)
            || '' !== TrialConverter::trialEndOutcome($subscription_id)
        ) {
            return 'trial_already_ended';
        }

        if (arraysubs_is_waiting_cancellation($subscription_id)) {
            return 'cancellation_scheduled';
        }

        if (null !== arraysubs_get_pending_switch($subscription_id)) {
            return 'pending_switch';
        }

        // The daily sweep tries again once that payment either lands, which
        // activates the trial, or fails, which leaves nothing to wait for.
        return self::hasTrialEndPaymentInFlight($subscription_id) ? 'payment_in_flight' : '';
    }

    /**
     * Whether the trial-end invoice carries a payment that may still land.
     *
     * Only an invoice raised before the downgrade gate applied can be in this
     * state: a payment applied but not yet processed, a gateway transaction
     * that has not settled, or a bank debit still settling after a retry.
     *
     * @param int $subscription_id Subscription ID.
     * @return bool
     */
    public static function hasTrialEndPaymentInFlight(int $subscription_id): bool
    {
        $order_id = absint(get_post_meta($subscription_id, '_pending_renewal_order_id', true));
        $order    = $order_id > 0 ? wc_get_order($order_id) : null;
        $order    = $order instanceof \WC_Order ? $order : null;

        if (function_exists('arraysubs_is_awaiting_gateway_settlement')
            && arraysubs_is_awaiting_gateway_settlement($subscription_id, $order)
        ) {
            return true;
        }

        if (
            null === $order
            || 'yes' !== (string) $order->get_meta('_is_renewal_order', true)
            || (int) $order->get_meta('_subscription_id', true) !== $subscription_id
            || $order->has_status(['cancelled', 'refunded'])
        ) {
            return false;
        }

        if (
            class_exists(\ArraySubs\Features\AutomaticPayments\Services\RenewalPaySettlementGuard::class)
            && \ArraySubs\Features\AutomaticPayments\Services\RenewalPaySettlementGuard::isSettling($order)
        ) {
            return true;
        }

        // A charge whose outcome was never learned may have succeeded: the
        // retry's pre-charge verification or the gateway reconcile decides.
        if (
            class_exists(\ArraySubs\Features\AutomaticPayments\Services\ChargeAttemptGuard::class)
            && \ArraySubs\Features\AutomaticPayments\Services\ChargeAttemptGuard::requireReconcileBeforeRetry($order)
        ) {
            return true;
        }

        if ($order->has_status('failed')) {
            return '' !== (string) $order->get_transaction_id()
                && '' !== (string) $order->get_meta('_arraysubs_pending_deadline', true);
        }

        return null !== $order->get_date_paid() || '' !== (string) $order->get_transaction_id();
    }

    /**
     * Clear stale cancellation and failure state when the downgraded subscription
     * is returned to active service.
     *
     * @param int $subscription_id Subscription ID.
     * @return bool True when gateway-owned state was cleared.
     */
    private function clearEndedStateMeta(int $subscription_id, bool $keep_cancellation = false): bool
    {
        $meta_result = GatewayMetaStore::delete($subscription_id, ['_cancellation_source']);

        if (is_wp_error($meta_result) && !GatewayMetaStore::isDetachedError($meta_result)) {
            $this->logGatewayMetaError($subscription_id, $meta_result);
            return false;
        }

        if (!$keep_cancellation) {
            delete_post_meta($subscription_id, '_waiting_cancellation');
            delete_post_meta($subscription_id, '_cancellation_scheduled_date');
            delete_post_meta($subscription_id, '_cancelled_date');
            delete_post_meta($subscription_id, '_cancelled_by');
            delete_post_meta($subscription_id, '_cancellation_type');
            delete_post_meta($subscription_id, '_cancellation_override_scheduled');
        }

        if (function_exists('arraysubs_reset_payment_retry_attempts')) {
            arraysubs_reset_payment_retry_attempts($subscription_id);
        } else {
            delete_post_meta($subscription_id, '_last_payment_failure');
            delete_post_meta($subscription_id, '_last_payment_failure_reason');
            delete_post_meta($subscription_id, '_last_payment_failure_category');
        }
        delete_post_meta($subscription_id, '_on_hold_date');

        return true;
    }

    /**
     * Clear trial state after trial-expiry auto-downgrade.
     *
     * @param int $subscription_id Subscription ID.
     * @return void
     */
    private function clearTrialState(int $subscription_id): void
    {
        // Records how the trial ended, so a later renewal on the new plan is
        // never announced as this trial's conversion.
        TrialConverter::claimTrialEnd($subscription_id, 'downgraded', 'auto_downgrade');
        update_post_meta($subscription_id, '_trial_length', 0);
        delete_post_meta($subscription_id, '_trial_end_date');
        delete_post_meta($subscription_id, '_arraysubs_trial_started_fired');
        delete_post_meta($subscription_id, '_arraysubs_trial_started_email_sent');
    }

    /**
     * Replace the previous plan's renewal terms that a product switch leaves
     * on the subscription with the fallback plan's own.
     *
     * A different renewal price ("$X for N payments, then $Y") and a payment
     * count belong to the plan they were sold with; left in place, the
     * fallback plan would step to the old price or expire on the old count.
     *
     * @param int         $subscription_id Subscription ID.
     * @param \WC_Product $target_product  Fallback plan.
     * @return void
     */
    private function applyTargetPlanTerms(int $subscription_id, \WC_Product $target_product): void
    {
        // The fallback plan starts fresh: its own length and stepped price,
        // counted from the payments the subscription has already made, so an
        // expired 12-payment plan does not end again after one fallback charge.
        $completed = (int) get_post_meta($subscription_id, '_completed_payments', true);
        $data      = function_exists('arraysubs_get_product_subscription_data')
            ? (array) arraysubs_get_product_subscription_data($target_product)
            : [];
        $length    = absint($data['length'] ?? get_post_meta($target_product->get_id(), '_subscription_length', true));

        update_post_meta($subscription_id, '_subscription_length', $length > 0 ? $completed + $length : 0);

        if (!empty($data['enable_different_renewal_price']) && (float) ($data['different_renewal_price'] ?? 0) > 0) {
            update_post_meta($subscription_id, '_enable_different_renewal_price', 'yes');
            update_post_meta($subscription_id, '_different_renewal_price', (float) $data['different_renewal_price']);
            update_post_meta($subscription_id, '_different_renewal_price_after', $completed + max(1, (int) ($data['different_renewal_price_after'] ?? 1)));
        } else {
            delete_post_meta($subscription_id, '_enable_different_renewal_price');
            delete_post_meta($subscription_id, '_different_renewal_price');
            delete_post_meta($subscription_id, '_different_renewal_price_after');
        }
    }

    /**
     * Record that a downgrade on cancel or expiry ended an undecided trial.
     *
     * Without it, the first paid renewal on the fallback plan would look like
     * this trial's conversion. Trial terms are kept, as the one-trial-per-
     * customer rule reads them.
     *
     * @param int $subscription_id Subscription ID.
     * @return void
     */
    private function recordTrialEndedByDowngrade(int $subscription_id): void
    {
        if (
            '' === TrialConverter::trialEndOutcome($subscription_id)
            && (int) get_post_meta($subscription_id, '_trial_length', true) > 0
        ) {
            TrialConverter::claimTrialEnd($subscription_id, 'downgraded', 'auto_downgrade');
        }
    }

    /**
     * Put back the charge leg of a trial whose downgrade will not happen.
     *
     * The charge leg ran at the trial's end and ran the downgrade instead of
     * charging. When that downgrade then ends without downgrading (abandoned,
     * exhausted, or the configuration changed) and the trial still owes its
     * trial-end renewal, nothing else would charge it: the overdue sweep only
     * invoices and holds.
     *
     * @param int $subscription_id Subscription ID.
     * @return void
     */
    private static function rearmTrialEndCharge(int $subscription_id): void
    {
        clean_post_cache($subscription_id);
        wp_cache_delete($subscription_id, 'post_meta');

        if ('arraysubs-trial' !== get_post_status($subscription_id) || arraysubs_trial_ends_with_downgrade($subscription_id)) {
            return;
        }

        $due = GracePolicy::timestamp((string) get_post_meta($subscription_id, '_next_payment_date', true));
        if (null === $due || $due > time()) {
            return;
        }

        if (ActionScheduler::isScheduled(
            ActionScheduler::HOOK_PROCESS_RENEWAL,
            [$subscription_id],
            ActionScheduler::GROUP_RENEWALS
        )) {
            return;
        }

        ActionScheduler::scheduleSingle(
            ActionScheduler::HOOK_PROCESS_RENEWAL,
            time() + MINUTE_IN_SECONDS,
            [$subscription_id],
            ActionScheduler::GROUP_RENEWALS
        );
    }

    /**
     * Prove that gateway-managed recurring billing is stopped before switching.
     *
     * @param int    $subscription_id Subscription ID.
     * @param string $gateway_slug    Gateway slug captured before local detach.
     * @param string $new_status      Status that triggered auto-downgrade.
     * @param string $old_status      Previous subscription status.
     * @param array  $remote_binding  Exact provider binding captured before scheduling.
     * @return bool True when remote cancellation is safely satisfied.
     */
    private function cancelGatewaySubscription(
        int $subscription_id,
        string $gateway_slug,
        string $new_status,
        string $old_status,
        array $remote_binding
    ): bool {
        $result = GatewayRemoteCancellation::requestAutoDowngrade(
            $subscription_id,
            $gateway_slug,
            [
                'reason'     => 'auto_downgrade',
                'new_status' => sanitize_key($new_status),
                'old_status' => sanitize_key($old_status),
                'remote_binding' => $remote_binding,
            ]
        );

        if (! GatewayRemoteCancellation::isSuccessful($result)) {
            $this->logRemoteCancellationFailure($subscription_id, $gateway_slug, $result);
            return false;
        }

        return true;
    }

    /**
     * Find an existing non-terminal subscription for the same customer that is
     * already on the target fallback product/variation.
     *
     * @param int $subscription_id  Current subscription ID.
     * @param int $target_product_id Target product or variation ID.
     * @return int Existing subscription ID or 0 if none found.
     */
    private function findExistingTargetSubscription(int $subscription_id, int $target_product_id): int
    {
        $customer_id = (int) get_post_meta($subscription_id, '_customer_id', true);

        if ($customer_id <= 0 || $target_product_id <= 0) {
            return 0;
        }

        $subscriptions = arraysubs_get_customer_subscriptions(
            $customer_id,
            ['arraysubs-active', 'arraysubs-trial']
        );

        foreach ($subscriptions as $candidate_id) {
            $candidate_id = (int) $candidate_id;

            if ($candidate_id <= 0 || $candidate_id === $subscription_id) {
                continue;
            }

            if ($this->getEffectiveSubscriptionProductId($candidate_id) === $target_product_id) {
                return $candidate_id;
            }
        }

        return 0;
    }

    /**
     * Get the effective product identity for a subscription (variation first,
     * then parent/simple product).
     *
     * @param int $subscription_id Subscription ID.
     * @return int
     */
    private function getEffectiveSubscriptionProductId(int $subscription_id): int
    {
        $variation_id = (int) get_post_meta($subscription_id, '_variation_id', true);

        if ($variation_id > 0) {
            return $variation_id;
        }

        return (int) get_post_meta($subscription_id, '_product_id', true);
    }

    /**
     * Build structured audit changes for the auto-downgrade activity row.
     *
     * @param int    $old_product_id   Previous product or variation ID.
     * @param int    $new_product_id   Downgrade target product or variation ID.
     * @param string $old_status       Previous subscription status.
     * @param string $new_status       Final subscription status.
     * @param string $old_trial_length Previous trial length meta.
     * @param string $new_trial_length Final trial length meta.
     * @return array<int, array<string, string>>
     */
    private function buildAutoDowngradeAuditChanges(
        int $old_product_id,
        int $new_product_id,
        string $old_status,
        string $new_status,
        string $old_trial_length,
        string $new_trial_length
    ): array {
        if (!function_exists('arraysubs_create_audit_change_entry')) {
            return [];
        }

        $changes = [];

        if ($old_product_id !== $new_product_id) {
            $changes[] = arraysubs_create_audit_change_entry(
                __('Product', 'arraysubs'),
                $this->formatAuditValue($old_product_id, 'product'),
                $this->formatAuditValue($new_product_id, 'product')
            );
        }

        if ($old_status !== $new_status) {
            $changes[] = arraysubs_create_audit_change_entry(
                __('Status', 'arraysubs'),
                $this->formatStatusForAudit($old_status),
                $this->formatStatusForAudit($new_status)
            );
        }

        if ($old_trial_length !== $new_trial_length) {
            $changes[] = arraysubs_create_audit_change_entry(
                __('Trial length', 'arraysubs'),
                $this->formatAuditValue($old_trial_length),
                $this->formatAuditValue($new_trial_length)
            );
        }

        return $changes;
    }

    /**
     * Format a value for audit changes with a safe fallback.
     *
     * @param mixed  $value   Value to format.
     * @param string $context Formatting context.
     * @return string
     */
    private function formatAuditValue($value, string $context = 'text'): string
    {
        if (function_exists('arraysubs_format_audit_value')) {
            return arraysubs_format_audit_value($value, $context);
        }

        return $value === '' || null === $value ? '—' : (string) $value;
    }

    /**
     * Format a subscription status for audit changes.
     *
     * @param string $status Subscription status slug.
     * @return string
     */
    private function formatStatusForAudit(string $status): string
    {
        if (function_exists('arraysubs_get_subscription_status_name')) {
            return arraysubs_get_subscription_status_name($status);
        }

        if (function_exists('arraysubs_get_status_label')) {
            return arraysubs_get_status_label($status);
        }

        return ucfirst(str_replace('arraysubs-', '', $status));
    }

    /**
     * Reuse an already-active fallback subscription instead of creating a second
     * active subscription on the same downgraded plan.
     *
     * @param int         $subscription_id             Current subscription ID.
     * @param int         $existing_subscription_id    Existing matching subscription ID.
     * @param \WC_Product $target_product             Target fallback product.
     * @param string      $new_status                  Triggering lifecycle status.
     * @return void
     */
    private function reuseExistingTargetSubscription(
        int $subscription_id,
        int $existing_subscription_id,
        \WC_Product $target_product,
        string $new_status
    ): void {
        if ($new_status !== 'arraysubs-trial-expired') {
            $this->recordTrialEndedByDowngrade($subscription_id);
        }

        if ($new_status === 'arraysubs-trial-expired') {
            $this->clearTrialState($subscription_id);

            wp_update_post([
                'ID'          => $subscription_id,
                'post_status' => 'arraysubs-expired',
            ]);

            update_post_meta($subscription_id, '_end_date', current_time('mysql', true));
        }

        update_post_meta($subscription_id, '_auto_downgraded_into_subscription_id', $existing_subscription_id);

        $target_name = arraysubs_get_subscription_product_name($target_product);

        arraysubs_add_subscription_note(
            $subscription_id,
            sprintf(
                /* translators: 1: plan name, 2: subscription ID */
                __('Auto-downgrade reused existing %1$s subscription #%2$d instead of creating a duplicate fallback subscription.', 'arraysubs'),
                $target_name,
                $existing_subscription_id
            ),
            'private',
            0,
            [],
            'subscription'
        );

        arraysubs_add_subscription_note(
            $existing_subscription_id,
            sprintf(
                /* translators: 1: plan name, 2: subscription ID */
                __('Existing %1$s fallback subscription reused for auto-downgrade from subscription #%2$d.', 'arraysubs'),
                $target_name,
                $subscription_id
            ),
            'private',
            0,
            [],
            'subscription'
        );
    }

    /**
     * Revert automatic gateway billing metadata so the downgraded subscription
     * continues on manual renewals until a new payment method is attached.
     *
     * @param int $subscription_id Subscription ID.
     * @return bool True when gateway context was detached.
     */
    private function detachAutomaticPaymentContext(int $subscription_id): bool
    {
        $gateway_slug = (string) get_post_meta($subscription_id, '_payment_gateway', true);

        if (GatewayMetaStore::isFullyDetached($subscription_id)) {
            return true;
        }

        $state            = $this->getRetryState($subscription_id);
        $expected_context = is_array($state['detach_context'] ?? null)
            ? $state['detach_context']
            : GatewayMetaStore::captureDetachContext($subscription_id);

        $meta_result = GatewayMetaStore::detach($subscription_id, $expected_context);

        if (is_wp_error($meta_result)) {
            $this->logGatewayMetaError($subscription_id, $meta_result);
            return false;
        }

        // Cancellation/auto-downgrade paths can race with metadata-only
        // repair jobs queued by an earlier payment webhook. Cancel every
        // pending exact- or multi-argument retry for this subscription; the
        // detached tombstone remains the fail-closed fallback if one is
        // already claimed by a worker.
        if (class_exists(ActionScheduler::class)) {
            ActionScheduler::unscheduleAllForSubscriptionArg(
                ActionScheduler::HOOK_GATEWAY_META_RETRY,
                $subscription_id,
                ActionScheduler::GROUP_GATEWAY
            );
        }

        return true;
    }

    /**
     * Log a gateway-meta failure without exposing provider credentials.
     *
     * @param int       $subscription_id Subscription post ID.
     * @param \WP_Error $error           Safe service error.
     * @return void
     */
    private function logGatewayMetaError(int $subscription_id, \WP_Error $error): void
    {
        if (!function_exists('wc_get_logger')) {
            return;
        }

        try {
            wc_get_logger()->error(
                sprintf(
                    'Gateway metadata operation failed for subscription #%1$d (%2$s).',
                    $subscription_id,
                    sanitize_key((string) $error->get_error_code())
                ),
                ['source' => 'arraysubs-gateway-meta']
            );
        } catch (\Throwable) {
            // Logging must never interrupt subscription lifecycle processing.
        }
    }

    /**
     * Log a remote-cancellation gate failure without provider response data.
     *
     * @param int    $subscription_id Subscription post ID.
     * @param string $gateway_slug    Captured gateway slug.
     * @param array  $result          Normalized cancellation result.
     * @return void
     */
    private function logRemoteCancellationFailure(
        int $subscription_id,
        string $gateway_slug,
        array $result
    ): void {
        if (! function_exists('wc_get_logger')) {
            return;
        }

        try {
            wc_get_logger()->error(
                sprintf(
                    'Auto-downgrade remote cancellation failed for subscription #%1$d, gateway %2$s (%3$s).',
                    $subscription_id,
                    sanitize_key($gateway_slug) ?: 'unknown',
                    sanitize_key((string) ($result['error_code'] ?? 'cancellation_failed'))
                ),
                ['source' => 'arraysubs-auto-downgrade']
            );
        } catch (\Throwable) {
            // Logging must never interrupt subscription lifecycle processing.
        }
    }

    /**
     * Persist and queue the next bounded retry before entering a fallible phase.
     *
     * Scheduling before the operation closes the process-crash gap. A
     * successful execution removes the pending action and records completion.
     *
     * @param int    $subscription_id Subscription ID.
     * @param string $new_status      Original triggering status.
     * @param string $old_status      Original preceding status.
     * @param int    $attempt         Current asynchronous attempt, zero initially.
     * @param array  $state           Durable operation state.
     * @param string $phase           Phase about to execute.
     * @return void
     */
    private function armNextRetry(
        int $subscription_id,
        string $new_status,
        string $old_status,
        int $attempt,
        array $state,
        string $phase
    ): bool {
        $next_attempt = $attempt + 1;
        $new_status   = sanitize_key($new_status);
        $old_status   = sanitize_key($old_status);
        $phase        = sanitize_key($phase);

        $state = array_merge(
            $state,
            [
                'outcome'          => 'pending',
                'phase'            => $phase,
                'new_status'       => $new_status,
                'old_status'       => $old_status,
                'scheduled_attempt'=> $next_attempt,
                'updated_at'       => current_time('mysql', true),
            ]
        );

        if ($next_attempt > self::MAX_RETRY_ATTEMPTS) {
            // The final scheduled attempt is already running. Record its
            // current phase but do not queue attempt N+1; a failure below
            // marks the operation exhausted.
            $state['scheduled_attempt'] = $attempt;
            return $this->persistRetryState($subscription_id, $state);
        }

        if (!$this->persistRetryState($subscription_id, $state)) {
            return false;
        }

        $delay = self::RETRY_DELAYS[$next_attempt] ?? (6 * HOUR_IN_SECONDS);
        $action_id = ActionScheduler::scheduleIfNotExists(
            ActionScheduler::HOOK_RETRY_AUTO_DOWNGRADE,
            time() + $delay,
            [$subscription_id, $new_status, $old_status, $next_attempt],
            ActionScheduler::GROUP_STATUS
        );

        if (!$action_id && !ActionScheduler::isScheduled(
            ActionScheduler::HOOK_RETRY_AUTO_DOWNGRADE,
            [$subscription_id, $new_status, $old_status, $next_attempt],
            ActionScheduler::GROUP_STATUS
        )) {
            $state['outcome']           = 'queue_failed';
            $state['scheduled_attempt'] = 0;
            $this->persistRetryState($subscription_id, $state);
            return false;
        }

        return true;
    }

    /**
     * Record the phase that failed without discarding a pre-armed retry.
     *
     * @param int    $subscription_id Subscription ID.
     * @param int    $attempt         Current asynchronous attempt.
     * @param string $phase           Failed phase.
     * @return void
     */
    private function recordRetryFailure(int $subscription_id, int $attempt, string $phase): void
    {
        $state = $this->getRetryState($subscription_id);

        if (empty($state)) {
            return;
        }

        $state['last_failed_attempt'] = max(0, $attempt);
        $state['last_failure_phase']  = sanitize_key($phase);
        $state['updated_at']          = current_time('mysql', true);

        if ($attempt >= self::MAX_RETRY_ATTEMPTS) {
            $state['outcome']           = 'exhausted';
            $state['scheduled_attempt'] = 0;
            $this->addRetryExhaustedNote($subscription_id, $phase);
        }

        $this->persistRetryState($subscription_id, $state);

        if ('exhausted' === $state['outcome'] && 'arraysubs-trial-expired' === ($state['new_status'] ?? '')) {
            self::rearmTrialEndCharge($subscription_id);
        }
    }

    /**
     * Update the durable operation phase.
     *
     * @param int    $subscription_id Subscription ID.
     * @param string $phase           Current phase.
     * @return void
     */
    private function updateRetryPhase(int $subscription_id, string $phase): void
    {
        $state = $this->getRetryState($subscription_id);

        if (empty($state) || ($state['outcome'] ?? '') !== 'pending') {
            return;
        }

        $state['phase']      = sanitize_key($phase);
        $state['updated_at'] = current_time('mysql', true);
        $this->persistRetryState($subscription_id, $state);
    }

    /**
     * Merge durable values into the active retry operation.
     *
     * @param int   $subscription_id Subscription ID.
     * @param array $values          Values to merge.
     * @return bool
     */
    private function setRetryStateValues(int $subscription_id, array $values): bool
    {
        $state = $this->getRetryState($subscription_id);

        if (empty($state) || ($state['outcome'] ?? '') !== 'pending') {
            return false;
        }

        $state = array_merge($state, $values);
        $state['updated_at'] = current_time('mysql', true);

        return $this->persistRetryState($subscription_id, $state);
    }

    /**
     * Complete or abandon the retry chain and cancel all pending variants.
     *
     * @param int    $subscription_id Subscription ID.
     * @param string $outcome         Final outcome.
     * @param string $phase           Final phase/reason.
     * @return void
     */
    private function finishRetryState(int $subscription_id, string $outcome, string $phase): void
    {
        ActionScheduler::unscheduleAllForSubscriptionArg(
            ActionScheduler::HOOK_RETRY_AUTO_DOWNGRADE,
            $subscription_id,
            ActionScheduler::GROUP_STATUS
        );

        $state = $this->getRetryState($subscription_id);
        $state = array_merge(
            $state,
            [
                'outcome'           => sanitize_key($outcome),
                'phase'             => sanitize_key($phase),
                'scheduled_attempt' => 0,
                'updated_at'        => current_time('mysql', true),
            ]
        );
        $this->persistRetryState($subscription_id, $state);
    }

    /**
     * Read and normalize the durable retry state.
     *
     * @param int $subscription_id Subscription ID.
     * @return array<string, mixed>
     */
    private function getRetryState(int $subscription_id): array
    {
        $state = get_post_meta($subscription_id, self::RETRY_STATE_META_KEY, true);

        return is_array($state) ? $state : [];
    }

    /**
     * Persist and verify durable retry state.
     *
     * @param int   $subscription_id Subscription ID.
     * @param array $state           Retry state.
     * @return bool
     */
    private function persistRetryState(int $subscription_id, array $state): bool
    {
        update_post_meta($subscription_id, self::RETRY_STATE_META_KEY, $state);

        return $this->getRetryState($subscription_id) === $state;
    }

    /**
     * Ensure a queued operation still points at its original configured plan.
     *
     * @param int    $subscription_id Subscription ID.
     * @param string $new_status      Original triggering status.
     * @param array  $state           Durable operation state.
     * @return bool
     */
    private function isRetryContextStillConfigured(int $subscription_id, string $new_status, array $state): bool
    {
        $subscription = arraysubs_get_subscription($subscription_id);

        if (!$subscription instanceof \WP_Post) {
            return false;
        }

        $timing = (string) arraysubs_get_setting('plan_switching.auto_downgrade_timing', 'on_expire');
        $expected_timing = [
            'arraysubs-expired'       => 'on_expire',
            'arraysubs-cancelled'     => 'on_cancel',
            'arraysubs-trial-expired' => 'on_trial_expire',
        ][$new_status] ?? '';

        if ($expected_timing === '' || $timing !== $expected_timing) {
            return false;
        }

        $target_id  = absint($state['target_product_id'] ?? 0);
        $current_id = self::getCurrentProductId($subscription_id);

        if ($target_id <= 0 || ($current_id !== $target_id && self::getTargetProductId($subscription_id) !== $target_id)) {
            return false;
        }

        $original_id = absint($state['old_product_id'] ?? 0);

        $partial_detach = !empty($state['remote_cancellation_satisfied'])
            && GatewayMetaStore::matchesDetachProgress(
                $subscription_id,
                is_array($state['detach_context'] ?? null) ? $state['detach_context'] : []
            );

        if (
            !$partial_detach
            && (
                ($state['gateway_slug'] ?? '') !== sanitize_key((string) get_post_meta($subscription_id, '_payment_gateway', true))
                || !GatewayRemoteCancellation::remoteBindingMatches(
                    $subscription_id,
                    is_array($state['remote_binding'] ?? null) ? $state['remote_binding'] : [],
                    (string) ($state['gateway_slug'] ?? '')
                )
            )
        ) {
            return false;
        }

        $current_status = (string) $subscription->post_status;
        if (
            $current_id !== $target_id
            && 'arraysubs-trial-expired' !== $new_status
            && $current_status !== $new_status
        ) {
            return false;
        }

        // Before the plan switch a trial-expiry retry needs the trial itself.
        // An Active subscription still on its own plan was converted by a paid
        // renewal or End Trial, and downgrading it would discard that plan.
        if (
            'arraysubs-trial-expired' === $new_status
            && $current_id !== $target_id
            && 'arraysubs-trial' !== $current_status
        ) {
            return false;
        }

        return $current_id === $target_id || $original_id <= 0 || $current_id === $original_id;
    }

    /**
     * Add one private note when the bounded retry budget is exhausted.
     *
     * @param int    $subscription_id Subscription ID.
     * @param string $phase           Last attempted phase.
     * @return void
     */
    private function addRetryExhaustedNote(int $subscription_id, string $phase): void
    {
        arraysubs_add_subscription_note(
            $subscription_id,
            sprintf(
                /* translators: %s: internal operation phase */
                __('Auto-downgrade remains paused after all retry attempts (phase: %s). Automatic billing context was left fail-closed; an administrator must review this subscription.', 'arraysubs'),
                sanitize_key($phase)
            ),
            'private',
            0,
            [],
            'subscription'
        );
    }

    /**
     * Build proration data array for PlanManager::updateSubscriptionProduct()
     *
     * Auto-downgrade is always free (no charge / no refund).
     *
     * @param \WC_Product $target_product Target product.
     * @param int         $subscription_id Subscription ID.
     * @return array
     */
    private function buildProrationData(\WC_Product $target_product, int $subscription_id): array
    {
        $billing_period   = get_post_meta($target_product->get_id(), '_subscription_period', true) ?: 'month';
        $billing_interval = absint(get_post_meta($target_product->get_id(), '_subscription_interval', true)) ?: 1;

        return [
            'switch_type'            => 'auto_downgrade',
            'net_amount'             => 0,
            'refund_amount'          => 0,
            'currency'               => get_woocommerce_currency(),
            'new_product_id'         => $target_product->get_id(),
            'current_product_id'     => $this->getCurrentProductId($subscription_id),
            'new_plan'               => [
                'billing_period'   => $billing_period,
                'billing_interval' => $billing_interval,
            ],
            'new_next_payment_date'  => '',
        ];
    }

    /**
     * Schedule the first renewal for the downgraded subscription
     *
     * @param int         $subscription_id Subscription ID.
     * @param \WC_Product $target_product  Target product.
     * @return bool True when renewal state is ready for the new plan.
     */
    private function scheduleNewRenewal(int $subscription_id, \WC_Product $target_product): bool
    {
        $billing_period   = get_post_meta($target_product->get_id(), '_subscription_period', true) ?: 'month';
        $billing_interval = absint(get_post_meta($target_product->get_id(), '_subscription_interval', true)) ?: 1;

        if ($billing_period === 'lifetime') {
            update_post_meta($subscription_id, '_next_payment_date', '');
            RenewalScheduler::unschedule($subscription_id);
            return true;
        }

        $next_payment_timestamp = strtotime("+{$billing_interval} {$billing_period}");

        if ($next_payment_timestamp) {
            $next_payment_date = gmdate('Y-m-d H:i:s', $next_payment_timestamp);
            update_post_meta($subscription_id, '_next_payment_date', $next_payment_date);

            RenewalScheduler::unschedule($subscription_id);
            return (bool) RenewalScheduler::schedule($subscription_id, $next_payment_timestamp);
        }

        return false;
    }

    /**
     * Get a human-readable reason label for the downgrade trigger
     *
     * @param string $status The triggering status.
     * @return string
     */
    private function getReasonLabel(string $status): string
    {
        switch ($status) {
            case 'arraysubs-expired':
                return __('subscription expiration', 'arraysubs');
            case 'arraysubs-cancelled':
                return __('subscription cancellation', 'arraysubs');
            case 'arraysubs-trial-expired':
                return __('trial expiry', 'arraysubs');
            default:
                return __('status change', 'arraysubs');
        }
    }
}
