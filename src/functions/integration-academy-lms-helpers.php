<?php

/**
 * Academy LMS integration helper functions.
 *
 * Kept in their own file rather than in the shared integration-helpers.php so
 * this integration can be added or removed without touching a file every other
 * bridge depends on. Everything here is safe to call when Academy LMS is
 * missing: detection never triggers an autoload of a class that does not exist,
 * and every Academy symbol is reached only after a guard.
 *
 * @package ArraySubs\Functions
 */

defined('ABSPATH') || exit;

/**
 * Detect an active Academy LMS installation.
 *
 * Both constants are defined at file-load time, before `plugins_loaded`, so the
 * cheap checks answer for every store that actually runs Academy. The class
 * check is the fallback and is deliberately non-autoloading — it only ever runs
 * on stores without Academy, where an autoload attempt would be pure waste.
 *
 * @return bool
 */
function arraysubs_is_academy_lms_active(): bool
{
    return defined('ACADEMY_VERSION')
        || defined('ACADEMY_PLUGIN_FILE')
        || class_exists('\Academy\Helper', false);
}

/**
 * Resolve the Academy LMS course post type slug.
 *
 * Academy hard-codes the slug and exposes no constant for it, so ArraySubs has
 * to hard-code it too. Wrapping it here keeps a future upstream rename to one
 * line, mirroring arraysubs_get_learnpress_course_post_type().
 *
 * Academy registers the post type on `init` priority 5, so anything that queries
 * it must run at `init` priority 6 or later.
 *
 * @return string
 */
function arraysubs_get_academy_course_post_type(): string
{
    return 'academy_courses';
}

/**
 * Whether Academy's own WooCommerce addon is switched on.
 *
 * Not a detection check — a conflict check. That addon mirrors the WooCommerce
 * order status straight onto the enrolment row's post status on every order
 * transition, so on a store where it also owns a course ArraySubs grants, the
 * two take turns overwriting each other on every renewal.
 *
 * @return bool
 */
function arraysubs_is_academy_lms_woocommerce_addon_active(): bool
{
    if (!arraysubs_is_academy_lms_active()) {
        return false;
    }

    if (!class_exists('\Academy\Helper') || !method_exists('\Academy\Helper', 'get_addon_active_status')) {
        return false;
    }

    try {
        return (bool) \Academy\Helper::get_addon_active_status('woocommerce');
    } catch (\Throwable $e) {
        return false;
    }
}

/**
 * Read the product Academy itself links to a course.
 *
 * Read-only. ArraySubs must never write `academy_course_product_id`: writing it
 * is what enlists the course in Academy's own order-status writer.
 *
 * @param int $course_id Academy course ID.
 * @return int Product ID, or 0 when Academy links none.
 */
function arraysubs_get_academy_course_product_id(int $course_id): int
{
    if ($course_id <= 0 || !arraysubs_is_academy_lms_active()) {
        return 0;
    }

    if (!class_exists('\Academy\Helper') || !method_exists('\Academy\Helper', 'get_course_product_id')) {
        return 0;
    }

    try {
        return absint(\Academy\Helper::get_course_product_id($course_id));
    } catch (\Throwable $e) {
        return 0;
    }
}
