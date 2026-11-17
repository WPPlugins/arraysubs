<?php

/**
 * Temporary Stripe Secondary Webhook Auto-Healer
 *
 * Provides a bounded safety net for existing installations whose ArraySubs
 * Stripe endpoint becomes disabled or falls behind the required event schema.
 * This service is intentionally isolated so it can be removed in a later
 * release after affected installations have migrated.
 *
 * @package ArraySubs\Features\AutomaticPayments\Services
 */

namespace ArraySubs\Features\AutomaticPayments\Services;

defined('ABSPATH') || exit;

use ArraySubs\Supports\ActionScheduler;

/**
 * Bounded background and admin-triggered Stripe webhook repair coordinator.
 */
final class StripeWebhookAutoHealer
{
    /**
     * Enable loading through the AutomaticPayments provider.
     *
     * @var bool
     */
    public static $loadable = true;

    /**
     * Per-mode repair state option.
     */
    private const OPTION_KEY = 'arraysubs_stripe_webhook_auto_heal';

    /**
     * One initial attempt plus three retries.
     */
    private const MAX_ATTEMPTS = 4;

    /**
     * Recheck a previously healthy endpoint at most once per hour.
     */
    private const HEALTHY_CHECK_INTERVAL = HOUR_IN_SECONDS;

    /**
     * Treat an abandoned repair lock as stale after two minutes.
     */
    private const LOCK_TTL = 2 * MINUTE_IN_SECONDS;

    /**
     * Avoid scheduling a replacement action at the current timestamp.
     */
    private const SCHEDULE_MIN_DELAY = MINUTE_IN_SECONDS;

    /**
     * Backoff after each failed attempt that still has a retry remaining.
     *
     * @var array<int, int>
     */
    private const RETRY_DELAYS = [
        1 => 5 * MINUTE_IN_SECONDS,
        2 => 30 * MINUTE_IN_SECONDS,
        3 => 2 * HOUR_IN_SECONDS,
    ];

    /**
     * Register repair and notice hooks.
     */
    public function __construct()
    {
        add_action('admin_init', [$this, 'maybeAutoHeal'], 20);
        add_action('admin_notices', [$this, 'renderAdminNotice']);
        add_action('arraysubs_stripe_secondary_webhook_healthy', [self::class, 'recordHealthy'], 10, 1);
        add_action(
            ActionScheduler::HOOK_AUTO_HEAL_STRIPE_SECONDARY_WEBHOOK,
            [$this, 'runScheduledAutoHeal'],
            10,
            3
        );
        add_action('action_scheduler_init', [$this, 'ensureScheduledCheck'], 30);
    }

    /**
     * Check and, when needed, repair the active stored Stripe endpoint.
     *
     * @return void
     */
    public function maybeAutoHeal(): void
    {
        if (! is_admin() || wp_doing_ajax() || ! current_user_can('manage_woocommerce')) {
            return;
        }

        $this->runAutoHeal();
        $this->queueNextCheck();
    }

    /**
     * Run one self-chaining Action Scheduler webhook check.
     *
     * @param string $mode        Stripe mode captured when queued.
     * @param string $fingerprint Required-event fingerprint captured when queued.
     * @param int    $due_at      Scheduled timestamp, used as a unique action argument.
     * @return void
     */
    public function runScheduledAutoHeal(string $mode, string $fingerprint, int $due_at): void
    {
        if (
            $due_at <= 0
            || ! in_array($mode, ['test', 'live'], true)
            || StripeWebhookProvisioner::getCurrentMode() !== $mode
            || ! hash_equals(StripeWebhookProvisioner::getRequiredEventsFingerprint(), $fingerprint)
        ) {
            return;
        }

        $this->runAutoHeal();
        $this->queueNextCheck(true);
    }

    /**
     * Ensure a background check exists after Action Scheduler initializes.
     *
     * This creates only a lightweight future action. Stripe API work happens in
     * the action runner, never during a normal storefront request.
     *
     * @return void
     */
    public function ensureScheduledCheck(): void
    {
        $this->queueNextCheck();
    }

