<?php

/**
 * Paddle Tax Category Fields
 *
 * Lets a merchant say what each subscription product actually is for tax
 * purposes. As Merchant of Record Paddle remits tax on the seller's behalf using
 * the product's `tax_category`, so "everything is standard" is not a harmless
 * default — it is a wrong tax return for anything sold as SaaS, an ebook, or a
 * hosting service.
 *
 * Only rendered when the ArraySubs Paddle gateway is enabled; a merchant who does
 * not use Paddle never sees a Paddle field.
 *
 * @package ArraySubs\Features\AutomaticPayments\Services
 * @since 1.0.0
 */

namespace ArraySubs\Features\AutomaticPayments\Services;

defined('ABSPATH') || exit;

use ArraySubs\Features\AutomaticPayments\Gateways\Paddle\PaddleGateway;
use ArraySubs\Features\AutomaticPayments\Gateways\Paddle\PaddleTaxResolver;

/**
 * Per-product Paddle tax category setting.
 */
class PaddleTaxCategoryFields
{
    /**
     * Enable auto-loading.
     *
     * @var bool
     */
    public static $loadable = true;

    /**
     * Constructor — register hooks.
     */
    public function __construct()
    {
        add_action('woocommerce_product_options_general_product_data', [$this, 'renderProductField']);
        add_action('woocommerce_process_product_meta', [$this, 'saveProductField'], 20, 1);
        // Priority 5 puts it above the ArraySubs subscription block (10) and the
        // Feature Manager (10). At 20 it landed dead last in the variation body,
        // where merchants could not find it.
        add_action('woocommerce_product_after_variable_attributes', [$this, 'renderVariationField'], 5, 3);
        add_action('woocommerce_save_product_variation', [$this, 'saveVariationField'], 20, 2);
    }

    /**
     * Whether the Paddle gateway is enabled on this store.
     *
     * @return bool
     */
    private function paddleIsEnabled(): bool
    {
        $gateway = GatewayRegistry::get('arraysubs_paddle');

        return $gateway instanceof PaddleGateway && $gateway->isGatewayEnabled();
    }

    /**
     * The choices offered on a product, plus the fall-back-to-store option.
     *
     * @return array<string, string>
     */
    private function getChoices(): array
    {
        return ['' => __('Use store default', 'arraysubs')]
            + PaddleTaxResolver::getTaxCategoryLabels();
    }

    /**
     * Render the field on a simple product.
     *
     * @return void
     */
    public function renderProductField(): void
    {
        if (! $this->paddleIsEnabled() || ! function_exists('wc_help_tip')) {
            return;
        }

        global $post;

        $product_id = $post instanceof \WP_Post ? (int) $post->ID : 0;

        // Paddle only ever syncs simple products from the catalogue saver, so
        // the field belongs on that type alone. `show_if_arraysubs_paddle_tax_category`
        // named no registered product type, which meant WooCommerce's
        // show/hide pass never touched the group and it rendered everywhere.
        echo '<div class="options_group show_if_simple">';

        $this->renderSelect(
            PaddleTaxResolver::PRODUCT_TAX_CATEGORY_META,
            PaddleTaxResolver::PRODUCT_TAX_CATEGORY_META,
            $product_id > 0
                ? (string) get_post_meta($product_id, PaddleTaxResolver::PRODUCT_TAX_CATEGORY_META, true)
                : '',
            __('Paddle remits tax on your behalf using this category, so choose the one that describes what this product actually is — not the one that is cheapest. Standard is right for physical goods and little else.', 'arraysubs'),
            __('Leave on "Use store default" to fall back to the store default set in the Paddle gateway settings.', 'arraysubs')
        );

        echo '</div>';
    }

    /**
     * Render one tax-category select with both a tooltip and help text.
     *
     * Emits exactly what `woocommerce_wp_select()` emits — the same markup as
     * the Tax class field WooCommerce puts beside this one — except that helper
     * renders *either* a tooltip *or* an inline description. This field wants
     * both: the tooltip says why the category matters, the description says
     * what happens when it is left alone.
     *
     * @param string $field_id      Input id.
     * @param string $field_name    Input name attribute.
     * @param string $value         Selected value.
     * @param string $tooltip       Help-tip text.
     * @param string $description   Inline description text.
     * @param string $wrapper_class Extra classes for the wrapping paragraph.
     * @return void
     */
    private function renderSelect(
        string $field_id,
        string $field_name,
        string $value,
        string $tooltip,
        string $description,
        string $wrapper_class = ''
    ): void {
        printf(
            '<p class="form-field %1$s_field arraysubs-paddle-tax-field %2$s">',
            esc_attr($field_id),
            esc_attr($wrapper_class)
        );

        printf(
            '<label for="%1$s">%2$s</label>',
            esc_attr($field_id),
            esc_html__('Paddle tax category', 'arraysubs')
        );

        echo wp_kses_post(wc_help_tip($tooltip));

        printf(
            '<select id="%1$s" name="%2$s" class="select short">',
            esc_attr($field_id),
            esc_attr($field_name)
        );

        foreach ($this->getChoices() as $choice => $label) {
            printf(
                '<option value="%1$s"%2$s>%3$s</option>',
                esc_attr($choice),
                selected($value, $choice, false),
                esc_html($label)
            );
        }

        echo '</select>';
        echo '<span class="description">' . esc_html($description) . '</span>';
        echo '</p>';
    }

