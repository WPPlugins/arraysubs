<?php

/**
 * Product Subscription Info Display
 *
 * Override: your-theme/arraysubs/subscription-products/product-subscription-info.php
 *
 * @package ArraySubs\Features\SubscriptionProducts
 * @var \WC_Product $product Current product
 */

defined('ABSPATH') || exit;

if (!$product instanceof \WC_Product) {
    return;
}

$arraysubs_product_id = $product->get_id();

if (!arraysubs_is_subscription_product($product)) {
    return;
}

// Get subscription data using helper function (uses get_price() which respects sale dates)
$arraysubs_data = arraysubs_get_product_subscription_data($product);

if (!$arraysubs_data) {
    return;
}

$arraysubs_signup_fee = $arraysubs_data['signup_fee'];
$arraysubs_enable_different_renewal = $arraysubs_data['enable_different_renewal_price'];
$arraysubs_different_renewal_price = $arraysubs_data['different_renewal_price'];
$arraysubs_different_renewal_after = $arraysubs_data['different_renewal_price_after'];
$arraysubs_is_lifetime = ($arraysubs_data['period'] ?? '') === 'lifetime';
// A trial that changes to another plan when it ends never renews the plan
// being tried; the subscription takes the target plan's length.
$arraysubs_downgrade_target = \ArraySubs\Features\SubscriptionProducts\Services\CartSummary::trialDowngradeTarget($arraysubs_data);
$arraysubs_length_product = $arraysubs_downgrade_target ?: $product;
$arraysubs_length_data = $arraysubs_downgrade_target
    ? (arraysubs_get_product_subscription_data($arraysubs_downgrade_target) ?: $arraysubs_data)
    : $arraysubs_data;
$arraysubs_has_different_renewal = !$arraysubs_is_lifetime
    && null === $arraysubs_downgrade_target
    && $arraysubs_enable_different_renewal
    && !empty($arraysubs_different_renewal_price);
$arraysubs_show_configured_length = !$arraysubs_is_lifetime
    && (int) $arraysubs_length_data['length'] > 0
    && arraysubs_should_show_configured_subscription_length($arraysubs_length_product);
$arraysubs_has_extra_terms = $arraysubs_signup_fee > 0
    || $arraysubs_has_different_renewal
    || (!$arraysubs_is_lifetime && (int) $arraysubs_data['trial_length'] > 0)
    || $arraysubs_show_configured_length;

if (!$arraysubs_has_extra_terms) {
    return;
}

$arraysubs_billing_schedule_phrase = arraysubs_get_billing_schedule_phrase($arraysubs_data['interval'], $arraysubs_data['period']);
?>

<div class="arraysubs-product-info">
    <div class="subscription-terms">
        <?php if ($arraysubs_has_different_renewal) : ?>
            <p class="subscription-renewal-price">
                <?php
                if ($arraysubs_different_renewal_after > 1) {
                    printf(
                        /* translators: %1$s: renewal price, %2$s: billing schedule, %3$d: number of initial payments */
                        esc_html__('Renews at %1$s %2$s after %3$d payments.', 'arraysubs'),
                        wp_kses_post(wc_price($arraysubs_different_renewal_price)),
                        esc_html($arraysubs_billing_schedule_phrase),
                        (int) $arraysubs_different_renewal_after
                    );
                } else {
                    printf(
                        /* translators: %1$s: renewal price, %2$s: billing schedule */
                        esc_html__('Then %1$s %2$s.', 'arraysubs'),
                        wp_kses_post(wc_price($arraysubs_different_renewal_price)),
                        esc_html($arraysubs_billing_schedule_phrase)
                    );
                }
                ?>
            </p>
        <?php endif; ?>

        <?php if ($arraysubs_signup_fee > 0) : ?>
            <p class="subscription-signup-fee">
                <?php
                /* translators: %s: one-time signup fee amount charged at purchase */
                printf(
                    /* translators: %s: one-time signup fee amount charged at purchase */
                    esc_html__('+ %s signup fee', 'arraysubs'),
                    wp_kses_post(wc_price($arraysubs_signup_fee))
                );
                ?>
            </p>
        <?php endif; ?>

        <?php if (null !== $arraysubs_downgrade_target) : ?>
            <p class="subscription-trial">
                <?php echo \ArraySubs\Features\SubscriptionProducts\Services\CartSummary::trialThenChanges($arraysubs_data, $arraysubs_downgrade_target); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by CartSummary::trialThenChanges(). ?>
            </p>
        <?php elseif (!$arraysubs_is_lifetime && $arraysubs_data['trial_length'] > 0) : ?>
            <p class="subscription-trial">
                <?php
                $arraysubs_trial_schedule = arraysubs_get_duration_string($arraysubs_data['trial_length'], $arraysubs_data['trial_period']);
                /* translators: %s: trial period duration (e.g., "7 days", "1 month") */
                printf(
                    /* translators: %s: trial period duration (e.g., "7 days", "1 month") */
                    esc_html__('%s free trial', 'arraysubs'),
                    esc_html($arraysubs_trial_schedule)
                );
                ?>
            </p>
        <?php endif; ?>

        <?php if ($arraysubs_show_configured_length) : ?>
            <p class="subscription-length">
                <?php
                /* translators: %d: total number of billing cycles for subscription duration */
                echo esc_html(
                    sprintf(
                        /* translators: %d: total number of billing cycles for subscription duration */
                        _n('%d billing cycle', '%d billing cycles', (int) $arraysubs_length_data['length'], 'arraysubs'),
                        (int) $arraysubs_length_data['length']
                    )
                );
                ?>
            </p>
        <?php endif; ?>
    </div>
</div>
