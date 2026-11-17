<?php

/**
 * Admin Subscription Cancelled Email
 *
 * Sent to admin when a subscription is cancelled.
 *
 * @package ArraySubs\Features\Emails\Emails
 * @since 1.0.0
 */

namespace ArraySubs\Features\Emails\Emails;

defined('ABSPATH') || exit;

use ArraySubs\Features\Emails\Abstracts\BaseSubscriptionEmail;

/**
 * Admin Subscription Cancelled Email class
 */
class AdminSubscriptionCancelledEmail extends BaseSubscriptionEmail
{
    /**
     * Constructor
     */
    public function __construct()
    {
        $this->id             = 'arraysubs_admin_subscription_cancelled';
        $this->customer_email = false;
        $this->title          = __('[ArraySubs] Subscription Cancelled (Admin)', 'arraysubs');
        $this->description    = __('Subscription cancelled emails are sent to the admin when a subscription is cancelled.', 'arraysubs');

        $this->heading = $this->get_default_heading();
        $this->subject = $this->get_default_subject();

        $this->template_html  = 'admin-subscription-cancelled.php';
        $this->template_plain = 'plain/admin-subscription-cancelled.php';

        // Add cancellation placeholders with sample value for preview
        $this->placeholders['{cancellation_reason}'] = __('Customer requested cancellation', 'arraysubs');
        $this->placeholders['{cancellation_actor}'] = __('Customer (John Doe)', 'arraysubs');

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
     * Populate placeholders
     *
     * @param array $args Additional arguments
     */
    protected function populate_placeholders(array $args = []): void
    {
        parent::populate_placeholders($args);

        $this->placeholders['{cancellation_reason}'] = $this->get_reason_label() ?: __('Not specified', 'arraysubs');
        $actor = function_exists('arraysubs_get_cancellation_actor_details')
            ? arraysubs_get_cancellation_actor_details($this->subscription_id)
            : ['display' => __('System', 'arraysubs')];
        $this->placeholders['{cancellation_actor}'] = $actor['display'];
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
        $args['arraysubs_cancellation_reason'] = $this->get_reason_label();
        $args['arraysubs_cancellation_actor'] = $this->placeholders['{cancellation_actor}'] ?? __('System', 'arraysubs');
        return $args;
    }

    /**
     * Readable label of the stored cancellation reason: a configured reason
     * key becomes its label, free text from the Developer API or a refund
     * stays as stored.
     *
     * @return string Empty when no reason was stored.
     */
    private function get_reason_label(): string
    {
        $reason_key = (string) get_post_meta($this->subscription_id, '_cancellation_reason', true);

        return '' !== $reason_key && function_exists('arraysubs_get_cancellation_reason_label')
            ? arraysubs_get_cancellation_reason_label($reason_key)
            : $reason_key;
    }

    /**
     * Initialize form fields
     */
    public function init_form_fields(): void
    {
        parent::init_form_fields();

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
        return __('[{site_title}] Subscription #{subscription_id} cancelled by {cancellation_actor}', 'arraysubs');
    }

    /** Translate the default heading after the email locale is selected. */
    public function get_default_heading(): string
    {
        return __('Subscription cancelled', 'arraysubs');
    }
}
