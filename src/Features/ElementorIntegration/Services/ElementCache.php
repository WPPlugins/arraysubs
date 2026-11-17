<?php

namespace ArraySubs\Features\ElementorIntegration\Services;

defined('ABSPATH') || exit;

/**
 * Keep visitor-dependent gates out of Elementor's shared document HTML cache.
 *
 * Render hooks do not run when Elementor serves cached HTML. This must cover
 * the whole document, including public ancestors of a restricted container,
 * and must ignore already-warmed caches as soon as a gate is present.
 */
class ElementCache
{
    public static $loadable = true;

    public function __construct()
    {
        add_filter('get_post_metadata', [$this, 'readCache'], 10, 4);
        add_filter('update_post_metadata', [$this, 'writeCache'], 10, 4);
        add_filter('add_post_metadata', [$this, 'writeCache'], 10, 4);
    }

    public function readCache($value, $post_id, $key, $single)
    {
        if ($key === '_elementor_element_cache' && self::hasGate((int) $post_id)) {
            return ''; // Elementor treats an empty cache as a cache miss.
        }

        return $value;
    }

    public function writeCache($check, $post_id, $key, $value)
    {
        if ($key === '_elementor_element_cache' && self::hasGate((int) $post_id)) {
            return true; // Do not persist one visitor's grant/denial as shared HTML.
        }

        return $check;
    }

    /** Whether the Elementor document has an enabled restricted container at any depth. */
    public static function hasGate(int $post_id): bool
    {
        $data = get_post_meta($post_id, '_elementor_data', true);
        $elements = is_string($data) ? json_decode($data, true) : $data;

        return is_array($elements) && self::containsGate($elements);
    }

    private static function containsGate(array $elements): bool
    {
        foreach ($elements as $element) {
            if (!is_array($element)) {
                continue;
            }

            if (($element['settings']['arraysubs_enable'] ?? '') === 'yes') {
                return true;
            }

            if (!empty($element['elements']) && is_array($element['elements'])
                && self::containsGate($element['elements'])) {
                return true;
            }
        }

        return false;
    }
}
