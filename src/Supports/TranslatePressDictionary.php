<?php

namespace ArraySubs\Supports;

defined('ABSPATH') || exit;

/** Read and write the provider's regular dictionary, without rendering or MT. */
final class TranslatePressDictionary
{
    private array $settings;
    private $query = null;

    public function __construct()
    {
        $settings = get_option('trp_settings', []);
        $this->settings = is_array($settings) ? $settings : [];
        if (class_exists('TRP_Translate_Press') && class_exists('TRP_Query') && function_exists('trp_full_trim') && function_exists('TranslatePress\\str_get_html')) {
            $this->query = \TRP_Translate_Press::get_trp_instance()->get_component('query');
        }
    }

    public function metadata(): array
    {
        $default = (string) ($this->settings['default-language'] ?? '');
        $configured = array_values(array_filter((array) ($this->settings['translation-languages'] ?? []), 'is_string'));
        $available = $this->query && $default !== '' && in_array($default, $configured, true)
            && is_callable([$this->query, 'get_string_rows']) && is_callable([$this->query, 'insert_strings']) && is_callable([$this->query, 'update_strings']);
        $names = [];
        if (class_exists('TRP_Translate_Press')) {
            $languages = \TRP_Translate_Press::get_trp_instance()->get_component('languages');
            if ($languages && is_callable([$languages, 'get_language_names'])) {
                $names = $languages->get_language_names($configured);
            }
        }
        $language = static fn(string $code): array => ['code' => $code, 'name' => (string) ($names[$code] ?? $code)];
        return [
            'available' => (bool) $available,
            'provider' => 'translatepress',
            'source_language' => $default !== '' ? $language($default) : null,
            'languages' => array_map($language, array_values(array_diff($configured, [$default]))),
            'shared_strings' => true,
        ];
    }

    /** Whether the current user may edit dictionary rows; mirrors the provider's own editor gate. */
    public static function canTranslate(): bool
    {
        return current_user_can(apply_filters('trp_translating_capability', 'manage_options'));
    }

    /** Configured default-language locale, or '' when TranslatePress has none. */
    public function sourceLanguage(): string
    {
        return (string) ($this->settings['default-language'] ?? '');
    }

    public function validateLanguage(string $language): ?\WP_Error
    {
        $metadata = $this->metadata();
        if (!$metadata['available']) {
            return new \WP_Error('translation_provider_unavailable', __('Activate TranslatePress and configure its source and target languages first.', 'arraysubs'), ['status' => 503]);
        }
        if (!in_array($language, array_column($metadata['languages'], 'code'), true)) {
            return new \WP_Error('invalid_translation_language', __('Choose a configured TranslatePress target language.', 'arraysubs'), ['status' => 400]);
        }
        return null;
    }

    /** Use the same DOM parser and trimming as native regular-string extraction. */
    public function extract(string $source, string $format): array
    {
        $html = $format === 'html'
            ? wp_kses_post(preg_replace('@<(script|style)[^>]*?>.*?</\\1>@si', '', $source))
            : htmlspecialchars($source, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true);
        $dom = \TranslatePress\str_get_html($html, true, true, TRP_DEFAULT_TARGET_CHARSET, false, TRP_DEFAULT_BR_TEXT, TRP_DEFAULT_SPAN_TEXT);
        if (!$dom) {
            return [];
        }
        $strings = [];
        foreach ($dom->find('trptext') as $node) {
            $blocked = false;
            for ($parent = $node->parent(); $parent; $parent = $parent->parent()) {
                if (in_array($parent->tag, ['script', 'style', 'textarea', 'title'], true) || $parent->hasAttribute('data-no-translation')) {
                    $blocked = true;
                    break;
                }
            }
            $original = trp_full_trim($node->outertext);
            if (!$blocked && $original !== '' && !is_numeric(html_entity_decode($original, ENT_QUOTES | ENT_HTML5, 'UTF-8'))
                && !preg_match('/^\d+%$/', $original) && filter_var($original, FILTER_VALIDATE_URL) === false) {
                $strings[$original] = $original;
            }
        }
        $dom->clear();
        return array_values($strings);
    }

