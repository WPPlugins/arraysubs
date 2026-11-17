<?php

/**
 * Subscription Box Cart Hooks
 *
 * AJAX add-to-cart for assembled boxes, dynamic box pricing injection into
 * the core subscription pricing pipeline, cart display rows, and cart-level
 * revalidation so admin config edits can never produce stale checkouts.
 *
 * @package ArraySubs\Features\SubscriptionBox\Services
 */

namespace ArraySubs\Features\SubscriptionBox\Services;

defined('ABSPATH') || exit;

/**
 * Cart behavior for subscription boxes
 */
class CartHooks
{
    public static $loadable = true;

    public function __construct()
    {
        add_action('wp_ajax_arraysubs_box_add_to_cart', [$this, 'handleAddToCart']);
        add_action('wp_ajax_nopriv_arraysubs_box_add_to_cart', [$this, 'handleAddToCart']);

        // Block direct ?add-to-cart= adds that bypass the builder.
        add_filter('woocommerce_add_to_cart_validation', [$this, 'requireBuilderData'], 15, 6);

        // Inject the computed box total into the core subscription data pipeline
        // (drives cart pricing via core's beforeCalculateTotals and the
        // subscription creation price lock).
        add_filter('arraysubs_cart_item_subscription_data', [$this, 'filterCartItemSubscriptionData'], 10, 2);

        // Append contents rows to the core-generated cart item data rows.
        add_filter('arraysubs_subscription_cart_item_data', [$this, 'appendCartItemDataRows'], 10, 5);

        // Revalidate boxes whenever cart contents are checked (cart + checkout).
        add_action('woocommerce_check_cart_items', [$this, 'revalidateCartBoxes']);

        // The engine's signup fee comes from product meta, but a box's fee is
        // the sum of whatever the customer put inside it — add it ourselves.
        add_action('woocommerce_cart_calculate_fees', [$this, 'addBoxSignupFee'], 25);

        // "Order again" would re-add zero-priced box children at full price —
        // strip them and ask the customer to rebuild the box itself.
        add_filter('woocommerce_add_to_cart_validation', [$this, 'blockOrderAgainChildren'], 5, 2);
    }

