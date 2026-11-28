<?php

/**
 * PlanSwitching Hooks
 *
 * Handles product meta for upgrade/downgrade products
 * and integrates with WooCommerce product edit.
 *
 * @package ArraySubs\Features\PlanSwitching\Services
 * @since 1.0.0
 */

namespace ArraySubs\Features\PlanSwitching\Services;

use ArraySubs\Features\PlanSwitching\Services\PlanManager;
use ArraySubs\Supports\ActionScheduler;

defined('ABSPATH') || exit;

/**
 * PlanSwitching hooks integration
 */
class Hooks
{
    /**
     * Durable order meta for core-managed finalization retries.
     */
    private const FINALIZATION_RETRY_META = '_arraysubs_switch_finalization_retry';

    /**
     * Cursor option for the bounded paid-switch retry safety sweep.
     */
    private const FINALIZATION_SWEEP_PAGE_OPTION = 'arraysubs_plan_switch_finalization_sweep_page';

    /**
     * Maximum asynchronous local-finalization attempts.
     */
    private const MAX_FINALIZATION_RETRY_ATTEMPTS = 5;

    /**
     * Backoff delays keyed by asynchronous attempt number.
     */
    private const FINALIZATION_RETRY_DELAYS = [
        1 => MINUTE_IN_SECONDS,
        2 => 5 * MINUTE_IN_SECONDS,
        3 => 15 * MINUTE_IN_SECONDS,
        4 => HOUR_IN_SECONDS,
        5 => 6 * HOUR_IN_SECONDS,
    ];

    /**
     * Enable auto-loading via AbstractLoader
     *
     * @var bool
     */
    public static $loadable = true;

    /**
     * Constructor - Register hooks
     */
    public function __construct()
    {
        add_action('init', [$this, 'registerCreditSettlementOrderStatus']);
        add_filter('wc_order_statuses', [$this, 'addCreditSettlementOrderStatus']);

        // Add upgrade/downgrade fields to WooCommerce Linked Products tab
        add_action('woocommerce_product_options_related', [$this, 'addSwitchingFields']);

        // Save upgrade/downgrade fields
        add_action('woocommerce_process_product_meta', [$this, 'saveSwitchingFields']);

        // Also support variations
        add_action('woocommerce_product_after_variable_attributes', [$this, 'addVariationSwitchingFields'], 10, 3);
        add_action('woocommerce_save_product_variation', [$this, 'saveVariationSwitchingFields'], 10, 2);

        // Hook into subscription status change for plan switch completion
        add_action('arraysubs_plan_switch_completed', [$this, 'onPlanSwitchCompleted'], 10, 5);

        // Add plan switch tracking to subscription updates
        add_action('arraysubs_data_updated_via_api', [$this, 'trackProductChange'], 10, 2);

        // Handle proration order payment
        add_filter('woocommerce_available_payment_gateways', [$this, 'restrictProrationOrderGateway'], 100);
        add_action('woocommerce_before_pay_action', [$this, 'beginProrationOrderPayAction'], 1);
        add_action('woocommerce_after_pay_action', [$this, 'endProrationOrderPayAction'], PHP_INT_MAX);
        add_action('woocommerce_payment_complete', [$this, 'onProrationOrderPaid']);
        add_action('woocommerce_order_status_completed', [$this, 'onProrationOrderPaid']);
        add_action('woocommerce_order_status_processing', [$this, 'onProrationOrderPaid']);
        add_action(
            'arraysubs_plan_switch_credit_only_order_ready',
            [$this, 'onProrationOrderPaid']
        );
        add_action(
            ActionScheduler::HOOK_RETRY_PLAN_SWITCH_FINALIZATION,
            [$this, 'retryProrationOrderFinalization'],
            10,
            2
        );
        add_action(
            ActionScheduler::HOOK_SWEEP_PLAN_SWITCH_FINALIZATIONS,
            [$this, 'sweepProrationOrderFinalizations']
        );
        add_action(
            'action_scheduler_init',
            [$this, 'scheduleProrationOrderFinalizationSweep'],
            20
        );

        // The payment engine handles provider reconciliation at priority 10.
        // This lifecycle callback runs last as a durability net: when the
        // provider is unavailable or did not schedule another exact recovery
        // pass, keep the unresolved checkout discoverable instead of silently
        // dropping the one-shot action.
        add_action(
            ActionScheduler::HOOK_EXPIRE_PADDLE_PLAN_SWITCH_CHECKOUT,
            [$this, 'preservePaddlePlanSwitchRecovery'],
            PHP_INT_MAX,
            4
        );
    }

    /**
     * Register the internal terminal state for zero-payment settlements.
     *
     * It is intentionally not added to WooCommerce's paid-status list: the
     * record proves a subscription credit mutation, not receipt of money.
     *
     * @return void
     */
    public function registerCreditSettlementOrderStatus(): void
    {
        register_post_status('wc-' . PlanManager::CREDIT_ONLY_ORDER_STATUS, [
            'label' => __('Credit settled', 'arraysubs'),
            'public' => false,
            'exclude_from_search' => false,
            'show_in_admin_all_list' => true,
            'show_in_admin_status_list' => true,
            /* translators: %s: number of orders in this status. */
            'label_count' => _n_noop(
                'Credit settled <span class="count">(%s)</span>',
                'Credit settled <span class="count">(%s)</span>',
                'arraysubs'
            ),
        ]);
    }

    /**
     * Expose the credit-settlement state in WooCommerce order administration.
     *
     * @param array $statuses Existing order statuses.
     * @return array
     */
    public function addCreditSettlementOrderStatus(array $statuses): array
    {
        $settled_key = 'wc-' . PlanManager::CREDIT_ONLY_ORDER_STATUS;
        $registered = [];

        foreach ($statuses as $status => $label) {
            $registered[$status] = $label;
            if ('wc-completed' === $status) {
                $registered[$settled_key] = __('Credit settled', 'arraysubs');
            }
        }

        if (!isset($registered[$settled_key])) {
            $registered[$settled_key] = __('Credit settled', 'arraysubs');
        }

        return $registered;
    }