    /**
     * Save the field on a simple product.
     *
     * @param int $post_id Product ID.
     * @return void
     */
    public function saveProductField(int $post_id): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies woocommerce_meta_nonce before this fires.
        if (
            ! isset($_POST['woocommerce_meta_nonce'])
            || ! wp_verify_nonce(
                sanitize_text_field(wp_unslash($_POST['woocommerce_meta_nonce'])),
                'woocommerce_save_data'
            )
        ) {
            return;
        }

        // `show_if_simple` only CSS-hides the field, so it still posts on every
        // other product type. Persisting it there would clear a category the
        // merchant set while the product was simple — and Paddle only syncs
        // simple products, so there is nothing to store for the others anyway.
        if ('simple' !== $this->resolvePostedProductType($post_id)) {
            return;
        }

        // Paddle disabled means the field was never rendered. An absent input is
        // not the merchant choosing "Use store default".
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above.
        if (! isset($_POST[PaddleTaxResolver::PRODUCT_TAX_CATEGORY_META])) {
            return;
        }

        $this->persist(
            $post_id,
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above.
            sanitize_text_field(wp_unslash($_POST[PaddleTaxResolver::PRODUCT_TAX_CATEGORY_META]))
        );
    }

    /**
     * The product type being saved, falling back to the stored one.
     *
     * @param int $post_id Product ID.
     * @return string
     */
    private function resolvePostedProductType(int $post_id): string
    {
        foreach (['product-type', 'product_type'] as $field) {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- callers verify the WooCommerce save nonce.
            if (! isset($_POST[$field]) || ! is_string($_POST[$field])) {
                continue;
            }

            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- callers verify the WooCommerce save nonce.
            $type = sanitize_key(wp_unslash($_POST[$field]));

            if ('' !== $type) {
                return $type;
            }
        }

        $stored = \WC_Product_Factory::get_product_type($post_id);

        return is_string($stored) ? $stored : '';
    }

    /**
     * Render the field on a variation.
     *
     * @param int      $loop           Variation loop index.
     * @param array    $variation_data Variation data.
     * @param \WP_Post $variation      Variation post.
     * @return void
     */
    public function renderVariationField(int $loop, array $variation_data, \WP_Post $variation): void
    {
        unset($variation_data);

        if (! $this->paddleIsEnabled()) {
            return;
        }

        $value = (string) get_post_meta(
            (int) $variation->ID,
            PaddleTaxResolver::PRODUCT_TAX_CATEGORY_META,
            true
        );

        $this->renderSelect(
            PaddleTaxResolver::PRODUCT_TAX_CATEGORY_META . '_' . $loop,
            PaddleTaxResolver::PRODUCT_TAX_CATEGORY_META . '_variation[' . (int) $loop . ']',
            $value,
            __('Paddle remits tax on your behalf using this category, so choose the one that describes what this variation actually is — not the one that is cheapest. Standard is right for physical goods and little else.', 'arraysubs'),
            __('Leave on "Use store default" to fall back to the parent product\'s category, then to the store default set in the Paddle gateway settings.', 'arraysubs'),
            'form-row form-row-full'
        );
    }

    /**
     * Save the field on a variation.
     *
     * @param int $variation_id Variation ID.
     * @param int $loop         Variation loop index.
     * @return void
     */
    public function saveVariationField(int $variation_id, int $loop): void
    {
        $field = PaddleTaxResolver::PRODUCT_TAX_CATEGORY_META . '_variation';

        // phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the variation save nonce before this fires.
        // Same rule as the product field: no posted input means the field was
        // never rendered (Paddle disabled), not that it was cleared.
        if (! isset($_POST[$field][$loop])) {
            return;
        }

        $posted = sanitize_text_field(wp_unslash($_POST[$field][$loop]));
        // phpcs:enable WordPress.Security.NonceVerification.Missing

        $this->persist($variation_id, $posted);
    }

    /**
     * Persist a validated tax category, or clear it when left at the default.
     *
     * @param int    $object_id Product or variation ID.
     * @param string $value     Posted value.
     * @return void
     */
    private function persist(int $object_id, string $value): void
    {
        if ('' === $value) {
            delete_post_meta($object_id, PaddleTaxResolver::PRODUCT_TAX_CATEGORY_META);
            return;
        }

        if (! in_array($value, PaddleTaxResolver::TAX_CATEGORIES, true)) {
            return;
        }

        update_post_meta($object_id, PaddleTaxResolver::PRODUCT_TAX_CATEGORY_META, $value);
    }
}
