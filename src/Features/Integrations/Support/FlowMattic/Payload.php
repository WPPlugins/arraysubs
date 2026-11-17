<?php

namespace ArraySubs\Features\Integrations\Support\FlowMattic;

defined('ABSPATH') || exit;

/** Small, explicit, object-free event projections for workflow history. */
final class Payload
{
    public static function subscription(?\WP_Post $subscription): array
    {
        if (!$subscription || $subscription->post_type !== 'arraysubs_data') {
            return [];
        }
        $id = $subscription->ID;
        return [
            'subscription_id' => $id,
            'user_id' => (int) get_post_meta($id, '_customer_id', true),
            'customer_email' => (string) get_post_meta($id, '_customer_email', true),
            'status' => $subscription->post_status,
            'product_id' => (int) get_post_meta($id, '_product_id', true),
            'variation_id' => (int) get_post_meta($id, '_variation_id', true),
            'currency' => (string) get_post_meta($id, '_currency', true),
        ];
    }

    public static function select(array $data, array $keys): array
    {
        return array_filter(array_intersect_key($data, array_flip($keys)), static fn($value) => is_scalar($value) || $value === null);
    }

    /** Recursively remove internal feature configuration and any accidental objects. */
    public static function features(array $features): array
    {
        $safe = [];
        foreach ($features as $key => $value) {
            if (in_array((string) $key, ['type', 'feature_type', 'type_label', 'type_name'], true)) {
                continue;
            }
            if (is_array($value)) {
                $safe[$key] = self::features($value);
            } elseif (is_scalar($value) || $value === null) {
                $safe[$key] = $value;
            }
        }
        return $safe;
    }

    public static function json(array $value): string
    {
        $encoded = wp_json_encode(self::features($value));
        return is_string($encoded) ? $encoded : '[]';
    }
}
