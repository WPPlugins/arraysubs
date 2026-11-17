<?php

/**
 * Subscription Box Order Hooks
 *
 * Order-side lifecycle for boxes: frozen contents snapshot on the box line
 * item, zero-priced child line items on parent orders (classic + Store API),
 * contents copy onto the subscription record, and child reproduction on
 * every renewal order.
 *
 * @package ArraySubs\Features\SubscriptionBox\Services
 */

namespace ArraySubs\Features\SubscriptionBox\Services;

defined('ABSPATH') || exit;

/**
 * Order + subscription + renewal behavior for subscription boxes
 */
class OrderHooks
{
    public static $loadable = true;

    /** Marks a zero-priced child line item. */
    private const ITEM_CHILD_FLAG = '_arraysubs_box_child';

    /** Marks a freebie child line item. */
    private const ITEM_FREEBIE_FLAG = '_arraysubs_box_freebie';

    /** Links child items to their box line (cart item key at checkout). */
    private const ITEM_PARENT_KEY = '_arraysubs_box_parent_key';

    public function __construct()
    {
        // Snapshot contents + customer inputs onto the box order line.
        add_action('woocommerce_checkout_create_order_line_item', [$this, 'addOrderLineItemMeta'], 20, 4);

        // Materialize zero-priced children (classic checkout: pre-save; blocks:
        // priority 5, before core creates subscriptions at 10).
        add_action('woocommerce_checkout_create_order', [$this, 'addChildItemsClassic'], 20, 2);
        add_action('woocommerce_store_api_checkout_order_processed', [$this, 'addChildItemsStoreApi'], 5);

        // Box lines resolve their subscription price from the paid line total.
        add_filter('arraysubs_order_item_subscription_data', [$this, 'filterOrderItemSubscriptionData'], 10, 3);

        // Copy frozen contents to the subscription record.
        add_action('arraysubs_data_created_from_order', [$this, 'copyContentsToSubscription'], 20, 3);

        // Rebuild children on every renewal order — this action fires from
        // OrderCreation::createRenewalOrder for ALL renewal paths (scheduled
        // invoice, early renew, and gateway retroactive orders like PayPal),
        // unlike arraysubs_renewal_invoice_created which only covers the
        // scheduled path. Runs before the invoice-created listeners.
        add_action('arraysubs_renewal_order_built', [$this, 'addChildItemsToRenewalOrder'], 10, 2);

        // Drop the frozen box snapshot when the subscription switches away to a
        // non-box plan, so retired box contents stop shipping on renewals.
        add_action('arraysubs_plan_switch_completed', [$this, 'maybeClearContentsOnSwitch'], 10);
        add_action('arraysubs_pending_switch_applied', [$this, 'maybeClearContentsOnSwitch'], 10);

        // The core checkout loop must not create child subscriptions: they are
        // created explicitly by ChildSubscriptions once the box subscription
        // exists, so they can be zero-valued and linked to their parent.
        add_filter('arraysubs_skip_subscription_for_order_item', [$this, 'skipSubscriptionForChildItem'], 10, 2);

        // Removing the box line takes its children with it; children can never
        // be removed on their own.
        add_action('woocommerce_before_delete_order_item', [$this, 'cascadeChildRemoval']);

        // Visual marker for child rows in order screens/emails.
        add_filter('woocommerce_order_item_name', [$this, 'decorateChildItemName'], 10, 2);

        // Keep internal box plumbing meta out of admin/customer order displays.
        add_filter('woocommerce_hidden_order_itemmeta', [$this, 'hideInternalItemMeta']);

        // Upload elements store the file name as visible item meta; turn it
        // back into a link to the stored file.
        add_filter('woocommerce_order_item_display_meta_value', [$this, 'linkUploadedInputFile'], 10, 3);

        // Customer inputs are stored under their saved label; show that label
        // in the visitor's language without changing the stored key.
        add_filter('woocommerce_order_item_display_meta_key', [$this, 'translateInputMetaKey'], 10, 3);
    }

