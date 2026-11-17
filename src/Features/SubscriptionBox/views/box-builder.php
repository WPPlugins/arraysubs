<?php

/**
 * Subscription Box — storefront builder
 *
 * Override: your-theme/arraysubs/subscription-box/box-builder.php
 *
 * Trigger button + overlay wizard. One panel per configured step; product
 * elements render as cards with quantity steppers, input elements render as
 * form fields. All validation and pricing is re-done server-side.
 *
 * @package ArraySubs\Features\SubscriptionBox
 * @var \WC_Product $arraysubs_box_product Box product.
 * @var array|null  $arraysubs_box_config  Normalized config (null = unconfigured).
 */

use ArraySubs\Features\SubscriptionBox\Services\BoxConfig;

defined('ABSPATH') || exit;

$arraysubs_box_id = $arraysubs_box_product->get_id();
$arraysubs_box_field_prefix = $arraysubs_box_overlay_id . '-field-';
$arraysubs_box_interval = (int) (get_post_meta($arraysubs_box_id, '_subscription_interval', true) ?: 1);
$arraysubs_box_period = (string) (get_post_meta($arraysubs_box_id, '_subscription_period', true) ?: 'month');
$arraysubs_box_length = (int) (get_post_meta($arraysubs_box_id, '_subscription_length', true) ?: 0);

$arraysubs_box_suffix = function_exists('arraysubs_get_billing_price_suffix')
    ? arraysubs_get_billing_price_suffix($arraysubs_box_interval, $arraysubs_box_period)
    : trim($arraysubs_box_interval . ' ' . $arraysubs_box_period);

// A required element with nothing available makes the box impossible to
// assemble for this visitor. Say so at the launcher instead of opening a
// wizard whose only possible answer is "select at least 1 item".
$arraysubs_box_availability = $arraysubs_box_config === null
    ? null
    : BoxConfig::validateAvailability($arraysubs_box_id, $arraysubs_box_config);
$arraysubs_box_blocked_message = is_wp_error($arraysubs_box_availability)
    ? $arraysubs_box_availability->get_error_message()
    : '';
?>

<?php if ($arraysubs_box_show_launcher) : ?>
<div class="arraysubs-box-launcher">
    <?php // The price label already states the billing schedule; only a fixed length is new here. ?>
    <?php if ($arraysubs_box_length > 0 && arraysubs_should_show_configured_subscription_length($arraysubs_box_product)) : ?>
        <span class="arraysubs-box-launcher__length">
            <?php
            echo esc_html(
                sprintf(
                    /* translators: %d: total number of billing cycles for subscription duration */
                    _n('%d billing cycle', '%d billing cycles', $arraysubs_box_length, 'arraysubs'),
                    $arraysubs_box_length
                )
            );
            ?>
        </span>
    <?php endif; ?>

    <?php if ($arraysubs_box_config === null) : ?>
        <p class="arraysubs-box-unavailable"><?php esc_html_e('This subscription box is not available yet.', 'arraysubs'); ?></p>
    <?php elseif ($arraysubs_box_blocked_message !== '') : ?>
        <p class="arraysubs-box-unavailable"><?php echo esc_html($arraysubs_box_blocked_message); ?></p>
    <?php else : ?>
        <button type="button"
            class="arraysubs-box-open"
            data-arraysubs-box-open="<?php echo esc_attr($arraysubs_box_overlay_id); ?>"
            aria-controls="<?php echo esc_attr($arraysubs_box_overlay_id); ?>"
            aria-haspopup="dialog"
            data-product-id="<?php echo esc_attr($arraysubs_box_id); ?>">
            <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
                <path d="m7.5 4.27 9 5.15" />
                <path d="M21 8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16Z" />
                <path d="m3.3 7 8.7 5 8.7-5" />
                <path d="M12 22V12" />
            </svg>
            <?php echo esc_html(apply_filters('arraysubs_box_add_to_cart_text', arraysubs_translate_saved_text(arraysubs_get_subscription_box_button_text()), $arraysubs_box_product)); ?>
        </button>
    <?php endif; ?>
</div>
<?php endif; ?>

<?php if ($arraysubs_box_config === null || $arraysubs_box_blocked_message !== '') : ?>
    <?php return; ?>
