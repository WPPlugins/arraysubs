<?php

namespace ArraySubs\Developer;

use ArraySubs\Features\SubscriptionBox\Services\BoxConfig;

defined('ABSPATH') || exit;

/** Read-only catalog terms; these never replace an agreed subscription snapshot. */
final class Product
{
    private \WC_Product $product;

    private function __construct(\WC_Product $product)
    {
        $this->product = $product;
    }

    public static function fromId(int $product_id)
    {
        $product = wc_get_product($product_id);
        if (!$product instanceof \WC_Product) {
            return new \WP_Error('not_found', __('Product not found.', 'arraysubs'));
        }
        $visibility_id = $product->get_parent_id() ?: $product_id;
        if (('publish' !== get_post_status($product_id) && !current_user_can('read_post', $product_id))
            || ('publish' !== get_post_status($visibility_id) && !current_user_can('read_post', $visibility_id))) {
            return new \WP_Error('forbidden', __('This product is not published.', 'arraysubs'));
        }
        if (!arraysubs_is_subscription_product($product)) {
            return new \WP_Error('unsupported', __('This product is not a subscription product.', 'arraysubs'));
        }
        return new self($product);
    }

    public static function fromSlug(string $slug)
    {
        if ('' === trim($slug) || false !== strpos($slug, '/')) {
            return new \WP_Error('validation', __('Enter one product slug.', 'arraysubs'));
        }
        $ids = get_posts([
            'post_type' => ['product', 'product_variation'], 'post_status' => ['publish', 'private', 'draft', 'pending'],
            'name' => sanitize_title($slug), 'posts_per_page' => 2, 'fields' => 'ids', 'orderby' => 'ID', 'order' => 'ASC',
        ]);
        if (count($ids) > 1) {
            return new \WP_Error('ambiguous', __('More than one product matches this slug. Use its ID.', 'arraysubs'));
        }
        return $ids ? self::fromId((int) $ids[0]) : new \WP_Error('not_found', __('Product not found.', 'arraysubs'));
    }

    /**
     * Local canonical product URL only. Fragments are ignored. Query parameters
     * may select variation_id or attribute_*; other query parameters are rejected.
     * A partial attribute selection that matches several variations is ambiguous.
     */
    public static function fromUrl(string $url)
    {
        $parts = wp_parse_url($url);
        $home = wp_parse_url(home_url('/'));
        if (!is_array($parts) || !in_array($parts['scheme'] ?? '', ['http', 'https'], true)
            || isset($parts['user']) || isset($parts['pass'])
            || strtolower($parts['host'] ?? '') !== strtolower($home['host'] ?? '')
            || (int) ($parts['port'] ?? 0) !== (int) ($home['port'] ?? 0)) {
            return new \WP_Error('validation', __('Use a local canonical product URL.', 'arraysubs'));
        }
        $id = url_to_postid(preg_replace('/#.*$/', '', $url));
        $resolved = self::fromId((int) $id);
        if (is_wp_error($resolved)) {
            return $resolved;
        }
        $canonical_path = wp_parse_url($resolved->object()->get_permalink(), PHP_URL_PATH);
        if (untrailingslashit(rawurldecode($parts['path'] ?? '')) !== untrailingslashit(rawurldecode((string) $canonical_path))) {
            return new \WP_Error('validation', __('Use the canonical product URL.', 'arraysubs'));
        }
        parse_str($parts['query'] ?? '', $query);
        parse_str((string) wp_parse_url($resolved->object()->get_permalink(), PHP_URL_QUERY), $canonical_query);
        foreach ($canonical_query as $key => $value) {
            if (($query[$key] ?? null) !== $value) {
                return new \WP_Error('validation', __('Use the canonical product URL.', 'arraysubs'));
            }
            unset($query[$key]);
        }
        foreach ($query as $key => $value) {
            if (!is_scalar($value) || ('variation_id' !== $key && 0 !== strpos($key, 'attribute_'))) {
                return new \WP_Error('validation', __('Unsupported product URL parameters.', 'arraysubs'));
            }
        }
        if (!$query) {
            return $resolved;
        }
        $product = $resolved->object();
        if (!$product->is_type('variable')) {
            return new \WP_Error('validation', __('Variation parameters require a variable product.', 'arraysubs'));
        }
        $meta_query = [];
        $allowed_attributes = [];
        foreach ($product->get_attributes() as $attribute) {
            if ($attribute->get_variation()) {
                $allowed_attributes['attribute_' . sanitize_title($attribute->get_name())] = $attribute->is_taxonomy();
            }
        }
        foreach ($query as $key => $value) {
            if ('variation_id' === $key) {
                continue;
            }
            if (!array_key_exists($key, $allowed_attributes)) {
                return new \WP_Error('invalid_field', __('Unknown variation attribute.', 'arraysubs'));
            }
            $value = $allowed_attributes[$key] ? sanitize_title((string) $value) : wc_clean((string) $value);
            $meta_query[] = ['relation' => 'OR', ['key' => $key, 'value' => $value], ['key' => $key, 'value' => '']];
        }
        $lookup = ['post_type' => 'product_variation', 'post_status' => 'publish', 'post_parent' => $product->get_id(), 'posts_per_page' => 2, 'fields' => 'ids', 'orderby' => 'ID', 'order' => 'ASC', 'meta_query' => $meta_query];
        if (isset($query['variation_id'])) {
            if (!ctype_digit((string) $query['variation_id']) || (int) $query['variation_id'] <= 0) {
                return new \WP_Error('validation', __('Invalid variation ID.', 'arraysubs'));
            }
            $lookup['post__in'] = [(int) $query['variation_id']];
        }
        $matches = get_posts($lookup);
        if (count($matches) > 1) {
            return new \WP_Error('ambiguous', __('These attributes match more than one variation. Supply a variation ID.', 'arraysubs'));
        }
        return $matches ? self::fromId((int) $matches[0]) : new \WP_Error('not_found', __('No variation matches this URL.', 'arraysubs'));
    }

