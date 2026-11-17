<?php

namespace ArraySubs\Supports\Translation;

defined('ABSPATH') || exit;

/**
 * Polylang strings translations as the saved-text dictionary.
 *
 * Polylang has no output buffer and no REST translation, so this provider owns
 * keying (whole strings, never split), storage, runtime lookup and the
 * request-language hooks in PolylangRequests.
 */
final class PolylangProvider implements ProviderInterface
{
    private PolylangStrings $strings;
    private PolylangRequests $requests;

    public function __construct()
    {
        $this->strings = new PolylangStrings();
        $this->requests = new PolylangRequests();
    }

    public function id(): string
    {
        return 'polylang';
    }

    public function label(): string
    {
        return 'Polylang';
    }

    public function metadata(): array
    {
        $default = $this->strings->defaultLanguage();
        return [
            'available' => $default !== null,
            'provider' => 'polylang',
            'source_language' => $default ? self::describe($default) : null,
            'languages' => $default ? array_map([self::class, 'describe'], $this->strings->targets()) : [],
            'shared_strings' => true,
        ];
    }

    /** Polylang maps manage_translations onto manage_options; another plugin may remap it. */
    public function canTranslate(): bool
    {
        return current_user_can('manage_translations') || current_user_can('manage_options');
    }

    public function validateLanguage(string $code): ?\WP_Error
    {
        $metadata = $this->metadata();
        if (!$metadata['available']) {
            return new \WP_Error('translation_provider_unavailable', __('Add the languages of your multilingual plugin first.', 'arraysubs'), ['status' => 503]);
        }
        if (!in_array($code, array_column($metadata['languages'], 'code'), true)) {
            // The default language is the source and is never written.
            return new \WP_Error('invalid_translation_language', __('Choose a configured target language.', 'arraysubs'), ['status' => 400]);
        }
        return null;
    }

    /** One key per text. html/autop are kses'd first because stored values are kses'd on save, so keys match at render. */
    public function extract(string $text, string $format): array
    {
        if ($format !== 'text') {
            $text = wp_kses_post($text);
        }
        if (!PolylangStrings::hasText($text)) {
            return [];
        }
        $key = PolylangStrings::normalizeKey($text);
        return $key === '' ? [] : [$key];
    }

    public function display(string $segment): string
    {
        return $segment;
    }

    public function read(array $segments, string $code): array
    {
        $language = $this->strings->language($code);
        $mo = $language ? $this->strings->mo($language) : null;
        $result = [];
        foreach ($segments as $segment) {
            $result[$segment] = $mo ? $this->strings->translation($mo, (string) $segment) : '';
        }
        return $result;
    }

    public function save(array $entries, string $code, string $format)
    {
        $error = $this->validateLanguage($code);
        if ($error) {
            return $error;
        }
        $language = $this->strings->language($code);
        if (!$language) {
            return new \WP_Error('invalid_translation_language', __('Choose a configured target language.', 'arraysubs'), ['status' => 400]);
        }
        foreach ($entries as $entry) {
            if (PolylangStrings::hasControlBytes((string) $entry['original']) || PolylangStrings::hasControlBytes((string) $entry['translation'])) {
                return new \WP_Error('invalid_translation_text', __('The text contains unsupported control characters.', 'arraysubs'), ['status' => 400]);
            }
        }
        return $this->strings->write($entries, $language, $format);
    }

    public function translatesOutput(): bool
    {
        return false;
    }

    public function isEditorPreview(): bool
    {
        return false;
    }

    /**
     * Frontend and REST: Polylang's request language. Admin, cron and CLI: only a
     * switched locale (emails), because there PLL()->curlang is the admin's
     * content filter, which must not change what customers read. Null for the
     * default language.
     */
    public function currentLanguage(): ?string
    {
        if (!$this->strings->ready()) {
            return null;
        }
        $language = null;
        if (!(PLL() instanceof \PLL_Admin_Base) && PLL()->curlang instanceof \PLL_Language) {
            $language = PLL()->curlang;
        } elseif (is_locale_switched()) {
            $language = $this->strings->language((string) determine_locale());
        }
        if (!$language) {
            return null;
        }
        $default = $this->strings->defaultLanguage();
        return $default && $default->slug === $language->slug ? null : $language->slug;
    }

    /** The language picked in Polylang's admin bar switcher, when it is a target language. */
    public function adminLanguage(): ?array
    {
        if (!is_admin() || !$this->strings->ready() || !(PLL() instanceof \PLL_Admin_Base)) {
            return null;
        }
        $selected = PLL()->filter_lang ?? null;
        if (!$selected instanceof \PLL_Language || $this->switcherHidden()) {
            return null;
        }
        $default = $this->strings->defaultLanguage();
        return $default && $default->slug === $selected->slug ? null : self::describe($selected);
    }

    public function translateText(string $text, ?string $language = null): string
    {
        if ($text === '') {
            return $text;
        }
        $target = $this->target($language);
        if (!$target) {
            return $text;
        }
        $translated = $this->strings->translation($this->strings->mo($target), PolylangStrings::normalizeKey($text));
        return $translated === '' ? $text : $translated;
    }

    /** Translate the template first; wpautop() and kses run on the result, matching extract(). */
    public function translateHtml(string $html, string $format = 'html', ?string $language = null): string
    {
        $html = wp_kses_post($html);
        if ($html === '') {
            return '';
        }
        $translated = $this->translateText($html, $language);
        return wp_kses_post($format === 'autop' ? wpautop($translated) : $translated);
    }

    /** REST requests know the language only from a `lang` param. */
    public function localizeRequestUrl(string $url): string
    {
        $language = $this->requests->frontendLanguage();
        return $language ? add_query_arg('lang', $language->slug, $url) : $url;
    }

    /** Request-language hooks only; Providers::boot() registers the strings registry whenever Polylang is loaded. */
    public function registerHooks(): void
    {
        $this->requests->register();
    }

    /**
     * Polylang hides its switcher on post, term and site editors, where a
     * translated object is edited in its own language, so those screens
     * show the saved text.
     */
    private function switcherHidden(): bool
    {
        if (method_exists(PLL(), 'should_hide_admin_bar_menu')) {
            return (bool) PLL()->should_hide_admin_bar_menu();
        }
        return in_array($GLOBALS['pagenow'] ?? '', ['post.php', 'post-new.php', 'site-editor.php', 'term.php'], true);
    }

    /** Explicit code/locale, or the current non-default language; never the default (source) language. */
    private function target(?string $language): ?\PLL_Language
    {
        if ($language === null || $language === '') {
            $code = $this->currentLanguage();
            return $code === null ? null : $this->strings->language($code);
        }
        $target = $this->strings->language($language);
        $default = $this->strings->defaultLanguage();
        if (!$target || ($default && $default->slug === $target->slug)) {
            return null;
        }
        return $target;
    }

    /** @return array{code: string, name: string, locale: string} */
    private static function describe(\PLL_Language $language): array
    {
        return ['code' => (string) $language->slug, 'name' => (string) $language->name, 'locale' => (string) $language->locale];
    }
}
