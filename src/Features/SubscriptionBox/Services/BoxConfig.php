<?php

/**
 * Subscription Box Config
 *
 * Static helpers around the `_arraysubs_box_config` product meta: schema
 * sanitization, config resolution (category expansion), server-side selection
 * validation, and authoritative pricing math (discount ranges + freebies).
 *
 * @package ArraySubs\Features\SubscriptionBox\Services
 */

namespace ArraySubs\Features\SubscriptionBox\Services;

defined('ABSPATH') || exit;

/**
 * Config schema + pricing engine for subscription boxes
 */
class BoxConfig
{
    /** Product meta key holding the JSON config. */
    public const META_CONFIG = '_arraysubs_box_config';

    /** Marker meta so box detection survives without the class filter. */
    public const META_MARKER = '_arraysubs_subscription_box';

    /** Product type slug. */
    public const PRODUCT_TYPE = 'arraysubs_subscription_box';

    /** Cart item data key. */
    public const CART_ITEM_KEY = 'arraysubs_box';

    /** Order item / subscription meta key for frozen box contents. */
    public const META_CONTENTS = '_arraysubs_box_contents';

    /** Element types available in box steps. */
    public const ELEMENT_TYPES = [
        'product',
        'categories',
        'text',
        'textarea',
        'checkbox',
        'select',
        'multiselect',
        'upload',
    ];

    /** Discount basis modes. */
    public const BASIS_MODES = ['total_value', 'total_count'];

    /** Discount types. */
    public const DISCOUNT_TYPES = ['none', 'fixed', 'percent'];

    /** Upload type presets => mime maps (wp_check_filetype format). */
    public const UPLOAD_TYPE_GROUPS = [
        'images' => [
            'jpg|jpeg|jpe' => 'image/jpeg',
            'png'          => 'image/png',
            'gif'          => 'image/gif',
            'webp'         => 'image/webp',
        ],
        'pdf'    => [
            'pdf' => 'application/pdf',
        ],
        'csv'    => [
            'csv' => 'text/csv',
        ],
    ];

    /** Max boundary points on the discount slider. */
    public const MAX_RANGE_POINTS = 10;

    /** Max products resolved per category element (guardrail for huge catalogs). */
    public const MAX_CATEGORY_PRODUCTS = 100;

    /** Billing periods a box can run on (no lifetime — boxes always renew). */
    public const PERIODS = ['day', 'week', 'month', 'year'];

    /**
     * Default schedule for a box that has never been configured.
     */
    public static function defaultSchedule(): array
    {
        return [
            'mode'             => 'fixed',
            'flexible_periods' => ['month'],
            'period'           => 'month',
            'interval'         => 1,
            'length'           => 0,
            'keep_signup_fees' => false,
        ];
    }

    /**
     * Check whether a product (or ID) is a subscription box.
     *
     * @param int|\WC_Product $product Product or ID.
     */
    public static function isBoxProduct($product): bool
    {
        if ($product instanceof \WC_Product) {
            if ($product->get_type() === self::PRODUCT_TYPE) {
                return true;
            }
            $product = $product->get_id();
        }

        $product_id = absint($product);
        if ($product_id <= 0) {
            return false;
        }

        return get_post_meta($product_id, self::META_MARKER, true) === 'yes';
    }

    /**
     * Read + normalize the config for a box product.
     *
     * @return array|null Null when the product has no usable config.
     */
    public static function getConfig(int $product_id): ?array
    {
        $raw = get_post_meta($product_id, self::META_CONFIG, true);
        if (empty($raw) || !is_string($raw)) {
            return null;
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return null;
        }

        $config = self::sanitizeConfig($decoded);

        if (empty($config['steps'])) {
            return null;
        }

        /**
         * Filter the resolved subscription box config.
         *
         * @param array $config     Normalized config.
         * @param int   $product_id Box product ID.
         */
        return apply_filters('arraysubs_box_config', $config, $product_id);
    }

    /**
     * Sanitize a raw config value (array or JSON string) back to a JSON string.
     * Registered as the meta sanitize callback.
     *
     * @param mixed $value Raw value.
     */
    public static function sanitizeConfigJson($value): string
    {
        if (is_string($value)) {
            $value = json_decode($value, true);
        }

        if (!is_array($value)) {
            return '';
        }

        return wp_json_encode(self::sanitizeConfig($value));
    }

    /** Require merchant labels when saving, while allowing existing boxes to render. */
    public static function validateLabels(array $config)
    {
        foreach ($config['steps'] ?? [] as $step) {
            foreach ($step['elements'] ?? [] as $index => $element) {
                if (trim((string) ($element['label'] ?? '')) === '') {
                    return new \WP_Error('arraysubs_box_label_required', sprintf(
                        /* translators: 1: field position, 2: step title. */
                        __('Field %1$d in "%2$s" needs a label.', 'arraysubs'),
                        $index + 1,
                        $step['title'] ?? ''
                    ));
                }
            }
        }

        return true;
    }

