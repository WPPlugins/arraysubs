<?php

/**
 * Purchase Limit Service
 *
 * Enforces maximum purchase quantities based on membership conditions.
 * A rule can cap the combined cart quantity of each matching product
 * (per_product) or the combined quantity of all matching products in the
 * cart (per_order_total).
 *
 * Flow:
 * 1. Rules are loaded once per request from the members access settings.
 * 2. For the current user (guests included) the engine resolves which rules
 *    apply — rules can target users who DO meet the IF conditions
 *    (applies_to = matching) or users who do NOT (applies_to = non_matching).
 * 3. Limits are then enforced on the quantity inputs, add-to-cart validation,
 *    cart/checkout validation, and the WooCommerce Store API.
 *
 * Third-party hooks:
 * - arraysubs_purchase_limit_rules            — filter the raw rules before evaluation
 * - arraysubs_purchase_limit_applicable_rules — filter the rules applying to a user
 * - arraysubs_purchase_limit_max_quantity     — filter the resolved max quantity
 *
 * @package ArraySubs\Features\MembersAccess\Services
 * @since 1.13.0
 */

namespace ArraySubs\Features\MembersAccess\Services;

defined('ABSPATH') || exit;

use ArraySubs\Supports\Config;

/**
 * PurchaseLimit class
 */
class PurchaseLimit
{
    /**
     * Enable auto-loading
     *
     * @var bool
     */
    public static $loadable = true;

    /**
     * Condition evaluator instance
     *
     * @var ConditionEvaluator
     */
    private ConditionEvaluator $evaluator;

    /**
     * Schedule evaluator instance
     *
     * @var ScheduleEvaluator
     */
    private ScheduleEvaluator $schedule_evaluator;

    /**
     * Cached rules for the current request
     *
     * @var array|null
     */
    private ?array $rules_cache = null;

    /**
     * Cached applicable rules per user (request-level)
     *
     * @var array<int, array>
     */
    private array $applicable_cache = [];

    /**
     * Cached per-product limits per user+product (request-level)
     *
     * @var array<string, array|null>
     */
    private array $product_limit_cache = [];

    /**
     * Constructor
     */
    public function __construct()
    {
        $this->evaluator          = new ConditionEvaluator('purchase');
        $this->schedule_evaluator = new ScheduleEvaluator();

        if (! $this->isEnabled()) {
            return;
        }

        // Quantity inputs on product pages and the cart page.
        add_filter('woocommerce_quantity_input_args', [$this, 'filterQuantityInputArgs'], 20, 2);
        add_filter('woocommerce_available_variation', [$this, 'filterAvailableVariation'], 20, 3);

        // A resolved maximum of 0 makes the product unpurchasable outright.
        add_filter('woocommerce_is_purchasable', [$this, 'filterIsPurchasable'], 20, 2);
        add_filter('woocommerce_variation_is_purchasable', [$this, 'filterIsPurchasable'], 20, 2);

        // Add-to-cart, cart update, and cart/checkout validation.
        add_filter('woocommerce_add_to_cart_validation', [$this, 'validateAddToCart'], 20, 5);
        add_filter('woocommerce_update_cart_validation', [$this, 'validateUpdateCart'], 20, 4);
        add_action('woocommerce_check_cart_items', [$this, 'validateCartItems']);

        // WooCommerce Store API (block based cart and checkout).
        add_filter('woocommerce_store_api_product_quantity_maximum', [$this, 'filterStoreApiQuantityMaximum'], 20, 3);
        add_action('woocommerce_store_api_validate_add_to_cart', [$this, 'validateStoreApiAddToCart'], 20, 2);
        add_action('woocommerce_store_api_validate_cart_item', [$this, 'validateStoreApiCartItem'], 20, 2);

        // Frontend notice styles and the single product notice.
        add_action('wp_enqueue_scripts', [$this, 'enqueueFrontendStyles']);
        add_action('woocommerce_single_product_summary', [$this, 'maybeShowLimitNotice'], 31);

        // Cache invalidation on login / logout.
        add_action('wp_login', [$this, 'clearCaches']);
        add_action('wp_logout', [$this, 'clearCaches']);
    }

    /**
     * Check if purchase limits are enabled
     *
     * @return bool
     */
    private function isEnabled(): bool
    {
        $members_access_enabled = arraysubs_is_members_access_enabled();
        $rules                  = $this->getRules();

        return $members_access_enabled && ! empty($rules);
    }

    // ─────────────────────────────────────────────────────────
    // Rule Loading & Matching
    // ─────────────────────────────────────────────────────────

