<?php

/**
 * Paddle Checkout Items Trait
 *
 * Split from PaddleGateway.php — verbatim method moves only, no logic changes.
 *
 * @package ArraySubs\Features\AutomaticPayments\Gateways\Paddle\Traits
 */

namespace ArraySubs\Features\AutomaticPayments\Gateways\Paddle\Traits;

defined('ABSPATH') || exit;

use ArraySubs\Features\AutomaticPayments\Services\PaymentMetaNormalizer;
use ArraySubs\Features\SubscriptionBox\Services\BoxConfig;
use ArraySubsPro\Features\SubscriptionBundle\Services\BundleConfig;
use ArraySubs\Supports\GatewayMetaStore;
use ArraySubs\Features\AutomaticPayments\Gateways\Paddle\PaddleTaxResolver;

trait PaddleCheckoutItemsTrait
{
    /**
     * Build Paddle.js checkout items from the order.
     *
     * @param \WC_Order $order               The order.
     * @param array     $plan_switch_context Authenticated plan-switch context, when applicable.
     * @return array{success: bool, items: array, message: string}
     */
    private function buildCheckoutItems(\WC_Order $order, array $plan_switch_context = []): array
    {
        if (! empty($plan_switch_context['valid'])) {
            $price_id = (string) ($plan_switch_context['charge_price_id'] ?? '');

            if (1 !== preg_match('/^pri_[A-Za-z0-9_-]+$/D', $price_id)) {
                return [
                    'success' => false,
                    'items'   => [],
                    'message' => __('The Paddle plan-switch charge could not be prepared.', 'arraysubs'),
                ];
            }

            return [
                'success' => true,
                'items'   => [
                    [
                        'priceId'  => $price_id,
                        'quantity' => 1,
                    ],
                ],
                'message' => '',
            ];
        }

        $items      = [];
        $currency   = strtoupper($order->get_currency() ?: get_woocommerce_currency());
        $line_items = $order->get_items('line_item');
        $composite  = $this->getPaddleCheckoutCompositeContext($order, $line_items);

        if (empty($composite['valid'])) {
            return [
                'success' => false,
                'items'   => [],
                'message' => __('The subscription box or bundle items could not be verified.', 'arraysubs'),
            ];
        }

        foreach ($line_items as $item) {
            if (! empty($composite['children'][spl_object_id($item)])) {
                continue;
            }

            $product = $item->get_product();

            if (! $product) {
                continue;
            }

            $product_id      = $item->get_variation_id() ?: $item->get_product_id();
            $is_subscription = function_exists('arraysubs_is_subscription_product')
                && arraysubs_is_subscription_product($product_id);

            if ($is_subscription) {
                $owner = (array) ($composite['owners'][spl_object_id($item)] ?? []);
                $subscription_id = (int) ($owner['subscription_id'] ?? 0);

                if ($subscription_id <= 0) {
                    return [
                        'success' => false,
                        'items'   => [],
                        'message' => __('The billable subscription owner could not be verified.', 'arraysubs'),
                    ];
                }

                $price_result = ! empty($owner['dynamic_contract'])
                    ? $this->getDynamicSubscriptionCheckoutPriceId(
                        $product,
                        $subscription_id,
                        (array) $owner['dynamic_contract']
                    )
                    : $this->getBoundSubscriptionCheckoutPriceId(
                        $product,
                        $subscription_id
                    );
            } else {
                $quantity    = max(1, (int) $item->get_quantity());
                // The gross the order records for this line, not its net. Paddle
                // is told its prices are tax-inclusive, so any line sent as net
                // would undercharge and then fail the exact amount check.
                $line_gross  = (float) $item->get_total() + (float) $item->get_total_tax();
                $unit_amount = $line_gross / $quantity;
                $price_result = $this->getOneTimeCheckoutPriceId($product, $unit_amount, $currency);
            }

            if (! $price_result['success']) {
                return [
                    'success' => false,
                    'items'   => [],
                    'message' => $price_result['message'],
                ];
            }

            $items[] = [
                'priceId'  => $price_result['price_id'],
                'quantity' => max(1, (int) $item->get_quantity()),
            ];
        }

        if (empty($items)) {
            return [
                'success' => false,
                'items'   => [],
                'message' => __('No valid items found for Paddle checkout.', 'arraysubs'),
            ];
        }

        // Fee and shipping lines are real money on the order. Reading only
        // `line_item` left them out of the Paddle transaction entirely, so the
        // customer was undercharged *and* the order could never complete: every
        // completion gate demands Paddle's grand_total equal $order->get_total()
        // exactly. Each becomes its own one-time Paddle price.
        $extra = $this->buildPaddleAncillaryCheckoutItems($order, $currency);

        if (! $extra['success']) {
            return [
                'success' => false,
                'items'   => [],
                'message' => $extra['message'],
            ];
        }

        $items = array_merge($items, $extra['items']);

        // Paddle accepts 1–100 items per transaction.
        if (count($items) > 100) {
            return [
                'success' => false,
                'items'   => [],
                'message' => __('This order has too many separate lines for Paddle to process in one checkout.', 'arraysubs'),
            ];
        }

        return [
            'success' => true,
            'items'   => $items,
            'message' => '',
        ];
    }

    /**
     * Build Paddle items for an order's fee and shipping lines.
     *
     * The amount sent is each line's **gross**, because ArraySubs pins
     * `tax_mode: internal` on the prices it creates — see PaddleTaxResolver.
     *
     * @param \WC_Order $order    Checkout order.
     * @param string    $currency Order currency.
     * @return array{success: bool, items: array<int, array<string, mixed>>, message: string}
     */
    private function buildPaddleAncillaryCheckoutItems(\WC_Order $order, string $currency): array
    {
        $lines = array_merge(
            array_values($order->get_items('fee')),
            array_values($order->get_items('shipping'))
        );

        if ([] === $lines) {
            return ['success' => true, 'items' => [], 'message' => ''];
        }

        // Every generated price hangs off a product, so an order with fee or
        // shipping lines needs one to anchor them to.
        $anchor = $this->resolvePaddleAncillaryAnchorProduct($order);

        if (! $anchor instanceof \WC_Product) {
            return [
                'success' => false,
                'items'   => [],
                'message' => __('The fee and shipping lines on this order could not be prepared for Paddle.', 'arraysubs'),
            ];
        }

        $items = [];

        foreach ($lines as $line) {
            $gross = round(
                (float) $line->get_total() + (float) $line->get_total_tax(),
                wc_get_price_decimals()
            );

            // A zero or negative line has nothing to charge. Paddle cannot take
            // a negative price, so a discount expressed as a negative fee is
            // refused rather than silently dropped — dropping it would overcharge.
            if ($gross < 0) {
                return [
                    'success' => false,
                    'items'   => [],
                    'message' => __('Paddle cannot process a negative fee line. Please use a coupon for discounts.', 'arraysubs'),
                ];
            }

            if ($gross <= 0) {
                continue;
            }

            $label = $line->get_name();
            $label = '' !== trim((string) $label)
                ? (string) $label
                : ($line instanceof \WC_Order_Item_Shipping
                    ? __('Shipping', 'arraysubs')
                    : __('Fee', 'arraysubs'));

            $price = $this->getOneTimeCheckoutPriceId($anchor, $gross, $currency, $label);

            if (! $price['success']) {
                return [
                    'success' => false,
                    'items'   => [],
                    'message' => $price['message'],
                ];
            }

            $items[] = [
                'priceId'  => $price['price_id'],
                'quantity' => 1,
            ];
        }

        return ['success' => true, 'items' => $items, 'message' => ''];
    }

