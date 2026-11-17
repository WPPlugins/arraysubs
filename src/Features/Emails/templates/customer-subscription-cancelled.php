<?php

/**
 * Customer subscription cancelled email
 *
 * This template can be overridden by copying it to yourtheme/woocommerce/emails/customer-subscription-cancelled.php.
 *
 * @package ArraySubs\Features\Emails\templates
 * @version 1.0.0
 */

defined('ABSPATH') || exit;

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook
do_action('woocommerce_email_header', $arraysubs_email_heading, $arraysubs_email);
?>

<p>
<?php
    printf(
        /* translators: %s: Customer first name */
        esc_html__('Hi %s,', 'arraysubs'),
        esc_html($arraysubs_customer['first_name'] ?: __('there', 'arraysubs'))
    );
    ?>
    </p>

<p>
<?php
    printf(
        /* translators: %s: subscription ID */
        esc_html__('Your subscription #%s has been cancelled.', 'arraysubs'),
        esc_html($arraysubs_subscription_number)
    );
    ?>
    </p>

<h2>
<?php
    printf(
        /* translators: %s: Subscription ID */
        esc_html__('Subscription #%s', 'arraysubs'),
        esc_html($arraysubs_subscription_number)
    );
    ?>
    </h2>

<table class="td" cellspacing="0" cellpadding="6" style="width: 100%; margin-bottom: 40px;" border="1">
    <tbody>
        <tr>
            <th class="td" scope="row" style="text-align: left;"><?php esc_html_e('Product', 'arraysubs'); ?></th>
            <td class="td" style="text-align: left;">
                <?php
                echo esc_html($arraysubs_product_name);
                ?>
            </td>
        </tr>
        <tr>
            <th class="td" scope="row" style="text-align: left;"><?php esc_html_e('Status', 'arraysubs'); ?></th>
            <td class="td" style="text-align: left; color: #e74c3c; font-weight: bold;">
                <?php esc_html_e('Cancelled', 'arraysubs'); ?>
            </td>
        </tr>
        <?php if (!empty($arraysubs_cancellation_reason)) : ?>
            <tr>
                <th class="td" scope="row" style="text-align: left;"><?php esc_html_e('Reason', 'arraysubs'); ?></th>
                <td class="td" style="text-align: left;">
                    <?php echo esc_html($arraysubs_cancellation_reason); ?>
                </td>
            </tr>
        <?php endif; ?>
    </tbody>
</table>

<p><?php esc_html_e('Your access to the subscription benefits has ended. If you change your mind, you can always subscribe again.', 'arraysubs'); ?></p>

<p>
    <a class="link" href="<?php echo esc_url(wc_get_page_permalink('shop')); ?>">
        <?php esc_html_e('Browse our products', 'arraysubs'); ?>
    </a>
</p>

<?php
if ($arraysubs_additional_content) {
    echo wp_kses_post(wpautop(wptexturize($arraysubs_additional_content)));
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook
do_action('woocommerce_email_footer', $arraysubs_email);