    /**
     * Get purchase limit rules from settings (cached per request)
     *
     * @return array
     */
    private function getRules(): array
    {
        if (null !== $this->rules_cache) {
            return $this->rules_cache;
        }

        $rules = arraysubs_get_setting('members_access.purchase_limit_rules', []);

        if (! is_array($rules)) {
            $rules = [];
        }

        /**
         * Filter purchase limit rules before evaluation.
         *
         * @since 1.13.0
         *
         * @param array $rules The raw purchase limit rules from settings.
         */
        $this->rules_cache = apply_filters('arraysubs_purchase_limit_rules', $rules);

        return $this->rules_cache;
    }

    /**
     * Get the rules that apply to a user.
     *
     * A rule matches a user when its IF conditions evaluate to true and its
     * dripping schedule (when enabled) has been satisfied. Rules configured
     * with applies_to = 'matching' apply to users who match, rules configured
     * with applies_to = 'non_matching' (default) apply to everyone else.
     *
     * Guests (user ID 0) are evaluated as well so that 'non_matching' limits
     * cover logged-out shoppers.
     *
     * @param int $user_id User ID (0 for guests).
     * @return array
     */
    public function getApplicableRules(int $user_id): array
    {
        if (!arraysubs_is_members_access_enabled()) {
            return [];
        }

        if (isset($this->applicable_cache[$user_id])) {
            return $this->applicable_cache[$user_id];
        }

        // Administrators and shop managers always bypass purchase limits.
        if ($this->isPrivilegedUser($user_id)) {
            $this->applicable_cache[$user_id] = [];
            return [];
        }

        $applicable = [];

        foreach ($this->getRules() as $rule) {
            if (! is_array($rule) || empty($rule['enabled'])) {
                continue;
            }

            $conditions = isset($rule['conditions']) && is_array($rule['conditions']) ? $rule['conditions'] : [];

            // An empty condition set matches everyone.
            $matches = $this->evaluator->evaluate($user_id, $conditions);

            // A pending dripping schedule means the user does not match (yet).
            if ($matches && ! $this->schedule_evaluator->isScheduleSatisfied($user_id, $rule)) {
                $matches = false;
            }

            $applies_to = ($rule['applies_to'] ?? 'non_matching') === 'matching';

            if ($applies_to === $matches) {
                $applicable[] = $rule;
            }
        }

        /**
         * Filter the purchase limit rules that apply to a user.
         *
         * @since 1.13.0
         *
         * @param array $applicable Rules applying to the user.
         * @param int   $user_id    The user being evaluated (0 for guests).
         * @param array $rules      All configured purchase limit rules.
         */
        $applicable = apply_filters('arraysubs_purchase_limit_applicable_rules', $applicable, $user_id, $this->getRules());

        $this->applicable_cache[$user_id] = $applicable;

        return $applicable;
    }

    /**
     * Get the applicable per-order-total rules for a user.
     *
     * @param int $user_id User ID (0 for guests).
     * @return array
     */
    public function getOrderTotalLimits(int $user_id): array
    {
        return array_values(
            array_filter(
                $this->getApplicableRules($user_id),
                function ($rule) {
                    return ($rule['limit_type'] ?? 'per_product') === 'per_order_total';
                }
            )
        );
    }

    /**
     * Check whether a product matches a rule's target scope and exclusions.
     *
     * Exclusions are evaluated first, then the target scope. Variations are
     * matched through their parent product for product, category, and tag
     * targeting.
     *
     * @param \WC_Product $product Product (or variation) object.
     * @param array       $rule    Purchase limit rule.
     * @return bool
     */
    public function productMatchesRule(\WC_Product $product, array $rule): bool
    {
        $product_id   = $product->get_id();
        $parent_id    = $product->get_parent_id();
        $effective_id = $parent_id > 0 ? $parent_id : $product_id;

        // ── Exclusions first (fast reject) ──────────────
        $exclusion_product_ids  = array_map('absint', $rule['exclusion_product_ids'] ?? []);
        $exclusion_category_ids = array_map('absint', $rule['exclusion_category_ids'] ?? []);

        if (! empty($exclusion_product_ids)) {
            if (
                in_array($product_id, $exclusion_product_ids, true)
                || in_array($effective_id, $exclusion_product_ids, true)
            ) {
                return false;
            }
        }

        if (! empty($exclusion_category_ids)) {
            $product_cats = $this->getProductTermIds($effective_id, 'product_cat');
            if (array_intersect($product_cats, $exclusion_category_ids)) {
                return false;
            }
        }

        // ── Target scope ────────────────────────────────
        $scope = $rule['target_scope'] ?? 'all';

        if ('all' === $scope) {
            return true;
        }

        if ('specific_products' === $scope) {
            $target_ids = array_map('absint', $rule['target_product_ids'] ?? []);
            if (empty($target_ids)) {
                return false;
            }

            return in_array($product_id, $target_ids, true) || in_array($effective_id, $target_ids, true);
        }

        if ('specific_categories' === $scope) {
            $target_cat_ids = array_map('absint', $rule['target_category_ids'] ?? []);
            if (empty($target_cat_ids)) {
                return false;
            }

            return ! empty(array_intersect($this->getProductTermIds($effective_id, 'product_cat'), $target_cat_ids));
        }

        if ('specific_tags' === $scope) {
            $target_tag_ids = array_map('absint', $rule['target_tag_ids'] ?? []);
            if (empty($target_tag_ids)) {
                return false;
            }

            return ! empty(array_intersect($this->getProductTermIds($effective_id, 'product_tag'), $target_tag_ids));
        }

        return false;
    }

