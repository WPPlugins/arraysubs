<?php

/**
 * License Manager for WooCommerce integration helpers.
 *
 * Detection and the subscription -> licence mapping store. Everything here is
 * safe to call when License Manager for WooCommerce is missing: detection only
 * asks `function_exists()` about the two functions the integration actually
 * consumes, so it triggers no autoload and touches no third-party class.
 *
 * @package ArraySubs\Functions
 */

defined('ABSPATH') || exit;

/**
 * Post meta key holding one managed LMFWC licence ID per row.
 *
 * Stored as multiple non-unique rows rather than one serialised array, matching
 * the `_arraysubs_lp_course` precedent, so "which subscription governs this
 * licence?" stays a plain indexed meta query.
 *
 * The licence **ID** is stored, never the key: LMFWC keeps keys Defuse-encrypted
 * at rest and decryption can fail silently, while `lmfwc_get_licenses(['id' =>
 * $id])` is stable.
 */
const ARRAYSUBS_LMFWC_LICENSE_META = '_arraysubs_lmfwc_license_id';

/**
 * Subscription meta holding the expiry LMFWC had before ArraySubs overwrote it.
 *
 * A map of licence ID => previous `expires_at` string, written on revoke so the
 * change is auditable and so a restore has something to fall back on when the
 * subscription carries no future date of its own.
 */
const ARRAYSUBS_LMFWC_PREVIOUS_EXPIRY_META = '_arraysubs_lmfwc_prev_expires_at';

/**
 * Detect an active License Manager for WooCommerce installation.
 *
 * Deliberately tests the two functions the integration calls rather than a
 * class. `functions/lmfwc-license-functions.php` is required unconditionally
 * from the plugin's main file, so this is true as soon as the plugin loads, and
 * unlike a `class_exists()` marker it triggers no Composer autoload and proves
 * the exact capability being consumed.
 *
 * Note that presence is not readiness: LMFWC registers the `lmfwc_decrypt`
 * filter inside `Main::init()` on `init` priority 10, so anything that needs a
 * plaintext licence key must run later — which the house `init` priority 20
 * bootstrap already guarantees.
 *
 * @return bool
 */
function arraysubs_is_license_manager_active(): bool
{
    return function_exists('lmfwc_get_licenses') && function_exists('lmfwc_update_license');
}

/**
 * Licence IDs a subscription is recorded as governing.
 *
 * This list is the provenance record. ArraySubs only ever rewrites the expiry of
 * a licence named here, so a licence the integration never claimed is never
 * touched.
 *
 * @param int $subscription_id Subscription ID.
 * @return int[] Licence IDs.
 */
function arraysubs_get_subscription_lmfwc_license_ids(int $subscription_id): array
{
    if ($subscription_id <= 0) {
        return [];
    }

    $license_ids = get_post_meta($subscription_id, ARRAYSUBS_LMFWC_LICENSE_META, false);

    if (!is_array($license_ids)) {
        return [];
    }

    $license_ids = array_values(array_unique(array_filter(array_map('absint', $license_ids))));

    sort($license_ids);

    return $license_ids;
}

/**
 * Record that a subscription governs a licence.
 *
 * @param int $subscription_id Subscription ID.
 * @param int $license_id      LMFWC licence ID.
 * @return bool True when a new row was written.
 */
function arraysubs_add_subscription_lmfwc_license_id(int $subscription_id, int $license_id): bool
{
    if ($subscription_id <= 0 || $license_id <= 0) {
        return false;
    }

    if (in_array($license_id, arraysubs_get_subscription_lmfwc_license_ids($subscription_id), true)) {
        return false;
    }

    return (bool) add_post_meta($subscription_id, ARRAYSUBS_LMFWC_LICENSE_META, $license_id);
}

/**
 * Forget that a subscription governs a licence.
 *
 * Used after a plan switch, where the licence belongs to the plan the customer
 * just left and must not be extended by the new plan's renewals.
 *
 * @param int $subscription_id Subscription ID.
 * @param int $license_id      LMFWC licence ID.
 * @return void
 */
function arraysubs_remove_subscription_lmfwc_license_id(int $subscription_id, int $license_id): void
{
    if ($subscription_id <= 0 || $license_id <= 0) {
        return;
    }

    delete_post_meta($subscription_id, ARRAYSUBS_LMFWC_LICENSE_META, $license_id);
}
