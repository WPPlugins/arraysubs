<?php

/**
 * Payment Hooks Scheduled Jobs Trait
 *
 * Split from Hooks.php — verbatim method moves only, no logic changes.
 *
 * @package ArraySubs\Features\AutomaticPayments\Services\Traits
 */

namespace ArraySubs\Features\AutomaticPayments\Services\Traits;

defined('ABSPATH') || exit;

use ArraySubs\Supports\ActionScheduler;
use ArraySubs\Features\AutomaticPayments\Gateways\Paddle\PaddleGateway;
use ArraySubs\Features\AutomaticPayments\Services\ChargeAttemptGuard;
use ArraySubs\Features\AutomaticPayments\Services\DatabaseMigration;
use ArraySubs\Features\AutomaticPayments\Services\GatewayRegistry;
use ArraySubs\Features\AutomaticPayments\Services\GatewayResolver;
use ArraySubs\Features\AutomaticPayments\Services\PaymentLoggingService;

trait PaymentHooksScheduledJobsTrait
{
    /**
     * Close or recover one Paddle plan-switch checkout at its safe deadline.
     *
     * This service is auto-loaded independently of WooCommerce's lazy gateway
     * registry, so Action Scheduler requests cannot silently miss the handler.
     *
     * @param int    $subscription_id Local subscription ID.
     * @param int    $order_id        Local plan-switch order ID.
     * @param string $transaction_id  Exact Paddle transaction ID.
     * @param int    $attempt         Bounded recovery attempt.
     * @return void
     */
    public function expirePaddlePlanSwitchCheckout(
        int $subscription_id,
        int $order_id,
        string $transaction_id,
        int $attempt
    ): void {
        $gateway = GatewayRegistry::get('arraysubs_paddle');
        if (! $gateway instanceof PaddleGateway) {
            $gateway = new PaddleGateway();
        }

        $gateway->expirePlanSwitchCheckout(
            $subscription_id,
            $order_id,
            $transaction_id,
            $attempt
        );
    }

    /**
     * Restore recovery actions for unresolved Paddle plan-switch checkouts.
     *
     * This bounded sweep is independent from each checkout's one-shot chain,
     * so a transient Action Scheduler insert failure cannot orphan a remotely
     * payable or already charged transaction.
     *
     * @return void
     */
    public function sweepPaddlePlanSwitchCheckouts(): void
    {
        if (! ActionScheduler::acquireLock(
            ActionScheduler::HOOK_SWEEP_PADDLE_PLAN_SWITCH_CHECKOUTS,
            [],
            HOUR_IN_SECONDS
        )) {
            return;
        }

        try {
            $this->doSweepPaddlePlanSwitchCheckouts();
        } finally {
            ActionScheduler::releaseLock(
                ActionScheduler::HOOK_SWEEP_PADDLE_PLAN_SWITCH_CHECKOUTS,
                []
            );
        }
    }

