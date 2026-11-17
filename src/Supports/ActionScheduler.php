<?php

/**
 * Action Scheduler - Bulletproof Scheduling System
 *
 * A centralized, standardized system for scheduling actions using WooCommerce Action Scheduler.
 * Provides duplicate prevention, consistent argument formatting, and comprehensive logging.
 *
 * @package ArraySubs\Supports
 * @since 1.0.0
 */

namespace ArraySubs\Supports;

defined('ABSPATH') || exit;

/**
 * Action Scheduler wrapper class
 *
 * This class provides a bulletproof scheduling system with:
 * - Duplicate prevention (no duplicate scheduled actions)
 * - Consistent argument formatting (indexed arrays only)
 * - Consistent group naming (arraysubs-{group})
 * - Lock mechanism to prevent concurrent execution
 * - Comprehensive logging for debugging
 * - Meta tracking for scheduled actions
 *
 * USAGE RULES:
 * 1. Always use indexed arrays for arguments: [$id] not ['id' => $id]
 * 2. Always use the predefined groups from ActionScheduler::GROUP_*
 * 3. Always use the predefined hooks from ActionScheduler::HOOK_*
 * 4. For subscription-specific actions, pass subscription_id as first arg
 * 5. For global/recurring jobs, use empty array [] for args
 *
 * @example Single action for a subscription:
 *   ActionScheduler::scheduleSingle(
 *       ActionScheduler::HOOK_PROCESS_RENEWAL,
 *       $timestamp,
 *       [$subscription_id],
 *       ActionScheduler::GROUP_RENEWALS
 *   );
 *
 * @example Recurring global job:
 *   ActionScheduler::scheduleRecurring(
 *       ActionScheduler::HOOK_CHECK_OVERDUE,
 *       $start_time,
 *       HOUR_IN_SECONDS,
 *       [],
 *       ActionScheduler::GROUP_BILLING
 *   );
 */
class ActionScheduler
{
    // =========================================================================
    // HOOK CONSTANTS - All scheduled action hooks must be defined here
    // =========================================================================

    /**
     * Process a single subscription renewal
     * Args: [$subscription_id]
     */
    const HOOK_PROCESS_RENEWAL = 'arraysubs_process_renewal';

    /**
     * Process trial to paid conversion
     * Args: [$subscription_id] for single, [] for batch job
     */
    const HOOK_PROCESS_TRIAL_CONVERSION = 'arraysubs_process_trial_conversion';

    /**
     * Process trial conversions (batch job)
     * Args: []
     */
    const HOOK_PROCESS_TRIAL_CONVERSIONS = 'arraysubs_process_trial_conversions';

    /**
     * Generate upcoming renewal invoices (batch job)
     * Args: []
     */
    const HOOK_GENERATE_UPCOMING_RENEWALS = 'arraysubs_generate_upcoming_renewals';

    /**
     * Generate a renewal invoice for one subscription
     * Args: [$subscription_id]
     */
    const HOOK_GENERATE_RENEWAL_INVOICE = 'arraysubs_generate_renewal_invoice';

    /**
     * Check and handle overdue renewals (batch job)
     * Args: []
     */
    const HOOK_CHECK_OVERDUE_RENEWALS = 'arraysubs_check_overdue_renewals';

    /**
     * Cancel a subscription due to non-payment
     * Args: [$subscription_id]
     */
    const HOOK_CANCEL_SUBSCRIPTION = 'arraysubs_cancel_subscription';

    /**
     * Put subscription on hold
     * Args: [$subscription_id]
     */
    const HOOK_HOLD_SUBSCRIPTION = 'arraysubs_hold_subscription';

    /**
     * Expire a subscription (end of term)
     * Args: [$subscription_id]
     */
    const HOOK_EXPIRE_SUBSCRIPTION = 'arraysubs_expire_subscription';

    /**
     * Send renewal reminder email
     * Args: [$subscription_id, $days_before]
     */
    const HOOK_SEND_RENEWAL_REMINDER = 'arraysubs_send_renewal_reminder';

    /**
     * Send payment failed notification
     * Args: [$subscription_id, $order_id]
     */
    const HOOK_SEND_PAYMENT_FAILED = 'arraysubs_send_payment_failed';

    /**
     * Send expiring soon notification
     * Args: [$subscription_id]
     */
    const HOOK_SEND_EXPIRING_SOON = 'arraysubs_send_expiring_soon';

    /**
     * Reconcile expiring-soon notices in bounded subscription batches.
     * Args: [$cursor]
     */
    const HOOK_RECONCILE_EXPIRING_SOON = 'arraysubs_reconcile_expiring_soon';

    /**
     * Deliver the Easy Setup plugin-notification preferences to ArrayHash.
     * Args: [$payload_json, $attempt]
     */
    const HOOK_SEND_PLUGIN_NOTIFICATION_SETTINGS = 'arraysubs_send_plugin_notification_settings';

    /**
     * Deliver one queued Stripe renewal-verification email.
     * Args: [$subscription_id, $order_id, $intent_id, $attempt]
     */
    const HOOK_SEND_STRIPE_RENEWAL_VERIFICATION = 'arraysubs_send_stripe_renewal_verification';

    /**
     * Clean up old data (batch job)
     * Args: []
     */
    const HOOK_CLEANUP_OLD_DATA = 'arraysubs_cleanup_old_data';

    /**
     * Resume a paused subscription (from retention pause offer)
     * Args: [$subscription_id]
     */
    const HOOK_RESUME_SUBSCRIPTION = 'arraysubs_resume_subscription';

    /**
     * Process a skipped renewal cycle (advance dates, decrement counter)
     * Args: [$subscription_id]
     */
    const HOOK_PROCESS_SKIPPED_CYCLE = 'arraysubs_process_skipped_cycle';

    /**
     * Expire store credits (batch job)
     * Args: []
     */
    const HOOK_EXPIRE_STORE_CREDITS = 'arraysubs_expire_store_credits';

    /** Lock-only: customer balance and ledger mutations, args [$customer_id]. */
    const HOOK_CUSTOMER_CREDIT_MUTATION = 'arraysubs_customer_credit_mutation';

    /** Lock-only: credit application/reversal, args [$order_id]. */
    const HOOK_ORDER_CREDIT_MUTATION = 'arraysubs_order_credit_mutation';

    /** Lock-only: developer order contact updates, args [$order_id]. */
    const HOOK_DEVELOPER_ORDER_MUTATION = 'arraysubs_developer_order_mutation';

    /**
     * Send credit expiring soon notification
     * Args: [$customer_id, $credit_log_id]
     */
    const HOOK_SEND_CREDIT_EXPIRING = 'arraysubs_send_credit_expiring';

    /**
     * Clean up old webhook events from the idempotency table (batch job)
     * Args: []
     */
    const HOOK_CLEANUP_WEBHOOK_EVENTS = 'arraysubs_cleanup_webhook_events';

    /**
     * Reconcile gateway status for subscriptions (batch job)
     * Args: []
     */
    const HOOK_GATEWAY_RECONCILE = 'arraysubs_gateway_reconcile';

    /**
     * Check and repair the active ArraySubs Stripe secondary webhook.
     *
     * This temporary self-chaining job stops scheduling itself when its bounded
     * retry policy is exhausted. Args: [$mode, $schema_fingerprint, $due_at]
     */
    const HOOK_AUTO_HEAL_STRIPE_SECONDARY_WEBHOOK = 'arraysubs_auto_heal_stripe_secondary_webhook';

    /**
     * Retry a previously failed local gateway-metadata mutation or immutable
     * provider event lookup.
     *
     * This hook is metadata-only. Its Pro handler may perform an authenticated,
     * read-only gateway context lookup required to reconstruct local metadata.
     * It must never create, update, or cancel a remote object; move money;
     * replay a monetary operation, change lifecycle state, or process an
     * order. Event-specific retries may retrieve an immutable Stripe event and
     * re-apply its metadata-only handler.
     * Args: [$subscription_id, $order_id, $event_id, $attempt]
     */
    const HOOK_GATEWAY_META_RETRY = 'arraysubs_gateway_meta_retry';

    /**
     * Retry cancellation of a provider-owned recurring billing agreement.
     *
     * The Pro handler verifies the persisted operation and exact provider
     * binding before every attempt. It may cancel recurring billing, but must
     * never create or replay a charge.
     * Args: [$subscription_id, $operation_id, $attempt]
     */
    const HOOK_RETRY_GATEWAY_REMOTE_CANCELLATION = 'arraysubs_retry_gateway_remote_cancellation';

    /**
     * Resume a fail-closed auto-downgrade after a transient provider or local
     * persistence failure. This handler may cancel provider-owned recurring
     * billing, but must never create a charge.
     * Args: [$subscription_id, $new_status, $old_status, $attempt]
     */
    const HOOK_RETRY_AUTO_DOWNGRADE = 'arraysubs_retry_auto_downgrade';

    /**
     * Close an unpaid Paddle plan-switch checkout before Paddle's recurring
     * agreement reaches its provider-side mutation cutoff.
     * Args: [$subscription_id, $order_id, $transaction_id, $attempt]
     */
    const HOOK_EXPIRE_PADDLE_PLAN_SWITCH_CHECKOUT = 'arraysubs_expire_paddle_plan_switch_checkout';

    /**
     * Abandon a PayPal plan switch the customer never approved.
     * Args: [$subscription_id]
     */
    const HOOK_EXPIRE_PAYPAL_PLAN_SWITCH = 'arraysubs_expire_paypal_plan_switch';

    /**
     * Discover unresolved Paddle plan-switch checkouts whose exact one-shot
     * recovery action was lost during an outage or plugin deactivation.
     * Args: []
     */
    const HOOK_SWEEP_PADDLE_PLAN_SWITCH_CHECKOUTS = 'arraysubs_sweep_paddle_plan_switch_checkouts';

    /**
     * Recover Stripe renewal-verification outbox entries whose exact delivery
     * action was lost or whose sending lease expired.
     * Args: []
     */
    const HOOK_SWEEP_STRIPE_RENEWAL_VERIFICATIONS = 'arraysubs_sweep_stripe_renewal_verifications';

