<?php

/**
 * Subscription Box — General tab fields
 *
 * Read-only box configuration summary with the "Configure Box" modal root.
 * Everything editable (schedule, steps, discounts, renewal sync) lives inside
 * the modal so there is a single place to set a box up.
 *
 * @package ArraySubs\Features\SubscriptionBox
 * @var \WP_Post $post Product post (global).
 */

use ArraySubs\Features\SubscriptionBox\Services\BoxConfig;

defined('ABSPATH') || exit;

$arraysubs_post_id = $post->ID;
$arraysubs_box_config_raw = get_post_meta($arraysubs_post_id, BoxConfig::META_CONFIG, true);

if (!is_string($arraysubs_box_config_raw)) {
    $arraysubs_box_config_raw = '';
}
?>

<div class="options_group show_if_arraysubs_subscription_box arraysubs-box-general" style="display:none;">
    <div class="arraysubs-box-panel">

        <div class="arraysubs-box-panel__intro">
            <span class="arraysubs-box-panel__intro-title"><?php esc_html_e('Subscription Box Details', 'arraysubs'); ?></span>
            <p class="arraysubs-box-panel__intro-text">
                <?php esc_html_e('Customers assemble this box step by step. The products they pick are added to the order at zero cost and the box line carries the whole recurring total, so the box renews and cancels as one subscription.', 'arraysubs'); ?>
            </p>
        </div>

        <div id="arraysubs-subscription-box-root"
            data-product-id="<?php echo esc_attr($arraysubs_post_id); ?>"
            data-config="<?php echo esc_attr($arraysubs_box_config_raw); ?>"></div>

        <input type="hidden"
            id="arraysubs_box_config_input"
            name="<?php echo esc_attr(BoxConfig::META_CONFIG); ?>"
            value="<?php echo esc_attr($arraysubs_box_config_raw); ?>" />
    </div>
</div>
