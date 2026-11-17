<?php

/**
 * Cron Health Monitor
 *
 * Every renewal, invoice, reminder and grace-period transition in ArraySubs is
 * an Action Scheduler job, and Action Scheduler's queue runner is itself a
 * WP-Cron event. WP-Cron only fires when somebody requests a page. On a
 * low-traffic store that means billing simply stops until the next visitor
 * arrives — silently, with no failed payment, no error and no email.
 *
 * Two signals are needed, not one:
 *
 * 1. Live queue lag — ArraySubs jobs that are still `pending` with a scheduled
 *    time in the past.
 * 2. Recorded late execution — how late an ArraySubs job actually ran when it
 *    finally did. This exists because the first signal hides the problem from
 *    the person who most needs to see it: an administrator loading wp-admin
 *    IS a page request, so their own visit spawns the runner and drains the
 *    backlog. By the time the dashboard renders, live lag can read zero even
 *    though customers were charged days late.
 *
 * @package ArraySubs\Features\RecurringBilling\Services
 * @since 1.8.13
 */

namespace ArraySubs\Features\RecurringBilling\Services;

defined('ABSPATH') || exit;

use ArraySubs\Supports\ActionScheduler;

/**
 * Detects and reports a stalled Action Scheduler queue.
 */
class CronHealthMonitor
{
    /**
     * Enable auto-loading.
     *
     * @var bool
     */
    public static $loadable = true;

    /**
     * Cached status transient key.
     *
     * @var string
     */
    const TRANSIENT_STATUS = 'arraysubs_cron_health_status';

    /**
     * Option holding the worst recent late execution.
     *
     * @var string
     */
    const OPTION_LAST_LATE = 'arraysubs_cron_health_last_late';

    /**
     * Per-user marker for permanently hiding the admin notice.
     *
     * @var string
     */
    const USER_META_NOTICE_DISMISSED = 'arraysubs_cron_health_notice_dismissed';

    /**
     * Lag at which the queue is considered behind, in seconds.
     *
     * @var int
     */
    const DEFAULT_WARNING_LAG = HOUR_IN_SECONDS;

    /**
     * Lag at which billing is considered materially broken, in seconds.
     *
     * @var int
     */
    const DEFAULT_CRITICAL_LAG = 6 * HOUR_IN_SECONDS;

    /**
     * How long a recorded late execution stays relevant, in seconds.
     *
     * @var int
     */
    const LATE_RECORD_TTL = 7 * DAY_IN_SECONDS;

    /**
     * Upper bound on the stalled-job count query.
     *
     * @var int
     */
    const COUNT_CAP = 1000;

    /**
     * Constructor.
     */
    public function __construct()
    {
        add_action('admin_notices', [$this, 'renderAdminNotice']);
        add_filter('site_status_tests', [$this, 'registerSiteHealthTest']);
        add_action('action_scheduler_after_execute', [$this, 'recordLateExecution'], 10, 2);
        add_action('admin_init', [$this, 'maybeHandleRecheck']);
        add_action('admin_init', [$this, 'maybeHandleNoticeDismissal']);
    }

    // ─── Status ──────────────────────────────────────────────────────────

    /**
     * Get the current cron health status.
     *
     * Cached in a transient because `admin_notices` fires on every admin
     * screen. The unhealthy TTL is deliberately shorter than the healthy one
     * so the warning clears promptly once a server cron is configured.
     *
     * @param bool $force Bypass the cache.
     * @return array{
     *     available: bool,
     *     severity: string,
     *     lag_seconds: int,
     *     stalled_count: int,
     *     stalled_capped: bool,
     *     oldest_hook: string,
     *     late_lag_seconds: int,
     *     late_hook: string,
     *     late_executed_at: int
     * }
     */
    public static function getStatus(bool $force = false): array
    {
        if (! $force) {
            $cached = get_transient(self::TRANSIENT_STATUS);

            if (is_array($cached) && isset($cached['severity'])) {
                return $cached;
            }
        }

        $status = self::measure();

        set_transient(
            self::TRANSIENT_STATUS,
            $status,
            'good' === $status['severity'] ? 15 * MINUTE_IN_SECONDS : 5 * MINUTE_IN_SECONDS
        );

        return $status;
    }

