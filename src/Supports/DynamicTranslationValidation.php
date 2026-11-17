<?php

namespace ArraySubs\Supports;

defined('ABSPATH') || exit;

/** Preserve runtime tokens when a merchant edits one native dictionary entry. */
final class DynamicTranslationValidation
{
    public static function validate(string $source, string $translation): ?\WP_Error
    {
        if ($translation === '') {
            return null; // Deliberately clear a saved translation.
        }
        if (strlen($translation) > 50000 || strpos($translation, "\0") !== false || wp_check_invalid_utf8($translation) !== $translation) {
            return new \WP_Error('invalid_translation_text', __('The translation contains invalid text or exceeds 50,000 bytes.', 'arraysubs'), ['status' => 400]);
        }
        if (self::printfTokens($source) !== self::printfTokens($translation)) {
            return new \WP_Error('translation_placeholders_changed', __('Keep every printf placeholder, argument number, type and repetition unchanged.', 'arraysubs'), ['status' => 400]);
        }
        if (preg_match('/%\d+\$/', $source) && preg_match('/%(?!%|\d+\$)[-+0#\x27]*(?:\d+)?(?:\.\d+)?[sdif]/', str_replace('%%', '', $translation))) {
            return new \WP_Error('translation_placeholder_positions_changed', __('Keep numbered placeholders numbered so their values cannot change places.', 'arraysubs'), ['status' => 400]);
        }
        $pattern = '/\$\{[A-Za-z_][\w.:-]*\}|\{\{\{?[A-Za-z_][\w.:-]*\}\}\}?|\{[A-Za-z_][\w.:-]*\}/';
        if (self::matches($pattern, $source) !== self::matches($pattern, $translation)) {
            preg_match_all($pattern, $source, $variables);
            $required = array_values(array_unique($variables[0]));
            $message = $required === []
                ? __('Do not add template variables to this text.', 'arraysubs')
                : sprintf(/* translators: %s: required source variables, such as {percent}, {cycles}. */ __('Keep these variables unchanged: %s.', 'arraysubs'), implode(', ', $required));
            return new \WP_Error('translation_variables_changed', $message, ['status' => 400]);
        }
        if (self::shortcodes($source) !== self::shortcodes($translation)) {
            return new \WP_Error('translation_shortcodes_changed', __('Keep shortcodes and their attributes unchanged.', 'arraysubs'), ['status' => 400]);
        }
        if (substr_count($source, "\n") !== substr_count($translation, "\n")) {
            return new \WP_Error('translation_linebreaks_changed', __('Keep the original line breaks in the translation.', 'arraysubs'), ['status' => 400]);
        }
        if (self::matches('/[\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $source) !== self::matches('/[\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $translation)) {
            return new \WP_Error('translation_direction_controls_changed', __('Do not add or remove hidden text-direction controls.', 'arraysubs'), ['status' => 400]);
        }
        return null;
    }

    private static function matches(string $pattern, string $text): array
    {
        preg_match_all($pattern, $text, $matches);
        $result = $matches[0];
        sort($result);
        return $result;
    }

    private static function shortcodes(string $text): array
    {
        preg_match_all('/\[\/?([A-Za-z][\w-]*)(?:\s+[^\]]*)?\]/', $text, $matches, PREG_SET_ORDER);
        $result = [];
        foreach ($matches as $match) {
            if ((function_exists('shortcode_exists') && shortcode_exists($match[1])) || preg_match('/^(?:arraysubs|woocommerce|products?|checkout|cart|add_to_cart|my_account)(?:_|$)/i', $match[1])) {
                $result[] = $match[0];
            }
        }
        sort($result);
        return $result;
    }

    private static function printfTokens(string $text): array
    {
        $escaped = substr_count($text, '%%');
        $text = str_replace('%%', '', $text);
        preg_match_all('/%(?:(\d+)\$|\(([A-Za-z_][\w.:-]*)\))?([-+ 0#\x27]*)(\*|\d+)?(\.(?:\*|\d+))?([bcdeEfFgGosuxXdi])/', $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $result = ['escaped:' . $escaped];
        $implicit = 0;
        foreach ($matches as $match) {
            $whole = $match[0][0];
            $after = substr($text, $match[0][1] + strlen($whole), 1);
            if (strpos($match[3][0], ' ') !== false && preg_match('/[A-Za-z]/', $after)) {
                continue; // Natural prose: "50% off" is not a %o directive.
            }
            $position = $match[1][0] !== '' ? $match[1][0] : ($match[2][0] !== '' ? '(' . $match[2][0] . ')' : (string) ++$implicit);
            $format = '';
            for ($index = 3; $index <= 6; $index++) {
                $format .= $match[$index][0] ?? '';
            }
            $result[] = $position . ':' . $format;
        }
        sort($result);
        return $result;
    }
}