    /**
     * Run one bounded page window of the Paddle plan-switch safety sweep.
     *
     * @return void
     */
    private function doSweepPaddlePlanSwitchCheckouts(): void
    {
        $page_size = (int) apply_filters(
            'arraysubs_paddle_plan_switch_sweep_page_size',
            50
        );
        $page_size = (int) apply_filters(
            'arraysubspro_paddle_plan_switch_sweep_page_size',
            $page_size
        );
        $page_size = max(1, min(200, $page_size));
        $max_orders = (int) apply_filters(
            'arraysubs_paddle_plan_switch_sweep_max_orders',
            500
        );
        $max_orders = (int) apply_filters(
            'arraysubspro_paddle_plan_switch_sweep_max_orders',
            $max_orders
        );
        $max_orders = max($page_size, min(5000, $max_orders));
        $processed = 0;
        $offset = absint(get_option(
            self::PADDLE_PLAN_SWITCH_SWEEP_OFFSET_OPTION,
            0
        ));

        while ($processed < $max_orders) {
            $limit = min($page_size, $max_orders - $processed);
            $orders = wc_get_orders([
                'limit'      => $limit,
                'offset'     => $offset,
                'orderby'    => 'date',
                'order'      => 'ASC',
                'meta_query' => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
                    'relation' => 'AND',
                    [
                        'key'   => '_arraysubs_order_type',
                        'value' => 'plan_switch',
                    ],
                    [
                        'key'     => '_paddle_transaction_id',
                        'compare' => 'EXISTS',
                    ],
                    [
                        'key'     => PaddleGateway::META_PADDLE_PLAN_SWITCH_PROVIDER_KEY,
                        'compare' => 'EXISTS',
                    ],
                ],
            ]);

            if (empty($orders) || ! is_array($orders)) {
                if ($offset > 0) {
                    update_option(
                        self::PADDLE_PLAN_SWITCH_SWEEP_OFFSET_OPTION,
                        0,
                        false
                    );
                }
                return;
            }

            foreach ($orders as $order) {
                ++$processed;
                ++$offset;
                if (! $order instanceof \WC_Order) {
                    continue;
                }

                $order_id = $order->get_id();
                $subscription_id = absint($order->get_meta('_subscription_id', true));
                $transaction_id = trim((string) $order->get_meta('_paddle_transaction_id', true));
                if (
                    $subscription_id <= 0
                    || 1 !== preg_match('/^txn_[A-Za-z0-9_-]+$/D', $transaction_id)
                    || hash_equals(
                        $transaction_id,
                        (string) $order->get_meta(
                            PaddleGateway::META_PADDLE_PLAN_SWITCH_CHECKOUT_CLOSED,
                            true
                        )
                    )
                ) {
                    continue;
                }


                $processed_switch = 'yes' === (string) $order->get_meta(
                    '_arraysubs_switch_processed',
                    true
                );
                $stamp_refund_sweep = false;
                if ($processed_switch) {
                    $last_refund_sweep = absint($order->get_meta(
                        self::PADDLE_PLAN_SWITCH_LAST_REFUND_SWEEP_META,
                        true
                    ));
                    if (
                        $last_refund_sweep > 0
                        && $last_refund_sweep > (time() - DAY_IN_SECONDS)
                    ) {
                        continue;
                    }
                    $stamp_refund_sweep = true;
                }

                $args_prefix = [$subscription_id, $order_id, $transaction_id];
                if (ActionScheduler::isScheduledWithArgsPrefix(
                    ActionScheduler::HOOK_EXPIRE_PADDLE_PLAN_SWITCH_CHECKOUT,
                    $args_prefix,
                    ActionScheduler::GROUP_GATEWAY
                )) {
                    if ($stamp_refund_sweep) {
                        $order->update_meta_data(
                            self::PADDLE_PLAN_SWITCH_LAST_REFUND_SWEEP_META,
                            time()
                        );
                        $order->save_meta_data();
                    }
                    continue;
                }

                $args = [$subscription_id, $order_id, $transaction_id, 0];
                $scheduled = ActionScheduler::scheduleIfNotExists(
                    ActionScheduler::HOOK_EXPIRE_PADDLE_PLAN_SWITCH_CHECKOUT,
                    time() + MINUTE_IN_SECONDS,
                    $args,
                    ActionScheduler::GROUP_GATEWAY
                );
                $schedule_confirmed = false !== $scheduled
                    || ActionScheduler::isScheduledWithArgsPrefix(
                        ActionScheduler::HOOK_EXPIRE_PADDLE_PLAN_SWITCH_CHECKOUT,
                        $args_prefix,
                        ActionScheduler::GROUP_GATEWAY
                    );
                if ($stamp_refund_sweep && $schedule_confirmed) {
                    $order->update_meta_data(
                        self::PADDLE_PLAN_SWITCH_LAST_REFUND_SWEEP_META,
                        time()
                    );
                    $order->save_meta_data();
                }
            }

            if (count($orders) < $limit) {
                update_option(
                    self::PADDLE_PLAN_SWITCH_SWEEP_OFFSET_OPTION,
                    0,
                    false
                );
                return;
            }
        }