    /**
     * Get the strictest per-product limit that applies to a product.
     *
     * @param \WC_Product $product Product (or variation) object.
     * @param int         $user_id User ID (0 for guests).
     * @return array|null Array with 'max' and 'rule' keys, or null when unlimited.
     */
    public function getMaxQuantityForProduct(\WC_Product $product, int $user_id): ?array
    {
        $cache_key = $user_id . '_' . $product->get_id();

        if (array_key_exists($cache_key, $this->product_limit_cache)) {
            return $this->product_limit_cache[$cache_key];
        }

        $result = null;

        foreach ($this->getApplicableRules($user_id) as $rule) {
            if (($rule['limit_type'] ?? 'per_product') !== 'per_product') {
                continue;
            }

            if (! $this->productMatchesRule($product, $rule)) {
                continue;
            }

            $max = $this->resolveMaxQuantity($rule, $product, $user_id);

            // No maximum configured — the rule is a no-op for this product.
            if (null === $max) {
                continue;
            }

            if (null === $result || $max < $result['max']) {
                $result = [
                    'max'  => $max,
                    'rule' => $rule,
                ];
            }
        }

        $this->product_limit_cache[$cache_key] = $result;

        return $result;
    }

    /**
     * Resolve the maximum quantity configured on a rule.
     *
     * A missing or non numeric maximum (an emptied input saved from the admin
     * screen) means no maximum was configured, and the rule is skipped. Only an
     * explicitly numeric 0 blocks purchasing.
     *
     * @param array       $rule    Purchase limit rule.
     * @param \WC_Product $product Product being evaluated.
     * @param int         $user_id User ID (0 for guests).
     * @return int|null Resolved maximum, or null when the rule has no maximum configured.
     */
    private function resolveMaxQuantity(array $rule, \WC_Product $product, int $user_id): ?int
    {
        $configured = $rule['max_quantity'] ?? null;

        if (! is_numeric($configured)) {
            return null;
        }

        $max = absint($configured);

        /**
         * Filter the resolved maximum purchase quantity.
         *
         * @since 1.13.0
         *
         * @param int         $max     The configured maximum quantity.
         * @param \WC_Product $product The product being evaluated.
         * @param array       $rule    The purchase limit rule.
         * @param int         $user_id The user being evaluated (0 for guests).
         */
        return max(0, (int) apply_filters('arraysubs_purchase_limit_max_quantity', $max, $product, $rule, $user_id));
    }

    /**
     * Check whether a user is an administrator or shop manager.
     *
     * @param int $user_id User ID.
     * @return bool
     */
    private function isPrivilegedUser(int $user_id): bool
    {
        if ($user_id <= 0) {
            return false;
        }

        return user_can($user_id, 'manage_options') || user_can($user_id, 'manage_woocommerce');
    }

    /**
     * Get the term IDs of a product for a taxonomy.
     *
     * @param int    $product_id Product ID (simple or parent).
     * @param string $taxonomy   Taxonomy name.
     * @return int[]
     */
    private function getProductTermIds(int $product_id, string $taxonomy): array
    {
        $terms = get_the_terms($product_id, $taxonomy);

        if (is_wp_error($terms) || empty($terms)) {
            return [];
        }

        return array_map('absint', wp_list_pluck($terms, 'term_id'));
    }

    /**
     * Clear all request-level caches.
     *
     * @return void
     */
    public function clearCaches(): void
    {
        $this->rules_cache         = null;
        $this->applicable_cache    = [];
        $this->product_limit_cache = [];
    }

    // ─────────────────────────────────────────────────────────
    // Quantity Inputs
    // ─────────────────────────────────────────────────────────

