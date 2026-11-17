<?php

/**
 * Customer subscription expired email (plain text)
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
    esc_html__('Your subscription #%s has expired.', 'arraysubs'),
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

/* translators: %s: subscription status */
printf(esc_html__('Status: %s', 'arraysubs'), esc_html__('Expired', 'arraysubs'));
echo "\n";

if (!empty($arraysubs_expiration_date)) {
    printf(
        /* translators: %s: expiration date */
        esc_html__('Expired On: %s', 'arraysubs'),
        esc_html(arraysubs_format_date_local($arraysubs_expiration_date))
    );
    echo "\n";
}
echo "\n";

esc_html_e('Your subscription term has ended. We hope you enjoyed our service!', 'arraysubs');
echo "\n\n";

esc_html_e('If you would like to continue enjoying our services, visit our store to subscribe again.', 'arraysubs');
echo "\n\n";

printf(
    /* translators: %s: shop URL */
    esc_html__('Subscribe Again: %s', 'arraysubs'),
    esc_url(wc_get_page_permalink('shop'))
);
echo "\n\n";

if ($arraysubs_additional_content) {
    echo "----------\n\n";
    echo esc_html(wp_strip_all_tags(wptexturize($arraysubs_additional_content)));
    echo "\n\n";
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook
echo wp_kses_post(apply_filters('woocommerce_email_footer_text', get_option('woocommerce_email_footer_text')));
