<?php

/**
 * Customer subscription resumed email.
 *
 * This template can be overridden by copying it to yourtheme/woocommerce/customer-subscription-resumed.php.
 *
 * @package ArraySubs\Features\Emails\templates
 * @version 1.8.12
 */

defined('ABSPATH') || exit;

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook.
do_action('woocommerce_email_header', $arraysubs_email_heading, $arraysubs_email);
?>

<p>
    <?php
    printf(
        /* translators: %s: customer first name. */
        esc_html__('Hi %s,', 'arraysubs'),
        esc_html($arraysubs_customer['first_name'] ?: __('there', 'arraysubs'))
    );
    ?>
</p>

<p>
    <?php
    printf(
        !empty($arraysubs_downgrade_product_name)
            /* translators: 1: product name, 2: emphasized status text. */
            ? esc_html__('Your %1$s trial has %2$s resumed.', 'arraysubs')
            /* translators: 1: product name, 2: emphasized status text. */
            : esc_html__('Your %1$s subscription has %2$s resumed and renewal billing is active again.', 'arraysubs'),
        esc_html($arraysubs_product_name),
        $arraysubs_automatic_resume
            ? esc_html__('automatically', 'arraysubs')
            : esc_html__('successfully', 'arraysubs')
    );
    ?>
</p>

<h2>
    <?php
    printf(
        /* translators: %s: subscription ID. */
        esc_html__('Subscription #%s', 'arraysubs'),
        esc_html($arraysubs_subscription_number)
    );
    ?>
</h2>

<table class="td" cellspacing="0" cellpadding="6" style="width: 100%; margin-bottom: 32px;" border="1">
    <tbody>
        <tr>
            <th class="td" scope="row" style="text-align: left;"><?php esc_html_e('Product', 'arraysubs'); ?></th>
            <td class="td" style="text-align: left;"><?php echo esc_html($arraysubs_product_name); ?></td>
        </tr>
        <tr>
            <th class="td" scope="row" style="text-align: left;"><?php esc_html_e('Status', 'arraysubs'); ?></th>
            <td class="td" style="text-align: left;"><?php echo esc_html($arraysubs_subscription_status); ?></td>
        </tr>
        <?php if ('' !== $arraysubs_paused_duration) : ?>
            <tr>
                <th class="td" scope="row" style="text-align: left;"><?php esc_html_e('Time Paused', 'arraysubs'); ?></th>
                <td class="td" style="text-align: left;"><?php echo esc_html($arraysubs_paused_duration); ?></td>
            </tr>
        <?php endif; ?>
        <?php if ('' !== $arraysubs_next_payment_date) : ?>
            <tr>
                <th class="td" scope="row" style="text-align: left;"><?php echo esc_html(!empty($arraysubs_downgrade_product_name) ? __('Trial Ends', 'arraysubs') : __('Next Payment', 'arraysubs')); ?></th>
                <td class="td" style="text-align: left;"><?php echo esc_html($arraysubs_next_payment_date); ?></td>
            </tr>
        <?php endif; ?>
        <?php if (!empty($arraysubs_downgrade_product_name)) : ?>
            <tr>
                <th class="td" scope="row" style="text-align: left;"><?php esc_html_e('After Trial', 'arraysubs'); ?></th>
                <td class="td" style="text-align: left;"><?php echo esc_html($arraysubs_downgrade_product_name); ?></td>
            </tr>
        <?php endif; ?>
    </tbody>
</table>

<p><?php esc_html_e('No further action is needed. You can review the current renewal schedule from your account.', 'arraysubs'); ?></p>

<?php if ('' !== $arraysubs_my_account_url) : ?>
    <p>
        <a class="link" href="<?php echo esc_url($arraysubs_my_account_url); ?>">
            <?php esc_html_e('Manage subscription', 'arraysubs'); ?>
        </a>
    </p>
<?php endif; ?>

<?php
if ($arraysubs_additional_content) {
    echo wp_kses_post(wpautop(wptexturize($arraysubs_additional_content)));
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook.
do_action('woocommerce_email_footer', $arraysubs_email);
