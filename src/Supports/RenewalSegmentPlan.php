<?php

/**
 * Flexible Renewal Sync Segment Plan
 *
 * Pure configuration + math helpers for the per-product "Flexible Renewal
 * Sync to Next Billing Cycle" feature. The ACTIVE segments partition the
 * whole billing cycle; the segment a purchase day falls into decides how
 * the first charge behaves:
 *
 *  - Segment 1 "Full amount": charge the full recurring amount now, renew
 *    at the next billing-cycle boundary (first-charge mode "full").
 *  - Segment 2 "Prorate amount": prorate the first charge for the days
 *    remaining until the next boundary (first-charge mode "prorate").
 *  - Segment 3 "Charge full for next billing cycle": charge the full
 *    recurring amount now, but that payment covers the NEXT billing cycle —
 *    the first renewal is pushed one full cycle past the upcoming boundary
 *    (first-charge mode "next_cycle").
 *
 * Segments can be toggled off (at least one must stay active). Disabled
 * segments are removed from the partition and the remaining active segments
 * expand to cover the full cycle, separated by 0-2 boundary days:
 *
 *  - 3 active: boundaries [b1, b2] -> 1..b1 / b1+1..b2 / b2+1..end
 *  - 2 active: boundary  [b1]      -> 1..b1 / b1+1..end
 *  - 1 active: no boundary         -> the whole cycle uses that segment
 *
 * Boundary metas are POSITIONAL: META_SEG1_END is the end day of the FIRST
 * active segment, META_SEG2_END the end day of the SECOND active segment
 * (used only when all three segments are active).
 *
 * Segment boundaries are configured against a nominal cycle length
 * (year = 365, month = 30, week = 7, day = 1 — times the billing interval).
 * Calendar cycles that run longer than the nominal length (31-day months,
 * leap years) absorb the extra days into the last active segment.
 *
 * The feature is unavailable when the product uses "Different Renewal
 * Price", a free trial, or a lifetime period.
 *
 * @package ArraySubs\Supports
 */

namespace ArraySubs\Supports;

defined('ABSPATH') || exit;

/**
 * Static segment-plan resolver
 */
class RenewalSegmentPlan
{
    /**
     * Meta key: feature enabled for the product/variation ('yes').
     */
    public const META_ENABLED = '_arraysubs_flex_sync_enabled';

    /**
     * Meta key: last day (1-based, inclusive) of the FIRST active segment.
     */
    public const META_SEG1_END = '_arraysubs_flex_sync_seg1_end';

    /**
     * Meta key: last day (1-based, inclusive) of the SECOND active segment.
     * Only used when all three segments are active.
     */
    public const META_SEG2_END = '_arraysubs_flex_sync_seg2_end';

    /**
     * Meta keys: per-segment active toggles ('yes'/'no').
     */
    public const META_SEG1_ACTIVE = '_arraysubs_flex_sync_seg1_active';
    public const META_SEG2_ACTIVE = '_arraysubs_flex_sync_seg2_active';
    public const META_SEG3_ACTIVE = '_arraysubs_flex_sync_seg3_active';

    /**
     * All metadata owned by a segment plan.
     *
     * @var string[]
     */
    public const META_KEYS = [
        self::META_ENABLED,
        self::META_SEG1_END,
        self::META_SEG2_END,
        self::META_SEG1_ACTIVE,
        self::META_SEG2_ACTIVE,
        self::META_SEG3_ACTIVE,
    ];

    /**
     * First-charge mode used for purchases inside segment 3.
     */
    public const MODE_NEXT_CYCLE = 'next_cycle';

    /**
     * Days each billing period counts for when sizing the segment picker.
     *
     * @var array<string,int>
     */
    private const PERIOD_DAYS = [
        'day'   => 1,
        'week'  => 7,
        'month' => 30,
        'year'  => 365,
    ];

    /**
     * Minimum nominal cycle length that can hold three 1-day segments.
     */
    public const MIN_CYCLE_DAYS = 3;

    /**
     * Largest billing interval accepted by the product editor.
     */
    public const MAX_BILLING_INTERVAL = 12;

    /**
     * Check whether flexible renewal sync is enabled for a product/variation.
     *
     * @param int $product_id Product or variation ID.
     * @return bool
     */
    public static function isEnabled(int $product_id): bool
    {
        if ($product_id <= 0 || 'yes' !== get_post_meta($product_id, self::META_ENABLED, true)) {
            return false;
        }

        // Variable parents are containers. Their purchasable variations own
        // independent segment plans, so stale parent metadata must never run.
        if (function_exists('wc_get_product')) {
            $product = wc_get_product($product_id);

            if ($product instanceof \WC_Product && $product->is_type('variable')) {
                return false;
            }
        }

        return true;
    }

