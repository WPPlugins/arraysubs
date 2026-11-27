<?php

/**
 * Recovery Notice
 *
 * Reports what the unattended recovery run did, and keeps the records that
 * still need a human visible after the queue drains.
 *
 * The run itself is silent by design. This notice exists so that "we charged
 * some of your customers and could not fix others" is never something a store
 * owner has to discover from their gateway dashboard.
 *
 * @package ArraySubs\Features\BillingContextRecovery\Services
 */

namespace ArraySubs\Features\BillingContextRecovery\Services;

defined('ABSPATH') || exit;

class RecoveryNotice
{
    /**
     * Not auto-loadable: driven by Hooks, not by the loader.
     *
     * @var bool
     */
    public static $loadable = false;

    /**
     * Option holding the generation whose summary the admin dismissed.
     */
    private const OPTION_DISMISSED = 'arraysubs_billing_recovery_notice_dismissed';

    /**
     * Build the billing recovery summary for the billing diagnostics screens.
     *
     * @param string $return_url URL with the Gateway health fragment when rendered in the app.
     * @return string Escaped notice markup, or an empty string when hidden.
     */
    public static function getAdminNoticeHtml(string $return_url = ''): string
    {
        if (! current_user_can('manage_woocommerce') && ! current_user_can('manage_options')) {
            return '';
        }

        if (! RecoveryState::sweepComplete()) {
            return '';
        }

        if ((int) get_option(self::OPTION_DISMISSED, 0) >= RecoveryState::GENERATION) {
            return '';
        }

        $summary = RecoveryState::summary();

        if ([] === $summary) {
            return '';
        }

        $repaired = (int) ($summary[RecoveryState::STATE_REPAIRED_NO_CHARGE_NEEDED] ?? 0)
            + (int) ($summary[RecoveryState::STATE_REPAIRED_FUTURE_RENEWAL] ?? 0);
        $charged  = (int) ($summary[RecoveryState::STATE_REPAIRED_AND_RENEWAL_PAID] ?? 0);
        $reconciled = (int) ($summary[RecoveryState::STATE_RECONCILED_EXISTING_CHARGE] ?? 0);
        $auth     = (int) ($summary[RecoveryState::STATE_REQUIRES_CUSTOMER_AUTHENTICATION] ?? 0);
        $needs_pm = (int) ($summary[RecoveryState::STATE_REQUIRES_NEW_PAYMENT_METHOD] ?? 0);
        $declined = (int) ($summary[RecoveryState::STATE_DECLINED_NORMAL_DUNNING] ?? 0);
        $failed   = (int) ($summary[RecoveryState::STATE_FAILED_PERMANENT] ?? 0);

        if (0 === $repaired + $charged + $reconciled + $auth + $needs_pm + $declined + $failed) {
            return '';
        }

        $action_required = $auth + $needs_pm + $failed;
        $class           = $action_required > 0 ? 'notice-warning' : 'notice-success';

        $lines = [];

        if ($repaired > 0) {
            $lines[] = sprintf(
                /* translators: %d: number of subscriptions */
                _n(
                    '%d subscription had its saved payment details restored.',
                    '%d subscriptions had their saved payment details restored.',
                    $repaired,
                    'arraysubs'
                ),
                $repaired
            );
        }

        if ($charged > 0) {
            $lines[] = sprintf(
                /* translators: %d: number of renewals */
                _n(
                    '%d overdue renewal was charged successfully.',
                    '%d overdue renewals were charged successfully.',
                    $charged,
                    'arraysubs'
                ),
                $charged
            );
        }

        if ($reconciled > 0) {
            $lines[] = sprintf(
                /* translators: %d: number of orders */
                _n(
                    '%d order was already paid at the gateway and has been reconciled without a second charge.',
                    '%d orders were already paid at the gateway and have been reconciled without a second charge.',
                    $reconciled,
                    'arraysubs'
                ),
                $reconciled
            );
        }

        if ($declined > 0) {
            $lines[] = sprintf(
                /* translators: %d: number of renewals */
                _n(
                    '%d renewal was declined and is now following your normal retry schedule.',
                    '%d renewals were declined and are now following your normal retry schedule.',
                    $declined,
                    'arraysubs'
                ),
                $declined
            );
        }

        if ($auth > 0) {
            $lines[] = sprintf(
                /* translators: %d: number of subscriptions */
                _n(
                    '%d subscription needs the customer to confirm their payment method.',
                    '%d subscriptions need the customer to confirm their payment method.',
                    $auth,
                    'arraysubs'
                ),
                $auth
            );
        }

        if ($needs_pm > 0) {
            $lines[] = sprintf(
                /* translators: %d: number of subscriptions */
                _n(
                    '%d subscription needs a new payment method from the customer.',
                    '%d subscriptions need a new payment method from the customer.',
                    $needs_pm,
                    'arraysubs'
                ),
                $needs_pm
            );
        }

        if ($failed > 0) {
            $lines[] = sprintf(
                /* translators: %d: number of subscriptions */
                _n(
                    '%d subscription could not be repaired automatically.',
                    '%d subscriptions could not be repaired automatically.',
                    $failed,
                    'arraysubs'
                ),
                $failed
            );
        }

        $dismiss_url = admin_url('admin-post.php?action=arraysubs_dismiss_recovery_notice');
        if ('' !== $return_url) {
            // Browsers omit the hash route from the HTTP Referer header.
            $dismiss_url = add_query_arg('_wp_http_referer', rawurlencode($return_url), $dismiss_url);
        }
        $dismiss_url = wp_nonce_url($dismiss_url, 'arraysubs_dismiss_recovery_notice');

        ob_start();

        printf(
            '<div class="notice %1$s"><p><strong>%2$s</strong></p><ul style="list-style:disc;margin-left:20px;">',
            esc_attr($class),
            esc_html__('ArraySubs restored automatic billing for subscriptions that are affected', 'arraysubs')
        );

        foreach ($lines as $line) {
            printf('<li>%s</li>', esc_html($line));
        }

        printf(
            '</ul><p><a href="%1$s" class="button">%2$s</a></p></div>',
            esc_url($dismiss_url),
            esc_html__('Dismiss', 'arraysubs')
        );

        return (string) ob_get_clean();
    }

    /**
     * Persist the admin's dismissal of the current generation's summary.
     *
     * @return void
     */
    public static function handleDismissal(): void
    {
        if (! current_user_can('manage_woocommerce') && ! current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to do that.', 'arraysubs'), '', ['response' => 403]);
        }

        check_admin_referer('arraysubs_dismiss_recovery_notice');

        update_option(self::OPTION_DISMISSED, RecoveryState::GENERATION, false);

        wp_safe_redirect(wp_get_referer() ?: admin_url());
        exit;
    }
}
