<?php

/**
 * Customer subscription paused email.
 *
 * This template can be overridden by copying it to yourtheme/woocommerce/customer-subscription-paused.php.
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
        /* translators: %s: product name. */
        esc_html__('Your %s subscription is now paused. Renewal billing is suspended during the pause.', 'arraysubs'),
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
            <th class="td" scope="row" style="text-align: left;"><?php esc_html_e('Status', 'arraysubs'); ?></th>
            <td class="td" style="text-align: left;"><?php esc_html_e('Paused', 'arraysubs'); ?></td>
        </tr>
        <?php if ('' !== $arraysubs_pause_date) : ?>
            <tr>
                <th class="td" scope="row" style="text-align: left;"><?php esc_html_e('Paused On', 'arraysubs'); ?></th>
                <td class="td" style="text-align: left;"><?php echo esc_html($arraysubs_pause_date); ?></td>
            </tr>
        <?php endif; ?>
        <?php if ('' !== $arraysubs_pause_duration) : ?>
            <tr>
                <th class="td" scope="row" style="text-align: left;"><?php esc_html_e('Pause Duration', 'arraysubs'); ?></th>
                <td class="td" style="text-align: left;"><?php echo esc_html($arraysubs_pause_duration); ?></td>
            </tr>
        <?php endif; ?>
        <?php if ('' !== $arraysubs_resume_date) : ?>
            <tr>
                <th class="td" scope="row" style="text-align: left;"><?php esc_html_e('Scheduled Resume', 'arraysubs'); ?></th>
                <td class="td" style="text-align: left;"><?php echo esc_html($arraysubs_resume_date); ?></td>
            </tr>
        <?php endif; ?>
        <?php if ('' !== $arraysubs_pause_reason) : ?>
            <tr>
                <th class="td" scope="row" style="text-align: left;"><?php esc_html_e('Reason', 'arraysubs'); ?></th>
                <td class="td" style="text-align: left;"><?php echo esc_html($arraysubs_pause_reason); ?></td>
            </tr>
        <?php endif; ?>
    </tbody>
</table>

<p><?php esc_html_e('You can review the pause or resume your subscription sooner from your account.', 'arraysubs'); ?></p>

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
