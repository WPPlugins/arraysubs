<?php

namespace ArraySubs\Features\SubscriptionProducts\Services;

defined('ABSPATH') || exit;

/** Supplemental pricing shared by the Plans and WooCommerce admin lists. */
class AdminPricing
{
    public static function detailsHtml(\WC_Product $product): string
    {
        if (!arraysubs_is_subscription_product($product)) {
            return '';
        }

        $rows = $product->is_type('variable')
            ? self::variableDetails($product)
            : self::simpleDetails(arraysubs_get_product_subscription_data($product) ?? []);

        if (!$rows) {
            return '';
        }

        $html = '<div class="arraysubs-price-info">';
        foreach ($rows as $kind => $label) {
            $html .= '<div class="arraysubs-price-info__row arraysubs-price-info__row--' . esc_attr($kind) . '">'
                . wp_kses_post($label) . '</div>';
        }
        return $html . '</div>';
    }

    private static function simpleDetails(array $data): array
    {
        if (!$data) {
            return [];
        }

        $rows = [];
        $lifetime = 'lifetime' === $data['period'];
        // Recurring cycles already appear beside the WooCommerce price.
        if ($lifetime) {
            $rows['schedule'] = esc_html__('Lifetime Deal', 'arraysubs');
        }
        if (!$lifetime && (int) $data['trial_length'] > 0) {
            $rows['trial'] = self::trialLabel($data);
        }
        if ((float) $data['signup_fee'] > 0) {
            $rows['signup'] = self::signupLabel(wc_price((float) $data['signup_fee']));
        }
        if (!$lifetime && !empty($data['enable_different_renewal_price']) && !empty($data['different_renewal_price'])) {
            $rows['renewal'] = sprintf(
                /* translators: 1: renewal price, 2: billing period such as month or 2 weeks. */
                esc_html__('then %1$s / %2$s', 'arraysubs'),
                wc_price((float) $data['different_renewal_price']),
                esc_html(arraysubs_get_billing_price_suffix((int) $data['interval'], (string) $data['period']))
            );
            $after = (int) ($data['different_renewal_price_after'] ?? 1);
            if ($after > 1) {
                $rows['renewal'] .= ' ' . sprintf(
                    /* translators: %d: initial payment count before the renewal price applies. */
                    esc_html__('after %d payments', 'arraysubs'),
                    $after
                );
            }
        }
        return $rows;
    }

    private static function variableDetails(\WC_Product $product): array
    {
        $variations = [];
        foreach ($product->get_children() as $variation_id) {
            $data = arraysubs_get_product_subscription_data($variation_id);
            if ($data) {
                $variations[] = $data;
            }
        }
        if (!$variations) {
            return ['schedule' => esc_html__('Billing varies by variation', 'arraysubs')];
        }

        $rows = [];
        $schedules = array_unique(array_map(
            static fn(array $data): string => $data['period'] . '|' . $data['interval'],
            $variations
        ));
        if (count($schedules) > 1) {
            $rows['schedule'] = esc_html__('Billing varies by variation', 'arraysubs');
        } elseif ('lifetime' === $variations[0]['period']) {
            $rows['schedule'] = esc_html__('Lifetime Deal', 'arraysubs');
        }

        $with_trial = array_values(array_filter($variations, static fn(array $data): bool => 'lifetime' !== $data['period'] && (int) $data['trial_length'] > 0));
        if ($with_trial) {
            $trials = array_unique(array_map([self::class, 'trialLabel'], $with_trial));
            $rows['trial'] = count($trials) > 1
                ? esc_html__('Trial varies by variation', 'arraysubs')
                : reset($trials);
            if (count($trials) === 1 && count($with_trial) < count($variations)) {
                $rows['trial'] .= ' ' . esc_html__('(some variations)', 'arraysubs');
            }
        }

        $fees = array_values(array_filter(
            array_map(static fn(array $data): float => (float) $data['signup_fee'], $variations),
            static fn(float $fee): bool => $fee > 0
        ));
        if ($fees) {
            $min = min($fees);
            $max = max($fees);
            $amount = $min < $max ? wc_price($min) . ' &ndash; ' . wc_price($max) : wc_price($min);
            $rows['signup'] = self::signupLabel($amount);
            if (count($fees) < count($variations)) {
                $rows['signup'] .= ' ' . esc_html__('(some variations)', 'arraysubs');
            }
        }

        foreach ($variations as $data) {
            if (!empty($data['enable_different_renewal_price']) && !empty($data['different_renewal_price'])) {
                $rows['renewal'] = esc_html__('renewal price varies', 'arraysubs');
                break;
            }
        }
        return $rows;
    }

    private static function trialLabel(array $data): string
    {
        return sprintf(
            /* translators: %s: trial duration, such as 7 days or 1 month. */
            esc_html__('%s free trial', 'arraysubs'),
            esc_html(arraysubs_get_duration_string((int) $data['trial_length'], (string) $data['trial_period']))
        );
    }

    private static function signupLabel(string $amount): string
    {
        return sprintf(
            /* translators: %s: formatted signup fee amount or range. */
            esc_html__('+ %s signup fee', 'arraysubs'),
            $amount
        );
    }
}