    /**
     * Deep-sanitize a decoded config array.
     */
    public static function sanitizeConfig(array $config): array
    {
        $steps = [];
        $raw_steps = isset($config['steps']) && is_array($config['steps']) ? $config['steps'] : [];

        foreach (array_values($raw_steps) as $index => $step) {
            if (!is_array($step)) {
                continue;
            }

            $elements = [];
            $raw_elements = isset($step['elements']) && is_array($step['elements']) ? $step['elements'] : [];

            foreach (array_values($raw_elements) as $element) {
                $clean = self::sanitizeElement($element);
                if ($clean !== null) {
                    $elements[] = $clean;
                }
            }

            if (empty($elements)) {
                continue;
            }

            $title = isset($step['title']) ? sanitize_text_field($step['title']) : '';

            $steps[] = [
                'id'       => self::sanitizeId($step['id'] ?? '', 'step'),
                'title'    => $title !== '' ? $title : sprintf(
                    /* translators: %d: step number. */
                    __('Step %d', 'arraysubs'),
                    $index + 1
                ),
                'elements' => $elements,
            ];
        }

        return [
            'schedule'  => self::sanitizeSchedule(
                isset($config['schedule']) && is_array($config['schedule']) ? $config['schedule'] : []
            ),
            'steps'     => $steps,
            'discounts' => self::sanitizeDiscounts(
                isset($config['discounts']) && is_array($config['discounts']) ? $config['discounts'] : []
            ),
            'renewal_sync' => self::sanitizeRenewalSync(
                isset($config['renewal_sync']) && is_array($config['renewal_sync']) ? $config['renewal_sync'] : []
            ),
        ];
    }

    /**
     * Sanitize the box billing schedule. Every product inside a box must share
     * this exact period + interval, so it also drives product eligibility.
     */
    public static function sanitizeSchedule(array $schedule): array
    {
        $defaults = self::defaultSchedule();

        $period = isset($schedule['period']) && is_scalar($schedule['period'])
            ? sanitize_key((string) $schedule['period'])
            : $defaults['period'];
        if (!in_array($period, self::PERIODS, true)) {
            $period = $defaults['period'];
        }

        $interval = isset($schedule['interval']) ? absint($schedule['interval']) : $defaults['interval'];
        $interval = min(max($interval, 1), 12);

        $length = isset($schedule['length']) ? absint($schedule['length']) : $defaults['length'];
        $length = min($length, 365);

        return apply_filters('arraysubs_compound_subscription_schedule', [
            'mode'             => 'fixed',
            'flexible_periods' => ['month'],
            'period'           => $period,
            'interval'         => $interval,
            'length'           => $length,
            'keep_signup_fees' => !empty($schedule['keep_signup_fees']),
        ], $schedule);
    }

    /**
     * Sanitize the Flexible Renewal Sync block. Values mirror the simple-product
     * segment plan and are mirrored onto the product's SegmentPlan meta on save,
     * so the existing renewal-sync engine drives boxes unchanged.
     */
    private static function sanitizeRenewalSync(array $sync): array
    {
        $actives = [];
        foreach ([1, 2, 3] as $segment) {
            $key = 'seg' . $segment . '_active';
            $actives[$segment] = !array_key_exists($key, $sync) || !empty($sync[$key]);
        }

        // At least one segment must stay active.
        if (!in_array(true, $actives, true)) {
            $actives = [1 => true, 2 => true, 3 => true];
        }

        return [
            'enabled'     => !empty($sync['enabled']),
            'seg1_end'    => max(0, absint($sync['seg1_end'] ?? 0)),
            'seg2_end'    => max(0, absint($sync['seg2_end'] ?? 0)),
            'seg1_active' => $actives[1],
            'seg2_active' => $actives[2],
            'seg3_active' => $actives[3],
        ];
    }

