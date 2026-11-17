<?php

/**
 * Initial charge share helpers
 *
 * How the first payment of a checkout is shared by its lines. The cart's
 * Today's charge (arraysubs_get_cart_initial_charge_breakdown()) and the
 * initial order's per-subscription charge attribution, which refunds and
 * plan-switch credit read, follow the same rule: no line's share is negative.
 *
 * @package ArraySubs
 */

defined('ABSPATH') || exit;

/**
 * Hold every line's share of today's charge at 0 or more.
 *
 * A weighted discount larger than its line (a member discount on a trial
 * line, say) leaves nothing to pay for that line. The rest of it comes off
 * the other lines the same discount covers (any of them, when several
 * discounts cover the line), up to what they charge. Shares stay on the
 * currency grid, so a line used up by its peers is 0, not a float residue.
 * What the peers cannot take is left to the caller: it is the sum of the
 * returned adjustments.
 *
 * @param array<string, float> $bases           Each line's charge so far, on
 *                                              the currency grid, keyed by
 *                                              line key in cart order.
 * @param array<int, string[]> $discount_groups The line keys each discount (a
 *                                              negative weighted charge) covers.
 * @return array{bases: array<string, float>, adjustments: array<string, float>}
 *         The held charges, and what was added to each line that changed: the
 *         excess of a line held at 0, minus what a peer took over.
 */
function arraysubs_hold_initial_charge_shares(array $bases, array $discount_groups): array
{
    $decimals    = wc_get_price_decimals();
    $adjustments = [];

    foreach (array_keys($bases) as $key) {
        $key = (string) $key;
        if ($bases[$key] >= 0) {
            continue;
        }

        $excess            = -$bases[$key];
        $adjustments[$key] = ($adjustments[$key] ?? 0.0) + $excess;
        $bases[$key]       = 0.0;

        $peers = [];
        foreach ($discount_groups as $group) {
            if (!in_array($key, $group, true)) {
                continue;
            }

            foreach ($group as $peer) {
                if ($peer !== $key && ($bases[$peer] ?? 0.0) > 0) {
                    $peers[$peer] = $bases[$peer];
                }
            }
        }

        $absorbed = round(min($excess, array_sum($peers)), $decimals);
        if ($absorbed > 0) {
            foreach (arraysubs_allocate_currency_amount_by_weights(-$absorbed, $peers) as $peer => $share) {
                $adjustments[$peer] = ($adjustments[$peer] ?? 0.0) + $share;
                $bases[$peer]       = round($bases[$peer] + $share, $decimals);
            }
        }
    }

    return ['bases' => $bases, 'adjustments' => $adjustments];
}

/**
 * Split whole minor currency units by weights, largest remainder first.
 *
 * @param int   $units   Signed amount in the store's minor units.
 * @param array $weights Positive weights.
 * @return array<int|string, int> Signed minor units keyed like the positive
 *         weights. They add up to $units.
 */
function arraysubs_split_minor_currency_units(int $units, array $weights): array
{
    $factor = 10 ** max(0, wc_get_price_decimals());
    $split  = [];

    foreach (arraysubs_allocate_currency_amount_by_weights($units / $factor, $weights) as $key => $amount) {
        $split[$key] = (int) round($amount * $factor);
    }

    return $split;
}

/**
 * Split an initial order's shared charges (fees, shipping) across its lines.
 *
 * Each charge is split by its source weights: its net total and each tax rate
 * on their own. When a discount larger than a line would take that line's
 * share of the order below 0, the line is held at 0 by the cart's Today's
 * charge rule (arraysubs_hold_initial_charge_shares()): the excess moves to
 * the other lines the same discount covers, up to what they charge, and what
 * they cannot take is spread over the lines that still charge something, by
 * what they charge. Only discount shares move, and a line takes over its part
 * from the discounts that cover it first; a line's share of a fee or shipping
 * charge it pays never changes. What no line can take stays with the order.
 *
 * @param array<string, float> $lines   Each source line's own charge (its
 *                                      total and its tax, each rounded to the
 *                                      currency grid), keyed by source key in
 *                                      order.
 * @param array<int|string, array{weights: array<string, float>, total: float, taxes: array<string, float>}> $charges
 *        The shared charges: source weights, net total and taxes by rate.
 * @return array<int|string, array{total: array<string, float>, taxes: array<string, array<string, float>>, moved?: bool}>
 *         Each charge's net total and taxes by rate, split by source key and
 *         keyed like $charges. A discount whose shares moved between lines
 *         also has `moved` set to true.
 */
