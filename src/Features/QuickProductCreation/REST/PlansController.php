<?php

namespace ArraySubs\Features\QuickProductCreation\REST;

use ArraySubs\Features\QuickProductCreation\Services\PlanCatalog;
use ArraySubs\Supports\BaseRestController;

defined('ABSPATH') || exit;

/** WooCommerce product management restricted to subscription plans. */
class PlansController extends BaseRestController
{
    public function registerRoutes(): void
    {
        foreach (['/plans' => 'getPlans', '/plans/counts' => 'getCounts'] as $route => $callback) {
            register_rest_route($this->namespace, $route, [
                'methods' => 'GET',
                'callback' => [$this, $callback],
                'permission_callback' => [$this, 'checkPermission'],
            ]);
        }
        register_rest_route($this->namespace, '/plans/(?P<id>\d+)/actions', [
            'methods' => 'POST',
            'callback' => [$this, 'performAction'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);
    }

    public function checkPermission(): bool
    {
        return is_user_logged_in()
            && (current_user_can('manage_woocommerce') || current_user_can('manage_options'))
            && current_user_can('edit_products');
    }

    public function getPlans(\WP_REST_Request $request): \WP_REST_Response
    {
        $query = new \WP_Query(PlanCatalog::args($request));
        $items = [];
        foreach ($query->posts as $post) {
            $product = wc_get_product($post->ID);
            if ($product instanceof \WC_Product && current_user_can('edit_post', $post->ID)) {
                $items[] = PlanCatalog::row($product);
            }
        }
        $response = new \WP_REST_Response($items);
        $response->header('X-WP-Total', (string) $query->found_posts);
        $response->header('X-WP-TotalPages', (string) $query->max_num_pages);
        return $response;
    }

    public function getCounts(\WP_REST_Request $request): \WP_REST_Response
    {
        $args = PlanCatalog::args($request);
        $args['posts_per_page'] = 1;
        $args['paged'] = 1;
        $args['fields'] = 'ids';
        $counts = ['all' => 0];
        foreach (['publish', 'draft', 'pending', 'private', 'future', 'trash'] as $status) {
            $query = new \WP_Query(array_merge($args, ['post_status' => $status]));
            $counts[$status] = (int) $query->found_posts;
            if ('trash' !== $status) {
                $counts['all'] += $counts[$status];
            }
        }
        return new \WP_REST_Response($counts);
    }

    public function performAction(\WP_REST_Request $request)
    {
        $id = absint($request['id']);
        $action = sanitize_key((string) $request->get_param('action'));
        if (!PlanCatalog::isPlan($id) || 'product' !== get_post_type($id)) {
            return new \WP_Error('arraysubs_plan_missing', __('Subscription plan not found.', 'arraysubs'), ['status' => 404]);
        }
        $delete = in_array($action, ['trash', 'restore', 'delete'], true);
        if (!current_user_can($delete ? 'delete_post' : 'edit_post', $id)) {
            return new \WP_Error('arraysubs_plan_forbidden', __('You cannot change this subscription plan.', 'arraysubs'), ['status' => 403]);
        }
        $product = wc_get_product($id);
        if (!$product instanceof \WC_Product) {
            return new \WP_Error('arraysubs_plan_missing', __('Subscription plan not found.', 'arraysubs'), ['status' => 404]);
        }
        try {
            if ('trash' === $action && 'trash' !== $product->get_status()) {
                $result = wp_trash_post($id);
            } elseif ('restore' === $action && 'trash' === $product->get_status()) {
                $result = wp_untrash_post($id);
            } elseif ('delete' === $action && 'trash' === $product->get_status()) {
                $result = $product->delete(true);
            } elseif ('featured' === $action && 'trash' !== $product->get_status()) {
                $product->set_featured(!$product->get_featured());
                $result = $product->save();
            } elseif ('duplicate' === $action && 'trash' !== $product->get_status()) {
                if (!current_user_can('publish_products')) {
                    return new \WP_Error('arraysubs_plan_forbidden', __('You cannot duplicate this subscription plan.', 'arraysubs'), ['status' => 403]);
                }
                if (!class_exists('WC_Admin_Duplicate_Product')) {
                    require_once WC_ABSPATH . 'includes/admin/class-wc-admin-duplicate-product.php';
                }
                $duplicate = (new \WC_Admin_Duplicate_Product())->product_duplicate($product);
                $result = $duplicate->get_id();
                // A duplicate is a new creation request, never an old retry result.
                delete_post_meta($result, '_arraysubs_quick_creation_key');
                delete_post_meta($result, '_arraysubs_quick_creation_payload');
            } else {
                return new \WP_Error('arraysubs_plan_action', __('This action is not available for this plan.', 'arraysubs'), ['status' => 400]);
            }
            if (!$result) {
                throw new \RuntimeException('Product action failed.');
            }
            wc_delete_product_transients($id);
            return arraysubs_rest_response(['id' => is_numeric($result) ? (int) $result : $id]);
        } catch (\Throwable $error) {
            return new \WP_Error('arraysubs_plan_action_failed', __('The plan could not be updated. Please try again.', 'arraysubs'), ['status' => 500]);
        }
    }
}
