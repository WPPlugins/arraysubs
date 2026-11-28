<?php

/**
 * Overview payload builder.
 *
 * Every subscription-derived figure on the dashboard is produced by one pass
 * over the subscription table. That is deliberate: separate queries per widget
 * drift apart the moment a subscription changes between them, and the whole
 * point of the page is that the KPI row, the donut, the movement chart and the
 * action centre agree with each other.
 *
 * @package ArraySubs\Features\MainAdmin\Support\Overview
 */

namespace ArraySubs\Features\MainAdmin\Support\Overview;

use ArraySubs\Supports\SubscriptionAttention;

defined('ABSPATH') || exit;

class Builder
{
    /**
     * Cache lifetime for a built payload.
     *
     * @var int
     */
    private const CACHE_TTL = 15 * MINUTE_IN_SECONDS;

    /**
     * Transient key prefix.
     *
     * @var string
     */
    private const CACHE_PREFIX = 'arraysubs_overview_v3_';

    /**
     * Renewal windows, in days.
     *
     * @var array<int, int>
     */
    private const RENEWAL_WINDOWS = [7, 30, 90];

    /**
     * Semantic tone per subscription status, resolved to a WordPress admin
     * colour by the stylesheet rather than hard-coded to a hex here.
     *
     * @var array<string, string>
     */
    private const STATUS_TONES = [
        'arraysubs-active'    => 'success',
        'arraysubs-trial'     => 'info',
        'arraysubs-pending'   => 'notice',
        'arraysubs-paused'    => 'accent',
        'arraysubs-on-hold'   => 'warning',
        'arraysubs-cancelled' => 'danger',
        'arraysubs-expired'   => 'muted',
    ];

    /**
     * Resolved range descriptor.
     *
     * @var array<string, mixed>
     */
    private array $range;

    /**
     * Month boundaries for the MRR momentum series.
     *
     * @var array<int, array<string, string>>
     */
    private array $months;

    /**
     * Accumulated state for the single pass.
     *
     * @var array<string, mixed>
     */
    private array $acc;

    /**
     * Current UTC timestamp, captured once so every comparison in the pass
     * uses the same "now".
     *
     * @var int
     */
    private int $now;

    /**
     * Build (or serve from cache) the dashboard payload.
     *
     * @param string $range_key Range key.
     * @param bool   $refresh   Bypass and rewrite the cache.
     * @return array<string, mixed>
     */
    public static function get(string $range_key, bool $refresh = false): array
    {
        $cache_key = self::CACHE_PREFIX . $range_key;
        $scope     = self::cacheScope();

        if (!$refresh) {
            $cached = get_transient($cache_key);

            if (is_array($cached) && ($cached['scope'] ?? null) === $scope && is_array($cached['payload'] ?? null)) {
                return $cached['payload'];
            }
        }

        $payload = (new self($range_key))->build();

        set_transient($cache_key, ['scope' => $scope, 'payload' => $payload], self::CACHE_TTL);

        return $payload;
    }

    /**
     * What a cached payload depends on besides the subscriptions.
     *
     * The payload holds amounts formatted in the store's price format, and its
     * MRR and renewal figures count stepped renewal prices only while licensed
     * Pro is active. A change to either rebuilds it, so Home never shows the
     * other edition's MRR after Pro is turned on or off.
     *
     * @return string
     */
    private static function cacheScope(): string
    {
        return arraysubs_get_price_settings_scope() . (Money::steppedPricesApply() ? ':stepped' : ':flat');
    }

    /**
     * Drop every cached range.
     *
     * @return void
     */
    public static function flush(): void
    {
        foreach (Range::keys() as $key) {
            delete_transient(self::CACHE_PREFIX . $key);
        }
    }

    /**
     * Constructor.
     *
     * @param string $range_key Range key.
     */
    private function __construct(string $range_key)
    {
        $this->range  = Range::resolve($range_key);
        $this->months = Range::monthEnds();
        $this->now    = time();
        $this->acc    = $this->emptyAccumulator();
    }

