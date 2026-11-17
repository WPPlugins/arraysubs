<?php

/**
 * Billing operations health for the overview dashboard.
 *
 * Answers the one question the KPI numbers cannot: is the machinery that
 * produces them actually running? A store can show a healthy MRR while its
 * renewal queue has been stalled for a week.
 *
 * @package ArraySubs\Features\MainAdmin\Support\Overview
 */

namespace ArraySubs\Features\MainAdmin\Support\Overview;

use ArraySubs\Supports\ActionScheduler;
use ArraySubs\Features\AutomaticPayments\Services\GatewayRegistry;

defined('ABSPATH') || exit;

class Operations
{
    /**
     * How late a pending action has to be before it counts as stalled.
     *
     * Action Scheduler runs on WP-Cron, so a few minutes of drift on a quiet
     * site is normal. An hour is not.
     *
     * @var int
     */
    private const STALL_GRACE = HOUR_IN_SECONDS;

    /**
     * Build the operations strip payload.
     *
     * @return array<string, mixed>
     */
    public static function snapshot(): array
    {
        return [
            'queue'    => self::queue(),
            'gateways' => self::snapshotGateways(),
        ];
    }

    /**
     * Renewal queue health.
     *
     * @return array<string, mixed>
     */
    private static function queue(): array
    {
        if (!function_exists('as_get_scheduled_actions') || !ActionScheduler::hasApiFunctions()) {
            return [
                'available' => false,
                'pending'   => 0,
                'stalled'   => 0,
                'last_run'  => null,
                'healthy'   => false,
            ];
        }

        $group = ActionScheduler::GROUP_RENEWALS;

        $pending = self::countActions([
            'group'  => $group,
            'status' => \ActionScheduler_Store::STATUS_PENDING,
        ]);

        $stalled = self::countActions([
            'group'         => $group,
            'status'        => \ActionScheduler_Store::STATUS_PENDING,
            'date'          => gmdate('Y-m-d H:i:s', time() - self::STALL_GRACE),
            'date_compare'  => '<=',
        ]);

        $failed = self::countActions([
            'group'        => $group,
            'status'       => \ActionScheduler_Store::STATUS_FAILED,
            'date'         => gmdate('Y-m-d H:i:s', time() - DAY_IN_SECONDS),
            'date_compare' => '>=',
        ]);

        return [
            'available' => true,
            'pending'   => $pending,
            'stalled'   => $stalled,
            'failed'    => $failed,
            'last_run'  => self::lastCompletedRun($group),
            'healthy'   => 0 === $stalled && 0 === $failed,
        ];
    }

    /**
     * Count scheduled actions matching a query.
     *
     * @param array<string, mixed> $args Action Scheduler query args.
     * @return int
     */
    private static function countActions(array $args): int
    {
        if (!class_exists('ActionScheduler_Store')) {
            return 0;
        }

        $count = \as_get_scheduled_actions(
            array_merge($args, ['per_page' => -1]),
            'ids'
        );

        return is_array($count) ? count($count) : 0;
    }

    /**
     * When the renewal queue last completed an action.
     *
     * @param string $group Action Scheduler group.
     * @return string|null UTC MySQL datetime.
     */
    private static function lastCompletedRun(string $group): ?string
    {
        if (!class_exists('ActionScheduler_Store')) {
            return null;
        }

        $actions = \as_get_scheduled_actions(
            [
                'group'    => $group,
                'status'   => \ActionScheduler_Store::STATUS_COMPLETE,
                'per_page' => 1,
                'orderby'  => 'date',
                'order'    => 'DESC',
            ],
            'OBJECT'
        );

        if (!is_array($actions) || empty($actions)) {
            return null;
        }

        $action = reset($actions);

        if (!is_object($action) || !method_exists($action, 'get_schedule')) {
            return null;
        }

        $schedule = $action->get_schedule();

        if (!$schedule || !method_exists($schedule, 'get_date')) {
            return null;
        }

        $date = $schedule->get_date();

        return $date instanceof \DateTime ? $date->format('Y-m-d H:i:s') : null;
    }

    /**
     * Automatic-payment gateway readiness.
     *
     * @return array<string, mixed>
     */
    public static function snapshotGateways(): array
    {
        if (!class_exists(GatewayRegistry::class)) {
            return ['total' => 0, 'ready' => 0, 'enabled' => 0];
        }

        $gateways = GatewayRegistry::getAll();
        $enabled  = 0;
        $ready    = 0;

        foreach ($gateways as $gateway) {
            if (!$gateway->isGatewayEnabled()) {
                continue;
            }

            $enabled++;

            // "Ready" means the gateway can actually take a recurring payment:
            // enabled is not enough when its credentials or webhook are unset.
            if (!$gateway->gatewayNeedsSetup() && $gateway->isGatewayAvailable()) {
                $ready++;
            }
        }

        return [
            'total'   => count($gateways),
            'enabled' => $enabled,
            'ready'   => $ready,
        ];
    }
}
