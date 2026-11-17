<?php

namespace ArraySubs\Features\MembersAccess\Services;

defined('ABSPATH') || exit;

/** Protect alternate public representations of restricted content. */
class PostRestrictionContent
{
    public static $loadable = true;

    public function __construct()
    {
        if (!arraysubs_is_members_access_enabled()) {
            return;
        }

        foreach (['product', 'product_variation'] as $type) {
            add_filter("woocommerce_{$type}_get_description", [$this, 'productContent'], 99, 2);
            add_filter("woocommerce_{$type}_get_short_description", [$this, 'productContent'], 99, 2);
        }
        add_filter('get_the_excerpt', [$this, 'excerpt'], 99, 2);
        add_action('rest_api_init', function () {
            foreach (get_post_types(['show_in_rest' => true]) as $type) {
                add_filter("rest_prepare_{$type}", [$this, 'restContent'], 99, 3);
            }
        });
    }

    public function productContent($content, $product)
    {
        // WooCommerce does not apply view filters to get_*('edit').
        if (is_admin() || !$product instanceof \WC_Product) {
            return $content;
        }

        return $this->denied($product->get_id()) ? '' : $content;
    }

    public function excerpt($excerpt, $post)
    {
        if (is_admin() || !$post instanceof \WP_Post) {
            return $excerpt;
        }

        return $this->denied($post->ID) ? '' : $excerpt;
    }

    public function restContent($response, $post, $request)
    {
        if (!$post instanceof \WP_Post || is_wp_error($response)) {
            return $response;
        }

        // Editors must still be able to load and change the protected content.
        if ($request->get_param('context') === 'edit' && current_user_can('edit_post', $post->ID)) {
            return $response;
        }

        if (!$this->denied($post->ID)) {
            return $response;
        }

        $data = $response->get_data();
        foreach (['content', 'excerpt'] as $field) {
            if (isset($data[$field]) && is_array($data[$field])) {
                $data[$field]['rendered'] = '';
                unset($data[$field]['raw']);
                $data[$field]['protected'] = true;
            }
        }
        $response->set_data($data);

        return $response;
    }

    private function denied(int $post_id): bool
    {
        $gating = new ContentGating();
        // Both the emptied and the full copy depend on who is asking.
        if (!RestrictionCache::isMarked() && $gating->isRestricted($post_id)) {
            RestrictionCache::markUncacheable('post');
        }

        return !$gating->canUserAccessPost(get_current_user_id(), $post_id);
    }
}
