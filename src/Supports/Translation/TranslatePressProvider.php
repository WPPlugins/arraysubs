<?php

namespace ArraySubs\Supports\Translation;

use ArraySubs\Features\MembersAccess\Services\ContentGating;
use ArraySubs\Supports\TranslatePressDictionary;

defined('ABSPATH') || exit;

/**
 * TranslatePress regular-strings dictionary. Its output buffer translates pages
 * and mail itself; this provider covers the dialog and data contexts.
 */
final class TranslatePressProvider implements ProviderInterface
{
    public function id(): string
    {
        return 'translatepress';
    }

    public function label(): string
    {
        return 'TranslatePress';
    }

    public function metadata(): array
    {
        $metadata = $this->dictionary()->metadata();
        // TranslatePress codes are WP locales already.
        $locale = static fn(array $language): array => $language + ['locale' => $language['code']];
        $metadata['source_language'] = $metadata['source_language'] ? $locale($metadata['source_language']) : null;
        $metadata['languages'] = array_map($locale, $metadata['languages']);
        return $metadata;
    }

    public function canTranslate(): bool
    {
        return TranslatePressDictionary::canTranslate();
    }

    public function validateLanguage(string $code): ?\WP_Error
    {
        return $this->dictionary()->validateLanguage($code);
    }

    /** TranslatePress keys the rendered text nodes, so 'autop' is expanded and wrapped the way the storefront prints it. */
    public function extract(string $text, string $format): array
    {
        if ($format === 'autop') {
            if (class_exists(ContentGating::class)) {
                $text = ContentGating::expandMergeTags($text);
            }
            return $this->dictionary()->extract(wpautop($text), 'html');
        }
        return $this->dictionary()->extract($text, $format === 'html' ? 'html' : 'text');
    }

    public function display(string $segment): string
    {
        return html_entity_decode($segment, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    public function read(array $segments, string $code): array
    {
        $rows = $this->dictionary()->read($segments, $code);
        $result = [];
        foreach ($segments as $segment) {
            $row = $rows[$segment] ?? null;
            $result[$segment] = $row && (int) $row->status !== \TRP_Query::NOT_TRANSLATED && is_string($row->translated)
                ? $this->display($row->translated)
                : '';
        }
        return $result;
    }

    public function save(array $entries, string $code, string $format)
    {
        return $this->dictionary()->save($entries, $code);
    }

    public function translatesOutput(): bool
    {
        return true;
    }

    public function isEditorPreview(): bool
    {
        return function_exists('trp_is_translation_editor') && trp_is_translation_editor();
    }

    public function currentLanguage(): ?string
    {
        $language = $GLOBALS['TRP_LANGUAGE'] ?? null;
        if (!is_string($language) || $language === '' || $language === $this->dictionary()->sourceLanguage()) {
            return null;
        }
        return $language;
    }

    /** TranslatePress has no admin language switcher; its visual editor translates in place. */
    public function adminLanguage(): ?array
    {
        return null;
    }

    public function translateText(string $text, ?string $language = null): string
    {
        if ($text === '' || !function_exists('trp_translate') || $this->isEditorPreview()) {
            // The visual editor needs the default-language source so its picker
            // can find the string; its own preview output must not register a
            // translated value as a new source.
            return $text;
        }
        // REST renderers skip translation before serialization, so a known
        // dictionary template is resolved before placeholders are interpolated.
        $known = $this->dictionary()->lookupText($text, $language);
        if ($known !== null) {
            return $known;
        }
        // The source is plain text, not HTML: encode even existing entities,
        // let TranslatePress parse it as HTML, then decode once to keep the
        // literal text. Editor wrappers must never reach script values.
        $encoded = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true);
        return html_entity_decode(wp_strip_all_tags($this->render($encoded, $language)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    public function translateHtml(string $html, string $format = 'html', ?string $language = null): string
    {
        $html = wp_kses_post($format === 'autop' ? wpautop($html) : $html);
        if ($html === '' || !function_exists('trp_translate') || $this->isEditorPreview()) {
            return $html;
        }
        return wp_kses_post($this->render($html, $language));
    }

    /** TranslatePress prefixes home_url() itself and resolves AJAX languages from the referer. */
    public function localizeRequestUrl(string $url): string
    {
        return $url;
    }

    /** The REST field bridge lives in Supports\DynamicTranslations; nothing else is needed. */
    public function registerHooks(): void
    {
    }

    /** trp_translate() without its wrapper span; the request language is restored even when the renderer throws. */
    private function render(string $content, ?string $language): string
    {
        $had = array_key_exists('TRP_LANGUAGE', $GLOBALS);
        $previous = $GLOBALS['TRP_LANGUAGE'] ?? null;
        try {
            $translated = trp_translate($content, $language, false);
        } finally {
            if ($had) {
                $GLOBALS['TRP_LANGUAGE'] = $previous;
            } else {
                unset($GLOBALS['TRP_LANGUAGE']);
            }
        }
        return is_string($translated) ? $translated : $content;
    }

    /** Fresh each call: TranslatePress settings are read per use, as the dictionary did before. */
    private function dictionary(): TranslatePressDictionary
    {
        return new TranslatePressDictionary();
    }
}
