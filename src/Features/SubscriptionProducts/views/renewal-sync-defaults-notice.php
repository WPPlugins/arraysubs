<?php

/** Shared admin help for the simple-product and variation renewal-sync controls. */
defined('ABSPATH') || exit;

$arraysubs_default_sync_enabled = arraysubs_is_renewal_sync_enabled();
$arraysubs_default_first_charge = arraysubs_get_renewal_sync_first_charge_mode();
?>
<div class="arraysubs-section-description">
    <span>
        <?php esc_html_e('New eligible subscriptions follow the defaults in', 'arraysubs'); ?>
        <a href="<?php echo esc_url(admin_url('admin.php?page=arraysubs-mainadmin#/renewal-flow/settings')); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Renewal Flow → Renewal Settings', 'arraysubs'); ?></a>
        <?php esc_html_e('unless Flexible Renewal Sync is enabled for this product. Enabling it overrides these defaults.', 'arraysubs'); ?>
    </span>
    <br />
    <span>
        <strong><?php esc_html_e('Store defaults:', 'arraysubs'); ?></strong>
        <?php esc_html_e('Renewal sync:', 'arraysubs'); ?>
        <strong><?php echo esc_html($arraysubs_default_sync_enabled ? __('On', 'arraysubs') : __('Off', 'arraysubs')); ?></strong>.
        <?php esc_html_e('First charge (when sync is on):', 'arraysubs'); ?>
        <strong><?php echo esc_html('full' === $arraysubs_default_first_charge ? __('Charge the full recurring amount', 'arraysubs') : __('Prorate until the synced renewal date', 'arraysubs')); ?></strong>.
    </span>
</div>