    /**
     * Warn customers whose stored card is about to expire.
     *
     * Computed locally from the expiry the gateways already store, because no
     * provider reliably sends a card-expiry notification any more.
     * Args: [$cursor]
     */
    const HOOK_SWEEP_CARD_EXPIRY = 'arraysubs_sweep_card_expiry';

    /**
     * Serialize first-boot creation of global gateway recurring jobs.
     *
     * This is a lock-only namespace. Without one outer lock, two concurrent
     * requests can both pass Action Scheduler's read-before-create check and
     * establish duplicate recurring chains.
     * Args: []
     */
    const HOOK_SCHEDULE_GATEWAY_RECURRING_JOBS = 'arraysubs_schedule_gateway_recurring_jobs';

    /**
     * Retry local finalization of a paid, core-managed plan-switch order.
     *
     * Provider-owned agreements use their provider adapter's recovery flow;
     * this hook never performs or retries a payment.
     * Args: [$order_id, $attempt]
     */
    const HOOK_RETRY_PLAN_SWITCH_FINALIZATION = 'arraysubs_retry_plan_switch_finalization';

    /**
     * Discover paid core-managed plan-switch orders whose exact local retry
     * action was lost before Action Scheduler durably stored it.
     * Args: []
     */
    const HOOK_SWEEP_PLAN_SWITCH_FINALIZATIONS = 'arraysubs_sweep_plan_switch_finalizations';

    /**
     * Backfill retention lifecycle events from existing subscription meta
     * Args: [$last_subscription_id]
     */
    const HOOK_BACKFILL_RETENTION_LOGS = 'arraysubs_backfill_retention_logs';

    /**
     * Retry one exact, PII-safe retention lifecycle ledger row.
     * Args: [$subscription_id, $event_uid, $chain_attempt]
     */
    const HOOK_RETRY_RETENTION_EVENT = 'arraysubs_retry_retention_event';

    /**
     * Recover retention lifecycle outbox rows whose exact retry action was lost.
     * Args: [$generation]
     */
    const HOOK_SWEEP_RETENTION_EVENT_OUTBOX = 'arraysubs_sweep_retention_event_outbox';

    /**
     * Scan one bounded page of subscriptions whose stored billing context was
     * written by a version that could not resolve a complete gateway binding.
     * Args: [$generation, $page]
     */
    const HOOK_SWEEP_BILLING_CONTEXT_RECOVERY = 'arraysubs_sweep_billing_context_recovery';

    /**
     * Repair, and where eligible re-charge, one exact subscription.
     * Args: [$subscription_id, $generation]
     */
    const HOOK_RECOVER_BILLING_CONTEXT = 'arraysubs_recover_billing_context';

    /**
     * Subscription mutation lock namespace.
     * Args: [$subscription_id]
     */
    const HOOK_SUBSCRIPTION_MUTATION = 'arraysubs_subscription_mutation';

    /** Feature quota mutation lock (never scheduled); args: [subscription ID, usage key]. */
    const HOOK_FEATURE_USAGE_MUTATION = 'arraysubs_feature_usage_mutation';

    /** Product feature configuration lock (never scheduled); args: [product ID]. */
    const HOOK_FEATURE_CONFIGURATION_MUTATION = 'arraysubs_feature_configuration_mutation';

    /** Lock only: feature entitlement snapshots. Args: [$subscription_id]. */
    const HOOK_FEATURE_ACCESS_MUTATION = 'arraysubs_feature_access_mutation';

    /** Customer account/profile mutation lock (never scheduled); args: [user ID]. */
    const HOOK_DEVELOPER_CUSTOMER_MUTATION = 'arraysubs_developer_customer_mutation';

    /**
     * Renewal-invoice creation lock namespace (lock-only, never scheduled).
     *
     * Serializes every path that can create a renewal invoice for a
     * subscription (hourly batch, per-subscription invoice job, overdue
     * sweep, process() fallback) so concurrent queue runners cannot create
     * duplicate pending renewal orders.
     *
     * Args: [$subscription_id]
     */
    const HOOK_RENEWAL_INVOICE_CREATION = 'arraysubs_renewal_invoice_creation';

    /**
     * Post-payment order processing lock namespace (lock-only, never scheduled).
     *
     * Makes the arraysubs_order_paid fan-out single-writer per order so a
     * gateway webhook, the scheduled renewal action's inline
     * payment_complete(), and the reconcile sweep cannot double-advance
     * _next_payment_date or double-fire payment side effects.
     *
     * Args: [$order_id]
     */
    const HOOK_ORDER_PAID_PROCESSING = 'arraysubs_order_paid_processing';

    /**
     * Gateway order payment-completion lock namespace (lock-only, never scheduled).
     *
     * Serializes the gateway-side validation and payment_complete() call for
     * one order. This is intentionally separate from
     * HOOK_ORDER_PAID_PROCESSING: WooCommerce fires the ArraySubs paid-order
     * fan-out synchronously inside payment_complete(), so sharing that mutex
     * would make the caller contend with itself.
     *
     * Args: [$order_id]
     */
    const HOOK_GATEWAY_ORDER_PAYMENT = 'arraysubs_gateway_order_payment';

    /**
     * Order refund creation lock namespace (lock-only, never scheduled).
     *
     * Serializes WooCommerce refund creation for subscription-linked orders
     * across validation, persistence, gateway processing, and ArraySubs
     * ledger/lifecycle processing.
     *
     * Args: [$order_id]
     */
    const HOOK_ORDER_REFUND_CREATION = 'arraysubs_order_refund_creation';

    /**
     * Initial checkout subscription creation lock namespace (lock-only).
     *
     * Serializes recovery, creation, item/order linkage, and initial charge
     * attribution for one WooCommerce order across classic, Store API, and
     * integration entry points.
     *
     * Args: [$order_id]
     */
    const HOOK_CHECKOUT_SUBSCRIPTION_CREATION = 'arraysubs_checkout_subscription_creation';

    /**
     * Member file access bookkeeping lock (never scheduled).
     * Args: [$user_id, $download_id]
     */
    const HOOK_MEMBER_DOWNLOAD_ACCESS = 'arraysubs_member_download_access';

    /**
     * Replay ArraySubs bookkeeping for a persisted WooCommerce refund.
     * Args: [$order_id, $refund_id]
     */
    const HOOK_REPLAY_ORDER_REFUND = 'arraysubs_replay_order_refund';

    /**
     * Replay post-payment subscription bookkeeping after lock contention.
     * Args: [$order_id, $subscription_ids]
     */
    const HOOK_REPLAY_ORDER_PAID_PROCESSING = 'arraysubs_replay_order_paid_processing';

    /**
     * Daily maintenance run (recurring batch job).
     * Cleans expired locks and fires the arraysubs_daily_maintenance action.
     * Args: []
     */
    const HOOK_DAILY_MAINTENANCE = 'arraysubs_daily_maintenance_run';

    /**
     * Prune old scheduled-job audit notes (chained batch job, pro handler).
     * Args: []
     */
    const HOOK_PRUNE_JOB_LOGS = 'arraysubs_prune_job_logs';

    /**
     * Remove abandoned checkout uploads (chained batch job, pro handler).
     * Args: [$attachment_cursor]
     */
    const HOOK_PRUNE_CHECKOUT_UPLOADS = 'arraysubs_prune_checkout_uploads';

    /**
     * Send one outgoing webhook delivery attempt (pro handler).
     *
     * The arg is the delivery UID string, never a numeric ID, so job logs do
     * not read it as a subscription ID. Retries reschedule the same args.
     * Args: [$delivery_uid]
     */
    const HOOK_DELIVER_WEBHOOK = 'arraysubs_deliver_webhook';

    /**
     * Reschedule outgoing webhook deliveries whose exact delivery action was
     * lost (recurring hourly job, pro handler).
     * Args: []
     */
    const HOOK_SWEEP_WEBHOOK_DELIVERIES = 'arraysubs_sweep_webhook_deliveries';

    /**
     * Prune old outgoing webhook delivery logs (chained batch job, pro handler).
     * Args: []
     */
    const HOOK_PRUNE_WEBHOOK_DELIVERIES = 'arraysubs_prune_webhook_deliveries';

    /**
     * Re-derive and re-spread the scheduled renewal legs for live
     * subscriptions after a spread/lead settings change or on upgrade.
     * Args: [$cursor]
     */
    const HOOK_RESPREAD_RENEWALS = 'arraysubs_respread_renewals';

    // =========================================================================
    // GROUP CONSTANTS - All groups must be defined here
    // =========================================================================

    /**
     * Renewal-related actions (process renewals)
     */
    const GROUP_RENEWALS = 'arraysubs-renewals';

    /**
     * Billing-related batch jobs (trial conversions, overdue checks)
     */
    const GROUP_BILLING = 'arraysubs-billing';

    /**
     * Email notifications
     */
    const GROUP_EMAILS = 'arraysubs-emails';

    /**
     * Subscription status changes (cancel, hold, expire)
     */
    const GROUP_STATUS = 'arraysubs-status';

    /**
     * Maintenance and cleanup jobs
     */
    const GROUP_MAINTENANCE = 'arraysubs-maintenance';

    /**
     * Gateway-related actions (webhook cleanup, reconciliation)
     */
    const GROUP_GATEWAY = 'arraysubs-gateway';

    /**
     * Refund ledger and lifecycle actions
     */
    const GROUP_REFUNDS = 'arraysubs-refunds';

    /**
     * Outgoing webhook deliveries and their recovery sweep
     */
    const GROUP_WEBHOOKS = 'arraysubs-webhooks';

    // =========================================================================
    // LOCK CONSTANTS
    // =========================================================================

