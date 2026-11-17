<?php

namespace ArraySubs\Supports\Translation;

defined('ABSPATH') || exit;

/**
 * Polylang strings-translations storage for saved text: whole-string keys in
 * each language's `_pll_strings_translations` term meta through PLL_MO, plus
 * the registry that keeps those keys visible in Polylang's Strings screen.
 */
final class PolylangStrings
{
    public const REGISTRY_OPTION = 'arraysubs_polylang_strings';
    private const CONTEXT = 'ArraySubs';

    /** CRLF/CR to LF, drop the bytes MO entries split on, trim ASCII whitespace. */
    public static function normalizeKey(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = str_replace(["\0", "\4"], '', $text);
        return trim($text, " \t\n\r\0\x0B");
    }

    /** Same skip rule as the translate icon: nothing, a number, a percentage or a URL is not translatable. */
    public static function hasText(string $text): bool
    {
        $plain = html_entity_decode(wp_strip_all_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $plain = trim(str_replace("\u{00A0}", ' ', $plain));
        return $plain !== ''
            && !is_numeric($plain)
            && !preg_match('/^\d+%$/', $plain)
            && filter_var($plain, FILTER_VALIDATE_URL) === false;
    }

    /** MO::make_entry() splits originals on \4 (context) and \0 (plural). */
    public static function hasControlBytes(string $text): bool
    {
        return strpbrk($text, "\0\4") !== false;
    }

    /** Polylang booted with at least one language, so PLL(), pll_*() and PLL_MO exist. */
    public function ready(): bool
    {
        return defined('POLYLANG_ACTIVE') && function_exists('PLL') && !empty($GLOBALS['polylang'])
            && class_exists('PLL_MO') && PLL()->model->has_languages();
    }

    /** @return \PLL_Language[] In Polylang order. */
    public function languages(): array
    {
        if (!$this->ready()) {
            return [];
        }
        return array_values(array_filter((array) PLL()->model->get_languages_list(), static fn($language) => $language instanceof \PLL_Language));
    }

    public function defaultLanguage(): ?\PLL_Language
    {
        if (!$this->ready()) {
            return null;
        }
        $language = PLL()->model->get_default_language();
        return $language instanceof \PLL_Language ? $language : null;
    }

    /** @return \PLL_Language[] Every language except the default one. */
    public function targets(): array
    {
        $default = $this->defaultLanguage();
        return array_values(array_filter(
            $this->languages(),
            static fn(\PLL_Language $language): bool => !$default || $language->slug !== $default->slug
        ));
    }

    /** Slug, locale or term id all resolve. */
    public function language(string $code): ?\PLL_Language
    {
        if ($code === '' || !$this->ready()) {
            return null;
        }
        $language = PLL()->model->get_language($code);
        return $language instanceof \PLL_Language ? $language : null;
    }

    /** A fresh MO; PLL_MO serves repeated imports from its static cache. */
    public function mo(\PLL_Language $language): \PLL_MO
    {
        $mo = new \PLL_MO();
        $mo->import_from_db($language);
        return $mo;
    }

    /** Saved translation of a normalized key, '' when none. Identity pairs written by Polylang's Clean action count as none. */
    public function translation(\PLL_MO $mo, string $key): string
    {
        if ($key === '') {
            return '';
        }
        $translated = $mo->translate_if_any($key);
        return $translated === $key ? '' : $translated;
    }

    /**
     * Write validated rows for one target language; '' deletes the entry.
     *
     * @param array<int, array{original: string, translation: string}> $entries
     * @return int Rows written.
     */
    public function write(array $entries, \PLL_Language $language, string $format): int
    {
        $mo = $this->mo($language);
        $changes = [];
        foreach ($entries as $entry) {
            $key = self::normalizeKey((string) $entry['original']);
            if ($key === '') {
                continue;
            }
            $translation = (string) $entry['translation'];
            // Rich text is kses'd like its stored source. Plain text is kept as
            // typed for users who may post unfiltered HTML. For others its tags
            // are stripped, because some sinks (the_title) print translations
            // unescaped; entities are left alone (no kses), so data contexts
            // such as JSON and textContent never show a literal &amp; or &lt;.
            if ($translation !== '' && $format !== 'text') {
                $translation = wp_kses_post($translation);
            } elseif ($translation !== '' && !current_user_can('unfiltered_html')) {
                $translation = self::stripTags($translation);
            }
            if ($translation === '') {
                $mo->delete_entry($key);
            } else {
                $mo->add_entry($mo->make_entry($key, $translation));
            }
            $changes[$key] = $translation !== '';
        }
        if ($changes === []) {
            return 0;
        }
        $mo->export_to_db($language);
        $this->refreshLoaded($language);
        $this->updateRegistry($changes, $format);
        /** This action is documented in polylang/src/settings/table-string.php */
        do_action('pll_save_strings_translations');
        return count($changes);
    }

    /**
     * Drop every tag but keep a '<' that cannot open one, with no entity
     * encoding. HTML opens a tag only at '<' + ASCII letter, '/', '!' or '?',
     * while strip_tags() cuts '<18' or '<10%' to the next '>' or the end.
     */
    private static function stripTags(string $text): string
    {
        $mark = "\u{E000}";
        $text = str_replace($mark, '', $text);
        $text = preg_replace('#<(?![a-zA-Z/!?])#', $mark, $text) ?? $text;
        $text = str_replace($mark, '<', wp_strip_all_tags($text));
        // A kept '<' that now meets a letter ('<<b>img') must not open a tag.
        return trim(preg_replace('#<+(?=[a-zA-Z/!?])#', '', $text) ?? '');
    }

    /**
     * pll_get_strings: list the keys translated through the dialog in Polylang's
     * Strings screen, so "Clean strings translation database" keeps them and
     * merchants can edit them there too.
     *
     * @param mixed $strings Registered strings keyed by md5(string).
     * @return array
     */
    public function registerStrings($strings): array
    {
        $strings = is_array($strings) ? $strings : [];
        foreach ($this->registry() as $hash => $entry) {
            if (isset($strings[$hash]) || empty($entry['string']) || !is_string($entry['string'])) {
                continue;
            }
            // Polylang prints the name column unescaped: always rebuild it from plain text.
            $strings[$hash] = [
                'name' => self::name($entry['string']),
                'string' => $entry['string'],
                'context' => self::CONTEXT,
                'multiline' => !empty($entry['multiline']),
            ];
        }
        return $strings;
    }

    /**
     * Row name for the Strings screen: the first 60 characters of the plain
     * text, never markup (Polylang prints this column unescaped).
     */
    public static function name(string $key): string
    {
        $plain = sanitize_text_field(wp_strip_all_tags($key));
        $plain = trim(preg_replace('/\s+/u', ' ', $plain) ?? '');
        $name = trim(mb_substr($plain, 0, 60));
        return $name !== '' ? $name : 'ArraySubs ' . substr(md5($key), 0, 8);
    }

    /** @return array<string, array{string: string, name: string, multiline: bool}> */
    private function registry(): array
    {
        $registry = get_option(self::REGISTRY_OPTION, []);
        return is_array($registry) ? $registry : [];
    }

    /**
     * Keep the registry in step with what is translated: a key is listed while
     * any target language holds a translation and dropped once none does.
     *
     * @param array<string, bool> $changes Normalized key => now translated in the saved language.
     */
    private function updateRegistry(array $changes, string $format): void
    {
        $registry = $this->registry();
        $before = $registry;
        foreach ($changes as $key => $translated) {
            $hash = md5($key);
            if ($translated) {
                $registry[$hash] = [
                    'string' => $key,
                    'name' => self::name($key),
                    'multiline' => $format !== 'text' || str_contains($key, "\n"),
                ];
            } elseif (isset($registry[$hash]) && !$this->translatedAnywhere($key)) {
                unset($registry[$hash]);
            }
        }
        if ($registry !== $before) {
            update_option(self::REGISTRY_OPTION, $registry, false);
        }
    }

    private function translatedAnywhere(string $key): bool
    {
        foreach ($this->targets() as $language) {
            if ($this->translation($this->mo($language), $key) !== '') {
                return true;
            }
        }
        return false;
    }

    /** Polylang keeps a by-value copy of the loaded entries; reload when the saved language is the loaded one. */
    private function refreshLoaded(\PLL_Language $language): void
    {
        $loaded = $GLOBALS['l10n']['pll_string'] ?? null;
        if ($loaded instanceof \PLL_MO && $loaded->get_header('Language') === $language->slug && method_exists(PLL(), 'load_strings_translations')) {
            PLL()->load_strings_translations($language->slug);
        }
    }
}
