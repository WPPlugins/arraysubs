<?php

/**
 * Trial Converted Email
 *
 * Sent to customers when their trial subscription converts to a paid subscription.
 *
 * @package ArraySubs\Features\Emails\Emails
 * @since 1.0.0
 */

namespace ArraySubs\Features\Emails\Emails;

defined('ABSPATH') || exit;

use ArraySubs\Features\Emails\Abstracts\BaseSubscriptionEmail;

/**
 * Trial Converted Email class
 */
class TrialConvertedEmail extends BaseSubscriptionEmail
{
    /**
     * Constructor
     */
    public function __construct()
    {
        $this->id             = 'arraysubs_trial_converted';
        $this->customer_email = true;
        $this->title          = __('[ArraySubs] Trial Converted', 'arraysubs');
        $this->description    = __('Trial converted emails are sent to customers when their free trial converts to a paid subscription.', 'arraysubs');

        $this->heading = $this->get_default_heading();
        $this->subject = $this->get_default_subject();

        $this->template_html  = 'customer-trial-converted.php';
        $this->template_plain = 'plain/customer-trial-converted.php';

        // Add trial placeholders with sample values for preview
        $this->placeholders['{next_payment_date}'] = \arraysubs_format_timestamp_local(
            strtotime('+1 month', \current_time('timestamp', true)),
            \get_option('date_format')
        );
        $this->placeholders['{subscription_price}'] = wc_price(19.99);

        parent::__construct();
    }

    /**
     * Populate placeholders
     *
     * @param array $args Additional arguments
     */
    protected function populate_placeholders(array $args = []): void
    {
        parent::populate_placeholders($args);

        $next_payment = get_post_meta($this->subscription_id, '_next_payment_date', true);
        $price = $this->getCurrentPrice();

        $this->placeholders['{next_payment_date}'] = !empty($next_payment)
            ? \arraysubs_format_date_local($next_payment)
            : __('N/A', 'arraysubs');

        $this->placeholders['{subscription_price}'] = !empty($price)
            ? arraysubs_format_subscription_email_amount($price, $this->subscription_id)
            : arraysubs_format_subscription_email_amount(0, $this->subscription_id);
    }

    /**
     * Get template arguments
     *
     * @param bool $plain_text Whether this is plain text email
     * @return array
     */
    protected function get_template_args(bool $plain_text = false): array
    {
        $args = parent::get_template_args($plain_text);
        $args['arraysubs_subscription_price'] = $this->subscription_id ? $this->getCurrentPrice() : '29.99';
        $args['arraysubs_subscription_price_formatted'] = arraysubs_format_subscription_email_amount(
            $args['arraysubs_subscription_price'], $this->subscription_id
        );
        return $args;
    }

    /**
     * The price the subscription renews at now.
     *
     * `_recurring_amount` follows plan switches, including one applied by the
     * trial-end renewal; `_subscription_price` is the signup-time price.
     *
     * @return string
     */
    private function getCurrentPrice(): string
    {
        $amount = (string) get_post_meta($this->subscription_id, '_recurring_amount', true);

        return '' !== $amount ? $amount : (string) get_post_meta($this->subscription_id, '_subscription_price', true);
    }

    /**
     * Get default additional content
     *
     * An administrator can end a trial without a charge, so the default does
     * not claim one; a paid conversion also sends the payment receipt.
     *
     * @return string
     */
    public function get_default_additional_content(): string
    {
        return __('Thank you for continuing with your subscription! Your subscription is now active.', 'arraysubs');
    }

    /** Translate the default subject after the email locale is selected. */
    public function get_default_subject(): string
    {
        return __('[{site_title}] Your trial for {product_name} has converted to a paid subscription', 'arraysubs');
    }

    /** Translate the default heading after the email locale is selected. */
    public function get_default_heading(): string
    {
        return __('Your trial has been converted to a paid subscription', 'arraysubs');
    }
}
