<?php

/**
 * Attaches third-party items (courses, memberships) to subscription products.
 *
 * Generalises the storage and picker the LearnPress integration proved out, so
 * each additional LMS is a few lines of configuration rather than another copy
 * of the same four hundred.
 *
 * Items are stored as one non-unique meta row per ID rather than a serialised
 * array — that is what makes "which products grant this course?" a plain indexed
 * meta query instead of a full scan.
 *
 * Lives in Support/ so the feature Provider never instantiates it.
 *
 * @package ArraySubs\Features\Integrations\Support
 */

namespace ArraySubs\Features\Integrations\Support;

defined('ABSPATH') || exit;

use WP_Query;

/**
 * Class PurchasableAttachment
 */
final class PurchasableAttachment
{
    /**
     * Highest page the search will serve, per the large-dataset rule in AGENTS.md.
     *
     * @var int
     */
    public const MAX_SEARCH_PAGES = 5;

    /**
     * Items returned per search page.
     *
     * @var int
     */
    public const SEARCH_PER_PAGE = 20;

    /**
     * Integration slug, e.g. 'tutor'.
     *
     * @var string
     */
    private string $slug;

    /**
     * Post type of the attachable item.
     *
     * @var string
     */
    private string $post_type;

    /**
     * Meta key holding one attached ID per row.
     *
     * @var string
     */
    private string $meta_key;

    /**
     * Constructor.
     *
     * @param string $slug      Integration slug.
     * @param string $post_type Attachable post type.
     */
    public function __construct(string $slug, string $post_type)
    {
        $this->slug      = sanitize_key($slug);
        $this->post_type = $post_type;
        $this->meta_key  = '_arraysubs_' . $this->slug . '_item';
    }

    /**
     * Meta key this instance reads and writes.
     *
     * @return string
     */
    public function metaKey(): string
    {
        return $this->meta_key;
    }

    /**
     * POST key for the simple/parent product picker.
     *
     * @return string
     */
    public function productField(): string
    {
        return '_arraysubs_' . $this->slug . '_items_product';
    }

    /**
     * POST key for the per-variation pickers.
     *
     * Variations use a separate key so their loop indexes cannot collide with the
     * parent select's auto-indexed values inside one submission.
     *
     * @return string
     */
    public function variationField(): string
    {
        return '_arraysubs_' . $this->slug . '_items_variation';
    }

    // ---------------------------------------------------------------------
    // Storage
    // ---------------------------------------------------------------------

    /**
     * Items attached to a product or variation.
     *
     * @param int $product_id Product or variation ID.
     * @return int[]
     */
    public function get(int $product_id): array
    {
        if ($product_id <= 0) {
            return [];
        }

        $items = get_post_meta($product_id, $this->meta_key, false);

        if (!is_array($items)) {
            return [];
        }

        return array_values(array_unique(array_filter(array_map('absint', $items))));
    }

    /**
     * Replace the items attached to a product or variation.
     *
     * @param int   $product_id Product or variation ID.
     * @param int[] $item_ids   Item IDs to store.
     * @return void
     */
    public function set(int $product_id, array $item_ids): void
    {
        if ($product_id <= 0) {
            return;
        }

        $item_ids = array_values(array_unique(array_filter(array_map('absint', $item_ids))));
        $existing = $this->get($product_id);

        sort($item_ids);
        sort($existing);

        if ($item_ids === $existing) {
            return;
        }

        delete_post_meta($product_id, $this->meta_key);

        foreach ($item_ids as $item_id) {
            add_post_meta($product_id, $this->meta_key, $item_id);
        }
    }

    /**
     * Items a product grants, including its variations.
     *
     * A variation's own list wins; an empty one falls back to the parent so items
     * attached at product level still count.
     *
     * @param \WC_Product $product Product object.
     * @return int[]
     */
    public function forProduct(\WC_Product $product): array
    {
        $items = $this->get($product->get_id());

        if ($product->is_type('variable')) {
            foreach ($product->get_children() as $variation_id) {
                $items = array_merge($items, $this->get((int) $variation_id));
            }
        }

        return array_values(array_unique($items));
    }

