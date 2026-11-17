<?php

/**
 * WP Fusion integration helper functions.
 *
 * Every helper here is safe to call when WP Fusion is missing: detection never
 * triggers an autoload of a class that does not exist and never calls a
 * third-party function without guarding it first.
 *
 * @package ArraySubs\Functions
 */

defined('ABSPATH') || exit;

/**
 * Post meta key holding a product's or variation's WP Fusion tag configuration.
 *
 * Deliberately ours rather than WP Fusion's own `wpf-settings-woo`. On WP Fusion
 * Lite that key has no save handler and no nonce, so nothing would ever persist;
 * on paid WP Fusion running alongside WooCommerce Subscriptions, WP Fusion's own
 * integration reads those exact sub-keys and would apply every tag a second time.
 *
 * Stored as one serialised array, not a row per tag: nothing ever needs the
 * reverse "which products carry this tag?" lookup, so the indexed-meta shape the
 * LearnPress course attachment uses would buy nothing here.
 */
const ARRAYSUBS_WPF_TAGS_META = '_arraysubs_wpf_tags';

/**
 * Subscription meta recording which tags this subscription actually put on the
 * contact, so a later revoke can only ever take back what it granted.
 */
const ARRAYSUBS_WPF_GRANTED_META = '_arraysubs_wpf_granted_tags';

/**
 * User meta listing subscriptions whose tags could not be applied yet because
 * the customer had no CRM contact record at the time.
 */
const ARRAYSUBS_WPF_PENDING_META = '_arraysubs_wpf_pending_subscriptions';

/**
 * Detect an active, CRM-connected WP Fusion installation.
 *
 * Keyed on `is_object( wp_fusion()->user )`, which is WP Fusion's own idiom, and
 * every part of it is load-bearing:
 *
 * - `wp_fusion()` exists in both the free (WP Fusion Lite) and paid editions and
 *   is defined at file scope, so it is the cheapest first gate.
 * - `wp_fusion()->user` is only assigned inside `if ( connection_configured )`.
 *   On a WP Fusion that is installed but not yet connected to a CRM it is NULL,
 *   and every tag call would be a fatal Error on checkout or in the renewal cron.
 *
 * Note what this deliberately does **not** check: `class_exists('WPF_Integrations_Base')`.
 * That class is required only from WP Fusion's `integrations_includes()`, which is
 * hooked exclusively when the paid edition is present — so it is never true on a
 * Lite site, and detection keyed on it is silently dead for every free-tier store.
 *
 * @return bool
 */
function arraysubs_is_wp_fusion_active(): bool
{
    if (!function_exists('wp_fusion')) {
        return false;
    }

    $wp_fusion = wp_fusion();

    return is_object($wp_fusion)
        && isset($wp_fusion->user)
        && is_object($wp_fusion->user)
        && method_exists($wp_fusion->user, 'apply_tags');
}

/**
 * Whether WP Fusion is installed at all, connected or not.
 *
 * Lets the settings screen tell "not installed" apart from "installed but no CRM
 * connected" — the second state is the one that renders an empty tag picker and
 * makes the integration look broken.
 *
 * @return bool
 */
function arraysubs_is_wp_fusion_present(): bool
{
    return function_exists('wp_fusion') || defined('WP_FUSION_VERSION');
}

/**
 * The tag sets a merchant can configure per product or variation.
 *
 * Keys are stored verbatim in ARRAYSUBS_WPF_TAGS_META, so renaming one orphans
 * existing configuration.
 *
 * @return array<string, string> Set key => admin label.
 */
function arraysubs_get_wp_fusion_tag_sets(): array
{
    $sets = [
        'active'          => __('Applied while active', 'arraysubs'),
        'paused'          => __('Applied while paused without full access', 'arraysubs'),
        'cancelled'       => __('Applied when cancelled', 'arraysubs'),
        'on_hold'         => __('Applied when put on hold', 'arraysubs'),
        'expired'         => __('Applied when expired', 'arraysubs'),
        'payment_failed'  => __('Applied when a renewal payment fails', 'arraysubs'),
        'trial_converted' => __('Applied when a trial converts', 'arraysubs'),
    ];

    /**
     * Filter the configurable WP Fusion tag sets.
     *
     * @param array<string, string> $sets Set key => admin label.
     */
    return (array) apply_filters('arraysubs_wp_fusion_tag_sets', $sets);
}

/**
 * The tag sets that mark a lapse rather than an entitlement.
 *
 * Re-activating clears all of them, so that a stale "cancelled" tag cannot keep
 * firing win-back automations at a customer who already came back.
 *
 * @return string[] Set keys.
 */
function arraysubs_get_wp_fusion_lapse_tag_sets(): array
{
    return ['paused', 'cancelled', 'on_hold', 'expired', 'payment_failed'];
}