    /**
     * Sanitize one element definition; null when unusable.
     *
     * @param mixed $element Raw element.
     */
    private static function sanitizeElement($element): ?array
    {
        if (!is_array($element)) {
            return null;
        }

        $type = isset($element['type']) ? sanitize_key($element['type']) : '';
        if (!in_array($type, self::ELEMENT_TYPES, true)) {
            return null;
        }

        $settings = isset($element['settings']) && is_array($element['settings']) ? $element['settings'] : [];
        $clean_settings = [];

        switch ($type) {
            case 'product':
                $product_id = absint($settings['product_id'] ?? 0);
                if ($product_id <= 0) {
                    return null;
                }
                $clean_settings = [
                    'product_id' => $product_id,
                    'max_qty'    => max(1, absint($settings['max_qty'] ?? 1)),
                ];
                break;

            case 'categories':
                $category_ids = array_values(array_unique(array_filter(array_map(
                    'absint',
                    isset($settings['category_ids']) && is_array($settings['category_ids'])
                        ? $settings['category_ids']
                        : []
                ))));
                if (empty($category_ids)) {
                    return null;
                }
                $min_count = absint($settings['min_count'] ?? 0);
                $max_count = absint($settings['max_count'] ?? 0);
                if ($max_count > 0 && $min_count > $max_count) {
                    [$min_count, $max_count] = [$max_count, $min_count];
                }
                $clean_settings = [
                    'category_ids' => $category_ids,
                    'min_count'    => $min_count,
                    'max_count'    => $max_count,
                ];
                break;

            case 'text':
            case 'textarea':
                $clean_settings = [
                    'placeholder' => sanitize_text_field($settings['placeholder'] ?? ''),
                ];
                break;

            case 'checkbox':
                $mode = ($settings['mode'] ?? 'single') === 'multi' ? 'multi' : 'single';
                $options = $mode === 'multi' ? self::sanitizeOptions($settings['options'] ?? []) : [];
                if ($mode === 'multi' && empty($options)) {
                    return null;
                }
                $clean_settings = [
                    'mode'    => $mode,
                    'options' => $options,
                ];
                break;

            case 'select':
            case 'multiselect':
                $options = self::sanitizeOptions($settings['options'] ?? []);
                if (empty($options)) {
                    return null;
                }
                $clean_settings = [
                    'options' => $options,
                ];
                break;

            case 'upload':
                $site_max_mb = max(1, (int) floor(wp_max_upload_size() / MB_IN_BYTES));
                $max_size_mb = absint($settings['max_size_mb'] ?? $site_max_mb);
                $allowed = array_values(array_intersect(
                    array_map('sanitize_key', (array) ($settings['allowed_types'] ?? [])),
                    array_keys(self::UPLOAD_TYPE_GROUPS)
                ));
                $clean_settings = [
                    'max_size_mb'   => min(max(1, $max_size_mb), $site_max_mb),
                    'allowed_types' => !empty($allowed) ? $allowed : ['images'],
                ];
                break;
        }

        $label = isset($element['label']) ? sanitize_text_field($element['label']) : '';

        return [
            'id'       => self::sanitizeId($element['id'] ?? '', 'el'),
            'type'     => $type,
            'label'    => $label,
            'required' => !empty($element['required']),
            'settings' => $clean_settings,
        ];
    }

    /**
     * Sanitize option rows for select/multiselect/checkbox(multi) elements.
     *
     * @param mixed $options Raw options.
     */
    private static function sanitizeOptions($options): array
    {
        if (!is_array($options)) {
            return [];
        }

        $clean = [];
        foreach ($options as $option) {
            if (!is_array($option)) {
                continue;
            }
            $label = sanitize_text_field($option['label'] ?? '');
            $value = sanitize_text_field($option['value'] ?? $label);
            if ($value === '' && $label === '') {
                continue;
            }
            $clean[] = [
                'value' => $value !== '' ? $value : $label,
                'label' => $label !== '' ? $label : $value,
            ];
        }

        return $clean;
    }

    /**
     * Sanitize the discounts block: basis + maximum value + ascending boundaries + per-range rules.
     */
    private static function sanitizeDiscounts(array $discounts): array
    {
        $basis = isset($discounts['basis']) ? sanitize_key($discounts['basis']) : 'total_value';
        if (!in_array($basis, self::BASIS_MODES, true)) {
            $basis = 'total_value';
        }

        $max_value = $basis === 'total_count'
            ? absint($discounts['max_value'] ?? 0)
            : round(max(0, (float) ($discounts['max_value'] ?? 0)), 2);

        $raw_ranges = isset($discounts['ranges']) && is_array($discounts['ranges'])
            ? array_values($discounts['ranges'])
            : [];

        // Boundary points travel with the range they open, so the pairing
        // survives clamping, sorting and de-duplication. ranges[0] sits below
        // the first point, so the range opened by boundaries[$i] is
        // raw_ranges[$i + 1].
        $points = [];
        foreach (array_values((array) ($discounts['boundaries'] ?? [])) as $index => $boundary) {
            $number = $basis === 'total_count' ? absint($boundary) : round(max(0, (float) $boundary), 2);

            // max_value is the domain the range picker covers. A point beyond
            // it is unreachable in the editor, so pull it back to the edge
            // instead of leaving an invisible tier that still discounts the
            // storefront box. max_value 0 means "never configured" (configs
            // predating the field), so those boundaries are left alone.
            if ($max_value > 0 && $number > $max_value) {
                $number = $max_value;
            }

            if ($number > 0) {
                $points[] = ['value' => $number, 'range' => $raw_ranges[$index + 1] ?? null];
            }
        }

        usort($points, static fn(array $a, array $b): int => $a['value'] <=> $b['value']);

        $boundaries = [];
        $ordered_raw = [$raw_ranges[0] ?? null];
        foreach ($points as $point) {
            // Clamping can collapse two points onto the same value; the later
            // one loses its segment along with its rules.
            if (in_array($point['value'], $boundaries, true)) {
                continue;
            }
            $boundaries[] = $point['value'];
            $ordered_raw[] = $point['range'];
            if (count($boundaries) >= self::MAX_RANGE_POINTS) {
                break;
            }
        }

        $range_count = count($boundaries) + 1;

        $ranges = [];
        for ($i = 0; $i < $range_count; $i++) {
            $raw = isset($ordered_raw[$i]) && is_array($ordered_raw[$i]) ? $ordered_raw[$i] : [];

            $freebies = array_values(array_unique(array_filter(array_map(
                'absint',
                isset($raw['freebies']) && is_array($raw['freebies']) ? $raw['freebies'] : []
            ))));

            $discount = isset($raw['discount']) && is_array($raw['discount']) ? $raw['discount'] : [];
            $discount_type = isset($discount['type']) ? sanitize_key($discount['type']) : 'none';
            if (!in_array($discount_type, self::DISCOUNT_TYPES, true)) {
                $discount_type = 'none';
            }
            $amount = round(max(0, (float) ($discount['amount'] ?? 0)), 2);
            if ($discount_type === 'percent') {
                $amount = min($amount, 100);
            }
            if ($amount <= 0) {
                $discount_type = 'none';
                $amount = 0;
            }

            $ranges[] = [
                'freebies' => $freebies,
                'discount' => [
                    'type'   => $discount_type,
                    'amount' => $amount,
                ],
            ];
        }

        return [
            'basis'      => $basis,
            'max_value'  => $max_value,
            'boundaries' => $boundaries,
            'ranges'     => $ranges,
        ];
    }