    /**
     * Get the nominal cycle length in days for a billing schedule.
     *
     * Years count as 365 days and months as 30; calendar overflow is
     * absorbed by the last active segment at runtime.
     *
     * @param string $period   Billing period.
     * @param int    $interval Billing interval.
     * @return int 0 for unsupported periods (lifetime).
     */
    public static function getNominalCycleDays(string $period, int $interval): int
    {
        if (!isset(self::PERIOD_DAYS[$period])) {
            return 0;
        }

        $interval = min(self::MAX_BILLING_INTERVAL, max(1, $interval));

        return self::PERIOD_DAYS[$period] * $interval;
    }

    /**
     * Get the default boundary pair (thirds) for a three-segment partition.
     *
     * @param int $cycle_days Nominal cycle length in days.
     * @return array{0:int,1:int} [first boundary, second boundary]
     */
    public static function getDefaultBoundaries(int $cycle_days): array
    {
        $cycle_days = max(self::MIN_CYCLE_DAYS, $cycle_days);

        $seg1_end = max(1, (int) round($cycle_days / 3));
        $seg2_end = max($seg1_end + 1, (int) round(($cycle_days * 2) / 3));
        $seg2_end = min($seg2_end, $cycle_days - 1);
        $seg1_end = min($seg1_end, $seg2_end - 1);

        return [max(1, $seg1_end), $seg2_end];
    }

    /**
     * Clamp a boundary pair so all three partitions keep at least one day.
     *
     * @param int $seg1_end   Requested end day of the first active segment.
     * @param int $seg2_end   Requested end day of the second active segment.
     * @param int $cycle_days Nominal cycle length in days.
     * @return array{0:int,1:int}
     */
    public static function sanitizeBoundaries(int $seg1_end, int $seg2_end, int $cycle_days): array
    {
        $cycle_days = max(self::MIN_CYCLE_DAYS, $cycle_days);

        if ($seg1_end < 1 || $seg2_end <= $seg1_end || $seg2_end >= $cycle_days) {
            $defaults = self::getDefaultBoundaries($cycle_days);

            if ($seg1_end < 1 && $seg2_end < 1) {
                return $defaults;
            }

            $seg1_end = max(1, min($seg1_end ?: $defaults[0], $cycle_days - 2));
            $seg2_end = max($seg1_end + 1, min($seg2_end ?: $defaults[1], $cycle_days - 1));
        }

        return [$seg1_end, $seg2_end];
    }

    /**
     * Clamp a single boundary for a two-segment partition.
     *
     * @param int $boundary   Requested end day of the first active segment.
     * @param int $cycle_days Nominal cycle length in days.
     * @return int
     */
    public static function sanitizeSingleBoundary(int $boundary, int $cycle_days): int
    {
        $cycle_days = max(2, $cycle_days);

        if ($boundary < 1 || $boundary >= $cycle_days) {
            return max(1, (int) round($cycle_days / 2));
        }

        return $boundary;
    }

    /**
     * Read the full, sanitized segment configuration for a product/variation.
     *
     * Returns null when the feature is disabled, the product uses
     * "Different Renewal Price", or the schedule cannot be segmented.
     *
     * @param int $product_id Product or variation ID.
     * @return array{
     *     enabled:bool,
     *     cycle_days:int,
     *     actives:int[],
     *     boundaries:int[]
     * }|null
     */
    public static function getConfig(int $product_id): ?array
    {
        if (!self::isEnabled($product_id)) {
            return null;
        }

        // Mutually exclusive with the "Different Renewal Price" feature.
        if ('yes' === get_post_meta($product_id, '_enable_renewal_price', true)) {
            return null;
        }

        // Mutually exclusive with trials.
        if ((int) get_post_meta($product_id, '_trial_length', true) > 0) {
            return null;
        }

        $period   = get_post_meta($product_id, '_subscription_period', true) ?: 'month';
        $interval = (int) get_post_meta($product_id, '_subscription_interval', true) ?: 1;

        $cycle_days = self::getNominalCycleDays((string) $period, $interval);

        if ($cycle_days < self::MIN_CYCLE_DAYS) {
            return null;
        }

        $actives = [];

        foreach ([1 => self::META_SEG1_ACTIVE, 2 => self::META_SEG2_ACTIVE, 3 => self::META_SEG3_ACTIVE] as $segment => $meta_key) {
            if ('no' !== get_post_meta($product_id, $meta_key, true)) {
                $actives[] = $segment;
            }
        }

        // At least one segment must stay active; a fully disabled plan
        // behaves as if every segment were active (the save handler
        // prevents this state, this is a defensive fallback).
        if (empty($actives)) {
            $actives = [1, 2, 3];
        }

        $seg1_end = (int) get_post_meta($product_id, self::META_SEG1_END, true);
        $seg2_end = (int) get_post_meta($product_id, self::META_SEG2_END, true);

        if (3 === count($actives)) {
            $boundaries = self::sanitizeBoundaries($seg1_end, $seg2_end, $cycle_days);
        } elseif (2 === count($actives)) {
            $boundaries = [self::sanitizeSingleBoundary($seg1_end, $cycle_days)];
        } else {
            $boundaries = [];
        }

        return [
            'enabled'    => true,
            'cycle_days' => $cycle_days,
            'actives'    => $actives,
            'boundaries' => $boundaries,
        ];
    }