    /**
     * Lock expiration time in seconds (10 minutes).
     *
     * Must comfortably exceed the worst-case renewal charge chain: a Stripe
     * verify + create pair is ~140s, a Mollie verify (paged) + create chain
     * ~200s, plus post-payment fan-out. 600s is ~3x that worst case. It must
     * also stay BELOW the Action Scheduler failure period (filtered to 900s
     * in Supports\ActionSchedulerTuning) so AS never marks a live, locked
     * action as failed and re-runnable while our lock is still valid.
     * The cost of raising this is stale-crash recovery latency (a crashed
     * worker's lock blocks that one subscription's renewal actions for up
     * to 10 minutes) — nothing user-facing waits on that.
     */
    const LOCK_EXPIRATION = 600;

    /**
     * Transient prefix for execution locks
     */
    const LOCK_PREFIX = 'arraysubs_action_lock_';

    /**
     * Transient prefix for lock timeout tracking.
     *
     * @deprecated The companion timeout transient was write-only and is no
     *             longer written or deleted. Constant kept so external code
     *             referencing it does not fatal.
     */
    const LOCK_TIMEOUT_PREFIX = 'arraysubs_lock_timeout_';

    /**
     * Request-local depth for re-entrant lifecycle locks.
     *
     * @var array<string, int>
     */
    private static array $lockDepth = [];

    /**
     * Request-owned tokens for acquired lifecycle locks.
     *
     * The token prevents a slow or resumed request from releasing a lease that
     * expired and was subsequently acquired by another process.
     *
     * @var array<string, string>
     */
    private static array $lockOwners = [];

    // =========================================================================
    // PUBLIC METHODS - SCHEDULING
    // =========================================================================

    /**
     * Schedule a single action
     *
     * Automatically prevents duplicates by unscheduling existing actions first.
     *
     * @param string $hook      Hook name (use self::HOOK_* constants)
     * @param int    $timestamp Unix timestamp when to run
     * @param array  $args      Arguments (MUST be indexed array)
     * @param string $group     Group name (use self::GROUP_* constants)
     * @return int|false        Action ID on success, false on failure
     */
    public static function scheduleSingle(string $hook, int $timestamp, array $args = [], string $group = self::GROUP_BILLING)
    {
        if (!self::isAvailable()) {
            self::log('Action Scheduler not available', 'error');
            return false;
        }

        // Validate arguments are indexed array
        if (!self::validateArgs($args)) {
            self::log("Invalid args format for {$hook} - must be indexed array", 'error');
            return false;
        }

        // Validate hook is one of our defined hooks
        if (!self::isValidHook($hook)) {
            self::log("Unknown hook: {$hook} - should use ActionScheduler::HOOK_* constants", 'warning');
        }

        // Validate group is one of our defined groups
        if (!self::isValidGroup($group)) {
            self::log("Unknown group: {$group} - should use ActionScheduler::GROUP_* constants", 'warning');
        }

        // Prevent duplicates: unschedule any existing actions with same hook+args+group
        self::unscheduleAll($hook, $args, $group);

        // Schedule the action
        $action_id = as_schedule_single_action($timestamp, $hook, $args, $group);

        if ($action_id) {
            // Store meta for subscription-specific actions
            if (!empty($args) && is_numeric($args[0])) {
                $meta_key = self::getMetaKey($hook);
                if ($meta_key) {
                    update_post_meta((int) $args[0], $meta_key, $action_id);
                }
            }

            self::log(sprintf(
                'Scheduled: %s at %s | Args: %s | Group: %s | Action ID: %d',
                $hook,
                gmdate('Y-m-d H:i:s', $timestamp),
                \wp_json_encode($args),
                $group,
                $action_id
            ));
        }

        return $action_id ? (int) $action_id : false;
    }

    /**
     * Schedule a recurring action
     *
     * Only schedules if not already scheduled (prevents duplicates).
     *
     * @param string $hook      Hook name (use self::HOOK_* constants)
     * @param int    $timestamp First run timestamp
     * @param int    $interval  Interval in seconds between runs
     * @param array  $args      Arguments (MUST be indexed array)
     * @param string $group     Group name (use self::GROUP_* constants)
     * @return int|false        Action ID on success, false on failure or already exists
     */
    public static function scheduleRecurring(string $hook, int $timestamp, int $interval, array $args = [], string $group = self::GROUP_BILLING)
    {
        if (!self::isAvailable()) {
            self::log('Action Scheduler not available', 'error');
            return false;
        }

        // Validate arguments are indexed array
        if (!self::validateArgs($args)) {
            self::log("Invalid args format for {$hook} - must be indexed array", 'error');
            return false;
        }

        // Check if already scheduled - don't create duplicates
        if (self::isScheduled($hook, $args, $group)) {
            self::log(sprintf(
                'Skipped scheduling recurring: %s already scheduled | Args: %s | Group: %s',
                $hook,
                \wp_json_encode($args),
                $group
            ), 'debug');
            return false;
        }

        // Schedule the recurring action
        $action_id = as_schedule_recurring_action($timestamp, $interval, $hook, $args, $group);

        if ($action_id) {
            self::log(sprintf(
                'Scheduled recurring: %s starting %s every %d seconds | Args: %s | Group: %s | Action ID: %d',
                $hook,
                gmdate('Y-m-d H:i:s', $timestamp),
                $interval,
                \wp_json_encode($args),
                $group,
                $action_id
            ));
        }

        return $action_id;
    }

    /**
     * Schedule an action if not already scheduled
     *
     * Unlike scheduleSingle(), this does NOT unschedule existing - just skips if exists.
     * Use this when you want to ensure an action runs but don't want to reset the timer.
     *
     * @param string $hook      Hook name
     * @param int    $timestamp Unix timestamp
     * @param array  $args      Arguments
     * @param string $group     Group name
     * @return int|false        Action ID, or false if already scheduled or error
     */
    public static function scheduleIfNotExists(string $hook, int $timestamp, array $args = [], string $group = self::GROUP_BILLING)
    {
        if (!self::isAvailable()) {
            return false;
        }

        if (!self::validateArgs($args)) {
            self::log("Invalid args format for {$hook}", 'error');
            return false;
        }

        if (self::isScheduled($hook, $args, $group)) {
            self::log(sprintf(
                'Already scheduled: %s | Args: %s | Group: %s',
                $hook,
                \wp_json_encode($args),
                $group
            ), 'debug');
            return false;
        }

        return as_schedule_single_action($timestamp, $hook, $args, $group);
    }

    // =========================================================================
    // PUBLIC METHODS - UNSCHEDULING
    // =========================================================================

    /**
     * Unschedule all actions matching hook, args, and group
     *
     * @param string $hook  Hook name
     * @param array  $args  Arguments (must match exactly)
     * @param string $group Group name
     * @return void
     */
    public static function unscheduleAll(string $hook, array $args = [], string $group = self::GROUP_BILLING): void
    {
        if (!self::isAvailable() || !function_exists('as_unschedule_all_actions')) {
            return;
        }

        as_unschedule_all_actions($hook, $args, $group);

        // Clean up meta for subscription-specific actions
        if (!empty($args) && is_numeric($args[0])) {
            $meta_key = self::getMetaKey($hook);
            if ($meta_key) {
                delete_post_meta((int) $args[0], $meta_key);
            }
        }

        self::log(sprintf(
            'Unscheduled all: %s | Args: %s | Group: %s',
            $hook,
            \wp_json_encode($args),
            $group
        ), 'debug');
    }

    /**
     * Unschedule actions whose first argument is a subscription ID.
     *
     * Some hooks include extra arguments after the subscription ID, such as
     * renewal reminders: [$subscription_id, $days_before].
     *
     * @param string $hook            Hook name.
     * @param int    $subscription_id Subscription ID.
     * @param string $group           Action Scheduler group.
     * @return void
     */
    public static function unscheduleAllForSubscriptionArg(string $hook, int $subscription_id, string $group = self::GROUP_BILLING): void
    {
        // Step 1: exact single-arg form — covers every hook scheduled as
        // [$subscription_id]. Cheap indexed lookup.
        self::unscheduleAll($hook, [$subscription_id], $group);

        if (
            !self::isAvailable()
            || !function_exists('as_get_scheduled_actions')
            || !function_exists('as_unschedule_action')
            || !class_exists('\ActionScheduler')
            || !class_exists('\ActionScheduler_Store')
        ) {
            return;
        }

        // Step 2: known multi-arg forms, exact-args unschedule (no scan).
        // Renewal reminders are scheduled as [$id, $days_before] with the
        // CURRENT setting value (EmailManager::schedule_renewal_reminder).
        if (self::HOOK_SEND_RENEWAL_REMINDER === $hook && function_exists('arraysubs_get_setting')) {
            $days_before = (int) arraysubs_get_setting('emails.renewal_upcoming.days_before', 3);
            if ($days_before > 0 && function_exists('as_unschedule_all_actions')) {
                as_unschedule_all_actions($hook, [$subscription_id, $days_before], $group);
            }
        }

        // Step 3: the action id stored by scheduleSingle() — catches a stale
        // multi-arg schedule from an OLD setting value without any scan.
        $meta_key = self::getMetaKey($hook);
        if ($meta_key) {
            $stored_action_id = (int) get_post_meta($subscription_id, $meta_key, true);
            if ($stored_action_id > 0) {
                try {
                    $action = \ActionScheduler::store()->fetch_action($stored_action_id);
                    if (
                        $action
                        && !is_a($action, 'ActionScheduler_NullAction')
                        && $action->get_hook() === $hook
                        && (int) ($action->get_args()[0] ?? 0) === $subscription_id
                    ) {
                        \ActionScheduler::store()->cancel_action($stored_action_id);
                    }
                } catch (\Throwable $exception) {
                    self::log(
                        sprintf('Could not cancel stored action #%d for %s: %s', $stored_action_id, $hook, $exception->getMessage()),
                        'warning'
                    );
                }
            }
            delete_post_meta($subscription_id, $meta_key);
        }

        // Step 4: capped fallback for pathological leftovers (actions
        // scheduled by third-party code with extra args, or reminders from a
        // setting value changed more than once). The historical
        // per_page => -1 version fetched EVERY pending action for the hook —
        // with 50k queued renewals that was ~50k row fetches per cancel,
        // ten hooks deep. Direct prefix match on the stored JSON args:
        // AS encodes indexed args compactly, so this subscription's rows are
        // exactly '[<id>]' (already handled by step 1) or '[<id>,...]'.
        // Note: AS's own partial_args_matching => 'like' cannot express this
        // — it builds '%[<id>]%', which never matches multi-arg rows.
        // Per-candidate first-arg verification below guards against any
        // encoding drift. Emails get a higher cap because stale-days_before
        // reminders are the one legitimate multi-arg population.
        global $wpdb;

        $fallback_cap  = self::GROUP_EMAILS === $group ? 200 : 50;
        $actions_table = $wpdb->prefix . 'actionscheduler_actions';
        $groups_table  = $wpdb->prefix . 'actionscheduler_groups';

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Targeted multi-arg fallback; AS query API cannot prefix-match indexed args.
        $action_ids = (array) $wpdb->get_col($wpdb->prepare(
            "SELECT a.action_id
             FROM {$actions_table} a
             LEFT JOIN {$groups_table} g ON g.group_id = a.group_id
             WHERE a.hook = %s
               AND a.status = %s
               AND g.slug = %s
               AND a.args LIKE %s
             LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $hook,
            \ActionScheduler_Store::STATUS_PENDING,
            $group,
            '[' . $wpdb->esc_like((string) $subscription_id) . ',%',
            $fallback_cap
        ));

        foreach ($action_ids as $action_id) {
            try {
                $action = \ActionScheduler::store()->fetch_action((int) $action_id);
            } catch (\Throwable $exception) {
                self::log(
                    sprintf('Could not inspect action #%d while unscheduling %s: %s', (int) $action_id, $hook, $exception->getMessage()),
                    'warning'
                );
                continue;
            }

            $args = $action->get_args();

            if ((int) ($args[0] ?? 0) !== $subscription_id) {
                continue;
            }

            as_unschedule_action($hook, $args, $group);
        }
    }

