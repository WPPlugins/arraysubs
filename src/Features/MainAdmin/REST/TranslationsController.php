<?php

namespace ArraySubs\Features\MainAdmin\REST;

use ArraySubs\Supports\BaseRestController;
use ArraySubs\Supports\DynamicTranslationValidation;
use ArraySubs\Supports\Translation\ProviderInterface;
use ArraySubs\Supports\Translation\Providers;
use WP_Error;
use WP_REST_Request;

defined('ABSPATH') || exit;

/**
 * Per-field translation of saved admin text into the active provider's dictionary.
 *
 * The admin sends the exact text a control holds. The provider turns it into the
 * storage keys it resolves at render time, so a saved translation is what the
 * storefront shows. Stored settings themselves are never changed.
 */
class TranslationsController extends BaseRestController
{
    private const MAX_TEXT_BYTES = 100000;
    private const MAX_BATCH_ITEMS = 200;

    public function registerRoutes(): void
    {
        // "autop" is HTML the storefront renders through wpautop(), such as
        // restriction messages and checkout paragraphs.
        $args = [
            'text' => ['type' => 'string', 'required' => true],
            'format' => ['type' => 'string', 'enum' => ['text', 'html', 'autop'], 'default' => 'text'],
        ];
        register_rest_route($this->namespace, '/translations/lookup', [
            'methods' => 'POST', 'callback' => [$this, 'lookup'], 'permission_callback' => [$this, 'checkPermission'], 'args' => $args,
        ]);
        register_rest_route($this->namespace, '/translations', [
            'methods' => 'POST', 'callback' => [$this, 'save'], 'permission_callback' => [$this, 'checkPermission'],
            'args' => $args + ['translations' => ['type' => 'object', 'required' => true]],
        ]);

        // One language, many fields: admin screens shown in the language picked in
        // the provider's admin switcher read and save their fields in batches.
        $batch = [
            'language' => ['type' => 'string', 'required' => true],
            'items' => ['type' => 'array', 'required' => true],
        ];
        register_rest_route($this->namespace, '/translations/language', [
            'methods' => 'POST', 'callback' => [$this, 'lookupLanguage'], 'permission_callback' => [$this, 'checkPermission'], 'args' => $batch,
        ]);
        register_rest_route($this->namespace, '/translations/language/save', [
            'methods' => 'POST', 'callback' => [$this, 'saveLanguage'], 'permission_callback' => [$this, 'checkPermission'], 'args' => $batch,
        ]);
    }

    /** The same gate that lists languages for the translate icon, so an icon never meets a 403. */
    public function checkPermission(): bool
    {
        return Providers::userCanTranslate();
    }

    /** The text's storage keys with every configured language's current translation. */
    public function lookup(WP_REST_Request $request)
    {
        $provider = Providers::active();
        $segments = $this->segments($provider, $request);
        if (is_wp_error($segments)) {
            return $segments;
        }
        $languages = [];
        foreach ($provider->metadata()['languages'] as $language) {
            $saved = $provider->read($segments, $language['code']);
            $language['translations'] = array_map(static fn(string $segment): string => (string) ($saved[$segment] ?? ''), $segments);
            $languages[] = $language;
        }
        return arraysubs_rest_response(['segments' => array_map([$provider, 'display'], $segments), 'languages' => $languages]);
    }

    /**
     * Write each changed translation per key and language; an empty translation
     * clears it. The dialog sends every segment of a language it edited, so
     * segments equal to the saved translation are skipped: rewriting them would
     * mark an untouched TranslatePress machine translation as human-reviewed.
     */
    public function save(WP_REST_Request $request)
    {
        $provider = Providers::active();
        $segments = $this->segments($provider, $request);
        if (is_wp_error($segments)) {
            return $segments;
        }
        $translations = $request->get_param('translations');
        if (!is_array($translations) || $translations === []) {
            return new WP_Error('invalid_translation_batch', __('Enter a translation for at least one language.', 'arraysubs'), ['status' => 400]);
        }
        // Validate every language first: a mistake in one must not leave the others half-saved.
        $batches = [];
        foreach ($translations as $language => $values) {
            $language = (string) $language;
            $error = $provider->validateLanguage($language);
            if ($error) {
                return $error;
            }
            if (!is_array($values) || count($values) !== count($segments)) {
                return new WP_Error('translation_source_changed', __('The text changed while translating. Close the dialog and try again.', 'arraysubs'), ['status' => 409]);
            }
            $current = $provider->read($segments, $language);
            foreach (array_values($values) as $index => $translation) {
                if (!is_string($translation)) {
                    return new WP_Error('invalid_translation_item', __('Each translation must be text.', 'arraysubs'), ['status' => 400]);
                }
                $translation = trim($translation);
                if ($this->unchanged($translation, $current, $segments[$index])) {
                    continue;
                }
                $error = DynamicTranslationValidation::validate($provider->display($segments[$index]), $translation);
                if ($error) {
                    // The dialog edits several languages at once; point at the failing input.
                    $error->add_data(['status' => 400, 'language' => $language, 'segment' => $index]);
                    return $error;
                }
                $batches[$language][] = ['original' => $segments[$index], 'translation' => $translation];
            }
        }
        $format = $this->format($request);
        $saved = 0;
        foreach ($batches as $language => $entries) {
            $result = $provider->save($entries, $language, $format);
            if (is_wp_error($result)) {
                return $result;
            }
            $saved += (int) $result;
        }
        return arraysubs_rest_response(['saved' => $saved], 200, __('Translations saved.', 'arraysubs'));
    }

