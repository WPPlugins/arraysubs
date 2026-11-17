<?php

/**
 * Module Rewrite Flush
 *
 * Modules add and remove My Account endpoints (Store Credit, Feature
 * Manager, and My Account Editor custom tabs). After a switch changes,
 * rewrite rules are flushed once on the next request — the first one that
 * boots with the new states — so the endpoints appear or disappear without
 * a manual permalinks save.
 *
 * @package ArraySubs\Features\Modules\Services
 */

namespace ArraySubs\Features\Modules\Services;

defined('ABSPATH') || exit;

/**
 * Class RewriteFlush
 */
class RewriteFlush
{
    /**
     * Enable auto-loading.
     *
     * @var bool
     */
    public static $loadable = true;

    /**
     * Option flagging a pending flush.
     */
    private const OPTION = 'arraysubs_modules_flush_rewrite_rules';

    /**
     * Constructor.
     */
    public function __construct()
    {
        add_action('arraysubs_modules_saved', [$this, 'scheduleFlush'], 10, 2);
        // After every endpoint is registered on init.
        add_action('init', [$this, 'maybeFlush'], 999);
    }

    /**
     * Flag a flush when any module switch changed.
     *
     * @param array<string, bool> $states   Saved states, keyed by module ID.
     * @param array<string, bool> $previous States before the save.
     * @return void
     */
    public function scheduleFlush($states, $previous): void
    {
        $states   = is_array($states) ? $states : [];
        $previous = is_array($previous) ? $previous : [];

        foreach (array_keys($states + $previous) as $module_id) {
            // A missing state means on.
            if ((bool) ($states[$module_id] ?? true) !== (bool) ($previous[$module_id] ?? true)) {
                update_option(self::OPTION, 1, false);
                return;
            }
        }
    }

    /**
     * Run a flagged flush once.
     *
     * @return void
     */
    public function maybeFlush(): void
    {
        if (!get_option(self::OPTION)) {
            return;
        }

        delete_option(self::OPTION);
        flush_rewrite_rules(false);
    }
}