    /**
     * Cap the quantity input on product pages and the cart page.
     *
     * The maximum is only ever lowered — never below the minimum WooCommerce
     * already enforces, and never at the cost of the current input value, which
     * the cart page uses to render the real line quantity. A maximum of 0 is
     * not expressed through the quantity input at all; filterIsPurchasable()
     * blocks the product instead.
     *
     * @param array       $args    Quantity input arguments.
     * @param \WC_Product $product Product object.
     * @return array
     */
    public function filterQuantityInputArgs($args, $product): array
    {
        if (! is_array($args)) {
            return [];
        }

        if (! $product instanceof \WC_Product) {
            return $args;
        }

        $limit = $this->getMaxQuantityForProduct($product, get_current_user_id());
        if (null === $limit) {
            return $args;
        }

        $max = (int) $limit['max'];

        // 0 means "blocked" — leave WooCommerce's own quantity arguments alone.
        if ($max <= 0) {
            return $args;
        }

        // Respect a lower existing maximum (stock, sold individually, etc.).
        $existing_max = isset($args['max_value']) ? (int) $args['max_value'] : 0;
        if ($existing_max > 0 && $existing_max <= $max) {
            return $args;
        }

        // Never cap below the minimum quantity WooCommerce requires.
        $min_value = isset($args['min_value']) ? (int) $args['min_value'] : 0;
        if ($min_value > 0 && $max < $min_value) {
            return $args;
        }

        $args['max_value'] = $max;

        return $args;
    }

    /**
     * Block purchasing entirely when the resolved maximum is 0.
     *
     * A maximum of 0 cannot be expressed through the quantity input — both the
     * classic templates and the Store API drop or raise a maximum of 0 — so the
     * product is marked as not purchasable for the current shopper instead.
     *
     * @param bool        $purchasable Whether the product is purchasable so far.
     * @param \WC_Product $product     Product (or variation) object.
     * @return bool
     */
    public function filterIsPurchasable($purchasable, $product): bool
    {
        if (! $purchasable) {
            return false;
        }

        if (! $product instanceof \WC_Product) {
            return true;
        }

        $limit = $this->getMaxQuantityForProduct($product, get_current_user_id());

        if (null !== $limit && (int) $limit['max'] <= 0) {
            return false;
        }

        return true;
    }

    /**
     * Cap the quantity input for variations of a variable product.
     *
     * A maximum of 0 is left to filterIsPurchasable(), which removes the
     * variation from sale altogether.
     *
     * @param array       $variation_data Variation data passed to the frontend.
     * @param \WC_Product $product        Parent product object.
     * @param \WC_Product $variation      Variation object.
     * @return array
     */
    public function filterAvailableVariation($variation_data, $product, $variation): array
    {
        if (! is_array($variation_data)) {
            return [];
        }

        if (! $variation instanceof \WC_Product) {
            return $variation_data;
        }

        $limit = $this->getMaxQuantityForProduct($variation, get_current_user_id());
        if (null === $limit) {
            return $variation_data;
        }

        $max = (int) $limit['max'];

        // 0 means "blocked" — leave WooCommerce's own variation data alone.
        if ($max <= 0) {
            return $variation_data;
        }

        $existing_max = isset($variation_data['max_qty']) && '' !== $variation_data['max_qty']
            ? (int) $variation_data['max_qty']
            : 0;

        if ($existing_max > 0 && $existing_max <= $max) {
            return $variation_data;
        }

        $variation_data['max_qty'] = $max;

        return $variation_data;
    }

    // ─────────────────────────────────────────────────────────
    // Cart Validation
    // ─────────────────────────────────────────────────────────

    /**
     * Validate add-to-cart requests against the configured limits.
     *
     * @param bool  $passed       Whether validation passed so far.
     * @param int   $product_id   Product ID being added.
     * @param int   $quantity     Requested quantity.
     * @param int   $variation_id Variation ID being added.
     * @param array $variations   Chosen variation attributes.
     * @return bool
     */
    public function validateAddToCart($passed, $product_id = 0, $quantity = 1, $variation_id = 0, $variations = []): bool
    {
        $passed = (bool) $passed;

        if (! $passed) {
            return false;
        }

        $product_id   = absint($product_id);
        $variation_id = absint($variation_id);
        $quantity     = (int) $quantity;

        if ($quantity <= 0) {
            return true;
        }

        $product = wc_get_product($variation_id > 0 ? $variation_id : $product_id);
        if (! $product instanceof \WC_Product) {
            return true;
        }

        // Normalise the incoming ids off the resolved product rather than
        // trusting the hook arguments. WooCommerce's AJAX add-to-cart handler
        // passes the VARIATION id in $product_id with $variation_id still 0
        // (it only swaps them after firing this filter), so counting the cart
        // with the raw arguments would match no existing line and let a shopper
        // walk past the cap from a shop/archive "Add to cart" button.
        $identifiers  = $this->getProductIdentifiers($product);
        $product_id   = $identifiers['product_id'];
        $variation_id = $identifiers['variation_id'];

        $user_id = get_current_user_id();

        // Per product: every cart line of that product plus the new quantity.
        $limit = $this->getMaxQuantityForProduct($product, $user_id);
        if (null !== $limit) {
            $requested = $this->getCartQuantityForProduct($product_id, $variation_id) + $quantity;

            if ($requested > (int) $limit['max']) {
                $this->addErrorNotice($this->formatLimitMessage($limit['rule'], $product, (int) $limit['max']));
                return false;
            }
        }

        // Per order total: all matching cart lines plus the new quantity.
        foreach ($this->getOrderTotalLimits($user_id) as $rule) {
            if (! $this->productMatchesRule($product, $rule)) {
                continue;
            }

            $max = $this->resolveMaxQuantity($rule, $product, $user_id);
            if (null === $max) {
                continue;
            }

            $requested = $this->getMatchingCartQuantity($rule) + $quantity;

            if ($requested > $max) {
                $this->addErrorNotice($this->formatLimitMessage($rule, $product, $max));
                return false;
            }
        }

        return true;
    }

