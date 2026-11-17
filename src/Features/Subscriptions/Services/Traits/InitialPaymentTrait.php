<?php

namespace ArraySubs\Features\Subscriptions\Services\Traits;

defined('ABSPATH') || exit;

use ArraySubs\Supports\GatewayMetaStore;
use ArraySubs\Features\Subscriptions\Services\DeferredActivation;
use ArraySubs\Features\Subscriptions\Services\InitialPaymentContext;

/** Initial-order payment accounting and activation, separate from renewals. */
trait InitialPaymentTrait
{
    /**
     * Process initial payment for subscription
     *
     * @param int       $subscription_id Subscription ID
     * @param int       $order_id Order ID
     * @param \WC_Order $order Order object
     */
    private function processInitialPayment(int $subscription_id, int $order_id, $order): bool
    {
        if (!arraysubs_acquire_subscription_mutation_lock($subscription_id)) {
            return false;
        }
        try {
            clean_post_cache($subscription_id);
            wp_cache_delete($subscription_id, 'post_meta');
            $this->processInitialPaymentLocked($subscription_id, $order_id, $order);
            return true;
        } finally {
            arraysubs_release_subscription_mutation_lock($subscription_id);
        }
    }

    /** Serialize paid provisioning decisions with manual admin activation. */
    private function processInitialPaymentLocked(int $subscription_id, int $order_id, $order): void
    {
        $subscription = arraysubs_get_subscription($subscription_id);
        if (!$subscription instanceof \WP_Post
            || (int) get_post_meta($subscription_id, '_arraysubs_initial_payment_processed_order', true) === $order_id) {
            return;
        }
        $current_status = $subscription->post_status;

        // Allow on-hold here because an initial payment can fail first and then
        // succeed on the same order after the customer retries with a new method.
        $allowed = ['arraysubs-pending', 'arraysubs-on-hold', 'auto-draft', 'draft', 'arraysubs-trial'];
        if (!in_array($current_status, $allowed, true)) {
            return;
        }

        $accounted = (int) get_post_meta($subscription_id, '_arraysubs_initial_payment_accounted_order', true) === $order_id;
        // Update payment tracking
        update_post_meta($subscription_id, '_last_payment_date', current_time('mysql', true));

        // Set start date only if not already set
        $start_date = get_post_meta($subscription_id, '_start_date', true);
        if (empty($start_date)) {
            update_post_meta($subscription_id, '_start_date', current_time('mysql', true));
        }

        if (!$accounted && (float) $order->get_total() > 0) {
            $completed_payments = (int) get_post_meta($subscription_id, '_completed_payments', true);
            update_post_meta($subscription_id, '_completed_payments', $completed_payments + 1);
        }

        // Add order to subscription's order list (stored as JSON)
        $order_ids_json = get_post_meta($subscription_id, '_order_ids', true);
        $order_ids = !empty($order_ids_json) ? json_decode($order_ids_json, true) : [];
        if (!is_array($order_ids)) {
            $order_ids = [];
        }
        if (!in_array($order_id, $order_ids, true)) {
            $order_ids[] = $order_id;
            update_post_meta($subscription_id, '_order_ids', \wp_json_encode($order_ids));
        }

        update_post_meta($subscription_id, '_arraysubs_initial_payment_accounted_order', $order_id);

        // Store the complete core payment context as one serialized batch so
        // a failed request emits one retry signal rather than one per key.
        $payment_meta = [
            '_payment_method'       => $order->get_payment_method(),
            '_payment_method_title' => $order->get_payment_method_title(),
        ];
        $payment_meta = array_merge($payment_meta, $this->getPaymentTokenMeta($order));

        $meta_result = GatewayMetaStore::persist(
            $subscription_id,
            $payment_meta
        );

        if (is_wp_error($meta_result)) {
            $this->logGatewayMetaError($subscription_id, $meta_result);
            $this->announceGatewayContextPersistFailure($subscription_id, $order_id, $meta_result);
        }

        /**
         * Fires after payment context (method, token) is stored on the subscription.
         * Pro uses this to persist gateway-specific meta (customer ID, PM ID, etc.).
         *
         * @param int       $subscription_id Subscription ID.
         * @param int       $order_id        Order ID.
         * @param array     $context         Payment context data.
         */
        do_action('arraysubs_gateway_context_captured', $subscription_id, $order_id, [
            'payment_method'       => $order->get_payment_method(),
            'payment_method_title' => $order->get_payment_method_title(),
            'order_id'             => $order_id,
        ]);

        /**
         * Fires after a payment method is attached to a subscription.
         *
         * @param int   $subscription_id Subscription ID.
         * @param array $method_data      Payment method data.
         */
        do_action('arraysubs_payment_method_attached', $subscription_id, [
            'payment_method'       => $order->get_payment_method(),
            'payment_method_title' => $order->get_payment_method_title(),
            'order_id'             => $order_id,
        ]);

        // Check for trial
        $trial_length = (int) get_post_meta($subscription_id, '_trial_length', true);
        $has_trial = $trial_length > 0;

        // Start the trial or paid term only after the initial order is paid.
        $context = InitialPaymentContext::build($subscription, $order);
        $new_status = DeferredActivation::decide(
            $has_trial ? 'arraysubs-trial' : 'arraysubs-active',
            $subscription,
            $order,
            $context
        );
        $deferred = in_array($new_status, ['arraysubs-pending', 'arraysubs-on-hold'], true);
        if ('arraysubs-on-hold' !== $new_status) {
            delete_post_meta($subscription_id, '_on_hold_date');
        }

        // Announce the trial independently of whether its status changes.
        // Plan-switch proration orders are excluded: they carry
        // _arraysubs_subscription_id pointing at an EXISTING subscription, so
        // they re-enter this method for a subscription that is already mid-trial
        // (see PlanManager::createProrationOrder). Paying a proration fee is not
        // the start of a trial.
        $order_type = (string) $order->get_meta('_arraysubs_order_type', true);

        $fire_trial_started = !$deferred && $has_trial && 'plan_switch' !== $order_type;

        if ($current_status !== $new_status) {
            update_post_meta($subscription_id, '_arraysubs_status_change_context', 'initial_payment');

            try {
                $updated = wp_update_post([
                    'ID'          => $subscription_id,
                    'post_status' => $new_status,
                ], true);
                if (is_wp_error($updated)) {
                    throw new \RuntimeException($updated->get_error_message());
                }
            } finally {
                delete_post_meta($subscription_id, '_arraysubs_status_change_context');
            }
        }

        if ($fire_trial_started) {
            // The claim is taken here rather than before wp_update_post() above:
            // that call runs the whole transition listener chain (emails, notes,
            // integrations) inline, and a fatal in it would otherwise burn the
            // one-shot with no listener having run. add_post_meta() with
            // $unique = true is a compare-and-set, so an order walking
            // pending -> processing -> completed announces the trial once.
            if (add_post_meta($subscription_id, '_arraysubs_trial_started_fired', 'yes', true)) {
                do_action('arraysubs_trial_started', $subscription_id);
            }
        }

        // A paid order is still paid while provisioning is pending. Only the
        // actual active/trial state may publish activation or queue billing.
        if ($deferred) {
            \ArraySubs\Features\RecurringBilling\Services\RenewalScheduler::unschedule($subscription_id);
        } else {
            $this->scheduleSubscriptionRenewal($subscription_id);
            do_action('arraysubs_data_activated', $subscription_id, $order_id);
        }

        /**
         * Fires after a gateway payment succeeds (initial payment).
         * Pro can use this to log gateway transaction details.
         *
         * @param int    $subscription_id Subscription ID.
         * @param int    $order_id        Order ID.
         * @param string $txn_id          Transaction ID from the order.
         * @param string $gateway_slug    Payment gateway slug.
         */
        do_action(
            'arraysubs_gateway_payment_succeeded',
            $subscription_id,
            $order_id,
            $order->get_transaction_id(),
            arraysubs_get_subscription_gateway($subscription_id) ?: $order->get_payment_method()
        );

        update_post_meta($subscription_id, '_arraysubs_initial_payment_processed_order', $order_id);
        if ($deferred) {
            /**
             * A paid initial subscription is saved awaiting manual approval.
             * Use this action for provisioning notifications, not the filter.
             *
             * @param \WP_Post  $subscription Saved subscription post.
             * @param \WC_Order $order        Paid initial order.
             * @param array     $context      gateway and checkout_fields data.
             */
            do_action('arraysubs_subscription_activation_deferred', arraysubs_get_subscription($subscription_id), $order, $context);
        }
    }

}
