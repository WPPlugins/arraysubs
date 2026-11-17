<?php

/**
 * Customer renewal skip removed email.
 *
 * This template can be overridden by copying it to yourtheme/woocommerce/customer-skip-undone.php.
 *
 * @package ArraySubs\Features\Emails\templates
 * @version 1.8.12
 */

defined('ABSPATH') || exit;

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook.
do_action('woocommerce_email_header', $arraysubs_email_heading, $arraysubs_email);

$arraysubs_cycles_undone = max(1, absint($arraysubs_cycles_undone));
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
        /* translators: 1: number of renewal cycles, 2: product name. */
        esc_html(
            /* translators: 1: number of renewal cycles, 2: product name. */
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
            <th class="td" scope="row" style="text-align: left;"><?php esc_html_e('Renewal Cycles Restored', 'arraysubs'); ?></th>
            <td class="td" style="text-align: left;"><?php echo esc_html($arraysubs_cycles_undone); ?></td>
        </tr>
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

<p>
    <?php
    if (!empty($arraysubs_downgrade_product_name)) {
        printf(
            /* translators: %s: plan the subscription changes to */
            esc_html__('When your trial ends, your subscription changes to %s. You will not be charged for the plan you are trying.', 'arraysubs'),
            esc_html($arraysubs_downgrade_product_name)
        );
    } else {
        esc_html_e('Renewal billing will continue on the restored schedule.', 'arraysubs');
    }
    ?>
</p>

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
