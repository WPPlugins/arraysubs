<?php

/**
 * Skip Undone Email
 *
 * Sent to customers when a scheduled renewal skip is removed.
 *
 * @package ArraySubs\Features\Emails\Emails
 * @since 1.8.12
 */

namespace ArraySubs\Features\Emails\Emails;

defined('ABSPATH') || exit;

use ArraySubs\Features\Emails\Abstracts\BaseSubscriptionEmail;

/**
 * Skip Undone Email class.
 */
class SkipUndoneEmail extends BaseSubscriptionEmail
{
    /** @var int Number of restored renewal cycles. */
    protected int $cycles_undone = 1;

    /** @var string Formatted restored payment date. */
    protected string $next_payment_date = '';

    /**
     * Constructor.
     */
    public function __construct()
    {
        $this->id             = 'arraysubs_skip_undone';
        $this->customer_email = true;
        $this->title          = __('[ArraySubs] Renewal Skip Removed', 'arraysubs');
        $this->description    = __('Sent to customers when a scheduled subscription renewal skip is removed.', 'arraysubs');

        $this->heading = $this->get_default_heading();
        $this->subject = $this->get_default_subject();

        $this->template_html  = 'customer-skip-undone.php';
        $this->template_plain = 'plain/customer-skip-undone.php';

        $this->next_payment_date = \arraysubs_format_timestamp_local(
            strtotime('+1 month', \current_time('timestamp', true)),
            \get_option('date_format')
        );
        $this->placeholders['{cycles_undone}'] = (string) $this->cycles_undone;
        $this->placeholders['{next_payment_date}'] = $this->next_payment_date;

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

        $cycles = is_numeric($args['cycles_undone'] ?? null) ? (int) $args['cycles_undone'] : 1;
        $this->cycles_undone = max(1, $cycles);

        $next_payment_date = $args['next_payment_date'] ?? '';
        $this->next_payment_date = is_scalar($next_payment_date)
            ? \sanitize_text_field((string) $next_payment_date)
            : '';
        if ('' === $this->next_payment_date) {
            $this->next_payment_date = \arraysubs_format_date_local(
                (string) \get_post_meta($this->subscription_id, '_next_payment_date', true)
            );
        }

        $this->placeholders['{cycles_undone}'] = (string) $this->cycles_undone;
        $this->placeholders['{next_payment_date}'] = $this->next_payment_date;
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
        $args['arraysubs_cycles_undone'] = $this->cycles_undone;
        $args['arraysubs_next_payment_date'] = $this->next_payment_date;

        return $args;
    }

    /**
     * Get default additional content.
     *
     * @return string
     */
    public function get_default_additional_content(): string
    {
        // Neutral: the template shows the restored date, which for a trial that
        // changes plan is when the trial ends, not a payment.
        return __('Your subscription is back on its regular schedule, as shown above.', 'arraysubs');
    }

    /** Translate the default subject after the email locale is selected. */
    public function get_default_subject(): string
    {
        return __('[{site_title}] Renewal schedule restored for {product_name}', 'arraysubs');
    }

    /** Translate the default heading after the email locale is selected. */
    public function get_default_heading(): string
    {
        return __('Your regular renewal schedule is restored', 'arraysubs');
    }
}