    /**
     * The product a fee or shipping price should be attached to.
     *
     * Prefers the order's subscription product so the generated prices sit
     * beside the thing they belong to in Paddle's catalogue.
     *
     * @param \WC_Order $order Checkout order.
     * @return \WC_Product|null
     */
    private function resolvePaddleAncillaryAnchorProduct(\WC_Order $order): ?\WC_Product
    {
        $fallback = null;

        foreach ($order->get_items('line_item') as $item) {
            $product = $item->get_product();

            if (! $product instanceof \WC_Product) {
                continue;
            }

            if (null === $fallback) {
                $fallback = $product;
            }

            $product_id = (int) ($item->get_variation_id() ?: $item->get_product_id());

            if (
                function_exists('arraysubs_is_subscription_product')
                && arraysubs_is_subscription_product($product_id)
            ) {
                return $product;
            }
        }

        return $fallback;
    }

    /**
     * Authenticate Box/Bundle checkout groups and identify display-only lines.
     *
     * A child is excludable only when one canonical subscription owner, its
     * frozen snapshot, and the exact materialized child multiset all agree.
     * Any malformed or partial composite structure fails the checkout closed.
     *
     * @param \WC_Order $order      Initial checkout order.
     * @param array     $line_items Order product line items.
     * @return array{valid: bool, children: array<int, bool>}
     */
    private function getPaddleCheckoutCompositeContext(
        \WC_Order $order,
        array $line_items
    ): array {
        $groups = [];
        $child_items = [];
        $claimed_subscription_ids = [];
        $owners = [];
        $top_level_item_count = 0;

        foreach ($line_items as $item) {
            if (! $item instanceof \WC_Order_Item_Product) {
                return ['valid' => false, 'children' => []];
            }

            $box_flag = (string) $item->get_meta('_arraysubs_box_child', true);
            $bundle_flag = (string) $item->get_meta('_arraysubs_bundle_child', true);

            if (
                ! in_array($box_flag, ['', 'yes'], true)
                || ! in_array($bundle_flag, ['', 'yes'], true)
                || ('yes' === $box_flag && 'yes' === $bundle_flag)
            ) {
                return ['valid' => false, 'children' => []];
            }

            if ('yes' === $box_flag || 'yes' === $bundle_flag) {
                $child_items[] = $item;
                continue;
            }

            $top_level_item_count++;

            $product = $item->get_product();
            $base_product_id = (int) $item->get_product_id();
            $effective_product_id = (int) ($item->get_variation_id() ?: $base_product_id);
            $is_box = $product instanceof \WC_Product
                && class_exists(BoxConfig::class)
                && BoxConfig::isBoxProduct($product);
            $is_bundle = $product instanceof \WC_Product
                && class_exists(BundleConfig::class)
                && BundleConfig::isBundleProduct($product);
            $box_contents = (string) $item->get_meta(self::BOX_CONTENTS_META, true);
            $bundle_contents = (string) $item->get_meta(self::BUNDLE_CONTENTS_META, true);
            $box_parent = (string) $item->get_meta('_arraysubs_box_parent_key', true);
            $bundle_parent = (string) $item->get_meta('_arraysubs_bundle_parent_key', true);
            $freebie_flag = (string) $item->get_meta('_arraysubs_box_freebie', true);

            if ($is_box && $is_bundle) {
                return ['valid' => false, 'children' => []];
            }

            if (! $is_box && ! $is_bundle) {
                if (
                    '' !== $box_contents
                    || '' !== $bundle_contents
                    || '' !== $box_parent
                    || '' !== $bundle_parent
                    || '' !== $freebie_flag
                ) {
                    return ['valid' => false, 'children' => []];
                }


                $is_subscription = function_exists('arraysubs_is_subscription_product')
                    && arraysubs_is_subscription_product($effective_product_id);
                $raw_subscription_id = $this->getPersistedPaddleOrderItemSubscriptionId($item);
                $subscription_id = $this->getStrictPositiveInteger(
                    $raw_subscription_id
                );

                if (
                    ($is_subscription && $subscription_id <= 0)
                    || (! $is_subscription && '' !== (string) $raw_subscription_id)
                    || ($is_subscription && ! $this->isCanonicalPaddleCheckoutSubscriptionOwner(
                        $order,
                        $item,
                        $subscription_id
                    ))
                ) {
                    return ['valid' => false, 'children' => []];
                }

                if ($is_subscription) {
                    $dynamic_contract = [];
                    if ($this->isZeroTotalPaddleOrder($order)) {
                        $dynamic_contract = $this->getPaddleZeroTotalTrialContract(
                            $order,
                            $item,
                            $subscription_id
                        );
                        if (empty($dynamic_contract['valid'])) {
                            return ['valid' => false, 'children' => []];
                        }
                    }

                    $owners[spl_object_id($item)] = [
                        'subscription_id' => $subscription_id,
                        'dynamic_contract' => $dynamic_contract,
                    ];
                    $claimed_subscription_ids[$subscription_id] = true;
                }
                continue;
            }

            $type = $is_box ? 'box' : 'bundle';
            $contents_json = $is_box ? $box_contents : $bundle_contents;
            $other_contents = $is_box ? $bundle_contents : $box_contents;
            $parent_key = $is_box ? $box_parent : $bundle_parent;
            $other_parent = $is_box ? $bundle_parent : $box_parent;
            $subscription_id = $this->getStrictPositiveInteger(
                $this->getPersistedPaddleOrderItemSubscriptionId($item)
            );

            if (
                '' === $contents_json
                || '' !== $other_contents
                || '' === $parent_key
                || '' !== $other_parent
                || '' !== $freebie_flag
                || $subscription_id <= 0
                || isset($groups[$parent_key])
                || isset($claimed_subscription_ids[$subscription_id])
                || ! $this->isCanonicalPaddleCheckoutCompositeOwner(
                    $order,
                    $item,
                    $subscription_id,
                    $type,
                    $contents_json
                )
            ) {
                return ['valid' => false, 'children' => []];
            }

            $expectation = $this->buildPaddleCompositeChildExpectation(
                $type,
                $contents_json,
                $effective_product_id
            );

            if (empty($expectation['valid'])) {
                return ['valid' => false, 'children' => []];
            }

            $dynamic_contract = $this->getPaddleCompositeRecurringContract(
                $order,
                $item,
                $subscription_id,
                $type,
                $contents_json
            );

            if (empty($dynamic_contract['valid'])) {
                return ['valid' => false, 'children' => []];
            }

            $expectation['subscription_id'] = $subscription_id;
            $groups[$parent_key] = $expectation;
            $claimed_subscription_ids[$subscription_id] = true;
            $owners[spl_object_id($item)] = [
                'subscription_id'  => $subscription_id,
                'dynamic_contract' => $dynamic_contract,
            ];
        }

        $actual_children = [];
        $excluded_children = [];
        $child_subscription_ids = [];
        $group_child_subscription_ids = [];

        foreach ($child_items as $item) {
            $box_flag = (string) $item->get_meta('_arraysubs_box_child', true);
            $type = 'yes' === $box_flag ? 'box' : 'bundle';
            $parent_key = (string) $item->get_meta(
                'box' === $type
                    ? '_arraysubs_box_parent_key'
                    : '_arraysubs_bundle_parent_key',
                true
            );

            if ('' === $parent_key || ! isset($groups[$parent_key])) {
                return ['valid' => false, 'children' => []];
            }

            $child = $this->getValidatedPaddleCompositeDisplayChild(
                $item,
                $parent_key,
                $groups[$parent_key],
                $order,
                (int) $groups[$parent_key]['subscription_id']
            );

            if (empty($child['valid'])) {
                return ['valid' => false, 'children' => []];
            }

            $child_key = (string) $child['key'];
            $actual_children[$parent_key][$child_key] =
                ($actual_children[$parent_key][$child_key] ?? 0)
                + (int) $child['quantity'];
            $excluded_children[spl_object_id($item)] = true;

            $child_subscription_id = (int) ($child['subscription_id'] ?? 0);
            if ($child_subscription_id > 0) {
                if (isset($child_subscription_ids[$child_subscription_id])) {
                    return ['valid' => false, 'children' => []];
                }

                $child_subscription_ids[$child_subscription_id] = true;
                $group_child_subscription_ids[$parent_key][] = $child_subscription_id;
            }
        }

        foreach ($groups as $parent_key => $expectation) {
            $expected = (array) ($expectation['children'] ?? []);
            $actual = (array) ($actual_children[$parent_key] ?? []);
            ksort($expected, SORT_STRING);
            ksort($actual, SORT_STRING);

            if ($expected !== $actual) {
                return ['valid' => false, 'children' => []];
            }

            $parent_subscription_id = (int) ($expectation['subscription_id'] ?? 0);
            $indexed_child_ids = $this->getStrictPaddleCompositeChildIndex(
                $parent_subscription_id,
                (string) ($expectation['type'] ?? '')
            );
            $actual_child_ids = (array) ($group_child_subscription_ids[$parent_key] ?? []);

            if (null === $indexed_child_ids || $indexed_child_ids !== $actual_child_ids) {
                return ['valid' => false, 'children' => []];
            }
        }

        $linked_subscriptions = PaymentMetaNormalizer::findSubscriptionIdsForOrder(
            $order->get_id()
        );
        $charge_owners = PaymentMetaNormalizer::findChargeOwnerSubscriptionIdsForOrder(
            $order->get_id()
        );
        $expected_linked = array_values(array_unique(array_merge(
            array_map('intval', array_keys($claimed_subscription_ids)),
            array_map('intval', array_keys($child_subscription_ids))
        )));
        $strict_order_index = $this->getStrictPaddleOrderSubscriptionIndex($order);
        sort($linked_subscriptions, SORT_NUMERIC);
        sort($charge_owners, SORT_NUMERIC);
        sort($expected_linked, SORT_NUMERIC);
        $has_subscription = ! empty($claimed_subscription_ids);
        $billing_owners = $charge_owners;
        $billing_owner_mode = 'positive';

        if (
            $has_subscription
            && empty($charge_owners)
            && $this->isZeroTotalPaddleOrder($order)
        ) {
            $zero_owner_ids = array_map('intval', array_keys($claimed_subscription_ids));
            $zero_owner_contract = [];

            if (1 === count($zero_owner_ids) && 1 === $top_level_item_count) {
                foreach ($owners as $owner) {
                    if ((int) ($owner['subscription_id'] ?? 0) === $zero_owner_ids[0]) {
                        $zero_owner_contract = (array) ($owner['dynamic_contract'] ?? []);
                        break;
                    }
                }
            }

            if (
                1 !== count($zero_owner_ids)
                || empty($zero_owner_contract['valid'])
                || (int) ($zero_owner_contract['trial_length'] ?? 0) <= 0
            ) {
                return ['valid' => false, 'children' => []];
            }

            $billing_owners = $zero_owner_ids;
            $billing_owner_mode = 'zero_trial';
        }

        if (! $has_subscription) {
            if (! empty($linked_subscriptions) || ! empty($charge_owners)) {
                return ['valid' => false, 'children' => []];
            }
        } elseif (
            null === $strict_order_index
            || $linked_subscriptions !== $expected_linked
            || $strict_order_index !== $expected_linked
            || 1 !== count($billing_owners)
            || ! isset($claimed_subscription_ids[$billing_owners[0]])
        ) {
            return ['valid' => false, 'children' => []];
        }

        return [
            'valid'                => true,
            'children'             => $excluded_children,
            'owners'               => $owners,
            'linked_subscriptions' => $linked_subscriptions,
            'charge_owners'        => $charge_owners,
            'billing_owners'       => $billing_owners,
            'billing_owner_mode'   => $billing_owner_mode,
        ];
    }