    /**
     * Add upgrade/downgrade fields to Linked Products tab
     */
    public function addSwitchingFields(): void
    {
        global $post;

        if (!$post || $post->post_type !== 'product') {
            return;
        }

        // Check if this is a subscription product
        $is_subscription = get_post_meta($post->ID, '_is_subscription', true) === 'yes';

        // Get saved values from database
        $upgrade_products_raw = get_post_meta($post->ID, '_arraysubs_upgrade_products', true);
        $downgrade_products_raw = get_post_meta($post->ID, '_arraysubs_downgrade_products', true);

        // Convert to integer arrays - handle various stored formats
        $upgrade_products = [];
        if (!empty($upgrade_products_raw) && is_array($upgrade_products_raw)) {
            $upgrade_products = array_map('intval', array_values($upgrade_products_raw));
        }

        $downgrade_products = [];
        if (!empty($downgrade_products_raw) && is_array($downgrade_products_raw)) {
            $downgrade_products = array_map('intval', array_values($downgrade_products_raw));
        }

        $crossgrade_products_raw = get_post_meta($post->ID, '_arraysubs_crossgrade_products', true);
        $crossgrade_products = [];
        if (!empty($crossgrade_products_raw) && is_array($crossgrade_products_raw)) {
            $crossgrade_products = array_map('intval', array_values($crossgrade_products_raw));
        }

        $auto_downgrade_product = absint(get_post_meta($post->ID, '_arraysubs_auto_downgrade_product', true));

        $upgrade_products = AdminProductSearch::filterEligibleTargetIds(
            $post->ID,
            $upgrade_products,
            'upgrade'
        );
        $downgrade_products = AdminProductSearch::filterEligibleTargetIds(
            $post->ID,
            $downgrade_products,
            'downgrade'
        );
        $crossgrade_products = AdminProductSearch::filterEligibleTargetIds(
            $post->ID,
            $crossgrade_products,
            'crossgrade'
        );
        if (!AdminProductSearch::isEligibleTarget($post->ID, $auto_downgrade_product, 'downgrade')) {
            $auto_downgrade_product = 0;
        }

?>
        <div class="options_group arraysubs-plan-switching" style="<?php echo $is_subscription ? '' : 'display:none;'; ?>">
            <p class="form-field"><strong><?php esc_html_e('Subscription Plan Switching', 'arraysubs'); ?></strong></p>

            <div class="show_if_simple">
                <?php $this->renderSwitchingRateGuide($post->ID); ?>

                <p class="form-field _arraysubs_upgrade_products_field">
                    <label for="_arraysubs_upgrade_products"><?php esc_html_e('Upgrade to', 'arraysubs'); ?></label>
                    <select
                        id="_arraysubs_upgrade_products"
                        name="_arraysubs_upgrade_products[]"
                        class="wc-product-search"
                        multiple="multiple"
                        style="width: 50%;"
                        data-placeholder="<?php esc_attr_e('Search for products...', 'arraysubs'); ?>"
                        data-action="arraysubs_json_search_upgrade_products"
                        data-exclude="<?php echo intval($post->ID); ?>">
                        <?php
                        foreach ($upgrade_products as $product_id) {
                            $product = wc_get_product($product_id);
                            if ($product) {
                                echo '<option value="' . esc_attr($product_id) . '" selected="selected">' . esc_html(wp_strip_all_tags($product->get_formatted_name())) . '</option>';
                            }
                        }
                        ?>
                    </select>
                    <?php $this->renderSimpleFieldDescription(__('Select products that customers can upgrade to. Upgrades are higher-priced plans. A prorated order is created for the price difference.', 'arraysubs')); ?>
                </p>

                <p class="form-field _arraysubs_downgrade_products_field">
                    <label for="_arraysubs_downgrade_products"><?php esc_html_e('Downgrade to', 'arraysubs'); ?></label>
                    <select
                        id="_arraysubs_downgrade_products"
                        name="_arraysubs_downgrade_products[]"
                        class="wc-product-search"
                        multiple="multiple"
                        style="width: 50%;"
                        data-placeholder="<?php esc_attr_e('Search for products...', 'arraysubs'); ?>"
                        data-action="arraysubs_json_search_downgrade_products"
                        data-exclude="<?php echo intval($post->ID); ?>">
                        <?php
                        foreach ($downgrade_products as $product_id) {
                            $product = wc_get_product($product_id);
                            if ($product) {
                                echo '<option value="' . esc_attr($product_id) . '" selected="selected">' . esc_html(wp_strip_all_tags($product->get_formatted_name())) . '</option>';
                            }
                        }
                        ?>
                    </select>
                    <?php $this->renderSimpleFieldDescription(__('Select products that customers can downgrade to. Downgrades are lower-priced plans. The customer may receive store credit for the remaining balance.', 'arraysubs')); ?>
                </p>

                <p class="form-field _arraysubs_crossgrade_products_field">
                    <label for="_arraysubs_crossgrade_products"><?php esc_html_e('Crossgrade to', 'arraysubs'); ?></label>
                    <select
                        id="_arraysubs_crossgrade_products"
                        name="_arraysubs_crossgrade_products[]"
                        class="wc-product-search"
                        multiple="multiple"
                        style="width: 50%;"
                        data-placeholder="<?php esc_attr_e('Search for products...', 'arraysubs'); ?>"
                        data-action="arraysubs_json_search_crossgrade_products"
                        data-exclude="<?php echo intval($post->ID); ?>">
                        <?php
                        foreach ($crossgrade_products as $product_id) {
                            $product = wc_get_product($product_id);
                            if ($product) {
                                echo '<option value="' . esc_attr($product_id) . '" selected="selected">' . esc_html(wp_strip_all_tags($product->get_formatted_name())) . '</option>';
                            }
                        }
                        ?>
                    </select>
                    <?php $this->renderSimpleFieldDescription(__('Select products that customers can crossgrade to. Crossgrades are lateral switches between plans of similar value. No proration or credit is applied.', 'arraysubs')); ?>
                </p>

                <p class="form-field _arraysubs_auto_downgrade_product_field">
                    <label for="_arraysubs_auto_downgrade_product"><?php esc_html_e('Auto-downgrade to', 'arraysubs'); ?></label>
                    <select
                        id="_arraysubs_auto_downgrade_product"
                        name="_arraysubs_auto_downgrade_product"
                        class="wc-product-search"
                        style="width: 50%;"
                        data-placeholder="<?php esc_attr_e('Search for a product...', 'arraysubs'); ?>"
                        data-action="arraysubs_json_search_downgrade_products"
                        data-exclude="<?php echo intval($post->ID); ?>">
                        <?php
                        if ($auto_downgrade_product) {
                            $product = wc_get_product($auto_downgrade_product);
                            if ($product) {
                                echo '<option value="' . esc_attr($auto_downgrade_product) . '" selected="selected">' . esc_html(wp_strip_all_tags($product->get_formatted_name())) . '</option>';
                            }
                        }
                        ?>
                    </select>
                    <?php $this->renderSimpleFieldDescription(__('Automatically switch to this product when the subscription expires, is cancelled or ends its free trial. Use a cheaper paid plan: subscription products need a price above zero. Timing is controlled in Settings → Plan Switching.', 'arraysubs')); ?>
                </p>
            </div>

            <div class="show_if_variable" style="padding: 5px 20px 20px 162px;">
                <div class="notice inline notice-info" style="margin: 0; padding: 12px 15px;">
                    <p style="margin: 0 !important; font-size: 13px;">
                        <?php esc_html_e('This is a variable product. Please configure plan switching options in the Variations tab.', 'arraysubs'); ?>
                    </p>
                </div>
            </div>
        </div>
    <?php
    }

    /**
     * Save upgrade/downgrade fields
     *
     * @param int $post_id Product ID
     */
    public function saveSwitchingFields(int $post_id): void
    {
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- Nonce verified by WooCommerce

        // Skip if autosave or not a valid save action
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return;
        }