    /**
     * Execute one due health/repair attempt.
     *
     * @return void
     */
    private function runAutoHeal(): void
    {
        $mode = StripeWebhookProvisioner::getCurrentMode();

        if (! StripeWebhookProvisioner::isWooStripeEnabled()) {
            self::clearState($mode);
            return;
        }

        // Initial endpoint creation remains the provisioner's responsibility.
        // This temporary service repairs only an already-configured endpoint.
        if (! StripeWebhookProvisioner::hasStoredEndpoint()) {
            return;
        }

        $now         = time();
        $fingerprint = StripeWebhookProvisioner::getRequiredEventsFingerprint();
        $state       = self::getState($mode);

        if ($fingerprint !== (string) ($state['target_fingerprint'] ?? '')) {
            $state = self::newState($fingerprint);
        }

        $stored_status        = StripeWebhookProvisioner::getStoredStatus();
        $schema_migration_due = $fingerprint !== (string) ($stored_status['schema_fingerprint'] ?? '');

        // A missing stored schema marker forces a healthy state to recheck, but
        // a failed incident must always honor its persisted retry backoff.
        if (! self::shouldAttempt($state, $schema_migration_due, $now)) {
            return;
        }

        if (! self::acquireLock($mode, $now)) {
            return;
        }

        try {
            $result = StripeWebhookProvisioner::ensureEndpoint(['force_check' => true]);

            if (! empty($result['success'])) {
                self::recordHealthy($mode);
                return;
            }

            self::saveState(
                $mode,
                self::buildFailureState(
                    $state,
                    $fingerprint,
                    (string) ($result['message'] ?? __('Stripe webhook repair failed.', 'arraysubs')),
                    $now
                )
            );
        } finally {
            self::releaseLock($mode);
        }
    }

    /**
     * Queue the next due check while keeping only one active-mode chain.
     *
     * The action includes its due timestamp as a unique indexed argument, so a
     * running action can safely create its successor without replacing itself.
     *
     * @param bool $from_runner Whether the currently executing action owns this handoff.
     * @return void
     */
    private function queueNextCheck(bool $from_runner = false): void
    {
        if (! ActionScheduler::isAvailable()) {
            return;
        }

        $mode = StripeWebhookProvisioner::getCurrentMode();

        if (! StripeWebhookProvisioner::isWooStripeEnabled()) {
            self::clearState($mode);
            return;
        }

        if (! StripeWebhookProvisioner::hasStoredEndpoint()) {
            return;
        }

        $now         = time();
        $fingerprint = StripeWebhookProvisioner::getRequiredEventsFingerprint();
        $state       = self::getState($mode);

        if ($fingerprint !== (string) ($state['target_fingerprint'] ?? '')) {
            $state = self::newState($fingerprint);
        }

        if ('exhausted' === (string) ($state['status'] ?? '')) {
            return;
        }

        $due_at      = self::getNextCheckTimestamp($state, $fingerprint, $now);
        $args_prefix = [$mode, $fingerprint];
        $lock_args   = [ActionScheduler::HOOK_AUTO_HEAL_STRIPE_SECONDARY_WEBHOOK];

        if (! ActionScheduler::acquireLock(
            ActionScheduler::HOOK_SCHEDULE_GATEWAY_RECURRING_JOBS,
            $lock_args,
            30
        )) {
            return;
        }

        try {
            if (
                ! $from_runner
                && ActionScheduler::isScheduledWithArgsPrefix(
                    ActionScheduler::HOOK_AUTO_HEAL_STRIPE_SECONDARY_WEBHOOK,
                    $args_prefix,
                    ActionScheduler::GROUP_GATEWAY
                )
            ) {
                return;
            }

            ActionScheduler::scheduleSingle(
                ActionScheduler::HOOK_AUTO_HEAL_STRIPE_SECONDARY_WEBHOOK,
                $due_at,
                [$mode, $fingerprint, $due_at],
                ActionScheduler::GROUP_GATEWAY
            );
        } finally {
            ActionScheduler::releaseLock(
                ActionScheduler::HOOK_SCHEDULE_GATEWAY_RECURRING_JOBS,
                $lock_args
            );
        }
    }

