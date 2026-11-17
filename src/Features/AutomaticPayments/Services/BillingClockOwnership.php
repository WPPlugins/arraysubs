<?php

/**
 * Billing Clock Ownership
 *
 * One canonical answer to "does the payment provider decide when the next
 * charge happens?".
 *
 * PayPal Subscriptions and Paddle own their own schedule: they bill on their
 * cadence and ArraySubs mirrors the result. Stripe and Mollie do not: ArraySubs
 * holds the schedule in `_next_payment_date` plus Action Scheduler and charges a
 * stored credential when it decides to.
 *
 * The distinction is load-bearing. Every local `_next_payment_date` write, every
 * pause, and every retention discount either has to be propagated to a
 * clock-owning provider or refused — silently committing it locally means the
 * provider keeps billing on its own terms while ArraySubs shows something else.
 *
 * Before this service the question was answered privately in two features by
 * comparing gateway slugs and probing three remote-id meta keys. Both copies are
 * gone; everything asks here.
 *
 * @package ArraySubs\Features\AutomaticPayments\Services
 * @since 1.0.0
 */

namespace ArraySubs\Features\AutomaticPayments\Services;

defined('ABSPATH') || exit;

use ArraySubs\Features\AutomaticPayments\Contracts\AutomaticGatewayContract;

/**
 * Billing clock ownership resolver.
 */
class BillingClockOwnership
{
    /**
     * This class is a static resolver, not a hooked service.
     *
     * @var bool
     */
    public static $loadable = false;

    /**
     * Does the provider behind this subscription own its billing clock?
     *
     * A subscription with no resolvable automatic gateway is manual: ArraySubs
     * owns its schedule by definition.
     *
     * @param int $subscription_id Subscription post ID.
     * @return bool
     */
    public static function forSubscription(int $subscription_id): bool
    {
        return self::forGateway(
            GatewayResolver::resolveForSubscription($subscription_id),
            $subscription_id
        );
    }

    /**
     * Does this gateway own the billing clock?
     *
     * @param AutomaticGatewayContract|null $gateway         Gateway instance.
     * @param int                           $subscription_id Optional subscription for filter context.
     * @return bool
     */
    public static function forGateway($gateway, int $subscription_id = 0): bool
    {
        $owns = false;
        $slug = '';

        if ($gateway instanceof AutomaticGatewayContract || is_object($gateway)) {
            $slug = method_exists($gateway, 'getGatewaySlug')
                ? (string) $gateway->getGatewaySlug()
                : '';

            // Duck-typed so a third-party delegate written against the older
            // contract still loads; it simply answers "ArraySubs owns the
            // clock" until it implements the method or uses the filter.
            $owns = method_exists($gateway, 'ownsBillingClock')
                ? (bool) $gateway->ownsBillingClock()
                : false;
        }

        /**
         * Filter whether the provider owns this subscription's billing clock.
         *
         * A gateway that returns true must be able to propagate remote billing
         * changes, or must declare the matching capabilities false so ArraySubs
         * refuses the local change instead of silently diverging from the
         * provider.
         *
         * @param bool   $owns            Whether the provider owns the clock.
         * @param string $slug            Canonical gateway slug.
         * @param int    $subscription_id Subscription post ID (0 when unknown).
         */
        return (bool) apply_filters(
            'arraysubs_gateway_owns_billing_clock',
            $owns,
            $slug,
            $subscription_id
        );
    }

    /**
     * Whether a local billing-date change may be committed for a subscription.
     *
     * Returns a decision rather than a bool so callers can surface the exact
     * reason to the customer or admin instead of failing anonymously.
     *
     * - Clock is local  → `allowed`, nothing to propagate.
     * - Clock is remote and the gateway can move it → `propagate`.
     * - Clock is remote and the gateway cannot move it → `refused`.
     *
     * @param int $subscription_id Subscription post ID.
     * @return array{decision: string, gateway: AutomaticGatewayContract|null, reason: string}
     */
    public static function evaluateBillingDateChange(int $subscription_id): array
    {
        $gateway = GatewayResolver::resolveForSubscription($subscription_id);

        if (! self::forGateway($gateway, $subscription_id)) {
            return [
                'decision' => 'allowed',
                'gateway'  => $gateway,
                'reason'   => '',
            ];
        }

        if (
            $gateway
            && method_exists($gateway, 'supportsSubscriptionCapability')
            && $gateway->supportsSubscriptionCapability('remote_billing_date')
        ) {
            return [
                'decision' => 'propagate',
                'gateway'  => $gateway,
                'reason'   => '',
            ];
        }

        $title = $gateway && method_exists($gateway, 'getGatewayTitle')
            ? (string) $gateway->getGatewayTitle()
            : __('this payment gateway', 'arraysubs');

        return [
            'decision' => 'refused',
            'gateway'  => $gateway,
            'reason'   => sprintf(
                /* translators: %s: payment gateway title */
                __('%s controls this subscription\'s billing date and does not allow it to be changed. The next payment date has not been moved.', 'arraysubs'),
                $title
            ),
        ];
    }
}