    /**
     * Normalize an id string, generating one when missing.
     */
    private static function sanitizeId($id, string $prefix): string
    {
        $id = sanitize_key((string) $id);
        return $id !== '' ? $id : uniqid($prefix . '_');
    }

    /**
     * Format a child's unit price the way WooCommerce prices a product: a
     * struck-through regular price next to the sale price when the child is
     * discounted, plain price otherwise.
     *
     * Used by the builder cards (live product prices) and by the cart /
     * checkout / email rows (frozen snapshot prices), so both read the same.
     *
     * @param float $price         Active price actually charged.
     * @param float $regular_price Pre-sale price, 0 when unknown.
     * @return string Price HTML (safe for wp_kses_post).
     */
    public static function formatChildPrice(float $price, float $regular_price): string
    {
        if ($regular_price <= $price) {
            return wc_price($price);
        }

        // Spans rather than wc_format_sale_price()'s <del>/<ins>: the Cart and
        // Checkout blocks sanitize item data against a small tag allowlist
        // (a, b, em, i, strong, br, abbr, span), so <del>/<ins> are dropped and
        // the two prices would render as indistinguishable plain text. Spans
        // with classes survive, and the visually-hidden labels replace the
        // aria-hidden pairing WooCommerce uses, which is stripped too.
        return sprintf(
            '<span class="arraysubs-price arraysubs-price--was">'
                . '<span class="screen-reader-text">%1$s </span>%2$s</span> '
            . '<span class="arraysubs-price arraysubs-price--now">'
                . '<span class="screen-reader-text">%3$s </span>%4$s</span>',
            esc_html__('Original price:', 'arraysubs'),
            wc_price($regular_price),
            esc_html__('Current price:', 'arraysubs'),
            wc_price($price)
        );
    }

    /**
     * Resolve the selectable product IDs for a product/categories element.
     *
     * @param array $element  Normalized element.
     * @param array $schedule Box schedule — required, since it decides which
     *                        subscription products are eligible at all.
     * @return int[] Product IDs (published, purchasable checked later).
     */
    public static function resolveElementProducts(array $element, array $schedule): array
    {
        if ($element['type'] === 'product') {
            $product_id = absint($element['settings']['product_id']);
            return self::isEligibleChildProduct($product_id, $schedule) ? [$product_id] : [];
        }

        if ($element['type'] !== 'categories') {
            return [];
        }

        $query = new \WP_Query([
            'post_type'      => 'product',
            'post_status'    => 'publish',
            'posts_per_page' => self::MAX_CATEGORY_PRODUCTS,
            'orderby'        => 'title',
            'order'          => 'ASC',
            'fields'         => 'ids',
            'no_found_rows'  => true,
            'tax_query'      => [
                [
                    'taxonomy' => 'product_cat',
                    'field'    => 'term_id',
                    'terms'    => array_map('absint', $element['settings']['category_ids']),
                ],
            ],
        ]);

        return array_values(array_filter(
            array_map('absint', $query->posts),
            static fn(int $id): bool => self::isEligibleChildProduct($id, $schedule)
        ));
    }

    /**
     * Resolve the products a customer can actually pick for an element.
     *
     * `resolveElementProducts()` answers "what belongs to this element"; this
     * answers "what will render as a card", applying the same purchasable /
     * in-stock / priced filter the builder view uses. Access-restriction
     * features (Member Access shop rules) hook `woocommerce_is_purchasable`,
     * so the answer is per visitor.
     *
     * @param array $element  Normalized element.
     * @param array $schedule Box schedule.
     * @return int[] Product IDs.
     */
    public static function getSelectableChildIds(array $element, array $schedule): array
    {
        $selectable = [];

        foreach (self::resolveElementProducts($element, $schedule) as $child_id) {
            $child = wc_get_product($child_id);

            if (
                !$child instanceof \WC_Product
                || !$child->is_purchasable()
                || !$child->is_in_stock()
                || (float) $child->get_price() <= 0
            ) {
                continue;
            }

            $selectable[] = (int) $child_id;
        }

        return $selectable;
    }

    /**
     * The smallest number of items an element demands from the customer.
     *
     * @param array $element Normalized element.
     * @return int
     */
    public static function getElementMinCount(array $element): int
    {
        if ($element['type'] === 'categories') {
            return max((int) $element['settings']['min_count'], $element['required'] ? 1 : 0);
        }

        return $element['required'] ? 1 : 0;
    }