    /**
     * Suppress subscription creation for zero-priced box child lines, even when
     * the child product is itself a subscription product.
     *
     * @param bool                   $skip Current skip state.
     * @param \WC_Order_Item_Product $item Order item.
     */
    public function skipSubscriptionForChildItem($skip, $item): bool
    {
        if ($skip) {
            return true;
        }

        return $item instanceof \WC_Order_Item_Product
            && $item->get_meta(self::ITEM_CHILD_FLAG) === 'yes';
    }

    /**
     * When a box line is deleted, delete its child lines too so an order can
     * never keep orphaned zero-priced contents.
     *
     * @param int $item_id Order item being deleted.
     */
    public function cascadeChildRemoval($item_id): void
    {
        $item_id = absint($item_id);
        if ($item_id <= 0) {
            return;
        }

        $item = \WC_Order_Factory::get_order_item($item_id);
        if (!$item instanceof \WC_Order_Item_Product) {
            return;
        }

        // Only cascade from the box line itself.
        if ((string) $item->get_meta(BoxConfig::META_CONTENTS) === '') {
            return;
        }

        // Guard against recursion: deleting siblings re-enters this hook.
        static $cascading = false;
        if ($cascading) {
            return;
        }

        $parent_key = (string) $item->get_meta(self::ITEM_PARENT_KEY);
        $order = $item->get_order();
        if (!$order instanceof \WC_Order) {
            return;
        }

        $delete_ids = [];
        foreach ($order->get_items() as $sibling_id => $sibling) {
            if (!$sibling instanceof \WC_Order_Item_Product || (int) $sibling_id === $item_id) {
                continue;
            }
            if ($sibling->get_meta(self::ITEM_CHILD_FLAG) !== 'yes') {
                continue;
            }
            // Match the same box when the linkage key is present.
            if ($parent_key !== '' && (string) $sibling->get_meta(self::ITEM_PARENT_KEY) !== $parent_key) {
                continue;
            }
            $delete_ids[] = (int) $sibling_id;
        }

        if (empty($delete_ids)) {
            return;
        }

        $cascading = true;
        foreach ($delete_ids as $delete_id) {
            // Delete through the same path WooCommerce uses so the rows really
            // go away (CRUD removal on a stale order instance does not stick).
            wc_delete_order_item($delete_id);
        }
        $cascading = false;

        $order->add_order_note(sprintf(
            /* translators: %d: number of removed box items. */
            _n(
                'Subscription box removed: %d included item was removed with it.',
                'Subscription box removed: %d included items were removed with it.',
                count($delete_ids),
                'arraysubs'
            ),
            count($delete_ids)
        ));
    }

    /**
     * Remove the stored box contents when the subscription's current product
     * is no longer the box that produced them.
     *
     * @param int $subscription_id Subscription ID.
     */
    public function maybeClearContentsOnSwitch($subscription_id): void
    {
        $subscription_id = absint($subscription_id);
        if ($subscription_id <= 0) {
            return;
        }

        if ((string) get_post_meta($subscription_id, BoxConfig::META_CONTENTS, true) === '') {
            return;
        }

        $product_id = absint(get_post_meta($subscription_id, '_product_id', true));
        if ($product_id <= 0 || !BoxConfig::isBoxProduct($product_id)) {
            delete_post_meta($subscription_id, BoxConfig::META_CONTENTS);
        }
    }

    /**
     * Register box plumbing meta keys as hidden order-item meta.
     *
     * @param array $keys Hidden meta keys.
     */
    public function hideInternalItemMeta($keys): array
    {
        $keys = is_array($keys) ? $keys : [];
        $keys[] = BoxConfig::META_CONTENTS;
        $keys[] = self::ITEM_CHILD_FLAG;
        $keys[] = self::ITEM_FREEBIE_FLAG;
        $keys[] = self::ITEM_PARENT_KEY;
        return $keys;
    }