    public function read(array $originals, string $language): array
    {
        $result = [];
        foreach (array_chunk(array_values(array_unique($originals)), 200) as $chunk) {
            $rows = $this->query->get_string_rows([], $chunk, $language);
            foreach ((array) $rows as $row) {
                if (is_object($row) && (int) $row->block_type === \TRP_Query::BLOCK_TYPE_REGULAR_STRING) {
                    // Binary source comparison avoids confusing case/diacritic-equivalent SQL rows.
                    if (in_array($row->original, $chunk, true)) {
                        $result[$row->original] = $row;
                    }
                }
            }
        }
        return $result;
    }

    /** Read an existing plain template before placeholders are interpolated. */
    public function lookupText(string $source, ?string $language = null): ?string
    {
        $language = $language ?? ($GLOBALS['TRP_LANGUAGE'] ?? null);
        if (!is_string($language) || $this->validateLanguage($language)) {
            return null;
        }
        $originals = $this->extract($source, 'text');
        if (count($originals) !== 1) {
            return null;
        }
        $original = $originals[0];
        $row = $this->read([$original], $language)[$original] ?? null;
        if (!$row || (int) $row->status === \TRP_Query::NOT_TRANSLATED || !is_string($row->translated) || $row->translated === '') {
            return null;
        }
        $encoded = htmlspecialchars($source, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true);
        return html_entity_decode(wp_strip_all_tags(str_replace($original, $row->translated, $encoded)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /** All rows are resolved and validated by the controller before this write. */
    public function save(array $entries, string $language)
    {
        $originals = array_column($entries, 'original');
        $existing = $this->read($originals, $language);
        $missing = array_values(array_filter($originals, static fn($original) => !isset($existing[$original])));
        if ($missing !== []) {
            $this->query->insert_strings($missing, $language, \TRP_Query::BLOCK_TYPE_REGULAR_STRING);
            $existing = $this->read($originals, $language);
        }
        $updates = [];
        foreach ($entries as $entry) {
            $row = $existing[$entry['original']] ?? null;
            if (!$row || empty($row->id)) {
                return new \WP_Error('translation_dictionary_unavailable', __('TranslatePress could not prepare its dictionary. Save its language settings and try again.', 'arraysubs'), ['status' => 503]);
            }
            $updates[] = [
                'id' => (int) $row->id,
                'original' => $this->sanitizeNative($entry['original'], false),
                'translated' => $entry['translation'] === '' ? '' : $this->sanitizeNative(htmlspecialchars($entry['translation'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true)),
                'status' => $entry['translation'] === '' ? \TRP_Query::NOT_TRANSLATED : \TRP_Query::HUMAN_REVIEWED,
                'block_type' => \TRP_Query::BLOCK_TYPE_REGULAR_STRING,
            ];
        }
        if (!$this->query->update_strings($updates, $language, ['id', 'translated', 'status', 'block_type'])) {
            return new \WP_Error('translation_save_failed', __('TranslatePress could not save the translations. Please try again.', 'arraysubs'), ['status' => 500]);
        }
        if (is_callable([$this->query, 'remove_possible_duplicates'])) {
            $this->query->remove_possible_duplicates($updates, $language, 'regular');
        }
        wp_cache_delete('get_all_translation_blocks_' . md5($language), 'trp');
        do_action('trp_save_editor_translations_regular_strings', [$language => $updates], $this->settings);
        return count($updates);
    }

    private function sanitizeNative(string $value, bool $html = true): string
    {
        // The native sanitizer strips percent-encoded octets, which also
        // resemble valid printf indexes/widths such as %10$s and %02d. Keep
        // these literal software tokens intact around native sanitization.
        $tokens = [];
        $prefix = 'ARRAYSUBSTOKEN' . hash('sha256', $value);
        $protected = preg_replace_callback('/%[a-fA-F0-9]{2}/', static function ($match) use (&$tokens, $prefix) {
            $key = $prefix . count($tokens) . 'END';
            $tokens[$key] = $match[0];
            return $key;
        }, $value);
        return strtr(trp_sanitize_string($protected, $html), $tokens);
    }
}
