<?php

/**
 * Modules Hooks
 *
 * Registers the Modules admin page in the core admin menu.
 *
 * @package ArraySubs\Features\Modules\Services
 */

namespace ArraySubs\Features\Modules\Services;

defined('ABSPATH') || exit;

/**
 * Class Hooks
 */
class Hooks
{
    /**
     * Enable auto-loading.
     *
     * @var bool
     */
    public static $loadable = true;

    /**
     * Constructor.
     */
    public function __construct()
    {
        // Late, so items other features insert before Settings land above
        // Modules and Modules stays directly before Settings.
        add_filter('arraysubs_main_admin_menu_items', [$this, 'registerMenuItem'], 999);
    }

    /**
     * Insert the Modules page directly before Settings.
     *
     * @param array $items Existing menu items.
     * @return array
     */
    public function registerMenuItem(array $items): array
    {
        $items = array_values($items);

        foreach ($items as $item) {
            if (is_array($item) && 'modules' === ($item['id'] ?? '')) {
                return $items;
            }
        }

        $menu_item = [
            'id'    => 'modules',
            'title' => __('Modules', 'arraysubs'),
            'icon'  => 'Blocks',
            'path'  => '/modules',
        ];

        foreach ($items as $index => $item) {
            if (is_array($item) && 'settings' === ($item['id'] ?? '')) {
                array_splice($items, $index, 0, [$menu_item]);

                return $items;
            }
        }

        $items[] = $menu_item;

        return $items;
    }
}