    /**
     * Validate cart quantity updates against the configured limits.
     *
     * Per product limits are measured across every cart line holding the same
     * product or variation — the same product can occupy several lines when it
     * carries different cart item data — with the new quantity substituted for
     * the line being updated.
     *
     * @param bool   $passed        Whether validation passed so far.
     * @param string $cart_item_key Cart item key being updated.
     * @param array  $values        Cart item data.
     * @param int    $quantity      New quantity.
     * @return bool
     */
    public function validateUpdateCart($passed, $cart_item_key = '', $values = [], $quantity = 0): bool
    {
        $passed = (bool) $passed;

        if (! $passed) {
            return false;
        }

        $cart_item_key = sanitize_text_field((string) $cart_item_key);
        $values        = is_array($values) ? $values : [];
        $quantity      = (int) $quantity;

        if ($quantity <= 0) {
            return true;
        }

        $product = $values['data'] ?? null;
        if (! $product instanceof \WC_Product) {
            return true;
        }

        $user_id = get_current_user_id();

        // Measure against the whole submitted cart, not just this line, so a
        // shopper lowering several lines of the same product at once is judged
        // on the end state they are actually asking for.
        $overrides                   = $this->getPendingCartQuantities();
        $overrides[$cart_item_key]   = $quantity;

        $limit = $this->getMaxQuantityForProduct($product, $user_id);
        if (null !== $limit) {
            $identifiers = $this->getProductIdentifiers($product, $values);

            $requested = $this->getCartQuantityForProduct(
                $identifiers['product_id'],
                $identifiers['variation_id'],
                $overrides
            );

            if ($requested > (int) $limit['max']) {
                $this->addErrorNotice($this->formatLimitMessage($limit['rule'], $product, (int) $limit['max']));
                return false;
            }
        }

        foreach ($this->getOrderTotalLimits($user_id) as $rule) {
            if (! $this->productMatchesRule($product, $rule)) {
                continue;
            }

            $max = $this->resolveMaxQuantity($rule, $product, $user_id);
            if (null === $max) {
                continue;
            }

            $requested = $this->getMatchingCartQuantity($rule, $overrides);

            if ($requested > $max) {
                $this->addErrorNotice($this->formatLimitMessage($rule, $product, $max));
                return false;
            }
        }

        return true;
    }

    /**
     * Re-validate the whole cart.
     *
     * Catches items added before a rule existed or before the customer's
     * membership changed. Per product limits are measured across every cart
     * line holding the same product or variation, and each product is reported
     * at most once.
     *
     * @return void
     */
    public function validateCartItems(): void
    {
        $cart = $this->getCart();
        if (null === $cart) {
            return;
        }

        $user_id  = get_current_user_id();
        $reported = [];

        foreach ($cart->get_cart() as $cart_item) {
            $product = $cart_item['data'] ?? null;
            if (! $product instanceof \WC_Product) {
                continue;
            }

            $limit = $this->getMaxQuantityForProduct($product, $user_id);
            if (null === $limit) {
                continue;
            }

            $identifiers = $this->getProductIdentifiers($product, $cart_item);
            $group_key   = $identifiers['product_id'] . '_' . $identifiers['variation_id'];

            if (isset($reported[$group_key])) {
                continue;
            }

            $reported[$group_key] = true;

            $quantity = $this->getCartQuantityForProduct($identifiers['product_id'], $identifiers['variation_id']);

            if ($quantity > (int) $limit['max']) {
                $this->addErrorNotice($this->formatLimitMessage($limit['rule'], $product, (int) $limit['max']));
            }
        }

        foreach ($this->getOrderTotalLimits($user_id) as $rule) {
            $product = $this->getFirstMatchingCartProduct($rule);
            if (! $product instanceof \WC_Product) {
                continue;
            }

            $max = $this->resolveMaxQuantity($rule, $product, $user_id);
            if (null === $max) {
                continue;
            }

            if ($this->getMatchingCartQuantity($rule) > $max) {
                $this->addErrorNotice($this->formatLimitMessage($rule, $product, $max));
            }
        }
    }