    /**
     * Whether the box can be assembled at all by the current visitor.
     *
     * A required element whose products are all unavailable renders an empty
     * grid: nothing to pick, and an add-to-cart that can only ever answer
     * "select at least 1 item". The bundle refuses up front in the same
     * situation, and so does the box now.
     *
     * @param int        $product_id Box product ID.
     * @param array|null $config     Normalized config; resolved when omitted.
     * @return true|\WP_Error True when assemblable, error describing the first
     *                        blocking element otherwise.
     */
    public static function validateAvailability(int $product_id, ?array $config = null)
    {
        if ($config === null) {
            $config = self::getConfig($product_id);
        }

        if (!is_array($config) || empty($config['steps'])) {
            return new \WP_Error(
                'arraysubs_box_unconfigured',
                __('This subscription box is not available yet.', 'arraysubs')
            );
        }

        $schedule = isset($config['schedule']) && is_array($config['schedule'])
            ? $config['schedule']
            : self::defaultSchedule();

        foreach ($config['steps'] as $step) {
            foreach ($step['elements'] as $element) {
                if (!in_array($element['type'], ['product', 'categories'], true)) {
                    continue;
                }

                if (self::getElementMinCount($element) < 1) {
                    continue;
                }

                if (!empty(self::getSelectableChildIds($element, $schedule))) {
                    continue;
                }

                $label = $element['label'] !== '' ? $element['label'] : $step['title'];

                return new \WP_Error('arraysubs_box_element_unavailable', sprintf(
                    /* translators: %s: box step or element label. */
                    __('"%s" has nothing available right now, so this subscription box cannot be built.', 'arraysubs'),
                    arraysubs_translate_saved_text($label)
                ));
            }
        }

        return true;
    }

    /**
     * Membership fallback for products that fall outside the capped resolved
     * list (MAX_CATEGORY_PRODUCTS). A concrete product element matches by ID;
     * a categories element matches by direct term membership, so catalog
     * growth beyond the cap never invalidates a legitimately-chosen product.
     */
    private static function childBelongsToElement(array $element, int $child_id, array $schedule): bool
    {
        if (!self::isEligibleChildProduct($child_id, $schedule)) {
            return false;
        }

        if ($element['type'] === 'product') {
            return $child_id === absint($element['settings']['product_id']);
        }

        if ($element['type'] === 'categories') {
            return has_term(
                array_map('absint', $element['settings']['category_ids']),
                'product_cat',
                $child_id
            );
        }

        return false;
    }

    /**
     * Whether a product can be offered inside a box.
     *
     * A box is a single recurring purchase, so its contents must all bill on
     * the same cycle. Eligible products are:
     *  - simple catalog products (no variable/grouped/external parents, no
     *    other boxes);
     *  - either NON-subscription products (billed once inside the box), or
     *    subscription products whose billing period AND interval match the
     *    box schedule exactly;
     *  - never subscription products with "different renewal price" enabled,
     *    because their price would drift away from the frozen box total.
     *
     * @param int   $product_id Candidate product ID.
     * @param array $schedule   Box schedule (period/interval). Required — an
     *                          omitted schedule silently rejected every
     *                          subscription product.
     */
    public static function isEligibleChildProduct(int $product_id, array $schedule): bool
    {
        if ($product_id <= 0 || self::isBoxProduct($product_id)) {
            return false;
        }

        $product = wc_get_product($product_id);
        if (!$product instanceof \WC_Product || !$product->is_type('simple')) {
            return false;
        }

        $is_subscription = function_exists('arraysubs_is_subscription_product')
            && arraysubs_is_subscription_product($product_id);

        if (!$is_subscription) {
            return true;
        }

        // Different renewal price would break the frozen box total.
        if (get_post_meta($product_id, '_enable_renewal_price', true) === 'yes') {
            return false;
        }

        $period = (string) (get_post_meta($product_id, '_subscription_period', true) ?: 'month');
        $interval = (int) (get_post_meta($product_id, '_subscription_interval', true) ?: 1);

        return (bool) apply_filters(
            'arraysubs_compound_subscription_child_matches_schedule',
            $period === ($schedule['period'] ?? '') && $interval === (int) ($schedule['interval'] ?? 0),
            $product_id,
            $schedule
        );
    }

    /**
     * Compute the config signature used to detect admin edits after add-to-cart.
     */
    public static function getConfigSignature(array $config): string
    {
        return md5((string) wp_json_encode($config));
    }

    /**
     * Locate the discount range index for a basis value.
     * Ranges: [0, b1), [b1, b2), ... [bn, INF).
     */
    public static function findRangeIndex(array $discounts, float $basis_value): int
    {
        $index = 0;
        foreach ((array) ($discounts['boundaries'] ?? []) as $boundary) {
            if ($basis_value >= (float) $boundary) {
                $index++;
            }
        }
        return $index;
    }