function arraysubs_split_initial_order_charges(array $lines, array $charges): array
{
    $decimals = wc_get_price_decimals();
    $splits   = [];
    $bases    = [];
    $groups   = [];
    $movable  = [];

    foreach ($lines as $key => $line) {
        $bases[(string) $key] = (float) $line;
    }

    foreach ($charges as $charge_key => $charge) {
        $weights  = array_intersect_key((array) ($charge['weights'] ?? []), $bases);
        $total    = (float) ($charge['total'] ?? 0);
        $gross    = $total;
        $negative = $total <= 0;
        $split    = [
            'total' => arraysubs_allocate_currency_amount_by_weights($total, $weights),
            'taxes' => [],
        ];

        foreach ((array) ($charge['taxes'] ?? []) as $rate_id => $tax_amount) {
            $rate_key   = sanitize_key((string) $rate_id);
            $tax_amount = (float) $tax_amount;

            if ('' === $rate_key || 0.0 === $tax_amount) {
                continue;
            }

            $split['taxes'][$rate_key] = arraysubs_allocate_currency_amount_by_weights($tax_amount, $weights);
            $gross                    += $tax_amount;
            $negative                  = $negative && $tax_amount < 0;
        }

        foreach (array_merge([$split['total']], array_values($split['taxes'])) as $column) {
            foreach ($column as $key => $share) {
                $bases[(string) $key] += $share;
            }
        }

        if ($gross < 0) {
            $group    = array_map('strval', array_keys($weights));
            $groups[] = $group;

            // Only a discount whose every part is negative can move without a
            // line's share of one part changing sign.
            if ($negative) {
                $movable[$charge_key] = $group;
            }
        }

        $splits[$charge_key] = $split;
    }

    foreach ($bases as $key => $base) {
        $bases[$key] = round($base, $decimals);
    }

    $held = arraysubs_hold_initial_charge_shares($bases, $groups);

    if ([] === $held['adjustments']) {
        return $splits;
    }

    // A line that cannot be held at 0 by moving discount shares alone keeps
    // the plain split.
    return arraysubs_move_initial_order_discount_shares($splits, $movable, $held) ?? $splits;
}

/**
 * Move discount shares between lines so each line's share matches the held
 * share from arraysubs_hold_initial_charge_shares().
 *
 * A held line gives up its excess from the discounts it shares, in proportion
 * to its share of each discount and of each part (net total, tax rates). The
 * lines that take it over get it from those same discounts, first from the
 * ones that cover them (see arraysubs_assign_initial_order_discount_takes()),
 * and each discount's parts by what each line still has to take from it.
 * Every amount is whole minor units, so each discount still adds up exactly
 * to its total and no share changes sign.
 *
 * @param array $splits  Charge splits, see arraysubs_split_initial_order_charges().
 * @param array $movable The line keys each discount whose shares may move
 *                       covers, keyed by charge key.
 * @param array $held    Result of arraysubs_hold_initial_charge_shares().
 * @return array|null The splits with the moved discounts, or null when the
 *         held shares cannot be reached by moving discount shares alone.
 */
