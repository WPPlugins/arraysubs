<?php

/**
 * Customer subscription paused email (plain text).
 *
 * This template can be overridden by copying it to yourtheme/woocommerce/plain/customer-subscription-paused.php.
 *
 * @package ArraySubs\Features\Emails\templates\plain
 * @version 1.8.12
 */

defined('ABSPATH') || exit;

echo "=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n";
echo esc_html(wp_strip_all_tags($arraysubs_email_heading));
echo "\n=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n\n";

printf(
    /* translators: %s: customer first name. */
    esc_html__('Hi %s,', 'arraysubs'),
    esc_html($arraysubs_customer['first_name'] ?: __('there', 'arraysubs'))
);
echo "\n\n";

printf(
    /* translators: %s: product name. */
    esc_html__('Your %s subscription is now paused. Renewal billing is suspended during the pause.', 'arraysubs'),
    esc_html($arraysubs_product_name)
);
echo "\n\n----------\n";

printf(
    /* translators: %s: subscription ID. */
    esc_html__('Subscription #%s', 'arraysubs'),
    esc_html($arraysubs_subscription_number)
);
echo "\n----------\n\n";

/* translators: %s: product name. */
printf(esc_html__('Product: %s', 'arraysubs'), esc_html($arraysubs_product_name));
echo "\n";
esc_html_e('Status: Paused', 'arraysubs');
echo "\n";

if ('' !== $arraysubs_pause_date) {
    /* translators: %s: pause start date. */
    printf(esc_html__('Paused On: %s', 'arraysubs'), esc_html($arraysubs_pause_date));
    echo "\n";
}
if ('' !== $arraysubs_pause_duration) {
    /* translators: %s: pause duration. */
    printf(esc_html__('Pause Duration: %s', 'arraysubs'), esc_html($arraysubs_pause_duration));
    echo "\n";
}
if ('' !== $arraysubs_resume_date) {
    /* translators: %s: scheduled resume date. */
    printf(esc_html__('Scheduled Resume: %s', 'arraysubs'), esc_html($arraysubs_resume_date));
    echo "\n";
}
if ('' !== $arraysubs_pause_reason) {
    /* translators: %s: pause reason. */
    printf(esc_html__('Reason: %s', 'arraysubs'), esc_html($arraysubs_pause_reason));
    echo "\n";
}

echo "\n";
esc_html_e('You can review the pause or resume your subscription sooner from your account.', 'arraysubs');
echo "\n\n";

if ('' !== $arraysubs_my_account_url) {
    /* translators: %s: customer account URL. */
    printf(esc_html__('Manage subscription: %s', 'arraysubs'), esc_url($arraysubs_my_account_url));
    echo "\n\n";
}

if ($arraysubs_additional_content) {
    echo "----------\n\n";
    echo esc_html(wp_strip_all_tags(wptexturize($arraysubs_additional_content)));
    echo "\n\n";
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook.
echo wp_kses_post($arraysubs_email->format_string(apply_filters('woocommerce_email_footer_text', get_option('woocommerce_email_footer_text'))));