    /**
     * Authoritative pricing: subtotal -> basis -> range -> discount + freebies.
     *
     * @param array $config    Normalized config.
     * @param array $selection Rows of ['product_id','qty','price'].
     */
    public static function computePricing(array $config, array $selection): array
    {
        $subtotal = 0.0;
        $count = 0;
        $signup_fee = 0.0;
        $keep_signup_fees = !empty($config['schedule']['keep_signup_fees']);

        foreach ($selection as $row) {
            $subtotal += (float) $row['price'] * (int) $row['qty'];
            $count += (int) $row['qty'];

            // Signup fees are charged once per included product (not × qty),
            // mirroring the engine's per-line signup fee convention.
            if ($keep_signup_fees) {
                $signup_fee += (float) ($row['signup_fee'] ?? 0);
            }
        }

        $signup_fee = round($signup_fee, wc_get_price_decimals());

        $subtotal = round($subtotal, wc_get_price_decimals());
        $discounts = $config['discounts'];
        $basis_value = $discounts['basis'] === 'total_count' ? (float) $count : $subtotal;
        $range_index = self::findRangeIndex($discounts, $basis_value);
        $range = $discounts['ranges'][$range_index] ?? ['freebies' => [], 'discount' => ['type' => 'none', 'amount' => 0]];

        $discount_value = 0.0;
        if ($range['discount']['type'] === 'fixed') {
            $discount_value = min($subtotal, (float) $range['discount']['amount']);
        } elseif ($range['discount']['type'] === 'percent') {
            $discount_value = $subtotal * ((float) $range['discount']['amount'] / 100);
        }
        $discount_value = round($discount_value, wc_get_price_decimals());

        return [
            'subtotal'        => $subtotal,
            'basis'           => $discounts['basis'],
            'basis_value'     => $basis_value,
            'range_index'     => $range_index,
            'discount_type'   => $range['discount']['type'],
            'discount_amount' => (float) $range['discount']['amount'],
            'discount_value'  => $discount_value,
            'freebies'        => array_map('absint', $range['freebies']),
            // Recurring box total (signup fee is a one-time charge on top).
            'total'           => round(max(0, $subtotal - $discount_value), wc_get_price_decimals()),
            'signup_fee'      => $signup_fee,
        ];
    }