    /**
     * Link an upload element's item meta to the file the customer uploaded.
     *
     * `addOrderLineItemMeta` stores upload inputs as `label => file name`, so
     * order screens and emails otherwise show a bare name with no way to open
     * the artwork. The URL lives in the frozen contents snapshot, which the
     * box line carries on parent orders and the subscription carries for
     * renewal orders.
     *
     * @param string         $display_value Current display value.
     * @param object         $meta          Meta object (key/value).
     * @param \WC_Order_Item $item          Order item.
     * @return string
     */
    public function linkUploadedInputFile($display_value, $meta, $item)
    {
        if (!$item instanceof \WC_Order_Item_Product || !is_object($meta)) {
            return $display_value;
        }

        $label = (string) $meta->key;
        $value = (string) $meta->value;

        // Customer inputs are always stored under their visible label.
        if ($label === '' || $value === '' || $label[0] === '_') {
            return $display_value;
        }

        foreach ($this->getBoxInputs($item) as $input) {
            if (!is_array($input) || (string) ($input['label'] ?? '') !== $label) {
                continue;
            }
            if ((string) ($input['value'] ?? '') !== $value) {
                continue;
            }

            // Build the link from the stored path so snapshots frozen before
            // the gated endpoint existed stop handing out the public URL too.
            $path = (string) ($input['file']['path'] ?? '');
            $url = $path !== '' ? UploadHandler::getDownloadUrl($path) : '';

            if ($url === '') {
                continue;
            }

            $name = (string) ($input['file']['name'] ?? '');

            return sprintf(
                '<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
                esc_url($url),
                esc_html($name !== '' ? $name : $value)
            );
        }

        return $display_value;
    }

    /**
     * Show a box input's saved label in the current language.
     *
     * Only the displayed key changes: the stored meta key stays the saved
     * label, so linkUploadedInputFile() and the frozen snapshot keep matching.
     *
     * @param string         $display_key Current display key.
     * @param object         $meta        Meta object (key/value).
     * @param \WC_Order_Item $item        Order item.
     * @return string
     */
    public function translateInputMetaKey($display_key, $meta, $item)
    {
        if (!$item instanceof \WC_Order_Item_Product || !is_object($meta)) {
            return $display_key;
        }

        $label = (string) $meta->key;
        if ($label === '' || $label[0] === '_') {
            return $display_key;
        }

        foreach ($this->getBoxInputs($item) as $input) {
            if (is_array($input) && (string) ($input['label'] ?? '') === $label) {
                return arraysubs_translate_saved_text((string) $display_key);
            }
        }

        return $display_key;
    }

    /**
     * Resolve the customer inputs frozen for a box line item.
     *
     * Parent orders carry the snapshot on the line itself; renewal orders get
     * their inputs copied over without it, so fall back to the subscription
     * the item or order belongs to. Results are memoized per line because
     * WooCommerce re-runs the display filters for every meta row.
     *
     * @param \WC_Order_Item_Product $item Order item.
     * @return array<int,array<string,mixed>>
     */
    private function getBoxInputs(\WC_Order_Item_Product $item): array
    {
        static $cache = [];

        $item_id = (int) $item->get_id();
        if ($item_id > 0 && isset($cache[$item_id])) {
            return $cache[$item_id];
        }

        $contents_json = (string) $item->get_meta(BoxConfig::META_CONTENTS);

        if ($contents_json === '') {
            $order = $item->get_order();
            $subscription_id = (int) $item->get_meta('_subscription_id');

            if ($subscription_id <= 0 && $order instanceof \WC_Order) {
                $subscription_id = (int) $order->get_meta('_subscription_id');
            }

            if ($subscription_id > 0) {
                $contents_json = (string) get_post_meta($subscription_id, BoxConfig::META_CONTENTS, true);
            }
        }

        $contents = $contents_json !== '' ? json_decode($contents_json, true) : null;
        $inputs = is_array($contents) && is_array($contents['inputs'] ?? null) ? $contents['inputs'] : [];

        if ($item_id > 0) {
            $cache[$item_id] = $inputs;
        }

        return $inputs;
    }

