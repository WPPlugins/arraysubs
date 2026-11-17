<?php

/**
 * Admin New Subscription Email
 *
 * Sent to admin when a new subscription is created.
 *
 * @package ArraySubs\Features\Emails\Emails
 * @since 1.0.0
 */

namespace ArraySubs\Features\Emails\Emails;

defined('ABSPATH') || exit;

use ArraySubs\Features\Emails\Abstracts\BaseSubscriptionEmail;

/**
 * Admin New Subscription Email class
 */
class AdminNewSubscriptionEmail extends BaseSubscriptionEmail
{
    /**
     * Constructor
     */
    public function __construct()
    {
        $this->id             = 'arraysubs_admin_new_subscription';
        $this->customer_email = false;
        $this->title          = __('[ArraySubs] New Subscription (Admin)', 'arraysubs');
        $this->description    = __('New subscription emails are sent to the admin when a customer subscribes.', 'arraysubs');

        $this->heading = $this->get_default_heading();
        $this->subject = $this->get_default_subject();

        $this->template_html  = 'admin-new-subscription.php';
        $this->template_plain = 'plain/admin-new-subscription.php';

        // Set recipient to admin
        $this->recipient = $this->get_admin_email_recipient();

        parent::__construct();
    }

    /**
     * Trigger the email
     *
     * @param int   $subscription_id Subscription ID
     * @param array $args            Additional arguments
     */
    public function trigger(int $subscription_id, array $args = []): void
    {
        $this->setEmailDeliveryContext(['subscription_id' => $subscription_id, 'order_id' => absint($args['order_id'] ?? 0)]);
        $this->subscription_id = $subscription_id;
        $this->subscription = arraysubs_get_subscription($subscription_id);

        if (!$this->subscription instanceof \WP_Post) {
            return;
        }

        $this->setup_locale();
        // Admin emails go to admin, not customer
        $this->recipient = $this->get_admin_email_recipient();
        $this->populate_placeholders($args);

        if ($this->is_enabled() && $this->get_recipient()) {
            $this->send(
                $this->get_recipient(),
                $this->get_subject(),
                $this->get_content(),
                $this->get_headers(),
                $this->get_attachments()
            );
        }

        $this->restore_locale();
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
        $args['arraysubs_sent_to_admin'] = true;
        $args['arraysubs_trial_end_date'] = $this->getTrialEndDateDisplay();
        return $args;
    }

    /**
     * Trial end date for a subscription that signed up on a trial.
     *
     * @return string Formatted date, or an empty string outside a trial.
     */
    private function getTrialEndDateDisplay(): string
    {
        if (!$this->subscription instanceof \WP_Post || 'arraysubs-trial' !== $this->subscription->post_status) {
            return '';
        }

        // The trial ends when its next payment leg runs; a skip moves only
        // _next_payment_date.
        $trial_end_date = (string) get_post_meta($this->subscription_id, '_next_payment_date', true);
        if ('' === $trial_end_date || false === strtotime($trial_end_date)) {
            $trial_end_date = (string) get_post_meta($this->subscription_id, '_trial_end_date', true);
        }

        return '' !== $trial_end_date && false !== strtotime($trial_end_date)
            ? \arraysubs_format_date_local($trial_end_date)
            : '';
    }

    /**
     * Initialize form fields
     */
    public function init_form_fields(): void
    {
        parent::init_form_fields();

        // Add recipient field for admin
        $this->form_fields = array_merge(
            [
                'recipient' => [
                    'title'       => __('Recipient(s)', 'arraysubs'),
                    'type'        => 'text',
                    'description' => sprintf(
                        /* translators: %s: default admin email */
                        __('Enter recipients (comma separated) for this email. Defaults to %s.', 'arraysubs'),
                        '<code>' . esc_attr($this->get_default_admin_email()) . '</code>'
                    ),
                    'placeholder' => '',
                    'default'     => '',
                    'desc_tip'    => true,
                ],
            ],
            $this->form_fields
        );
    }

    /**
     * Get default additional content
     *
     * @return string
     */
    public function get_default_additional_content(): string
    {
        return '';
    }

    /** Translate the default subject after the email locale is selected. */
    public function get_default_subject(): string
    {
        return __('[{site_title}] New subscription #{subscription_id} from {customer_name}', 'arraysubs');
    }

    /** Translate the default heading after the email locale is selected. */
    public function get_default_heading(): string
    {
        return __('New subscription received', 'arraysubs');
    }
}