    /**
     * One language's saved translation for each field text. A text is
     * translatable here when the provider stores it under one key.
     */
    public function lookupLanguage(WP_REST_Request $request)
    {
        $provider = Providers::active();
        $items = $this->batchItems($provider, $request);
        if (is_wp_error($items)) {
            return $items;
        }
        $language = (string) $request->get_param('language');
        $keys = array_values(array_unique(array_filter(array_column($items, 'segment'), 'is_string')));
        $saved = $keys === [] ? [] : $provider->read($keys, $language);
        return arraysubs_rest_response([
            'language' => $language,
            'items' => array_map(static fn(array $item): array => [
                'translatable' => $item['segment'] !== null,
                'translation' => $item['segment'] !== null ? (string) ($saved[$item['segment']] ?? '') : '',
            ], $items),
        ]);
    }

    /** Save edited field translations for one language; an empty translation clears it and unchanged ones are skipped. */
    public function saveLanguage(WP_REST_Request $request)
    {
        $provider = Providers::active();
        $items = $this->batchItems($provider, $request);
        if (is_wp_error($items)) {
            return $items;
        }
        $language = (string) $request->get_param('language');
        $keys = array_values(array_unique(array_filter(array_column($items, 'segment'), 'is_string')));
        $current = $keys === [] ? [] : $provider->read($keys, $language);
        // Validate every item first: one mistake must not leave the batch half-saved.
        $groups = [];
        foreach ($items as $index => $item) {
            if ($item['segment'] === null) {
                return new WP_Error('translation_source_changed', __('The original text changed. Reload the page and try again.', 'arraysubs'), ['status' => 409, 'index' => $index]);
            }
            if (!is_string($item['translation'])) {
                return new WP_Error('invalid_translation_item', __('Each translation must be text.', 'arraysubs'), ['status' => 400, 'index' => $index]);
            }
            $translation = trim($item['translation']);
            if ($this->unchanged($translation, $current, $item['segment'])) {
                continue;
            }
            $error = DynamicTranslationValidation::validate($provider->display($item['segment']), $translation);
            if ($error) {
                // Point the screen at the field that needs fixing.
                $error->add_data(['status' => 400, 'index' => $index]);
                return $error;
            }
            $groups[$item['format']][$item['segment']] = ['original' => $item['segment'], 'translation' => $translation];
        }
        $saved = 0;
        foreach ($groups as $format => $entries) {
            $result = $provider->save(array_values($entries), $language, (string) $format);
            if (is_wp_error($result)) {
                return $result;
            }
            $saved += (int) $result;
        }
        return arraysubs_rest_response(['saved' => $saved], 200, __('Translations saved.', 'arraysubs'));
    }

    /** @return string[]|WP_Error Storage keys in source order. */
    private function segments(?ProviderInterface $provider, WP_REST_Request $request)
    {
        $error = $this->providerError($provider);
        if ($error) {
            return $error;
        }
        $text = (string) $request->get_param('text');
        if (!$this->validText($text)) {
            return new WP_Error('invalid_translation_text', __('There is no valid text to translate.', 'arraysubs'), ['status' => 400]);
        }
        return $provider->extract($text, $this->format($request));
    }

    /**
     * Normalized batch items in request order.
     *
     * @return array<int, array{segment: string|null, format: string, translation: mixed}>|WP_Error
     */
    private function batchItems(?ProviderInterface $provider, WP_REST_Request $request)
    {
        $error = $this->providerError($provider) ?? $provider->validateLanguage((string) $request->get_param('language'));
        if ($error) {
            return $error;
        }
        $raw = $request->get_param('items');
        if (!is_array($raw) || $raw === [] || count($raw) > self::MAX_BATCH_ITEMS) {
            return new WP_Error('invalid_translation_batch', __('Send between 1 and 200 texts at a time.', 'arraysubs'), ['status' => 400]);
        }
        $items = [];
        foreach (array_values($raw) as $item) {
            $item = is_array($item) ? $item : [];
            $text = isset($item['text']) && is_string($item['text']) ? $item['text'] : '';
            $format = $this->normalizeFormat($item['format'] ?? 'text');
            $segments = $this->validText($text) ? $provider->extract($text, $format) : [];
            $items[] = [
                'segment' => count($segments) === 1 ? (string) $segments[0] : null,
                'format' => $format,
                'translation' => $item['translation'] ?? null,
            ];
        }
        return $items;
    }

    /**
     * The trimmed translation equals the one already saved for the key ('' when
     * none), so writing it would change nothing but the row's review status.
     *
     * @param array<string, string> $current Provider read() result.
     */
    private function unchanged(string $translation, array $current, string $segment): bool
    {
        return $translation === trim((string) ($current[$segment] ?? ''));
    }

    private function providerError(?ProviderInterface $provider): ?WP_Error
    {
        if (!$provider || !$provider->metadata()['available']) {
            return new WP_Error('translation_provider_unavailable', __('Activate a supported multilingual plugin (TranslatePress or Polylang) and configure its languages first.', 'arraysubs'), ['status' => 503]);
        }
        return null;
    }

    private function validText(string $text): bool
    {
        return trim($text) !== '' && strlen($text) <= self::MAX_TEXT_BYTES && wp_check_invalid_utf8($text) === $text;
    }

    private function format(WP_REST_Request $request): string
    {
        return $this->normalizeFormat($request->get_param('format'));
    }

    /** @param mixed $format */
    private function normalizeFormat($format): string
    {
        return in_array($format, ['html', 'autop'], true) ? $format : 'text';
    }
}
