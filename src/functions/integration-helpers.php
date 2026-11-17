<?php

/**
 * Third-party integration helper functions.
 *
 * Every helper here is safe to call when the related third-party plugin is
 * missing: detection never triggers an autoload of a class that does not exist
 * and never calls a third-party function without guarding it first.
 *
 * @package ArraySubs\Functions
 */

defined('ABSPATH') || exit;

/**
 * Post meta key holding one attached LearnPress course ID per row.
 *
 * Stored as multiple non-unique rows (not one serialised array) so a course can
 * be resolved back to the products that grant it with a plain meta query.
 */
const ARRAYSUBS_LP_COURSE_META = '_arraysubs_lp_course';

/**
 * Check whether a specific ArraySubs integration is switched on in settings.
 *
 * @param string $integration Integration key, e.g. 'learnpress'.
 * @return bool
 */
function arraysubs_is_integration_enabled(string $integration): bool
{
    if ($integration === '' || !function_exists('arraysubs_get_setting')) {
        return false;
    }

    return (bool) arraysubs_get_setting('integrations.' . $integration . '.enabled', false);
}

/**
 * Detect FlowMattic by the active plugin's header, without depending on its SDK.
 * Network activation and renamed installation directories are supported.
 */
function arraysubs_is_flowmattic_active(): bool
{
    static $detected = null;
    if ($detected !== null) {
        return $detected;
    }
    $plugins = (array) get_option('active_plugins', []);
    if (is_multisite()) {
        $plugins = array_merge($plugins, array_keys((array) get_site_option('active_sitewide_plugins', [])));
    }
    foreach (array_unique($plugins) as $plugin) {
        if (!is_string($plugin) || validate_file($plugin) !== 0) {
            continue;
        }
        $file = WP_PLUGIN_DIR . '/' . $plugin;
        if (!is_file($file)) {
            continue;
        }
        $header = get_file_data($file, ['name' => 'Plugin Name']);
        if (preg_match('/^FlowMattic(?:\s|$)/i', trim($header['name'] ?? ''))) {
            return $detected = true;
        }
    }
    return $detected = false;
}

/**
 * Trusted server PHP entry point for FlowMattic's PHP Functions / Single Array.
 * This registers no HTTP endpoint. Workflow authors have PHP execution authority.
 */
function arraysubs_flowmattic_action(array $arguments): array
{
    return \ArraySubs\Supports\FlowMattic\Actions::run($arguments);
}

/** Discover the complete trigger/action contract without executing a workflow. */
function arraysubs_flowmattic_catalog(): array
{
    return \ArraySubs\Features\Integrations\Support\FlowMattic\Catalog::data();
}

/**
 * Detect an active LearnPress installation.
 *
 * @return bool
 */
function arraysubs_is_learnpress_active(): bool
{
    return defined('LP_PLUGIN_FILE') || defined('LP_COURSE_CPT') || class_exists('LearnPress', false);
}

/**
 * Resolve the LearnPress course post type slug.
 *
 * @return string
 */
function arraysubs_get_learnpress_course_post_type(): string
{
    return defined('LP_COURSE_CPT') ? (string) constant('LP_COURSE_CPT') : 'lp_course';
}

/**
 * Detect an active Affiliates Manager (WP Insider) installation.
 *
 * @return bool
 */
function arraysubs_is_affiliates_manager_active(): bool
{
    return class_exists('WPAM_Commission_Tracking')
        && method_exists('WPAM_Commission_Tracking', 'award_commission');
}

/**
 * Detect an active CartFlows installation.
 *
 * The one-click offer flow that ArraySubs listens to ships with CartFlows Pro,
 * so the hook simply never fires on a free-only install.
 *
 * @return bool
 */
function arraysubs_is_cartflows_active(): bool
{
    return defined('CARTFLOWS_FILE') || defined('CARTFLOWS_VER') || class_exists('Cartflows_Loader', false);
}