    /**
     * Verify one composite owner against its durable initial-order subscription.
     *
     * @param \WC_Order              $order           Initial checkout order.
     * @param \WC_Order_Item_Product $item            Candidate owner line.
     * @param int                    $subscription_id Linked subscription ID.
     * @param string                 $type            Composite type.
     * @param string                 $contents_json   Frozen line snapshot.
     * @return bool True only for the exact canonical relationship.
     */
    private function isCanonicalPaddleCheckoutCompositeOwner(
        \WC_Order $order,
        \WC_Order_Item_Product $item,
        int $subscription_id,
        string $type,
        string $contents_json
    ): bool {
        if (
            $order->get_id() <= 0
            || $item->get_id() <= 0
            || $this->id !== $order->get_payment_method()
            || '' !== (string) $order->get_meta('_is_renewal_order', true)
            || ! function_exists('arraysubs_get_subscription')
            || ! function_exists('arraysubs_subscription_matches_order_customer')
        ) {
            return false;
        }

        $subscription = arraysubs_get_subscription($subscription_id);
        $indexed_values = $order->get_meta('_subscription_ids', true);
        if (! is_array($indexed_values)) {
            return false;
        }

        $indexed_ids = [];
        foreach ($indexed_values as $indexed_value) {
            $indexed_id = $this->getStrictPositiveInteger($indexed_value);
            if ($indexed_id <= 0 || in_array($indexed_id, $indexed_ids, true)) {
                return false;
            }
            $indexed_ids[] = $indexed_id;
        }

        $product_id = (int) $item->get_product_id();
        $variation_id = (int) $item->get_variation_id();
        $stored_variation_id = $this->getStrictNonNegativeInteger(
            get_post_meta($subscription_id, '_variation_id', true)
        );
        $effective_product_id = $variation_id > 0 ? $variation_id : $product_id;
        $quantity = $this->getStrictPositiveInteger($item->get_quantity());
        $stored_quantity = $this->getStrictPositiveInteger(
            get_post_meta($subscription_id, '_quantity', true)
        );
        $meta_key = 'box' === $type ? self::BOX_CONTENTS_META : self::BUNDLE_CONTENTS_META;
        $other_meta_key = 'box' === $type ? self::BUNDLE_CONTENTS_META : self::BOX_CONTENTS_META;
        $stored_contents = (string) get_post_meta($subscription_id, $meta_key, true);

        return $subscription instanceof \WP_Post
            && 'arraysubs_data' === $subscription->post_type
            && in_array($subscription_id, $indexed_ids, true)
            && $order->get_id() === $this->getStrictPositiveInteger(
                get_post_meta($subscription_id, '_parent_order_id', true)
            )
            && arraysubs_subscription_matches_order_customer($order, $subscription_id)
            && $product_id === $this->getStrictPositiveInteger(
                get_post_meta($subscription_id, '_product_id', true)
            )
            && $variation_id === $stored_variation_id
            && $quantity > 0
            && $quantity === $stored_quantity
            && function_exists('arraysubs_is_subscription_product')
            && arraysubs_is_subscription_product($effective_product_id)
            && $this->id === (string) get_post_meta($subscription_id, '_payment_method', true)
            && hash_equals(
                strtoupper((string) $order->get_currency()),
                strtoupper((string) get_post_meta($subscription_id, '_currency', true))
            )
            && '' !== $stored_contents
            && hash_equals($contents_json, $stored_contents)
            && '' === (string) get_post_meta($subscription_id, $other_meta_key, true);
    }

    /**
     * Determine whether an order has an exact zero monetary total.
     *
     * @param \WC_Order $order Order.
     * @return bool
     */
    private function isZeroTotalPaddleOrder(\WC_Order $order): bool
    {
        $total = wc_format_decimal($order->get_total(), wc_get_price_decimals());

        return '' !== $total && 0.0 === (float) $total;
    }

