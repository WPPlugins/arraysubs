<?php

namespace ArraySubs\Supports\Translation;

defined('ABSPATH') || exit;

/**
 * A saved-text provider keys, stores and resolves translations of admin-saved
 * customer text (settings, post meta, product meta). One provider is active per
 * request (see Providers); gettext catalogs are not its concern.
 */
interface ProviderInterface
{
    /** 'translatepress' | 'polylang' */
    public function id(): string;

    /** Untranslated product name: 'TranslatePress' | 'Polylang'. */
    public function label(): string;

    /**
     * Languages the provider can store translations for.
     *
     * TranslatePress codes are WP locales (es_ES); Polylang codes are language
     * slugs (es). `languages` holds targets only, never the source.
     *
     * @return array{
     *     available: bool,
     *     provider: string,
     *     source_language: array{code: string, name: string, locale: string}|null,
     *     languages: array<int, array{code: string, name: string, locale: string}>,
     *     shared_strings: bool
     * }
     */
    public function metadata(): array;

    /** The provider's own translator capability for the current user. */
    public function canTranslate(): bool;

    public function validateLanguage(string $code): ?\WP_Error;

    /**
     * Storage keys ("segments") for the text in source order; [] when nothing is translatable.
     *
     * @param string $format text | html | autop
     * @return string[]
     */
    public function extract(string $text, string $format): array;

    /** Storage key to the text shown in the dialog (TranslatePress decodes entities; Polylang is identity). */
    public function display(string $segment): string;

    /**
     * @param string[] $segments Storage keys.
     * @return array<string, string> Storage key => saved translation ('' when none) for one target language.
     */
    public function read(array $segments, string $code): array;

    /**
     * @param array<int, array{original: string, translation: string}> $entries Validated rows; '' clears.
     * @param string                                                    $format  text | html | autop
     * @return int|\WP_Error Rows written.
     */
    public function save(array $entries, string $code, string $format);

    /** True when the provider translates rendered HTML pages and mail itself (TranslatePress output buffer). */
    public function translatesOutput(): bool;

    /** TranslatePress visual editor preview; Polylang is always false. */
    public function isEditorPreview(): bool;

    /** Code for this request; null when unknown or the source language. */
    public function currentLanguage(): ?string;

    /**
     * Target language picked in the plugin's own admin language switcher
     * (Polylang's top-bar control), so admin screens can show translatable
     * fields in that language. Null for the source language, "all languages",
     * translated post/term editors and providers without such a switcher.
     *
     * @return array{code: string, name: string, locale: string}|null
     */
    public function adminLanguage(): ?array;

    /** Raw saved text to raw translated text; callers escape. $language = code | locale | null (current). */
    public function translateText(string $text, ?string $language = null): string;

    /** Saved HTML to kses'd translated HTML; 'autop' runs wpautop() in the provider-correct order. */
    public function translateHtml(string $html, string $format = 'html', ?string $language = null): string;

    /** Append the language to a request URL our own JS will call (REST, admin-ajax). TranslatePress: unchanged. */
    public function localizeRequestUrl(string $url): string;

    /** Request-language integration hooks; Providers::boot() calls this once, for the active provider only. */
    public function registerHooks(): void;
}