    /**
     * Persist the frozen contents JSON + visible input meta on the box line.
     *
     * @param \WC_Order_Item_Product $item          Order item.
     * @param string                 $cart_item_key Cart key.
     * @param array                  $values        Cart item values.
     * @param \WC_Order              $order         Order.
     */
    public function addOrderLineItemMeta($item, $cart_item_key, $values, $order): void
    {
        if (empty($values[BoxConfig::CART_ITEM_KEY]) || !is_array($values[BoxConfig::CART_ITEM_KEY])) {
            return;
        }

        $contents = BoxConfig::buildContentsPayload($values[BoxConfig::CART_ITEM_KEY]);

        $item->add_meta_data(BoxConfig::META_CONTENTS, wp_json_encode($contents), true);
        $item->add_meta_data(self::ITEM_PARENT_KEY, $cart_item_key, true);

        // Customer inputs as visible item meta (admin order screen + emails).
        foreach ($contents['inputs'] as $input) {
            if ($input['label'] !== '' && $input['value'] !== '') {
                $item->add_meta_data($input['label'], $input['value']);
            }
        }
    }

    /**
     * Classic checkout: append children before the order is saved.
     *
     * @param \WC_Order $order Order.
     * @param array     $data  Posted data.
     */
    public function addChildItemsClassic($order, $data): void
    {
        $this->materializeChildren($order);
    }

    /**
     * Store API checkout: append children and save, before subscription
     * creation runs at priority 10.
     *
     * @param \WC_Order $order Order.
     */
    public function addChildItemsStoreApi($order): void
    {
        if (!$order instanceof \WC_Order) {
            return;
        }

        if ($this->materializeChildren($order)) {
            $order->save();
        }
    }

    /**
     * Append one zero-priced line item per box child + freebie.
     *
     * @param \WC_Order $order Order.
     * @return bool Whether items were added.
     */
    private function materializeChildren(\WC_Order $order): bool
    {
        $existing_parent_keys = [];
        $boxes = [];

        foreach ($order->get_items() as $item) {
            if (!$item instanceof \WC_Order_Item_Product) {
                continue;
            }
            if ($item->get_meta(self::ITEM_CHILD_FLAG) === 'yes') {
                $existing_parent_keys[] = (string) $item->get_meta(self::ITEM_PARENT_KEY);
                continue;
            }
            $contents_json = (string) $item->get_meta(BoxConfig::META_CONTENTS);
            if ($contents_json !== '') {
                $boxes[] = $item;
            }
        }

        $added = false;

        foreach ($boxes as $box_item) {
            $parent_key = (string) $box_item->get_meta(self::ITEM_PARENT_KEY);
            if ($parent_key !== '' && in_array($parent_key, $existing_parent_keys, true)) {
                continue; // Already materialized (idempotency across hooks).
            }

            $contents = json_decode((string) $box_item->get_meta(BoxConfig::META_CONTENTS), true);
            if (!is_array($contents)) {
                continue;
            }

            foreach ((array) ($contents['children'] ?? []) as $child) {
                $order->add_item($this->buildChildItem($child, $parent_key, false));
                $added = true;
            }
            foreach ((array) ($contents['freebies'] ?? []) as $freebie) {
                $order->add_item($this->buildChildItem($freebie, $parent_key, true));
                $added = true;
            }
        }

        return $added;
    }