    /**
     * Authenticate the one recurring contract allowed behind a zero checkout.
     *
     * A zero initial order is not enough: generic coupons must not be treated
     * as a provider trial. The durable subscription snapshot must prove a
     * native free trial, no signup fee, a positive recurring amount, and an
     * exact allowed schedule. The returned contract is also fingerprinted into
     * the Paddle price, including its trial period.
     *
     * @param \WC_Order              $order           Initial order.
     * @param \WC_Order_Item_Product $item            Canonical owner line.
     * @param int                    $subscription_id Subscription ID.
     * @return array
     */
    private function getPaddleZeroTotalTrialContract(
        \WC_Order $order,
        \WC_Order_Item_Product $item,
        int $subscription_id
    ): array {
        $invalid = [
            'valid'        => false,
            'amount'       => '',
            'minor_amount' => '',
            'currency'     => '',
            'period'       => '',
            'interval'     => 0,
            'trial_length' => 0,
            'trial_period' => '',
        ];
        $trial_length = $this->getStrictPositiveInteger(get_post_meta(
            $subscription_id,
            '_trial_length',
            true
        ));
        $trial_period = sanitize_key((string) get_post_meta(
            $subscription_id,
            '_trial_period',
            true
        ));
        $period = sanitize_key((string) get_post_meta(
            $subscription_id,
            '_billing_period',
            true
        ));
        $interval = $this->getStrictPositiveInteger(get_post_meta(
            $subscription_id,
            '_billing_interval',
            true
        ));
        $quantity = $this->getStrictPositiveInteger(get_post_meta(
            $subscription_id,
            '_quantity',
            true
        ));
        $recurring_amount = get_post_meta($subscription_id, '_recurring_amount', true);
        $subscription_price = get_post_meta($subscription_id, '_subscription_price', true);
        $currency = strtoupper(trim((string) get_post_meta(
            $subscription_id,
            '_currency',
            true
        )));

        if (
            ! $this->isZeroTotalPaddleOrder($order)
            || ! $this->isZeroValuePaddleCompositeDisplayChild($item)
            || ! empty($order->get_items(['fee', 'shipping']))
            || ! $this->isStrictZeroPaddleAmount(
                get_post_meta($subscription_id, '_signup_fee', true)
            )
            || $trial_length <= 0
            || ! in_array($trial_period, ['day', 'week', 'month', 'year'], true)
            || ! in_array($period, ['day', 'week', 'month', 'year'], true)
            || $interval <= 0
            || $quantity <= 0
            || ! is_numeric($recurring_amount)
            || ! is_numeric($subscription_price)
            || (float) $recurring_amount <= 0
            || ! hash_equals(
                wc_format_decimal((string) $recurring_amount, wc_get_price_decimals()),
                wc_format_decimal((string) $subscription_price, wc_get_price_decimals())
            )
            || 1 !== preg_match('/^[A-Z]{3}$/D', $currency)
            || ! hash_equals($currency, strtoupper((string) $order->get_currency()))
            || 'arraysubs-trial' !== (string) get_post_status($subscription_id)
        ) {
            return $invalid;
        }

        $amount = wc_format_decimal((string) $recurring_amount, wc_get_price_decimals());
        $minor_amount = $this->formatAmountForPaddle($amount, $currency);
        if (1 !== preg_match('/^[1-9][0-9]*$/D', $minor_amount)) {
            return $invalid;
        }

        return [
            'valid'        => true,
            'amount'       => $amount,
            'minor_amount' => $minor_amount,
            'currency'     => $currency,
            'period'       => $period,
            'interval'     => $interval,
            'trial_length' => $trial_length,
            'trial_period' => $trial_period,
        ];
    }

    /**
     * Authenticate the immutable recurring contract frozen for a composite.
     *
     * @param \WC_Order              $order           Initial order.
     * @param \WC_Order_Item_Product $item            Composite owner line.
     * @param int                    $subscription_id Parent subscription ID.
     * @param string                 $type            Composite type.
     * @param string                 $contents_json   Frozen contents snapshot.
     * @return array{valid: bool, amount: string, minor_amount: string, currency: string, period: string, interval: int}
     */
    private function getPaddleCompositeRecurringContract(
        \WC_Order $order,
        \WC_Order_Item_Product $item,
        int $subscription_id,
        string $type,
        string $contents_json
    ): array {
        $invalid = [
            'valid'        => false,
            'amount'       => '',
            'minor_amount' => '',
            'currency'     => '',
            'period'       => '',
            'interval'     => 0,
            'trial_length' => 0,
            'trial_period' => '',
        ];
        $contents = json_decode($contents_json, true);
        $frozen_total = is_array($contents)
            ? ($contents['pricing']['total'] ?? null)
            : null;
        $quantity = $this->getStrictPositiveInteger($item->get_quantity());
        $recurring_amount = get_post_meta($subscription_id, '_recurring_amount', true);
        $currency = strtoupper(trim((string) get_post_meta(
            $subscription_id,
            '_currency',
            true
        )));
        $period = sanitize_key((string) get_post_meta(
            $subscription_id,
            '_billing_period',
            true
        ));
        $interval = $this->getStrictPositiveInteger(get_post_meta(
            $subscription_id,
            '_billing_interval',
            true
        ));

        if (
            ! in_array($type, ['box', 'bundle'], true)
            || ! is_numeric($frozen_total)
            || ! is_numeric($recurring_amount)
            || $quantity <= 0
            || ! in_array($period, ['day', 'week', 'month', 'year'], true)
            || $interval <= 0
            || 1 !== preg_match('/^[A-Z]{3}$/D', $currency)
            || ! hash_equals($currency, strtoupper((string) $order->get_currency()))
        ) {
            return $invalid;
        }

        $decimals = wc_get_price_decimals();
        $frozen_amount = wc_format_decimal((string) $frozen_total, $decimals);
        $unit_amount = wc_format_decimal((string) $recurring_amount, $decimals);
        $expected_total = wc_format_decimal((float) $unit_amount * $quantity, $decimals);
        $minor_amount = $this->formatAmountForPaddle($unit_amount, $currency);

        if (
            (float) $unit_amount <= 0
            || ! hash_equals($frozen_amount, $expected_total)
            || 1 !== preg_match('/^[1-9][0-9]*$/D', $minor_amount)
        ) {
            return $invalid;
        }

        return [
            'valid'        => true,
            'amount'       => $unit_amount,
            'minor_amount' => $minor_amount,
            'currency'     => $currency,
            'period'       => $period,
            'interval'     => $interval,
            'trial_length' => 0,
            'trial_period' => '',
        ];
    }

