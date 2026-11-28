<?php

/**
 * Subscription Helper Functions - Additional Helpers
 *
 * Additional helper functions for subscription management.
 *
 * @package ArraySubs
 * @since 1.0.0
 */

defined('ABSPATH') || exit;

/**
 * Get the display label of a subscription status.
 *
 * Accepts the stored slug ("arraysubs-on-hold") or the short slug ("on-hold")
 * used by rules and settings. WordPress statuses such as trash or draft use
 * their own labels, and anything else is turned into words ("Some Status").
 *
 * @param string $status Status slug, with or without the "arraysubs-" prefix.
 * @return string Status label.
 */
function arraysubs_get_subscription_status_name(string $status): string
{
    $statuses = arraysubs_get_subscription_statuses();

    if (isset($statuses[$status])) {
        return $statuses[$status];
    }

    if (isset($statuses['arraysubs-' . $status])) {
        return $statuses['arraysubs-' . $status];
    }

    // WordPress statuses such as trash or draft have their own labels.
    $status_object = '' !== $status ? get_post_status_object($status) : null;
    if (
        $status_object
        && is_string($status_object->label)
        && '' !== $status_object->label
        && $status !== $status_object->label
    ) {
        return $status_object->label;
    }

    return ucwords(trim(str_replace(['_', '-'], ' ', (string) preg_replace('/^arraysubs-/', '', $status))));
}