    /**
     * Initial accumulator state.
     *
     * @return array<string, mixed>
     */
    private function emptyAccumulator(): array
    {
        $status_counts = [];

        foreach (Repository::statuses() as $status) {
            $status_counts[$status] = 0;
        }

        $buckets = [];

        foreach ($this->range['buckets'] as $bucket) {
            $buckets[] = [
                'label'     => $bucket['label'],
                'start'     => $bucket['start'],
                'end'       => $bucket['end'],
                'new'       => 0,
                'cancelled' => 0,
            ];
        }

        $renewals = [];

        foreach (self::RENEWAL_WINDOWS as $days) {
            $renewals[$days] = ['count' => 0, 'expected' => 0.0];
        }

        return [
            'status_counts'    => $status_counts,
            'total'            => 0,
            'mrr'              => 0.0,
            'trial_pipeline'   => 0.0,
            'bundle_children'  => 0,
            'new'              => 0,
            'cancelled'        => 0,
            'new_prev'         => 0,
            'cancelled_prev'   => 0,
            'buckets'          => $buckets,
            'renewals'         => $renewals,
            'mrr_history'      => array_fill(0, count($this->months), 0.0),
        ];
    }

    /**
     * Run the pass and assemble the payload.
     *
     * @return array<string, mixed>
     */
    private function build(): array
    {
        Repository::eachSubscription(function (array $row): void {
            $this->ingest($row);
        });

        $revenue = $this->revenue();

        return [
            'generated_at' => gmdate('c'),
            'range'        => [
                'key'   => $this->range['key'],
                'label' => $this->range['label'],
                'start' => $this->range['start'],
                'end'   => $this->range['end'],
            ],
            'currency'     => Money::currency(),
            'totals'       => $this->totals(),
            'movement'     => $this->movement(),
            'revenue'      => $revenue,
            'status_mix'   => $this->statusMix(),
            'renewals'     => $this->renewals(),
            'attention'    => $this->attention(),
            'mrr_history'  => $this->mrrHistory(),
            'tables'       => $this->tables(),
            'operations'   => Operations::snapshot(),
        ];
    }

    /**
     * Fold one subscription into every accumulator it belongs to.
     *
     * @param array<string, mixed> $row Subscription row from the repository.
     * @return void
     */
    private function ingest(array $row): void
    {
        $status = (string) $row['status'];
        $meta   = (array) $row['meta'];

        $this->acc['total']++;

        if (isset($this->acc['status_counts'][$status])) {
            $this->acc['status_counts'][$status]++;
        }

        $is_bundle_child = (int) ($meta['_arraysubs_bundle_parent_subscription'] ?? 0) > 0;
        $monthly         = Money::monthlyValue($meta);

        if ($is_bundle_child) {
            $this->acc['bundle_children']++;
        }

        // Recurring revenue is what active subscriptions bill. Trials are
        // tracked separately because they have not paid yet, and bundle
        // children are excluded because their parent already carries the value.
        if (!$is_bundle_child) {
            if ('arraysubs-active' === $status) {
                $this->acc['mrr'] += $monthly;
            } elseif ('arraysubs-trial' === $status) {
                $this->acc['trial_pipeline'] += $monthly;
            }
        }

        $start_ts     = $this->timestamp($meta['_start_date'] ?? '');
        $cancelled_ts = $this->timestamp($meta['_cancelled_date'] ?? '');

        $this->ingestMovement($start_ts, $cancelled_ts);
        // A subscription with no recorded start date still exists and still
        // bills, so the post's own creation time stands in — otherwise the
        // final point of the momentum series undershoots the MRR headline.
        $this->ingestHistory(
            $status,
            $start_ts ?? $this->timestamp((string) ($row['created'] ?? '')),
            $meta,
            $monthly,
            $is_bundle_child
        );
        $this->ingestRenewals($status, $meta);
    }

    /**
     * Count start and cancellation events into the range and its buckets.
     *
     * @param int|null $start_ts     Start timestamp.
     * @param int|null $cancelled_ts Cancellation timestamp.
     * @return void
     */
    private function ingestMovement(?int $start_ts, ?int $cancelled_ts): void
    {
        $range_start = $this->timestamp($this->range['start']);
        $range_end   = $this->timestamp($this->range['end']);
        $prev_start  = $this->timestamp($this->range['prev_start']);
        $prev_end    = $this->timestamp($this->range['prev_end']);

        if (null !== $start_ts) {
            if ($start_ts >= $range_start && $start_ts <= $range_end) {
                $this->acc['new']++;
                $this->addToBucket('new', $start_ts);
            } elseif ($start_ts >= $prev_start && $start_ts < $prev_end) {
                $this->acc['new_prev']++;
            }
        }

        if (null !== $cancelled_ts) {
            if ($cancelled_ts >= $range_start && $cancelled_ts <= $range_end) {
                $this->acc['cancelled']++;
                $this->addToBucket('cancelled', $cancelled_ts);
            } elseif ($cancelled_ts >= $prev_start && $cancelled_ts < $prev_end) {
                $this->acc['cancelled_prev']++;
            }
        }
    }