    /**
     * Build one zero-priced child order item from a contents row.
     *
     * @param array  $row        ['product_id','qty','name'].
     * @param string $parent_key Box linkage key.
     * @param bool   $is_freebie Freebie flag.
     */
    private function buildChildItem(array $row, string $parent_key, bool $is_freebie): \WC_Order_Item_Product
    {
        $item = new \WC_Order_Item_Product();
        $product = wc_get_product(absint($row['product_id'] ?? 0));

        if ($product) {
            $item->set_product($product);
        } else {
            $item->set_product_id(absint($row['product_id'] ?? 0));
        }

        // Snapshot name wins: renewals must list what was promised even if
        // the product was renamed or deleted later.
        if (!empty($row['name'])) {
            $item->set_name((string) $row['name']);
        }

        $item->set_quantity(max(1, absint($row['qty'] ?? 1)));
        $item->set_subtotal(0);
        $item->set_total(0);
        $item->set_subtotal_tax(0);
        $item->set_total_tax(0);
        $item->set_taxes(['total' => [], 'subtotal' => []]);

        $item->add_meta_data(self::ITEM_CHILD_FLAG, 'yes', true);
        if ($parent_key !== '') {
            $item->add_meta_data(self::ITEM_PARENT_KEY, $parent_key, true);
        }
        if ($is_freebie) {
            $item->add_meta_data(self::ITEM_FREEBIE_FLAG, 'yes', true);
        }

        return $item;
    }

    /**
     * Resolve subscription pricing for box order lines.
     *
     * CRITICAL: the recurring amount must come from the FROZEN box total in the
     * contents snapshot, NOT the paid line total. The paid line total reflects
     * one-time coupons and Flexible Renewal Sync proration applied at checkout —
     * locking those into `_recurring_amount` would silently under-bill every
     * future renewal. Matching the engine's convention for normal products
     * (which lock the full product price from meta, not the discounted line),
     * the box locks the price it advertised for recurring billing.
     *
     * @param array                  $data  Subscription data.
     * @param \WC_Order_Item_Product $item  Order item.
     * @param \WC_Order|null         $order Order.
     */
    public function filterOrderItemSubscriptionData($data, $item, $order)
    {
        if (!is_array($data) || !$item instanceof \WC_Order_Item_Product) {
            return $data;
        }

        $contents_json = (string) $item->get_meta(BoxConfig::META_CONTENTS);
        if ($contents_json === '') {
            return $data;
        }

        $quantity = max(1, (int) $item->get_quantity());
        $contents = json_decode($contents_json, true);
        $frozen_total = is_array($contents) && isset($contents['pricing']['total'])
            ? (float) $contents['pricing']['total']
            : null;

        // Frozen box total is authoritative; fall back to the paid line only if
        // the snapshot is somehow missing.
        $data['price'] = $frozen_total !== null
            ? $frozen_total / $quantity
            : (float) $item->get_total() / $quantity;
        $data['trial_length'] = 0;
        // Recorded on the subscription for reference only: the fee is charged
        // once as a cart fee at checkout and never recurs (the engine excludes
        // signup fees from renewal orders).
        $data['signup_fee'] = is_array($contents) ? (float) ($contents['pricing']['signup_fee'] ?? 0) : 0;
        $data['enable_different_renewal_price'] = false;

        return $data;
    }

    /**
     * Copy the frozen contents JSON onto the subscription record.
     *
     * @param int                    $subscription_id Subscription ID.
     * @param int                    $order_id        Parent order ID.
     * @param \WC_Order_Item_Product $item            Source order item.
     */
    public function copyContentsToSubscription($subscription_id, $order_id, $item): void
    {
        if (!$item instanceof \WC_Order_Item_Product) {
            return;
        }

        $contents_json = (string) $item->get_meta(BoxConfig::META_CONTENTS);
        if ($contents_json === '') {
            return;
        }

        update_post_meta((int) $subscription_id, BoxConfig::META_CONTENTS, wp_slash($contents_json));
    }