    /**
     * Items granted by any of a set of purchasables.
     *
     * @param int[] $product_ids Product and/or variation IDs.
     * @return int[]
     */
    public function forProductIds(array $product_ids): array
    {
        $items = [];

        foreach (array_filter(array_map('absint', $product_ids)) as $product_id) {
            $items = array_merge($items, $this->get($product_id));
        }

        return array_values(array_unique($items));
    }

    // ---------------------------------------------------------------------
    // Posted values
    // ---------------------------------------------------------------------

    /**
     * Reduce a posted value to a list of valid item IDs.
     *
     * @param mixed $posted Raw posted value.
     * @return int[]
     */
    public function sanitizePosted($posted): array
    {
        if (!is_array($posted)) {
            $posted = [$posted];
        }

        // The picker renders a hidden marker so an emptied selection is saved as
        // empty rather than read as "field never rendered".
        unset($posted['__submitted']);

        $item_ids = array_values(array_unique(array_filter(array_map('absint', $posted))));

        if (empty($item_ids)) {
            return [];
        }

        $post_type = $this->post_type;

        return array_values(array_filter(
            $item_ids,
            static fn(int $item_id): bool => get_post_type($item_id) === $post_type
        ));
    }

    // ---------------------------------------------------------------------
    // Admin picker
    // ---------------------------------------------------------------------

    /**
     * Render the multi-select.
     *
     * @param string   $field_name  Input name, without the trailing array marker.
     * @param string   $field_id    Input DOM id.
     * @param int[]    $item_ids    Selected item IDs.
     * @param bool     $is_visible  Whether the section starts visible.
     * @param string[] $labels      title, description, field_label, empty_hint, placeholder.
     * @param callable|null $disabled_check Receives an item ID, returns a reason string or ''.
     * @return void
     */
    public function renderPicker(
        string $field_name,
        string $field_id,
        array $item_ids,
        bool $is_visible,
        array $labels,
        ?callable $disabled_check = null
    ): void {
        ?>
        <div class="arraysubs-variation-section show_if_subscription arraysubs-attachment-section arraysubs-attachment-section--<?php echo esc_attr($this->slug); ?>"<?php echo $is_visible ? '' : ' style="display:none;"'; ?>>
            <div class="arraysubs-section-title"><?php echo esc_html($labels['title'] ?? ''); ?></div>
            <span class="arraysubs-section-description"><?php echo esc_html($labels['description'] ?? ''); ?></span>

            <div class="arraysubs-variation-row">
                <div class="arraysubs-variation-col">
                    <label for="<?php echo esc_attr($field_id); ?>">
                        <?php echo esc_html($labels['field_label'] ?? ''); ?>
                    </label>
                    <select
                        id="<?php echo esc_attr($field_id); ?>"
                        name="<?php echo esc_attr($field_name); ?>[]"
                        class="arraysubs-attachment-select"
                        data-integration="<?php echo esc_attr($this->slug); ?>"
                        multiple="multiple"
                        data-placeholder="<?php echo esc_attr($labels['placeholder'] ?? ''); ?>">
                        <?php foreach ($item_ids as $item_id) : ?>
                            <?php
                            $reason = $disabled_check ? (string) call_user_func($disabled_check, (int) $item_id) : '';
                            ?>
                            <option
                                value="<?php echo esc_attr($item_id); ?>"
                                selected="selected"
                                <?php echo $reason !== '' ? 'disabled="disabled"' : ''; ?>>
                                <?php echo esc_html($this->itemTitle((int) $item_id)); ?><?php echo $reason !== '' ? ' — ' . esc_html($reason) : ''; ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <?php // Marks the field as rendered so an emptied selection is saved as empty rather than ignored. ?>
                    <input type="hidden" name="<?php echo esc_attr($field_name); ?>[__submitted]" value="1" />
                    <span class="description"><?php echo esc_html($labels['empty_hint'] ?? ''); ?></span>
                </div>
            </div>
        </div>
        <?php
    }

