<?php

/**
 * Subscription Resumed Email
 *
 * Sent to customers after a paused subscription resumes.
 *
 * @package ArraySubs\Features\Emails\Emails
 * @since 1.8.12
 */

namespace ArraySubs\Features\Emails\Emails;

defined('ABSPATH') || exit;

use ArraySubs\Features\Emails\Abstracts\BaseSubscriptionEmail;

/**
 * Subscription Resumed Email class.
 */
class SubscriptionResumedEmail extends BaseSubscriptionEmail
{
    /** @var string Formatted next payment date. */
    protected string $next_payment_date = '';

    /** @var string Human-readable elapsed pause duration. */
    protected string $paused_duration = '';

    /** @var bool Whether the scheduled job resumed the subscription. */
    protected bool $automatic_resume = false;

    /**
     * Constructor.
     */
    public function __construct()
    {
        $this->id             = 'arraysubs_subscription_resumed';
        $this->customer_email = true;
        $this->title          = __('[ArraySubs] Subscription Resumed', 'arraysubs');
        $this->description    = __('Sent to customers after a paused subscription resumes.', 'arraysubs');

        $this->heading = $this->get_default_heading();
        $this->subject = $this->get_default_subject();

        $this->template_html  = 'customer-subscription-resumed.php';
        $this->template_plain = 'plain/customer-subscription-resumed.php';

        $this->next_payment_date = \arraysubs_format_timestamp_local(
            strtotime('+1 month', \current_time('timestamp', true)),
            \get_option('date_format')
        );
        $this->paused_duration = sprintf(
            /* translators: %d: number of paused days. */
            _n('%d day', '%d days', 30, 'arraysubs'),
            30
        );
        $this->placeholders['{next_payment_date}'] = $this->next_payment_date;
        $this->placeholders['{paused_duration}'] = $this->paused_duration;
        $this->placeholders['{resume_type}'] = __('Manual', 'arraysubs');

        parent::__construct();
    }

    /**
     * Populate event-specific placeholders.
     *
     * @param array $args Additional arguments.
     * @return void
     */
    protected function populate_placeholders(array $args = []): void
    {
        parent::populate_placeholders($args);

        $next_payment_date = $args['next_payment_date'] ?? '';
        $this->next_payment_date = is_scalar($next_payment_date)
            ? \sanitize_text_field((string) $next_payment_date)
            : '';
        if ('' === $this->next_payment_date) {
            $this->next_payment_date = \arraysubs_format_date_local(
                (string) \get_post_meta($this->subscription_id, '_next_payment_date', true)
            );
        }

        $paused_days = is_numeric($args['paused_days'] ?? null)
            ? max(0, (int) $args['paused_days'])
            : 0;
        $paused_seconds = is_numeric($args['paused_seconds'] ?? null)
            ? max(0, (int) $args['paused_seconds'])
            : 0;
        $this->paused_duration = $this->format_pause_duration($paused_days, $paused_seconds);
        $this->automatic_resume = !empty($args['is_auto']);

        $this->placeholders['{next_payment_date}'] = $this->next_payment_date;
        $this->placeholders['{paused_duration}'] = $this->paused_duration;
        $this->placeholders['{resume_type}'] = $this->automatic_resume
            ? __('Automatic', 'arraysubs')
            : __('Manual', 'arraysubs');
    }

    /**
     * Get template arguments.
     *
     * @param bool $plain_text Whether plain text is being rendered.
     * @return array
     */
    protected function get_template_args(bool $plain_text = false): array
    {
        $args = parent::get_template_args($plain_text);
        $args['arraysubs_next_payment_date'] = $this->next_payment_date;
        $args['arraysubs_paused_duration'] = $this->paused_duration;
        $args['arraysubs_automatic_resume'] = $this->automatic_resume;

        return $args;
    }

    /**
     * Format the actual elapsed pause duration.
     *
     * @param int $days    Complete days paused.
     * @param int $seconds Exact paused seconds.
     * @return string
     */
    private function format_pause_duration(int $days, int $seconds): string
    {
        if ($days > 0) {
            return sprintf(
                /* translators: %d: number of paused days. */
                _n('%d day', '%d days', $days, 'arraysubs'),
                $days
            );
        }

        if ($seconds >= HOUR_IN_SECONDS) {
            $hours = max(1, (int) floor($seconds / HOUR_IN_SECONDS));

            return sprintf(
                /* translators: %d: number of paused hours. */
                _n('%d hour', '%d hours', $hours, 'arraysubs'),
                $hours
            );
        }

        return __('Less than one hour', 'arraysubs');
    }

    /**
     * Get default additional content.
     *
     * @return string
     */
    public function get_default_additional_content(): string
    {
        // Neutral: the template shows the updated date, which for a trial that
        // changes plan is when the trial ends, not a payment.
        return __('Your subscription is active again, with the updated dates shown above.', 'arraysubs');
    }

    /** Translate the default subject after the email locale is selected. */
    public function get_default_subject(): string
    {
        return __('[{site_title}] Subscription resumed for {product_name}', 'arraysubs');
    }

    /** Translate the default heading after the email locale is selected. */
    public function get_default_heading(): string
    {
        return __('Your subscription has resumed', 'arraysubs');
    }
}
