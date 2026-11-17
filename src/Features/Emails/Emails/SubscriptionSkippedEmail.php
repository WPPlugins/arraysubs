<?php

/**
 * Subscription Skipped Email
 *
 * Sent to customers after one or more upcoming renewal cycles are skipped.
 *
 * @package ArraySubs\Features\Emails\Emails
 * @since 1.8.12
 */

namespace ArraySubs\Features\Emails\Emails;

defined('ABSPATH') || exit;

use ArraySubs\Features\Emails\Abstracts\BaseSubscriptionEmail;

/**
 * Subscription Skipped Email class.
 */
class SubscriptionSkippedEmail extends BaseSubscriptionEmail
{
    /** @var int Number of renewal cycles skipped. */
    protected int $skipped_cycles = 1;

    /** @var string Formatted next payment date. */
    protected string $next_payment_date = '';

    /** @var string Customer-provided skip reason. */
    protected string $skip_reason = '';

    /**
     * Constructor.
     */
    public function __construct()
    {
        $this->id             = 'arraysubs_subscription_skipped';
        $this->customer_email = true;
        $this->title          = __('[ArraySubs] Renewal Skipped', 'arraysubs');
        $this->description    = __('Sent to customers after one or more subscription renewal cycles are skipped.', 'arraysubs');

        $this->heading = $this->get_default_heading();
        $this->subject = $this->get_default_subject();

        $this->template_html  = 'customer-subscription-skipped.php';
        $this->template_plain = 'plain/customer-subscription-skipped.php';

        $this->next_payment_date = \arraysubs_format_timestamp_local(
            strtotime('+2 months', \current_time('timestamp', true)),
            \get_option('date_format')
        );
        $this->skip_reason = __('Not specified', 'arraysubs');

        $this->placeholders['{skipped_cycles}'] = (string) $this->skipped_cycles;
        $this->placeholders['{next_payment_date}'] = $this->next_payment_date;
        $this->placeholders['{skip_reason}'] = $this->skip_reason;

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

        $cycles = is_numeric($args['skipped_cycles'] ?? null)
            ? (int) $args['skipped_cycles']
            : (int) \get_post_meta($this->subscription_id, '_skip_cycles_count', true);
        $this->skipped_cycles = max(1, $cycles);

        $next_payment_date = $args['next_payment_date'] ?? '';
        $this->next_payment_date = is_scalar($next_payment_date)
            ? \sanitize_text_field((string) $next_payment_date)
            : '';
        if ('' === $this->next_payment_date) {
            $this->next_payment_date = \arraysubs_format_date_local(
                (string) \get_post_meta($this->subscription_id, '_next_payment_date', true)
            );
        }

        $skip_reason = $args['skip_reason'] ?? \get_post_meta($this->subscription_id, '_skip_reason', true);
        $this->skip_reason = is_scalar($skip_reason)
            ? \sanitize_textarea_field((string) $skip_reason)
            : '';
        if ('' === $this->skip_reason) {
            $this->skip_reason = __('Not specified', 'arraysubs');
        }

        $this->placeholders['{skipped_cycles}'] = (string) $this->skipped_cycles;
        $this->placeholders['{next_payment_date}'] = $this->next_payment_date;
        $this->placeholders['{skip_reason}'] = $this->skip_reason;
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
        $args['arraysubs_skipped_cycles'] = $this->skipped_cycles;
        $args['arraysubs_next_payment_date'] = $this->next_payment_date;
        $args['arraysubs_skip_reason'] = $this->skip_reason;

        return $args;
    }

    /**
     * Get default additional content.
     *
     * @return string
     */
    public function get_default_additional_content(): string
    {
        return __('No payment will be collected for the skipped cycle. Your updated schedule is shown above.', 'arraysubs');
    }

    /** Translate the default subject after the email locale is selected. */
    public function get_default_subject(): string
    {
        return __('[{site_title}] Renewal skipped for {product_name}', 'arraysubs');
    }

    /** Translate the default heading after the email locale is selected. */
    public function get_default_heading(): string
    {
        return __('Your renewal has been skipped', 'arraysubs');
    }
}