    /**
     * Build the display partition (segment => from/to day ranges).
     *
     * The last active segment always runs to the nominal cycle end.
     *
     * @param array $config Segment configuration from getConfig().
     * @return array<int,array{segment:int,from:int,to:int}>
     */
    public static function getPartition(array $config): array
    {
        $partition = [];
        $from      = 1;
        $count     = count($config['actives']);

        foreach ($config['actives'] as $index => $segment) {
            $to = ($index < $count - 1)
                ? (int) $config['boundaries'][$index]
                : (int) $config['cycle_days'];

            $partition[] = [
                'segment' => (int) $segment,
                'from'    => $from,
                'to'      => $to,
            ];

            $from = $to + 1;
        }

        return $partition;
    }

    /**
     * Determine the 1-based day-of-cycle for a purchase.
     *
     * Both dates are UTC MySQL datetimes; the day index is computed in the
     * site timezone because cycle boundaries snap to site-local midnight.
     *
     * @param string $start_date       Purchase datetime (UTC MySQL).
     * @param string $cycle_start_date Cycle start boundary (UTC MySQL).
     * @return int Day of cycle (>= 1), or 0 when dates are invalid.
     */
    public static function getDayInCycle(string $start_date, string $cycle_start_date): int
    {
        if ('' === $start_date || '' === $cycle_start_date) {
            return 0;
        }

        $site_timezone = function_exists('wp_timezone') ? wp_timezone() : new \DateTimeZone('UTC');

        try {
            $utc = new \DateTimeZone('UTC');
            $start = (new \DateTimeImmutable($start_date, $utc))->setTimezone($site_timezone)->setTime(0, 0, 0);
            $cycle_start = (new \DateTimeImmutable($cycle_start_date, $utc))->setTimezone($site_timezone)->setTime(0, 0, 0);
        } catch (\Exception $e) {
            return 0;
        }

        if ($start < $cycle_start) {
            return 0;
        }

        return (int) $cycle_start->diff($start)->format('%a') + 1;
    }

    /**
     * Resolve which segment a day-of-cycle falls into.
     *
     * Active segments partition the whole cycle, so every valid day maps to
     * an active segment; days past the last boundary — including calendar
     * overflow beyond the nominal cycle length — land in the last active
     * segment.
     *
     * @param int   $day_in_cycle 1-based day of cycle.
     * @param array $config       Segment configuration from getConfig().
     * @return int Segment number 1|2|3, or 0 for an invalid day.
     */
    public static function resolveSegment(int $day_in_cycle, array $config): int
    {
        if ($day_in_cycle < 1 || empty($config['actives'])) {
            return 0;
        }

        foreach ($config['boundaries'] as $index => $boundary) {
            if ($day_in_cycle <= (int) $boundary) {
                return (int) $config['actives'][$index];
            }
        }

        return (int) end($config['actives']);
    }

    /**
     * Get the first-charge mode for a segment.
     *
     * @param int $segment Segment number.
     * @return string 'full' | 'prorate' | 'next_cycle'.
     */
    public static function getSegmentMode(int $segment): string
    {
        switch ($segment) {
            case 1:
                return 'full';
            case 2:
                return 'prorate';
            default:
                return self::MODE_NEXT_CYCLE;
        }
    }

    /**
     * Push a UTC boundary datetime one billing interval forward.
     *
     * The increment is applied in the site timezone so month-length and DST
     * differences keep the boundary at site-local midnight.
     *
     * @param string $boundary_utc UTC MySQL datetime of a cycle boundary.
     * @param int    $interval     Billing interval.
     * @param string $period       Billing period.
     * @return string UTC MySQL datetime of the following boundary, or '' on failure.
     */
    public static function pushBoundaryForward(string $boundary_utc, int $interval, string $period): string
    {
        if ('' === $boundary_utc || !function_exists('arraysubs_increment_renewal_sync_boundary')) {
            return '';
        }

        $site_timezone = function_exists('wp_timezone') ? wp_timezone() : new \DateTimeZone('UTC');

        try {
            $boundary = (new \DateTimeImmutable($boundary_utc, new \DateTimeZone('UTC')))
                ->setTimezone($site_timezone);
        } catch (\Exception $e) {
            return '';
        }

        $next = arraysubs_increment_renewal_sync_boundary($boundary, max(1, $interval), $period);

        if (!function_exists('arraysubs_renewal_sync_to_utc_mysql')) {
            return $next->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        }

        return arraysubs_renewal_sync_to_utc_mysql($next);
    }

    /**
     * Get the human labels for the three segments.
     *
     * @return array<int,string>
     */
    public static function getSegmentLabels(): array
    {
        return [
            1 => __('Full amount', 'arraysubs'),
            2 => __('Prorate amount', 'arraysubs'),
            3 => __('Charge full for next billing cycle', 'arraysubs'),
        ];
    }
}
