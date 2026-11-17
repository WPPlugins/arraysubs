<?php

/**
 * Overview date range resolution.
 *
 * Windows are resolved in the site's timezone — "this month" has to mean the
 * month the shop owner is living in — and then expressed in UTC, because every
 * subscription date the plugin writes is UTC.
 *
 * @package ArraySubs\Features\MainAdmin\Support\Overview
 */

namespace ArraySubs\Features\MainAdmin\Support\Overview;

defined('ABSPATH') || exit;

class Range
{
    /**
     * Bucket counts per range, matching the dashboard's movement chart.
     *
     * @var array<string, int>
     */
    private const BUCKETS = [
        '7d'    => 7,
        '30d'   => 10,
        '90d'   => 12,
        'month' => 10,
    ];

    /**
     * Range keys the endpoint accepts.
     *
     * @return array<int, string>
     */
    public static function keys(): array
    {
        return array_keys(self::BUCKETS);
    }

    /**
     * Human label for a range key.
     *
     * @param string $key Range key.
     * @return string
     */
    public static function label(string $key): string
    {
        switch ($key) {
            case '7d':
                return __('Last 7 days', 'arraysubs');
            case '90d':
                return __('Last 90 days', 'arraysubs');
            case 'month':
                return __('This month', 'arraysubs');
            case '30d':
            default:
                return __('Last 30 days', 'arraysubs');
        }
    }

    /**
     * Resolve a range key into UTC boundaries, buckets, and the comparison
     * window used for the period-over-period deltas.
     *
     * @param string $key Range key.
     * @return array<string, mixed>
     */
    public static function resolve(string $key): array
    {
        if (!isset(self::BUCKETS[$key])) {
            $key = '30d';
        }

        $tz  = \wp_timezone();
        $now = new \DateTimeImmutable('now', $tz);

        if ('month' === $key) {
            $start = $now->setDate((int) $now->format('Y'), (int) $now->format('n'), 1)
                ->setTime(0, 0, 0);
        } else {
            $days = (int) rtrim($key, 'd');
            // A "last 7 days" window that ends now must start at the beginning
            // of the day 6 days back, otherwise the first and last buckets are
            // both partial days and the chart shows a fake dip at each end.
            $start = $now->modify('-' . ($days - 1) . ' days')->setTime(0, 0, 0);
        }

        $length = $now->getTimestamp() - $start->getTimestamp();

        // The comparison window is the same length immediately before this one,
        // so a "+18%" badge compares like with like.
        $prev_end   = $start;
        $prev_start = $start->modify('-' . $length . ' seconds');

        return [
            'key'          => $key,
            'label'        => self::label($key),
            'bucket_count' => self::BUCKETS[$key],
            'start'        => self::toUtc($start),
            'end'          => self::toUtc($now),
            'prev_start'   => self::toUtc($prev_start),
            'prev_end'     => self::toUtc($prev_end),
            'buckets'      => self::buckets($start, $now, self::BUCKETS[$key]),
        ];
    }

    /**
     * Split a window into evenly sized buckets.
     *
     * @param \DateTimeImmutable $start  Local start.
     * @param \DateTimeImmutable $end    Local end.
     * @param int                $count  Bucket count.
     * @return array<int, array<string, string>>
     */
    private static function buckets(\DateTimeImmutable $start, \DateTimeImmutable $end, int $count): array
    {
        $start_ts = $start->getTimestamp();
        $end_ts   = $end->getTimestamp();
        $span     = max(1, $end_ts - $start_ts);
        $step     = $span / $count;

        $buckets = [];

        for ($i = 0; $i < $count; $i++) {
            $bucket_start = $start->setTimestamp((int) round($start_ts + ($i * $step)));
            // The final bucket ends exactly at `end` so no event can fall past
            // the last bucket through rounding.
            $bucket_end = ($i === $count - 1)
                ? $end
                : $start->setTimestamp((int) round($start_ts + (($i + 1) * $step)));

            $buckets[] = [
                'start' => self::toUtc($bucket_start),
                'end'   => self::toUtc($bucket_end),
                'label' => \wp_date(
                    $step >= DAY_IN_SECONDS ? 'M j' : 'M j H:i',
                    $bucket_start->getTimestamp()
                ),
            ];
        }

        return $buckets;
    }

    /**
     * Convert a local date to the UTC MySQL string the plugin stores.
     *
     * @param \DateTimeImmutable $date Local date.
     * @return string
     */
    private static function toUtc(\DateTimeImmutable $date): string
    {
        return $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /**
     * The twelve month-end boundaries used by the MRR momentum series.
     *
     * The final boundary is "now" rather than the end of the current month, so
     * the last point on the series is the same number the MRR headline shows
     * instead of a projection of where the month will close.
     *
     * @return array<int, array<string, string>>
     */
    public static function monthEnds(): array
    {
        $tz     = \wp_timezone();
        $now    = new \DateTimeImmutable('now', $tz);
        $months = [];

        for ($i = 11; $i >= 0; $i--) {
            $month = $now->modify('first day of -' . $i . ' months')->setTime(0, 0, 0);

            $boundary = (0 === $i)
                ? $now
                : $month->modify('last day of this month')->setTime(23, 59, 59);

            $months[] = [
                'end'   => self::toUtc($boundary),
                'label' => \wp_date('M', $month->getTimestamp()),
            ];
        }

        return $months;
    }
}