    /**
     * Reproduce zero-priced children (incl. freebies) on renewal orders.
     * Children never affect the renewal total — the box line carries the
     * frozen recurring amount. Fires from `arraysubs_renewal_order_built` for
     * every renewal path (scheduled, early-renew, gateway-retroactive).
     *
     * @param \WC_Order $order           Renewal order.
     * @param int       $subscription_id Subscription ID.
     */
    public function addChildItemsToRenewalOrder($order, $subscription_id): void
    {
        if (!$order instanceof \WC_Order) {
            return;
        }

        $subscription_id = (int) $subscription_id;

        // A pending plan switch rebuilds the renewal on the target plan —
        // the old box contents no longer apply to that order.
        if (function_exists('arraysubs_get_pending_switch') && arraysubs_get_pending_switch($subscription_id) !== null) {
            return;
        }

        $contents_json = (string) get_post_meta($subscription_id, BoxConfig::META_CONTENTS, true);
        if ($contents_json === '') {
            return;
        }

        $contents = json_decode($contents_json, true);
        if (!is_array($contents)) {
            return;
        }

        // Only reproduce box contents when the subscription is still a box.
        $product_id = absint(get_post_meta($subscription_id, '_product_id', true));
        if ($product_id > 0 && !BoxConfig::isBoxProduct($product_id)) {
            return;
        }

        // Idempotency: never double-add on repeated hook fires.
        foreach ($order->get_items() as $item) {
            if ($item instanceof \WC_Order_Item_Product && $item->get_meta(self::ITEM_CHILD_FLAG) === 'yes') {
                return;
            }
        }

        $parent_key = 'renewal_' . (int) $subscription_id;
        $missing = [];

        foreach ((array) ($contents['children'] ?? []) as $child) {
            if (!wc_get_product(absint($child['product_id'] ?? 0))) {
                $missing[] = (string) ($child['name'] ?? ('#' . ($child['product_id'] ?? 0)));
            }
            $order->add_item($this->buildChildItem($child, $parent_key, false));
        }
        foreach ((array) ($contents['freebies'] ?? []) as $freebie) {
            if (!wc_get_product(absint($freebie['product_id'] ?? 0))) {
                $missing[] = (string) ($freebie['name'] ?? ('#' . ($freebie['product_id'] ?? 0)));
            }
            $order->add_item($this->buildChildItem($freebie, $parent_key, true));
        }

        // Customer inputs travel to renewals too (gift notes, preferences).
        foreach ((array) ($contents['inputs'] ?? []) as $input) {
            if (!empty($input['label']) && !empty($input['value'])) {
                foreach ($order->get_items() as $item) {
                    if (
                        $item instanceof \WC_Order_Item_Product
                        && $item->get_meta(self::ITEM_CHILD_FLAG) !== 'yes'
                        && (int) $item->get_product_id() > 0
                    ) {
                        $item->add_meta_data((string) $input['label'], (string) $input['value']);
                        $item->save();
                        break;
                    }
                }
            }
        }

        if (!empty($missing)) {
            $order->add_order_note(sprintf(
                /* translators: %s: product names. */
                __('Subscription box notice: these included products no longer exist in the catalog and were added from the stored snapshot: %s', 'arraysubs'),
                implode(', ', $missing)
            ));
        }

        $order->save();
    }

    /**
     * Prefix child rows so order screens and emails read as box contents.
     *
     * WooCommerce's third argument is NOT a plain-text flag — it is
     * `$is_visible` (catalog visibility) on the order-details, admin and
     * structured-data call sites, and a hard-coded `false` in every email
     * template, HTML and plain alike. Reading it as "plain" put `- ` on the
     * admin order screen and pushed raw markup into plain-text emails, so the
     * decoration is now markup-free and renders correctly in every context.
     *
     * @param string         $name Item name, possibly already wrapped in a link.
     * @param \WC_Order_Item $item Order item.
     */
    public function decorateChildItemName($name, $item)
    {
        if (!$item instanceof \WC_Order_Item_Product) {
            return $name;
        }

        if ($item->get_meta(self::ITEM_CHILD_FLAG) !== 'yes') {
            return $name;
        }

        $suffix = $item->get_meta(self::ITEM_FREEBIE_FLAG) === 'yes'
            ? ' (' . __('Free gift', 'arraysubs') . ')'
            : '';

        return '↳ ' . $name . $suffix;
    }
}
