<?php

/**
 * Subscription Paused Email
 *
 * Sent to customers after a subscription is paused.
 *
 * @package ArraySubs\Features\Emails\Emails
 * @since 1.8.12
 */

namespace ArraySubs\Features\Emails\Emails;

defined('ABSPATH') || exit;

use ArraySubs\Features\Emails\Abstracts\BaseSubscriptionEmail;

/**
 * Subscription Paused Email class.
 */
class SubscriptionPausedEmail extends BaseSubscriptionEmail
{
    /** @var string Formatted pause start date. */
    protected string $pause_date = '';

    /** @var string Formatted automatic resume date. */
    protected string $resume_date = '';

    /** @var string Human-readable pause duration. */
    protected string $pause_duration = '';

    /** @var string Customer-provided pause reason. */
    protected string $pause_reason = '';

    /**
     * Constructor.
     */
    public function __construct()
    {
        $this->id             = 'arraysubs_subscription_paused';
        $this->customer_email = true;
        $this->title          = __('[ArraySubs] Subscription Paused', 'arraysubs');
        $this->description    = __('Sent to customers after their subscription is paused.', 'arraysubs');

        $this->heading = $this->get_default_heading();
        $this->subject = $this->get_default_subject();

        $this->template_html  = 'customer-subscription-paused.php';
        $this->template_plain = 'plain/customer-subscription-paused.php';

        $now = \current_time('timestamp', true);
        $this->pause_date = \arraysubs_format_timestamp_local($now, \get_option('date_format'));
        $this->resume_date = \arraysubs_format_timestamp_local(
            strtotime('+30 days', $now),
            \get_option('date_format')
        );
        $this->pause_duration = sprintf(
            /* translators: %d: number of paused days. */
            _n('%d day', '%d days', 30, 'arraysubs'),
            30
        );
        $this->pause_reason = __('Not specified', 'arraysubs');

        $this->placeholders['{pause_date}'] = $this->pause_date;
        $this->placeholders['{resume_date}'] = $this->resume_date;
        $this->placeholders['{pause_duration}'] = $this->pause_duration;
        $this->placeholders['{pause_reason}'] = $this->pause_reason;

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

        $this->pause_date = $this->sanitize_text_argument($args['pause_date'] ?? '');
        $this->resume_date = $this->sanitize_text_argument($args['resume_date'] ?? '');
        $this->pause_duration = $this->sanitize_text_argument($args['pause_duration'] ?? '');
        $this->pause_reason = $this->sanitize_text_argument($args['pause_reason'] ?? '', true);

        if ('' === $this->pause_date) {
            $this->pause_date = \arraysubs_format_date_local(
                (string) \get_post_meta($this->subscription_id, '_pause_start_date', true)
            );
        }
        if ('' === $this->resume_date) {
            $pause_end = (string) \get_post_meta($this->subscription_id, '_pause_end_date', true);
            $this->resume_date = '' !== $pause_end
                ? \arraysubs_format_date_local($pause_end)
                : __('Indefinite', 'arraysubs');
        }
        if ('' === $this->pause_duration) {
            $duration_days = (int) \get_post_meta($this->subscription_id, '_pause_duration_days', true);
            $this->pause_duration = $duration_days > 0
                ? sprintf(
                    /* translators: %d: number of paused days. */
                    _n('%d day', '%d days', $duration_days, 'arraysubs'),
                    $duration_days
                )
                : __('Indefinite', 'arraysubs');
        }
        if ('' === $this->pause_reason) {
            $this->pause_reason = __('Not specified', 'arraysubs');
        }

        $this->placeholders['{pause_date}'] = $this->pause_date;
        $this->placeholders['{resume_date}'] = $this->resume_date;
        $this->placeholders['{pause_duration}'] = $this->pause_duration;
        $this->placeholders['{pause_reason}'] = $this->pause_reason;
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
        $args['arraysubs_pause_date'] = $this->pause_date;
        $args['arraysubs_resume_date'] = $this->resume_date;
        $args['arraysubs_pause_duration'] = $this->pause_duration;
        $args['arraysubs_pause_reason'] = $this->pause_reason;

        return $args;
    }

    /**
     * Sanitize a scalar event argument.
     *
     * @param mixed $value Raw value.
     * @param bool  $textarea Whether line breaks should be preserved.
     * @return string
     */
    private function sanitize_text_argument($value, bool $textarea = false): string
    {
        if (!is_scalar($value)) {
            return '';
        }

        return $textarea
            ? \sanitize_textarea_field((string) $value)
            : \sanitize_text_field((string) $value);
    }

    /**
     * Get default additional content.
     *
     * @return string
     */
    public function get_default_additional_content(): string
    {
        return __('Renewal billing is suspended while your subscription is paused. It will resume automatically on the date shown above unless you resume it sooner.', 'arraysubs');
    }

    /** Translate the default subject after the email locale is selected. */
    public function get_default_subject(): string
    {
        return __('[{site_title}] Subscription paused for {product_name}', 'arraysubs');
    }

    /** Translate the default heading after the email locale is selected. */
    public function get_default_heading(): string
    {
        return __('Your subscription is paused', 'arraysubs');
    }
}
