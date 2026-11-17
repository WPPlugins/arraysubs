<?php

/**
 * Customer subscription skipped email (plain text).
 *
 * This template can be overridden by copying it to yourtheme/woocommerce/plain/customer-subscription-skipped.php.
 *
 * @package ArraySubs\Features\Emails\templates\plain
 * @version 1.8.12
 */

defined('ABSPATH') || exit;

$arraysubs_skipped_cycles = max(1, absint($arraysubs_skipped_cycles));

echo "=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n";
echo esc_html(wp_strip_all_tags($arraysubs_email_heading));
echo "\n=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n\n";

printf(
    /* translators: %s: customer first name. */
    esc_html__('Hi %s,', 'arraysubs'),
    esc_html($arraysubs_customer['first_name'] ?: __('there', 'arraysubs'))
);
echo "\n\n";

if (!empty($arraysubs_downgrade_product_name) && '' !== $arraysubs_next_payment_date) {
    // A trial that changes plan at its end has no renewal on that date.
    printf(
        /* translators: 1: new trial end date, 2: plan the subscription changes to when the trial ends. */
        esc_html__('Your trial now ends on %1$s, when it changes to %2$s.', 'arraysubs'),
        esc_html($arraysubs_next_payment_date),
        esc_html($arraysubs_downgrade_product_name)
    );
} else {
    printf(
        /* translators: 1: number of renewal cycles, 2: product name. */
        esc_html(
            _n(
                'We skipped %1$d upcoming renewal cycle for your %2$s subscription.',
                'We skipped %1$d upcoming renewal cycles for your %2$s subscription.',
                $arraysubs_skipped_cycles,
                'arraysubs'
            )
        ),
        $arraysubs_skipped_cycles,
        esc_html($arraysubs_product_name)
    );
}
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
printf(esc_html__('Renewal Cycles Skipped: %d', 'arraysubs'), $arraysubs_skipped_cycles);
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

if ('' !== $arraysubs_skip_reason) {
    /* translators: %s: skip reason. */
    printf(esc_html__('Reason: %s', 'arraysubs'), esc_html($arraysubs_skip_reason));
    echo "\n";
}

echo "\n";
esc_html_e('You can review the updated renewal schedule from your account.', 'arraysubs');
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
