<?php

/**
 * Customer payment successful email (plain text)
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
    esc_html__('We have received your payment for subscription #%s. Your subscription has been renewed.', 'arraysubs'),
    esc_html($arraysubs_subscription_number)
);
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

if ($arraysubs_order) {
    printf(
        /* translators: %s: amount paid */
        esc_html__('Amount Paid: %s', 'arraysubs'),
        esc_html(wp_strip_all_tags($arraysubs_order->get_formatted_order_total()))
    );
    echo "\n";

    printf(
        /* translators: %s: payment method name */
        esc_html__('Payment Method: %s', 'arraysubs'),
        esc_html($arraysubs_order->get_payment_method_title())
    );
    echo "\n";
}

$arraysubs_next_payment = $arraysubs_next_payment_date;
printf(
    /* translators: %s: next payment date */
    esc_html__('Next Payment Date: %s', 'arraysubs'),
    esc_html($arraysubs_next_payment)
);
echo "\n\n";

printf(
    /* translators: %s: subscription management URL */
    esc_html__('View your subscription: %s', 'arraysubs'),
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