    /**
     * Place an event in its movement bucket.
     *
     * @param string $series   Either `new` or `cancelled`.
     * @param int    $event_ts Event timestamp.
     * @return void
     */
    private function addToBucket(string $series, int $event_ts): void
    {
        foreach ($this->acc['buckets'] as $index => $bucket) {
            $start = $this->timestamp($bucket['start']);
            $end   = $this->timestamp($bucket['end']);

            // Half-open on the right except for the last bucket, so an event
            // exactly on a boundary lands in one bucket rather than two.
            $is_last = ($index === count($this->acc['buckets']) - 1);
            $matches = $event_ts >= $start && ($is_last ? $event_ts <= $end : $event_ts < $end);

            if ($matches) {
                $this->acc['buckets'][$index][$series]++;

                return;
            }
        }
    }

    /**
     * Reconstruct what this subscription contributed to each of the last twelve
     * months.
     *
     * Only currently-active and terminated subscriptions are considered. A
     * paused, on-hold, pending or trial subscription has no recorded date for
     * when it entered that state, so including it would invent history — and
     * excluding it keeps the final point of the series exactly equal to the MRR
     * headline, which is computed from active subscriptions alone.
     *
     * @param string               $status          Current status.
     * @param int|null             $start_ts        Start timestamp.
     * @param array<string, mixed> $meta            Subscription meta.
     * @param float                $monthly         Current monthly value.
     * @param bool                 $is_bundle_child Whether a parent owns it.
     * @return void
     */
    private function ingestHistory(
        string $status,
        ?int $start_ts,
        array $meta,
        float $monthly,
        bool $is_bundle_child
    ): void {
        if ($is_bundle_child || $monthly <= 0 || null === $start_ts) {
            return;
        }

        $terminal = in_array($status, ['arraysubs-cancelled', 'arraysubs-expired'], true);

        if (!$terminal && 'arraysubs-active' !== $status) {
            return;
        }

        $ended_ts = null;

        if ($terminal) {
            $ended_ts = $this->timestamp($meta['_cancelled_date'] ?? '')
                ?? $this->timestamp($meta['_end_date'] ?? '');

            // A terminated subscription with no recorded end date cannot be
            // placed on the timeline; treating it as having ended at its start
            // keeps the series from over-reporting.
            if (null === $ended_ts) {
                $ended_ts = $start_ts;
            }
        }

        foreach ($this->months as $index => $month) {
            $boundary = $this->timestamp($month['end']);

            if (null === $boundary || $start_ts > $boundary) {
                continue;
            }

            if (null !== $ended_ts && $ended_ts <= $boundary) {
                continue;
            }

            $this->acc['mrr_history'][$index] += $monthly;
        }
    }

    /**
     * Count the subscription into any renewal window its next payment falls in.
     *
     * @param string               $status Current status.
     * @param array<string, mixed> $meta   Subscription meta.
     * @return void
     */
    private function ingestRenewals(string $status, array $meta): void
    {
        if (!in_array($status, Repository::liveStatuses(), true)) {
            return;
        }

        $next_ts = $this->timestamp($meta['_next_payment_date'] ?? '');

        if (null === $next_ts || $next_ts < $this->now) {
            return;
        }

        $amount = Money::renewalAmount($meta);

        foreach (self::RENEWAL_WINDOWS as $days) {
            if ($next_ts <= $this->now + ($days * DAY_IN_SECONDS)) {
                $this->acc['renewals'][$days]['count']++;
                $this->acc['renewals'][$days]['expected'] += $amount;
            }
        }
    }