    /**
     * Resolve the next check from the persisted incident state.
     *
     * @param array<string, mixed> $state       Repair state.
     * @param string               $fingerprint Required-event fingerprint.
     * @param int                  $now         Current timestamp.
     * @return int
     */
    private static function getNextCheckTimestamp(array $state, string $fingerprint, int $now): int
    {
        $minimum      = $now + self::SCHEDULE_MIN_DELAY;
        $status       = (string) ($state['status'] ?? 'pending');
        $stored       = StripeWebhookProvisioner::getStoredStatus();
        $schema_stale = $fingerprint !== (string) ($stored['schema_fingerprint'] ?? '');

        if ('failed' === $status) {
            return max($minimum, absint($state['next_retry_at'] ?? 0));
        }

        if ('healthy' === $status && ! $schema_stale) {
            return max(
                $minimum,
                absint($state['last_attempt_at'] ?? 0) + self::HEALTHY_CHECK_INTERVAL
            );
        }

        return $minimum;
    }

    /**
     * Record a confirmed healthy endpoint and reset the incident retry count.
     *
     * This also runs after a successful manual Refresh action, ensuring that a
     * previously exhausted notice clears immediately.
     *
     * @param string $mode Stripe mode.
     * @return void
     */
    public static function recordHealthy(string $mode): void
    {
        if (! in_array($mode, ['test', 'live'], true)) {
            return;
        }

        $now = time();

        self::saveState($mode, [
            'target_fingerprint' => StripeWebhookProvisioner::getRequiredEventsFingerprint(),
            'status'             => 'healthy',
            'attempts'           => 0,
            'next_retry_at'      => 0,
            'last_attempt_at'    => $now,
            'last_success_at'    => $now,
            'last_error'         => '',
        ]);
    }

    /**
     * Render a persistent red notice after an automatic repair failure.
     *
     * @return void
     */
    public function renderAdminNotice(): void
    {
        if (! current_user_can('manage_woocommerce') || ! StripeWebhookProvisioner::isWooStripeEnabled()) {
            return;
        }

        $mode  = StripeWebhookProvisioner::getCurrentMode();
        $state = self::getState($mode);

        if (StripeWebhookProvisioner::getRequiredEventsFingerprint() !== (string) ($state['target_fingerprint'] ?? '')) {
            return;
        }

        $status = (string) ($state['status'] ?? '');
        if (! in_array($status, ['failed', 'exhausted'], true)) {
            return;
        }

        $attempts = min(self::MAX_ATTEMPTS, max(1, absint($state['attempts'] ?? 0)));
        $message  = 'exhausted' === $status
            ? sprintf(
                /* translators: %d: maximum automatic repair attempts */
                __('ArraySubs could not repair the Stripe secondary webhook after %d attempts. Automatic retries have stopped to prevent repeated Stripe API calls. Stripe subscription events may be missed until the webhook is repaired.', 'arraysubs'),
                self::MAX_ATTEMPTS
            )
            : sprintf(
                /* translators: 1: current attempt number, 2: maximum attempt count */
                __('ArraySubs could not verify or repair the Stripe secondary webhook (attempt %1$d of %2$d). It will retry automatically after the backoff period. Stripe subscription events may be missed until the webhook is repaired.', 'arraysubs'),
                $attempts,
                self::MAX_ATTEMPTS
            );

        $settings_url = add_query_arg(
            [
                'page'    => 'wc-settings',
                'tab'     => 'checkout',
                'section' => 'arraysubs_stripe',
            ],
            admin_url('admin.php')
        );

        printf(
            '<div class="notice notice-error"><p><strong>%1$s</strong> %2$s</p><p><a class="button button-primary" href="%3$s">%4$s</a></p></div>',
            esc_html__('ArraySubs Stripe webhook needs attention.', 'arraysubs'),
            esc_html($message),
            esc_url($settings_url),
            esc_html__('Open Stripe webhook settings', 'arraysubs')
        );
    }

    /**
     * Determine whether the current state permits another remote check.
     *
     * @param array<string, mixed> $state Repair state.
     * @param int                  $now   Current timestamp.
     * @return bool
     */
    private static function isAttemptDue(array $state, int $now): bool
    {
        $status = (string) ($state['status'] ?? 'pending');

        if ('healthy' === $status) {
            return $now >= absint($state['last_attempt_at'] ?? 0) + self::HEALTHY_CHECK_INTERVAL;
        }

        return $now >= absint($state['next_retry_at'] ?? 0);
    }