function arraysubs_move_initial_order_discount_shares(array $splits, array $movable, array $held): ?array
{
    $factor = 10 ** max(0, wc_get_price_decimals());
    $units  = static fn($amount): int => (int) round((float) $amount * $factor);
    $deltas = array_map($units, $held['adjustments']);

    // What the covered lines cannot take is spread over the lines that still
    // charge something, by what they charge, as the cart spreads it. More than
    // they charge stays with the order.
    $leftover = array_sum($deltas);
    if ($leftover > 0) {
        $receivers = array_filter($held['bases'], static fn($base): bool => $base > 0);
        $spread    = min($leftover, $units(array_sum($receivers)));

        if ($spread > 0) {
            foreach (arraysubs_split_minor_currency_units(-$spread, $receivers) as $key => $share) {
                $deltas[$key] = ($deltas[$key] ?? 0) + $share;
            }

            $leftover -= $spread;
        }
    }

    // Each movable discount's parts in minor units: net total, then each rate.
    $columns = [];
    foreach (array_keys($movable) as $charge_key) {
        $columns[$charge_key][] = [
            'rate'   => null,
            'shares' => array_map($units, $splits[$charge_key]['total']),
        ];

        foreach ($splits[$charge_key]['taxes'] as $rate_key => $shares) {
            $columns[$charge_key][] = [
                'rate'   => (string) $rate_key,
                'shares' => array_map($units, $shares),
            ];
        }
    }

    $original = $columns;
    $pools    = [];

    foreach ($deltas as $key => $delta) {
        if ($delta <= 0) {
            continue;
        }

        $capacity = [];
        foreach ($columns as $charge_key => $charge_columns) {
            $share = 0;
            foreach ($charge_columns as $column) {
                $share -= min(0, $column['shares'][$key] ?? 0);
            }

            if ($share > 0) {
                $capacity[$charge_key] = $share;
            }
        }

        if (array_sum($capacity) < $delta) {
            return null;
        }

        foreach (arraysubs_split_minor_currency_units($delta, $capacity) as $charge_key => $release) {
            if ($release <= 0) {
                continue;
            }

            $parts = [];
            foreach ($columns[$charge_key] as $index => $column) {
                $part = -min(0, $column['shares'][$key] ?? 0);
                if ($part > 0) {
                    $parts[$index] = $part;
                }
            }

            foreach (arraysubs_split_minor_currency_units($release, $parts) as $index => $piece) {
                if ($piece <= 0) {
                    continue;
                }

                $columns[$charge_key][$index]['shares'][$key] += $piece;
                $pools[$charge_key][$index] = ($pools[$charge_key][$index] ?? 0) + $piece;
            }
        }
    }

    $demand = [];
    foreach ($deltas as $key => $delta) {
        if ($delta < 0) {
            $demand[$key] = -$delta;
        }
    }

    // A part that no line can take stays with the order, from each discount
    // in proportion to what it released.
    $kept = $leftover > 0
        ? arraysubs_split_minor_currency_units($leftover, array_map('array_sum', $pools))
        : [];
    $open_parts = [];

    foreach ($pools as $charge_key => $pool) {
        $kept_parts = ($kept[$charge_key] ?? 0) > 0
            ? arraysubs_split_minor_currency_units($kept[$charge_key], $pool)
            : [];

        foreach ($pool as $index => $released) {
            $left = $released - ($kept_parts[$index] ?? 0);
            if ($left > 0) {
                $open_parts[$charge_key][$index] = $left;
            }
        }
    }

    $takes_by_charge = arraysubs_assign_initial_order_discount_takes(
        array_map('array_sum', $open_parts),
        $movable,
        $demand
    );

    if (null === $takes_by_charge) {
        return null;
    }

    foreach ($open_parts as $charge_key => $open) {
        $takes = $takes_by_charge[$charge_key] ?? [];

        // Every part but the last goes by what each line still has to take
        // from this discount; the last part is what is left.
        $last = array_key_last($open);
        foreach ($open as $index => $part) {
            $pieces = $index === $last ? $takes : arraysubs_split_minor_currency_units($part, $takes);

            foreach ($pieces as $key => $piece) {
                if ($piece <= 0) {
                    continue;
                }

                $columns[$charge_key][$index]['shares'][$key] = ($columns[$charge_key][$index]['shares'][$key] ?? 0) - $piece;
                $takes[$key] -= $piece;
            }

            $takes = array_filter($takes, static fn(int $take): bool => $take > 0);
        }
    }

    // Every line moved by exactly its change, and no share changed sign.
    $changes = [];
    foreach ($columns as $charge_key => $charge_columns) {
        foreach ($charge_columns as $index => $column) {
            foreach ($column['shares'] as $key => $share) {
                if ($share > 0) {
                    return null;
                }

                $changes[$key] = ($changes[$key] ?? 0) + $share - ($original[$charge_key][$index]['shares'][$key] ?? 0);
            }
        }
    }

    foreach ($deltas as $key => $delta) {
        if (($changes[$key] ?? 0) !== $delta) {
            return null;
        }
        unset($changes[$key]);
    }

    if ([] !== array_filter($changes)) {
        return null;
    }

    foreach (array_keys($pools) as $charge_key) {
        $split = ['total' => [], 'taxes' => [], 'moved' => true];

        foreach ($columns[$charge_key] as $column) {
            $amounts = [];
            foreach ($column['shares'] as $key => $share) {
                $amounts[$key] = (float) ($share / $factor);
            }

            if (null === $column['rate']) {
                $split['total'] = $amounts;
            } else {
                $split['taxes'][$column['rate']] = $amounts;
            }
        }

        $splits[$charge_key] = $split;
    }

    return $splits;
}