        // Verify this is a proper product save (not AJAX, not revision)
        if (wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)) {
            return;
        }

        $old_upgrade     = get_post_meta($post_id, '_arraysubs_upgrade_products', true);
        $old_downgrade   = get_post_meta($post_id, '_arraysubs_downgrade_products', true);
        $old_crossgrade  = get_post_meta($post_id, '_arraysubs_crossgrade_products', true);
        $old_auto_target = get_post_meta($post_id, '_arraysubs_auto_downgrade_product', true);

        // Process upgrade products
        if (isset($_POST['_arraysubs_upgrade_products']) && is_array($_POST['_arraysubs_upgrade_products'])) {
            $upgrade_products = AdminProductSearch::filterEligibleTargetIds(
                $post_id,
                wp_unslash($_POST['_arraysubs_upgrade_products']),
                'upgrade'
            );
            update_post_meta($post_id, '_arraysubs_upgrade_products', $upgrade_products);
        } elseif (isset($_POST['post_type']) && $_POST['post_type'] === 'product') {
            // Only clear if this is definitely a product save
            update_post_meta($post_id, '_arraysubs_upgrade_products', []);
        }

        // Process downgrade products
        if (isset($_POST['_arraysubs_downgrade_products']) && is_array($_POST['_arraysubs_downgrade_products'])) {
            $downgrade_products = AdminProductSearch::filterEligibleTargetIds(
                $post_id,
                wp_unslash($_POST['_arraysubs_downgrade_products']),
                'downgrade'
            );
            update_post_meta($post_id, '_arraysubs_downgrade_products', $downgrade_products);
        } elseif (isset($_POST['post_type']) && $_POST['post_type'] === 'product') {
            // Only clear if this is definitely a product save
            update_post_meta($post_id, '_arraysubs_downgrade_products', []);
        }

        // Process crossgrade products
        if (isset($_POST['_arraysubs_crossgrade_products']) && is_array($_POST['_arraysubs_crossgrade_products'])) {
            $crossgrade_products = AdminProductSearch::filterEligibleTargetIds(
                $post_id,
                wp_unslash($_POST['_arraysubs_crossgrade_products']),
                'crossgrade'
            );
            update_post_meta($post_id, '_arraysubs_crossgrade_products', $crossgrade_products);
        } elseif (isset($_POST['post_type']) && $_POST['post_type'] === 'product') {
            // Only clear if this is definitely a product save
            update_post_meta($post_id, '_arraysubs_crossgrade_products', []);
        }

        // Process auto-downgrade product
        if (isset($_POST['_arraysubs_auto_downgrade_product'])) {
            $auto_downgrade = absint($_POST['_arraysubs_auto_downgrade_product']);
            if (AdminProductSearch::isEligibleTarget($post_id, $auto_downgrade, 'downgrade')) {
                update_post_meta($post_id, '_arraysubs_auto_downgrade_product', $auto_downgrade);
            } else {
                delete_post_meta($post_id, '_arraysubs_auto_downgrade_product');
            }
        } elseif (isset($_POST['post_type']) && $_POST['post_type'] === 'product') {
            delete_post_meta($post_id, '_arraysubs_auto_downgrade_product');
        }

        $changed = [];

        if ($this->normalizeProductIdArray($old_upgrade) !== $this->normalizeProductIdArray(get_post_meta($post_id, '_arraysubs_upgrade_products', true))) {
            $changed[] = __('upgrade targets', 'arraysubs');
        }

        if ($this->normalizeProductIdArray($old_downgrade) !== $this->normalizeProductIdArray(get_post_meta($post_id, '_arraysubs_downgrade_products', true))) {
            $changed[] = __('downgrade targets', 'arraysubs');
        }

        if ($this->normalizeProductIdArray($old_crossgrade) !== $this->normalizeProductIdArray(get_post_meta($post_id, '_arraysubs_crossgrade_products', true))) {
            $changed[] = __('crossgrade targets', 'arraysubs');
        }

        if ((string) $old_auto_target !== (string) get_post_meta($post_id, '_arraysubs_auto_downgrade_product', true)) {
            $changed[] = __('auto-downgrade target', 'arraysubs');
        }

        if (!empty($changed) && function_exists('arraysubs_add_system_global_note')) {
            $product = wc_get_product($post_id);
            $product_name = $product ? arraysubs_get_subscription_product_name($product) : '#' . $post_id;

            arraysubs_add_system_global_note(
                sprintf(
                    /* translators: 1: product name, 2: changed plan switching field labels. */
                    __('Product settings updated for %1$s: %2$s.', 'arraysubs'),
                    esc_html($product_name),
                    esc_html(implode(', ', $changed))
                ),
                'private',
                'product'
            );
        }
        // phpcs:enable
    }

    /**
     * Add switching fields to product variations
     *
     * @param int      $loop           Variation loop index
     * @param array    $variation_data Variation data
     * @param \WP_Post $variation      Variation post object
     */
    public function addVariationSwitchingFields(int $loop, array $variation_data, \WP_Post $variation): void
    {
        // Check if this variation is a subscription
        $is_subscription = get_post_meta($variation->ID, '_is_subscription', true) === 'yes';

        $upgrade_products = get_post_meta($variation->ID, '_arraysubs_upgrade_products', true) ?: [];
        $downgrade_products = get_post_meta($variation->ID, '_arraysubs_downgrade_products', true) ?: [];
        $crossgrade_products = get_post_meta($variation->ID, '_arraysubs_crossgrade_products', true) ?: [];

        $auto_downgrade_product = absint(get_post_meta($variation->ID, '_arraysubs_auto_downgrade_product', true));

        // Ensure we have arrays
        $upgrade_products = is_array($upgrade_products) ? $upgrade_products : [];
        $downgrade_products = is_array($downgrade_products) ? $downgrade_products : [];
        $crossgrade_products = is_array($crossgrade_products) ? $crossgrade_products : [];

        $upgrade_products = AdminProductSearch::filterEligibleTargetIds(
            $variation->ID,
            $upgrade_products,
            'upgrade'
        );
        $downgrade_products = AdminProductSearch::filterEligibleTargetIds(
            $variation->ID,
            $downgrade_products,
            'downgrade'
        );
        $crossgrade_products = AdminProductSearch::filterEligibleTargetIds(
            $variation->ID,
            $crossgrade_products,
            'crossgrade'
        );
        if (!AdminProductSearch::isEligibleTarget($variation->ID, $auto_downgrade_product, 'downgrade')) {
            $auto_downgrade_product = 0;
        }

    ?>
        <div class="arraysubs-variation-switching" style="<?php echo $is_subscription ? '' : 'display:none;'; ?>">
            <p class="form-row form-row-full">
                <strong><?php esc_html_e('Plan Switching', 'arraysubs'); ?></strong>
            </p>

            <?php $this->renderSwitchingRateGuide($variation->ID, true); ?>

            <p class="form-row form-row-full">
                <label for="arraysubs_upgrade_products_<?php echo esc_attr($loop); ?>">
                    <?php esc_html_e('Upgrade to', 'arraysubs'); ?>
                </label>
                <select
                    id="arraysubs_upgrade_products_<?php echo esc_attr($loop); ?>"
                    name="arraysubs_variation_upgrade_products[<?php echo esc_attr($loop); ?>][]"
                    class="wc-product-search"
                    multiple="multiple"
                    style="width: 100%;"
                    data-placeholder="<?php esc_attr_e('Search for products...', 'arraysubs'); ?>"
                    data-action="arraysubs_json_search_upgrade_products"
                    data-exclude="<?php echo intval($variation->ID); ?>">
                    <?php
                    foreach ($upgrade_products as $product_id) {
                        $product = wc_get_product($product_id);
                        if ($product) {
                            echo '<option value="' . esc_attr($product_id) . '" selected="selected">' . esc_html(wp_strip_all_tags($product->get_formatted_name())) . '</option>';
                        }
                    }
                    ?>
                </select>
                <?php $this->renderVariationFieldDescription(__('Select products that customers can upgrade to. Upgrades are higher-priced plans. A prorated order is created for the price difference.', 'arraysubs')); ?>
            </p>

            <p class="form-row form-row-full">
                <label for="arraysubs_downgrade_products_<?php echo esc_attr($loop); ?>">
                    <?php esc_html_e('Downgrade to', 'arraysubs'); ?>
                </label>
                <select
                    id="arraysubs_downgrade_products_<?php echo esc_attr($loop); ?>"
                    name="arraysubs_variation_downgrade_products[<?php echo esc_attr($loop); ?>][]"
                    class="wc-product-search"
                    multiple="multiple"
                    style="width: 100%;"
                    data-placeholder="<?php esc_attr_e('Search for products...', 'arraysubs'); ?>"
                    data-action="arraysubs_json_search_downgrade_products"
                    data-exclude="<?php echo intval($variation->ID); ?>">
                    <?php
                    foreach ($downgrade_products as $product_id) {
                        $product = wc_get_product($product_id);
                        if ($product) {
                            echo '<option value="' . esc_attr($product_id) . '" selected="selected">' . esc_html(wp_strip_all_tags($product->get_formatted_name())) . '</option>';
                        }
                    }
                    ?>
                </select>
                <?php $this->renderVariationFieldDescription(__('Select products that customers can downgrade to. Downgrades are lower-priced plans. The customer may receive store credit for the remaining balance.', 'arraysubs')); ?>
            </p>

            <p class="form-row form-row-full">
                <label for="arraysubs_crossgrade_products_<?php echo esc_attr($loop); ?>">
                    <?php esc_html_e('Crossgrade to', 'arraysubs'); ?>
                </label>
                <select
                    id="arraysubs_crossgrade_products_<?php echo esc_attr($loop); ?>"
                    name="arraysubs_variation_crossgrade_products[<?php echo esc_attr($loop); ?>][]"
                    class="wc-product-search"
                    multiple="multiple"
                    style="width: 100%;"
                    data-placeholder="<?php esc_attr_e('Search for products...', 'arraysubs'); ?>"
                    data-action="arraysubs_json_search_crossgrade_products"
                    data-exclude="<?php echo intval($variation->ID); ?>">
                    <?php
                    foreach ($crossgrade_products as $product_id) {
                        $product = wc_get_product($product_id);
                        if ($product) {
                            echo '<option value="' . esc_attr($product_id) . '" selected="selected">' . esc_html(wp_strip_all_tags($product->get_formatted_name())) . '</option>';
                        }
                    }
                    ?>
                </select>
                <?php $this->renderVariationFieldDescription(__('Select products that customers can crossgrade to. Crossgrades are lateral switches between plans of similar value. No proration or credit is applied.', 'arraysubs')); ?>
            </p>

            <p class="form-row form-row-full">
                <label for="arraysubs_auto_downgrade_product_<?php echo esc_attr($loop); ?>">
                    <?php esc_html_e('Auto-downgrade to', 'arraysubs'); ?>
                </label>
                <select
                    id="arraysubs_auto_downgrade_product_<?php echo esc_attr($loop); ?>"
                    name="arraysubs_variation_auto_downgrade_product[<?php echo esc_attr($loop); ?>]"
                    class="wc-product-search"
                    style="width: 100%;"
                    data-placeholder="<?php esc_attr_e('Search for a product...', 'arraysubs'); ?>"
                    data-action="arraysubs_json_search_downgrade_products"
                    data-exclude="<?php echo intval($variation->ID); ?>">
                    <?php
                    if ($auto_downgrade_product) {
                        $product = wc_get_product($auto_downgrade_product);
                        if ($product) {
                            echo '<option value="' . esc_attr($auto_downgrade_product) . '" selected="selected">' . esc_html(wp_strip_all_tags($product->get_formatted_name())) . '</option>';
                        }
                    }
                    ?>
                </select>
                <?php $this->renderVariationFieldDescription(__('Automatically switch to this product when the subscription expires, is cancelled or ends its free trial. Use a cheaper paid plan: subscription products need a price above zero. Timing is controlled in Settings → Plan Switching.', 'arraysubs')); ?>
            </p>
        </div>
<?php
    }

    /**
     * Explain the saved daily-rate boundaries used by plan switching.
     *
     * @param int  $source_product_id Source product or variation ID.
     * @param bool $is_variation      Whether the guide is inside a variation.
     */
    private function renderSwitchingRateGuide(int $source_product_id, bool $is_variation = false): void
    {
        $thresholds = ProrationCalculator::getSwitchTypeThresholds($source_product_id);
        $wrapper_classes = 'arraysubs-switch-rate-guide notice inline notice-info';
        if ($is_variation) {
            $wrapper_classes .= ' arraysubs-switch-rate-guide--variation';
        }

        $daily_rate = $this->formatSwitchingDailyRate($thresholds['daily_rate']);
        $downgrade_max = $this->formatSwitchingDailyRate($thresholds['downgrade_max']);
        $crossgrade_min = $this->formatSwitchingDailyRate($thresholds['crossgrade_min']);
        $crossgrade_max = $this->formatSwitchingDailyRate($thresholds['crossgrade_max']);
        $upgrade_min = $this->formatSwitchingDailyRate($thresholds['upgrade_min']);
        ?>
        <div class="<?php echo esc_attr($wrapper_classes); ?>">
            <p class="arraysubs-switch-rate-guide__title">
                <strong><?php esc_html_e('How switch targets are classified', 'arraysubs'); ?></strong>
            </p>
            <p>
                <?php
                printf(
                    /* translators: %s: normalized daily price. */
                    esc_html__('Based on its saved terms, this plan costs %s per day.', 'arraysubs'),
                    esc_html($daily_rate)
                );
                ?>
            </p>
            <ul>
                <li>
                    <strong><?php esc_html_e('Upgrade:', 'arraysubs'); ?></strong>
                    <?php
                    printf(
                        /* translators: %s: upper daily-price boundary. */
                        esc_html__('target costs more than approximately %s per day.', 'arraysubs'),
                        esc_html($upgrade_min)
                    );
                    ?>
                </li>
                <li>
                    <strong><?php esc_html_e('Downgrade:', 'arraysubs'); ?></strong>
                    <?php
                    printf(
                        /* translators: %s: lower daily-price boundary. */
                        esc_html__('target costs less than approximately %s per day.', 'arraysubs'),
                        esc_html($downgrade_max)
                    );
                    ?>
                </li>
                <li>
                    <strong><?php esc_html_e('Crossgrade:', 'arraysubs'); ?></strong>
                    <?php
                    printf(
                        /* translators: 1: lower daily-price boundary, 2: upper daily-price boundary, 3: tolerance percentage. */
                        esc_html__('target costs from %1$s through %2$s per day (%3$d%% tolerance).', 'arraysubs'),
                        esc_html($crossgrade_min),
                        esc_html($crossgrade_max),
                        absint($thresholds['tolerance_percent'])
                    );
                    ?>
                </li>
            </ul>
            <p class="arraysubs-switch-rate-guide__note">
                <?php esc_html_e('Each selector shows only published, in-stock ArraySubs subscription products in its matching price range. Save price or billing-schedule changes before searching so these values stay aligned.', 'arraysubs'); ?>
            </p>
        </div>
        <?php
    }

    /**
     * Format a normalized daily rate without WooCommerce price markup.
     *
     * @param float $daily_rate Normalized daily rate.
     * @return string
     */
    private function formatSwitchingDailyRate(float $daily_rate): string
    {
        return html_entity_decode(
            wp_strip_all_tags(wc_price($daily_rate)),
            ENT_QUOTES,
            get_bloginfo('charset') ?: 'UTF-8'
        );
    }

    /**
     * Render block help text under a simple product field.
     *
     * @param string $description Help text.
     */
    private function renderSimpleFieldDescription(string $description): void
    {
        printf(
            '<span class="description arraysubs-custom-helptext">%s</span>',
            esc_html($description)
        );
    }

    /**
     * Render block help text under a variation field.
     *
     * @param string $description Help text.
     */
    private function renderVariationFieldDescription(string $description): void
    {
        printf(
            '<span class="description arraysubs-custom-helptext">%s</span>',
            esc_html($description)
        );
    }

    /**
     * Save variation switching fields
     *
     * @param int $variation_id Variation ID
     * @param int $loop         Loop index
     */
    public function saveVariationSwitchingFields(int $variation_id, int $loop): void
    {
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- Nonce verified by WooCommerce
        $old_upgrade     = get_post_meta($variation_id, '_arraysubs_upgrade_products', true);
        $old_downgrade   = get_post_meta($variation_id, '_arraysubs_downgrade_products', true);
        $old_crossgrade  = get_post_meta($variation_id, '_arraysubs_crossgrade_products', true);
        $old_auto_target = get_post_meta($variation_id, '_arraysubs_auto_downgrade_product', true);

        if (isset($_POST['arraysubs_variation_upgrade_products'][$loop])) {
            $upgrade_products = AdminProductSearch::filterEligibleTargetIds(
                $variation_id,
                (array) wp_unslash($_POST['arraysubs_variation_upgrade_products'][$loop]),
                'upgrade'
            );
            update_post_meta($variation_id, '_arraysubs_upgrade_products', $upgrade_products);
        } else {
            delete_post_meta($variation_id, '_arraysubs_upgrade_products');
        }

        if (isset($_POST['arraysubs_variation_downgrade_products'][$loop])) {
            $downgrade_products = AdminProductSearch::filterEligibleTargetIds(
                $variation_id,
                (array) wp_unslash($_POST['arraysubs_variation_downgrade_products'][$loop]),
                'downgrade'
            );
            update_post_meta($variation_id, '_arraysubs_downgrade_products', $downgrade_products);
        } else {
            delete_post_meta($variation_id, '_arraysubs_downgrade_products');
        }

        if (isset($_POST['arraysubs_variation_crossgrade_products'][$loop])) {
            $crossgrade_products = AdminProductSearch::filterEligibleTargetIds(
                $variation_id,
                (array) wp_unslash($_POST['arraysubs_variation_crossgrade_products'][$loop]),
                'crossgrade'
            );
            update_post_meta($variation_id, '_arraysubs_crossgrade_products', $crossgrade_products);
        } else {
            delete_post_meta($variation_id, '_arraysubs_crossgrade_products');
        }

        if (isset($_POST['arraysubs_variation_auto_downgrade_product'][$loop])) {
            $auto_downgrade = absint($_POST['arraysubs_variation_auto_downgrade_product'][$loop]);
            if (AdminProductSearch::isEligibleTarget($variation_id, $auto_downgrade, 'downgrade')) {
                update_post_meta($variation_id, '_arraysubs_auto_downgrade_product', $auto_downgrade);
            } else {
                delete_post_meta($variation_id, '_arraysubs_auto_downgrade_product');
            }
        } else {
            delete_post_meta($variation_id, '_arraysubs_auto_downgrade_product');
        }

        $changed = [];

        if ($this->normalizeProductIdArray($old_upgrade) !== $this->normalizeProductIdArray(get_post_meta($variation_id, '_arraysubs_upgrade_products', true))) {
            $changed[] = __('upgrade targets', 'arraysubs');
        }

        if ($this->normalizeProductIdArray($old_downgrade) !== $this->normalizeProductIdArray(get_post_meta($variation_id, '_arraysubs_downgrade_products', true))) {
            $changed[] = __('downgrade targets', 'arraysubs');
        }

        if ($this->normalizeProductIdArray($old_crossgrade) !== $this->normalizeProductIdArray(get_post_meta($variation_id, '_arraysubs_crossgrade_products', true))) {
            $changed[] = __('crossgrade targets', 'arraysubs');
        }

        if ((string) $old_auto_target !== (string) get_post_meta($variation_id, '_arraysubs_auto_downgrade_product', true)) {
            $changed[] = __('auto-downgrade target', 'arraysubs');
        }

        if (!empty($changed) && function_exists('arraysubs_add_system_global_note')) {
            $product = wc_get_product($variation_id);
            $product_name = $product ? arraysubs_get_subscription_product_name($product) : '#' . $variation_id;

            arraysubs_add_system_global_note(
                sprintf(
                    /* translators: 1: variation name, 2: changed plan switching field labels. */
                    __('Product settings updated for variation %1$s: %2$s.', 'arraysubs'),
                    esc_html($product_name),
                    esc_html(implode(', ', $changed))
                ),
                'private',
                'product'
            );
        }
        // phpcs:enable
    }

    /**
     * Normalize a stored product ID collection for comparisons.
     *
     * @param mixed $value Raw stored value.
     * @return int[]
     */
    private function normalizeProductIdArray($value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $value = array_map('absint', $value);
        $value = array_values(array_filter($value));
        sort($value);

        return $value;
    }

    /**
     * Handle plan switch completion
     *
     * @param int    $subscription_id  Subscription ID
     * @param int    $old_product_id   Old product ID
     * @param int    $new_product_id   New product ID
     * @param string $switch_type      'upgrade', 'downgrade', or 'crossgrade'.
     * @param array  $context          Optional contract-keyed completion context.
     */
    public function onPlanSwitchCompleted(
        int $subscription_id,
        int $old_product_id,
        int $new_product_id,
        string $switch_type,
        array $context = []
    ): void
    {
        if ($switch_type === 'auto_downgrade') {
            return;
        }

        // Store plan switch history
        $switch_history = get_post_meta($subscription_id, '_plan_switch_history', true) ?: [];

        $contract_key = sanitize_text_field((string) ($context['contract_key'] ?? ''));
        $history_exists = (
            $contract_key !== ''
            && array_filter(
                $switch_history,
                static fn($entry): bool => is_array($entry)
                    && hash_equals($contract_key, (string) ($entry['contract_key'] ?? ''))
            )
        );

        $history_entry = [
            'date' => $contract_key !== '' && !empty($context['event_time'])
                ? sanitize_text_field((string) $context['event_time'])
                : current_time('mysql', true),
            'old_product_id' => $old_product_id,
            'new_product_id' => $new_product_id,
            'type' => $switch_type,
        ];

        if ($contract_key !== '') {
            $history_entry['contract_key'] = $contract_key;
        }

        if (!$history_exists) {
            $switch_history[] = $history_entry;
            update_post_meta($subscription_id, '_plan_switch_history', $switch_history);
        }

        // Add subscription note
        if (function_exists('arraysubs_add_subscription_note')) {
            $old_product = wc_get_product($old_product_id);
            $new_product = wc_get_product($new_product_id);

            $note = sprintf(
                /* translators: 1: switch type, 2: old product name, 3: new product name */
                __('Plan %1$s: %2$s → %3$s', 'arraysubs'),
                $switch_type,
                $old_product ? arraysubs_get_subscription_product_name($old_product) : '#' . $old_product_id,
                $new_product ? arraysubs_get_subscription_product_name($new_product) : '#' . $new_product_id
            );

            $event_type = $contract_key !== ''
                ? 'plan_switch_' . substr($contract_key, 0, 32)
                : '';
            if ($event_type === '' || !$this->hasPlanSwitchNote($subscription_id, $event_type)) {
                arraysubs_add_subscription_note(
                    $subscription_id,
                    $note,
                    'private',
                    0,
                    [],
                    'subscription',
                    $event_type
                );
            }
        }

        // Fire action for email notifications
        if (!$history_exists) {
            do_action('arraysubs_send_plan_switch_email', $subscription_id, $switch_type, $old_product_id, $new_product_id);
        }
    }

    /**
     * Check for a contract-keyed plan-switch note.
     *
     * @param int    $subscription_id Subscription ID.
     * @param string $event_type      Exact event type.
     * @return bool
     */
    private function hasPlanSwitchNote(int $subscription_id, string $event_type): bool
    {
        return !empty(get_posts([
            'post_type' => 'arraysubs_sub_note',
            'post_status' => 'publish',
            'posts_per_page' => 1,
            'fields' => 'ids',
            'meta_query' => [
                [
                    'key' => '_subscription_id',
                    'value' => $subscription_id,
                    'compare' => '=',
                    'type' => 'NUMERIC',
                ],
                [
                    'key' => '_event_type',
                    'value' => sanitize_key($event_type),
                    'compare' => '=',
                ],
            ],
        ]));
    }

    /**
     * Limit the gateways a plan-switch order can be paid with.
     *
     * An automatically billed subscription sees only the exact payment method
     * its signed contract names. This prevents WooCommerce's pay-order handler
     * from saving an alternate gateway onto the order before the provider
     * adapter runs its precharge contract validation. A manually billed
     * subscription sees every offered gateway except those that would start
     * their own recurring agreement.
     *
     * @param array $gateways Available WooCommerce gateways.
     * @return array
     */
    public function restrictProrationOrderGateway(array $gateways): array
    {
        $order_id = absint(get_query_var('order-pay'));

        if ($order_id <= 0) {
            return $gateways;
        }

        $order = wc_get_order($order_id);
        if (
            !$order instanceof \WC_Order
            || (string) $order->get_meta('_arraysubs_order_type', true) !== 'plan_switch'
        ) {
            return $gateways;
        }

        $contract = PlanManager::getProrationOrderContract($order);
        if (is_wp_error($contract)) {
            return [];
        }

        if (empty($contract['payment_method_locked'])) {
            return array_filter(
                $gateways,
                static fn($gateway_id): bool => !PlanManager::paymentMethodOwnsBillingClock((string) $gateway_id),
                ARRAY_FILTER_USE_KEY
            );
        }

        $payment_method = sanitize_key((string) ($contract['payment_method'] ?? ''));
        if ($payment_method === '' || !isset($gateways[$payment_method])) {
            return [];
        }

        return [$payment_method => $gateways[$payment_method]];
    }

    /**
     * Validate and lock a signed order before any WooCommerce gateway may charge.
     *
     * This covers ordinary WooCommerce gateways that do not know about the
     * ArraySubs provider adapter. WooCommerce checks accumulated error notices
     * immediately before process_payment(), so a validation failure blocks the
     * charge. Successful redirects exit before its after-pay hook; PlanManager's
     * shutdown cleanup releases the retained lock on that path.
     *
     * @param \WC_Order $order Candidate pay-order object.
     * @return void
     */
    public function beginProrationOrderPayAction($order): void
    {
        if (
            !$order instanceof \WC_Order
            || (string) $order->get_meta('_arraysubs_order_type', true) !== 'plan_switch'
        ) {
            return;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the pay-order nonce before firing this hook.
        $payment_method = isset($_POST['payment_method'])
            ? sanitize_key(wp_unslash($_POST['payment_method']))
            : sanitize_key((string) $order->get_payment_method());

        // WooCommerce fires this hook before it initializes the payment
        // gateway registry. Provider-owned approval callbacks are registered
        // by their gateway constructors, so load that registry before the
        // signed contract is evaluated. WooCommerce performs the same lookup
        // later in this request before it calls process_payment().
        if (function_exists('WC') && WC()) {
            WC()->payment_gateways();
        }

        $result = PlanManager::beginProrationOrderPayment($order, $payment_method);

        if (is_wp_error($result)) {
            wc_add_notice($result->get_error_message(), 'error');
        }
    }

    /**
     * Release the core pay-action lock after a failed/non-redirect payment run.
     *
     * @param \WC_Order $order Candidate pay-order object.
     * @return void
     */
    public function endProrationOrderPayAction($order): void
    {
        if (
            $order instanceof \WC_Order
            && (string) $order->get_meta('_arraysubs_order_type', true) === 'plan_switch'
        ) {
            PlanManager::endProrationOrderPayment($order);
        }
    }

    /**
     * Preserve unresolved Paddle checkout recovery when Pro cannot do so.
     *
     * This callback performs no provider or subscription mutation. It reloads
     * and authenticates the exact signed order, verifies its pending claim and
     * stored Paddle transaction, then schedules attempt + 1 for the next day
     * only if Pro did not already schedule that exact action during this run.
     *
     * @param int    $subscription_id Subscription ID.
     * @param int    $order_id        Plan-switch order ID.
     * @param string $transaction_id  Exact Paddle transaction ID.
     * @param int    $attempt         Completed recovery attempt.
     * @return void
     */
    public function preservePaddlePlanSwitchRecovery(
        int $subscription_id,
        int $order_id,
        string $transaction_id,
        int $attempt
    ): void {
        $transaction_id = sanitize_text_field($transaction_id);
        if (
            $subscription_id <= 0
            || $order_id <= 0
            || $attempt < 0
            || 1 !== preg_match('/^txn_[A-Za-z0-9_-]+$/D', $transaction_id)
        ) {
            return;
        }

        $order = wc_get_order($order_id);
        $pending_compensation = $order instanceof \WC_Order
            ? $order->get_meta('_arraysubs_switch_compensation_pending', true)
            : null;
        $has_pending_compensation = is_array($pending_compensation);
        $pending_accounting = $order instanceof \WC_Order
            ? $order->get_meta('_arraysubs_switch_accounting_refund_pending', true)
            : null;
        $has_pending_accounting = is_array($pending_accounting);
        $completed_accounting = $order instanceof \WC_Order
            ? $order->get_meta('_arraysubs_switch_accounting_refund', true)
            : null;
        $provider_refund_status = $order instanceof \WC_Order
            ? sanitize_key((string) $order->get_meta(
                '_paddle_plan_switch_refund_status',
                true
            ))
            : '';
        $processed_switch = $order instanceof \WC_Order
            && PlanManager::isProrationOrderFinalized($order);
        $approved_refund_unresolved = 'approved' === $provider_refund_status
            && !is_array($completed_accounting);
        if (
            !$order instanceof \WC_Order
            || $order->has_status('cancelled')
            || (
                $order->has_status('refunded')
                && !$has_pending_compensation
                && !$has_pending_accounting
                && !$approved_refund_unresolved
            )
            || ($processed_switch && !$has_pending_accounting && !$approved_refund_unresolved)
            || $order->get_meta('_arraysubs_switch_compensated', true) !== ''
            || (
                $pending_compensation !== ''
                && !$has_pending_compensation
            )
            || (
                $pending_accounting !== ''
                && !$has_pending_accounting
            )
        ) {
            return;
        }

        // Subscription status may legitimately move to cancelled/expired after
        // the remote checkout was created. The signed order, exact pending
        // claim, transaction binding, and terminal order guards above remain
        // authoritative for keeping provider recovery alive.
        $contract = PlanManager::getProrationOrderContract(
            $order,
            false,
            false,
            $has_pending_compensation
                || $has_pending_accounting
                || $order->has_status('refunded')
        );
        if (
            is_wp_error($contract)
            || absint($contract['subscription_id'] ?? 0) !== $subscription_id
            || sanitize_key((string) ($contract['billing_gateway'] ?? '')) !== 'arraysubs_paddle'
            || (
                !$processed_switch
                && absint(get_post_meta(
                    $subscription_id,
                    '_arraysubs_pending_plan_switch_order_id',
                    true
                )) !== $order_id
            )
            || !hash_equals($transaction_id, trim((string) $order->get_meta('_paddle_transaction_id', true)))
            || (
                $has_pending_compensation
                && (
                    absint($pending_compensation['subscription_id'] ?? 0) !== $subscription_id
                    || 1 !== preg_match('/^[a-f0-9]{64}$/D', (string) ($pending_compensation['contract_key'] ?? ''))
                    || !hash_equals(
                        $transaction_id,
                        sanitize_text_field((string) ($pending_compensation['transaction_id'] ?? ''))
                    )
                    || sanitize_text_field((string) ($pending_compensation['provider_refund_id'] ?? '')) === ''
                )
            )
            || (
                $has_pending_accounting
                && (
                    absint($pending_accounting['subscription_id'] ?? 0) !== $subscription_id
                    || 1 !== preg_match('/^[a-f0-9]{64}$/D', (string) ($pending_accounting['contract_key'] ?? ''))
                    || !hash_equals(
                        $transaction_id,
                        sanitize_text_field((string) ($pending_accounting['transaction_id'] ?? ''))
                    )
                    || sanitize_text_field((string) ($pending_accounting['provider_refund_id'] ?? '')) === ''
                )
            )
        ) {
            return;
        }

        $next_attempt = min(1000000, $attempt + 1);
        $args = [$subscription_id, $order_id, $transaction_id, $next_attempt];
        if (!ActionScheduler::isAvailable()) {
            $this->recordPaddleRecoveryScheduleFailure(
                $order,
                $args,
                'scheduler_unavailable'
            );
            return;
        }

        if (ActionScheduler::isScheduled(
            ActionScheduler::HOOK_EXPIRE_PADDLE_PLAN_SWITCH_CHECKOUT,
            $args,
            ActionScheduler::GROUP_GATEWAY
        )) {
            $this->clearPaddleRecoveryScheduleFailure($order);
            return;
        }

        $failure_reason = 'schedule_not_persisted';
        try {
            ActionScheduler::scheduleIfNotExists(
                ActionScheduler::HOOK_EXPIRE_PADDLE_PLAN_SWITCH_CHECKOUT,
                time() + DAY_IN_SECONDS,
                $args,
                ActionScheduler::GROUP_GATEWAY
            );
        } catch (\Throwable $throwable) {
            $failure_reason = 'schedule_exception_' . sanitize_key(get_class($throwable));
        }

        if (ActionScheduler::isScheduled(
            ActionScheduler::HOOK_EXPIRE_PADDLE_PLAN_SWITCH_CHECKOUT,
            $args,
            ActionScheduler::GROUP_GATEWAY
        )) {
            $this->clearPaddleRecoveryScheduleFailure($order);
            return;
        }

        // Pro's recurring sweep remains the durability backstop. Persist and
        // log this exact failed handoff so an operator and that sweep can find
        // the unresolved remote checkout even though this one-shot action was
        // not stored.
        $this->recordPaddleRecoveryScheduleFailure($order, $args, $failure_reason);
    }

    /**
     * Persist and log a failed Paddle recovery scheduling handoff.
     *
     * @param \WC_Order $order  Exact signed plan-switch order.
     * @param array     $args   Exact next recovery arguments.
     * @param string    $reason Machine-readable failure reason.
     * @return void
     */
    private function recordPaddleRecoveryScheduleFailure(
        \WC_Order $order,
        array $args,
        string $reason
    ): void {
        $reason = sanitize_key($reason);

        try {
            $order->update_meta_data(
                '_arraysubs_paddle_plan_switch_recovery_schedule_failure',
                [
                    'subscription_id' => absint($args[0] ?? 0),
                    'order_id' => absint($args[1] ?? 0),
                    'transaction_id' => sanitize_text_field((string) ($args[2] ?? '')),
                    'attempt' => absint($args[3] ?? 0),
                    'reason' => $reason,
                    'observed_at' => current_time('mysql', true),
                ]
            );
            $order->save();
        } catch (\Throwable) {
            // Logging below is the secondary observation path when order-meta
            // persistence itself is unavailable.
        }

        if (!function_exists('wc_get_logger')) {
            return;
        }

        try {
            wc_get_logger()->error(
                sprintf(
                    'Paddle plan-switch recovery could not be scheduled for subscription #%1$d, order #%2$d, attempt %3$d (%4$s).',
                    absint($args[0] ?? 0),
                    absint($args[1] ?? 0),
                    absint($args[3] ?? 0),
                    $reason
                ),
                ['source' => 'arraysubs-plan-switching']
            );
        } catch (\Throwable) {
            // Recovery scheduling must not fail because logging is unavailable.
        }
    }

    /**
     * Clear a previously observed scheduling failure after durable recovery.
     *
     * @param \WC_Order $order Exact signed plan-switch order.
     * @return void
     */
    private function clearPaddleRecoveryScheduleFailure(\WC_Order $order): void
    {
        if (!$order->meta_exists('_arraysubs_paddle_plan_switch_recovery_schedule_failure')) {
            return;
        }

        try {
            $order->delete_meta_data('_arraysubs_paddle_plan_switch_recovery_schedule_failure');
            $order->save();
        } catch (\Throwable) {
            // A stale observation marker is safe; the signed order and exact
            // scheduled action remain authoritative for recovery processing.
        }
    }

    /**
     * Handle proration order payment to finalize plan switch
     *
     * @param int $order_id Order ID
     */
    public function onProrationOrderPaid(int $order_id): void
    {
        $order_id = absint($order_id);
        if ($order_id <= 0) {
            return;
        }

        // Keep unrelated paid orders off the lock path. Every authoritative
        // decision is repeated from a direct data-store read after locking.
        $candidate = wc_get_order($order_id);
        if (
            !$candidate instanceof \WC_Order
            || (string) $candidate->get_meta('_arraysubs_order_type', true) !== 'plan_switch'
        ) {
            return;
        }

        $order = $this->reloadProrationOrder($order_id);
        if (
            !$order instanceof \WC_Order
            || (string) $order->get_meta('_arraysubs_order_type', true) !== 'plan_switch'
            || !PlanManager::isProrationOrderReadyForFinalization($order)
        ) {
            return;
        }

        if (PlanManager::isProrationOrderFinalized($order)) {
            if ($this->acquireProrationOrderFinalizationLock($order_id)) {
                try {
                    $this->clearProrationOrderFinalizationRetry($order);
                    $order = $this->reloadProrationOrder($order_id);
                    if ($order instanceof \WC_Order && $order->meta_exists('_arraysubs_switch_last_error')) {
                        $order->delete_meta_data('_arraysubs_switch_last_error');
                        $order->save();
                    }
                } finally {
                    $this->releaseProrationOrderFinalizationLock($order_id);
                }
            }
            return;
        }

        $result = $this->runProrationOrderFinalizer($order);

        // Finalization owns the complete refund -> subscription -> payment
        // scope. Retry bookkeeping needs only the order-payment lock after that
        // scope has been released.
        if (!$this->acquireProrationOrderFinalizationLock($order_id)) {
            // The paid, unprocessed order itself is the durable outbox row. The
            // recurring sweep scans orders that never reached retry metadata.
            return;
        }

        try {
            $order = $this->reloadProrationOrder($order_id);
            if (!$order instanceof \WC_Order) {
                return;
            }

            if (PlanManager::isProrationOrderFinalized($order)) {
                $this->clearProrationOrderFinalizationRetry($order);
                $order = $this->reloadProrationOrder($order_id);
                if ($order instanceof \WC_Order && $order->meta_exists('_arraysubs_switch_last_error')) {
                    $order->delete_meta_data('_arraysubs_switch_last_error');
                    $order->save();
                }
                return;
            }

            if (is_wp_error($result)) {
                $error_fingerprint = hash(
                    'sha256',
                    $result->get_error_code() . '|' . $result->get_error_message()
                );

                if (!hash_equals((string) $order->get_meta('_arraysubs_switch_last_error'), $error_fingerprint)) {
                    $order->update_meta_data('_arraysubs_switch_last_error', $error_fingerprint);
                    $order->save();
                    $order->add_order_note(sprintf(
                        /* translators: %s: error message */
                        __('Paid plan switch is awaiting safe finalization: %s', 'arraysubs'),
                        $result->get_error_message()
                    ));
                }

                /**
                 * Fires when a paid proration order remains safely unprocessed.
                 *
                 * @param int       $order_id Order ID.
                 * @param \WP_Error $result   Finalization error.
                 */
                do_action('arraysubs_plan_switch_order_finalize_failed', $order_id, $result);
                $this->scheduleProrationOrderFinalizationRetry($order_id, $result, 1);
                return;
            }

            $this->clearProrationOrderFinalizationRetry($order);
            $order = $this->reloadProrationOrder($order_id);
            if (!$order instanceof \WC_Order) {
                return;
            }

            $order->delete_meta_data('_arraysubs_switch_last_error');
            $order->save();
            $order->add_order_note(__('Subscription updated after verified proration payment.', 'arraysubs'));
        } finally {
            $this->releaseProrationOrderFinalizationLock($order_id);
        }
    }

    /**
     * Run the staged finalizer without allowing an extension exception to
     * escape the paid-order hook before recovery is scheduled.
     *
     * @param \WC_Order $order Paid signed plan-switch order.
     * @return bool|\WP_Error Finalization result.
     */
    private function runProrationOrderFinalizer(\WC_Order $order)
    {
        try {
            return PlanManager::finalizeProrationOrder($order);
        } catch (\Throwable $throwable) {
            if (function_exists('wc_get_logger')) {
                try {
                    wc_get_logger()->error(
                        sprintf(
                            'Paid plan-switch finalizer threw for order #%1$d (%2$s).',
                            $order->get_id(),
                            sanitize_key(get_class($throwable))
                        ),
                        ['source' => 'arraysubs-plan-switching']
                    );
                } catch (\Throwable) {
                    // Recovery must not depend on logging availability.
                }
            }

            return new \WP_Error(
                'plan_switch_finalization_exception',
                __('The paid plan switch could not be finalized and will be retried.', 'arraysubs')
            );
        }
    }

    /**
     * Retry local finalization of a paid core-managed plan-switch order.
     *
     * This action never calls a payment gateway. Provider-owned recurring
     * agreements use their authenticated provider recovery flow instead.
     *
     * @param int $order_id Plan-switch order ID.
     * @param int $attempt  Current asynchronous attempt.
     * @return void
     */
    public function retryProrationOrderFinalization(int $order_id, int $attempt): void
    {
        $order_id = absint($order_id);
        $attempt = absint($attempt);
        if (
            $order_id <= 0
            || $attempt < 1
            || $attempt > self::MAX_FINALIZATION_RETRY_ATTEMPTS
        ) {
            return;
        }

        if (!$this->acquireProrationOrderFinalizationLock($order_id)) {
            // The pending retry state and the paid/unprocessed-order sweep are
            // both durable discovery paths after this claimed action exits.
            return;
        }

        $order_lock_owned = true;
        try {
            $order = $this->reloadProrationOrder($order_id);
            if (!$order instanceof \WC_Order) {
                return;
            }

            $state = $order->get_meta(self::FINALIZATION_RETRY_META, true);
            if (
                !is_array($state)
                || ($state['outcome'] ?? '') !== 'pending'
                || absint($state['order_id'] ?? 0) !== $order_id
                || absint($state['scheduled_attempt'] ?? 0) !== $attempt
            ) {
                return;
            }

            if (PlanManager::isProrationOrderFinalized($order)) {
                $this->clearProrationOrderFinalizationRetry($order);
                $order = $this->reloadProrationOrder($order_id);
                if ($order instanceof \WC_Order && $order->meta_exists('_arraysubs_switch_last_error')) {
                    $order->delete_meta_data('_arraysubs_switch_last_error');
                    $order->save();
                }
                return;
            }

            $contract = PlanManager::getProrationOrderContract($order, false, false);
            if (is_wp_error($contract) || !empty($contract['requires_gateway_approval'])) {
                $this->finishProrationOrderFinalizationRetry(
                    $order,
                    'abandoned',
                    is_wp_error($contract) ? $contract->get_error_code() : 'provider_owned_contract'
                );
                return;
            }

            // Never enter the common finalizer while owning only its last lock.
            // It acquires refund -> subscription -> payment as one canonical
            // scope. Release this bookkeeping lock, then reacquire it solely to
            // persist the retry result after finalization returns.
            $this->releaseProrationOrderFinalizationLock($order_id);
            $order_lock_owned = false;
            $result = $this->runProrationOrderFinalizer($order);
            if (!$this->acquireProrationOrderFinalizationLock($order_id)) {
                return;
            }
            $order_lock_owned = true;

            $order = $this->reloadProrationOrder($order_id);
            if (!$order instanceof \WC_Order) {
                return;
            }

            if (is_wp_error($result)) {
                do_action('arraysubs_plan_switch_order_finalize_failed', $order_id, $result);

                if ($attempt >= self::MAX_FINALIZATION_RETRY_ATTEMPTS) {
                    $this->finishProrationOrderFinalizationRetry(
                        $order,
                        'exhausted',
                        $result->get_error_code()
                    );
                    $order->add_order_note(
                        __('Paid plan-switch finalization retries were exhausted. Manual review is required; no payment was retried.', 'arraysubs')
                    );
                    return;
                }

                $this->scheduleProrationOrderFinalizationRetry(
                    $order_id,
                    $result,
                    $attempt + 1
                );
                return;
            }

            $this->clearProrationOrderFinalizationRetry($order);
            $order = $this->reloadProrationOrder($order_id);
            if (!$order instanceof \WC_Order) {
                return;
            }

            $order->delete_meta_data('_arraysubs_switch_last_error');
            $order->save();
            $order->add_order_note(
                __('Subscription updated by the verified paid plan-switch recovery.', 'arraysubs')
            );
        } finally {
            if ($order_lock_owned) {
                $this->releaseProrationOrderFinalizationLock($order_id);
            }
        }
    }

    /**
     * Ensure the recurring outbox-repair sweep exists.
     *
     * @return void
     */
    public function scheduleProrationOrderFinalizationSweep(): void
    {
        ActionScheduler::scheduleRecurring(
            ActionScheduler::HOOK_SWEEP_PLAN_SWITCH_FINALIZATIONS,
            time() + 15 * MINUTE_IN_SECONDS,
            15 * MINUTE_IN_SECONDS,
            [],
            ActionScheduler::GROUP_BILLING
        );
    }

    /**
     * Repair missing exact retry actions for paid core-managed switches.
     *
     * The sweep is bounded and cursor-based so invalid or long-running orders
     * at the front of the result set cannot starve later candidates. It never
     * calls a gateway or finalizes inline.
     *
     * @return void
     */
    public function sweepProrationOrderFinalizations(): void
    {
        if (!ActionScheduler::acquireLock(
            ActionScheduler::HOOK_SWEEP_PLAN_SWITCH_FINALIZATIONS,
            [],
            10 * MINUTE_IN_SECONDS
        )) {
            return;
        }

        try {
            $page = max(1, absint(get_option(self::FINALIZATION_SWEEP_PAGE_OPTION, 1)));
            $query = $this->queryProrationOrderFinalizationCandidates($page);

            if ($page > 1 && empty($query->orders)) {
                $page = 1;
                $query = $this->queryProrationOrderFinalizationCandidates($page);
            }

            foreach ((array) $query->orders as $order_id) {
                $this->repairProrationOrderFinalizationOutbox(absint($order_id));
            }

            $max_pages = max(1, absint($query->max_num_pages ?? 1));
            update_option(
                self::FINALIZATION_SWEEP_PAGE_OPTION,
                $page >= $max_pages ? 1 : $page + 1,
                false
            );
        } finally {
            ActionScheduler::releaseLock(
                ActionScheduler::HOOK_SWEEP_PLAN_SWITCH_FINALIZATIONS,
                []
            );
        }
    }

    /**
     * Query one bounded page of paid finalization outbox rows.
     *
     * The paid order is the first durable outbox record. Do not require retry
     * meta here: PHP can stop after WooCommerce commits payment but before the
     * paid hook writes either its error fingerprint or first retry state.
     *
     * @param int $page One-based result page.
     * @return object WooCommerce paginated order result.
     */
    private function queryProrationOrderFinalizationCandidates(int $page): object
    {
        return wc_get_orders([
            'type' => 'shop_order',
            'status' => [
                'pending',
                'on-hold',
                'processing',
                'completed',
                PlanManager::CREDIT_ONLY_ORDER_STATUS,
            ],
            'limit' => 50,
            'page' => max(1, $page),
            'paginate' => true,
            'return' => 'ids',
            'orderby' => 'ID',
            'order' => 'ASC',
            // The terminal marker is HMAC-authenticated in PHP and therefore
            // cannot be filtered safely by raw SQL meta values. Scan one
            // bounded page of paid switch orders and let the locked repair path
            // reject complete commits or recover torn/forged ones.
            'meta_query' => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Bounded durable outbox repair requires plan-switch order classification.
                [
                    'key' => '_arraysubs_order_type',
                    'value' => 'plan_switch',
                    'compare' => '=',
                ],
            ],
        ]);
    }

    /**
     * Restore one missing exact retry action from a signed paid order.
     *
     * @param int $order_id Candidate order ID.
     * @return void
     */
    private function repairProrationOrderFinalizationOutbox(int $order_id): void
    {
        if ($order_id <= 0 || !$this->acquireProrationOrderFinalizationLock($order_id)) {
            return;
        }

        try {
            $order = $this->reloadProrationOrder($order_id);
            if (
                !$order instanceof \WC_Order
                || PlanManager::isProrationOrderFinalized($order)
                || !PlanManager::isProrationOrderReadyForFinalization($order)
            ) {
                return;
            }

            // Authenticate the complete frozen contract after locking. Provider-
            // owned orders are recovered only by their gateway adapter and must
            // never enter core's local-finalization retry queue.
            $contract = PlanManager::getProrationOrderContract($order, false, false);
            if (is_wp_error($contract) || !empty($contract['requires_gateway_approval'])) {
                return;
            }

            $state = $order->get_meta(self::FINALIZATION_RETRY_META, true);
            if (is_array($state) && in_array(
                sanitize_key((string) ($state['outcome'] ?? '')),
                ['abandoned', 'exhausted'],
                true
            )) {
                return;
            }

            $attempt = 1;
            if (is_array($state)) {
                $attempt = max(
                    1,
                    absint($state['scheduled_attempt'] ?? 0),
                    absint($state['last_attempt'] ?? 0)
                );
            }
            $attempt = min(self::MAX_FINALIZATION_RETRY_ATTEMPTS, $attempt);
            $args = [$order_id, $attempt];

            $has_exact_action = ActionScheduler::isScheduled(
                ActionScheduler::HOOK_RETRY_PLAN_SWITCH_FINALIZATION,
                $args,
                ActionScheduler::GROUP_BILLING
            );
            if (
                $has_exact_action
                && is_array($state)
                && sanitize_key((string) ($state['outcome'] ?? '')) === 'pending'
                && absint($state['scheduled_attempt'] ?? 0) === $attempt
            ) {
                return;
            }

            $error_code = sanitize_key((string) ($state['last_error'] ?? ''));
            if ($error_code === '') {
                $error_code = 'plan_switch_retry_outbox_repair';
            }

            $this->scheduleProrationOrderFinalizationRetry(
                $order_id,
                new \WP_Error(
                    $error_code,
                    __('The paid plan switch is awaiting safe finalization.', 'arraysubs')
                ),
                $attempt
            );
        } finally {
            $this->releaseProrationOrderFinalizationLock($order_id);
        }
    }

    /**
     * Schedule an authenticated local-finalization retry.
     *
     * @param int       $order_id Plan-switch order ID.
     * @param \WP_Error $error    Finalization error.
     * @param int       $attempt  Next asynchronous attempt.
     * @return bool Whether the exact retry is durably scheduled.
     */
    private function scheduleProrationOrderFinalizationRetry(
        int $order_id,
        \WP_Error $error,
        int $attempt
    ): bool {
        if (!$this->ownsProrationOrderFinalizationLock($order_id)) {
            $this->logProrationOrderFinalizationRetryFailure(
                $order_id,
                $attempt,
                'order_lock_not_owned'
            );
            return false;
        }

        $order = $this->reloadProrationOrder($order_id);
        if (
            !$order instanceof \WC_Order
            || $attempt < 1
            || $attempt > self::MAX_FINALIZATION_RETRY_ATTEMPTS
            || PlanManager::isProrationOrderFinalized($order)
            || !PlanManager::isProrationOrderReadyForFinalization($order)
        ) {
            return false;
        }

        $contract = PlanManager::getProrationOrderContract($order, false, false);
        if (is_wp_error($contract) || !empty($contract['requires_gateway_approval'])) {
            return false;
        }

        $existing_state = $order->get_meta(self::FINALIZATION_RETRY_META, true);
        if (is_array($existing_state)) {
            $existing_outcome = sanitize_key((string) ($existing_state['outcome'] ?? ''));
            if (in_array($existing_outcome, ['abandoned', 'exhausted'], true)) {
                return false;
            }

            $attempt = max(
                $attempt,
                absint($existing_state['scheduled_attempt'] ?? 0),
                absint($existing_state['last_attempt'] ?? 0)
            );
            if ($attempt > self::MAX_FINALIZATION_RETRY_ATTEMPTS) {
                return false;
            }
        }

        $args = [$order_id, $attempt];
        $state = [
            'order_id' => $order_id,
            'scheduled_attempt' => $attempt,
            'last_attempt' => $attempt,
            'outcome' => 'pending',
            'last_error' => sanitize_key($error->get_error_code()),
            'updated_at' => current_time('mysql', true),
        ];

        try {
            $order->update_meta_data(self::FINALIZATION_RETRY_META, $state);
            $order->save();
        } catch (\Throwable $throwable) {
            $this->logProrationOrderFinalizationRetryFailure(
                $order_id,
                $attempt,
                'state_persist_exception_' . sanitize_key(get_class($throwable))
            );
            return false;
        }

        $order = $this->reloadProrationOrder($order_id);
        $stored_state = $order instanceof \WC_Order
            ? $order->get_meta(self::FINALIZATION_RETRY_META, true)
            : null;
        if (
            !is_array($stored_state)
            || ($stored_state['outcome'] ?? '') !== 'pending'
            || absint($stored_state['scheduled_attempt'] ?? 0) !== $attempt
        ) {
            $this->logProrationOrderFinalizationRetryFailure(
                $order_id,
                $attempt,
                'state_not_persisted'
            );
            return false;
        }

        if (ActionScheduler::isScheduled(
            ActionScheduler::HOOK_RETRY_PLAN_SWITCH_FINALIZATION,
            $args,
            ActionScheduler::GROUP_BILLING
        )) {
            return true;
        }

        $delay = self::FINALIZATION_RETRY_DELAYS[$attempt] ?? (6 * HOUR_IN_SECONDS);
        try {
            ActionScheduler::scheduleIfNotExists(
                ActionScheduler::HOOK_RETRY_PLAN_SWITCH_FINALIZATION,
                time() + $delay,
                $args,
                ActionScheduler::GROUP_BILLING
            );
        } catch (\Throwable $throwable) {
            $this->finishProrationOrderFinalizationRetry(
                $order,
                'queue_failed',
                'schedule_exception_' . sanitize_key(get_class($throwable))
            );
            $this->logProrationOrderFinalizationRetryFailure(
                $order_id,
                $attempt,
                'schedule_exception_' . sanitize_key(get_class($throwable))
            );
            return false;
        }

        if (ActionScheduler::isScheduled(
            ActionScheduler::HOOK_RETRY_PLAN_SWITCH_FINALIZATION,
            $args,
            ActionScheduler::GROUP_BILLING
        )) {
            return true;
        }

        $this->finishProrationOrderFinalizationRetry(
            $order,
            'queue_failed',
            'schedule_not_persisted'
        );
        $this->logProrationOrderFinalizationRetryFailure(
            $order_id,
            $attempt,
            'schedule_not_persisted'
        );

        return false;
    }

    /**
     * Persist a terminal local-finalization retry outcome.
     *
     * @param \WC_Order $order   Plan-switch order.
     * @param string    $outcome Terminal outcome.
     * @param string    $reason  Machine-readable reason.
     * @return void
     */
    private function finishProrationOrderFinalizationRetry(
        \WC_Order $order,
        string $outcome,
        string $reason
    ): void {
        $order_id = $order->get_id();
        if (!$this->ownsProrationOrderFinalizationLock($order_id)) {
            $this->logProrationOrderFinalizationRetryFailure(
                $order_id,
                0,
                'terminal_order_lock_not_owned'
            );
            return;
        }

        try {
            $order = $this->reloadProrationOrder($order_id);
            if (!$order instanceof \WC_Order) {
                throw new \RuntimeException('The plan-switch order could not be reloaded.');
            }

            $state = $order->get_meta(self::FINALIZATION_RETRY_META, true);
            $state = is_array($state) ? $state : [];
            $state['order_id'] = $order->get_id();
            $state['last_attempt'] = max(
                absint($state['last_attempt'] ?? 0),
                absint($state['scheduled_attempt'] ?? 0)
            );
            $state['scheduled_attempt'] = 0;
            $state['outcome'] = sanitize_key($outcome);
            $state['last_error'] = sanitize_key($reason);
            $state['updated_at'] = current_time('mysql', true);
            $order->update_meta_data(self::FINALIZATION_RETRY_META, $state);
            $order->save();
        } catch (\Throwable $throwable) {
            $this->logProrationOrderFinalizationRetryFailure(
                $order_id,
                0,
                'terminal_state_exception_' . sanitize_key(get_class($throwable))
            );
        }
    }

    /**
     * Remove retry state after verified completion.
     *
     * @param \WC_Order $order Plan-switch order.
     * @return void
     */
    private function clearProrationOrderFinalizationRetry(\WC_Order $order): void
    {
        $order_id = $order->get_id();
        if (!$this->ownsProrationOrderFinalizationLock($order_id)) {
            $this->logProrationOrderFinalizationRetryFailure(
                $order_id,
                0,
                'cleanup_order_lock_not_owned'
            );
            return;
        }

        $order = $this->reloadProrationOrder($order_id);
        if (!$order instanceof \WC_Order) {
            return;
        }

        if (!$order->meta_exists(self::FINALIZATION_RETRY_META)) {
            return;
        }

        try {
            $order->delete_meta_data(self::FINALIZATION_RETRY_META);
            $order->save();
        } catch (\Throwable $throwable) {
            $this->logProrationOrderFinalizationRetryFailure(
                $order->get_id(),
                0,
                'state_cleanup_exception_' . sanitize_key(get_class($throwable))
            );
        }
    }

    /**
     * Acquire the exact order lock shared with gateway payment completion.
     *
     * Provider payment callbacks already own this lock and acquire it
     * reentrantly. Standalone core callbacks use an hour-long lease because a
     * provider pre-finalize filter may perform authenticated remote reads before
     * durable local finalization and retry-state persistence finish.
     *
     * @param int $order_id Plan-switch order ID.
     * @return bool Whether this request owns the lock.
     */
    private function acquireProrationOrderFinalizationLock(int $order_id): bool
    {
        return $order_id > 0 && ActionScheduler::acquireLock(
            ActionScheduler::HOOK_GATEWAY_ORDER_PAYMENT,
            [$order_id],
            HOUR_IN_SECONDS
        );
    }

    /**
     * Confirm and refresh ownership of the exact order-finalization lock.
     *
     * @param int $order_id Plan-switch order ID.
     * @return bool Whether this request still owns the lock.
     */
    private function ownsProrationOrderFinalizationLock(int $order_id): bool
    {
        return $order_id > 0 && ActionScheduler::ownsLock(
            ActionScheduler::HOOK_GATEWAY_ORDER_PAYMENT,
            [$order_id],
            HOUR_IN_SECONDS
        );
    }

    /**
     * Release the exact order-finalization lock.
     *
     * @param int $order_id Plan-switch order ID.
     * @return void
     */
    private function releaseProrationOrderFinalizationLock(int $order_id): void
    {
        if ($order_id <= 0) {
            return;
        }

        ActionScheduler::releaseLock(
            ActionScheduler::HOOK_GATEWAY_ORDER_PAYMENT,
            [$order_id]
        );
    }

    /**
     * Reload an order through its data store after lock acquisition.
     *
     * @param int $order_id Plan-switch order ID.
     * @return \WC_Order|null Fresh order, or null when unavailable.
     */
    private function reloadProrationOrder(int $order_id): ?\WC_Order
    {
        $order = wc_get_order($order_id);
        if (!$order instanceof \WC_Order) {
            return null;
        }

        $order->get_data_store()->read($order);
        $order->read_meta_data(true);

        return $order;
    }

    /**
     * Log a failed retry handoff without storing customer or provider data.
     *
     * @param int    $order_id Order ID.
     * @param int    $attempt  Attempt number.
     * @param string $reason   Machine-readable failure reason.
     * @return void
     */
    private function logProrationOrderFinalizationRetryFailure(
        int $order_id,
        int $attempt,
        string $reason
    ): void {
        if (!function_exists('wc_get_logger')) {
            return;
        }

        try {
            wc_get_logger()->error(
                sprintf(
                    'Paid plan-switch finalization retry could not be scheduled for order #%1$d, attempt %2$d (%3$s).',
                    $order_id,
                    $attempt,
                    sanitize_key($reason)
                ),
                ['source' => 'arraysubs-plan-switching']
            );
        } catch (\Throwable) {
            // Retry safety must not depend on logging availability.
        }
    }

    /**
     * Track product changes made via API update
     *
     * @param int   $subscription_id Subscription ID
     * @param array $updates         Update data
     */
    public function trackProductChange(int $subscription_id, array $updates): void
    {
        // Check if product was changed
        if (!isset($updates['product_id']) && !isset($updates['variation_id'])) {
            return;
        }

        // Get old product info from subscription
        $old_product_id = get_post_meta($subscription_id, '_product_id', true);
        $old_variation_id = get_post_meta($subscription_id, '_variation_id', true);

        // Determine old and new products
        $old_item_id = $old_variation_id ?: $old_product_id;
        $new_item_id = ($updates['variation_id'] ?? 0) ?: ($updates['product_id'] ?? 0);

        // Skip if no change
        if (absint($old_item_id) === absint($new_item_id)) {
            return;
        }

        // Determine switch type by comparing prices
        $switch_type = ProrationCalculator::determineSwitchType(
            absint($old_item_id),
            absint($new_item_id),
            absint($subscription_id)
        );

        // Fire plan switch action
        do_action(
            'arraysubs_plan_switch_completed',
            $subscription_id,
            absint($old_item_id),
            absint($new_item_id),
            $switch_type
        );
    }
}
