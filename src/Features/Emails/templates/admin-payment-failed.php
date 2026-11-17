<?php

/**
 * Admin payment failed email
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
        /* translators: %1$s: customer name, %2$s: subscription ID */
        esc_html__('The automatic renewal payment for subscription #%2$s from %1$s has failed.', 'arraysubs'),
        esc_html($arraysubs_customer['full_name'] ?: $arraysubs_customer['email']),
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
            <th class="td" scope="row" style="text-align: left;"><?php esc_html_e('Customer', 'arraysubs'); ?></th>
            <td class="td" style="text-align: left;">
                <?php echo esc_html($arraysubs_customer['full_name']); ?>
                (<?php echo esc_html($arraysubs_customer['email']); ?>)
            </td>
        </tr>
        <tr>
            <th class="td" scope="row" style="text-align: left;"><?php esc_html_e('Product', 'arraysubs'); ?></th>
            <td class="td" style="text-align: left;">
                <?php
                echo esc_html($arraysubs_product_name);
                ?>
            </td>
        </tr>
        <?php if ($arraysubs_order) : ?>
            <tr>
                <th class="td" scope="row" style="text-align: left;"><?php esc_html_e('Order', 'arraysubs'); ?></th>
                <td class="td" style="text-align: left;">
                    <a href="<?php echo esc_url($arraysubs_admin_order_url); ?>">
                        #<?php echo esc_html($arraysubs_order->get_order_number()); ?>
                    </a>
                </td>
            </tr>
            <tr>
                <th class="td" scope="row" style="text-align: left;"><?php esc_html_e('Amount', 'arraysubs'); ?></th>
                <td class="td" style="text-align: left;">
                    <?php echo wp_kses_post($arraysubs_order->get_formatted_order_total()); ?>
                </td>
            </tr>
        <?php endif; ?>
        <tr>
            <th class="td" scope="row" style="text-align: left;"><?php esc_html_e('Status', 'arraysubs'); ?></th>
            <td class="td" style="text-align: left; color: #e74c3c; font-weight: bold;">
                <?php echo esc_html($arraysubs_subscription_status); ?>
            </td>
        </tr>
    </tbody>
</table>

<p><?php esc_html_e('Please review the subscription and take appropriate action.', 'arraysubs'); ?></p>

<p>
    <a class="link" href="<?php echo esc_url($arraysubs_admin_subscription_url); ?>">
        <?php esc_html_e('View Subscription', 'arraysubs'); ?>
    </a>
</p>

<?php
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook
do_action('woocommerce_email_footer', $arraysubs_email);
