<?php

/**
 * Customer renewal skip removed email (plain text).
 *
 * This template can be overridden by copying it to yourtheme/woocommerce/plain/customer-skip-undone.php.
 *
 * @package ArraySubs\Features\Emails\templates\plain
 * @version 1.8.12
 */

defined('ABSPATH') || exit;

$arraysubs_cycles_undone = max(1, absint($arraysubs_cycles_undone));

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
    /* translators: 1: number of renewal cycles, 2: product name. */
    esc_html(
        _n(
            'The skip for %1$d renewal cycle of your %2$s subscription has been removed.',
            'The skip for %1$d renewal cycles of your %2$s subscription has been removed.',
            $arraysubs_cycles_undone,
            'arraysubs'
        )
    ),
    $arraysubs_cycles_undone,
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

/* translators: %d: number of renewal cycles. */
printf(esc_html__('Renewal Cycles Restored: %d', 'arraysubs'), $arraysubs_cycles_undone);
echo "\n";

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
if (!empty($arraysubs_downgrade_product_name)) {
    printf(
        /* translators: %s: plan the subscription changes to */
        esc_html__('When your trial ends, your subscription changes to %s. You will not be charged for the plan you are trying.', 'arraysubs'),
        esc_html($arraysubs_downgrade_product_name)
    );
} else {
    esc_html_e('Renewal billing will continue on the restored schedule.', 'arraysubs');
}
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