    /**
     * During order-again, silently skip line items that were box children in
     * the source order (the box line itself is caught by requireBuilderData).
     *
     * @param bool $passed     Validation state.
     * @param int  $product_id Product ID being re-added.
     */
    public function blockOrderAgainChildren($passed, $product_id): bool
    {
        if (!$passed) {
            return false;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only context check; WC verified the order-again nonce upstream.
        $order_id = isset($_GET['order_again']) ? absint($_GET['order_again']) : 0;
        if ($order_id <= 0) {
            return true;
        }

        $order = wc_get_order($order_id);
        if (!$order instanceof \WC_Order) {
            return true;
        }

        foreach ($order->get_items() as $item) {
            if (
                $item instanceof \WC_Order_Item_Product
                && $item->get_meta('_arraysubs_box_child') === 'yes'
                && ((int) $item->get_product_id() === (int) $product_id || (int) $item->get_variation_id() === (int) $product_id)
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * AJAX: validate the submitted box and add it to the cart.
     */
    public function handleAddToCart(): void
    {
        check_ajax_referer(UploadHandler::NONCE_ACTION, 'nonce');

        $product_id = isset($_POST['product_id']) ? absint($_POST['product_id']) : 0;
        $raw_payload = isset($_POST['payload']) ? wp_unslash($_POST['payload']) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON, validated below.
        $payload = json_decode((string) $raw_payload, true);

        if ($product_id <= 0 || !is_array($payload)) {
            wp_send_json_error(['message' => __('Invalid request.', 'arraysubs')], 400);
        }

        $product = wc_get_product($product_id);
        if (!$product || !BoxConfig::isBoxProduct($product) || !$product->is_purchasable()) {
            wp_send_json_error(['message' => __('This subscription box is not available.', 'arraysubs')], 400);
        }

        $config = BoxConfig::getConfig($product_id);
        if ($config === null) {
            wp_send_json_error(['message' => __('This subscription box is not configured yet.', 'arraysubs')], 400);
        }

        $selections = isset($payload['selections']) && is_array($payload['selections']) ? $payload['selections'] : [];
        $inputs = isset($payload['inputs']) && is_array($payload['inputs']) ? $payload['inputs'] : [];

        $validated = BoxConfig::validateSelection($product_id, $config, $selections, $inputs);
        if (is_wp_error($validated)) {
            wp_send_json_error(['message' => $validated->get_error_message()], 400);
        }

        // Validate the builder options and the shared checkout/cart restrictions.
        $cart_item_data = [BoxConfig::CART_ITEM_KEY => $validated];
        $passed = apply_filters('arraysubs_box_add_to_cart_validation', true, $product_id, 1);
        $passed = apply_filters('woocommerce_add_to_cart_validation', $passed, $product_id, 1, 0, [], $cart_item_data);
        if (!$passed) {
            $notices = wc_get_notices('error');
            wc_clear_notices();
            $message = !empty($notices)
                ? wp_strip_all_tags((string) $notices[0]['notice'])
                : __('Please check your subscription box options.', 'arraysubs');
            wp_send_json_error(['message' => $message], 400);
        }

        $cart_item_key = WC()->cart->add_to_cart($product_id, 1, 0, [], $cart_item_data);

        if (!$cart_item_key) {
            $notices = wc_get_notices('error');
            wc_clear_notices();
            $message = !empty($notices)
                ? wp_strip_all_tags((string) $notices[0]['notice'])
                : __('The box could not be added to the cart.', 'arraysubs');
            wp_send_json_error(['message' => $message], 400);
        }

        wp_send_json_success([
            'message'      => __('Subscription box added to cart.', 'arraysubs'),
            'total'        => $validated['pricing']['total'],
            'redirect_url' => arraysubs_is_one_click_checkout_product($product_id)
                ? wc_get_checkout_url() : wc_get_cart_url(),
        ]);
    }

    /**
     * Boxes must come through the builder AJAX (which supplies validated
     * cart item data) — reject bare add-to-cart requests.
     *
     * @param bool  $passed         Validation state.
     * @param int   $product_id     Product ID.
     * @param int   $quantity       Quantity.
     * @param mixed $variation_id   Variation ID.
     * @param mixed $variations     Variation data.
     * @param array $cart_item_data Custom cart item data.
     */
    public function requireBuilderData($passed, $product_id, $quantity, $variation_id = 0, $variations = [], $cart_item_data = []): bool
    {
        if (!$passed || !BoxConfig::isBoxProduct((int) $product_id)) {
            return (bool) $passed;
        }

        if (empty($cart_item_data[BoxConfig::CART_ITEM_KEY])) {
            wc_add_notice(
                __('Please build your subscription box on the product page first.', 'arraysubs'),
                'error'
            );
            return false;
        }

        return true;
    }

    /**
     * Feed the computed box total (and box-safe term overrides) into the
     * core subscription data for this cart item.
     *
     * @param array $data      Subscription data.
     * @param array $cart_item Cart item.
     */
    public function filterCartItemSubscriptionData($data, $cart_item)
    {
        if (!is_array($data) || empty($cart_item[BoxConfig::CART_ITEM_KEY])) {
            return $data;
        }

        $box = $cart_item[BoxConfig::CART_ITEM_KEY];
        if (isset($box['pricing']['total'])) {
            $data['price'] = (float) $box['pricing']['total'];
        }

        // Trials are always off for boxes and their contents; the different
        // renewal price switch is excluded by product eligibility. The signup
        // fee is the sum of the included products' fees when the box is
        // configured to keep them, otherwise zero.
        $data['trial_length'] = 0;
        $data['signup_fee'] = (float) ($box['pricing']['signup_fee'] ?? 0);
        $data['enable_different_renewal_price'] = false;

        return $data;
    }

    /**
     * Append box contents rows to the cart/checkout/email item data.
     *
     * Order emails already list the contents, free gifts and inputs as item
     * meta and child lines, so the email snapshot keeps only the discount.
     *
     * @param array  $details   Existing rows.
     * @param array  $cart_item Cart item.
     * @param array  $data      Subscription data.
     * @param int    $quantity  Quantity.
     * @param string $context   Display context: cart or email_snapshot.
     */
    public function appendCartItemDataRows($details, $cart_item, $data, $quantity, $context)
    {
        if (!is_array($details) || empty($cart_item[BoxConfig::CART_ITEM_KEY])) {
            return $details;
        }

        $box = $cart_item[BoxConfig::CART_ITEM_KEY];
        $is_email = 'email_snapshot' === $context;

        $lines = [];
        foreach ($is_email ? [] : (array) ($box['selection'] ?? []) as $row) {
            // Unit price per child, struck-through original included when the
            // child is on sale — the cart is revalidated on every load, so
            // these track the product's current pricing. Above quantity 1 the
            // line total is printed too, otherwise the printed numbers never
            // add up to the box subtotal.
            $qty = max(1, (int) ($row['qty'] ?? 1));
            $unit_price = (float) ($row['price'] ?? 0);
            $unit_price_html = BoxConfig::formatChildPrice(
                $unit_price,
                (float) ($row['regular_price'] ?? 0)
            );

            $lines[] = $qty > 1
                ? sprintf(
                    /* translators: 1: product name, 2: quantity, 3: formatted unit price, 4: formatted line total. */
                    __('%1$s × %2$d — %3$s each (%4$s)', 'arraysubs'),
                    esc_html((string) ($row['name'] ?? '')),
                    $qty,
                    $unit_price_html,
                    wp_strip_all_tags(wc_price($unit_price * $qty))
                )
                : sprintf(
                    /* translators: 1: product name, 2: quantity, 3: formatted unit price. */
                    __('%1$s × %2$d — %3$s', 'arraysubs'),
                    esc_html((string) ($row['name'] ?? '')),
                    $qty,
                    $unit_price_html
                );
        }

        if (!empty($lines)) {
            $details[] = [
                'key'       => __('Box contents', 'arraysubs'),
                // One child per line — struck-through prices do not survive a
                // comma-separated run legibly. The wrapper class lives inside
                // the value because 'className' only reaches the Cart block;
                // the classic template derives its class from the key.
                'value'     => '<span class="arraysubs-box-contents">'
                    . implode('<br />', $lines)
                    . '</span>',
                'className' => 'arraysubs-subscription-meta arraysubs-subscription-meta--box-contents',
            ];
        }

        foreach ($is_email ? [] : (array) ($box['pricing']['freebie_rows'] ?? []) as $freebie) {
            $details[] = [
                'key'       => __('Free gift', 'arraysubs'),
                'value'     => $freebie['name'],
                'className' => 'arraysubs-subscription-meta arraysubs-subscription-meta--box-freebie',
            ];
        }

        if (!empty($box['pricing']['discount_value']) && (float) $box['pricing']['discount_value'] > 0) {
            $label = $box['pricing']['discount_type'] === 'percent'
                ? sprintf(
                    /* translators: 1: percent amount, 2: formatted discount. */
                    __('%1$s%% off (−%2$s)', 'arraysubs'),
                    wc_format_localized_decimal($box['pricing']['discount_amount']),
                    wp_strip_all_tags(wc_price($box['pricing']['discount_value']))
                )
                : sprintf(
                    /* translators: %s: formatted discount. */
                    __('−%s', 'arraysubs'),
                    wp_strip_all_tags(wc_price($box['pricing']['discount_value']))
                );

            $details[] = [
                'key'       => __('Box discount', 'arraysubs'),
                'value'     => $label,
                'className' => 'arraysubs-subscription-meta arraysubs-subscription-meta--box-discount',
            ];
        }

        foreach ($is_email ? [] : (array) ($box['inputs'] ?? []) as $input) {
            // The label is shown in the visitor's language; the value stays as purchased.
            $details[] = [
                'key'       => arraysubs_translate_saved_text((string) $input['label']),
                'value'     => (string) $input['value'],
                'className' => 'arraysubs-subscription-meta arraysubs-subscription-meta--box-input',
            ];
        }

        return $details;
    }

    /**
     * Add the summed signup fee of a box's contents as a one-time cart fee.
     * The engine's own signup fee reads product meta, which cannot know what
     * the customer put in the box. Renewals never run cart fees.
     *
     * @param \WC_Cart $cart Cart object.
     */
    public function addBoxSignupFee($cart): void
    {
        if (!$cart instanceof \WC_Cart || (is_admin() && !defined('DOING_AJAX'))) {
            return;
        }

        if (did_action('arraysubs_creating_renewal_order')) {
            return;
        }

        $fee_name = __('Box Signup Fee', 'arraysubs');

        foreach ($cart->get_fees() as $fee) {
            if ($fee->name === $fee_name) {
                return; // Already added on this pass.
            }
        }

        $total = 0.0;
        $charge_source_weights = [];

        foreach ($cart->get_cart() as $cart_item_key => $cart_item) {
            if (empty($cart_item[BoxConfig::CART_ITEM_KEY])) {
                continue;
            }

            $line_signup_fee = (float) ($cart_item[BoxConfig::CART_ITEM_KEY]['pricing']['signup_fee'] ?? 0);

            if ($line_signup_fee <= 0) {
                continue;
            }

            $total += $line_signup_fee;
            $charge_source_weights[$cart_item_key] = $line_signup_fee;
        }

        if ($total > 0) {
            $cart->fees_api()->add_fee([
                'name'                     => $fee_name,
                'amount'                   => $total,
                'taxable'                  => true,
                'tax_class'                => '',
                'arraysubs_charge_source_weights' => $charge_source_weights,
                'arraysubs_charge_kind'    => 'signup_fee',
            ]);
        }
    }

    /**
     * Revalidate every box line against the CURRENT config. Handles: admin
     * edited the box, child product deleted/out of stock, price changes.
     * Valid boxes get refreshed pricing; broken ones are removed with notice.
     */
    public function revalidateCartBoxes(): void
    {
        $cart = WC()->cart;
        if (!$cart) {
            return;
        }

        foreach ($cart->get_cart() as $cart_item_key => $cart_item) {
            if (empty($cart_item[BoxConfig::CART_ITEM_KEY])) {
                continue;
            }

            $box = $cart_item[BoxConfig::CART_ITEM_KEY];
            $product_id = (int) $cart_item['product_id'];
            $config = BoxConfig::getConfig($product_id);

            // Replay the exact per-element attribution captured at add time,
            // falling back to the heuristic for legacy cart payloads. This is
            // lossless when the same product is offered by multiple elements.
            $selections = isset($box['selection_by_element']) && is_array($box['selection_by_element'])
                ? $box['selection_by_element']
                : $this->rebuildSelectionsByElement($config, (array) ($box['selection'] ?? []));
            $inputs = $this->rebuildInputsPayload((array) ($box['inputs'] ?? []));

            if ($config === null) {
                $validated = new \WP_Error(
                    'arraysubs_box_missing_config',
                    __('This subscription box is no longer available.', 'arraysubs')
                );
            } elseif (!empty($selections['__unmatched'])) {
                // A previously selected product is no longer offered by the box.
                $validated = new \WP_Error(
                    'arraysubs_box_config_changed',
                    __('the box options changed — please rebuild your box.', 'arraysubs')
                );
            } else {
                $validated = BoxConfig::validateSelection($product_id, $config, $selections, $inputs);
            }

            if (is_wp_error($validated)) {
                $cart->remove_cart_item($cart_item_key);
                wc_add_notice(sprintf(
                    /* translators: 1: product name, 2: reason. */
                    __('"%1$s" was removed from your cart: %2$s', 'arraysubs'),
                    get_the_title($product_id),
                    $validated->get_error_message()
                ), 'error');
                continue;
            }

            // Keep pricing fresh (config/product price edits between add & pay).
            $cart->cart_contents[$cart_item_key][BoxConfig::CART_ITEM_KEY] = $validated;

            // Touch any uploaded files still referenced by this box so the
            // orphan cleanup never reaps files belonging to an active cart.
            foreach ((array) ($validated['inputs'] ?? []) as $input) {
                if (isset($input['file']['path'])) {
                    UploadHandler::touchStoredFile((string) $input['file']['path']);
                }
            }
        }
    }

    /**
     * Re-attribute a flat stored selection to config elements so it can be
     * revalidated through the normal path. Rows are matched to the first
     * element whose allowed products contain them.
     *
     * @param array|null $config    Current config.
     * @param array      $selection Stored rows.
     * @return array Map element_id => rows.
     */
    private function rebuildSelectionsByElement(?array $config, array $selection): array
    {
        if ($config === null) {
            return [];
        }

        $selections = [];
        $remaining = $selection;

        foreach ($config['steps'] as $step) {
            foreach ($step['elements'] as $element) {
                if (!in_array($element['type'], ['product', 'categories'], true)) {
                    continue;
                }
                // Schedule-scoped, same as validateSelection() — otherwise
                // subscription rows never match an element and get rejected
                // as "no longer allowed" on the next cart revalidation.
                $allowed = BoxConfig::resolveElementProducts($element, $config['schedule']);

                foreach ($remaining as $index => $row) {
                    if (in_array((int) $row['product_id'], $allowed, true)) {
                        $selections[$element['id']][] = [
                            'product_id' => (int) $row['product_id'],
                            'qty'        => (int) $row['qty'],
                        ];
                        unset($remaining[$index]);
                    }
                }
            }
        }

        // Anything unmatched stays in the payload so validation rejects it
        // (product no longer allowed after a config edit).
        foreach ($remaining as $row) {
            $selections['__unmatched'][] = [
                'product_id' => (int) $row['product_id'],
                'qty'        => (int) $row['qty'],
            ];
        }

        return $selections;
    }

    /**
     * Convert stored input rows back into a validation payload.
     *
     * @param array $inputs Stored input rows.
     * @return array Map element_id => raw value.
     */
    private function rebuildInputsPayload(array $inputs): array
    {
        $payload = [];
        foreach ($inputs as $input) {
            if (!isset($input['element_id'])) {
                continue;
            }
            if (($input['type'] ?? '') === 'upload' && isset($input['file'])) {
                $payload[$input['element_id']] = [
                    'path' => $input['file']['path'],
                    'name' => $input['file']['name'],
                    'sig'  => hash_hmac('sha256', $input['file']['path'] . '|' . $input['file']['name'], wp_salt('auth')),
                ];
                continue;
            }
            // Multi-value inputs carry a lossless 'raw' array; prefer it over
            // the display string (which can contain option values with ", ").
            if (isset($input['raw'])) {
                $payload[$input['element_id']] = $input['raw'];
                continue;
            }
            $payload[$input['element_id']] = $input['value'] ?? '';
        }
        return $payload;
    }
}