    /**
     * Validate a customer submission against the config. Server is the price
     * authority: client totals are never trusted.
     *
     * @param int   $product_id Box product ID.
     * @param array $config     Normalized config.
     * @param array $selections Map element_id => rows of ['product_id','qty'].
     * @param array $inputs     Map element_id => raw value (uploads: signed token payloads).
     * @return array|\WP_Error  ['selection','inputs','pricing','signature'] or error.
     */
    public static function validateSelection(int $product_id, array $config, array $selections, array $inputs)
    {
        // Say why the box cannot be built before complaining that the customer
        // picked nothing from a step that had nothing to pick.
        $availability = self::validateAvailability($product_id, $config);

        if (is_wp_error($availability)) {
            return $availability;
        }

        $normalized_selection = [];
        $selection_by_element = [];
        $normalized_inputs = [];
        $schedule = $config['schedule'];

        foreach ($config['steps'] as $step) {
            foreach ($step['elements'] as $element) {
                $element_id = $element['id'];

                if (in_array($element['type'], ['product', 'categories'], true)) {
                    $rows = isset($selections[$element_id]) && is_array($selections[$element_id])
                        ? $selections[$element_id]
                        : [];
                    $allowed = self::resolveElementProducts($element, $schedule);
                    $element_qty = 0;

                    foreach ($rows as $row) {
                        $child_id = absint($row['product_id'] ?? 0);
                        $qty = absint($row['qty'] ?? 0);
                        if ($child_id <= 0 || $qty <= 0) {
                            continue;
                        }

                        if (!in_array($child_id, $allowed, true) && !self::childBelongsToElement($element, $child_id, $schedule)) {
                            return new \WP_Error('arraysubs_box_invalid_product', sprintf(
                                /* translators: %s: step title. */
                                __('An invalid product was selected in "%s".', 'arraysubs'),
                                arraysubs_translate_saved_text($step['title'])
                            ));
                        }

                        $child = wc_get_product($child_id);
                        if (!$child || !$child->is_purchasable() || !$child->is_in_stock()) {
                            return new \WP_Error('arraysubs_box_unavailable_product', sprintf(
                                /* translators: %s: product name. */
                                __('"%s" is currently unavailable. Please adjust your box.', 'arraysubs'),
                                $child ? $child->get_name() : ('#' . $child_id)
                            ));
                        }

                        $price = (float) $child->get_price();
                        if ($price <= 0) {
                            return new \WP_Error('arraysubs_box_invalid_price', sprintf(
                                /* translators: %s: product name. */
                                __('"%s" cannot be added to a subscription box.', 'arraysubs'),
                                $child->get_name()
                            ));
                        }

                        if (
                            $element['type'] === 'product'
                            && $qty > (int) $element['settings']['max_qty']
                        ) {
                            return new \WP_Error('arraysubs_box_qty', sprintf(
                                /* translators: 1: product name, 2: max quantity. */
                                __('You can add at most %2$d of "%1$s".', 'arraysubs'),
                                $child->get_name(),
                                (int) $element['settings']['max_qty']
                            ));
                        }

                        // Stock: block overselling managed-stock products that
                        // do not allow backorders (renewal reproduction is a
                        // separate, snapshot-based path and is not gated here).
                        if ($child->managing_stock() && !$child->backorders_allowed() && !$child->has_enough_stock($qty)) {
                            return new \WP_Error('arraysubs_box_stock', sprintf(
                                /* translators: 1: product name, 2: available quantity. */
                                __('Only %2$d of "%1$s" left in stock. Please lower the quantity.', 'arraysubs'),
                                $child->get_name(),
                                (int) $child->get_stock_quantity()
                            ));
                        }

                        $element_qty += $qty;
                        $selection_by_element[$element_id][] = ['product_id' => $child_id, 'qty' => $qty];

                        $found = false;
                        foreach ($normalized_selection as &$existing) {
                            if ($existing['product_id'] === $child_id) {
                                $existing['qty'] += $qty;
                                $found = true;
                                break;
                            }
                        }
                        unset($existing);

                        if (!$found) {
                            $normalized_selection[] = [
                                'product_id'    => $child_id,
                                'qty'           => $qty,
                                'name'          => $child->get_name(),
                                'price'         => $price,
                                // Frozen alongside the active price so cart,
                                // checkout and emails can show the sale the
                                // customer actually bought at, the way
                                // WooCommerce shows it on the shop.
                                'regular_price' => (float) $child->get_regular_price(),
                                'signup_fee'    => (float) get_post_meta($child_id, '_signup_fee', true),
                            ];
                        }
                    }

                    if ($element['type'] === 'categories') {
                        $min = (int) $element['settings']['min_count'];
                        $max = (int) $element['settings']['max_count'];
                        $effective_min = max($min, $element['required'] ? 1 : 0);

                        if ($element_qty < $effective_min) {
                            return new \WP_Error('arraysubs_box_min', sprintf(
                                /* translators: 1: minimum count, 2: step title. */
                                _n(
                                    'Please select at least %1$d item in "%2$s".',
                                    'Please select at least %1$d items in "%2$s".',
                                    $effective_min,
                                    'arraysubs'
                                ),
                                $effective_min,
                                arraysubs_translate_saved_text($step['title'])
                            ));
                        }
                        if ($max > 0 && $element_qty > $max) {
                            return new \WP_Error('arraysubs_box_max', sprintf(
                                /* translators: 1: maximum count, 2: step title. */
                                _n(
                                    'You can select at most %1$d item in "%2$s".',
                                    'You can select at most %1$d items in "%2$s".',
                                    $max,
                                    'arraysubs'
                                ),
                                $max,
                                arraysubs_translate_saved_text($step['title'])
                            ));
                        }
                    } elseif ($element['required'] && $element_qty < 1) {
                        return new \WP_Error('arraysubs_box_required', sprintf(
                            /* translators: 1: element label or product name, 2: step title. */
                            __('"%1$s" is required in "%2$s".', 'arraysubs'),
                            $element['label'] !== '' ? arraysubs_translate_saved_text($element['label']) : __('This item', 'arraysubs'),
                            arraysubs_translate_saved_text($step['title'])
                        ));
                    }

                    continue;
                }

                // Non-product elements collect customer input.
                $input = self::validateInputElement($element, $step, $inputs[$element_id] ?? null);
                if (is_wp_error($input)) {
                    return $input;
                }
                if ($input !== null) {
                    $normalized_inputs[] = $input;
                }
            }
        }

        if (empty($normalized_selection)) {
            return new \WP_Error(
                'arraysubs_box_empty',
                __('Please add at least one product to your box.', 'arraysubs')
            );
        }

        $pricing = self::computePricing($config, $normalized_selection);

        if ($pricing['total'] <= 0) {
            return new \WP_Error(
                'arraysubs_box_zero_total',
                __('The box total must be greater than zero.', 'arraysubs')
            );
        }

        // Resolve freebies to purchasable snapshot rows; silently skip broken ones.
        $freebie_rows = [];
        foreach ($pricing['freebies'] as $freebie_id) {
            $freebie = wc_get_product($freebie_id);
            if ($freebie && $freebie->is_purchasable()) {
                $freebie_rows[] = [
                    'product_id' => $freebie_id,
                    'qty'        => 1,
                    'name'       => $freebie->get_name(),
                ];
            }
        }
        $pricing['freebie_rows'] = $freebie_rows;

        return [
            'product_id'           => $product_id,
            'selection'            => $normalized_selection,
            'selection_by_element' => $selection_by_element,
            'inputs'               => $normalized_inputs,
            'pricing'              => $pricing,
            'signature'            => self::getConfigSignature($config),
        ];
    }

