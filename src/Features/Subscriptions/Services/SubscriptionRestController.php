<?php

/**
 * Subscription posts REST controller.
 *
 * @package ArraySubs\Features\Subscriptions\Services
 */

namespace ArraySubs\Features\Subscriptions\Services;

defined('ABSPATH') || exit;

/**
 * Store-manager-only controller for /wp/v2/arraysubs_data.
 *
 * The core posts controller authorises collection reads per item, but it
 * still runs the query (including the admin-list filters, which rewrite
 * post_status after the status param was validated) and reports found_posts
 * in X-WP-Total. Gating every route up front keeps subscription counts and
 * customer-existence checks away from anyone who cannot manage subscriptions.
 * Customers reach their own subscriptions only through the customer-portal
 * endpoints, which verify ownership via _customer_id.
 */
class SubscriptionRestController extends \WP_REST_Posts_Controller
{
    /**
     * Whether the current user may manage subscription records.
     *
     * Resolves through the post type's mapped edit_posts capability so the
     * REST gate always matches the capability map in SubscriptionCPT.
     *
     * @return bool
     */
    public static function currentUserCanManage(): bool
    {
        $post_type = get_post_type_object('arraysubs_data');

        return $post_type instanceof \WP_Post_Type && current_user_can($post_type->cap->edit_posts);
    }

    /**
     * Build the forbidden error, or true when the user may continue.
     *
     * @return true|\WP_Error
     */
    private function managerPermissionCheck()
    {
        if (self::currentUserCanManage()) {
            return true;
        }

        return new \WP_Error(
            'rest_forbidden',
            __('Sorry, you are not allowed to manage subscriptions.', 'arraysubs'),
            ['status' => rest_authorization_required_code()]
        );
    }

    /**
     * Gate the collection route before the query runs.
     *
     * @param \WP_REST_Request $request Full details about the request.
     * @return true|\WP_Error
     */
    public function get_items_permissions_check($request)
    {
        $check = $this->managerPermissionCheck();

        return true === $check ? parent::get_items_permissions_check($request) : $check;
    }

    /**
     * Gate single-item reads.
     *
     * @param \WP_REST_Request $request Full details about the request.
     * @return bool|\WP_Error
     */
    public function get_item_permissions_check($request)
    {
        $check = $this->managerPermissionCheck();

        return true === $check ? parent::get_item_permissions_check($request) : $check;
    }

    /**
     * Gate creation. The post type's create_posts cap still applies afterwards.
     *
     * @param \WP_REST_Request $request Full details about the request.
     * @return true|\WP_Error
     */
    public function create_item_permissions_check($request)
    {
        $check = $this->managerPermissionCheck();

        return true === $check ? parent::create_item_permissions_check($request) : $check;
    }

    /**
     * Gate updates.
     *
     * @param \WP_REST_Request $request Full details about the request.
     * @return true|\WP_Error
     */
    public function update_item_permissions_check($request)
    {
        $check = $this->managerPermissionCheck();

        return true === $check ? parent::update_item_permissions_check($request) : $check;
    }

    /**
     * Gate deletion.
     *
     * @param \WP_REST_Request $request Full details about the request.
     * @return true|\WP_Error
     */
    public function delete_item_permissions_check($request)
    {
        $check = $this->managerPermissionCheck();

        return true === $check ? parent::delete_item_permissions_check($request) : $check;
    }
}
