<?php

/**
 * Contact guidance when customer cancellation is disabled.
 * Override: your-theme/arraysubs/customer-portal/cancellation-contact-notice.php
 *
 * @package ArraySubs
 */

defined('ABSPATH') || exit;

if ((bool) arraysubs_get_setting('customer_actions.allow_cancellation', true)) {
    return;
}

$arraysubs_contact_email = sanitize_email((string) get_option('admin_email', ''));
?>
<p class="arraysubs-cancellation-contact-notice">
    <?php
    if (is_email($arraysubs_contact_email)) {
        echo wp_kses_post(sprintf(
            /* translators: %s: linked site administrator email address. */
            __('Need to modify or cancel this subscription? Please contact the site administrator at %s.', 'arraysubs'),
            '<a href="' . esc_url('mailto:' . $arraysubs_contact_email) . '">' . esc_html($arraysubs_contact_email) . '</a>'
        ));
    } else {
        esc_html_e('Need to modify or cancel this subscription? Please contact the site administrator.', 'arraysubs');
    }
    ?>
</p>
