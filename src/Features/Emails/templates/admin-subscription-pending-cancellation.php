<?php

/**
 * Admin subscription pending cancellation email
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
    if (!empty($arraysubs_scheduled_cancel_date)) {
        printf(
            /* translators: 1: customer name, 2: subscription ID, 3: scheduled cancellation date */
            esc_html__('Subscription #%2$s from %1$s is scheduled to cancel on %3$s.', 'arraysubs'),
            esc_html($arraysubs_customer['full_name'] ?: $arraysubs_customer['email']),
            esc_html($arraysubs_subscription_number),
            '<strong>' . esc_html($arraysubs_scheduled_cancel_date) . '</strong>'
        );
    } else {
        printf(
            /* translators: 1: customer name, 2: subscription ID */
            esc_html__('Subscription #%2$s from %1$s is scheduled to cancel at the end of the current billing period.', 'arraysubs'),
            esc_html($arraysubs_customer['full_name'] ?: $arraysubs_customer['email']),
            esc_html($arraysubs_subscription_number)
        );
    }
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
        <tr>
            <th class="td" scope="row" style="text-align: left;"><?php esc_html_e('Status', 'arraysubs'); ?></th>
            <td class="td" style="text-align: left; color: #c79a00; font-weight: bold;">
                <?php esc_html_e('Scheduled to cancel', 'arraysubs'); ?>
            </td>
        </tr>
        <?php if (!empty($arraysubs_scheduled_cancel_date)) : ?>
            <tr>
                <th class="td" scope="row" style="text-align: left;"><?php esc_html_e('Cancellation Date', 'arraysubs'); ?></th>
                <td class="td" style="text-align: left;">
                    <?php echo esc_html($arraysubs_scheduled_cancel_date); ?>
                </td>
            </tr>
        <?php endif; ?>
        <?php if (!empty($arraysubs_cancelled_by)) : ?>
            <tr>
                <th class="td" scope="row" style="text-align: left;"><?php esc_html_e('Scheduled By', 'arraysubs'); ?></th>
                <td class="td" style="text-align: left;">
                    <?php echo esc_html($arraysubs_cancelled_by); ?>
                </td>
            </tr>
        <?php endif; ?>
        <?php if (!empty($arraysubs_cancellation_reason)) : ?>
            <tr>
                <th class="td" scope="row" style="text-align: left;"><?php esc_html_e('Cancellation Reason', 'arraysubs'); ?></th>
                <td class="td" style="text-align: left;">
                    <?php echo esc_html($arraysubs_cancellation_reason); ?>
                </td>
            </tr>
        <?php endif; ?>
    </tbody>
</table>

<p>
    <a class="link" href="<?php echo esc_url($arraysubs_admin_subscription_url); ?>">
        <?php esc_html_e('View Subscription', 'arraysubs'); ?>
    </a>
</p>

<?php
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook
do_action('woocommerce_email_footer', $arraysubs_email);
