<?php

/** Text-only Pro options, shared by simple products and variations. */
defined('ABSPATH') || exit;
?>

<div class="arraysubs-variation-section arraysubs-pro-placeholder arraysubs-hide-if-lifetime">
    <div class="arraysubs-section-title">
        <?php esc_html_e('Flexible Renewal Sync to Next Billing Cycle', 'arraysubs'); ?>
        <span class="arraysubs-renewal-price-pro-badge"><?php esc_html_e('Pro', 'arraysubs'); ?></span>
    </div>
    <span class="arraysubs-section-description"><?php esc_html_e('Align renewals to the billing-cycle boundary and pick how the first payment is charged based on the day of the cycle the customer signs up.', 'arraysubs'); ?></span>
    <?php include __DIR__ . '/renewal-sync-defaults-notice.php'; ?>
</div>

<div class="arraysubs-variation-section arraysubs-pro-placeholder arraysubs-hide-if-lifetime">
    <div class="arraysubs-section-title">
        <?php esc_html_e('Fixed Period Membership', 'arraysubs'); ?>
        <span class="arraysubs-renewal-price-pro-badge"><?php esc_html_e('Pro', 'arraysubs'); ?></span>
    </div>
    <div><?php esc_html_e('Use fixed end date', 'arraysubs'); ?></div>
    <span class="arraysubs-section-description"><?php esc_html_e('End this subscription on a fixed calendar date instead of counting billing cycles.', 'arraysubs'); ?></span>
</div>

<div class="arraysubs-variation-section arraysubs-pro-placeholder">
    <div class="arraysubs-section-title">
        <?php esc_html_e('Subscription Shipping', 'arraysubs'); ?>
        <span class="arraysubs-renewal-price-pro-badge"><?php esc_html_e('Pro', 'arraysubs'); ?></span>
    </div>
    <span class="arraysubs-section-description"><?php esc_html_e('These settings only apply to physical products (not virtual or downloadable).', 'arraysubs'); ?></span>
    <div><?php esc_html_e('Shipping Type', 'arraysubs'); ?></div>
    <div><?php esc_html_e('Initial Shipping Override', 'arraysubs'); ?></div>
    <div><?php esc_html_e('Renewal Shipping Override', 'arraysubs'); ?></div>
</div>