    /**
     * Headline totals.
     *
     * @return array<string, mixed>
     */
    private function totals(): array
    {
        $active = $this->acc['status_counts']['arraysubs-active'] ?? 0;
        $trial  = $this->acc['status_counts']['arraysubs-trial'] ?? 0;
        $mrr    = Money::round($this->acc['mrr']);

        return [
            'all'                       => $this->acc['total'],
            'active'                    => $active,
            'trial'                     => $trial,
            'live'                      => $active + $trial,
            'mrr'                       => $mrr,
            'mrr_formatted'             => Money::format($mrr, true),
            'arr'                       => Money::round($mrr * 12),
            'arr_formatted'             => Money::format($mrr * 12, true),
            'trial_pipeline'            => Money::round($this->acc['trial_pipeline']),
            'trial_pipeline_formatted'  => Money::format($this->acc['trial_pipeline'], true),
            'bundle_children_excluded'  => $this->acc['bundle_children'],
        ];
    }

    /**
     * New / cancelled movement, with buckets and a period-over-period delta.
     *
     * @return array<string, mixed>
     */
    private function movement(): array
    {
        $new       = $this->acc['new'];
        $cancelled = $this->acc['cancelled'];

        $buckets = array_map(
            static function (array $bucket): array {
                return [
                    'label'     => $bucket['label'],
                    'new'       => $bucket['new'],
                    'cancelled' => $bucket['cancelled'],
                    'net'       => $bucket['new'] - $bucket['cancelled'],
                ];
            },
            $this->acc['buckets']
        );

        return [
            'new'            => $new,
            'cancelled'      => $cancelled,
            'net'            => $new - $cancelled,
            'new_prev'       => $this->acc['new_prev'],
            'cancelled_prev' => $this->acc['cancelled_prev'],
            'net_prev'       => $this->acc['new_prev'] - $this->acc['cancelled_prev'],
            'new_delta'      => $this->delta($new, $this->acc['new_prev']),
            'buckets'        => $buckets,
        ];
    }

    /**
     * Collected revenue for the range and the comparison window.
     *
     * @return array<string, mixed>
     */
    private function revenue(): array
    {
        $current = Repository::collectedRevenue($this->range['start'], $this->range['end'], $this->range['buckets']);
        $prev    = Repository::collectedRevenue($this->range['prev_start'], $this->range['prev_end']);

        return [
            'collected'           => Money::round($current['total']),
            'collected_formatted' => Money::format($current['total'], true),
            'orders'              => $current['orders'],
            'refunded'            => Money::round($current['refunded']),
            'refunded_formatted'  => Money::format($current['refunded'], true),
            'previous'            => Money::round($prev['total']),
            'delta'               => $this->delta($current['total'], $prev['total']),
            'buckets'             => array_map(static function (array $bucket): array {
                return [
                    'label'     => $bucket['label'],
                    'value'     => Money::round($bucket['value']),
                    'formatted' => Money::format($bucket['value']),
                ];
            }, $current['buckets']),
        ];
    }

    /**
     * Status breakdown for the donut, ordered by the plugin's own status order.
     *
     * @return array<int, array<string, mixed>>
     */
    private function statusMix(): array
    {
        $labels = \arraysubs_get_subscription_statuses();
        $total  = max(1, $this->acc['total']);
        $mix    = [];

        foreach ($labels as $slug => $label) {
            $count = $this->acc['status_counts'][$slug] ?? 0;

            $mix[] = [
                'slug'  => $slug,
                'label' => $label,
                'count' => $count,
                'share' => round(($count / $total) * 100, 1),
                'tone'  => self::STATUS_TONES[$slug] ?? 'muted',
            ];
        }

        return $mix;
    }

    /**
     * Renewal outlook windows.
     *
     * @return array<int, array<string, mixed>>
     */
    private function renewals(): array
    {
        $windows = [];

        foreach (self::RENEWAL_WINDOWS as $days) {
            $expected = Money::round($this->acc['renewals'][$days]['expected']);

            $windows[] = [
                'days'               => $days,
                'count'              => $this->acc['renewals'][$days]['count'],
                'expected'           => $expected,
                'expected_formatted' => Money::format($expected, true),
            ];
        }

        return $windows;
    }

