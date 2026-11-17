<?php

/**
 * Normalises a subscription status transition into one entitlement decision.
 *
 * Every integration that grants or withdraws something — course enrolment, a CRM
 * tag, a licence key — needs the same three answers: does this subscription
 * currently entitle the customer, did this transition start or end that
 * entitlement, and who is the customer. Deriving that once here keeps the
 * adapters free of duplicated status lists that would inevitably drift apart.
 *
 * Lives in Support/ rather than Services/ so the feature Provider never
 * instantiates it.
 *
 * @package ArraySubs\Features\Integrations\Support
 */

namespace ArraySubs\Features\Integrations\Support;

defined('ABSPATH') || exit;

/**
 * Class SubscriptionEvent
 */
final class SubscriptionEvent
{
    /**
     * The transition started an entitlement.
     *
     * @var string
     */
    public const GRANT = 'grant';

    /**
     * The transition ended an entitlement.
     *
     * @var string
     */
    public const REVOKE = 'revoke';

    /**
     * The transition does not change entitlement either way.
     *
     * @var string
     */
    public const NONE = 'none';

    /**
     * Post statuses that are not part of the subscription lifecycle.
     *
     * WordPress routes these through `transition_post_status` exactly like a real
     * status change, so `arraysubs_data_status_changed` fires with them. None of
     * them says anything about entitlement.
     *
     * @var string[]
     */
    public const NON_LIFECYCLE_STATUSES = [
        'trash',
        'auto-draft',
        'draft',
        'inherit',
        'new',
        'future',
        'request-pending',
    ];

    /**
     * Transitions already handled this request, keyed "consumer:id:old>new".
     *
     * @var array<string, bool>
     */
    private static array $handled = [];

    /**
     * Whether a status is a real subscription lifecycle status.
     *
     * @param string $status Post status.
     * @return bool
     */
    public static function isLifecycleStatus(string $status): bool
    {
        return $status !== '' && !in_array($status, self::NON_LIFECYCLE_STATUSES, true);
    }

    /**
     * Claim a transition for one consumer, once per request.
     *
     * `arraysubs_data_status_changed` is fired from `transition_post_status` for
     * every change, but it can still arrive more than once per request (for
     * example nested wp_update_post calls or replays), so a naive listener can
     * act twice on one event. Adapters that grant, revoke, bill or notify must
     * claim the transition first by calling this.
     *
     * @param string $consumer        Adapter identifier, e.g. 'tutor_lms'.
     * @param int    $subscription_id Subscription ID.
     * @param string $new_status      New status.
     * @param string $old_status      Previous status.
     * @return bool True the first time this transition is seen, false after.
     */
    public static function claim(string $consumer, int $subscription_id, string $new_status, string $old_status): bool
    {
        $key = $consumer . ':' . absint($subscription_id) . ':' . $old_status . '>' . $new_status;

        if (isset(self::$handled[$key])) {
            return false;
        }

        self::$handled[$key] = true;

        return true;
    }

    /**
     * Forget claimed transitions. Test seam only.
     *
     * @return void
     */
    public static function resetClaims(): void
    {
        self::$handled = [];
    }

    /**
     * Statuses that entitle a customer to what their subscription grants.
     *
     * Shares the filter the LearnPress gate already uses, so a site that widens
     * access in one place widens it everywhere rather than only for courses.
     *
     * @return string[]
     */
    public static function entitlingStatuses(): array
    {
        /** This filter is documented in src/functions/integration-helpers.php. */
        $defaults = function_exists('arraysubs_get_member_access_subscription_statuses')
            ? arraysubs_get_member_access_subscription_statuses('integration')
            : ['arraysubs-active', 'arraysubs-trial'];
        $statuses = apply_filters(
            'arraysubs_integration_access_statuses',
            $defaults
        );

        return array_values(array_filter(array_map('strval', (array) $statuses)));
    }

    /**
     * Whether a status entitles the customer.
     *
     * @param string $status Subscription post status.
     * @return bool
     */
    public static function isEntitling(string $status): bool
    {
        return in_array($status, self::entitlingStatuses(), true);
    }

    /**
     * Classify a status transition.
     *
     * @param string $new_status New subscription status.
     * @param string $old_status Previous subscription status.
     * @return string One of GRANT, REVOKE or NONE.
     */
    public static function effect(string $new_status, string $old_status): string
    {
        // Trashing a subscription is housekeeping, not a lifecycle event. Without
        // this, `active -> trash` reads as a revoke and a merchant tidying up test
        // records would un-enrol real students, fire CRM win-back automations and
        // expire live licence keys. The check is symmetric on purpose: `trash ->
        // active` must not grant either, or an untrash hands out an entitlement
        // that was never taken away. Permanent deletion is handled separately,
        // through arraysubs_before_delete_subscription.
        if (!self::isLifecycleStatus($new_status) || !self::isLifecycleStatus($old_status)) {
            return self::NONE;
        }

        $was = self::isEntitling($old_status);
        $now = self::isEntitling($new_status);

        if ($now === $was) {
            // active -> trial, or cancelled -> expired: nothing to grant or take away.
            return self::NONE;
        }

        return $now ? self::GRANT : self::REVOKE;
    }