    public function object(): \WC_Product
    {
        return $this->product;
    }

    /** Related variations are paged independently; all catalog statuses are explicit. */
    public function variations(array $args = [])
    {
        if (array_diff(array_keys($args), ['page', 'per_page', 'output', 'fields'])) {
            return new \WP_Error('invalid_query', __('Unknown variation query option.', 'arraysubs'));
        }
        $page = Query::page($args);
        if (is_wp_error($page)) {
            return $page;
        }
        $output = $args['output'] ?? 'data';
        if (!in_array($output, ['ids', 'object', 'data'], true) || !is_array($args['fields'] ?? [])) {
            return new \WP_Error('validation', __('Choose a supported output mode.', 'arraysubs'));
        }
        $ids = get_posts([
            'post_type' => 'product_variation', 'post_status' => 'publish', 'post_parent' => $this->product->get_id(),
            'posts_per_page' => $page['per_page'] + 1, 'offset' => $page['offset'], 'fields' => 'ids', 'orderby' => 'ID', 'order' => 'ASC',
        ]);
        $more = count($ids) > $page['per_page'];
        $items = [];
        foreach (array_slice($ids, 0, $page['per_page']) as $id) {
            if ('ids' === $output) {
                $items[] = (int) $id;
                continue;
            }
            $resolved = self::fromId((int) $id);
            if (is_wp_error($resolved)) {
                continue;
            }
            $data = 'object' === $output ? $resolved->object() : $resolved->data($args['fields'] ?? []);
            if (is_wp_error($data)) {
                return $data;
            }
            $items[] = $data;
        }
        return Query::result($items, $page, $more);
    }

    /**
     * Catalog switch relationships, filtered by the existing eligibility service.
     * Subscription-specific credit, lifecycle and pending-switch checks belong to
     * the subscription's switch workflow, so this is not a payable switch quote.
     */
    public function plans(string $direction = 'upgrade', array $args = [])
    {
        if (array_diff(array_keys($args), ['page', 'per_page', 'output', 'fields'])) {
            return new \WP_Error('invalid_query', __('Unknown plan query option.', 'arraysubs'));
        }
        if (!in_array($direction, ['upgrade', 'downgrade', 'crossgrade'], true)) {
            return new \WP_Error('validation', __('Choose a valid plan direction.', 'arraysubs'));
        }
        $page = Query::page($args);
        if (is_wp_error($page)) {
            return $page;
        }
        $output = $args['output'] ?? 'ids';
        if (!in_array($output, ['ids', 'object', 'data'], true) || !is_array($args['fields'] ?? [])) {
            return new \WP_Error('invalid_query', __('Choose a supported product output mode.', 'arraysubs'));
        }
        $ids = (array) get_post_meta($this->product->get_id(), '_arraysubs_' . $direction . '_products', true);
        $ids = \ArraySubs\Features\PlanSwitching\Services\AdminProductSearch::filterEligibleTargetIds($this->product->get_id(), $ids, $direction);
        sort($ids, SORT_NUMERIC);
        $enabled = (bool) arraysubs_get_setting('plan_switching.enabled', true)
            && (bool) arraysubs_get_setting('plan_switching.allow_' . $direction . 's', true);
        if (!$enabled) {
            return array_merge(Query::result([], $page, false), ['enabled' => false, 'configured_count' => count($ids)]);
        }
        $items = [];
        foreach (array_slice($ids, $page['offset'], $page['per_page']) as $id) {
            $resolved = self::fromId($id);
            if (is_wp_error($resolved)) {
                continue;
            }
            $item = 'ids' === $output ? $id : ('object' === $output ? $resolved->object() : $resolved->data($args['fields'] ?? []));
            if (is_wp_error($item)) {
                return $item;
            }
            $items[] = $item;
        }
        return array_merge(Query::result($items, $page, count($ids) > $page['offset'] + $page['per_page'], count($ids)), ['enabled' => true]);
    }