    /**
     * Validate one non-product element input; null when empty and optional.
     *
     * @param mixed $value Raw submitted value.
     * @return array|\WP_Error|null
     */
    private static function validateInputElement(array $element, array $step, $value)
    {
        // The frozen snapshot keeps the saved label; only the message shows the translation.
        $label = $element['label'] !== '' ? $element['label'] : $step['title'];

        $required_error = new \WP_Error('arraysubs_box_required_input', sprintf(
            /* translators: %s: field label. */
            __('"%s" is required.', 'arraysubs'),
            arraysubs_translate_saved_text($label)
        ));

        switch ($element['type']) {
            case 'text':
                $value = is_scalar($value) ? sanitize_text_field((string) $value) : '';
                $value = mb_substr($value, 0, 500);
                break;

            case 'textarea':
                $value = is_scalar($value) ? sanitize_textarea_field((string) $value) : '';
                $value = mb_substr($value, 0, 5000);
                break;

            case 'checkbox':
                if ($element['settings']['mode'] === 'single') {
                    $checked = !empty($value) && $value !== 'no';
                    if ($element['required'] && !$checked) {
                        return $required_error;
                    }
                    if (!$checked) {
                        return null;
                    }
                    return [
                        'element_id' => $element['id'],
                        'label'      => $label,
                        'type'       => 'checkbox',
                        'value'      => __('Yes', 'arraysubs'),
                        'raw'        => 'yes',
                    ];
                }
                // Multi checkbox falls through to option-list handling.
                $raw = self::filterOptionValues($element['settings']['options'], $value);
                if (empty($raw)) {
                    return $element['required'] ? $required_error : null;
                }
                return [
                    'element_id' => $element['id'],
                    'label'      => $label,
                    'type'       => 'checkbox',
                    'value'      => implode(', ', self::labelsForValues($element['settings']['options'], $raw)),
                    'raw'        => $raw,
                ];

            case 'multiselect':
                $raw = self::filterOptionValues($element['settings']['options'], $value);
                if (empty($raw)) {
                    return $element['required'] ? $required_error : null;
                }
                return [
                    'element_id' => $element['id'],
                    'label'      => $label,
                    'type'       => 'multiselect',
                    'value'      => implode(', ', self::labelsForValues($element['settings']['options'], $raw)),
                    'raw'        => $raw,
                ];

            case 'select':
                $value = is_scalar($value) ? sanitize_text_field((string) $value) : '';
                if ($value !== '' && !in_array($value, array_column($element['settings']['options'], 'value'), true)) {
                    $value = '';
                }
                break;

            case 'upload':
                $file = UploadHandler::resolveToken(is_array($value) ? $value : []);
                if ($file === null) {
                    if ($element['required']) {
                        return $required_error;
                    }
                    return null;
                }
                return [
                    'element_id' => $element['id'],
                    'label'      => $label,
                    'type'       => 'upload',
                    'value'      => $file['name'],
                    'file'       => $file,
                ];
        }

        if (!is_string($value)) {
            $value = '';
        }

        if ($value === '') {
            return $element['required'] ? $required_error : null;
        }

        return [
            'element_id' => $element['id'],
            'label'      => $label,
            'type'       => $element['type'],
            'value'      => $value,
        ];
    }

    /**
     * Map option values to their configured labels (falls back to the value).
     *
     * @param array    $options Configured options.
     * @param string[] $values  Chosen values.
     * @return string[]
     */
    private static function labelsForValues(array $options, array $values): array
    {
        $map = [];
        foreach ($options as $option) {
            $map[$option['value']] = $option['label'];
        }
        return array_map(static fn($value) => $map[$value] ?? $value, $values);
    }

    /**
     * Keep only submitted values that exist in the configured option list.
     *
     * @param array $options Configured options.
     * @param mixed $values  Submitted values.
     * @return string[]
     */
    private static function filterOptionValues(array $options, $values): array
    {
        $allowed = array_column($options, 'value');
        $values = is_array($values) ? $values : [$values];

        $clean = [];
        foreach ($values as $value) {
            if (!is_scalar($value)) {
                continue;
            }
            $value = sanitize_text_field((string) $value);
            if (in_array($value, $allowed, true)) {
                $clean[] = $value;
            }
        }

        return array_values(array_unique($clean));
    }

    /**
     * Build the frozen order/subscription contents payload from validated data.
     *
     * @param array $validated Result of validateSelection().
     */
    public static function buildContentsPayload(array $validated): array
    {
        $inputs = [];
        foreach ($validated['inputs'] as $input) {
            $row = [
                'element_id' => $input['element_id'],
                'label'      => $input['label'],
                'type'       => $input['type'],
                'value'      => $input['value'],
            ];
            if (isset($input['raw'])) {
                $row['raw'] = $input['raw'];
            }
            if (isset($input['file'])) {
                $row['file'] = [
                    'name' => $input['file']['name'],
                    'path' => $input['file']['path'],
                    'url'  => $input['file']['url'],
                ];
            }
            $inputs[] = $row;
        }

        return [
            'children' => $validated['selection'],
            'freebies' => $validated['pricing']['freebie_rows'],
            'inputs'   => $inputs,
            'pricing'  => [
                'subtotal'        => $validated['pricing']['subtotal'],
                'basis'           => $validated['pricing']['basis'],
                'basis_value'     => $validated['pricing']['basis_value'],
                'discount_type'   => $validated['pricing']['discount_type'],
                'discount_amount' => $validated['pricing']['discount_amount'],
                'discount_value'  => $validated['pricing']['discount_value'],
                'total'           => $validated['pricing']['total'],
                'signup_fee'      => $validated['pricing']['signup_fee'] ?? 0,
            ],
        ];
    }
}