    /**
     * Build the payload an integration needs to act on a subscription.
     *
     * @param int    $subscription_id Subscription ID.
     * @param string $new_status      New status. Defaults to the stored status.
     * @param string $old_status      Previous status, when known.
     * @return array<string, mixed>|null Null when the ID is not a subscription.
     */
    public static function context(int $subscription_id, string $new_status = '', string $old_status = ''): ?array
    {
        $subscription_id = absint($subscription_id);

        if ($subscription_id <= 0) {
            return null;
        }

        $subscription = get_post($subscription_id);

        if (!$subscription instanceof \WP_Post || $subscription->post_type !== 'arraysubs_data') {
            return null;
        }

        $new_status = $new_status !== '' ? $new_status : (string) $subscription->post_status;

        $product_id   = absint(get_post_meta($subscription_id, '_product_id', true));
        $variation_id = absint(get_post_meta($subscription_id, '_variation_id', true));

        $user_id = absint(get_post_meta($subscription_id, '_customer_id', true));
        $email   = (string) get_post_meta($subscription_id, '_customer_email', true);

        if ($email === '' && $user_id > 0) {
            $user  = get_userdata($user_id);
            $email = $user ? (string) $user->user_email : '';
        }

        $context = [
            'subscription_id'   => $subscription_id,
            'user_id'           => $user_id,
            'email'             => $email,
            'product_id'        => $variation_id > 0 ? $variation_id : $product_id,
            'parent_product_id' => $product_id,
            'variation_id'      => $variation_id,
            'parent_order_id'   => absint(get_post_meta($subscription_id, '_parent_order_id', true)),
            'status'            => $new_status,
            'previous_status'   => $old_status,
            'entitled'          => self::isEntitling($new_status),
            'effect'            => $old_status !== '' ? self::effect($new_status, $old_status) : self::NONE,
        ];

        /**
         * Filter the normalised subscription event payload handed to integrations.
         *
         * @param array $context         Event payload.
         * @param int   $subscription_id Subscription ID.
         */
        return (array) apply_filters('arraysubs_integration_event_context', $context, $subscription_id);
    }

    /**
     * Whether another live subscription of the same customer still grants a product.
     *
     * A customer can legitimately hold two subscriptions to the same purchasable —
     * `createSubscriptionsFromOrder()` supports repeat lines on one order. Every
     * revoke path must ask this before withdrawing anything, or cancelling one of
     * two subscriptions strips access granted by the other.
     *
     * Walks the customer's own subscriptions rather than a cached reverse lookup,
     * so the answer is exact.
     *
     * @param int   $user_id                   Customer user ID.
     * @param int[] $product_ids               Purchasables that would be withdrawn.
     * @param int   $excluding_subscription_id The subscription being revoked.
     * @return bool True when something else still entitles the customer.
     */
    public static function stillEntitled(int $user_id, array $product_ids, int $excluding_subscription_id): bool
    {
        $user_id     = absint($user_id);
        $product_ids = array_values(array_unique(array_filter(array_map('absint', $product_ids))));

        if ($user_id <= 0 || empty($product_ids) || !function_exists('arraysubs_get_customer_subscriptions')) {
            return false;
        }

        $subscriptions = arraysubs_get_customer_subscriptions($user_id, self::entitlingStatuses());

        foreach ($subscriptions as $subscription) {
            $subscription_id = function_exists('arraysubs_get_normalized_subscription_id')
                ? arraysubs_get_normalized_subscription_id($subscription)
                : absint($subscription);

            if ($subscription_id <= 0 || $subscription_id === absint($excluding_subscription_id)) {
                continue;
            }

            $product_id   = absint(get_post_meta($subscription_id, '_product_id', true));
            $variation_id = absint(get_post_meta($subscription_id, '_variation_id', true));

            if (in_array($product_id, $product_ids, true)) {
                return true;
            }

            if ($variation_id > 0 && in_array($variation_id, $product_ids, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Every product ID a subscription could be matched against.
     *
     * A rule may be attached to the variation the customer bought or to its
     * parent product, and both should match.
     *
     * @param array<string, mixed> $context Event payload from context().
     * @return int[]
     */
    public static function productIds(array $context): array
    {
        return array_values(array_unique(array_filter([
            absint($context['product_id'] ?? 0),
            absint($context['parent_product_id'] ?? 0),
        ])));
    }
}