        update_option(
            self::PADDLE_PLAN_SWITCH_SWEEP_OFFSET_OPTION,
            $offset,
            false
        );
    }

    /**
     * Schedule recurring maintenance jobs.
     *
     * @return void
     */
    public function scheduleRecurringJobs(): void
    {
        if (!ActionScheduler::isAvailable()) {
            return;
        }

        $scheduleLockHook = $this->getGatewayRecurringScheduleLockHook();
        if (!ActionScheduler::acquireLock(
            $scheduleLockHook,
            [],
            30
        )) {
            return;
        }

        try {
            $this->ensureGatewayRecurringJob(
                ActionScheduler::HOOK_CLEANUP_WEBHOOK_EVENTS,
                strtotime('tomorrow 2:00am'),
                DAY_IN_SECONDS
            );

            // Bank-debit renewals settle over days and their gateways send no
            // notification until the terminal event, so a missed or blocked
            // webhook would otherwise leave a renewal pending forever.
            $this->ensureGatewayRecurringJob(
                ActionScheduler::HOOK_GATEWAY_RECONCILE,
                strtotime('+1 hour'),
                HOUR_IN_SECONDS * 6
            );

            $this->ensureGatewayRecurringJob(
                ActionScheduler::HOOK_SWEEP_PADDLE_PLAN_SWITCH_CHECKOUTS,
                strtotime('+15 minutes'),
                15 * MINUTE_IN_SECONDS
            );

            $this->ensureGatewayRecurringJob(
                ActionScheduler::HOOK_SWEEP_STRIPE_RENEWAL_VERIFICATIONS,
                strtotime('+10 minutes'),
                10 * MINUTE_IN_SECONDS
            );

            // Card expiry is computed locally from stored meta because no
            // provider reliably notifies us any more. Daily is the right
            // granularity for a warning measured in days.
            $this->ensureGatewayRecurringJob(
                ActionScheduler::HOOK_SWEEP_CARD_EXPIRY,
                strtotime('tomorrow 3:00am'),
                DAY_IN_SECONDS
            );
        } finally {
            ActionScheduler::releaseLock(
                $scheduleLockHook,
                []
            );
        }
    }

    /**
     * Ensure one recurring chain while excluding that hook's AS handoff gap.
     */
    private function ensureGatewayRecurringJob(string $hook, int $timestamp, int $interval): void
    {
        $scheduleLockHook = $this->getGatewayRecurringScheduleLockHook();
        $lockArgs         = [$hook];

        if (!ActionScheduler::acquireLock($scheduleLockHook, $lockArgs, 30)) {
            // The matching runner owns this lock through successor creation.
            return;
        }

        try {
            ActionScheduler::scheduleRecurring(
                $hook,
                $timestamp,
                $interval,
                [],
                ActionScheduler::GROUP_GATEWAY
            );
        } finally {
            ActionScheduler::releaseLock($scheduleLockHook, $lockArgs);
        }
    }

    /**
     * Hold the boot-time scheduling mutex until AS stores this action's successor.
     *
     * @param int   $actionId Action Scheduler action ID.
     * @param mixed $context  Runner context or action object (unused).
     * @param mixed $action   Action or runner context (unused).
     * @return void
     */
    public function holdGatewayRecurringScheduleLock(
        int $actionId,
        $context = null,
        $action = null
    ): void {
        if ($actionId <= 0 || isset($this->gatewayRecurringScheduleTransitions[$actionId])) {
            return;
        }

        try {
            $action = \ActionScheduler::store()->fetch_action($actionId);
        } catch (\Throwable $throwable) {
            return;
        }

        if (!$this->isManagedGatewayRecurringAction($action)) {
            return;
        }

        $scheduleLockHook = $this->getGatewayRecurringScheduleLockHook();
        $lockArgs         = [(string) $action->get_hook()];
        $lockAcquired     = ActionScheduler::acquireLock(
            $scheduleLockHook,
            $lockArgs,
            HOUR_IN_SECONDS
        );

        // Either lifecycle callback can overlap a brief boot-time ensure pass.
        // Wait out that 30-second owner lease before the handler starts (and
        // again at the final pre-completion boundary if needed) so a throwing
        // handler cannot expose a failed-before-successor scheduling gap.
        if (!$lockAcquired) {
            $deadline = microtime(true) + 35;
            do {
                usleep(50000);
                $lockAcquired = ActionScheduler::acquireLock(
                    $scheduleLockHook,
                    $lockArgs,
                    HOUR_IN_SECONDS
                );
            } while (!$lockAcquired && microtime(true) < $deadline);
        }

        if (!$lockAcquired) {
            return;
        }

        $schedule = $action->get_schedule();
        $this->gatewayRecurringScheduleTransitions[$actionId] = [
            'source_action_id' => $actionId,
            'hook'             => $action->get_hook(),
            'group'            => $action->get_group(),
            'args'             => $action->get_args(),
            'recurrence'       => method_exists($schedule, 'get_recurrence')
                ? (string) $schedule->get_recurrence()
                : '',
            'lock_hook'        => $scheduleLockHook,
            'lock_args'        => $lockArgs,
        ];
    }

    /**
     * Release the scheduling mutex only for the exact recurring successor.
     */
    public function releaseGatewayRecurringScheduleLockForSuccessor(int $actionId): void
    {
        if ($actionId <= 0 || empty($this->gatewayRecurringScheduleTransitions)) {
            return;
        }

        try {
            $action = \ActionScheduler::store()->fetch_action($actionId);
        } catch (\Throwable $throwable) {
            return;
        }

        $schedule = is_object($action) && method_exists($action, 'get_schedule')
            ? $action->get_schedule()
            : null;
        $recurrence = is_object($schedule) && method_exists($schedule, 'get_recurrence')
            ? (string) $schedule->get_recurrence()
            : '';

        if (!$this->isManagedGatewayRecurringAction($action)) {
            return;
        }

        foreach ($this->gatewayRecurringScheduleTransitions as $sourceActionId => $expected) {
            if (
                (string) $action->get_hook() === (string) ($expected['hook'] ?? '')
                && (string) $action->get_group() === (string) ($expected['group'] ?? '')
                && $action->get_args() === ($expected['args'] ?? null)
                && $recurrence === (string) ($expected['recurrence'] ?? '')
            ) {
                $this->releaseGatewayRecurringScheduleTransition((int) $sourceActionId);
                return;
            }
        }
    }

    /**
     * Release the transition mutex when AS cannot create the successor.
     *
     * @param int   $actionId Source recurring action ID.
     * @param mixed $error    Action Scheduler exception (unused).
     * @param mixed $action   Source action (unused).
     */
    public function releaseGatewayRecurringScheduleLockAfterFailure(
        int $actionId,
        $error = null,
        $action = null
    ): void {
        if (
            $actionId > 0
            && isset($this->gatewayRecurringScheduleTransitions[$actionId])
        ) {
            $this->releaseGatewayRecurringScheduleTransition($actionId);
        }
    }

    /**
     * Whether one Action Scheduler row is an exact managed global recurrence.
     *
     * @param mixed $action Action Scheduler action.
     */
    private function isManagedGatewayRecurringAction($action): bool
    {
        if (
            !is_object($action)
            || !method_exists($action, 'get_hook')
            || !method_exists($action, 'get_group')
            || !method_exists($action, 'get_args')
            || !method_exists($action, 'get_schedule')
            || ActionScheduler::GROUP_GATEWAY !== (string) $action->get_group()
            || [] !== $action->get_args()
            || !in_array((string) $action->get_hook(), $this->getManagedGatewayRecurringHooks(), true)
        ) {
            return false;
        }

        $schedule = $action->get_schedule();

        return is_object($schedule)
            && method_exists($schedule, 'is_recurring')
            && (bool) $schedule->is_recurring();
    }

    /**
     * Global recurring jobs owned by the core automatic-payment provider.
     *
     * @return string[]
     */
    private function getManagedGatewayRecurringHooks(): array
    {
        return [
            ActionScheduler::HOOK_CLEANUP_WEBHOOK_EVENTS,
            ActionScheduler::HOOK_GATEWAY_RECONCILE,
            ActionScheduler::HOOK_SWEEP_PADDLE_PLAN_SWITCH_CHECKOUTS,
            ActionScheduler::HOOK_SWEEP_STRIPE_RENEWAL_VERIFICATIONS,
            // Only the argument-less recurring chain is managed here; the
            // cursor continuations the sweep schedules for itself carry an
            // argument and are deliberately not.
            ActionScheduler::HOOK_SWEEP_CARD_EXPIRY,
        ];
    }

    /**
     * Resolve the lock namespace shared with the rolling-update Pro fallback.
     */
    private function getGatewayRecurringScheduleLockHook(): string
    {
        return ActionScheduler::HOOK_SCHEDULE_GATEWAY_RECURRING_JOBS;
    }

    /**
     * Release only the request-owned transition mutex.
     */
    private function releaseGatewayRecurringScheduleTransition(int $sourceActionId): void
    {
        $transition = $this->gatewayRecurringScheduleTransitions[$sourceActionId] ?? [];
        $lockHook = (string) ($transition['lock_hook'] ?? '');
        $lockArgs = is_array($transition['lock_args'] ?? null)
            ? $transition['lock_args']
            : [];
        unset($this->gatewayRecurringScheduleTransitions[$sourceActionId]);

        if ('' !== $lockHook) {
            ActionScheduler::releaseLock($lockHook, $lockArgs);
        }
    }

    /**
     * Deliver one Stripe renewal-verification outbox record.
     *
     * Throwing makes Action Scheduler record the failed attempt. The delegate
     * has already returned the durable outbox entry to pending and queued the
     * next bounded attempt before an error reaches this boundary.
     */
    public function sendStripeRenewalVerification(
        int $subscription_id,
        int $order_id,
        string $intent_id,
        int $attempt
    ): void {
        $gateway = GatewayResolver::resolveBySlug('stripe');
        if (! $gateway || ! method_exists($gateway, 'deliverQueuedRequiresActionNotice')) {
            throw new \RuntimeException('Stripe renewal-verification delivery is unavailable.');
        }

        $result = $gateway->deliverQueuedRequiresActionNotice(
            $subscription_id,
            $order_id,
            $intent_id,
            $attempt
        );

        if (is_wp_error($result)) {
            throw new \RuntimeException($result->get_error_message());
        }
    }

    /**
     * Recover lost Stripe notification actions in a bounded HPOS-safe query.
     */
    public function sweepStripeRenewalVerifications(): void
    {
        $gateway = GatewayResolver::resolveBySlug('stripe');
        if (! $gateway || ! method_exists($gateway, 'recoverRequiresActionNotice')) {
            return;
        }

        $page = max(1, (int) get_option(self::STRIPE_REQUIRES_ACTION_SWEEP_PAGE_OPTION, 1));
        $query = wc_get_orders([
            'type'       => 'shop_order',
            'status'     => ['pending', 'failed', 'on-hold'],
            'limit'      => 50,
            'page'       => $page,
            'paginate'   => true,
            'return'     => 'objects',
            'orderby'    => 'ID',
            'order'      => 'ASC',
            'meta_query' => [
                'relation' => 'AND',
                [
                    'key'   => '_is_renewal_order',
                    'value' => 'yes',
                ],
                [
                    'key'   => ChargeAttemptGuard::META_ATTEMPT_GATEWAY,
                    'value' => 'stripe',
                ],
            ],
        ]);

        if (! is_object($query) || ! isset($query->orders)) {
            return;
        }

        foreach ((array) $query->orders as $order) {
            if ($order instanceof \WC_Order) {
                $gateway->recoverRequiresActionNotice($order);
            }
        }

        $max_pages = max(1, (int) ($query->max_num_pages ?? 1));
        update_option(
            self::STRIPE_REQUIRES_ACTION_SWEEP_PAGE_OPTION,
            $page < $max_pages ? $page + 1 : 1,
            false
        );
    }

    /**
     * Clean up old webhook events.
     *
     * @return void
     */
    public function cleanupWebhookEvents(): void
    {
        $deleted = DatabaseMigration::cleanupOldEvents();

        if ($deleted > 0) {
            PaymentLoggingService::log(
                'system',
                'info',
                sprintf('Cleaned up %d old webhook events', $deleted)
            );
        }
    }
}