    /**
     * Attention signals, ranked most urgent first.
     *
     * Counts come from SubscriptionAttention, the same rules the `attention`
     * filter on the subscriptions list uses, so the number shown here is
     * exactly the number of rows the "Review" link opens.
     *
     * @return array<string, mixed>
     */
    private function attention(): array
    {
        $summary     = SubscriptionAttention::summary();
        $definitions = SubscriptionAttention::definitions();
        $signals     = [];

        foreach (SubscriptionAttention::keys() as $key) {
            $definition = $definitions[$key] ?? [];

            $signals[] = [
                'key'         => $key,
                'label'       => $definition['label'] ?? $key,
                'description' => $definition['description'] ?? '',
                'tone'        => $definition['tone'] ?? 'info',
                'count'       => $summary['counts'][$key] ?? 0,
                'href'        => '/subscriptions?attention=' . $key,
            ];
        }

        // Busiest signal first. usort is stable in PHP 8, so equal counts keep
        // the declared urgency order instead of reshuffling between refreshes.
        usort(
            $signals,
            static function (array $left, array $right): int {
                return $right['count'] <=> $left['count'];
            }
        );

        return [
            'unique'  => $summary['unique'],
            'signals' => $signals,
        ];
    }

    /**
     * Twelve-month MRR momentum.
     *
     * @return array<string, mixed>
     */
    private function mrrHistory(): array
    {
        $points = [];

        foreach ($this->months as $index => $month) {
            $value = Money::round($this->acc['mrr_history'][$index]);

            $points[] = [
                'label'     => $month['label'],
                'value'     => $value,
                'formatted' => Money::format($value, true),
            ];
        }

        $first = $points[0]['value'] ?? 0.0;
        $last  = $points[count($points) - 1]['value'] ?? 0.0;

        return [
            'points' => $points,
            'change' => $this->delta($last, $first),
        ];
    }

    /**
     * The two compact tables.
     *
     * @return array<string, mixed>
     */
    private function tables(): array
    {
        $labels = \arraysubs_get_subscription_statuses();

        $map = function (array $rows, string $date_field) use ($labels): array {
            $out = [];

            foreach ($rows as $row) {
                $id      = (int) $row['ID'];
                $status  = (string) $row['post_status'];
                $summary = Repository::rowSummary($id);
                $amount  = Money::renewalAmount($this->subscriptionMeta($id));

                $out[] = [
                    'id'               => $id,
                    'customer'         => $summary['customer'],
                    'product'          => $summary['product'],
                    'date'             => (string) $row[$date_field],
                    'amount'           => Money::round($amount),
                    'amount_formatted' => Money::format($amount),
                    'status'           => $status,
                    'status_label'     => $labels[$status] ?? $status,
                    'tone'             => self::STATUS_TONES[$status] ?? 'muted',
                ];
            }

            return $out;
        };

        return [
            'upcoming' => $map(Repository::upcomingRenewals(5), 'next_payment_date'),
            'recent'   => $map(Repository::recentSubscriptions(5), 'start_date'),
        ];
    }

    /**
     * Meta needed to price a single table row.
     *
     * @param int $subscription_id Subscription ID.
     * @return array<string, mixed>
     */
    private function subscriptionMeta(int $subscription_id): array
    {
        $meta = get_post_meta($subscription_id);
        $flat = [];

        if (is_array($meta)) {
            foreach ($meta as $key => $values) {
                $flat[$key] = is_array($values) ? reset($values) : $values;
            }
        }

        return $flat;
    }

    /**
     * Percentage change between two figures.
     *
     * Returns null rather than a number when the comparison period was zero:
     * "up 100%" from nothing is not a fact, and the UI shows a neutral marker
     * instead.
     *
     * @param float $current  Current value.
     * @param float $previous Comparison value.
     * @return float|null
     */
    private function delta(float $current, float $previous): ?float
    {
        if ($previous <= 0) {
            return null;
        }

        return round((($current - $previous) / $previous) * 100, 1);
    }

    /**
     * Parse a stored UTC datetime into a timestamp.
     *
     * @param mixed $value Raw meta value.
     * @return int|null
     */
    private function timestamp($value): ?int
    {
        if (!is_string($value) || '' === $value || '0000-00-00 00:00:00' === $value) {
            return null;
        }

        $timestamp = strtotime($value . ' UTC');

        return false === $timestamp ? null : $timestamp;
    }
}