    /**
     * Serve one page of search results in select2's shape.
     *
     * The caller is responsible for the nonce and capability checks.
     *
     * @param string $term Search term.
     * @param int    $page Requested page.
     * @return array{results: array<int, array{id:int,text:string}>, pagination: array{more: bool}}
     */
    public function search(string $term, int $page): array
    {
        $page = max(1, $page);

        // Deep paging is capped: the picker is meant to be searched, not scrolled.
        if ($page > self::MAX_SEARCH_PAGES) {
            return ['results' => [], 'pagination' => ['more' => false]];
        }

        $args = [
            'post_type'              => $this->post_type,
            'post_status'            => ['publish', 'private'],
            'perm'                   => 'readable',
            'posts_per_page'         => self::SEARCH_PER_PAGE,
            'paged'                  => $page,
            'orderby'                => 'title',
            'order'                  => 'ASC',
            'ignore_sticky_posts'    => true,
            'update_post_meta_cache' => false,
            'update_post_term_cache' => false,
        ];

        if ($term !== '') {
            $args['s'] = $term;
        }

        $query   = new WP_Query($args);
        $results = [];

        foreach ($query->posts as $post) {
            $results[] = [
                'id'   => (int) $post->ID,
                'text' => $this->itemTitle((int) $post->ID),
            ];
        }

        return [
            'results'    => $results,
            'pagination' => [
                'more' => $page < self::MAX_SEARCH_PAGES && $page < (int) $query->max_num_pages,
            ],
        ];
    }

    /**
     * Human-readable item title, falling back to the ID.
     *
     * @param int $item_id Item ID.
     * @return string
     */
    public function itemTitle(int $item_id): string
    {
        $title = $item_id > 0 ? get_the_title($item_id) : '';

        if (is_string($title) && $title !== '') {
            return $title;
        }

        /* translators: %d: attached item ID. */
        return sprintf(__('#%d', 'arraysubs'), $item_id);
    }

    /**
     * Products that attach a given item, for reverse lookups.
     *
     * Capped and cached, so it must never decide a customer's access — use it for
     * "is this gated at all" and for building purchase links only.
     *
     * @param int  $item_id           Attached item ID.
     * @param bool $purchasable_only  Limit to published subscription products.
     * @return int[]
     */
    public function productsFor(int $item_id, bool $purchasable_only = true): array
    {
        if ($item_id <= 0) {
            return [];
        }

        $cache_key = 'arraysubs_att_' . $this->slug . '_' . ($purchasable_only ? 'buy' : 'any') . '_' . $item_id;
        $cached    = get_transient($cache_key);

        if (is_array($cached)) {
            return $cached;
        }

        $product_ids = get_posts([
            'post_type'              => ['product', 'product_variation'],
            // Spelled out rather than 'any', which drops statuses flagged
            // exclude_from_search — trash among them.
            'post_status'            => $purchasable_only
                ? ['publish', 'private']
                : ['publish', 'private', 'draft', 'pending', 'future', 'trash'],
            'posts_per_page'         => 100,
            'fields'                 => 'ids',
            'no_found_rows'          => true,
            'update_post_term_cache' => false,
            'meta_query'             => [
                [
                    'key'     => $this->meta_key,
                    'value'   => $item_id,
                    'compare' => '=',
                    'type'    => 'NUMERIC',
                ],
            ],
        ]);

        $product_ids = is_array($product_ids) ? array_map('absint', $product_ids) : [];

        if ($purchasable_only) {
            $product_ids = array_values(array_filter(
                $product_ids,
                static fn(int $id): bool => function_exists('arraysubs_is_subscription_product')
                    && arraysubs_is_subscription_product($id)
            ));
        }

        set_transient($cache_key, $product_ids, HOUR_IN_SECONDS);

        return $product_ids;
    }

    /**
     * Drop cached reverse lookups for an item.
     *
     * @param int $item_id Attached item ID.
     * @return void
     */
    public function flushCache(int $item_id): void
    {
        if ($item_id > 0) {
            delete_transient('arraysubs_att_' . $this->slug . '_buy_' . $item_id);
            delete_transient('arraysubs_att_' . $this->slug . '_any_' . $item_id);
        }
    }
}
