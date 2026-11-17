<?php

/**
 * Admin subscription cancelled email (plain text)
 *
 * @package ArraySubs\Features\Emails\templates\plain
 * @version 1.0.0
 */

defined('ABSPATH') || exit;

echo "=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n";
echo esc_html(wp_strip_all_tags($arraysubs_email_heading));
echo "\n=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n\n";

printf(
    /* translators: 1: subscription ID, 2: customer name, 3: cancellation actor. */
    esc_html__('Subscription #%1$s for %2$s has been cancelled by %3$s.', 'arraysubs'),
    esc_html($arraysubs_subscription_number),
    esc_html($arraysubs_customer['full_name'] ?: $arraysubs_customer['email']),
    esc_html($arraysubs_cancellation_actor)
);
echo "\n\n";

echo "----------\n";
printf(
    /* translators: %s: Subscription ID */
    esc_html__('Subscription #%s', 'arraysubs'),
    esc_html($arraysubs_subscription_number)
);
echo "\n----------\n\n";

/* translators: %1$s: customer name, %2$s: customer email */
printf(esc_html__('Customer: %1$s (%2$s)', 'arraysubs'), esc_html($arraysubs_customer['full_name']), esc_html($arraysubs_customer['email']));
echo "\n";

/* translators: %s: product name */
printf(esc_html__('Product: %s', 'arraysubs'), esc_html($arraysubs_product_name));
echo "\n";

/* translators: %s: subscription status */
printf(esc_html__('Status: %s', 'arraysubs'), esc_html__('Cancelled', 'arraysubs'));
echo "\n";

if (!empty($arraysubs_cancellation_reason)) {
    printf(
        /* translators: %s: cancellation reason */
        esc_html__('Cancellation Reason: %s', 'arraysubs'),
        esc_html($arraysubs_cancellation_reason)
    );
    echo "\n";
}
echo "\n";

printf(
    /* translators: %s: link to subscription in admin */
    esc_html__('View Subscription: %s', 'arraysubs'),
    esc_url($arraysubs_admin_subscription_url)
);
echo "\n\n";

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook
echo wp_kses_post(apply_filters('woocommerce_email_footer_text', get_option('woocommerce_email_footer_text')));