/**
 * Get the LearnPress course IDs attached to a product or variation.
 *
 * @param int $product_id Product or variation ID.
 * @return int[] Course IDs.
 */
function arraysubs_get_product_learnpress_courses(int $product_id): array
{
    if ($product_id <= 0) {
        return [];
    }

    $courses = get_post_meta($product_id, ARRAYSUBS_LP_COURSE_META, false);

    if (!is_array($courses)) {
        return [];
    }

    return array_values(array_unique(array_filter(array_map('absint', $courses))));
}

/**
 * Replace the LearnPress courses attached to a product or variation.
 *
 * @param int   $product_id Product or variation ID.
 * @param int[] $course_ids Course IDs to store.
 * @return void
 */
function arraysubs_set_product_learnpress_courses(int $product_id, array $course_ids): void
{
    if ($product_id <= 0) {
        return;
    }

    $course_ids = array_values(array_unique(array_filter(array_map('absint', $course_ids))));
    $existing   = arraysubs_get_product_learnpress_courses($product_id);

    sort($course_ids);
    sort($existing);

    if ($course_ids === $existing) {
        return;
    }

    delete_post_meta($product_id, ARRAYSUBS_LP_COURSE_META);

    foreach ($course_ids as $course_id) {
        add_post_meta($product_id, ARRAYSUBS_LP_COURSE_META, $course_id);
    }

    foreach (array_unique(array_merge($course_ids, $existing)) as $course_id) {
        arraysubs_flush_learnpress_course_products_cache((int) $course_id);
    }
}

/**
 * Whether any product declares that it covers a course.
 *
 * This is what decides that a course is gated, and it is deliberately blind to
 * post status and to the subscription flag. Asking the purchasable question
 * instead would make the gate fail OPEN the moment the only granting product is
 * trashed or unpublished — handing the course to every lapsed subscriber and
 * passer-by exactly when the merchant took it off sale.
 *
 * @param int $course_id LearnPress course ID.
 * @return bool
 */
function arraysubs_is_learnpress_course_gated(int $course_id): bool
{
    if ($course_id <= 0) {
        return false;
    }

    $cache_key = 'arraysubs_lp_course_gated_' . $course_id;
    $cached    = get_transient($cache_key);

    if ($cached !== false) {
        return $cached === 'yes';
    }

    $declaring = get_posts([
        'post_type'              => ['product', 'product_variation'],
        // Listed explicitly rather than 'any', which drops statuses flagged
        // exclude_from_search — trash among them, the exact case this guards.
        'post_status'            => ['publish', 'private', 'draft', 'pending', 'future', 'trash'],
        'posts_per_page'         => 1,
        'fields'                 => 'ids',
        'no_found_rows'          => true,
        'update_post_meta_cache' => false,
        'update_post_term_cache' => false,
        'meta_query'             => [
            [
                'key'     => ARRAYSUBS_LP_COURSE_META,
                'value'   => $course_id,
                'compare' => '=',
                'type'    => 'NUMERIC',
            ],
        ],
    ]);

    $is_gated = !empty($declaring);

    set_transient($cache_key, $is_gated ? 'yes' : 'no', HOUR_IN_SECONDS);

    return $is_gated;
}

/**
 * Get the purchasable subscription products that unlock a course.
 *
 * Used only to build the "available with" links in the restriction message, so
 * it is limited to what a shopper could actually buy. Deliberately capped: a
 * course sold by more than this many products is pathological, and the cap is
 * safe because neither the gate decision (arraysubs_is_learnpress_course_gated)
 * nor a customer's access (arraysubs_user_subscribed_to_course) reads this list.
 *
 * Results are cached because the lookup runs on every gated course request.
 *
 * @param int $course_id LearnPress course ID.
 * @return int[] Product or variation IDs.
 */
