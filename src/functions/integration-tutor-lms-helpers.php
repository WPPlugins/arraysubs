<?php

/**
 * Tutor LMS integration helper functions.
 *
 * Every helper here is safe to call when Tutor LMS is missing: detection never
 * triggers an autoload of a class that does not exist and never calls a
 * third-party function without guarding it first.
 *
 * Kept in its own file rather than in the shared integration-helpers.php so the
 * Tutor bridge can be read, reviewed and removed as one unit.
 *
 * @package ArraySubs\Functions
 */

defined('ABSPATH') || exit;

/**
 * Slug handed to Support\PurchasableAttachment for the course picker.
 *
 * It also decides the storage key: the attachment store writes one non-unique
 * `_arraysubs_tutor_item` row per attached course on the product or variation.
 */
const ARRAYSUBS_TUTOR_ATTACHMENT_SLUG = 'tutor';

/**
 * Provenance flag written on the `tutor_enrolled` post ArraySubs created or revived.
 *
 * Revocation only ever touches a row carrying this. A student a merchant, an
 * importer or Tutor's own checkout enrolled must never lose access because a
 * subscription lapsed.
 */
const ARRAYSUBS_TUTOR_ENROLLED_META = '_arraysubs_tutor_enrolled';

/**
 * Subscription IDs that currently grant an enrolment, one non-unique row each.
 *
 * A customer can hold two subscriptions covering the same course through two
 * different products, which `stillEntitled()` cannot see because it compares
 * purchasables. Recording every grantor on the enrolment row itself makes the
 * "is anything else still granting this?" question exact.
 */
const ARRAYSUBS_TUTOR_GRANTED_BY_META = '_arraysubs_granted_by';

/**
 * Tutor's enrolment post type, spelled out on purpose.
 *
 * `Tutor\Models\EnrollmentModel::POST_TYPE` is `@since 4.0.0` and simply does not
 * exist on Tutor 3.x, so the constant is never referenced.
 */
const ARRAYSUBS_TUTOR_ENROLMENT_POST_TYPE = 'tutor_enrolled';

/**
 * Detect an active Tutor LMS installation.
 *
 * `tutor_utils()` is the only Tutor symbol the integration ever calls, so its
 * presence — not the plugin's bootstrap factory — is what the gate asks about.
 * The second condition is belt and braces and never triggers an autoload.
 *
 * @return bool
 */
function arraysubs_is_tutor_lms_active(): bool
{
    if (!function_exists('tutor_utils')) {
        return false;
    }

    return defined('TUTOR_VERSION') || class_exists('TUTOR\\Tutor', false);
}

/**
 * Resolve the Tutor LMS course post type slug.
 *
 * Read through the accessor rather than hardcoded: Tutor runs the value through
 * the `tutor_course_post_type` filter. The post type is registered on `init`,
 * which is why the integration bootstraps at `init` priority 20.
 *
 * @return string
 */
function arraysubs_get_tutor_course_post_type(): string
{
    $post_type = '';

    if (function_exists('tutor')) {
        try {
            $config = tutor();

            // Tutor's Config::__get() logs and returns null for an unknown key
            // rather than throwing, so a future rename degrades to the fallback.
            $value = is_object($config) ? $config->course_post_type : null;

            if (is_string($value) && $value !== '') {
                $post_type = $value;
            }
        } catch (\Throwable $e) {
            $post_type = '';
        }
    }

    return $post_type !== '' ? $post_type : 'courses';
}

/**
 * The installed Tutor LMS version, or an empty string when it cannot be read.
 *
 * The enrolment API moved between Tutor 3.x and 4.x, so a couple of calls are
 * version-gated.
 *
 * @return string
 */
function arraysubs_get_tutor_lms_version(): string
{
    return defined('TUTOR_VERSION') ? (string) constant('TUTOR_VERSION') : '';
}

/**
 * Whether Tutor LMS is currently monetised through WooCommerce.
 *
 * Every one of Tutor's own enrolment-on-order hooks sits behind this check, so a
 * course-to-product link is inert while it is false. That makes it the gate on
 * the conflict guard: refusing courses over a link Tutor will never act on would
 * just lock merchants out of their own products.
 *
 * @return bool
 */
function arraysubs_is_tutor_lms_wc_monetized(): bool
{
    if (!function_exists('tutor_utils')) {
        return false;
    }

    try {
        $utils = tutor_utils();

        if (!is_object($utils) || !method_exists($utils, 'get_option')) {
            return false;
        }

        $value = $utils->get_option('monetize_by');
    } catch (\Throwable $e) {
        return false;
    }

    return is_string($value) && $value === 'wc';
}

/**
 * Tutor Pro subscription addons that are switched on.
 *
 * Advisory only. Tutor Pro's code is not public, so the integration never
 * branches on this — it is surfaced as a warning in Settings > Integrations and
 * nowhere else.
 *
 * @return string[] Addon slugs, e.g. ['wc-subscriptions'].
 */
function arraysubs_get_tutor_lms_pro_subscription_addons(): array
{
    if (!function_exists('tutor_utils')) {
        return [];
    }

    $enabled = [];

    try {
        $utils = tutor_utils();

        if (!is_object($utils) || !method_exists($utils, 'is_addon_enabled')) {
            return [];
        }

        foreach (['subscription', 'wc-subscriptions'] as $addon) {
            if ($utils->is_addon_enabled($addon)) {
                $enabled[] = $addon;
            }
        }
    } catch (\Throwable $e) {
        return [];
    }

    return $enabled;
}

/**
 * Notices the Settings > Integrations card should show for Tutor LMS.
 *
 * Returned as data rather than markup so the admin app decides how to render it.
 * Each entry is ['type' => 'info'|'warning', 'message' => string].
 *
 * @return array<int, array{type: string, message: string}>
 */
function arraysubs_get_tutor_lms_settings_notices(): array
{
    $notices = [];

    if (!arraysubs_is_tutor_lms_active()) {
        return $notices;
    }

    $notices[] = [
        'type'    => 'info',
        'message' => __(
            'Access is enforced by enrolment, not by a content filter. A customer whose subscription lapses is un-enrolled and sees Tutor LMS\'s own "not enrolled" state. Tutor\'s access filters are not used: on Tutor 4.0 they fail open.',
            'arraysubs'
        ),
    ];

    if (arraysubs_is_tutor_lms_wc_monetized()) {
        $notices[] = [
            'type'    => 'info',
            'message' => __(
                'Tutor LMS is monetised through WooCommerce. Any course Tutor already sells through the same product is left to Tutor and shown disabled in the product course picker.',
                'arraysubs'
            ),
        ];
    }

    if (!empty(arraysubs_get_tutor_lms_pro_subscription_addons())) {
        $notices[] = [
            'type'    => 'warning',
            'message' => __(
                'A Tutor Pro subscription addon is active. It keys off the WooCommerce Subscriptions plugin and cannot see ArraySubs subscriptions, so the two will not co-ordinate. Running both against the same courses is unsupported.',
                'arraysubs'
            ),
        ];
    }

    return $notices;
}

/**
 * Get the Tutor LMS course IDs attached to a product or variation.
 *
 * @param int $product_id Product or variation ID.
 * @return int[] Course IDs.
 */
function arraysubs_get_product_tutor_courses(int $product_id): array
{
    if ($product_id <= 0) {
        return [];
    }

    $attachment = new \ArraySubs\Features\Integrations\Support\PurchasableAttachment(
        ARRAYSUBS_TUTOR_ATTACHMENT_SLUG,
        arraysubs_get_tutor_course_post_type()
    );

    return $attachment->get($product_id);
}
