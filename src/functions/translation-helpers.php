<?php

/**
 * Saved-text translation helpers.
 *
 * Admin-saved customer text is translated by the active saved-text provider
 * (TranslatePress or Polylang, see Supports\Translation\Providers). Two
 * families, one rule: data contexts always translate; page output translates
 * only when the provider does not already translate rendered HTML itself.
 *
 * Never translate inside settings getters, save handlers, editable admin
 * payloads, identifiers, or before a comparison against a saved/default value.
 *
 * @package ArraySubs\Functions
 */

defined('ABSPATH') || exit;

/**
 * The saved-text provider for this request, or null without a supported multilingual plugin.
 */
function arraysubs_translation_provider(): ?\ArraySubs\Supports\Translation\ProviderInterface
{
    return class_exists(\ArraySubs\Supports\Translation\Providers::class)
        ? \ArraySubs\Supports\Translation\Providers::active()
        : null;
}

/**
 * Translate plain saved text for data contexts: script runtime data, REST
 * payloads, Store API fields, block checkout registration. Returns raw text;
 * callers escape output.
 *
 * @param string      $text     Source text in the site's default language.
 * @param string|null $language Provider language code or WP locale; null for the current request language.
 * @return string Translated text, or the unchanged source without a provider or translation.
 */
function arraysubs_translate_dynamic_text(string $text, ?string $language = null): string
{
    if ($text === '') {
        return $text;
    }
    $provider = arraysubs_translation_provider();
    return $provider ? $provider->translateText($text, $language) : $text;
}

/**
 * Translate saved rich content for data contexts. Source and result are both
 * sanitized with wp_kses_post(). Pass 'autop' for content the storefront
 * renders through wpautop() and let the helper apply it, so classic and block
 * output share one dictionary key.
 *
 * @param string      $html     Merchant-authored rich content.
 * @param string|null $language Provider language code or WP locale; null for the current request language.
 * @param string      $format   'html' | 'autop'
 * @return string Safe translated HTML.
 */
function arraysubs_translate_dynamic_html(string $html, ?string $language = null, string $format = 'html'): string
{
    if ($html === '') {
        return '';
    }
    $provider = arraysubs_translation_provider();
    if (!$provider) {
        return wp_kses_post($format === 'autop' ? wpautop($html) : $html);
    }
    return $provider->translateHtml($html, $format, $language);
}

/**
 * Translate saved text echoed into page HTML or email templates.
 *
 * Returns the text unchanged without a provider or when the provider
 * translates rendered output itself (TranslatePress's buffer would store a
 * pre-translated value as a new original). Otherwise raw in, raw out: callers
 * keep their own merge-tag expansion, wpautop() and escaping.
 *
 * @param string      $text     Source text in the site's default language.
 * @param string|null $language Provider language code or WP locale; null for the current request language.
 */
function arraysubs_translate_saved_text(string $text, ?string $language = null): string
{
    if ($text === '') {
        return $text;
    }
    $provider = arraysubs_translation_provider();
    if (!$provider || $provider->translatesOutput()) {
        return $text;
    }
    return $provider->translateText($text, $language);
}

/**
 * Append the request language to a REST or admin-ajax URL handed to our own JS,
 * for providers that resolve a request's language from its URL only.
 */
function arraysubs_localize_request_url(string $url): string
{
    $provider = arraysubs_translation_provider();
    return $provider ? $provider->localizeRequestUrl($url) : $url;
}