    /** Only requested groups are resolved. No raw metadata, secret or file path group. */
    public function data(array $fields = [])
    {
        $selection = Fields::select(array_fill_keys(['identity', 'relationships', 'pricing', 'billing', 'trial', 'features', 'access', 'plans', 'modules'], null), $fields);
        if (is_wp_error($selection)) {
            return $selection;
        }
        $product = $this->product;
        $terms = null;
        $data = [];
        foreach (array_keys($selection) as $group) {
            if (in_array($group, ['billing', 'trial'], true) && null === $terms) {
                $terms = arraysubs_get_product_subscription_data($product) ?: [];
            }
            switch ($group) {
                case 'identity':
                    $data[$group] = ['id' => $product->get_id(), 'name' => $product->get_name(), 'slug' => $product->get_slug(), 'type' => $product->get_type(), 'status' => $product->get_status(), 'permalink' => $product->get_permalink()];
                    break;
                case 'relationships':
                    $data[$group] = ['parent_id' => $product->get_parent_id() ?: null, 'is_variable' => $product->is_type('variable'), 'is_variation' => $product->is_type('variation'), 'variations' => $product->is_type('variable') ? $this->variations(['output' => 'ids']) : Query::result([], ['page' => 1, 'per_page' => 20, 'offset' => 0], false)];
                    break;
                case 'pricing':
                    $data[$group] = ['price' => $product->get_price('edit'), 'regular_price' => $product->get_regular_price('edit'), 'sale_price' => $product->get_sale_price('edit'), 'currency' => get_woocommerce_currency(), 'tax_basis' => 'catalog', 'quantity' => 1];
                    break;
                case 'billing':
                    $data[$group] = ['period' => $terms['period'] ?? null, 'interval' => $terms['interval'] ?? null, 'length' => $terms['length'] ?? null, 'lifetime' => 'lifetime' === ($terms['period'] ?? ''), 'different_renewal_price_enabled' => !empty($terms['enable_different_renewal_price']), 'different_renewal_price' => !empty($terms['enable_different_renewal_price']) ? ($terms['different_renewal_price'] ?? null) : null, 'different_renewal_price_after' => !empty($terms['enable_different_renewal_price']) ? ($terms['different_renewal_price_after'] ?? null) : null];
                    break;
                case 'trial':
                    $data[$group] = ['length' => $terms['trial_length'] ?? 0, 'period' => $terms['trial_period'] ?? 'day', 'signup_fee' => $terms['signup_fee'] ?? 0];
                    break;
                case 'features':
                    $data[$group] = ['effective' => array_map(static function ($feature) { unset($feature['type']); return $feature; }, array_values(arraysubs_get_product_features($product->get_id()))), 'inherited' => $product->is_type('variation') && !arraysubs_read_stored_product_features($product->get_id())];
                    break;
                case 'plans':
                    $data[$group] = ['upgrades' => $this->plans('upgrade'), 'downgrades' => $this->plans('downgrade'), 'crossgrades' => $this->plans('crossgrade')];
                    break;
                case 'access':
                    $data[$group] = ['enabled' => arraysubs_is_members_access_enabled(), 'configured' => \ArraySubs\Features\MembersAccess\Services\PostRestrictionConfig::get($product->get_id())];
                    break;
                case 'modules':
                    $box = BoxConfig::isBoxProduct($product);
                    $config = $box ? BoxConfig::getConfig($product->get_id()) : null;
                    // Box selection fields may contain merchant text, but no
                    // customer uploads or private upload tokens exist here.
                    $data[$group] = apply_filters('arraysubs_developer_product_modules', ['box' => ['configured' => $box, 'enabled' => arraysubs_is_module_enabled('subscription_box'), 'terms' => $config]], $product);
                    break;
            }
        }
        return $data;
    }
}