    /**
     * Get the product and variation IDs used to group cart lines.
     *
     * Prefers the IDs stored on the cart item and falls back to the product
     * object itself when they are unavailable.
     *
     * @param \WC_Product $product   Product (or variation) object.
     * @param array       $cart_item Optional cart item holding the IDs.
     * @return array Array with 'product_id' and 'variation_id' keys (variation ID 0 when not a variation).
     */
    private function getProductIdentifiers(\WC_Product $product, array $cart_item = []): array
    {
        $product_id   = absint($cart_item['product_id'] ?? 0);
        $variation_id = absint($cart_item['variation_id'] ?? 0);

        if ($product_id > 0) {
            return [
                'product_id'   => $product_id,
                'variation_id' => $variation_id,
            ];
        }

        $is_variation = $product->is_type('variation');

        return [
            'product_id'   => $is_variation ? absint($product->get_parent_id()) : absint($product->get_id()),
            'variation_id' => $is_variation ? absint($product->get_id()) : 0,
        ];
    }

    /**
     * Get the quantity already in the cart for a product or variation.
     *
     * Every cart line holding the product is counted — the same product can
     * occupy several lines when it carries different cart item data.
     *
     * @param int    $product_id        Product ID.
     * @param int    $variation_id      Variation ID (0 when not a variation).
     * @param string $override_key      Optional cart item key whose quantity is overridden.
     * @param int    $override_quantity Quantity to use for the overridden cart item.
     * @return int
     */
    private function getCartQuantityForProduct(
        int $product_id,
        int $variation_id,
        array $overrides = []
    ): int {
        $cart = $this->getCart();
        if (null === $cart) {
            return 0;
        }

        $quantity = 0;

        foreach ($cart->get_cart() as $cart_item_key => $cart_item) {
            $item_product_id   = absint($cart_item['product_id'] ?? 0);
            $item_variation_id = absint($cart_item['variation_id'] ?? 0);

            $is_match = $variation_id > 0
                ? ($item_variation_id === $variation_id)
                : ($item_product_id === $product_id && 0 === $item_variation_id);

            if (! $is_match) {
                continue;
            }

            $line_quantity = array_key_exists($cart_item_key, $overrides)
                ? (int) $overrides[$cart_item_key]
                : (int) ($cart_item['quantity'] ?? 0);

            $quantity += max(0, $line_quantity);
        }

        return $quantity;
    }

    /**
     * Read the quantities the shopper is submitting for the whole cart.
     *
     * WooCommerce validates and applies "Update cart" one line at a time, so a
     * validator that only knows about the line in front of it compares the new
     * quantity against the OLD quantities of the other lines. When one product
     * occupies several lines that makes a legitimate correction impossible:
     * lowering two lines of 5 to 3 each (end state 6, within a cap of 6) is
     * rejected on both lines because each still sees the other at 5.
     *
     * Reading the submitted quantities lets the cap be measured against the
     * intended end state instead. `WC_Form_Handler::update_cart_action()`
     * verifies the `woocommerce-cart` nonce before this filter ever runs.
     *
     * @return array<string, int> Cart item key => submitted quantity.
     */
    private function getPendingCartQuantities(): array
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the cart nonce before firing this filter.
        $submitted = $_POST['cart'] ?? null;

        if (! is_array($submitted)) {
            return [];
        }

        $pending = [];

        foreach ($submitted as $cart_item_key => $values) {
            $key = sanitize_text_field((string) $cart_item_key);

            if ('' === $key || ! is_array($values) || ! isset($values['qty'])) {
                continue;
            }

            $pending[$key] = max(0, (int) wc_stock_amount(wp_unslash($values['qty'])));
        }