/**
 * Decide which moved discount each line takes over its part from.
 *
 * A line takes over first from the discounts that cover it: each of those goes
 * to the lines it covers, by what they still have to take, the discount that
 * covers the fewest of them first, so a line several discounts cover leaves a
 * narrower one to the lines only it covers. Only what a line still has to take
 * after that comes from the other discounts.
 *
 * @param array<int|string, int>      $available Minor units each discount gives
 *                                               up, keyed by charge key.
 * @param array<int|string, string[]> $coverage  The line keys each discount
 *                                               covers, keyed by charge key.
 * @param array<int|string, int>      $demand    Minor units each line takes
 *                                               over, keyed by line key.
 * @return array<int|string, array<int|string, int>>|null Minor units each line
 *         takes from each discount, keyed by charge key and line key, or null
 *         when what the discounts give up and what the lines take differ.
 */
function arraysubs_assign_initial_order_discount_takes(array $available, array $coverage, array $demand): ?array
{
    $demand = array_filter($demand, static fn(int $units): bool => $units > 0);

    if (array_sum($available) !== array_sum($demand)) {
        return null;
    }

    $covers = static fn($charge_key, $key): bool => in_array(
        (string) $key,
        (array) ($coverage[$charge_key] ?? []),
        true
    );

    $charge_keys = array_keys($available);
    $reach       = [];
    foreach ($charge_keys as $charge_key) {
        $reach[$charge_key] = count(array_filter(
            array_keys($demand),
            static fn($key): bool => $covers($charge_key, $key)
        ));
    }
    usort($charge_keys, static fn($left, $right): int => $reach[$left] <=> $reach[$right]);

    $takes = [];
    foreach ([true, false] as $covered_only) {
        foreach ($charge_keys as $charge_key) {
            $open = [];
            foreach ($demand as $key => $units) {
                if ($units > 0 && (!$covered_only || $covers($charge_key, $key))) {
                    $open[$key] = $units;
                }
            }

            $give = min($available[$charge_key], array_sum($open));
            if ($give <= 0) {
                continue;
            }

            foreach (arraysubs_split_minor_currency_units($give, $open) as $key => $take) {
                if ($take > 0) {
                    $takes[$charge_key][$key] = ($takes[$charge_key][$key] ?? 0) + $take;
                    $demand[$key]            -= $take;
                }
            }

            $available[$charge_key] -= $give;
        }
    }

    return [] === array_filter($available) && [] === array_filter($demand) ? $takes : null;
}
