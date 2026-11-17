<?php

/**
 * New Subscription Email
 *
 * Sent to customers when their subscription is activated.
 *
 * @package ArraySubs\Features\Emails\Emails
 * @since 1.0.0
 */

namespace ArraySubs\Features\Emails\Emails;

defined('ABSPATH') || exit;

use ArraySubs\Features\Emails\Abstracts\BaseSubscriptionEmail;

/**
 * New Subscription Email class
 */
class NewSubscriptionEmail extends BaseSubscriptionEmail
{
    /**
     * Constructor
     */
    public function __construct()
    {
        $this->id             = 'arraysubs_new_subscription';
        $this->customer_email = true;
        $this->title          = __('[ArraySubs] New Subscription', 'arraysubs');
        $this->description    = __('New subscription emails are sent to customers when their subscription is activated.', 'arraysubs');

        $this->heading = $this->get_default_heading();
        $this->subject = $this->get_default_subject();

        $this->template_html  = 'customer-new-subscription.php';
        $this->template_plain = 'plain/customer-new-subscription.php';

        parent::__construct();
    }

    /**
     * Get default additional content
     *
     * @return string
     */
    public function get_default_additional_content(): string
    {
        return __('Thank you for subscribing! If you have any questions, please contact us.', 'arraysubs');
    }

    /** Translate the default subject after the email locale is selected. */
    public function get_default_subject(): string
    {
        return __('[{site_title}] Your subscription #{subscription_id} is active', 'arraysubs');
    }

    /** Translate the default heading after the email locale is selected. */
    public function get_default_heading(): string
    {
        return __('Your subscription is now active!', 'arraysubs');
    }
}
