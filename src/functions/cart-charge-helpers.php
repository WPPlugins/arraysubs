<?php

/**
 * Cart charge helpers
 *
 * What checkout charges today for each cart line, and how renewal amounts are
 * shown next to it, for the subscription summaries in cart, checkout and
 * order emails.
 *
 * @package ArraySubs
 */

defined('ABSPATH') || exit;

/**
 * Split today's cart total across the cart lines.
 *
 * A line's share is the line after coupons with its tax, its share of the
 * fees ArraySubs attributes to cart lines (signup fees, initial shipping,
 * member discounts), its share of the chosen shipping, and its share of
 * whatever else the total holds (store credit, other fees, rounding). The
 * shares add up to the cart total. No share is negative: a discount larger
 * than its line leaves the line at 0; the rest of it first reduces the other
 * lines the same discount covers, and only what they cannot take reduces the
 * rest of the cart.
 *
 * @param \WC_Cart|null $cart Cart; the current cart when omitted.
 * @return array<string, array<string, float>> Keyed by cart item key: `line`,
 *         `fees`, `signup` (the signup-fee part of `fees`), `shipping`,
 *         `remainder`, `tax` (tax included in the share) and `gross` (the
 *         share, tax included).
 */
function arraysubs_get_cart_initial_charge_breakdown(?\WC_Cart $cart = null): array
{
    static $cache = [];

    if (null === $cart && function_exists('WC') && WC()->cart instanceof \WC_Cart) {
        $cart = WC()->cart;
    }

    if (!$cart instanceof \WC_Cart || $cart->is_empty()) {
        return [];
    }

    // A totals calculation is running (a fee or shipping callback is showing
    // item data): its numbers are not final, and calculating from here would
    // start it again. Callers fall back to their estimate.
    if (did_action('woocommerce_before_calculate_totals') > did_action('woocommerce_after_calculate_totals')) {
        return [];
    }

    // Cart, checkout and Store API responses calculate totals before they
    // render. A mini-cart refreshed by AJAX restores the line totals but not
    // the fees, so calculate them once here.
    if (!did_action('woocommerce_after_calculate_totals')) {
        $cart->calculate_totals();
    }

    $cache_key = spl_object_id($cart) . '|' . $cart->get_cart_hash() . '|' . did_action('woocommerce_after_calculate_totals');
    if (isset($cache[$cache_key])) {
        return $cache[$cache_key];
    }

    $decimals = wc_get_price_decimals();
    $lines    = [];

    foreach ($cart->get_cart() as $key => $item) {
        // WooCommerce keeps fractional cents in line totals (prices entered
        // with tax, or tax rounded at subtotal) and rounds each line into the
        // cart total. Round the same way, so the remainder holds only real
        // differences and the shares add up to the total exactly.
        $line_tax = round((float) ($item['line_tax'] ?? 0), $decimals);

        $lines[(string) $key] = [
            'line'      => round((float) ($item['line_total'] ?? 0), $decimals) + $line_tax,
            'fees'      => 0.0,
            'signup'    => 0.0,
            'shipping'  => 0.0,
            'remainder' => 0.0,
            'tax'       => $line_tax,
            'gross'     => 0.0,
        ];
    }

    $discount_groups = [];

    foreach ($cart->get_fees() as $fee) {
        $weights = is_array($fee->arraysubs_charge_source_weights ?? null)
            ? array_intersect_key($fee->arraysubs_charge_source_weights, $lines)
            : [];

        if ([] === $weights || !isset($fee->total)) {
            continue;
        }

        $fee_tax    = (float) ($fee->tax ?? 0);
        $is_signup  = 'signup_fee' === (string) ($fee->arraysubs_charge_kind ?? '');
        $tax_shares = arraysubs_allocate_currency_amount_by_weights($fee_tax, $weights);

        foreach (arraysubs_allocate_currency_amount_by_weights((float) $fee->total + $fee_tax, $weights) as $key => $share) {
            $lines[$key]['fees'] += $share;
            $lines[$key]['tax']  += (float) ($tax_shares[$key] ?? 0);

            if ($is_signup) {
                $lines[$key]['signup'] += $share;
            }
        }

        if ((float) $fee->total + $fee_tax < 0) {
            $discount_groups[] = array_map('strval', array_keys($weights));
        }
    }

    // Shipping follows the package contents, as checkout attributes it.
    $chosen = WC()->session ? (array) WC()->session->get('chosen_shipping_methods', []) : [];
    foreach ((array) WC()->shipping()->get_packages() as $package_key => $package) {
        $rate = $package['rates'][$chosen[$package_key] ?? ''] ?? null;
        if (!$rate instanceof \WC_Shipping_Rate) {
            continue;
        }

        $weights = [];
        foreach ((array) ($package['contents'] ?? []) as $key => $content) {
            if (isset($lines[(string) $key]) && (float) ($content['quantity'] ?? 0) > 0) {
                $weights[(string) $key] = (float) $content['quantity'];
            }
        }

        $taxes = array_sum(array_map('floatval', (array) $rate->get_taxes()));
        $gross = (float) $rate->get_cost() + $taxes;
        if ([] === $weights || 0.0 === $gross) {
            continue;
        }

        $tax_shares = arraysubs_allocate_currency_amount_by_weights($taxes, $weights);
        foreach (arraysubs_allocate_currency_amount_by_weights($gross, $weights) as $key => $share) {
            $lines[$key]['shipping'] += $share;
            $lines[$key]['tax']      += (float) ($tax_shares[$key] ?? 0);
        }
    }

    $bases = [];
    foreach ($lines as $key => $line) {
        $bases[(string) $key] = round($line['line'] + $line['fees'] + $line['shipping'], $decimals);
    }

    // A weighted discount larger than its line (a member discount on a trial
    // line, say) leaves nothing to pay for that line; the rest of it comes off
    // the other lines the same discount covers. The initial order attributes
    // its charges to subscriptions by the same rule.
    $held  = arraysubs_hold_initial_charge_shares($bases, $discount_groups);
    $bases = $held['bases'];

    foreach ($held['adjustments'] as $key => $adjustment) {
        $lines[$key]['remainder'] += $adjustment;
    }

    // Whatever else the total holds is shared by what each line still charges,
    // so a line already at 0 takes none of it.
    $remainder = round((float) $cart->get_total('edit') - array_sum($bases), $decimals);
    if (0.0 !== $remainder) {
        $weights = array_filter($bases, static fn(float $base): bool => $base > 0);

        foreach (arraysubs_allocate_currency_amount_by_weights($remainder, $weights ?: array_fill_keys(array_keys($lines), 1)) as $key => $share) {
            $lines[$key]['remainder'] += $share;
        }
    }

    foreach ($lines as $key => $line) {
        $lines[$key]['gross'] = round($line['line'] + $line['fees'] + $line['shipping'] + $line['remainder'], $decimals);
        $lines[$key]['tax']   = round($line['tax'], $decimals);
    }

    $cache[$cache_key] = $lines;

    return $lines;
}

