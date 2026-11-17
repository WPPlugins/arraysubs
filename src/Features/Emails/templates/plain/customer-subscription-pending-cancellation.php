<?php

/**
 * Customer subscription pending cancellation email (plain text)
 *
 * @package ArraySubs\Features\Emails\templates\plain
 * @version 1.0.0
 */

defined('ABSPATH') || exit;

echo "=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n";
echo esc_html(wp_strip_all_tags($arraysubs_email_heading));
echo "\n=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n\n";

printf(
    /* translators: %s: Customer first name */
    esc_html__('Hi %s,', 'arraysubs'),
    esc_html($arraysubs_customer['first_name'] ?: __('there', 'arraysubs'))
);
echo "\n\n";

if (!empty($arraysubs_scheduled_cancel_date)) {
    printf(
        /* translators: 1: subscription ID, 2: scheduled cancellation date */
        esc_html__('Your subscription #%1$s is scheduled to cancel on %2$s. You will continue to have access until that date, after which no further payments will be charged.', 'arraysubs'),
        esc_html($arraysubs_subscription_number),
        esc_html($arraysubs_scheduled_cancel_date)
    );
} else {
    printf(
        /* translators: %s: subscription ID */
        esc_html__('Your subscription #%s is scheduled to cancel at the end of the current billing period. You will continue to have access until then, after which no further payments will be charged.', 'arraysubs'),
        esc_html($arraysubs_subscription_number)
    );
}
echo "\n\n";

echo "----------\n";
printf(
    /* translators: %s: Subscription ID */
    esc_html__('Subscription #%s', 'arraysubs'),
    esc_html($arraysubs_subscription_number)
);
echo "\n----------\n\n";


/* translators: %s: product name */
printf(esc_html__('Product: %s', 'arraysubs'), esc_html($arraysubs_product_name));
echo "\n";

/* translators: %s: subscription status */
printf(esc_html__('Status: %s', 'arraysubs'), esc_html__('Scheduled to cancel', 'arraysubs'));
echo "\n";

if (!empty($arraysubs_scheduled_cancel_date)) {
    /* translators: %s: scheduled cancellation date */
    printf(esc_html__('Cancellation Date: %s', 'arraysubs'), esc_html($arraysubs_scheduled_cancel_date));
    echo "\n";
}

if (!empty($arraysubs_cancellation_reason)) {
    /* translators: %s: reason */
    printf(esc_html__('Reason: %s', 'arraysubs'), esc_html($arraysubs_cancellation_reason));
    echo "\n";
}
echo "\n";

if (!empty($arraysubs_view_subscription_url)) {
    esc_html_e('Changed your mind? You can undo the scheduled cancellation from your account at any time before the cancellation date.', 'arraysubs');
    echo "\n\n";

    printf(
        /* translators: %s: manage subscription URL */
        esc_html__('Manage subscription: %s', 'arraysubs'),
        esc_url($arraysubs_view_subscription_url)
    );
    echo "\n\n";
}

if ($arraysubs_additional_content) {
    echo "----------\n\n";
    echo esc_html(wp_strip_all_tags(wptexturize($arraysubs_additional_content)));
    echo "\n\n";
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook
echo wp_kses_post(apply_filters('woocommerce_email_footer_text', get_option('woocommerce_email_footer_text')));