    /**
     * Decide whether state and schema permit a remote attempt now.
     *
     * @param array<string, mixed> $state                Repair state.
     * @param bool                 $schema_migration_due Whether local schema metadata is stale.
     * @param int                  $now                  Current timestamp.
     * @return bool
     */
    private static function shouldAttempt(array $state, bool $schema_migration_due, int $now): bool
    {
        $status = (string) ($state['status'] ?? 'pending');

        if ('exhausted' === $status) {
            return false;
        }

        if (self::isAttemptDue($state, $now)) {
            return true;
        }

        return $schema_migration_due && 'healthy' === $status;
    }

    /**
     * Build the next bounded failure state.
     *
     * @param array<string, mixed> $state       Current repair state.
     * @param string               $fingerprint Target schema fingerprint.
     * @param string               $message     Safe failure message.
     * @param int                  $now         Attempt timestamp.
     * @return array<string, mixed>
     */
    private static function buildFailureState(array $state, string $fingerprint, string $message, int $now): array
    {
        $attempts  = min(self::MAX_ATTEMPTS, absint($state['attempts'] ?? 0) + 1);
        $exhausted = self::MAX_ATTEMPTS <= $attempts;

        return [
            'target_fingerprint' => $fingerprint,
            'status'             => $exhausted ? 'exhausted' : 'failed',
            'attempts'           => $attempts,
            'next_retry_at'      => $exhausted ? 0 : $now + (self::RETRY_DELAYS[$attempts] ?? 0),
            'last_attempt_at'    => $now,
            'last_success_at'    => absint($state['last_success_at'] ?? 0),
            'last_error'         => sanitize_text_field($message),
        ];
    }

    /**
     * Build fresh state for a new event-schema incident.
     *
     * @param string $fingerprint Target schema fingerprint.
     * @return array<string, mixed>
     */
    private static function newState(string $fingerprint): array
    {
        return [
            'target_fingerprint' => $fingerprint,
            'status'             => 'pending',
            'attempts'           => 0,
            'next_retry_at'      => 0,
            'last_attempt_at'    => 0,
            'last_success_at'    => 0,
            'last_error'         => '',
        ];
    }

    /**
     * Get active-mode retry state.
     *
     * @param string $mode Stripe mode.
     * @return array<string, mixed>
     */
    private static function getState(string $mode): array
    {
        $states = get_option(self::OPTION_KEY, []);
        $states = is_array($states) ? $states : [];
        $state  = $states[$mode] ?? [];

        return is_array($state) ? $state : [];
    }

    /**
     * Save active-mode retry state without disturbing the other Stripe mode.
     *
     * @param string               $mode  Stripe mode.
     * @param array<string, mixed> $state Repair state.
     * @return void
     */
    private static function saveState(string $mode, array $state): void
    {
        $states        = get_option(self::OPTION_KEY, []);
        $states        = is_array($states) ? $states : [];
        $states[$mode] = $state;

        update_option(self::OPTION_KEY, $states, false);
    }

    /**
     * Clear active-mode retry state when Stripe is intentionally disabled.
     *
     * @param string $mode Stripe mode.
     * @return void
     */
    private static function clearState(string $mode): void
    {
        $states = get_option(self::OPTION_KEY, []);
        $states = is_array($states) ? $states : [];

        if (! array_key_exists($mode, $states)) {
            return;
        }

        unset($states[$mode]);

        if (empty($states)) {
            delete_option(self::OPTION_KEY);
            return;
        }

        update_option(self::OPTION_KEY, $states, false);
    }

    /**
     * Acquire a short per-mode lock using an atomic option insert.
     *
     * @param string $mode Stripe mode.
     * @param int    $now  Current timestamp.
     * @return bool
     */
    private static function acquireLock(string $mode, int $now): bool
    {
        $key = self::getLockKey($mode);

        if (add_option($key, $now, '', false)) {
            return true;
        }

        $locked_at = absint(get_option($key, 0));
        if (0 !== $locked_at && $locked_at + self::LOCK_TTL > $now) {
            return false;
        }

        delete_option($key);

        return add_option($key, $now, '', false);
    }

    /**
     * Release the active-mode repair lock.
     *
     * @param string $mode Stripe mode.
     * @return void
     */
    private static function releaseLock(string $mode): void
    {
        delete_option(self::getLockKey($mode));
    }

    /**
     * Get the per-mode repair lock key.
     *
     * @param string $mode Stripe mode.
     * @return string
     */
    private static function getLockKey(string $mode): string
    {
        return 'arraysubs_stripe_webhook_auto_heal_lock_' . ('live' === $mode ? 'live' : 'test');
    }
}
