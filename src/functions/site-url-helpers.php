<?php

/**
 * Site URL helpers
 *
 * get_site_url() and home_url() follow the scheme of the current request:
 * a scheduled task run without HTTPS can see an https site as http://. A site
 * URL that is stored with provider data and compared later, or hashed, must
 * not depend on which kind of request recorded it.
 *
 * @package ArraySubs
 */

defined('ABSPATH') || exit;

/**
 * This site's URL as saved in its settings, the same in every request.
 *
 * Use it for site URLs stored with provider data.
 *
 * @return string
 */
function arraysubs_get_site_identity_url(): string
{
    return (string) get_option('siteurl');
}

/**
 * This site's identity without the scheme: host, port and path, lowercase,
 * without a trailing slash.
 *
 * Use it wherever a site URL is only hashed, so a key stays the same when the
 * site moves from http:// to https://.
 *
 * @return string
 */
function arraysubs_get_site_identity_key(): string
{
    return arraysubs_normalize_site_url(arraysubs_get_site_identity_url());
}

/**
 * A site URL without its scheme, lowercase and without a trailing slash.
 *
 * @param string $url Site URL.
 * @return string
 */
function arraysubs_normalize_site_url(string $url): string
{
    return strtolower(untrailingslashit((string) preg_replace('#^[a-z][a-z0-9+.\-]*://#i', '', trim($url))));
}

/**
 * Whether a recorded site URL names this site, whatever scheme the request
 * that recorded it used.
 *
 * Either of the site's saved addresses matches: providers record the
 * WordPress address or the site address, which differ when WordPress lives in
 * a subdirectory.
 *
 * @param string $url Recorded site URL.
 * @return bool
 */
function arraysubs_is_this_site_url(string $url): bool
{
    $recorded = arraysubs_normalize_site_url($url);

    if ('' === $recorded) {
        return false;
    }

    foreach ([arraysubs_get_site_identity_url(), (string) get_option('home')] as $own) {
        $own = arraysubs_normalize_site_url($own);

        if ('' !== $own && hash_equals($own, $recorded)) {
            return true;
        }
    }

    return false;
}

/**
 * Whether two URLs of this site name the same page apart from the scheme:
 * one built without HTTPS (a scheduled task) and one built over HTTPS differ
 * only there when the saved site address is http://. The rest, query
 * included, must match exactly.
 *
 * @param string $expected URL built now.
 * @param string $stored   URL stored earlier.
 * @return bool
 */
function arraysubs_site_urls_match(string $expected, string $stored): bool
{
    $expected = (string) preg_replace('#^https?://#i', '', trim($expected));
    $stored   = (string) preg_replace('#^https?://#i', '', trim($stored));

    return '' !== $expected && hash_equals($expected, $stored);
}