        return $pending;
    }

    /**
     * Get the combined cart quantity of all lines matching a rule.
     *
     * @param array $rule      Purchase limit rule.
     * @param array $overrides Cart item key => quantity to use instead of the stored one.
     * @return int
     */
    private function getMatchingCartQuantity(array $rule, array $overrides = []): int
    {
        $cart = $this->getCart();
        if (null === $cart) {
            return 0;
        }

        $quantity = 0;

        foreach ($cart->get_cart() as $cart_item_key => $cart_item) {
            $product = $cart_item['data'] ?? null;
            if (! $product instanceof \WC_Product) {
                continue;
            }

            if (! $this->productMatchesRule($product, $rule)) {
                continue;
            }

            $line_quantity = array_key_exists($cart_item_key, $overrides)
                ? (int) $overrides[$cart_item_key]
                : (int) ($cart_item['quantity'] ?? 0);

            $quantity += max(0, $line_quantity);
        }

        return $quantity;
    }

    /**
     * Get the first cart product matching a rule.
     *
     * Used to build a meaningful message for per-order-total limits.
     *
     * @param array $rule Purchase limit rule.
     * @return \WC_Product|null
     */
    private function getFirstMatchingCartProduct(array $rule): ?\WC_Product
    {
        $cart = $this->getCart();
        if (null === $cart) {
            return null;
        }

        foreach ($cart->get_cart() as $cart_item) {
            $product = $cart_item['data'] ?? null;

            if ($product instanceof \WC_Product && $this->productMatchesRule($product, $rule)) {
                return $product;
            }
        }

        return null;
    }

    /**
     * Get the WooCommerce cart instance when available.
     *
     * @return \WC_Cart|null
     */
    private function getCart(): ?\WC_Cart
    {
        if (! function_exists('WC')) {
            return null;
        }

        $wc = WC();

        if (! $wc || ! isset($wc->cart) || ! $wc->cart instanceof \WC_Cart) {
            return null;
        }

        return $wc->cart;
    }

    /**
     * Add an error notice when WooCommerce notices are available.
     *
     * @param string $message Notice message.
     * @return void
     */
    private function addErrorNotice(string $message): void
    {
        if (! function_exists('wc_add_notice') || '' === $message) {
            return;
        }

        if (function_exists('wc_has_notice') && wc_has_notice($message, 'error')) {
            return;
        }

        wc_add_notice($message, 'error');
    }

    // ─────────────────────────────────────────────────────────
    // WooCommerce Store API Protection (Block-based checkout)
    // ─────────────────────────────────────────────────────────

    /**
     * Cap the Store API maximum quantity for a product.
     *
     * A maximum of 0 is left untouched — the Store API raises it back to the
     * minimum — and filterIsPurchasable() blocks the product instead.
     *
     * @param int         $maximum   Maximum quantity.
     * @param \WC_Product $product   Product object.
     * @param array|null  $cart_item Optional cart item.
     * @return int
     */
    public function filterStoreApiQuantityMaximum($maximum, $product, $cart_item = null): int
    {
        $maximum = (int) $maximum;

        if (! $product instanceof \WC_Product) {
            return $maximum;
        }

        $limit = $this->getMaxQuantityForProduct($product, get_current_user_id());
        if (null === $limit) {
            return $maximum;
        }

        $max = (int) $limit['max'];

        if ($max <= 0) {
            return $maximum;
        }

        return ($maximum > 0 && $maximum < $max) ? $maximum : $max;
    }

    /**
     * Validate Store API add-to-cart requests.
     *
     * @param \WC_Product $product Product being added.
     * @param array       $request Add to cart request payload.
     * @return void
     * @throws \Automattic\WooCommerce\StoreApi\Exceptions\RouteException When a purchase limit is exceeded.
     */
    public function validateStoreApiAddToCart($product, array $request = []): void
    {
        if (! $product instanceof \WC_Product) {
            return;
        }

        $quantity = isset($request['quantity']) ? (int) $request['quantity'] : 1;
        if ($quantity <= 0) {
            return;
        }

        $user_id     = get_current_user_id();
        $identifiers = $this->getProductIdentifiers($product);

        $limit = $this->getMaxQuantityForProduct($product, $user_id);
        if (null !== $limit) {
            $requested = $this->getCartQuantityForProduct(
                $identifiers['product_id'],
                $identifiers['variation_id']
            ) + $quantity;

            if ($requested > (int) $limit['max']) {
                throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException(
                    'arraysubs_purchase_limit_exceeded',
                    wp_strip_all_tags($this->formatLimitMessage($limit['rule'], $product, (int) $limit['max'])),
                    403
                );
            }
        }

        foreach ($this->getOrderTotalLimits($user_id) as $rule) {
            if (! $this->productMatchesRule($product, $rule)) {
                continue;
            }

            $max = $this->resolveMaxQuantity($rule, $product, $user_id);
            if (null === $max) {
                continue;
            }

            $requested = $this->getMatchingCartQuantity($rule) + $quantity;

            if ($requested > $max) {
                throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException(
                    'arraysubs_purchase_limit_exceeded',
                    wp_strip_all_tags($this->formatLimitMessage($rule, $product, $max)),
                    403
                );
            }
        }
    }

    /**
     * Validate Store API cart items.
     *
     * Per product limits are measured across every cart line holding the same
     * product or variation, matching the classic cart validation.
     *
     * @param \WC_Product $product   Product in the cart.
     * @param array       $cart_item Cart item data.
     * @return void
     * @throws \Automattic\WooCommerce\StoreApi\Exceptions\RouteException When a purchase limit is exceeded.
     */
    public function validateStoreApiCartItem($product, array $cart_item = []): void
    {
        if (! $product instanceof \WC_Product) {
            return;
        }

        $user_id = get_current_user_id();

        $limit = $this->getMaxQuantityForProduct($product, $user_id);
        if (null !== $limit) {
            $identifiers = $this->getProductIdentifiers($product, $cart_item);
            $quantity    = $this->getCartQuantityForProduct(
                $identifiers['product_id'],
                $identifiers['variation_id']
            );

            if ($quantity > (int) $limit['max']) {
                throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException(
                    'arraysubs_purchase_limit_exceeded',
                    wp_strip_all_tags($this->formatLimitMessage($limit['rule'], $product, (int) $limit['max'])),
                    403
                );
            }
        }

        foreach ($this->getOrderTotalLimits($user_id) as $rule) {
            if (! $this->productMatchesRule($product, $rule)) {
                continue;
            }

            $max = $this->resolveMaxQuantity($rule, $product, $user_id);
            if (null === $max) {
                continue;
            }

            if ($this->getMatchingCartQuantity($rule) > $max) {
                throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException(
                    'arraysubs_purchase_limit_exceeded',
                    wp_strip_all_tags($this->formatLimitMessage($rule, $product, $max)),
                    403
                );
            }
        }
    }

    // ─────────────────────────────────────────────────────────
    // Frontend Output
    // ─────────────────────────────────────────────────────────

    /**
     * Enqueue frontend styles for the purchase limit notice.
     *
     * @return void
     */
    public function enqueueFrontendStyles(): void
    {
        if (is_admin()) {
            return;
        }

        if (! function_exists('is_product') || ! (is_product() || is_cart() || is_checkout())) {
            return;
        }

        if (empty($this->getApplicableRules(get_current_user_id()))) {
            return;
        }

        $asset_file = Config::get('plugin.public_path') . 'build/purchase-limit.asset.php';
        $asset      = file_exists($asset_file)
            ? require $asset_file
            : [
                'dependencies' => [],
                'version'      => Config::get('plugin.version'),
            ];

        wp_enqueue_style(
            'arraysubs-purchase-limit',
            Config::get('plugin.public_url') . 'build/purchase-limit.css',
            [],
            $asset['version']
        );
    }

    /**
     * Show the purchase limit notice on single product pages.
     *
     * Hooks at priority 31 so it renders right below the add-to-cart form.
     *
     * @return void
     */
    public function maybeShowLimitNotice(): void
    {
        global $product;

        if (! $product instanceof \WC_Product) {
            return;
        }

        $limit = $this->getMaxQuantityForProduct($product, get_current_user_id());
        if (null === $limit) {
            return;
        }

        $max = (int) $limit['max'];

        if ($max <= 0) {
            $notice = __('This product cannot be purchased with your current account.', 'arraysubs');
        } else {
            $notice = sprintf(
                /* translators: %d: maximum quantity that can be purchased */
                _n(
                    'Purchase limit: %d item per order.',
                    'Purchase limit: %d items per order.',
                    $max,
                    'arraysubs'
                ),
                $max
            );
        }

        printf(
            '<p class="arraysubs-purchase-limit-notice">%s</p>',
            esc_html($notice)
        );
    }

    // ─────────────────────────────────────────────────────────
    // Messaging
    // ─────────────────────────────────────────────────────────

    /**
     * Build the customer-facing message for a limit.
     *
     * Uses the rule's custom message when configured, supporting the {max}
     * and {product} placeholders, and falls back to the shared default message.
     * The message is translated for the visitor before the placeholders are filled.
     *
     * @param array       $rule    Purchase limit rule.
     * @param \WC_Product $product Product that triggered the limit.
     * @param int         $max     Resolved maximum quantity.
     * @return string
     */
    public function formatLimitMessage(array $rule, \WC_Product $product, int $max): string
    {
        return wp_kses_post(strtr(
            arraysubs_rule_restricted_message_for_display($rule),
            [
                '{max}'     => (string) $max,
                '{product}' => esc_html($product->get_name()),
            ]
        ));
    }
}