    /**
     * Unschedule all actions for a subscription
     *
     * Useful when cancelling or deleting a subscription.
     *
     * @param int $subscription_id Subscription ID
     * @return void
     */
    public static function unscheduleAllForSubscription(int $subscription_id): void
    {
        $hooks = [
            self::HOOK_PROCESS_RENEWAL => self::GROUP_RENEWALS,
            self::HOOK_GENERATE_RENEWAL_INVOICE => self::GROUP_BILLING,
            self::HOOK_PROCESS_TRIAL_CONVERSION => self::GROUP_BILLING,
            self::HOOK_CANCEL_SUBSCRIPTION => self::GROUP_STATUS,
            self::HOOK_EXPIRE_SUBSCRIPTION => self::GROUP_STATUS,
            self::HOOK_RESUME_SUBSCRIPTION => self::GROUP_STATUS,
            self::HOOK_PROCESS_SKIPPED_CYCLE => self::GROUP_BILLING,
            self::HOOK_SEND_RENEWAL_REMINDER => self::GROUP_EMAILS,
            self::HOOK_SEND_EXPIRING_SOON => self::GROUP_EMAILS,
            self::HOOK_SEND_STRIPE_RENEWAL_VERIFICATION => self::GROUP_EMAILS,
            self::HOOK_GATEWAY_META_RETRY => self::GROUP_GATEWAY,
            self::HOOK_RETRY_GATEWAY_REMOTE_CANCELLATION => self::GROUP_GATEWAY,
            self::HOOK_RETRY_AUTO_DOWNGRADE => self::GROUP_STATUS,
            // HOOK_HOLD_SUBSCRIPTION is intentionally absent: nothing
            // schedules it, so sweeping it would waste a teardown scan.
            // HOOK_EXPIRE_PADDLE_PLAN_SWITCH_CHECKOUT is also intentionally
            // absent. A remotely prepared checkout can remain payable after
            // local teardown and its exact recovery action must survive until
            // the provider transaction is conclusively closed or compensated.
        ];

        foreach ($hooks as $hook => $group) {
            self::unscheduleAllForSubscriptionArg($hook, $subscription_id, $group);
        }

        self::log(sprintf(
            'Unscheduled all actions for subscription #%d',
            $subscription_id
        ));
    }

    // =========================================================================
    // PUBLIC METHODS - QUERY
    // =========================================================================

    /**
     * Check if an action is scheduled
     *
     * @param string $hook  Hook name
     * @param array  $args  Arguments
     * @param string $group Group name
     * @return bool
     */
    public static function isScheduled(string $hook, array $args = [], string $group = self::GROUP_BILLING): bool
    {
        if (!self::isAvailable() || !function_exists('as_has_scheduled_action')) {
            return false;
        }

        return as_has_scheduled_action($hook, $args, $group);
    }

    /**
     * Check for an unfinished action whose indexed arguments begin with a prefix.
     *
     * Action Scheduler's exact helper cannot find a recovery action when only
     * its stable identity arguments are known and a later attempt argument may
     * differ. Use its JSON-aware query API, then defensively verify the fetched
     * action arguments before accepting either pending or in-progress work.
     * Completed, failed, and cancelled actions never satisfy this query.
     *
     * @param string $hook        Hook name.
     * @param array  $args_prefix Non-empty indexed argument prefix.
     * @param string $group       Action Scheduler group.
     * @return bool
     */
    public static function isScheduledWithArgsPrefix(
        string $hook,
        array $args_prefix,
        string $group = self::GROUP_BILLING
    ): bool {
        if (
            !self::isAvailable()
            || !class_exists('\ActionScheduler')
            || !class_exists('\ActionScheduler_Store')
            || $hook === ''
            || $group === ''
            || $args_prefix === []
            || array_values($args_prefix) !== $args_prefix
        ) {
            return false;
        }

        foreach ($args_prefix as $value) {
            if (!is_int($value) && !is_float($value) && !is_string($value) && !is_bool($value)) {
                return false;
            }
        }

        global $wpdb;
        if (!$wpdb instanceof \wpdb) {
            return false;
        }

        $encoded_prefix = wp_json_encode(
            $args_prefix,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );
        if (!is_string($encoded_prefix) || !str_ends_with($encoded_prefix, ']')) {
            return false;
        }

        $actions_table = $wpdb->prefix . 'actionscheduler_actions';
        $groups_table = $wpdb->prefix . 'actionscheduler_groups';
        $encoded_prefix_like = $wpdb->esc_like(substr($encoded_prefix, 0, -1) . ',') . '%';

        try {
            // Action Scheduler has exact and associative partial-args queries,
            // but no indexed-prefix API. Keep the narrow storage query here in
            // the shared scheduler boundary, then fetch and verify each action
            // through Action Scheduler itself before accepting it.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Centralized indexed-prefix lookup unsupported by Action Scheduler's public query API.
            $action_ids = (array) $wpdb->get_col($wpdb->prepare(
                "SELECT a.action_id
                 FROM {$actions_table} a
                 INNER JOIN {$groups_table} g ON g.group_id = a.group_id
                 WHERE a.hook = %s
                   AND g.slug = %s
                   AND a.status IN (%s, %s)
                   AND (
                       COALESCE(a.extended_args, a.args) = %s
                       OR COALESCE(a.extended_args, a.args) LIKE %s
                   )
                 LIMIT 10", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                $hook,
                $group,
                \ActionScheduler_Store::STATUS_PENDING,
                \ActionScheduler_Store::STATUS_RUNNING,
                $encoded_prefix,
                $encoded_prefix_like
            ));
        } catch (\Throwable $throwable) {
            self::log(sprintf(
                'Could not query scheduled action prefix for %s: %s',
                $hook,
                $throwable->getMessage()
            ), 'error');
            return false;
        }

        foreach ($action_ids as $action_id) {
            try {
                $action = \ActionScheduler::store()->fetch_action(absint($action_id));
            } catch (\Throwable) {
                continue;
            }

            if (!is_object($action) || !method_exists($action, 'get_args')) {
                continue;
            }

            if (array_slice($action->get_args(), 0, count($args_prefix)) !== $args_prefix) {
                continue;
            }

            return true;
        }

        return false;
    }

    /**
     * Get next scheduled time for an action
     *
     * @param string $hook  Hook name
     * @param array  $args  Arguments
     * @param string $group Group name
     * @return int|false    Timestamp or false
     */
    public static function getNextScheduledTime(string $hook, array $args = [], string $group = self::GROUP_BILLING)
    {
        if (!self::isAvailable() || !function_exists('as_next_scheduled_action')) {
            return false;
        }

        return as_next_scheduled_action($hook, $args, $group);
    }

    /**
     * Get the time of the next PENDING occurrence of an action.
     *
     * as_next_scheduled_action() answers true while a matching action runs,
     * even when a pending one is queued as well, so it cannot tell "queued"
     * from "running". This looks at pending actions only.
     *
     * @param string $hook  Hook name
     * @param array  $args  Arguments
     * @param string $group Group name
     * @return int|null Unix timestamp, or null when nothing is pending
     */
    public static function getNextPendingTime(string $hook, array $args = [], string $group = self::GROUP_BILLING): ?int
    {
        $next = self::getNextPendingAction($hook, $args, $group);

        return null !== $next ? $next['timestamp'] : null;
    }

    /**
     * Get the ID and time of the next PENDING occurrence of an action.
     *
     * @param string $hook  Hook name
     * @param array  $args  Arguments
     * @param string $group Group name
     * @return array{id: int, timestamp: int}|null Null when nothing is pending
     */
    public static function getNextPendingAction(string $hook, array $args = [], string $group = self::GROUP_BILLING): ?array
    {
        if (!self::isAvailable() || !function_exists('as_get_scheduled_actions') || !class_exists('\ActionScheduler_Store')) {
            return null;
        }

        $query = [
            'hook'     => $hook,
            'group'    => $group,
            'status'   => \ActionScheduler_Store::STATUS_PENDING,
            'orderby'  => 'date',
            'order'    => 'ASC',
            'per_page' => 1,
        ];

        if (!empty($args)) {
            $query['args'] = $args;
        }

        foreach (as_get_scheduled_actions($query, 'objects') as $action_id => $action) {
            $schedule = is_object($action) && method_exists($action, 'get_schedule') ? $action->get_schedule() : null;
            $date     = is_object($schedule) && method_exists($schedule, 'get_date') ? $schedule->get_date() : null;

            if ($date instanceof \DateTimeInterface) {
                return ['id' => (int) $action_id, 'timestamp' => $date->getTimestamp()];
            }
        }

        return null;
    }

