<?php

namespace ArraySubs\Features\ElementorIntegration\Services;

defined('ABSPATH') || exit;

use ArraySubs\Features\MembersAccess\Services\RestrictionCompatibility;

/** Translate actually stored Elementor fields before control defaults are added. */
final class RestrictionSettings
{
    public static function canonicalRaw(array $raw): array
    {
        $mapped = [];
        foreach ([
            'access_version' => 'accessVersion', 'mode' => 'mode',
            'vis_show' => 'visShow', 'vis_fallback' => 'visFallback',
            'login_required' => 'loginRequired', 'show_to_admins' => 'showToAdmins',
        ] as $native => $canonical) {
            if (array_key_exists('arraysubs_' . $native, $raw)) {
                $mapped[$canonical] = $raw['arraysubs_' . $native];
            }
        }
        if (array_key_exists('arraysubs_custom_message_enabled', $raw)) {
            $mapped['useDefaultMessage'] = $raw['arraysubs_custom_message_enabled'] !== 'yes';
        } elseif (array_key_exists('arraysubs_use_default_message', $raw)) {
            $mapped['useDefaultMessage'] = $raw['arraysubs_use_default_message'] === 'yes';
        }
        return $mapped;
    }

    public static function isLegacy(array $raw): bool
    {
        return RestrictionCompatibility::isLegacy(self::canonicalRaw($raw), 'elementor');
    }

    public static function useCustomMessage(array $raw, bool $legacy): bool
    {
        $mapped = self::canonicalRaw($raw);
        return array_key_exists('useDefaultMessage', $mapped) ? !$mapped['useDefaultMessage'] : $legacy;
    }

    /** Original saved fields for editor decisions that must distinguish absence. */
    public static function savedMap(int $post_id): array
    {
        if (!$post_id || !current_user_can('edit_post', $post_id)) {
            return [];
        }
        $data = get_post_meta(self::editedDocumentId($post_id), '_elementor_data', true);
        $data = is_string($data) ? json_decode($data, true) : $data;
        $map = [];
        self::collect(is_array($data) ? $data : [], $map);
        return $map;
    }

    /**
     * The post whose data the editor loads: the current user's newer autosave
     * when one exists, otherwise the post itself. Reading the published data
     * for an autosaved draft would describe elements the editor never shows.
     */
    private static function editedDocumentId(int $post_id): int
    {
        if (!class_exists('\Elementor\Plugin') || !isset(\Elementor\Plugin::$instance->documents)) {
            return $post_id;
        }
        $document = \Elementor\Plugin::$instance->documents->get_doc_or_auto_save($post_id, get_current_user_id());
        $post = $document ? $document->get_post() : null;
        return $post instanceof \WP_Post && $post->ID > 0 ? (int) $post->ID : $post_id;
    }

    private static function collect(array $elements, array &$map): void
    {
        foreach ($elements as $element) {
            if (!is_array($element)) {
                continue;
            }
            $settings = is_array($element['settings'] ?? null) ? $element['settings'] : [];
            $map[(string) ($element['id'] ?? '')] = array_filter($settings, static function ($key) {
                return strpos((string) $key, 'arraysubs_') === 0;
            }, ARRAY_FILTER_USE_KEY);
            self::collect(is_array($element['elements'] ?? null) ? $element['elements'] : [], $map);
        }
    }
}