function arraysubs_get_products_granting_learnpress_course(int $course_id): array
{
    if ($course_id <= 0) {
        return [];
    }

    $cache_key = 'arraysubs_lp_course_products_' . $course_id;
    $cached    = get_transient($cache_key);

    if (is_array($cached)) {
        return $cached;
    }

    $product_ids = get_posts([
        'post_type'              => ['product', 'product_variation'],
        'post_status'            => ['publish', 'private'],
        'posts_per_page'         => 100,
        'fields'                 => 'ids',
        'no_found_rows'          => true,
        'update_post_term_cache' => false,
        'meta_query'             => [
            [
                'key'     => ARRAYSUBS_LP_COURSE_META,
                'value'   => $course_id,
                'compare' => '=',
                'type'    => 'NUMERIC',
            ],
        ],
    ]);

    $product_ids = is_array($product_ids) ? array_map('absint', $product_ids) : [];

    $product_ids = array_values(array_filter(
        $product_ids,
        static fn(int $id): bool => function_exists('arraysubs_is_subscription_product')
            && arraysubs_is_subscription_product($id)
    ));

    set_transient($cache_key, $product_ids, HOUR_IN_SECONDS);

    return $product_ids;
}

/**
 * Drop the cached product lookup for a course.
 *
 * @param int $course_id LearnPress course ID.
 * @return void
 */
function arraysubs_flush_learnpress_course_products_cache(int $course_id): void
{
    if ($course_id > 0) {
        delete_transient('arraysubs_lp_course_products_' . $course_id);
        delete_transient('arraysubs_lp_course_gated_' . $course_id);
    }
}

/**
 * Check whether a user holds an access-granting subscription that covers a course.
 *
 * Walks the customer's own subscriptions and reads each one's attached courses,
 * rather than testing membership of the capped course-to-products list. That
 * keeps the decision exact however many products sell the course, and costs one
 * meta read per subscription the customer holds.
 *
 * @param int $user_id   User ID.
 * @param int $course_id LearnPress course ID.
 * @return bool
 */
function arraysubs_user_subscribed_to_course(int $user_id, int $course_id): bool
{
    if ($user_id <= 0 || $course_id <= 0 || !function_exists('arraysubs_get_customer_subscriptions')) {
        return false;
    }

    /**
     * Filter the subscription statuses that grant integration content access.
     *
     * @param string[] $statuses Subscription post statuses.
     */
    $default_statuses = function_exists('arraysubs_get_member_access_subscription_statuses')
        ? arraysubs_get_member_access_subscription_statuses('integration')
        : ['arraysubs-active', 'arraysubs-trial'];
    $statuses = apply_filters(
        'arraysubs_integration_access_statuses',
        $default_statuses
    );

    foreach (arraysubs_get_customer_subscriptions($user_id, $statuses) as $subscription) {
        $subscription_id = function_exists('arraysubs_get_normalized_subscription_id')
            ? arraysubs_get_normalized_subscription_id($subscription)
            : absint($subscription);

        if ($subscription_id <= 0) {
            continue;
        }

        $product_id   = absint(get_post_meta($subscription_id, '_product_id', true));
        $variation_id = absint(get_post_meta($subscription_id, '_variation_id', true));

        // A variation carries its own course list; fall back to the parent
        // product so courses attached at product level still count.
        $course_ids = $variation_id > 0
            ? arraysubs_get_product_learnpress_courses($variation_id)
            : [];

        if (empty($course_ids)) {
            $course_ids = arraysubs_get_product_learnpress_courses($product_id);
        }

        /**
         * Filter the courses a single subscription grants.
         *
         * @param int[] $course_ids      Course IDs.
         * @param int   $subscription_id Subscription ID.
         */
        $course_ids = (array) apply_filters(
            'arraysubs_learnpress_subscription_course_ids',
            $course_ids,
            $subscription_id
        );

        if (in_array($course_id, array_map('absint', $course_ids), true)) {
            return true;
        }
    }

    return false;
}