    /**
     * Whether Action Scheduler is running (in progress) an occurrence of an
     * action that was scheduled for the given moment.
     *
     * The queue runner marks an action in progress before it fires the hook,
     * so a handler can tell which queued occurrence it is running. A hook
     * fired outside Action Scheduler has no such occurrence.
     *
     * @param string $hook      Hook name
     * @param array  $args      Arguments
     * @param string $group     Group name
     * @param int    $timestamp Scheduled Unix timestamp of the occurrence
     * @return bool
     */
    public static function isRunningAt(string $hook, array $args, string $group, int $timestamp): bool
    {
        if (
            $timestamp <= 0
            || !self::isAvailable()
            || !function_exists('as_get_scheduled_actions')
            || !class_exists('\ActionScheduler_Store')
        ) {
            return false;
        }

        $query = [
            'hook'     => $hook,
            'group'    => $group,
            'status'   => \ActionScheduler_Store::STATUS_RUNNING,
            'orderby'  => 'date',
            'order'    => 'ASC',
            'per_page' => 10,
        ];

        if (!empty($args)) {
            $query['args'] = $args;
        }

        foreach (as_get_scheduled_actions($query, 'objects') as $action) {
            $schedule = is_object($action) && method_exists($action, 'get_schedule') ? $action->get_schedule() : null;
            $date     = is_object($schedule) && method_exists($schedule, 'get_date') ? $schedule->get_date() : null;

            if ($date instanceof \DateTimeInterface && $date->getTimestamp() === $timestamp) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get all scheduled actions for a subscription
     *
     * @param int $subscription_id Subscription ID
     * @return array Array of scheduled action info
     */
    public static function getScheduledForSubscription(int $subscription_id): array
    {
        if (!self::isAvailable() || !function_exists('as_get_scheduled_actions')) {
            return [];
        }

        $scheduled = [];
        $hooks = [
            self::HOOK_PROCESS_RENEWAL,
            self::HOOK_GENERATE_RENEWAL_INVOICE,
            self::HOOK_PROCESS_TRIAL_CONVERSION,
            self::HOOK_CANCEL_SUBSCRIPTION,
            self::HOOK_HOLD_SUBSCRIPTION,
            self::HOOK_EXPIRE_SUBSCRIPTION,
            self::HOOK_SEND_RENEWAL_REMINDER,
            self::HOOK_SEND_EXPIRING_SOON,
        ];

        foreach ($hooks as $hook) {
            $next_time = self::getNextScheduledTime($hook, [$subscription_id], self::getGroupForHook($hook));
            if ($next_time) {
                $scheduled[$hook] = [
                    'timestamp' => $next_time,
                    'datetime' => gmdate('Y-m-d H:i:s', $next_time),
                ];
            }
        }

        return $scheduled;
    }

    // =========================================================================
    // PUBLIC METHODS - EXECUTION LOCKS (Prevent concurrent execution)
    // =========================================================================

    /**
     * Acquire a lock before processing an action
     *
     * Uses ATOMIC database operation to prevent race conditions.
     * This is bulletproof against:
     * - Multiple simultaneous calls from Action Scheduler
     * - 3rd party plugins triggering the same hook
     * - Concurrent cron requests
     *
     * @param string $hook        Hook name.
     * @param array  $args        Arguments.
     * @param int    $ttl_seconds Lease duration in seconds.
     * @return bool True if lock acquired, false if already locked.
     */
    public static function acquireLock(
        string $hook,
        array $args = [],
        int $ttl_seconds = self::LOCK_EXPIRATION
    ): bool
    {
        global $wpdb;

        $lock_key = self::getLockKey($hook, $args);

        $ttl_seconds = max(30, min(HOUR_IN_SECONDS, $ttl_seconds));

        if (isset(self::$lockDepth[$lock_key])) {
            if (!self::refreshLock($hook, $args, $ttl_seconds)) {
                unset(self::$lockDepth[$lock_key], self::$lockOwners[$lock_key]);

                return false;
            }

            ++self::$lockDepth[$lock_key];
            return true;
        }

        // Validate wpdb is available
        if (!$wpdb || !($wpdb instanceof \wpdb)) {
            self::log(sprintf(
                'Lock acquisition failed for %s - wpdb not available',
                $hook
            ), 'error');
            return false;
        }

        $expiration = time() + $ttl_seconds;
        $transient_key = '_transient_' . $lock_key;
        $owner_token = function_exists('wp_generate_uuid4')
            ? wp_generate_uuid4()
            : hash('sha256', uniqid($lock_key, true));
        $lock_value = $expiration . '|' . $owner_token;

        // ATOMIC OPERATION: Try to insert lock, fail if exists and not expired
        // This prevents race conditions between check and set

        // First, clean up any expired or malformed lock. A zero/non-numeric
        // expiry can otherwise make INSERT IGNORE reject this lifecycle key
        // forever, because it will never become a valid expiring lease.
        $current_time = time();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic lock cleanup requires direct query
        $deleted = $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->options}
             WHERE option_name = %s
             AND (
                CAST(SUBSTRING_INDEX(option_value, '|', 1) AS UNSIGNED) < %d
                OR CAST(SUBSTRING_INDEX(option_value, '|', 1) AS UNSIGNED) = 0
                OR SUBSTRING_INDEX(option_value, '|', 1) NOT REGEXP '^[0-9]+$'
                OR (
                    LOCATE('|', option_value) > 0
                    AND (
                        SUBSTRING_INDEX(option_value, '|', -1) = ''
                        OR LENGTH(option_value) - LENGTH(REPLACE(option_value, '|', '')) <> 1
                    )
                )
             )",
            $transient_key,
            $current_time
        ));

        // Check for database errors during cleanup
        if ($deleted === false && $wpdb->last_error) {
            self::log(sprintf(
                'Lock cleanup failed for %s | Error: %s',
                $hook,
                $wpdb->last_error
            ), 'error');
            // Continue anyway - might still succeed
        }

