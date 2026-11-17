<?php

namespace ArraySubs\Features\Subscriptions\Services;

defined('ABSPATH') || exit;

use ArraySubs\Features\AutomaticPayments\Services\BillingClockOwnership;
use ArraySubs\Features\RecurringBilling\Services\RenewalScheduler;

/** Paid initial subscriptions awaiting a merchant's provisioning approval. */
final class DeferredActivation
{
    public static $loadable = false;
    public const META = '_arraysubs_deferred_activation';

    /** Only a deliberately deferred initial payment receives this protection. */
    public static function isWaiting(int $id): bool
    {
        return (bool) get_post_meta($id, self::META, true)
            && in_array(get_post_status($id), ['arraysubs-pending', 'arraysubs-on-hold'], true);
    }

    /** Decide before any activation transition or activation-only side effect. */
    public static function decide(string $default, \WP_Post $subscription, \WC_Order $order, array $context): string
    {
        /**
         * Filter the subscription status after its INITIAL order is paid.
         *
         * Return the default, arraysubs-pending, or arraysubs-on-hold. Deferral
         * applies to non-trial subscriptions with a locally owned billing clock.
         * Renewal orders never reach this filter. Checkout values are saved
         * order values, available even in asynchronous gateway webhooks.
         *
         * @param string    $default      Default active/trial status.
         * @param \WP_Post  $subscription Canonical subscription post.
         * @param \WC_Order $order        Paid initial order.
         * @param array     $context      gateway and checkout_fields data.
         */
        $selected = apply_filters('arraysubs_initial_payment_subscription_status', $default, $subscription, $order, $context);

        if ($selected === $default) {
            return $default;
        }
        if (!is_string($selected) || !in_array($selected, ['arraysubs-pending', 'arraysubs-on-hold'], true)) {
            return $default;
        }
        // A local status cannot pause a provider's remote subscription, and
        // trials already start at checkout. Preserve those existing workflows.
        if ('arraysubs-active' !== $default || BillingClockOwnership::forSubscription($subscription->ID)) {
            arraysubs_add_subscription_note(
                $subscription->ID,
                __('Deferred activation was not applied: trials and payment-provider-controlled subscriptions must use their existing lifecycle workflow.', 'arraysubs'),
                'private'
            );
            return $default;
        }

        update_post_meta($subscription->ID, self::META, ['order_id' => $order->get_id()]);
        RenewalScheduler::unschedule($subscription->ID);
        return $selected;
    }

    /** Set initial-activation context before status listeners send emails. */
    public static function beginActivation(int $id, string $new_status): ?array
    {
        $deferred = get_post_meta($id, self::META, true);
        if ('arraysubs-active' !== $new_status || !is_array($deferred)) {
            return null;
        }
        update_post_meta($id, '_arraysubs_status_change_context', 'initial_payment');
        return $deferred;
    }

    /** Publish real activation only after the ordinary transition has finished. */
    public static function completeActivation(int $id, array $deferred): void
    {
        delete_post_meta($id, self::META);
        delete_post_meta($id, '_on_hold_date');
        if ('arraysubs-active' === get_post_status($id)) {
            do_action('arraysubs_data_activated', $id, absint($deferred['order_id'] ?? 0));
        }
    }
}