    /**
     * Get and bind the ordinary product-level recurring Paddle price.
     *
     * @param \WC_Product $product         The product.
     * @param int         $subscription_id Subscription ID.
     * @return array{success: bool, price_id: string, message: string}
     */
    private function getBoundSubscriptionCheckoutPriceId(
        \WC_Product $product,
        int $subscription_id
    ): array
    {
        if ($subscription_id <= 0 || GatewayMetaStore::isDetached($subscription_id)) {
            return [
                'success'  => false,
                'price_id' => '',
                'message'  => __('The Paddle subscription price could not be authenticated.', 'arraysubs'),
            ];
        }

        $context = GatewayMetaStore::captureContext($subscription_id);
        if (is_wp_error($context)) {
            return [
                'success'  => false,
                'price_id' => '',
                'message'  => __('The Paddle subscription price could not be authenticated.', 'arraysubs'),
            ];
        }

        $stored_price_id = trim((string) ($context[self::META_PADDLE_PRICE_ID]['value'] ?? ''));
        if ('' !== $stored_price_id) {
            return 1 === preg_match('/^pri_[A-Za-z0-9_-]+$/D', $stored_price_id)
                ? ['success' => true, 'price_id' => $stored_price_id, 'message' => '']
                : [
                    'success'  => false,
                    'price_id' => '',
                    'message'  => __('The Paddle subscription price binding is invalid.', 'arraysubs'),
                ];
        }

        $product = wc_get_product($product->get_id());
        if (! $product instanceof \WC_Product) {
            return [
                'success'  => false,
                'price_id' => '',
                'message'  => __('The subscription product is no longer available.', 'arraysubs'),
            ];
        }
        $product->read_meta_data(true);

        $contract = $this->getPaddleOrdinaryRecurringContract($product, $subscription_id);
        if (empty($contract['valid'])) {
            return [
                'success'  => false,
                'price_id' => '',
                'message'  => __('The frozen Paddle subscription contract is invalid.', 'arraysubs'),
            ];
        }

        $price_id = '';
        if ($this->currentProductMatchesPaddleContract($product, $contract)) {
            $price_id = $this->getProductSync()->getReadyPriceId($product);
        }

        if (1 === preg_match('/^pri_[A-Za-z0-9_-]+$/D', $price_id)) {
            if ($this->persistPaddleSubscriptionPriceBinding($subscription_id, $price_id)) {
                return [
                    'success'  => true,
                    'price_id' => $price_id,
                    'message'  => '',
                ];
            }

            return [
                'success'  => false,
                'price_id' => '',
                'message'  => __('The Paddle subscription price could not be bound safely.', 'arraysubs'),
            ];
        }

        // The product may have changed after the order and subscription snapshot
        // were committed. Resolve the exact frozen contract instead of charging
        // the current product price or mutating the immutable subscription bind.
        return $this->getDynamicSubscriptionCheckoutPriceId(
            $product,
            $subscription_id,
            $contract
        );
    }

    /**
     * Authenticate the ordinary recurring contract frozen on a subscription.
     *
     * @param \WC_Product $product         Exact order-line product or variation.
     * @param int         $subscription_id Subscription ID.
     * @return array{valid: bool, amount: string, minor_amount: string, currency: string, period: string, interval: int, trial_length: int, trial_period: string}
     */
    private function getPaddleOrdinaryRecurringContract(
        \WC_Product $product,
        int $subscription_id
    ): array {
        $invalid = [
            'valid'        => false,
            'amount'       => '',
            'minor_amount' => '',
            'currency'     => '',
            'period'       => '',
            'interval'     => 0,
            'trial_length' => -1,
            'trial_period' => '',
        ];

        if (! function_exists('arraysubs_get_subscription')) {
            return $invalid;
        }

        $subscription = arraysubs_get_subscription($subscription_id);
        $product_id = $this->getStrictPositiveInteger(
            get_post_meta($subscription_id, '_product_id', true)
        );
        $variation_id = $this->getStrictNonNegativeInteger(
            get_post_meta($subscription_id, '_variation_id', true)
        );
        $quantity = $this->getStrictPositiveInteger(
            get_post_meta($subscription_id, '_quantity', true)
        );
        $recurring_amount = get_post_meta($subscription_id, '_recurring_amount', true);
        $subscription_price = get_post_meta($subscription_id, '_subscription_price', true);
        $currency = strtoupper(trim((string) get_post_meta(
            $subscription_id,
            '_currency',
            true
        )));
        $period = sanitize_key((string) get_post_meta(
            $subscription_id,
            '_billing_period',
            true
        ));
        $interval = $this->getStrictPositiveInteger(get_post_meta(
            $subscription_id,
            '_billing_interval',
            true
        ));
        $trial_length = $this->getStrictNonNegativeInteger(get_post_meta(
            $subscription_id,
            '_trial_length',
            true
        ));
        $trial_period = sanitize_key((string) get_post_meta(
            $subscription_id,
            '_trial_period',
            true
        ));
        $effective_product_id = $variation_id > 0 ? $variation_id : $product_id;

        if (
            ! $subscription instanceof \WP_Post
            || 'arraysubs_data' !== $subscription->post_type
            || (int) $product->get_id() !== $effective_product_id
            || $quantity <= 0
            || ! is_numeric($recurring_amount)
            || ! is_numeric($subscription_price)
            || (float) $recurring_amount <= 0
            || (float) $subscription_price <= 0
            // The two prices are deliberately no longer required to be equal.
            // A subscription with an introductory price, or one that has passed
            // its "different renewal price" threshold, legitimately has an
            // initial price that differs from its recurring one — and requiring
            // equality made both structurally impossible. `_recurring_amount` is
            // the authoritative recurring figure and is what the Paddle price is
            // built from and validated against.
            || 1 !== preg_match('/^[A-Z]{3}$/D', $currency)
            || ! in_array($period, ['day', 'week', 'month', 'year'], true)
            || $interval <= 0
            || $trial_length < 0
            || ($trial_length > 0 && ! in_array($trial_period, ['day', 'week', 'month', 'year'], true))
            || (0 === $trial_length && '' !== $trial_period)
            || $this->id !== (string) get_post_meta($subscription_id, '_payment_method', true)
        ) {
            return $invalid;
        }

        // Paddle is told the price already contains tax, so the amount sent must
        // be the gross WooCommerce will charge. On a tax-inclusive store that is
        // the stored amount unchanged; on a tax-exclusive one the WooCommerce tax
        // for this subscriber's location is added. The rate signature travels in
        // the contract so a different jurisdiction resolves to its own Paddle
        // price rather than reusing one built for someone else's rate.
        $tax = PaddleTaxResolver::resolveInclusiveAmount(
            $product,
            (float) $recurring_amount,
            $this->getPaddleSubscriptionTaxLocation($subscription_id)
        );

        $amount = wc_format_decimal((string) $tax['gross'], wc_get_price_decimals());
        $minor_amount = $this->formatAmountForPaddle($amount, $currency);

        if (1 !== preg_match('/^[1-9][0-9]*$/D', $minor_amount)) {
            return $invalid;
        }

        return [
            'valid'          => true,
            'amount'         => $amount,
            'minor_amount'   => $minor_amount,
            'currency'       => $currency,
            'period'         => $period,
            'interval'       => $interval,
            'trial_length'   => $trial_length,
            'trial_period'   => $trial_period,
            'tax_mode'       => PaddleTaxResolver::getTaxMode(),
            'tax_signature'  => (string) $tax['signature'],
            'net_amount'     => wc_format_decimal((string) $recurring_amount, wc_get_price_decimals()),
        ];
    }

    /**
     * The tax location a subscription's charges resolve to.
     *
     * Taken from the subscription's own checkout order so a renewal price keeps
     * using the jurisdiction the customer actually bought in. Falls back to the
     * store base when no order address is available.
     *
     * @param int $subscription_id Subscription post ID.
     * @return array{country: string, state: string, postcode: string, city: string}
     */
    private function getPaddleSubscriptionTaxLocation(int $subscription_id): array
    {
        $order_id = $this->getStrictNonNegativeInteger(
            get_post_meta($subscription_id, '_parent_order_id', true)
        );

        $order = $order_id > 0 ? wc_get_order($order_id) : null;

        return PaddleTaxResolver::getOrderLocation(
            $order instanceof \WC_Order ? $order : null
        );
    }

