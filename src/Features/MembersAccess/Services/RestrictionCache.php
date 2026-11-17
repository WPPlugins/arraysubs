<?php

namespace ArraySubs\Features\MembersAccess\Services;

defined('ABSPATH') || exit;

use ArraySubs\Features\ElementorIntegration\Services\ElementCache;

/**
 * Keep responses that depend on member access out of shared caches.
 *
 * A page cache or CDN that stores one visitor's copy serves it to the next, so a
 * guest's denial can reach paying members. Every response whose output depends
 * on a restriction decision, allowed or denied, sends no-cache headers and
 * defines DONOTCACHEPAGE for WordPress page-cache plugins.
 *
 * The main request is checked on template_redirect, before any output, so the
 * headers reach CDNs. Gates met later while the page renders (templates,
 * widgets, listings) still define DONOTCACHEPAGE and send the headers while
 * output has not started. Secondary lists such as widgets and related products
 * stay cacheable when a restriction only leaves items out of them.
 */
class RestrictionCache
{
    public static $loadable = true;

    /** Shortcodes that render different output for different visitors. */
    private const GATE_SHORTCODES = ['arraysubs_restrict', 'arraysubs_visibility'];

    private static bool $marked = false;

    public function __construct()
    {
        if (!arraysubs_is_members_access_enabled()) {
            return;
        }

        // Ahead of the redirects and denials that start at priority 5.
        add_action('template_redirect', [$this, 'markMainRequest'], 1);
    }

    /**
     * Mark the current response as specific to this visitor.
     *
     * @param string $context url_rule, post, gate, listing or denial.
     */
    public static function markUncacheable(string $context): void
    {
        if (self::$marked) {
            return;
        }

        /**
         * Filter whether a response shaped by member access stays out of caches.
         *
         * Return false only when every cache in front of the site keeps guests,
         * members and different memberships apart.
         *
         * @param bool   $prevent Send no-cache headers and define DONOTCACHEPAGE.
         * @param string $context url_rule, post, gate, listing or denial.
         */
        if (!apply_filters('arraysubs_members_access_nocache', true, $context)) {
            return;
        }

        self::$marked = true;

        if (!defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true);
        }

        if (!headers_sent()) {
            nocache_headers();
        }
    }

    public static function isMarked(): bool
    {
        return self::$marked;
    }

    /**
     * Mark a main listing that leaves restricted posts out for this visitor.
     *
     * Call it before the exclusion is added to the query. A listing that would
     * never have shown the hidden posts, such as another category, stays cacheable.
     *
     * @param \WP_Query $query      Main query about to be filtered.
     * @param int[]     $hidden_ids Posts left out for this visitor.
     */
    public static function markHiddenFromListing(\WP_Query $query, array $hidden_ids): void
    {
        if (self::$marked || !$hidden_ids || !$query->is_main_query()) {
            return;
        }

        if (self::listingIncludes($query, array_map('absint', $hidden_ids))) {
            self::markUncacheable('listing');
        }
    }

    /** Mark the main request before output when restrictions decide what it shows. */
    public function markMainRequest(): void
    {
        if (self::$marked) {
            return;
        }

        $context = $this->mainRequestContext();
        if ($context !== '') {
            self::markUncacheable($context);
        }
    }

    private function mainRequestContext(): string
    {
        // A matching URL rule shapes the response whether or not the visitor passes it.
        if ((new UrlRestrictor())->matchesCurrentUrl()) {
            return 'url_rule';
        }

        global $wp_query;
        $singular = is_singular();
        $posts = $singular ? [get_queried_object()] : (array) ($wp_query->posts ?? []);
        $gating = new ContentGating();
        $shop = null;
        $comments = null;

        // Listings also swap the titles, excerpts and content of restricted posts.
        foreach ($posts as $post) {
            if (!$post instanceof \WP_Post) {
                continue;
            }

            if ($gating->isRestricted($post->ID)
                || (in_array($post->post_type, ['product', 'product_variation'], true)
                    && ($shop ??= new EcommerceRestriction(false))->getMatchingRule($post->ID) !== null)
                || ($singular && self::showsComments($post)
                    && ($comments ??= new CommentRestriction(false))->getMatchingRule($post->ID) !== null)) {
                return 'post';
            }
        }

        return $singular && $posts[0] instanceof \WP_Post && self::hasGate($posts[0]) ? 'gate' : '';
    }

    /** Comment rules change only pages that show comments or reviews. */
    private static function showsComments(\WP_Post $post): bool
    {
        return $post->comment_status === 'open' || (int) $post->comment_count > 0;
    }

    /** Whether the post renders a gate shortcode, Restricted Content block or Elementor container. */
    private static function hasGate(\WP_Post $post): bool
    {
        return self::contentHasGate((string) $post->post_content)
            || (did_action('elementor/loaded') && ElementCache::hasGate($post->ID));
    }

    /**
     * Gate shortcodes and blocks, including those inside synced patterns.
     *
     * @param string $content Post content.
     * @param bool[] $seen    Synced pattern IDs already followed.
     */
    private static function contentHasGate(string $content, array $seen = []): bool
    {
        foreach (self::GATE_SHORTCODES as $tag) {
            if (has_shortcode($content, $tag)) {
                return true;
            }
        }

        if (has_block('arraysubs/content-restricted', $content)) {
            return true;
        }

        if (!has_block('core/block', $content)) {
            return false;
        }

        foreach (self::patternIds(parse_blocks($content)) as $id) {
            $pattern = isset($seen[$id]) ? null : get_post($id);
            $seen[$id] = true;
            if ($pattern && $pattern->post_type === 'wp_block'
                && self::contentHasGate((string) $pattern->post_content, $seen)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Synced pattern IDs referenced anywhere in a block tree.
     *
     * @return int[]
     */
    private static function patternIds(array $blocks): array
    {
        $ids = [];
        foreach ($blocks as $block) {
            if (($block['blockName'] ?? '') === 'core/block' && !empty($block['attrs']['ref'])) {
                $ids[] = absint($block['attrs']['ref']);
            }
            if (!empty($block['innerBlocks'])) {
                $ids = array_merge($ids, self::patternIds($block['innerBlocks']));
            }
        }

        return $ids;
    }

    /**
     * Whether any page of the listing would show one of the hidden posts.
     *
     * Hiding a post also shifts the pages after it, so the whole listing counts.
     *
     * @param int[] $hidden_ids Posts left out for this visitor.
     */
    private static function listingIncludes(\WP_Query $query, array $hidden_ids): bool
    {
        $vars = $query->query_vars;
        unset($vars['offset']);
        $post_in = array_filter(array_map('absint', (array) ($vars['post__in'] ?? [])));
        $candidates = $post_in ? array_values(array_intersect($post_in, $hidden_ids)) : $hidden_ids;

        $probe = new \WP_Query(array_merge($vars, [
            'post__in'               => $candidates ?: [0],
            'post__not_in'           => array_values(array_diff(array_map('absint', (array) ($vars['post__not_in'] ?? [])), $hidden_ids)),
            'fields'                 => 'ids',
            'posts_per_page'         => 1,
            'paged'                  => 1,
            'nopaging'               => false,
            'no_found_rows'          => true,
            'ignore_sticky_posts'    => true,
            'update_post_meta_cache' => false,
            'update_post_term_cache' => false,
            // Shop Access must not hide the very products this probe looks for.
            'arraysubs_ecommerce_filtered' => true,
        ]));

        return (bool) $probe->posts;
    }
}
