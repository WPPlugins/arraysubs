<?php

/**
 * My Account subscription cards.
 * Override: your-theme/arraysubs/customer-portal/subscription-cards.php
 *
 * @package ArraySubs
 * @var WP_Post[] $arraysubs_subscriptions Customer-owned subscriptions on this page.
 */

defined('ABSPATH') || exit;
?>
<div class="arraysubs-subscription-cards">
    <?php foreach ($arraysubs_subscriptions as $arraysubs_subscription_item) : ?>
        <?php $arraysubs_card = \ArraySubs\Features\CustomerPortal\Services\SubscriptionCard::getData($arraysubs_subscription_item); ?>
        <article class="arraysubs-subscription-card" aria-labelledby="arraysubs-card-title-<?php echo esc_attr($arraysubs_card['id']); ?>">
            <header class="arraysubs-subscription-card__header">
                <div class="arraysubs-subscription-card__identity">
                    <h3 id="arraysubs-card-title-<?php echo esc_attr($arraysubs_card['id']); ?>">
                        <?php echo esc_html($arraysubs_card['title']); ?>
                        <span class="arraysubs-subscription-card__id">(#<?php echo esc_html($arraysubs_card['id']); ?>)</span>
                    </h3>
                    <?php do_action('arraysubs_my_subscriptions_row_product_meta', $arraysubs_card['id']); ?>
                </div>
                <div class="arraysubs-subscription-card__statuses">
                    <span class="subscription-status-badge subscription-status-<?php echo esc_attr($arraysubs_card['status_class']); ?>"><?php echo esc_html($arraysubs_card['status_label']); ?></span>
                    <?php if ($arraysubs_card['waiting_cancellation']) : ?>
                        <span class="subscription-status-badge subscription-status-pending-cancel"><?php esc_html_e('Pending cancellation', 'arraysubs'); ?></span>
                    <?php endif; ?>
                </div>
            </header>

            <dl class="arraysubs-subscription-card__facts">
                <div>
                    <dt><?php esc_html_e('Price / Billing', 'arraysubs'); ?></dt>
                    <dd><?php echo wp_kses_post($arraysubs_card['price']); ?><?php if ('' !== $arraysubs_card['billing']) : ?> <small><?php echo esc_html($arraysubs_card['billing']); ?></small><?php endif; ?></dd>
                </div>
                <div>
                    <dt><?php esc_html_e('Start Date', 'arraysubs'); ?></dt>
                    <dd><?php echo esc_html($arraysubs_card['start_date']); ?></dd>
                </div>
                <?php if ('' !== $arraysubs_card['next_renewal']) : ?>
                    <div>
                        <dt><?php echo esc_html($arraysubs_card['next_renewal_label']); ?></dt>
                        <dd><?php echo esc_html($arraysubs_card['next_renewal']); ?></dd>
                    </div>
                <?php endif; ?>
                <?php if ('' !== $arraysubs_card['access_expiry']) : ?>
                    <div>
                        <dt><?php echo esc_html($arraysubs_card['access_expiry_label']); ?></dt>
                        <dd><?php echo esc_html($arraysubs_card['access_expiry']); ?></dd>
                    </div>
                <?php endif; ?>
            </dl>

            <?php if ($arraysubs_card['features']) : ?>
                <div class="arraysubs-subscription-card__access">
                    <h4><?php esc_html_e('Access Scope', 'arraysubs'); ?></h4>
                    <ul class="arraysubs-subscription-card__features" role="list">
                        <?php foreach ($arraysubs_card['features'] as $arraysubs_feature_label) : ?>
                            <li><?php echo esc_html($arraysubs_feature_label); ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <div class="arraysubs-subscription-card__actions">
                <a class="woocommerce-button button" href="<?php echo esc_url($arraysubs_card['details_url']); ?>"><?php esc_html_e('View Details', 'arraysubs'); ?></a>
                <?php if ($arraysubs_card['order_url']) : ?>
                    <a class="woocommerce-button button" href="<?php echo esc_url($arraysubs_card['order_url']); ?>"><?php esc_html_e('View Initial Order', 'arraysubs'); ?></a>
                <?php endif; ?>
            </div>
        </article>
    <?php endforeach; ?>
</div>