    /**
     * Compare the live product contract with an authenticated frozen contract.
     *
     * @param \WC_Product $product  Product or variation.
     * @param array       $contract Frozen subscription contract.
     * @return bool
     */
    private function currentProductMatchesPaddleContract(
        \WC_Product $product,
        array $contract
    ): bool {
        if (! function_exists('arraysubs_get_product_subscription_data')) {
            return false;
        }

        $subscription_data = arraysubs_get_product_subscription_data($product);
        if (! is_array($subscription_data)) {
            return false;
        }

        $price = (string) ($subscription_data['price'] ?? '');
        $currency = strtoupper((string) get_woocommerce_currency());
        $trial_length = $this->getStrictNonNegativeInteger(
            (string) ($subscription_data['trial_length'] ?? '0')
        );
        $trial_period = $trial_length > 0
            ? sanitize_key((string) ($subscription_data['trial_period'] ?? ''))
            : '';

        // The catalogue price is built at the store's base tax location, so the
        // comparison has to be made against that same gross. A subscriber in a
        // different jurisdiction simply will not match here and resolves to a
        // dynamic price carrying their own rate — which is the correct outcome,
        // not a miss.
        $catalog_gross = is_numeric($price)
            ? PaddleTaxResolver::resolveInclusiveAmount(
                $product,
                (float) $price,
                PaddleTaxResolver::getBaseLocation()
            )['gross']
            : 0.0;

        return is_numeric($price)
            && (float) $price > 0
            && $trial_length >= 0
            && hash_equals(
                (string) ($contract['minor_amount'] ?? ''),
                $this->formatAmountForPaddle((string) $catalog_gross, $currency)
            )
            && hash_equals((string) ($contract['currency'] ?? ''), $currency)
            && hash_equals(
                (string) ($contract['period'] ?? ''),
                sanitize_key((string) ($subscription_data['period'] ?? ''))
            )
            && (int) ($contract['interval'] ?? 0) === (int) ($subscription_data['interval'] ?? 0)
            && (int) ($contract['trial_length'] ?? -1) === $trial_length
            && hash_equals((string) ($contract['trial_period'] ?? ''), $trial_period);
    }

    /**
     * Get or create a selection-specific recurring Paddle price.
     *
     * @param \WC_Product $product         Composite owner product.
     * @param int         $subscription_id Parent subscription ID.
     * @param array       $contract        Authenticated immutable contract.
     * @return array{success: bool, price_id: string, message: string}
     */
    private function getDynamicSubscriptionCheckoutPriceId(
        \WC_Product $product,
        int $subscription_id,
        array $contract
    ): array {
        $contract_data = [
            'version'       => 1,
            'environment'   => $this->isTestMode() ? 'sandbox' : 'production',
            'wc_product_id' => (int) $product->get_id(),
            'amount'        => (string) ($contract['minor_amount'] ?? ''),
            'currency'      => (string) ($contract['currency'] ?? ''),
            'period'        => (string) ($contract['period'] ?? ''),
            'interval'      => (int) ($contract['interval'] ?? 0),
            'trial_length'  => (int) ($contract['trial_length'] ?? 0),
            'trial_period'  => sanitize_key((string) ($contract['trial_period'] ?? '')),
            // Part of the fingerprint: a price created under a different tax
            // mode or a different WooCommerce rate is a different price.
            'tax_mode'      => (string) ($contract['tax_mode'] ?? PaddleTaxResolver::getTaxMode()),
            'tax_signature' => (string) ($contract['tax_signature'] ?? 'none'),
        ];

        if (
            $contract_data['wc_product_id'] <= 0
            || 1 !== preg_match('/^[1-9][0-9]*$/D', $contract_data['amount'])
            || ! in_array($contract_data['tax_mode'], ['internal', 'external', 'account_setting'], true)
            || '' === $contract_data['tax_signature']
            || 1 !== preg_match('/^[A-Z]{3}$/D', $contract_data['currency'])
            || ! in_array($contract_data['period'], ['day', 'week', 'month', 'year'], true)
            || $contract_data['interval'] <= 0
            || $contract_data['trial_length'] < 0
            || (
                $contract_data['trial_length'] > 0
                && ! in_array(
                    $contract_data['trial_period'],
                    ['day', 'week', 'month', 'year'],
                    true
                )
            )
            || (0 === $contract_data['trial_length'] && '' !== $contract_data['trial_period'])
        ) {
            return [
                'success'  => false,
                'price_id' => '',
                'message'  => __('The subscription selection billing contract is invalid.', 'arraysubs'),
            ];
        }

        $price_result = $this->withPaddleRecurringPriceLock(
            (string) $contract_data['environment'],
            (int) $contract_data['wc_product_id'],
            function () use ($product, $contract_data) {
                $fresh_product = wc_get_product($product->get_id());
                if (! $fresh_product instanceof \WC_Product) {
                    return [
                        'success'  => false,
                        'price_id' => '',
                        'message'  => __('The subscription product is no longer available.', 'arraysubs'),
                    ];
                }

                $fresh_product->read_meta_data(true);
                $paddle_product_id = $this->resolvePaddleProductIdUnderLock($fresh_product);
                if (1 !== preg_match('/^pro_[A-Za-z0-9_-]+$/D', $paddle_product_id)) {
                    return [
                        'success'  => false,
                        'price_id' => '',
                        'message'  => __('Unable to create Paddle product for the subscription selection.', 'arraysubs'),
                    ];
                }

                $fingerprint_data = array_merge(
                    $contract_data,
                    ['product_id' => $paddle_product_id]
                );
                $fingerprint = hash(
                    'sha256',
                    (string) wp_json_encode($fingerprint_data)
                );

                return $this->resolveDynamicPaddlePriceUnderLock(
                    $fresh_product,
                    $paddle_product_id,
                    $fingerprint,
                    $fingerprint_data
                );
            }
        );

        if (
            is_wp_error($price_result)
            || ! is_array($price_result)
            || empty($price_result['success'])
        ) {
            return [
                'success'  => false,
                'price_id' => '',
                'message'  => __('The Paddle price could not be resolved safely. Please retry.', 'arraysubs'),
            ];
        }

        $price_id = (string) ($price_result['price_id'] ?? '');
        if (! $this->persistPaddleSubscriptionPriceBinding($subscription_id, $price_id)) {
            return [
                'success'  => false,
                'price_id' => '',
                'message'  => __('The Paddle subscription price could not be bound safely.', 'arraysubs'),
            ];
        }

        return ['success' => true, 'price_id' => $price_id, 'message' => ''];
    }

