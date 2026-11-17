<?php

/**
 * Customer subscription skipped email.
 *
 * This template can be overridden by copying it to yourtheme/woocommerce/customer-subscription-skipped.php.
 *
 * @package ArraySubs\Features\Emails\templates
 * @version 1.8.12
 */

defined('ABSPATH') || exit;

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook.
do_action('woocommerce_email_header', $arraysubs_email_heading, $arraysubs_email);

$arraysubs_skipped_cycles = max(1, absint($arraysubs_skipped_cycles));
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
                /* translators: 1: number of renewal cycles, 2: product name. */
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
            <th class="td" scope="row" style="text-align: left;"><?php esc_html_e('Renewal Cycles Skipped', 'arraysubs'); ?></th>
            <td class="td" style="text-align: left;"><?php echo esc_html($arraysubs_skipped_cycles); ?></td>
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
        <?php if ('' !== $arraysubs_skip_reason) : ?>
            <tr>
                <th class="td" scope="row" style="text-align: left;"><?php esc_html_e('Reason', 'arraysubs'); ?></th>
                <td class="td" style="text-align: left;"><?php echo esc_html($arraysubs_skip_reason); ?></td>
            </tr>
        <?php endif; ?>
    </tbody>
</table>

<p><?php esc_html_e('You can review the updated renewal schedule from your account.', 'arraysubs'); ?></p>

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