/**
 * Map a subscription status onto the tag set that describes it.
 *
 * @param string $status Subscription post status.
 * @return string Set key, or '' when the status maps to no lapse set.
 */
function arraysubs_get_wp_fusion_status_tag_set(string $status): string
{
    $map = [
        'arraysubs-cancelled' => 'cancelled',
        'arraysubs-paused'    => 'paused',
        'arraysubs-on-hold'   => 'on_hold',
        'arraysubs-expired'   => 'expired',
    ];

    /**
     * Filter the subscription status to WP Fusion tag set map.
     *
     * @param array<string, string> $map    Status => tag set key.
     * @param string                $status Status being resolved.
     */
    $map = (array) apply_filters('arraysubs_wp_fusion_status_tag_sets', $map, $status);

    return isset($map[$status]) ? (string) $map[$status] : '';
}

/**
 * An empty, fully-keyed tag configuration.
 *
 * @return array<string, mixed>
 */
function arraysubs_get_wp_fusion_empty_tag_config(): array
{
    $config = [];

    foreach (array_keys(arraysubs_get_wp_fusion_tag_sets()) as $set_key) {
        $config[$set_key] = [];
    }

    $config['remove_active_on_lapse'] = false;

    return $config;
}

/**
 * Reduce an arbitrary value to a clean list of CRM tag values.
 *
 * Tag values are CRM-dependent — some CRMs use numeric IDs, others use label
 * strings, and WP Fusion decides which from the connected CRM's capabilities.
 * They are therefore kept verbatim as strings and never re-keyed or mapped here;
 * any normalisation on our side breaks the moment the store switches CRM.
 *
 * @param mixed $tags Raw tag list.
 * @return string[]
 */
function arraysubs_sanitize_wp_fusion_tags($tags): array
{
    if (!is_array($tags)) {
        $tags = [];
    }

    $clean = [];

    foreach ($tags as $tag) {
        if (!is_scalar($tag)) {
            continue;
        }

        $tag = sanitize_text_field((string) $tag);

        if ($tag !== '') {
            $clean[] = $tag;
        }
    }

    return array_values(array_unique($clean));
}

/**
 * Get the WP Fusion tag configuration stored on a product or variation.
 *
 * @param int $product_id Product or variation ID.
 * @return array<string, mixed> Always fully keyed.
 */
function arraysubs_get_product_wp_fusion_tags(int $product_id): array
{
    $config = arraysubs_get_wp_fusion_empty_tag_config();

    if ($product_id <= 0) {
        return $config;
    }

    $stored = get_post_meta($product_id, ARRAYSUBS_WPF_TAGS_META, true);

    if (!is_array($stored)) {
        return $config;
    }

    foreach (array_keys(arraysubs_get_wp_fusion_tag_sets()) as $set_key) {
        $config[$set_key] = arraysubs_sanitize_wp_fusion_tags($stored[$set_key] ?? []);
    }

    $config['remove_active_on_lapse'] = !empty($stored['remove_active_on_lapse']);

    return $config;
}

/**
 * Replace the WP Fusion tag configuration on a product or variation.
 *
 * A configuration with nothing in it is deleted rather than stored, so an
 * untouched product carries no meta row at all.
 *
 * @param int                  $product_id Product or variation ID.
 * @param array<string, mixed> $config     Tag configuration.
 * @return void
 */
function arraysubs_set_product_wp_fusion_tags(int $product_id, array $config): void
{
    if ($product_id <= 0) {
        return;
    }

    $clean = arraysubs_get_wp_fusion_empty_tag_config();

    foreach (array_keys(arraysubs_get_wp_fusion_tag_sets()) as $set_key) {
        $clean[$set_key] = arraysubs_sanitize_wp_fusion_tags($config[$set_key] ?? []);
    }

    $clean['remove_active_on_lapse'] = !empty($config['remove_active_on_lapse']);

    if (!arraysubs_wp_fusion_config_has_tags($clean) && !$clean['remove_active_on_lapse']) {
        delete_post_meta($product_id, ARRAYSUBS_WPF_TAGS_META);

        return;
    }

    update_post_meta($product_id, ARRAYSUBS_WPF_TAGS_META, $clean);
}

/**
 * Whether a tag configuration names any tag at all.
 *
 * Drives the variation-to-parent fallback: a variation that configures nothing
 * inherits the parent product's sets.
 *
 * @param array<string, mixed> $config Tag configuration.
 * @return bool
 */
function arraysubs_wp_fusion_config_has_tags(array $config): bool
{
    foreach (array_keys(arraysubs_get_wp_fusion_tag_sets()) as $set_key) {
        if (!empty($config[$set_key])) {
            return true;
        }
    }

    return false;
}