    /**
     * Resolve one fingerprinted dynamic price while holding its global lock.
     *
     * @param \WC_Product $product           Composite owner product.
     * @param string      $paddle_product_id Remote product ID.
     * @param string      $fingerprint       Immutable contract fingerprint.
     * @param array       $contract          Fingerprinted contract fields.
     * @return array{success: bool, price_id: string, message: string}
     */
    private function resolveDynamicPaddlePriceUnderLock(
        \WC_Product $product,
        string $paddle_product_id,
        string $fingerprint,
        array $contract
    ): array {
        $fresh_product = wc_get_product($product->get_id());
        if (! $fresh_product instanceof \WC_Product) {
            return [
                'success'  => false,
                'price_id' => '',
                'message'  => __('The subscription product is no longer available.', 'arraysubs'),
            ];
        }

        $fresh_product->read_meta_data(true);
        $cache = $fresh_product->get_meta(self::META_PADDLE_RECURRING_PRICE_CACHE, true);
        $cache = is_array($cache) ? $cache : [];
        $entry = is_array($cache[$fingerprint] ?? null) ? $cache[$fingerprint] : [];
        $cached_price_id = trim((string) ($entry['price_id'] ?? ''));

        if (
            'ready' === (string) ($entry['state'] ?? '')
            && $this->paddleDynamicPriceEntryMatches(
                $entry,
                $fingerprint,
                $contract
            )
            && 1 === preg_match('/^pri_[A-Za-z0-9_-]+$/D', $cached_price_id)
        ) {
            return ['success' => true, 'price_id' => $cached_price_id, 'message' => ''];
        }

        $creating_owner = 'creating' === (string) ($entry['state'] ?? '')
            && hash_equals($fingerprint, (string) ($entry['fingerprint'] ?? ''))
            && $contract === (array) ($entry['contract'] ?? [])
            && '' !== trim((string) ($entry['owner_token'] ?? ''));

        $reconciled = $this->findExactDynamicPaddlePrices(
            $paddle_product_id,
            $fingerprint,
            $contract
        );
        if (is_wp_error($reconciled)) {
            return [
                'success'  => false,
                'price_id' => '',
                'message'  => $reconciled->get_error_message(),
            ];
        }

        if (1 === count($reconciled)) {
            $price_id = (string) $reconciled[0];
            $cache[$fingerprint] = $this->buildPaddleDynamicPriceCacheEntry(
                'ready',
                $fingerprint,
                $contract,
                $price_id,
                ''
            );

            return $this->persistPaddleDynamicPriceCache(
                $fresh_product,
                $cache,
                $fingerprint,
                'ready'
            )
                ? ['success' => true, 'price_id' => $price_id, 'message' => '']
                : [
                    'success'  => false,
                    'price_id' => '',
                    'message'  => __('The reconciled Paddle price could not be cached.', 'arraysubs'),
                ];
        }

        if (! empty($reconciled)) {
            return [
                'success'  => false,
                'price_id' => '',
                'message'  => __('Multiple Paddle prices match this subscription selection.', 'arraysubs'),
            ];
        }

        // A prior POST with no authoritative response is ambiguous. The
        // fingerprint is poisoned until reconciliation finds its exact price;
        // blindly retrying would create a second recurring price.
        if ('creating' === (string) ($entry['state'] ?? '')) {
            return [
                'success'  => false,
                'price_id' => '',
                'message'  => __('Paddle price creation is awaiting safe reconciliation.', 'arraysubs'),
            ];
        }

        $owner_token = wp_generate_uuid4();
        $cache[$fingerprint] = $this->buildPaddleDynamicPriceCacheEntry(
            'creating',
            $fingerprint,
            $contract,
            '',
            $owner_token
        );

        if (! $this->persistPaddleDynamicPriceCache(
            $fresh_product,
            $cache,
            $fingerprint,
            'creating',
            $owner_token
        )) {
            return [
                'success'  => false,
                'price_id' => '',
                'message'  => __('Paddle price creation could not be reserved safely.', 'arraysubs'),
            ];
        }

        $price_params = [
            'product_id'    => $paddle_product_id,
            'description'   => sprintf(
                /* translators: 1: product name, 2: interval, 3: period. */
                __('%1$s selection — every %2$d %3$s', 'arraysubs'),
                $product->get_name(),
                (int) $contract['interval'],
                (string) $contract['period']
            ),
            'billing_cycle' => [
                'interval'  => (string) $contract['period'],
                'frequency' => (int) $contract['interval'],
            ],
            // Never left to the account default: the same code must not behave
            // differently on two merchants' Paddle accounts.
            'tax_mode'      => (string) $contract['tax_mode'],
            'unit_price'    => [
                'amount'        => (string) $contract['amount'],
                'currency_code' => (string) $contract['currency'],
            ],
            'custom_data'   => [
                'arraysubs_price_fingerprint' => $fingerprint,
            ],
        ];

        if ((int) ($contract['trial_length'] ?? 0) > 0) {
            $price_params['trial_period'] = [
                'interval'  => (string) $contract['trial_period'],
                'frequency' => (int) $contract['trial_length'],
            ];
        }

        $price_result = $this->getApi()->createPrice($price_params);

        if (is_wp_error($price_result)) {
            $error_data = $price_result->get_error_data();
            $status_code = is_array($error_data) ? (int) ($error_data['status_code'] ?? 0) : 0;

            if ($this->isDefinitivePaddleCreateFailure($status_code)) {
                unset($cache[$fingerprint]);
                $this->persistPaddleDynamicPriceCache(
                    $fresh_product,
                    $cache,
                    $fingerprint,
                    'absent'
                );
            }

            return [
                'success'  => false,
                'price_id' => '',
                'message'  => __('Paddle price creation failed. Please retry.', 'arraysubs'),
            ];
        }

        // Surface an account-level tax-mode override before the contract check
        // rejects the price, so the operator sees the cause rather than a
        // generic "invalid price".
        PaddleTaxResolver::recordTaxModeDrift((string) ($price_result['tax_mode'] ?? ''));

        if (! $this->paddleDynamicPriceObjectMatches(
            $price_result,
            $paddle_product_id,
            $fingerprint,
            $contract
        )) {
            return [
                'success'  => false,
                'price_id' => '',
                'message'  => __('Paddle returned an invalid recurring price.', 'arraysubs'),
            ];
        }

        $price_id = (string) $price_result['id'];
        $cache[$fingerprint] = $this->buildPaddleDynamicPriceCacheEntry(
            'ready',
            $fingerprint,
            $contract,
            $price_id,
            ''
        );

        if (! $this->persistPaddleDynamicPriceCache(
            $fresh_product,
            $cache,
            $fingerprint,
            'ready'
        )) {
            return [
                'success'  => false,
                'price_id' => '',
                'message'  => __('The Paddle recurring price could not be cached.', 'arraysubs'),
            ];
        }

        return ['success' => true, 'price_id' => $price_id, 'message' => ''];
    }

    /**
     * Reconcile exact remote prices for one immutable fingerprint.
     *
     * @param string $paddle_product_id Remote product ID.
     * @param string $fingerprint       Contract fingerprint.
     * @param array  $contract          Fingerprinted contract.
     * @return string[]|\WP_Error
     */
    private function findExactDynamicPaddlePrices(
        string $paddle_product_id,
        string $fingerprint,
        array $contract
    ) {
        $prices = $this->getApi()->listAllPrices([
            'product_id'              => $paddle_product_id,
            'recurring'               => 'true',
            'billing_cycle.interval'  => (string) $contract['period'],
            'billing_cycle.frequency' => (int) $contract['interval'],
            'per_page'                => 200,
        ]);

        if (is_wp_error($prices)) {
            return new \WP_Error(
                'paddle_dynamic_price_reconciliation_unavailable',
                __('Paddle price reconciliation is temporarily unavailable.', 'arraysubs')
            );
        }

        $matches = [];
        foreach ((array) $prices as $price) {
            if (
                is_array($price)
                && $this->paddleDynamicPriceObjectMatches(
                    $price,
                    $paddle_product_id,
                    $fingerprint,
                    $contract
                )
            ) {
                $matches[] = (string) $price['id'];
            }
        }

        return array_values(array_unique($matches));
    }

