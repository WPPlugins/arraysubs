<?php

/**
 * Customer subscription resumed email (plain text).
 *
 * This template can be overridden by copying it to yourtheme/woocommerce/plain/customer-subscription-resumed.php.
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
    /* translators: 1: product name, 2: whether the resume was automatic. */
    !empty($arraysubs_downgrade_product_name)
        ? esc_html__('Your %1$s trial has %2$s resumed.', 'arraysubs')
        : esc_html__('Your %1$s subscription has %2$s resumed and renewal billing is active again.', 'arraysubs'),
    esc_html($arraysubs_product_name),
    $arraysubs_automatic_resume
        ? esc_html__('automatically', 'arraysubs')
        : esc_html__('successfully', 'arraysubs')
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
/* translators: %s: subscription status. */
printf(esc_html__('Status: %s', 'arraysubs'), esc_html($arraysubs_subscription_status));
echo "\n";

if ('' !== $arraysubs_paused_duration) {
    /* translators: %s: elapsed pause duration. */
    printf(esc_html__('Time Paused: %s', 'arraysubs'), esc_html($arraysubs_paused_duration));
    echo "\n";
}
if ('' !== $arraysubs_next_payment_date) {
    if (!empty($arraysubs_downgrade_product_name)) {
        /* translators: %s: trial end date */
        printf(esc_html__('Trial Ends: %s', 'arraysubs'), esc_html($arraysubs_next_payment_date));
    } else {
        /* translators: %s: next payment date. */
        printf(esc_html__('Next Payment: %s', 'arraysubs'), esc_html($arraysubs_next_payment_date));
    }
    echo "\n";
}
if (!empty($arraysubs_downgrade_product_name)) {
    /* translators: %s: plan the subscription changes to */
    printf(esc_html__('After Trial: %s', 'arraysubs'), esc_html($arraysubs_downgrade_product_name));
    echo "\n";
}

echo "\n";
esc_html_e('No further action is needed. You can review the current renewal schedule from your account.', 'arraysubs');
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
