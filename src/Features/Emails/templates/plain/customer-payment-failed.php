<?php

/**
 * Customer payment failed email (plain text)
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

printf(
    /* translators: %s: subscription ID */
    esc_html__('Unfortunately, the renewal payment for your subscription #%s could not be completed.', 'arraysubs'),
    esc_html($arraysubs_subscription_number)
);
echo "\n\n";

if (!empty($arraysubs_failure_reason_text)) {
    echo esc_html($arraysubs_failure_reason_text);
    echo "\n\n";
}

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

if ($arraysubs_order) {
    printf(
        /* translators: %s: amount due */
        esc_html__('Amount Due: %s', 'arraysubs'),
        esc_html(wp_strip_all_tags($arraysubs_order->get_formatted_order_total()))
    );
    echo "\n";
}

printf(
    /* translators: %s: subscription status */
    esc_html__('Status: %s', 'arraysubs'),
    esc_html($arraysubs_subscription_status)
);
echo "\n\n";

esc_html_e('Please review the order and complete payment to avoid service interruption.', 'arraysubs');
echo "\n\n";

if (!empty($arraysubs_retry_url)) {
    printf(
        /* translators: %s: payment URL */
        esc_html__('Pay Now: %s', 'arraysubs'),
        esc_url($arraysubs_retry_url)
    );
    echo "\n\n";
}

printf(
    /* translators: %s: URL to manage subscriptions in customer account */
    esc_html__('Manage your subscription: %s', 'arraysubs'),
    esc_url(wc_get_account_endpoint_url('subscriptions'))
);
echo "\n\n";

if ($arraysubs_additional_content) {
    echo "----------\n\n";
    echo esc_html(wp_strip_all_tags(wptexturize($arraysubs_additional_content)));
    echo "\n\n";
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook
echo wp_kses_post(apply_filters('woocommerce_email_footer_text', get_option('woocommerce_email_footer_text')));