    /**
     * Validate all immutable fields on a Paddle price response.
     *
     * @param array  $price             Paddle price object.
     * @param string $paddle_product_id Remote product ID.
     * @param string $fingerprint       Contract fingerprint.
     * @param array  $contract          Fingerprinted contract.
     * @return bool
     */
    private function paddleDynamicPriceObjectMatches(
        array $price,
        string $paddle_product_id,
        string $fingerprint,
        array $contract
    ): bool {
        $billing_cycle = is_array($price['billing_cycle'] ?? null)
            ? $price['billing_cycle']
            : [];
        $unit_price = is_array($price['unit_price'] ?? null)
            ? $price['unit_price']
            : [];
        $custom_data = is_array($price['custom_data'] ?? null)
            ? $price['custom_data']
            : [];
        $trial_period = is_array($price['trial_period'] ?? null)
            ? $price['trial_period']
            : [];
        $expected_trial_length = (int) ($contract['trial_length'] ?? 0);
        $actual_trial_length = empty($trial_period)
            ? 0
            : $this->getStrictPositiveInteger($trial_period['frequency'] ?? null);
        $actual_trial_period = empty($trial_period)
            ? ''
            : sanitize_key((string) ($trial_period['interval'] ?? ''));

        return 1 === preg_match('/^pri_[A-Za-z0-9_-]+$/D', (string) ($price['id'] ?? ''))
            && hash_equals($paddle_product_id, (string) ($price['product_id'] ?? ''))
            && in_array((string) ($price['status'] ?? 'active'), ['active'], true)
            && hash_equals((string) $contract['amount'], (string) ($unit_price['amount'] ?? ''))
            && hash_equals((string) $contract['currency'], strtoupper((string) ($unit_price['currency_code'] ?? '')))
            && hash_equals((string) $contract['period'], (string) ($billing_cycle['interval'] ?? ''))
            && (int) $contract['interval'] === $this->getStrictPositiveInteger(
                $billing_cycle['frequency'] ?? null
            )
            && $expected_trial_length === $actual_trial_length
            && hash_equals(
                (string) ($contract['trial_period'] ?? ''),
                $actual_trial_period
            )
            // A price whose tax mode is not the one requested would be charged
            // for a different gross than the order records.
            && hash_equals(
                (string) ($contract['tax_mode'] ?? ''),
                sanitize_key((string) ($price['tax_mode'] ?? ''))
            )
            && hash_equals(
                $fingerprint,
                (string) ($custom_data['arraysubs_price_fingerprint'] ?? '')
            );
    }

    /**
     * Build one exact local dynamic-price cache record.
     *
     * @param string $state       Cache state.
     * @param string $fingerprint Contract fingerprint.
     * @param array  $contract    Fingerprinted contract.
     * @param string $price_id    Paddle price ID.
     * @param string $owner_token Creation owner token.
     * @return array
     */
    private function buildPaddleDynamicPriceCacheEntry(
        string $state,
        string $fingerprint,
        array $contract,
        string $price_id,
        string $owner_token
    ): array {
        return [
            'state'       => $state,
            'fingerprint' => $fingerprint,
            'environment' => (string) $contract['environment'],
            'product_id'  => (string) $contract['product_id'],
            'amount'      => (string) $contract['amount'],
            'currency'    => (string) $contract['currency'],
            'period'      => (string) $contract['period'],
            'interval'    => (int) $contract['interval'],
            'trial_length' => (int) ($contract['trial_length'] ?? 0),
            'trial_period' => (string) ($contract['trial_period'] ?? ''),
            'tax_mode'    => (string) ($contract['tax_mode'] ?? ''),
            'tax_signature' => (string) ($contract['tax_signature'] ?? ''),
            'price_id'    => sanitize_text_field($price_id),
            'owner_token' => sanitize_text_field($owner_token),
        ];
    }

    /**
     * Verify one cache entry against its complete fingerprinted contract.
     *
     * @param array  $entry       Cache entry.
     * @param string $fingerprint Contract fingerprint.
     * @param array  $contract    Fingerprinted contract.
     * @return bool
     */
    private function paddleDynamicPriceEntryMatches(
        array $entry,
        string $fingerprint,
        array $contract
    ): bool {
        return hash_equals($fingerprint, (string) ($entry['fingerprint'] ?? ''))
            && hash_equals((string) $contract['environment'], (string) ($entry['environment'] ?? ''))
            && hash_equals((string) $contract['product_id'], (string) ($entry['product_id'] ?? ''))
            && hash_equals((string) $contract['amount'], (string) ($entry['amount'] ?? ''))
            && hash_equals((string) $contract['currency'], (string) ($entry['currency'] ?? ''))
            && hash_equals((string) $contract['period'], (string) ($entry['period'] ?? ''))
            && (int) $contract['interval'] === $this->getStrictPositiveInteger(
                $entry['interval'] ?? null
            )
            && (int) ($contract['trial_length'] ?? 0) === $this->getStrictNonNegativeInteger(
                $entry['trial_length'] ?? null
            )
            && hash_equals(
                (string) ($contract['trial_period'] ?? ''),
                (string) ($entry['trial_period'] ?? '')
            );
    }

    /**
     * Persist and read back a dynamic-price cache transition.
     *
     * @param \WC_Product $product       Fresh product under lock.
     * @param array       $cache         Complete cache.
     * @param string      $fingerprint   Entry fingerprint.
     * @param string      $expected_state Expected state, or absent.
     * @param string      $owner_token   Optional creation owner token.
     * @return bool
     */
    private function persistPaddleDynamicPriceCache(
        \WC_Product $product,
        array $cache,
        string $fingerprint,
        string $expected_state,
        string $owner_token = ''
    ): bool {
        $product->update_meta_data(self::META_PADDLE_RECURRING_PRICE_CACHE, $cache);
        $product->save_meta_data();
        $product->read_meta_data(true);
        $stored = $product->get_meta(self::META_PADDLE_RECURRING_PRICE_CACHE, true);

        if (! is_array($stored)) {
            return false;
        }

        if ('absent' === $expected_state) {
            return ! isset($stored[$fingerprint]);
        }

        $entry = is_array($stored[$fingerprint] ?? null) ? $stored[$fingerprint] : [];

        return hash_equals($expected_state, (string) ($entry['state'] ?? ''))
            && (
                '' === $owner_token
                || hash_equals($owner_token, (string) ($entry['owner_token'] ?? ''))
            );
    }

    /**
     * Serialize dynamic price creation across different checkout orders.
     *
     * @param string   $environment Paddle environment.
     * @param int      $product_id  WooCommerce product ID.
     * @param callable $callback    Work performed under the DB lock.
     * @return mixed|\WP_Error
     */
    private function withPaddleRecurringPriceLock(
        string $environment,
        int $product_id,
        callable $callback
    ) {
        global $wpdb;

        if (! isset($wpdb) || ! is_object($wpdb)) {
            return new \WP_Error(
                'paddle_dynamic_price_lock_unavailable',
                __('Paddle price locking is unavailable.', 'arraysubs')
            );
        }

        $lock_name = sprintf(
            'arraysubs_paddle_price_%s_%d',
            'production' === $environment ? 'live' : 'test',
            $product_id
        );
        $acquired = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $lock_name, 10));

        if ('1' !== (string) $acquired) {
            return new \WP_Error(
                'paddle_dynamic_price_lock_busy',
                __('This Paddle price is already being prepared. Please retry.', 'arraysubs')
            );
        }

        try {
            return $callback();
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock_name));
        }
    }

    /**
     * Establish an immutable subscription-to-price binding via the meta store.
     *
     * @param int    $subscription_id Subscription ID.
     * @param string $price_id        Paddle price ID.
     * @return bool
     */
    private function persistPaddleSubscriptionPriceBinding(
        int $subscription_id,
        string $price_id
    ): bool {
        if (
            $subscription_id <= 0
            || 1 !== preg_match('/^pri_[A-Za-z0-9_-]+$/D', $price_id)
            || GatewayMetaStore::isDetached($subscription_id)
        ) {
            return false;
        }

        $context = GatewayMetaStore::captureContext($subscription_id);
        if (is_wp_error($context)) {
            return false;
        }

        $stored = (string) ($context[self::META_PADDLE_PRICE_ID]['value'] ?? '');
        if ('' !== $stored) {
            return hash_equals($stored, $price_id);
        }

        $committed = GatewayMetaStore::compareAndMutate(
            $subscription_id,
            $context,
            [self::META_PADDLE_PRICE_ID => $price_id]
        );

        if (is_wp_error($committed)) {
            clean_post_cache($subscription_id);
            wp_cache_delete($subscription_id, 'post_meta');

            return hash_equals(
                $price_id,
                (string) get_post_meta($subscription_id, self::META_PADDLE_PRICE_ID, true)
            );
        }

        return hash_equals(
            $price_id,
            (string) ($committed[self::META_PADDLE_PRICE_ID]['value'] ?? '')
        );
    }
}