/**
 * What checkout charges today for one cart line.
 *
 * @param array         $cart_item Cart item, with its `key`.
 * @param \WC_Cart|null $cart      Cart; the current cart when omitted.
 * @return array<string, float>|null The line's share (see
 *         arraysubs_get_cart_initial_charge_breakdown()), or null without a cart.
 */
function arraysubs_get_cart_item_initial_charge(array $cart_item, ?\WC_Cart $cart = null): ?array
{
    $key = (string) ($cart_item['key'] ?? '');

    if ('' === $key) {
        return null;
    }

    return arraysubs_get_cart_initial_charge_breakdown($cart)[$key] ?? null;
}

/**
 * Whether the cart shows prices including tax.
 *
 * @return bool
 */
function arraysubs_cart_displays_prices_including_tax(): bool
{
    return function_exists('WC') && WC()->cart instanceof \WC_Cart
        ? WC()->cart->display_prices_including_tax()
        : 'incl' === get_option('woocommerce_tax_display_cart');
}

/**
 * Format a subscription line's renewal amount the way the cart shows the
 * line's price: with or without tax, following the store's cart tax display
 * setting, with WooCommerce's own tax label where the cart would show one.
 *
 * @param array $cart_item   Cart item.
 * @param float $unit_amount Renewal amount for one unit, as entered.
 * @param int   $quantity    Quantity.
 * @return string Price HTML.
 */
function arraysubs_format_cart_recurring_amount(array $cart_item, float $unit_amount, int $quantity): string
{
    $product = $cart_item['data'] ?? null;
    $cart    = function_exists('WC') && WC()->cart instanceof \WC_Cart ? WC()->cart : null;

    if (!$product instanceof \WC_Product || !$cart || !wc_tax_enabled() || !$product->is_taxable()) {
        return wc_price($unit_amount * $quantity);
    }

    $args  = ['price' => $unit_amount, 'qty' => $quantity];
    $label = '';

    if ($cart->display_prices_including_tax()) {
        $amount = wc_get_price_including_tax($product, $args);
        if (!wc_prices_include_tax() && $amount > $unit_amount * $quantity) {
            $label = ' <small class="tax_label">' . WC()->countries->inc_tax_or_vat() . '</small>';
        }
    } else {
        $amount = wc_get_price_excluding_tax($product, $args);
        if (wc_prices_include_tax() && $amount < $unit_amount * $quantity) {
            $label = ' <small class="tax_label">' . WC()->countries->ex_tax_or_vat() . '</small>';
        }
    }

    return wc_price($amount) . $label;
}