<?php endif; ?>

<div class="arraysubs-box-overlay" id="<?php echo esc_attr($arraysubs_box_overlay_id); ?>" aria-hidden="true"
    data-box-config="<?php echo esc_attr(wp_json_encode($arraysubs_box_runtime)); ?>">
    <div class="arraysubs-box-modal" role="dialog" aria-modal="true" aria-label="<?php echo esc_attr($arraysubs_box_product->get_name()); ?>">
        <div class="arraysubs-box-modal__header">
            <div class="arraysubs-box-modal__titles">
                <h2 class="arraysubs-box-modal__title"><?php echo esc_html($arraysubs_box_product->get_name()); ?></h2>
                <div class="arraysubs-box-modal__chips">
                    <?php foreach ($arraysubs_box_config['steps'] as $arraysubs_step_index => $arraysubs_step) : ?>
                        <?php $arraysubs_step_title = arraysubs_translate_saved_text($arraysubs_step['title']); ?>
                        <?php if ($arraysubs_step_index > 0) : ?>
                            <span class="arraysubs-box-chip-connector" aria-hidden="true"></span>
                        <?php endif; ?>
                        <span class="arraysubs-box-chip<?php echo $arraysubs_step_index === 0 ? ' is-active' : ''; ?>"
                            title="<?php echo esc_attr($arraysubs_step_title); ?>"
                            data-step-chip="<?php echo esc_attr($arraysubs_step_index); ?>">
                            <?php echo esc_html($arraysubs_step_title); ?>
                        </span>
                    <?php endforeach; ?>
                    <span class="arraysubs-box-chip-connector" aria-hidden="true"></span>
                    <span class="arraysubs-box-chip" data-step-chip="<?php echo esc_attr(count($arraysubs_box_config['steps'])); ?>">
                        <?php esc_html_e('Review details', 'arraysubs'); ?>
                    </span>
                </div>
            </div>
            <button type="button" class="arraysubs-box-modal__close" aria-label="<?php esc_attr_e('Close', 'arraysubs'); ?>">&times;</button>
        </div>

        <form class="arraysubs-box-form" novalidate>
            <div class="arraysubs-box-modal__body">
                <?php do_action('arraysubs_box_before_steps', $arraysubs_box_product); ?>
                <?php foreach ($arraysubs_box_config['steps'] as $arraysubs_step_index => $arraysubs_step) : ?>
                    <section class="arraysubs-box-step<?php echo $arraysubs_step_index === 0 ? ' is-active' : ''; ?>"
                        data-step-index="<?php echo esc_attr($arraysubs_step_index); ?>"
                        data-step-title="<?php echo esc_attr(arraysubs_translate_dynamic_text($arraysubs_step['title'])); ?>">

                        <?php foreach ($arraysubs_step['elements'] as $arraysubs_element) : ?>
                            <?php
                            $arraysubs_el_id = $arraysubs_element['id'];
                            $arraysubs_el_label = $arraysubs_element['label'];
                            // Visible text only; the data-* attributes keep their script-data translation.
                            $arraysubs_el_display_label = arraysubs_translate_saved_text($arraysubs_el_label);
                            $arraysubs_required_mark = $arraysubs_element['required']
                                ? ' <span class="arraysubs-box-required" aria-hidden="true">*</span>'
                                : '';
                            ?>

                            <?php if (in_array($arraysubs_element['type'], ['product', 'categories'], true)) : ?>
                                <?php
                                // The schedule is required: without it every
                                // subscription product is treated as ineligible,
                                // so the card grid would silently drop them.
                                // Only the children that will really render as
                                // cards: an empty grid with data-min="1" would
                                // be an unsatisfiable step.
                                $arraysubs_product_ids = BoxConfig::getSelectableChildIds(
                                    $arraysubs_element,
                                    $arraysubs_box_config['schedule']
                                );
                                $arraysubs_min = 0;
                                $arraysubs_max = 0;
                                $arraysubs_item_max = 0;
                                if ($arraysubs_element['type'] === 'categories') {
                                    $arraysubs_min = max((int) $arraysubs_element['settings']['min_count'], $arraysubs_element['required'] ? 1 : 0);
                                    $arraysubs_max = (int) $arraysubs_element['settings']['max_count'];
                                } else {
                                    $arraysubs_min = $arraysubs_element['required'] ? 1 : 0;
                                    $arraysubs_item_max = (int) $arraysubs_element['settings']['max_qty'];
                                }

                                // Nothing left to offer: drop the requirement
                                // marker so the step stays completable. A
                                // required element never reaches here — the box
                                // is blocked at the launcher instead.
                                $arraysubs_element_empty = empty($arraysubs_product_ids);
                                if ($arraysubs_element_empty) {
                                    $arraysubs_min = 0;
                                    $arraysubs_required_mark = '';
                                }
                                ?>
                                <div class="arraysubs-box-element arraysubs-box-element--products"
                                    data-element-id="<?php echo esc_attr($arraysubs_el_id); ?>"
                                    data-element-label="<?php echo esc_attr(arraysubs_translate_dynamic_text($arraysubs_el_label)); ?>"
                                    data-element-type="<?php echo esc_attr($arraysubs_element['type']); ?>"
                                    data-min="<?php echo esc_attr($arraysubs_min); ?>"
                                    data-max="<?php echo esc_attr($arraysubs_max); ?>">
                                    <?php if ($arraysubs_el_label !== '') : ?>
                                        <div class="arraysubs-box-element__label">
                                            <?php echo esc_html($arraysubs_el_display_label) . wp_kses_post($arraysubs_required_mark); ?>
                                            <?php if ($arraysubs_element['type'] === 'categories' && ($arraysubs_min > 0 || $arraysubs_max > 0)) : ?>
                                                <span class="arraysubs-box-element__hint">
                                                    <?php
                                                    if ($arraysubs_min > 0 && $arraysubs_max > 0) {
                                                        /* translators: 1: min, 2: max. */
                                                        printf(esc_html__('(choose %1$d–%2$d)', 'arraysubs'), (int) $arraysubs_min, (int) $arraysubs_max);
                                                    } elseif ($arraysubs_min > 0) {
                                                        /* translators: %d: min. */
                                                        printf(esc_html__('(choose at least %d)', 'arraysubs'), (int) $arraysubs_min);
                                                    } else {
                                                        /* translators: %d: max. */
                                                        printf(esc_html__('(choose up to %d)', 'arraysubs'), (int) $arraysubs_max);
                                                    }
                                                    ?>
                                                </span>
                                            <?php endif; ?>
                                        </div>
                                    <?php endif; ?>

                                    <?php if ($arraysubs_element_empty) : ?>
                                        <p class="arraysubs-box-element__empty">
                                            <?php esc_html_e('Nothing is available in this step right now.', 'arraysubs'); ?>
                                        </p>
                                    <?php endif; ?>

                                    <div class="arraysubs-box-grid">
                                        <?php foreach ($arraysubs_product_ids as $arraysubs_child_id) : ?>
                                            <?php
                                            $arraysubs_child = wc_get_product($arraysubs_child_id);
                                            if (!$arraysubs_child instanceof \WC_Product) {
                                                continue;
                                            }
                                            // Use the raw price (the basis WooCommerce's set_price expects and
                                            // that the server uses for the authoritative total + discount tiers),
                                            // so the builder preview, discount ranges, and the charged box line
                                            // price stay in one consistent basis. WooCommerce applies tax display
                                            // on top in the cart/checkout as usual.
                                            $arraysubs_child_price = (float) $arraysubs_child->get_price();
                                            // Sale children price like they do in the catalogue: old price
                                            // struck through, sale price beside it. Only the active price
                                            // feeds data-price, so the running total stays correct.
                                            $arraysubs_child_regular = (float) $arraysubs_child->get_regular_price();
                                            $arraysubs_card_max = $arraysubs_element['type'] === 'product'
                                                ? $arraysubs_item_max
                                                : ($arraysubs_max > 0 ? $arraysubs_max : 99);
                                            ?>
                                            <div class="arraysubs-box-card"
                                                data-product-id="<?php echo esc_attr($arraysubs_child_id); ?>"
                                                data-price="<?php echo esc_attr($arraysubs_child_price); ?>"
                                                data-max="<?php echo esc_attr($arraysubs_card_max); ?>">
                                                <div class="arraysubs-box-card__image">
                                                    <?php echo wp_kses_post($arraysubs_child->get_image('woocommerce_thumbnail')); ?>
                                                </div>
                                                <div class="arraysubs-box-card__name"><?php echo esc_html($arraysubs_child->get_name()); ?></div>
                                                <div class="arraysubs-box-card__price<?php echo $arraysubs_child_regular > $arraysubs_child_price ? ' is-on-sale' : ''; ?>">
                                                    <?php echo wp_kses_post(BoxConfig::formatChildPrice($arraysubs_child_price, $arraysubs_child_regular)); ?>
                                                </div>
                                                <div class="arraysubs-box-card__qty">
                                                    <button type="button" class="arraysubs-box-qty-minus" aria-label="<?php esc_attr_e('Remove one', 'arraysubs'); ?>" hidden>&minus;</button>
                                                    <input type="number"
                                                        class="arraysubs-box-qty-input"
                                                        value="0"
                                                        min="0"
                                                        max="<?php echo esc_attr($arraysubs_card_max); ?>"
                                                        inputmode="numeric"
                                                        aria-label="<?php esc_attr_e('Quantity', 'arraysubs'); ?>"
                                                        hidden />
                                                    <button type="button" class="arraysubs-box-qty-plus" aria-label="<?php esc_attr_e('Add one', 'arraysubs'); ?>">+</button>
                                                </div>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                </div>

                            <?php else : ?>
                                <div class="arraysubs-box-element arraysubs-box-element--input"
                                    data-element-id="<?php echo esc_attr($arraysubs_el_id); ?>"
                                    data-element-label="<?php echo esc_attr(arraysubs_translate_dynamic_text($arraysubs_el_label)); ?>"
                                    data-element-type="<?php echo esc_attr($arraysubs_element['type']); ?>"
                                    data-required="<?php echo $arraysubs_element['required'] ? '1' : '0'; ?>">
                                    <label class="arraysubs-box-element__label" for="<?php echo esc_attr($arraysubs_box_field_prefix . $arraysubs_el_id); ?>">
                                        <?php echo esc_html($arraysubs_el_display_label) . ($arraysubs_el_label !== '' ? wp_kses_post($arraysubs_required_mark) : ''); ?>
                                    </label>

                                    <?php if ($arraysubs_element['type'] === 'text') : ?>
                                        <input type="text"
                                            id="<?php echo esc_attr($arraysubs_box_field_prefix . $arraysubs_el_id); ?>"
                                            class="arraysubs-box-field"
                                            maxlength="500"
                                            placeholder="<?php echo esc_attr(arraysubs_translate_saved_text((string) ($arraysubs_element['settings']['placeholder'] ?? ''))); ?>" />

                                    <?php elseif ($arraysubs_element['type'] === 'textarea') : ?>
                                        <textarea id="<?php echo esc_attr($arraysubs_box_field_prefix . $arraysubs_el_id); ?>"
                                            class="arraysubs-box-field"
                                            rows="3"
                                            maxlength="5000"
                                            placeholder="<?php echo esc_attr(arraysubs_translate_saved_text((string) ($arraysubs_element['settings']['placeholder'] ?? ''))); ?>"></textarea>

                                    <?php elseif ($arraysubs_element['type'] === 'checkbox' && $arraysubs_element['settings']['mode'] === 'single') : ?>
                                        <label class="arraysubs-box-choice">
                                            <input type="checkbox" class="arraysubs-box-field" id="<?php echo esc_attr($arraysubs_box_field_prefix . $arraysubs_el_id); ?>" value="yes" />
                                            <span><?php echo esc_html($arraysubs_el_display_label); ?></span>
                                        </label>

                                    <?php elseif ($arraysubs_element['type'] === 'checkbox' || $arraysubs_element['type'] === 'multiselect') : ?>
                                        <?php // Option values are what the server validates and stay as saved; only labels are translated. ?>
                                        <div class="arraysubs-box-choices" id="<?php echo esc_attr($arraysubs_box_field_prefix . $arraysubs_el_id); ?>">
                                            <?php foreach ($arraysubs_element['settings']['options'] as $arraysubs_option) : ?>
                                                <label class="arraysubs-box-choice">
                                                    <input type="checkbox" value="<?php echo esc_attr($arraysubs_option['value']); ?>" />
                                                    <span><?php echo esc_html(arraysubs_translate_saved_text($arraysubs_option['label'])); ?></span>
                                                </label>
                                            <?php endforeach; ?>
                                        </div>

                                    <?php elseif ($arraysubs_element['type'] === 'select') : ?>
                                        <select id="<?php echo esc_attr($arraysubs_box_field_prefix . $arraysubs_el_id); ?>" class="arraysubs-box-field">
                                            <option value=""><?php esc_html_e('Choose an option…', 'arraysubs'); ?></option>
                                            <?php foreach ($arraysubs_element['settings']['options'] as $arraysubs_option) : ?>
                                                <option value="<?php echo esc_attr($arraysubs_option['value']); ?>"><?php echo esc_html(arraysubs_translate_saved_text($arraysubs_option['label'])); ?></option>
                                            <?php endforeach; ?>
                                        </select>

                                    <?php elseif ($arraysubs_element['type'] === 'upload') : ?>
                                        <div class="arraysubs-box-upload"
                                            data-max-mb="<?php echo esc_attr($arraysubs_element['settings']['max_size_mb']); ?>"
                                            data-types="<?php echo esc_attr(implode(',', $arraysubs_element['settings']['allowed_types'])); ?>">
                                            <input type="file"
                                                id="<?php echo esc_attr($arraysubs_box_field_prefix . $arraysubs_el_id); ?>"
                                                class="arraysubs-box-field arraysubs-box-upload__input"
                                                accept="<?php echo esc_attr(implode(',', array_map(static fn($g) => [
                                                    'images' => '.jpg,.jpeg,.png,.gif,.webp',
                                                    'pdf'    => '.pdf',
                                                    'csv'    => '.csv',
                                                ][$g] ?? '', $arraysubs_element['settings']['allowed_types']))); ?>" />
                                            <span class="arraysubs-box-upload__status" role="status"></span>
                                            <span class="arraysubs-box-upload__hint">
                                                <?php
                                                printf(
                                                    /* translators: %s: size in MB. */
                                                    esc_html__('Max %s MB.', 'arraysubs'),
                                                    esc_html($arraysubs_element['settings']['max_size_mb'])
                                                );
                                                ?>
                                            </span>
                                        </div>
                                    <?php endif; ?>

                                    <span class="arraysubs-box-element__error" role="alert" hidden></span>
                                </div>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </section>
                <?php endforeach; ?>
                <section class="arraysubs-box-step arraysubs-box-step--review"
                    data-step-index="<?php echo esc_attr(count($arraysubs_box_config['steps'])); ?>"
                    aria-label="<?php esc_attr_e('Review details', 'arraysubs'); ?>">
                    <div class="arraysubs-box-review"></div>
                    <?php do_action('arraysubs_box_review_details_end', $arraysubs_box_product); ?>
                </section>
            </div>

            <div class="arraysubs-box-modal__footer">
                <div class="arraysubs-box-totals">
                    <span class="arraysubs-box-totals__label"><?php esc_html_e('Total:', 'arraysubs'); ?></span>
                    <span class="arraysubs-box-totals__subtotal" hidden></span>
                    <span class="arraysubs-box-totals__amount" data-box-total>0</span>
                    <span class="arraysubs-box-totals__suffix">/ <?php echo esc_html(apply_filters('arraysubs_box_billing_suffix', $arraysubs_box_suffix, $arraysubs_box_product)); ?></span>
                    <span class="arraysubs-box-totals__hint" data-box-hint></span>
                </div>
                <div class="arraysubs-box-actions">
                    <span class="arraysubs-box-notice" role="alert" hidden></span>
                    <button type="button" class="arraysubs-box-prev" hidden><?php esc_html_e('Back', 'arraysubs'); ?></button>
                    <button type="button" class="arraysubs-box-next"><?php esc_html_e('Next', 'arraysubs'); ?></button>
                    <button type="submit" class="arraysubs-box-submit" hidden><?php echo esc_html(arraysubs_is_one_click_checkout_product($arraysubs_box_id) ? __('Proceed to Checkout', 'arraysubs') : __('Add to Cart', 'arraysubs')); ?></button>
                </div>
            </div>
        </form>
    </div>
</div>
