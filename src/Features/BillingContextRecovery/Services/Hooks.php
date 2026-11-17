<?php

/**
 * Billing Context Recovery Hooks
 *
 * Wires the recovery sweep into WordPress and Action Scheduler.
 *
 * @package ArraySubs\Features\BillingContextRecovery\Services
 */

namespace ArraySubs\Features\BillingContextRecovery\Services;

defined('ABSPATH') || exit;

use ArraySubs\Supports\ActionScheduler;

class Hooks
{
    /**
     * Enable auto-loading via AbstractLoader.
     *
     * @var bool
     */
    public static $loadable = true;

    /**
     * Register hooks.
     */
    public function __construct()
    {
        // Late on init so gateways, the meta store, and Action Scheduler are
        // all registered before the sweep can queue anything.
        add_action('init', [RecoveryMigration::class, 'maybeStart'], 20);

        add_action(
            ActionScheduler::HOOK_SWEEP_BILLING_CONTEXT_RECOVERY,
            [RecoveryMigration::class, 'sweep'],
            10,
            2
        );

        add_action(
            ActionScheduler::HOOK_RECOVER_BILLING_CONTEXT,
            [RecoveryMigration::class, 'repair'],
            10,
            2
        );

        add_action('admin_notices', [RecoveryNotice::class, 'render']);
        add_action('admin_post_arraysubs_dismiss_recovery_notice', [RecoveryNotice::class, 'handleDismissal']);
    }
}