    /**
     * Measure queue lag and merge in the recorded late execution.
     *
     * @return array<string, mixed>
     */
    private static function measure(): array
    {
        $status = [
            'available'        => false,
            'severity'         => 'good',
            'lag_seconds'      => 0,
            'stalled_count'    => 0,
            'stalled_capped'   => false,
            'oldest_hook'      => '',
            'late_lag_seconds' => 0,
            'late_hook'        => '',
            'late_executed_at' => 0,
        ];

        $late = self::getRecordedLateExecution();

        if (! empty($late)) {
            $status['late_lag_seconds'] = (int) $late['lag'];
            $status['late_hook']        = (string) $late['hook'];
            $status['late_executed_at'] = (int) $late['executed_at'];
        }

        if (! class_exists('\ActionScheduler_Store')) {
            return self::withSeverity($status);
        }

        global $wpdb;

        if (! $wpdb instanceof \wpdb) {
            return self::withSeverity($status);
        }

        $actions_table = $wpdb->prefix . 'actionscheduler_actions';
        $hook_prefix   = $wpdb->esc_like('arraysubs_') . '%';
        $now           = gmdate('Y-m-d H:i:s');

        // Both queries interpolate only $wpdb->prefix-derived table names; every
        // caller-supplied value goes through prepare() placeholders.
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        try {
            // Oldest ArraySubs job that should already have run. Uses Action
            // Scheduler's (hook, status, scheduled_date_gmt) index.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Queue-lag probe; cached in a transient by the caller.
            $oldest = $wpdb->get_row($wpdb->prepare(
                "SELECT hook, scheduled_date_gmt
                 FROM {$actions_table}
                 WHERE status = %s
                   AND hook LIKE %s
                   AND scheduled_date_gmt < %s
                 ORDER BY scheduled_date_gmt ASC
                 LIMIT 1",
                \ActionScheduler_Store::STATUS_PENDING,
                $hook_prefix,
                $now
            ), ARRAY_A);
        } catch (\Throwable $throwable) {
            if (function_exists('wc_get_logger')) {
                wc_get_logger()->warning(
                    'ArraySubs could not probe the Action Scheduler queue for renewal lag: ' . $throwable->getMessage(),
                    ['source' => 'arraysubs']
                );
            }

            return self::withSeverity($status);
        }

        $status['available'] = true;

        if (empty($oldest['scheduled_date_gmt'])) {
            return self::withSeverity($status);
        }

        $scheduled = strtotime((string) $oldest['scheduled_date_gmt'] . ' UTC');

        if (! $scheduled) {
            return self::withSeverity($status);
        }

        $status['lag_seconds'] = max(0, time() - $scheduled);
        $status['oldest_hook'] = (string) ($oldest['hook'] ?? '');

        try {
            // Bounded so a 50k-renewal backlog does not scan every row just to
            // render a notice. Anything at the cap is reported as "N+".
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded count; cached in a transient by the caller.
            $count = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM (
                     SELECT 1
                     FROM {$actions_table}
                     WHERE status = %s
                       AND hook LIKE %s
                       AND scheduled_date_gmt < %s
                     LIMIT %d
                 ) capped",
                \ActionScheduler_Store::STATUS_PENDING,
                $hook_prefix,
                $now,
                self::COUNT_CAP
            ));
        } catch (\Throwable $throwable) {
            $count = 0;
        }
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        $status['stalled_count']  = $count;
        $status['stalled_capped'] = $count >= self::COUNT_CAP;

        return self::withSeverity($status);
    }

    /**
     * Resolve severity from the worse of live lag and recorded lateness.
     *
     * @param array<string, mixed> $status Partial status.
     * @return array<string, mixed>
     */
    private static function withSeverity(array $status): array
    {
        $worst = max((int) $status['lag_seconds'], (int) $status['late_lag_seconds']);

        if ($worst >= self::criticalLagSeconds()) {
            $status['severity'] = 'critical';
        } elseif ($worst >= self::warningLagSeconds()) {
            $status['severity'] = 'warning';
        } else {
            $status['severity'] = 'good';
        }

        return $status;
    }

    /**
     * Lag threshold at which the queue counts as behind.
     *
     * @return int Seconds.
     */
    public static function warningLagSeconds(): int
    {
        /**
         * Filter the lag at which ArraySubs warns that scheduled jobs are late.
         *
         * @param int $seconds Default one hour.
         */
        return max(300, (int) apply_filters('arraysubs_cron_health_warning_lag_seconds', self::DEFAULT_WARNING_LAG));
    }

    /**
     * Lag threshold at which billing counts as broken.
     *
     * @return int Seconds.
     */
    public static function criticalLagSeconds(): int
    {
        /**
         * Filter the lag at which ArraySubs treats scheduled jobs as failing.
         *
         * @param int $seconds Default six hours.
         */
        $critical = (int) apply_filters('arraysubs_cron_health_critical_lag_seconds', self::DEFAULT_CRITICAL_LAG);

        return max(self::warningLagSeconds(), $critical);
    }

    // ─── Recorded late execution ─────────────────────────────────────────

    /**
     * Record how late a billing job actually ran.
     *
     * Only the three jobs that move money or reach the customer are tracked,
     * and only when they are already past the warning threshold, so a healthy
     * site performs zero writes no matter how many actions it executes. A
     * later record only replaces the stored one when it is worse, or when the
     * stored one has aged out.
     *
     * @param int   $action_id Action Scheduler action ID.
     * @param mixed $action    Action Scheduler action object.
     * @return void
     */
    public function recordLateExecution($action_id, $action = null): void
    {
        if (! is_object($action) || ! method_exists($action, 'get_hook') || ! method_exists($action, 'get_schedule')) {
            return;
        }

        try {
            $hook = (string) $action->get_hook();

            $tracked = [
                ActionScheduler::HOOK_PROCESS_RENEWAL,
                ActionScheduler::HOOK_GENERATE_RENEWAL_INVOICE,
                ActionScheduler::HOOK_SEND_RENEWAL_REMINDER,
            ];

            if (! in_array($hook, $tracked, true)) {
                return;
            }

            $schedule = $action->get_schedule();

            if (! is_object($schedule) || ! method_exists($schedule, 'get_date')) {
                return;
            }

            $date = $schedule->get_date();

            if (! $date instanceof \DateTime) {
                return;
            }

            $lag = time() - $date->getTimestamp();

            if ($lag < self::warningLagSeconds()) {
                return;
            }

            $existing = self::getRecordedLateExecution();

            if (! empty($existing) && (int) $existing['lag'] >= $lag) {
                return;
            }

            update_option(
                self::OPTION_LAST_LATE,
                [
                    'hook'        => $hook,
                    'lag'         => $lag,
                    'executed_at' => time(),
                ],
                false
            );

            delete_transient(self::TRANSIENT_STATUS);
        } catch (\Throwable $throwable) {
            // A health probe must never break queue execution.
            return;
        }
    }

    /**
     * Read the recorded late execution, discarding it once it ages out.
     *
     * @return array{hook: string, lag: int, executed_at: int}|array{}
     */
    private static function getRecordedLateExecution(): array
    {
        $record = get_option(self::OPTION_LAST_LATE, []);

        if (! is_array($record) || empty($record['executed_at']) || empty($record['lag'])) {
            return [];
        }

        if ((time() - (int) $record['executed_at']) > self::LATE_RECORD_TTL) {
            delete_option(self::OPTION_LAST_LATE);

            return [];
        }

        return [
            'hook'        => (string) ($record['hook'] ?? ''),
            'lag'         => (int) $record['lag'],
            'executed_at' => (int) $record['executed_at'],
        ];
    }

    // ─── Runner detection ────────────────────────────────────────────────

    /**
     * Describe how scheduled jobs are supposed to run on this site.
     *
     * @return array{mode: string, summary: string}
     */
    public static function describeRunner(): array
    {
        if (defined('DISABLE_WP_CRON') && DISABLE_WP_CRON) {
            return [
                'mode'    => 'server_cron',
                'summary' => __('DISABLE_WP_CRON is set, so scheduled jobs depend entirely on a server cron calling wp-cron.php. That cron does not appear to be running.', 'arraysubs'),
            ];
        }

        if (defined('ALTERNATE_WP_CRON') && ALTERNATE_WP_CRON) {
            return [
                'mode'    => 'alternate',
                'summary' => __('ALTERNATE_WP_CRON is enabled, so scheduled jobs run through a redirect on visitor page loads. With little traffic, renewals are not processed.', 'arraysubs'),
            ];
        }

        return [
            'mode'    => 'wp_cron',
            'summary' => __("WordPress's built-in cron only runs when somebody visits/ loads a page. On a low-traffic store, renewals are not charged until the next visitor arrives.", 'arraysubs'),
        ];
    }

    // ─── Admin notice ────────────────────────────────────────────────────

    /**
     * Clear the cached status when an administrator asks for a re-check.
     *
     * @return void
     */
    public function maybeHandleRecheck(): void
    {
        if (! isset($_GET['arraysubs_cron_health_recheck'])) {
            return;
        }

        if (! current_user_can('manage_woocommerce')) {
            return;
        }

        $nonce = isset($_GET['_wpnonce']) ? sanitize_text_field(wp_unslash($_GET['_wpnonce'])) : '';

        if (! wp_verify_nonce($nonce, 'arraysubs_cron_health_recheck')) {
            return;
        }

        delete_transient(self::TRANSIENT_STATUS);
        delete_option(self::OPTION_LAST_LATE);

        wp_safe_redirect(remove_query_arg(['arraysubs_cron_health_recheck', '_wpnonce']));
        exit;
    }

    /**
     * Permanently hide the admin notice for the current administrator.
     *
     * Site Health continues to report the underlying problem after dismissal.
     *
     * @return void
     */
    public function maybeHandleNoticeDismissal(): void
    {
        if (! isset($_GET['arraysubs_cron_health_dismiss'])) {
            return;
        }

        if (! current_user_can('manage_woocommerce')) {
            return;
        }

        $nonce = isset($_GET['_wpnonce']) ? sanitize_text_field(wp_unslash($_GET['_wpnonce'])) : '';

        if (! wp_verify_nonce($nonce, 'arraysubs_cron_health_dismiss')) {
            return;
        }

        update_user_meta(get_current_user_id(), self::USER_META_NOTICE_DISMISSED, 'yes');

        wp_safe_redirect(remove_query_arg(['arraysubs_cron_health_dismiss', '_wpnonce']));
        exit;
    }

    /**
     * Render the stalled-queue notice on screens an administrator actually visits.
     *
     * @return void
     */
    public function renderAdminNotice(): void
    {
        if (! $this->isRelevantScreen()) {
            return;
        }

        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Notice markup is escaped by getAdminNoticeHtml().
        echo self::getAdminNoticeHtml();
    }

    /**
     * Build the shared notice for Scheduled Actions and the React Gateway Logs page.
     *
     * @param string $return_fragment Hash route to preserve on notice action links.
     * @return string Escaped notice markup, or an empty string when hidden or healthy.
     */
    public static function getAdminNoticeHtml(string $return_fragment = ''): string
    {
        if (! current_user_can('manage_woocommerce')) {
            return '';
        }

        if ('yes' === get_user_meta(get_current_user_id(), self::USER_META_NOTICE_DISMISSED, true)) {
            return '';
        }

        $status = self::getStatus();

        if ('good' === $status['severity']) {
            return '';
        }

        $runner = self::describeRunner();

        ob_start();

        printf(
            '<div class="notice notice-%s"><p><strong>%s</strong></p><p>%s</p>',
            'critical' === $status['severity'] ? 'error' : 'warning',
            esc_html__('ArraySubs: scheduled jobs are not running on time', 'arraysubs'),
            esc_html($runner['summary'])
        );

        echo '<ul style="list-style:disc;margin-left:20px;">';

        foreach (self::evidenceLines($status) as $line) {
            printf('<li>%s</li>', esc_html($line));
        }

        echo '</ul>';

        printf(
            '<p>%s</p>',
            esc_html__('Until this is fixed, renewals may charge late, renewal reminders may go out late, and overdue subscriptions may not be moved through their grace period.', 'arraysubs')
        );

        printf(
            '<p>%s</p>',
            esc_html__('Ignore this message if your store is in staging phase or early stage when the low traffic is expected.', 'arraysubs')
        );

        echo '<p><strong>' . esc_html__('Recommended fix', 'arraysubs') . '</strong></p>';
        echo '<p>' . esc_html__('Just forward this message to your hosting provider or someone who manages your hosting.', 'arraysubs') . '</p>';
        echo '<ol style="margin-left:20px;">';

        printf(
            '<li>%s<br><code>%s</code></li>',
            esc_html__('Add this to wp-config.php, above the "stop editing" line:', 'arraysubs'),
            esc_html("define( 'DISABLE_WP_CRON', true );")
        );

        printf(
            '<li>%s<br><code>%s</code></li>',
            esc_html__('Add a server cron job that runs every minute:', 'arraysubs'),
            esc_html('* * * * * curl -s ' . site_url('wp-cron.php?doing_wp_cron') . ' > /dev/null 2>&1')
        );

        echo '</ol>';

        printf(
            '<p><a class="button button-secondary" href="%1$s">%2$s</a> <a class="button button-secondary" href="%3$s">%4$s</a></p>',
            esc_url(wp_nonce_url(
                add_query_arg('arraysubs_cron_health_recheck', '1'),
                'arraysubs_cron_health_recheck'
            ) . $return_fragment),
            esc_html__('Re-check now', 'arraysubs'),
            esc_url(wp_nonce_url(
                add_query_arg('arraysubs_cron_health_dismiss', '1'),
                'arraysubs_cron_health_dismiss'
            ) . $return_fragment),
            esc_html__('Do not show this again', 'arraysubs')
        );

        echo '</div>';

        return (string) ob_get_clean();
    }

    /**
     * Human-readable evidence lines for the current status.
     *
     * @param array<string, mixed> $status Status payload.
     * @return array<int, string>
     */
    private static function evidenceLines(array $status): array
    {
        $lines = [];

        if ($status['lag_seconds'] > 0) {
            $count = (int) $status['stalled_count'];

            $lines[] = sprintf(
                /* translators: 1: number of jobs, 2: human-readable duration. */
                _n(
                    '%1$s ArraySubs job is waiting to run; the oldest was due %2$s ago.',
                    '%1$s ArraySubs jobs are waiting to run; the oldest was due %2$s ago.',
                    $count,
                    'arraysubs'
                ),
                $status['stalled_capped'] ? number_format_i18n(self::COUNT_CAP) . '+' : number_format_i18n($count),
                human_time_diff(time() - (int) $status['lag_seconds'], time())
            );
        }

        if ($status['late_lag_seconds'] > 0) {
            $lines[] = sprintf(
                /* translators: 1: how late the job ran, 2: how long ago it ran. */
                __('A renewal job last ran %1$s behind schedule (%2$s ago). Loading this page may have drained the queue, which is why the count above can look healthy.', 'arraysubs'),
                human_time_diff(time() - (int) $status['late_lag_seconds'], time()),
                human_time_diff((int) $status['late_executed_at'], time())
            );
        }

        if (empty($lines)) {
            $lines[] = __('Scheduled jobs are running later than expected.', 'arraysubs');
        }

        return $lines;
    }

    /**
     * Render the native notice on Site Health Status and WooCommerce Scheduled Actions.
     * The React app mounts its copy exclusively on the Gateway Logs route.
     *
     * @return bool
     */
    private function isRelevantScreen(): bool
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only screen detection.
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only tab detection.
        $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : '';

        $screen = function_exists('get_current_screen') ? get_current_screen() : null;

        if ($screen instanceof \WP_Screen && 'site-health' === $screen->id) {
            return '' === $tab;
        }

        return 'wc-status' === $page && 'action-scheduler' === $tab;
    }

    // ─── Site Health ─────────────────────────────────────────────────────

    /**
     * Register the Site Health test.
     *
     * @param array<string, array<string, mixed>> $tests Registered tests.
     * @return array<string, array<string, mixed>>
     */
    public function registerSiteHealthTest(array $tests): array
    {
        $tests['direct']['arraysubs_cron_health'] = [
            'label' => __('Scheduled subscription jobs', 'arraysubs'),
            'test'  => [$this, 'siteHealthTest'],
        ];

        return $tests;
    }

    /**
     * Site Health test callback.
     *
     * @return array<string, mixed>
     */
    public function siteHealthTest(): array
    {
        $status = self::getStatus();
        $runner = self::describeRunner();

        $result = [
            'label'       => __('Subscription renewals are running on schedule', 'arraysubs'),
            'status'      => 'good',
            'badge'       => [
                'label' => __('Subscriptions', 'arraysubs'),
                'color' => 'blue',
            ],
            'description' => '<p>' . esc_html__('ArraySubs renewals, invoices and reminders are processing on time.', 'arraysubs') . '</p>',
            'actions'     => '',
            'test'        => 'arraysubs_cron_health',
        ];

        if (! $status['available']) {
            $result['status']      = 'recommended';
            $result['label']       = __('Subscription job queue could not be checked', 'arraysubs');
            $result['description'] = '<p>' . esc_html__('Action Scheduler is not available, so ArraySubs cannot confirm that renewals are being processed.', 'arraysubs') . '</p>';

            return $result;
        }

        if ('good' === $status['severity']) {
            return $result;
        }

        $result['status'] = 'critical' === $status['severity'] ? 'critical' : 'recommended';
        $result['label']  = __('ArraySubs: scheduled jobs are not running on time', 'arraysubs');

        $description = '<p>' . esc_html($runner['summary']) . '</p><ul>';

        foreach (self::evidenceLines($status) as $line) {
            $description .= '<li>' . esc_html($line) . '</li>';
        }

        $description .= '</ul><p>' . esc_html__('Until this is fixed, renewals may charge late, renewal reminders may go out late, and overdue subscriptions may not be moved through their grace period.', 'arraysubs') . '</p>';
        $description .= '<p>' . esc_html__('Ignore this message if your store is in staging phase or early stage when the low traffic is expected.', 'arraysubs') . '</p>';

        $result['description'] = $description;

        $result['actions'] = '<p><strong>' . esc_html__('Recommended fix', 'arraysubs') . '</strong></p>'
            . '<p>' . esc_html__('Just forward this message to your hosting provider or someone who manages your hosting.', 'arraysubs') . '</p>'
            . '<p>' . esc_html__('Disable WP-Cron and run it from a real server cron instead:', 'arraysubs') . '</p>'
            . '<p><code>' . esc_html("define( 'DISABLE_WP_CRON', true );") . '</code><br>'
            . '<code>' . esc_html('* * * * * curl -s ' . site_url('wp-cron.php?doing_wp_cron') . ' > /dev/null 2>&1') . '</code></p>';

        return $result;
    }
}
