<?php

/**
 * PayPal Pending Plan Switch
 *
 * Holds the state of a plan switch that PayPal has accepted but not yet applied.
 *
 * PayPal's `revise` call is not a finished operation. A subscription funded from
 * a PayPal balance requires the customer to approve the revision through an
 * `approve` link before it takes effect; a card-funded one applies straight away.
 * So the honest local state after a revise is "pending", and the switch commits
 * only when PayPal confirms the new plan — through `BILLING.SUBSCRIPTION.UPDATED`
 * or a verified re-read. Never when the customer's browser comes back from the
 * redirect, which proves nothing about what PayPal did.
 *
 * The marker holds exactly what is needed to finish the switch later, and an
 * expiry so a customer who never approves does not leave a subscription waiting
 * forever.
 *
 * @package ArraySubs\Features\AutomaticPayments\Gateways\PayPal
 * @since 1.0.0
 */

namespace ArraySubs\Features\AutomaticPayments\Gateways\PayPal;

defined('ABSPATH') || exit;

/**
 * Pending PayPal plan-switch marker.
 */
class PayPalPendingPlanSwitch
{
    /**
     * Static store, not a hooked service.
     *
     * @var bool
     */
    public static $loadable = false;

    /**
     * Subscription meta holding the pending switch.
     *
     * @var string
     */
    public const META = '_arraysubs_paypal_pending_plan_switch';

    /**
     * How long the customer has to approve, in seconds.
     *
     * PayPal's approval links do not document an expiry, so ArraySubs sets its
     * own: long enough for someone to finish in another sitting, short enough
     * that a stale pending switch does not linger behind a price change.
     *
     * @var int
     */
    public const APPROVAL_TTL = 3 * DAY_IN_SECONDS;

    /**
     * Record a switch PayPal has accepted but not yet applied.
     *
     * @param int   $subscription_id Subscription post ID.
     * @param array $switch          Pending switch details.
     * @return bool Whether the marker was stored and read back intact.
     */
    public static function persist(int $subscription_id, array $switch): bool
    {
        $marker = [
            'version'            => 1,
            'marker_id'          => wp_generate_uuid4(),
            'remote_subscription_id' => sanitize_text_field((string) ($switch['remote_subscription_id'] ?? '')),
            'target_plan_id'     => sanitize_text_field((string) ($switch['target_plan_id'] ?? '')),
            'source_plan_id'     => sanitize_text_field((string) ($switch['source_plan_id'] ?? '')),
            'new_product_id'     => absint($switch['new_product_id'] ?? 0),
            'old_product_id'     => absint($switch['old_product_id'] ?? 0),
            'quantity'           => max(1, absint($switch['quantity'] ?? 1)),
            'proration'          => is_array($switch['proration'] ?? null) ? $switch['proration'] : [],
            'approval_url'       => esc_url_raw((string) ($switch['approval_url'] ?? '')),
            'requires_approval'  => ! empty($switch['requires_approval']),
            'created_at_gmt'     => current_time('mysql', true),
            'expires_at_gmt'     => gmdate('Y-m-d H:i:s', time() + self::APPROVAL_TTL),
        ];

        if (
            '' === $marker['remote_subscription_id']
            || '' === $marker['target_plan_id']
            || $marker['new_product_id'] <= 0
        ) {
            return false;
        }

        update_post_meta($subscription_id, self::META, wp_json_encode($marker));

        $stored = self::get($subscription_id);

        return isset($stored['marker_id']) && $stored['marker_id'] === $marker['marker_id'];
    }

    /**
     * Read the pending switch, if any.
     *
     * @param int $subscription_id Subscription post ID.
     * @return array<string, mixed> Empty when there is none.
     */
    public static function get(int $subscription_id): array
    {
        $raw = get_post_meta($subscription_id, self::META, true);

        if (! is_string($raw) || '' === $raw) {
            return [];
        }

        $marker = json_decode($raw, true);

        return is_array($marker) && 1 === (int) ($marker['version'] ?? 0) ? $marker : [];
    }

    /**
     * The pending switch, but only while it is still valid.
     *
     * @param int $subscription_id Subscription post ID.
     * @return array<string, mixed> Empty when absent or expired.
     */
    public static function getActive(int $subscription_id): array
    {
        $marker = self::get($subscription_id);

        if ([] === $marker || self::isExpired($marker)) {
            return [];
        }

        return $marker;
    }

    /**
     * Whether a marker's approval window has closed.
     *
     * @param array $marker Pending switch marker.
     * @return bool
     */
    public static function isExpired(array $marker): bool
    {
        $expires = (string) ($marker['expires_at_gmt'] ?? '');

        if ('' === $expires) {
            return true;
        }

        $timestamp = \DateTimeImmutable::createFromFormat(
            '!Y-m-d H:i:s',
            $expires,
            new \DateTimeZone('UTC')
        );

        return ! $timestamp instanceof \DateTimeImmutable || $timestamp->getTimestamp() <= time();
    }

    /**
     * Clear the pending switch.
     *
     * @param int $subscription_id Subscription post ID.
     * @return void
     */
    public static function clear(int $subscription_id): void
    {
        delete_post_meta($subscription_id, self::META);
    }

    /**
     * Whether a subscription is waiting on a PayPal plan-switch approval.
     *
     * @param int $subscription_id Subscription post ID.
     * @return bool
     */
    public static function isPending(int $subscription_id): bool
    {
        return [] !== self::getActive($subscription_id);
    }
}