        // Now try to insert atomically - this will fail if lock exists
        // Using INSERT IGNORE ensures atomicity - either we get it or we don't
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic lock acquisition requires direct query
        $result = $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, %s)",
            $transient_key,
            $lock_value,
            'no'
        ));

        // Check for database errors
        if ($result === false || $wpdb->last_error) {
            self::log(sprintf(
                'Lock acquisition query failed for %s | Error: %s',
                $hook,
                $wpdb->last_error ?: 'Unknown error'
            ), 'error');
            return false;
        }

        // If insert succeeded (1 row affected), we got the lock
        if ($result === 1) {
            self::$lockDepth[$lock_key] = 1;
            self::$lockOwners[$lock_key] = $owner_token;

            // NOTE: the historical LOCK_TIMEOUT_PREFIX companion transient was
            // removed — nothing ever read it back, and it cost two extra
            // writes per acquire/release on every locked action.
            self::log(sprintf(
                'Lock acquired for %s | Args: %s | Expires: %s (%d seconds)',
                $hook,
                wp_json_encode($args),
                gmdate('Y-m-d H:i:s', $expiration),
                $ttl_seconds
            ), 'debug');

            return true;
        }

        // Lock exists and is not expired (result was 0 - no rows inserted)
        self::log(sprintf(
            'Lock already exists for %s | Args: %s | Another process is handling this',
            $hook,
            wp_json_encode($args)
        ), 'warning');

        return false;
    }

    /**
     * Release a lock after processing an action
     *
     * Always call this after your action handler completes (success or failure).
     * Use in a finally block to ensure release even on exceptions.
     *
     * @param string $hook Hook name
     * @param array  $args Arguments
     * @return void
     */
    public static function releaseLock(string $hook, array $args = []): void
    {
        global $wpdb;

        $lock_key = self::getLockKey($hook, $args);

        if ((self::$lockDepth[$lock_key] ?? 0) > 1) {
            --self::$lockDepth[$lock_key];
            return;
        }

        $owner_token = (string) (self::$lockOwners[$lock_key] ?? '');
        unset(self::$lockDepth[$lock_key], self::$lockOwners[$lock_key]);

        if ($owner_token === '') {
            return;
        }

        // Validate wpdb is available
        if (!$wpdb || !($wpdb instanceof \wpdb)) {
            self::log(sprintf(
                'Lock release failed for %s - wpdb not available',
                $hook
            ), 'error');
            return;
        }

        $transient_key = '_transient_' . $lock_key;

        // Delete directly from options table for atomic release
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic lock release requires direct query
        $result = $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->options}
             WHERE option_name = %s
             AND SUBSTRING_INDEX(option_value, '|', -1) = %s",
            $transient_key,
            $owner_token
        ));

        // Check for database errors
        if ($result === false && $wpdb->last_error) {
            self::log(sprintf(
                'Lock release query failed for %s | Error: %s',
                $hook,
                $wpdb->last_error
            ), 'error');
        }

        self::log(sprintf(
            'Lock released for %s | Args: %s | Rows deleted: %d',
            $hook,
            wp_json_encode($args),
            $result !== false ? $result : 0
        ), 'debug');
    }

    /**
     * Whether this PHP request still owns an exact lifecycle lock.
     *
     * The database lease is refreshed before returning true, so callers never
     * authorize an internal bypass from process-local state after the lease has
     * expired or moved to another request.
     *
     * @param string $hook        Lock namespace.
     * @param array  $args        Exact indexed lock arguments.
     * @param int    $ttl_seconds Refreshed lease duration.
     * @return bool
     */
    public static function ownsLock(
        string $hook,
        array $args = [],
        int $ttl_seconds = self::LOCK_EXPIRATION
    ): bool {
        $lock_key = self::getLockKey($hook, $args);
        if (
            empty(self::$lockOwners[$lock_key])
            || empty(self::$lockDepth[$lock_key])
        ) {
            return false;
        }

        return self::refreshLock($hook, $args, $ttl_seconds);
    }

    /**
     * Refresh a request-owned lifecycle lock without changing its owner.
     *
     * Refresh is an atomic compare-and-update. If the lease expired and was
     * acquired by another request, this method fails and never extends or
     * deletes the new owner's lock.
     *
     * @param string $hook        Hook name.
     * @param array  $args        Arguments.
     * @param int    $ttl_seconds Lease duration in seconds.
     * @return bool True when this request still owns the refreshed lock.
     */
    public static function refreshLock(
        string $hook,
        array $args = [],
        int $ttl_seconds = self::LOCK_EXPIRATION
    ): bool {
        global $wpdb;

        $lock_key = self::getLockKey($hook, $args);
        $owner_token = (string) (self::$lockOwners[$lock_key] ?? '');
        if (
            $owner_token === ''
            || !isset(self::$lockDepth[$lock_key])
            || !$wpdb instanceof \wpdb
        ) {
            return false;
        }

        $ttl_seconds = max(30, min(HOUR_IN_SECONDS, $ttl_seconds));
        $expiration = time() + $ttl_seconds;
        $transient_key = '_transient_' . $lock_key;

        // Preserve a longer request-owned lease. Nested callers commonly use
        // the default TTL, but must not shorten an outer provider operation's
        // hour-long protection while money movement is still in flight.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic owner-scoped lease refresh requires a direct query.
        $updated = $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->options}
             SET option_value = CONCAT(
                GREATEST(
                    CAST(SUBSTRING_INDEX(option_value, '|', 1) AS UNSIGNED),
                    %d
                ),
                '|',
                %s
             )
             WHERE option_name = %s
             AND SUBSTRING_INDEX(option_value, '|', -1) = %s
             AND CAST(SUBSTRING_INDEX(option_value, '|', 1) AS UNSIGNED) >= %d",
            $expiration,
            $owner_token,
            $transient_key,
            $owner_token,
            time()
        ));

        if ($updated === 1) {
            return true;
        }

        if ($updated === false) {
            return false;
        }

        // MySQL reports zero affected rows when an immediate refresh computes
        // the same value. Re-read the exact row so that case remains valid
        // without treating a different owner as success.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Owner verification must read the lock row directly.
        $stored_value = $wpdb->get_var($wpdb->prepare(
            "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
            $transient_key
        ));

        if (!is_string($stored_value)) {
            return false;
        }

        $stored_parts = explode('|', $stored_value, 2);

        return 2 === count($stored_parts)
            && hash_equals($owner_token, $stored_parts[1])
            && self::parseLockExpiration($stored_value) >= $expiration;
    }

    /**
     * Check if an action is currently locked
     *
     * @param string $hook Hook name
     * @param array  $args Arguments
     * @return bool
     */
    public static function isLocked(string $hook, array $args = []): bool
    {
        global $wpdb;

        // Validate wpdb is available
        if (!$wpdb || !($wpdb instanceof \wpdb)) {
            self::log(sprintf(
                'Lock check failed for %s - wpdb not available',
                $hook
            ), 'error');
            return false; // Assume unlocked if we can't check
        }

        $lock_key = self::getLockKey($hook, $args);
        $transient_key = '_transient_' . $lock_key;

        // Check if lock exists and is not expired
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Lock status check requires direct query
        $lock_expiration = $wpdb->get_var($wpdb->prepare(
            'SELECT option_value FROM ' . $wpdb->options . ' WHERE option_name = %s',
            $transient_key
        ));

        // Check for database errors
        if ($lock_expiration === null && $wpdb->last_error) {
            self::log(sprintf(
                'Lock check query failed for %s | Error: %s',
                $hook,
                $wpdb->last_error
            ), 'error');
            return false; // Assume unlocked on error
        }

        if ($lock_expiration === null) {
            return false;
        }

        // Validate expiration is numeric
        $expiration_time = self::parseLockExpiration((string) $lock_expiration);
        if ($expiration_time <= 0) {
            self::log(sprintf(
                'Invalid lock expiration value for %s: %s',
                $hook,
                $lock_expiration
            ), 'error');
            // Delete only the malformed value read above. A concurrent acquire
            // may already have replaced it with a valid owner-scoped lease.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic malformed-lock cleanup requires a direct query.
            $wpdb->query($wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s",
                $transient_key,
                (string) $lock_expiration
            ));
            return false;
        }
        $current_time = time();

        // Check if expired
        if ($expiration_time < $current_time) {
            // Clean up expired lock
            // Delete only the exact expired value read above. A refreshed or
            // newly acquired owner must survive this cleanup attempt.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic expired-lock cleanup requires a direct query.
            $wpdb->query($wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s",
                $transient_key,
                (string) $lock_expiration
            ));
            return false;
        }

        return true;
    }

    /**
     * Force release a lock (use with caution - admin tools only)
     *
     * @param string $hook Hook name
     * @param array  $args Arguments
     * @return void
     */
    public static function forceReleaseLock(string $hook, array $args = []): void
    {
        global $wpdb;

        $lock_key = self::getLockKey($hook, $args);
        unset(self::$lockDepth[$lock_key], self::$lockOwners[$lock_key]);

        if ($wpdb instanceof \wpdb) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Explicit administrative force-release requires a direct query.
            $wpdb->delete(
                $wpdb->options,
                ['option_name' => '_transient_' . $lock_key],
                ['%s']
            );
        }

        self::log(sprintf(
            'Lock FORCE released for %s | Args: %s',
            $hook,
            wp_json_encode($args)
        ), 'warning');
    }

    /**
     * Get lock status with details
     *
     * @param string $hook Hook name
     * @param array  $args Arguments
     * @return array{locked: bool, expires_at: int|null, expires_in: int|null}
     */
    public static function getLockStatus(string $hook, array $args = []): array
    {
        global $wpdb;

        // Default unlocked response
        $default_response = [
            'locked' => false,
            'expires_at' => null,
            'expires_in' => null,
        ];

        // Validate wpdb is available
        if (!$wpdb || !($wpdb instanceof \wpdb)) {
            self::log(sprintf(
                'Lock status check failed for %s - wpdb not available',
                $hook
            ), 'error');
            return $default_response;
        }

        $lock_key = self::getLockKey($hook, $args);
        $transient_key = '_transient_' . $lock_key;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Lock status check requires direct query
        $lock_expiration = $wpdb->get_var($wpdb->prepare(
            'SELECT option_value FROM ' . $wpdb->options . ' WHERE option_name = %s',
            $transient_key
        ));

        // Check for database errors
        if ($lock_expiration === null && $wpdb->last_error) {
            self::log(sprintf(
                'Lock status query failed for %s | Error: %s',
                $hook,
                $wpdb->last_error
            ), 'error');
            return $default_response;
        }

        if ($lock_expiration === null) {
            return $default_response;
        }

        $expiration_time = self::parseLockExpiration((string) $lock_expiration);
        if ($expiration_time <= 0) {
            return $default_response;
        }
        $current_time = time();

        if ($expiration_time < $current_time) {
            return $default_response;
        }

        return [
            'locked' => true,
            'expires_at' => $expiration_time,
            'expires_in' => $expiration_time - $current_time,
        ];
    }

    /**
     * Clean up all expired locks across the system
     *
     * This should be called periodically (e.g., via cron) to clean up
     * locks that weren't properly released due to fatal errors, crashes, etc.
     *
     * @return int Number of locks cleaned up
     */
    public static function cleanupExpiredLocks(): int
    {
        global $wpdb;

        if (!$wpdb || !($wpdb instanceof \wpdb)) {
            return 0;
        }

        $current_time = time();
        $lock_pattern = '_transient_' . self::LOCK_PREFIX . '%';

        // Delete all expired locks in one query
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Batch lock cleanup requires direct query
        $deleted = $wpdb->query($wpdb->prepare(
            'DELETE FROM ' . $wpdb->options . '
             WHERE option_name LIKE %s
             AND CAST(SUBSTRING_INDEX(option_value, \'|\', 1) AS UNSIGNED) > 0
             AND CAST(SUBSTRING_INDEX(option_value, \'|\', 1) AS UNSIGNED) < %d',
            $lock_pattern,
            $current_time
        ));

        if ($deleted && $deleted > 0) {
            self::log(sprintf(
                'Cleaned up %d expired lock(s)',
                $deleted
            ), 'info');
        }

        return $deleted !== false ? (int) $deleted : 0;
    }

    /**
     * Get all active locks (for debugging/monitoring)
     *
     * @return array Array of active locks with their details
     */
    public static function getAllActiveLocks(): array
    {
        global $wpdb;

        if (!$wpdb || !($wpdb instanceof \wpdb)) {
            return [];
        }

        $current_time = time();
        $lock_pattern = '_transient_' . self::LOCK_PREFIX . '%';

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Lock listing requires direct query
        $results = $wpdb->get_results($wpdb->prepare(
            'SELECT option_name, option_value
             FROM ' . $wpdb->options . '
             WHERE option_name LIKE %s
             AND CAST(SUBSTRING_INDEX(option_value, \'|\', 1) AS UNSIGNED) > 0
             AND CAST(SUBSTRING_INDEX(option_value, \'|\', 1) AS UNSIGNED) >= %d
             ORDER BY CAST(SUBSTRING_INDEX(option_value, \'|\', 1) AS UNSIGNED) ASC',
            $lock_pattern,
            $current_time
        ), ARRAY_A);

        if (!$results) {
            return [];
        }

        $locks = [];
        foreach ($results as $row) {
            $lock_name = str_replace('_transient_' . self::LOCK_PREFIX, '', $row['option_name']);
            $expiration = self::parseLockExpiration((string) $row['option_value']);

            $locks[] = [
                'key' => $lock_name,
                'expires_at' => $expiration,
                'expires_in' => $expiration - $current_time,
                'expires_at_formatted' => gmdate('Y-m-d H:i:s', $expiration),
            ];
        }

        return $locks;
    }

    // =========================================================================
    // PUBLIC METHODS - UTILITIES
    // =========================================================================

    /**
     * Check if Action Scheduler is available
     *
     * @return bool
     */
    public static function isAvailable(): bool
    {
        return self::hasApiFunctions() && self::isInitialized();
    }

    /**
     * Check whether Action Scheduler API functions are loaded.
     *
     * @return bool
     */
    public static function hasApiFunctions(): bool
    {
        return function_exists('as_schedule_single_action');
    }

    /**
     * Check whether the Action Scheduler data store has been initialized.
     *
     * @return bool
     */
    public static function isInitialized(): bool
    {
        return \did_action('action_scheduler_init') > 0;
    }

    /**
     * Get all defined hooks
     *
     * @return array
     */
    public static function getDefinedHooks(): array
    {
        return [
            'HOOK_PROCESS_RENEWAL' => self::HOOK_PROCESS_RENEWAL,
            'HOOK_PROCESS_TRIAL_CONVERSION' => self::HOOK_PROCESS_TRIAL_CONVERSION,
            'HOOK_PROCESS_TRIAL_CONVERSIONS' => self::HOOK_PROCESS_TRIAL_CONVERSIONS,
            'HOOK_GENERATE_UPCOMING_RENEWALS' => self::HOOK_GENERATE_UPCOMING_RENEWALS,
            'HOOK_GENERATE_RENEWAL_INVOICE' => self::HOOK_GENERATE_RENEWAL_INVOICE,
            'HOOK_CHECK_OVERDUE_RENEWALS' => self::HOOK_CHECK_OVERDUE_RENEWALS,
            'HOOK_CANCEL_SUBSCRIPTION' => self::HOOK_CANCEL_SUBSCRIPTION,
            'HOOK_HOLD_SUBSCRIPTION' => self::HOOK_HOLD_SUBSCRIPTION,
            'HOOK_EXPIRE_SUBSCRIPTION' => self::HOOK_EXPIRE_SUBSCRIPTION,
            'HOOK_SEND_RENEWAL_REMINDER' => self::HOOK_SEND_RENEWAL_REMINDER,
            'HOOK_SEND_PAYMENT_FAILED' => self::HOOK_SEND_PAYMENT_FAILED,
            'HOOK_SEND_EXPIRING_SOON' => self::HOOK_SEND_EXPIRING_SOON,
            'HOOK_RECONCILE_EXPIRING_SOON' => self::HOOK_RECONCILE_EXPIRING_SOON,
            'HOOK_SEND_PLUGIN_NOTIFICATION_SETTINGS' => self::HOOK_SEND_PLUGIN_NOTIFICATION_SETTINGS,
            'HOOK_SEND_STRIPE_RENEWAL_VERIFICATION' => self::HOOK_SEND_STRIPE_RENEWAL_VERIFICATION,
            'HOOK_CLEANUP_OLD_DATA' => self::HOOK_CLEANUP_OLD_DATA,
            'HOOK_RESUME_SUBSCRIPTION' => self::HOOK_RESUME_SUBSCRIPTION,
            'HOOK_PROCESS_SKIPPED_CYCLE' => self::HOOK_PROCESS_SKIPPED_CYCLE,
            'HOOK_EXPIRE_STORE_CREDITS' => self::HOOK_EXPIRE_STORE_CREDITS,
            'HOOK_SEND_CREDIT_EXPIRING' => self::HOOK_SEND_CREDIT_EXPIRING,
            'HOOK_CLEANUP_WEBHOOK_EVENTS' => self::HOOK_CLEANUP_WEBHOOK_EVENTS,
            'HOOK_GATEWAY_RECONCILE' => self::HOOK_GATEWAY_RECONCILE,
            'HOOK_AUTO_HEAL_STRIPE_SECONDARY_WEBHOOK' => self::HOOK_AUTO_HEAL_STRIPE_SECONDARY_WEBHOOK,
            'HOOK_GATEWAY_META_RETRY' => self::HOOK_GATEWAY_META_RETRY,
            'HOOK_RETRY_GATEWAY_REMOTE_CANCELLATION' => self::HOOK_RETRY_GATEWAY_REMOTE_CANCELLATION,
            'HOOK_RETRY_AUTO_DOWNGRADE' => self::HOOK_RETRY_AUTO_DOWNGRADE,
            'HOOK_EXPIRE_PADDLE_PLAN_SWITCH_CHECKOUT' => self::HOOK_EXPIRE_PADDLE_PLAN_SWITCH_CHECKOUT,
            'HOOK_SWEEP_PADDLE_PLAN_SWITCH_CHECKOUTS' => self::HOOK_SWEEP_PADDLE_PLAN_SWITCH_CHECKOUTS,
            'HOOK_SWEEP_STRIPE_RENEWAL_VERIFICATIONS' => self::HOOK_SWEEP_STRIPE_RENEWAL_VERIFICATIONS,
            'HOOK_RETRY_PLAN_SWITCH_FINALIZATION' => self::HOOK_RETRY_PLAN_SWITCH_FINALIZATION,
            'HOOK_SWEEP_PLAN_SWITCH_FINALIZATIONS' => self::HOOK_SWEEP_PLAN_SWITCH_FINALIZATIONS,
            'HOOK_BACKFILL_RETENTION_LOGS' => self::HOOK_BACKFILL_RETENTION_LOGS,
            'HOOK_RETRY_RETENTION_EVENT' => self::HOOK_RETRY_RETENTION_EVENT,
            'HOOK_SWEEP_RETENTION_EVENT_OUTBOX' => self::HOOK_SWEEP_RETENTION_EVENT_OUTBOX,
            'HOOK_DAILY_MAINTENANCE' => self::HOOK_DAILY_MAINTENANCE,
            'HOOK_PRUNE_JOB_LOGS' => self::HOOK_PRUNE_JOB_LOGS,
            'HOOK_PRUNE_CHECKOUT_UPLOADS' => self::HOOK_PRUNE_CHECKOUT_UPLOADS,
            'HOOK_DELIVER_WEBHOOK' => self::HOOK_DELIVER_WEBHOOK,
            'HOOK_SWEEP_WEBHOOK_DELIVERIES' => self::HOOK_SWEEP_WEBHOOK_DELIVERIES,
            'HOOK_PRUNE_WEBHOOK_DELIVERIES' => self::HOOK_PRUNE_WEBHOOK_DELIVERIES,
            'HOOK_RESPREAD_RENEWALS' => self::HOOK_RESPREAD_RENEWALS,
            'HOOK_REPLAY_ORDER_REFUND' => self::HOOK_REPLAY_ORDER_REFUND,
            'HOOK_REPLAY_ORDER_PAID_PROCESSING' => self::HOOK_REPLAY_ORDER_PAID_PROCESSING,
            // Lock-only namespaces (never scheduled, valid for acquireLock).
            'HOOK_SUBSCRIPTION_MUTATION' => self::HOOK_SUBSCRIPTION_MUTATION,
            'HOOK_CUSTOMER_CREDIT_MUTATION' => self::HOOK_CUSTOMER_CREDIT_MUTATION,
            'HOOK_ORDER_CREDIT_MUTATION' => self::HOOK_ORDER_CREDIT_MUTATION,
            'HOOK_DEVELOPER_ORDER_MUTATION' => self::HOOK_DEVELOPER_ORDER_MUTATION,
            'HOOK_FEATURE_USAGE_MUTATION' => self::HOOK_FEATURE_USAGE_MUTATION,
            'HOOK_FEATURE_CONFIGURATION_MUTATION' => self::HOOK_FEATURE_CONFIGURATION_MUTATION,
            'HOOK_FEATURE_ACCESS_MUTATION' => self::HOOK_FEATURE_ACCESS_MUTATION,
            'HOOK_DEVELOPER_CUSTOMER_MUTATION' => self::HOOK_DEVELOPER_CUSTOMER_MUTATION,
            'HOOK_RENEWAL_INVOICE_CREATION' => self::HOOK_RENEWAL_INVOICE_CREATION,
            'HOOK_ORDER_PAID_PROCESSING' => self::HOOK_ORDER_PAID_PROCESSING,
            'HOOK_GATEWAY_ORDER_PAYMENT' => self::HOOK_GATEWAY_ORDER_PAYMENT,
            'HOOK_SCHEDULE_GATEWAY_RECURRING_JOBS' => self::HOOK_SCHEDULE_GATEWAY_RECURRING_JOBS,
            'HOOK_ORDER_REFUND_CREATION' => self::HOOK_ORDER_REFUND_CREATION,
            'HOOK_CHECKOUT_SUBSCRIPTION_CREATION' => self::HOOK_CHECKOUT_SUBSCRIPTION_CREATION,
            'HOOK_MEMBER_DOWNLOAD_ACCESS' => self::HOOK_MEMBER_DOWNLOAD_ACCESS,
            'HOOK_SWEEP_BILLING_CONTEXT_RECOVERY' => self::HOOK_SWEEP_BILLING_CONTEXT_RECOVERY,
            'HOOK_RECOVER_BILLING_CONTEXT' => self::HOOK_RECOVER_BILLING_CONTEXT,
        ];
    }

    /**
     * Get all defined groups
     *
     * @return array
     */
    public static function getDefinedGroups(): array
    {
        return [
            'GROUP_RENEWALS' => self::GROUP_RENEWALS,
            'GROUP_BILLING' => self::GROUP_BILLING,
            'GROUP_EMAILS' => self::GROUP_EMAILS,
            'GROUP_STATUS' => self::GROUP_STATUS,
            'GROUP_MAINTENANCE' => self::GROUP_MAINTENANCE,
            'GROUP_GATEWAY' => self::GROUP_GATEWAY,
            'GROUP_REFUNDS' => self::GROUP_REFUNDS,
            'GROUP_WEBHOOKS' => self::GROUP_WEBHOOKS,
        ];
    }

    // =========================================================================
    // PRIVATE METHODS
    // =========================================================================

    /**
     * Validate that args is an indexed array (not associative)
     *
     * @param array $args Arguments to validate.
     * @return bool
     */
    private static function validateArgs(array $args): bool
    {
        if (empty($args)) {
            return true;
        }

        // Check if keys are sequential integers starting from 0
        return array_keys($args) === range(0, count($args) - 1);
    }

    /**
     * Check if hook is a defined constant
     *
     * @param string $hook Hook name.
     * @return bool
     */
    private static function isValidHook(string $hook): bool
    {
        return in_array($hook, self::getDefinedHooks(), true);
    }

    /**
     * Check if group is a defined constant
     *
     * @param string $group Group name.
     * @return bool
     */
    private static function isValidGroup(string $group): bool
    {
        return in_array($group, self::getDefinedGroups(), true);
    }

    /**
     * Get the meta key for storing action ID
     *
     * @param string $hook Hook name.
     * @return string|null
     */
    private static function getMetaKey(string $hook): ?string
    {
        $map = [
            self::HOOK_PROCESS_RENEWAL => '_renewal_action_id',
            self::HOOK_GENERATE_RENEWAL_INVOICE => '_renewal_invoice_action_id',
            self::HOOK_PROCESS_TRIAL_CONVERSION => '_trial_conversion_action_id',
            self::HOOK_CANCEL_SUBSCRIPTION => '_cancel_action_id',
            self::HOOK_HOLD_SUBSCRIPTION => '_hold_action_id',
            self::HOOK_EXPIRE_SUBSCRIPTION => '_expire_action_id',
            self::HOOK_SEND_RENEWAL_REMINDER => '_renewal_reminder_action_id',
            self::HOOK_SEND_EXPIRING_SOON => '_expiring_soon_action_id',
            self::HOOK_RESUME_SUBSCRIPTION => '_resume_subscription_action_id',
            self::HOOK_PROCESS_SKIPPED_CYCLE => '_skip_cycle_action_id',
        ];

        // Lock-only namespaces (HOOK_SUBSCRIPTION_MUTATION,
        // HOOK_RENEWAL_INVOICE_CREATION, HOOK_ORDER_PAID_PROCESSING,
        // HOOK_GATEWAY_ORDER_PAYMENT, HOOK_ORDER_REFUND_CREATION) are
        // intentionally absent: they are never scheduled, so no action-id
        // post meta must ever be written for them.
        return $map[$hook] ?? null;
    }

    /**
     * Get the group for a hook
     *
     * @param string $hook Hook name.
     * @return string
     */
    private static function getGroupForHook(string $hook): string
    {
        $map = [
            self::HOOK_PROCESS_RENEWAL => self::GROUP_RENEWALS,
            self::HOOK_PROCESS_TRIAL_CONVERSION => self::GROUP_BILLING,
            self::HOOK_PROCESS_TRIAL_CONVERSIONS => self::GROUP_BILLING,
            self::HOOK_GENERATE_UPCOMING_RENEWALS => self::GROUP_BILLING,
            self::HOOK_GENERATE_RENEWAL_INVOICE => self::GROUP_BILLING,
            self::HOOK_CHECK_OVERDUE_RENEWALS => self::GROUP_BILLING,
            self::HOOK_CANCEL_SUBSCRIPTION => self::GROUP_STATUS,
            self::HOOK_HOLD_SUBSCRIPTION => self::GROUP_STATUS,
            self::HOOK_EXPIRE_SUBSCRIPTION => self::GROUP_STATUS,
            self::HOOK_SEND_RENEWAL_REMINDER => self::GROUP_EMAILS,
            self::HOOK_SEND_PAYMENT_FAILED => self::GROUP_EMAILS,
            self::HOOK_SEND_EXPIRING_SOON => self::GROUP_EMAILS,
            self::HOOK_RECONCILE_EXPIRING_SOON => self::GROUP_MAINTENANCE,
            self::HOOK_SEND_PLUGIN_NOTIFICATION_SETTINGS => self::GROUP_EMAILS,
            self::HOOK_SEND_STRIPE_RENEWAL_VERIFICATION => self::GROUP_EMAILS,
            self::HOOK_CLEANUP_OLD_DATA => self::GROUP_MAINTENANCE,
            self::HOOK_RESUME_SUBSCRIPTION => self::GROUP_STATUS,
            self::HOOK_PROCESS_SKIPPED_CYCLE => self::GROUP_BILLING,
            self::HOOK_EXPIRE_STORE_CREDITS => self::GROUP_MAINTENANCE,
            self::HOOK_SEND_CREDIT_EXPIRING => self::GROUP_EMAILS,
            self::HOOK_CLEANUP_WEBHOOK_EVENTS => self::GROUP_GATEWAY,
            self::HOOK_GATEWAY_RECONCILE => self::GROUP_GATEWAY,
            self::HOOK_AUTO_HEAL_STRIPE_SECONDARY_WEBHOOK => self::GROUP_GATEWAY,
            self::HOOK_GATEWAY_META_RETRY => self::GROUP_GATEWAY,
            self::HOOK_RETRY_GATEWAY_REMOTE_CANCELLATION => self::GROUP_GATEWAY,
            self::HOOK_RETRY_AUTO_DOWNGRADE => self::GROUP_STATUS,
            self::HOOK_EXPIRE_PADDLE_PLAN_SWITCH_CHECKOUT => self::GROUP_GATEWAY,
            self::HOOK_SWEEP_PADDLE_PLAN_SWITCH_CHECKOUTS => self::GROUP_GATEWAY,
            self::HOOK_SWEEP_STRIPE_RENEWAL_VERIFICATIONS => self::GROUP_GATEWAY,
            self::HOOK_RETRY_PLAN_SWITCH_FINALIZATION => self::GROUP_BILLING,
            self::HOOK_SWEEP_PLAN_SWITCH_FINALIZATIONS => self::GROUP_BILLING,
            self::HOOK_BACKFILL_RETENTION_LOGS => self::GROUP_MAINTENANCE,
            self::HOOK_RETRY_RETENTION_EVENT => self::GROUP_MAINTENANCE,
            self::HOOK_SWEEP_RETENTION_EVENT_OUTBOX => self::GROUP_MAINTENANCE,
            self::HOOK_SWEEP_BILLING_CONTEXT_RECOVERY => self::GROUP_GATEWAY,
            self::HOOK_RECOVER_BILLING_CONTEXT => self::GROUP_GATEWAY,
            self::HOOK_DAILY_MAINTENANCE => self::GROUP_MAINTENANCE,
            self::HOOK_PRUNE_JOB_LOGS => self::GROUP_MAINTENANCE,
            self::HOOK_PRUNE_CHECKOUT_UPLOADS => self::GROUP_MAINTENANCE,
            self::HOOK_DELIVER_WEBHOOK => self::GROUP_WEBHOOKS,
            self::HOOK_SWEEP_WEBHOOK_DELIVERIES => self::GROUP_WEBHOOKS,
            self::HOOK_PRUNE_WEBHOOK_DELIVERIES => self::GROUP_MAINTENANCE,
            self::HOOK_RESPREAD_RENEWALS => self::GROUP_MAINTENANCE,
            self::HOOK_REPLAY_ORDER_REFUND => self::GROUP_REFUNDS,
            self::HOOK_REPLAY_ORDER_PAID_PROCESSING => self::GROUP_BILLING,
            self::HOOK_ORDER_REFUND_CREATION => self::GROUP_REFUNDS,
        ];

        return $map[$hook] ?? self::GROUP_BILLING;
    }

    /**
     * Get lock key for an action
     *
     * Generates a unique, deterministic key for locking.
     * Uses JSON encoding for better consistency than serialize().
     *
     * @param string $hook Hook name.
     * @param array  $args Action arguments.
     * @return string
     */
    private static function getLockKey(string $hook, array $args = []): string
    {
        return self::LOCK_PREFIX . self::computeArgsHash($hook, $args);
    }

    /**
     * Read the expiry from a lock value.
     *
     * Owner-scoped values use `expiry|owner`. Numeric values are accepted so
     * a lock that existed during a deployment can age out safely.
     *
     * @param string $lock_value Stored option value.
     * @return int Expiry timestamp, or zero for invalid data.
     */
    private static function parseLockExpiration(string $lock_value): int
    {
        $parts = explode('|', $lock_value, 2);

        return ctype_digit($parts[0]) ? (int) $parts[0] : 0;
    }

    /**
     * Compute a deterministic hash from hook name and arguments
     *
     * Used to generate unique suffixes for lock and timeout transient keys.
     *
     * @param string $hook Hook name.
     * @param array  $args Action arguments.
     * @return string SHA1 hash string.
     */
    private static function computeArgsHash(string $hook, array $args = []): string
    {
        // Use JSON encoding for more predictable serialization
        // This avoids issues with serialize() and different PHP versions/settings
        $args_string = wp_json_encode($args, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        // Fallback if JSON encoding fails (shouldn't happen with indexed arrays)
        if ($args_string === false) {
            $args_string = implode('|', array_map('strval', $args));
        }

        // Create hash from hook name + args
        // Using sha1 instead of md5 for better collision resistance (minimal performance impact)
        return sha1($hook . '|' . $args_string);
    }

    /**
     * Log a message
     *
     * @param string $message Log message.
     * @param string $level   Log level: 'debug', 'info', 'warning', or 'error'.
     * @return void
     */
    private static function log(string $message, string $level = 'info'): void
    {
        // Only log debug messages when WP_DEBUG is enabled
        if ($level === 'debug' && (!defined('WP_DEBUG') || true !== (bool) constant('WP_DEBUG'))) {
            return;
        }

        $prefix = match ($level) {
            'error' => 'ERROR',
            'warning' => 'WARNING',
            'debug' => 'DEBUG',
            default => 'INFO',
        };
    }
}
