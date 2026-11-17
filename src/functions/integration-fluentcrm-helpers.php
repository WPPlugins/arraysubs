<?php

/**
 * FluentCRM integration helper functions.
 *
 * Kept in their own file rather than in the shared integration-helpers.php:
 * src/functions/*.php is globbed wholesale by arraysubs.php, so one file per
 * integration keeps the detection logic next to the adapter that needs it.
 *
 * Every helper here is safe to call when FluentCRM is missing — detection is
 * constant-only, so nothing autoloads and nothing calls a FluentCRM function.
 *
 * @package ArraySubs\Functions
 */

defined('ABSPATH') || exit;

/**
 * Detect an active FluentCRM installation.
 *
 * Constant-only on purpose. `FLUENTCRM` is defined at plugin-file load, so this
 * answers correctly from `plugins_loaded` onward and triggers no autoload.
 * Asking `class_exists('FluentCrm\App\Services\Funnel\BaseTrigger')` instead
 * would return a false negative any time it is called before FluentCRM builds
 * its Application — that check belongs immediately before instantiating a
 * subclass, not in a general presence test.
 *
 * @return bool
 */
function arraysubs_is_fluentcrm_active(): bool
{
    return defined('FLUENTCRM') || defined('FLUENTCRM_PLUGIN_VERSION');
}

/**
 * Detect the FluentCRM Pro add-on (fluentcampaign-pro).
 *
 * Nothing ArraySubs registers needs Pro — the funnel trigger API used here is
 * entirely in the free plugin. This exists only so the Settings > Integrations
 * copy can be accurate about the overlap: Pro's subscription triggers are the
 * WooCommerce Subscriptions action names, which ArraySubs never fires, so a Pro
 * site sees no double-firing and equally gets no ArraySubs coverage for free.
 *
 * @return bool
 */
function arraysubs_is_fluentcrm_pro_active(): bool
{
    return defined('FLUENTCAMPAIGN') || defined('FLUENTCAMPAIGN_DIR_FILE');
}

/**
 * The installed FluentCRM version, when it reports one.
 *
 * Used for support and for the version floor stated in the settings help text.
 * The funnel trigger contract was verified against 2.9.84 and 3.1.10; older
 * branches are untested rather than known-broken.
 *
 * @return string Version string, or '' when FluentCRM is absent.
 */
function arraysubs_get_fluentcrm_version(): string
{
    return defined('FLUENTCRM_PLUGIN_VERSION') ? (string) constant('FLUENTCRM_PLUGIN_VERSION') : '';
}
