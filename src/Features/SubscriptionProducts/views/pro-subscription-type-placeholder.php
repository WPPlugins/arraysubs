<?php

/** Static Pro subscription types, shared by simple products and variations. */
defined('ABSPATH') || exit;
?>

<div class="arraysubs-variation-section arraysubs-pro-placeholder arraysubs-pro-type-placeholder">
    <div class="arraysubs-section-title"><?php esc_html_e('Subscription Type', 'arraysubs'); ?></div>
    <div class="arraysubs-pro-type-placeholder__options">
        <span class="arraysubs-pro-type-placeholder__option is-active"><?php esc_html_e('Fixed', 'arraysubs'); ?></span>
        <span class="arraysubs-pro-type-placeholder__option">
            <?php esc_html_e('Flexible Length', 'arraysubs'); ?>
            <span class="arraysubs-renewal-price-pro-badge"><?php esc_html_e('Pro', 'arraysubs'); ?></span>
        </span>
        <span class="arraysubs-pro-type-placeholder__option">
            <?php esc_html_e('Full Flexible', 'arraysubs'); ?>
            <span class="arraysubs-renewal-price-pro-badge"><?php esc_html_e('Pro', 'arraysubs'); ?></span>
        </span>
    </div>
    <span class="description arraysubs-pro-type-placeholder__description"><?php esc_html_e('Customers subscribe to the exact schedule configured below.', 'arraysubs'); ?></span>
</div>
