<?php

/**
 * Pay Pal Sale Completion Trait
 *
 * Split from PayPalGateway.php — verbatim method moves only, no logic changes.
 *
 * @package ArraySubs\Features\AutomaticPayments\Gateways\PayPal\Traits
 */

namespace ArraySubs\Features\AutomaticPayments\Gateways\PayPal\Traits;

defined('ABSPATH') || exit;

use ArraySubs\Supports\GatewayMetaStore;
use ArraySubs\Supports\ActionScheduler;
use ArraySubs\Features\AutomaticPayments\Services\PaymentMetaNormalizer;
use ArraySubs\Features\AutomaticPayments\Services\TwoWaySyncGuard;

trait PayPalSaleCompletionTrait
{
    /**
     * Handle initial subscription activation.
     *
     * @param int   $subscription_id Local subscription ID.
     * @param int   $order_id        Order ID.
     * @param array $resource        PayPal resource data.
     * @return array{success: bool, message: string}
     */
    private function handleSubscriptionActivated(int $subscription_id, int $order_id, array $resource): array
    {
        $paypal_sub_id = $resource['id'] ?? '';

        $gateway_meta = ['_gateway_status' => 'active'];
        if (! empty($paypal_sub_id)) {
            $gateway_meta[self::META_PAYPAL_SUBSCRIPTION_ID] = $paypal_sub_id;
        }

        if (! $this->persistCanonicalGatewayMeta($subscription_id, $gateway_meta)) {
            return ['success' => false, 'message' => 'PayPal activation metadata could not be persisted.'];
        }

        // Capture subscriber/payment-method context (idempotent).
        if ($order_id > 0) {
            $order = wc_get_order($order_id);
            if ($order instanceof \WC_Order) {
                $capture = $this->capturePaymentContext($order, $subscription_id);
                if (empty($capture['success'])) {
                    return ['success' => false, 'message' => 'PayPal activation context could not be persisted.'];
                }
            }
        }

        // An ACTIVATED event that follows a suspension is a resume, not a first
        // activation — PayPal uses the same event for both.
        $was_suspended = 'paused' === (string) get_post_meta($subscription_id, '_gateway_status', true);

        if ($was_suspended && ! TwoWaySyncGuard::wasInitiatedLocally('resume', $subscription_id)) {
            $this->addSubscriptionPrivateNote(
                $subscription_id,
                sprintf(
                    /* translators: %s: PayPal subscription ID */
                    __('PayPal subscription %s was reactivated at PayPal. Billing has resumed on PayPal\'s schedule.', 'arraysubs'),
                    $paypal_sub_id
                )
            );

            /**
             * Fires when a provider resumed billing without ArraySubs asking.
             *
             * @param int    $subscription_id Subscription post ID.
             * @param string $gateway_slug    Canonical gateway slug.
             */
            do_action('arraysubs_gateway_billing_resumed_externally', $subscription_id, $this->id);
        } else {
            $this->addSubscriptionPrivateNote($subscription_id, sprintf(
                /* translators: %s: PayPal subscription ID */
                __('PayPal subscription %s activated. Awaiting first payment confirmation.', 'arraysubs'),
                $paypal_sub_id
            ));
        }

        // Sync the next billing date from PayPal
        $this->syncNextPaymentDate($subscription_id, $resource);

        return ['success' => true, 'message' => 'Subscription activated.'];
    }

    /**
     * Handle a completed sale (PAYMENT.SALE.COMPLETED) — the money-movement
     * event for both the initial charge and recurring renewals.
     *
     * Distinguishes the two by the initial order's paid state (mirrors the
     * Paddle gateway): if the subscription's initial order is still unpaid this
     * is the first charge; otherwise it is a renewal.
     *
     * @param int   $subscription_id Local subscription ID.
     * @param array $resource        PayPal sale resource data.
     * @return array{success: bool, message: string}
     */
    private function handleSaleCompleted(int $subscription_id, array $resource): array
    {
        $sale_id = $resource['id'] ?? '';

        $parent_order_id = PaymentMetaNormalizer::findOrderForSubscription($subscription_id, 'initial');
        $parent_order    = $parent_order_id > 0 ? wc_get_order($parent_order_id) : null;

        // Initial charge: the checkout order exists and is not yet paid.
        if ($parent_order instanceof \WC_Order && ! $parent_order->is_paid()) {
            return $this->completeInitialSale($subscription_id, $parent_order, $resource);
        }

        // Renewal. Only synthesize a retroactive order when we can confirm the
        // initial charge already settled (parent order resolved AND paid). When
        // the parent order is unresolved we cannot reliably tell an initial
        // charge from a renewal, so we record the payment at the subscription
        // level rather than risk creating a duplicate order.
        $parent_settled = $parent_order instanceof \WC_Order && $parent_order->is_paid();

        return $this->completeRenewalSale($subscription_id, $resource, $parent_settled);
    }

    /**
     * Complete the initial subscription charge against the checkout order.
     *
     * @param int       $subscription_id Local subscription ID.
     * @param \WC_Order $order           The initial checkout order.
     * @param array     $resource        PayPal sale resource.
     * @return array{success: bool, message: string}
     */
    private function completeInitialSale(int $subscription_id, \WC_Order $order, array $resource): array
    {
        if (!ActionScheduler::acquireLock(ActionScheduler::HOOK_SUBSCRIPTION_MUTATION, [$subscription_id])) {
            return ['success' => false, 'message' => 'PayPal initial payment lifecycle is busy.'];
        }

        try {
            clean_post_cache($subscription_id);
            wp_cache_delete($subscription_id, 'post_meta');
            if (
                GatewayMetaStore::isDetached($subscription_id)
                || '1' === (string) get_post_meta($subscription_id, '_waiting_cancellation', true)
                || !in_array(
                    (string) get_post_status($subscription_id),
                    ['arraysubs-pending', 'arraysubs-active', 'arraysubs-trial'],
                    true
                )
            ) {
                return ['success' => false, 'message' => 'PayPal initial payment lifecycle no longer permits payment.'];
            }

            return $this->completeInitialSaleUnderLock($subscription_id, $order, $resource);
        } finally {
            ActionScheduler::releaseLock(ActionScheduler::HOOK_SUBSCRIPTION_MUTATION, [$subscription_id]);
        }
    }

    /**
     * Complete an initial PayPal sale while the lifecycle mutex is held.
     *
     * @param int       $subscription_id Local subscription ID.
     * @param \WC_Order $order           Initial order.
     * @param array     $resource        Signed PayPal sale resource.
     * @return array{success: bool, message: string}
     */
    private function completeInitialSaleUnderLock(
        int $subscription_id,
        \WC_Order $order,
        array $resource
    ): array
    {
        $sale_id = (string) ($resource['id'] ?? '');

        // A sale event with no id cannot complete an order (would persist a
        // blank transaction id and break later refunds). Leave the order
        // pending for a redelivery / the return-side confirmation.
        if ('' === $sale_id) {
            $this->log('warning', sprintf('PayPal sale-completed for subscription %d had no transaction id; deferring order completion.', $subscription_id));
            return ['success' => false, 'message' => 'Sale event missing transaction id.'];
        }

        // If the activation event has not landed yet, make sure context and
        // status are persisted before completing the order.
        if ('' === (string) get_post_meta($subscription_id, '_gateway_customer_id', true)) {
            $capture = $this->capturePaymentContext($order, $subscription_id);
            if (empty($capture['success'])) {
                return ['success' => false, 'message' => 'PayPal payment context could not be persisted.'];
            }
        }
        if (! $this->persistCanonicalGatewayMeta($subscription_id, ['_gateway_status' => 'active'])) {
            return ['success' => false, 'message' => 'PayPal gateway status could not be persisted.'];
        }

        $completion = $this->completeProviderSale(
            $subscription_id,
            $order,
            $resource,
            'initial'
        );
        if (empty($completion['completed'])) {
            return [
                'success' => false,
                'message' => 'PayPal initial payment evidence did not match the local order.',
            ];
        }

        $this->persistOrderGatewayMeta($order, ['_last_gateway_transaction_id' => $sale_id]);
        if (! $this->persistCanonicalGatewayMeta(
            $subscription_id,
            ['_last_gateway_transaction_id' => $sale_id]
        )) {
            return ['success' => false, 'message' => 'PayPal sale metadata could not be persisted.'];
        }

        $amount = $resource['amount']['total'] ?? '';

        $this->addSubscriptionPrivateNote($subscription_id, sprintf(
            /* translators: 1: amount, 2: sale/transaction ID */
            __('PayPal initial payment received: %1$s (Sale: %2$s)', 'arraysubs'),
            $amount,
            $sale_id
        ));

        $this->syncNextPaymentDateFromSubscription($subscription_id);

        $this->emitWebhookAction('arraysubs_gateway_payment_succeeded', [
            $subscription_id,
            $order->get_id(),
            $this->id,
            $resource,
        ]);

        return ['success' => true, 'message' => 'Initial payment completed.'];
    }

    /**
     * Complete a renewal charge — match the pending renewal order or create one
     * retroactively when PayPal billed before the local cron generated it.
     *
     * @param int   $subscription_id Local subscription ID.
     * @param array $resource        PayPal sale resource.
     * @return array{success: bool, message: string}
     */
    private function completeRenewalSale(int $subscription_id, array $resource, bool $allow_retroactive = true): array
    {
        $sale_id = (string) ($resource['id'] ?? '');

        if (!ActionScheduler::acquireLock(ActionScheduler::HOOK_SUBSCRIPTION_MUTATION, [$subscription_id])) {
            return ['success' => false, 'message' => 'PayPal renewal lifecycle is busy.'];
        }

        try {
            if (!ActionScheduler::acquireLock(
                ActionScheduler::HOOK_RENEWAL_INVOICE_CREATION,
                [$subscription_id]
            )) {
                return ['success' => false, 'message' => 'PayPal renewal invoice is busy.'];
            }

            try {
                clean_post_cache($subscription_id);
                wp_cache_delete($subscription_id, 'post_meta');

                if (
                    GatewayMetaStore::isDetached($subscription_id)
                    || '1' === (string) get_post_meta($subscription_id, '_waiting_cancellation', true)
                    || !in_array(
                        (string) get_post_status($subscription_id),
                        ['arraysubs-active', 'arraysubs-trial', 'arraysubs-on-hold'],
                        true
                    )
                ) {
                    return ['success' => false, 'message' => 'PayPal renewal lifecycle no longer permits payment.'];
                }

                $order_id = $this->findPendingRenewalOrder($subscription_id);

                if (0 === $order_id && $allow_retroactive) {
                    $order_id = $this->createRetroactiveRenewalOrder($subscription_id, $resource);
                }

                if (0 === $order_id) {
                    $this->log('warning', sprintf(
                        'PayPal sale %s for subscription %d could not be matched to an order.',
                        $sale_id !== '' ? $sale_id : 'unknown',
                        $subscription_id
                    ));
                    return ['success' => false, 'message' => 'PayPal renewal order could not be resolved.'];
                }

                $order = wc_get_order($order_id);
                if (! $order instanceof \WC_Order) {
                    return ['success' => false, 'message' => 'PayPal renewal order was not found.'];
                }

                $completion = $this->completeProviderSale(
                    $subscription_id,
                    $order,
                    $resource,
                    'renewal'
                );
                if (empty($completion['completed'])) {
                    return ['success' => false, 'message' => 'PayPal renewal evidence did not match the local order.'];
                }

                $this->persistOrderGatewayMeta($order, ['_last_gateway_transaction_id' => $sale_id]);

                // PayPal collected this renewal, so an Error state left by an
                // earlier failed payment no longer applies.
                $recovered      = 'errored' === (string) get_post_meta($subscription_id, '_gateway_status', true);
                $canonical_meta = ['_last_gateway_transaction_id' => $sale_id];
                if ($recovered) {
                    $canonical_meta['_gateway_status'] = 'active';
                }

                if (! $this->persistCanonicalGatewayMeta($subscription_id, $canonical_meta)) {
                    return ['success' => false, 'message' => 'PayPal sale metadata could not be persisted.'];
                }

                if ($recovered) {
                    $this->addSubscriptionPrivateNote(
                        $subscription_id,
                        __('PayPal collected the renewal after an earlier failed payment. The gateway status is back to Connected.', 'arraysubs')
                    );
                }
            } finally {
                ActionScheduler::releaseLock(
                    ActionScheduler::HOOK_RENEWAL_INVOICE_CREATION,
                    [$subscription_id]
                );
            }

            $amount = $this->extractSaleTotal($resource)['amount'];
            $this->addSubscriptionPrivateNote(
                $subscription_id,
                sprintf(
                    /* translators: 1: amount, 2: sale/transaction ID */
                    __('PayPal renewal payment received: %1$s (Sale: %2$s)', 'arraysubs'),
                    $amount,
                    $sale_id
                )
            );
            $this->syncNextPaymentDateFromSubscription($subscription_id);
            $this->emitWebhookAction('arraysubs_gateway_payment_succeeded', [
                $subscription_id,
                $order_id,
                $this->id,
                $resource,
            ]);

            return ['success' => true, 'message' => 'Renewal payment processed.'];
        } finally {
            ActionScheduler::releaseLock(ActionScheduler::HOOK_SUBSCRIPTION_MUTATION, [$subscription_id]);
        }
    }

    /**
     * Extract PayPal subscription ID from a webhook resource.
     *
     * @param array $resource The resource data.
     * @return string PayPal subscription ID or empty string.
     */
    private function extractPayPalSubscriptionId(array $resource): string
    {
        // For subscription events, the ID is the subscription ID
        if (! empty($resource['id']) && 0 === strpos(($resource['id'] ?? ''), 'I-')) {
            return $resource['id'];
        }

        // For sale events, billing_agreement_id contains the subscription ID
        if (! empty($resource['billing_agreement_id'])) {
            return $resource['billing_agreement_id'];
        }

        // For dispute events, there may be no direct subscription reference.
        // We'd need to look up the disputed transaction.
        return '';
    }

    /**
     * Extract the disputed transaction id (sale id) from a dispute resource.
     *
     * @param array $resource CUSTOMER.DISPUTE.* resource data.
     * @return string Sale id or empty string.
     */
    private function extractDisputeTransactionId(array $resource): string
    {
        $disputed = $resource['disputed_transactions'] ?? [];

        if (! is_array($disputed)) {
            return '';
        }

        foreach ($disputed as $txn) {
            if (! is_array($txn)) {
                continue;
            }
            $candidate = $txn['seller_transaction_id'] ?? ($txn['buyer_transaction_id'] ?? '');
            if (is_string($candidate) && '' !== $candidate) {
                return $candidate;
            }
        }

        return '';
    }

    /**
     * Find a local subscription by PayPal subscription ID.
     *
     * @param string $paypal_sub_id PayPal subscription ID (I-xxx).
     * @return int Local subscription ID or 0.
     */
    private function findSubscriptionByPayPalId(string $paypal_sub_id): int
    {
        $posts = get_posts([
            'post_type'   => 'arraysubs_data',
            'post_status' => 'any',
            'meta_key'    => self::META_PAYPAL_SUBSCRIPTION_ID, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
            'meta_value'  => $paypal_sub_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
            'fields'      => 'ids',
            'numberposts' => 1,
        ]);

        return ! empty($posts) ? (int) $posts[0] : 0;
    }

    /**
     * Find a pending renewal order for a subscription.
     *
     * @param int $subscription_id The subscription ID.
     * @return int Renewal order ID or 0.
     */
    private function findPendingRenewalOrder(int $subscription_id): int
    {
        $pending_order_id = PaymentMetaNormalizer::findOrderForSubscription($subscription_id, 'renewal');

        if ($pending_order_id > 0) {
            $order = wc_get_order($pending_order_id);
            if ($order instanceof \WC_Order && ! $order->is_paid()) {
                return $pending_order_id;
            }
        }

        return 0;
    }

    /**
     * Create a retroactive renewal order when PayPal charges before our cron.
     *
     * Reuses the free plugin's canonical renewal-order builder so the order has
     * real line items and WooCommerce-calculated tax — identical to what the
     * renewal cron would produce — instead of a flat, tax-less total. Falls
     * back to a minimal order only if that builder is unavailable.
     *
     * @param int   $subscription_id The subscription ID.
     * @param array $resource        PayPal sale resource.
     * @return int New order ID or 0 on failure.
     */
    private function createRetroactiveRenewalOrder(int $subscription_id, array $resource): int
    {
        $subscription = arraysubs_get_subscription($subscription_id);

        if (! $subscription instanceof \WP_Post) {
            return 0;
        }

        $sale_id          = $resource['id'] ?? '';
        $order_creator_cls = '\\ArraySubs\\Features\\RecurringBilling\\Services\\OrderCreation';

        if (class_exists($order_creator_cls)) {
            $order_creator = new $order_creator_cls();
            $order         = $order_creator->createRenewalOrder($subscription_id);

            if ($order instanceof \WC_Order) {
                $order->set_payment_method($this->id);
                $order->set_payment_method_title($this->title);
                $order->update_meta_data('_gateway_session_id', $sale_id);
                $order->add_order_note(sprintf(
                    /* translators: 1: subscription ID, 2: sale ID */
                    __('Retroactive renewal order created for subscription #%1$d (PayPal charged before the scheduled renewal; Sale: %2$s).', 'arraysubs'),
                    $subscription_id,
                    $sale_id
                ));
                $order->save();

                update_post_meta($subscription_id, '_pending_renewal_order_id', $order->get_id());

                $this->log('info', sprintf(
                    'Created retroactive renewal order %d for subscription %d (with WC-calculated tax)',
                    $order->get_id(),
                    $subscription_id
                ));

                return $order->get_id();
            }

            $this->log('warning', sprintf('Canonical renewal-order builder failed for subscription %d; falling back to minimal order.', $subscription_id));
        }

        // Fallback: minimal order from the PayPal sale amount (no line-item tax
        // breakdown). Only reached if the free plugin builder is unavailable.
        $customer_id = (int) get_post_meta($subscription_id, '_customer_id', true);
        $amount      = $resource['amount']['total'] ?? '';
        $currency    = $resource['amount']['currency'] ?? get_woocommerce_currency();

        if (empty($amount) || $customer_id <= 0) {
            return 0;
        }

        $order = wc_create_order([
            'customer_id' => $customer_id,
            'status'      => 'pending',
        ]);

        if (is_wp_error($order)) {
            $this->log('error', 'Failed to create retroactive renewal order: ' . $order->get_error_message());
            return 0;
        }

        $parent_order_id = PaymentMetaNormalizer::findOrderForSubscription($subscription_id, 'initial');
        $parent_order    = $parent_order_id > 0 ? wc_get_order($parent_order_id) : null;
        if ($parent_order instanceof \WC_Order) {
            $order->set_address($parent_order->get_address('billing'), 'billing');
        }

        $order->set_currency($currency);
        $order->set_total($amount);
        $order->set_payment_method($this->id);
        $order->set_payment_method_title($this->title);
        $order->update_meta_data('_subscription_id', $subscription_id);
        $order->update_meta_data('_is_renewal_order', 'yes');
        $order->update_meta_data('_subscription_renewal', $subscription_id);
        $order->update_meta_data('_arraysubs_subscription_id', $subscription_id);
        $order->update_meta_data('_gateway_session_id', $sale_id);
        $order->add_order_note(sprintf(
            /* translators: 1: subscription ID, 2: sale ID */
            __('Retroactive renewal order created for subscription #%1$d (PayPal Sale: %2$s).', 'arraysubs'),
            $subscription_id,
            $sale_id
        ));
        $order->save();

        update_post_meta($subscription_id, '_pending_renewal_order_id', $order->get_id());

        return $order->get_id();
    }

    /**
     * Sync next payment date from PayPal subscription activation resource.
     *
     * @param int   $subscription_id Subscription ID.
     * @param array $resource        PayPal subscription resource.
     * @return void
     */
    private function syncNextPaymentDate(int $subscription_id, array $resource): void
    {
        $billing_info    = $resource['billing_info'] ?? [];
        $next_billing_at = $billing_info['next_billing_time'] ?? '';

        if (! empty($next_billing_at)) {
            $timestamp = strtotime($next_billing_at);
            if ($timestamp > 0) {
                update_post_meta(
                    $subscription_id,
                    '_next_payment_date',
                    gmdate('Y-m-d H:i:s', $timestamp)
                );
            }
        }
    }

    /**
     * Sync next payment date by fetching the PayPal subscription status.
     *
     * Used after renewal payments when the resource doesn't include billing info.
     *
     * @param int $subscription_id The subscription ID.
     * @return void
     */
    private function syncNextPaymentDateFromSubscription(int $subscription_id): void
    {
        $paypal_sub_id = get_post_meta($subscription_id, self::META_PAYPAL_SUBSCRIPTION_ID, true);

        if (empty($paypal_sub_id)) {
            return;
        }

        $paypal_sub = $this->getApi()->getSubscription($paypal_sub_id);

        if (is_wp_error($paypal_sub)) {
            $this->log('warning', 'Failed to fetch PayPal subscription for next billing date sync.');
            return;
        }

        $this->syncNextPaymentDate($subscription_id, $paypal_sub);
    }

    /**
     * Persist canonical subscription gateway metadata and record failures.
     *
     * @param int   $subscription_id Subscription ID.
     * @param array $meta            Canonical metadata values.
     * @return bool True when the metadata was persisted.
     */
    private function persistCanonicalGatewayMeta(int $subscription_id, array $meta): bool
    {
        if (GatewayMetaStore::isDetached($subscription_id)) {
            return true;
        }

        $result = GatewayMetaStore::persist($subscription_id, $meta);

        if (! is_wp_error($result) || GatewayMetaStore::isDetachedError($result)) {
            return true;
        }

        $this->log(
            'error',
            sprintf(
                'Could not persist PayPal gateway metadata for subscription %1$d (%2$s).',
                $subscription_id,
                sanitize_key($result->get_error_code())
            )
        );

        return false;
    }

    /**
     * Build a standardized capture failure response.
     *
     * @param string $message Failure message.
     * @return array
     */
    private function buildCaptureFailure(string $message): array
    {
        return [
            'success'                   => false,
            'gateway_slug'              => $this->id,
            'remote_customer_id'        => '',
            'remote_payment_method_id'  => '',
            'remote_transaction_id'     => '',
            'brand'                     => '',
            'last4'                     => '',
            'payment_method_type'       => '',
            'message'                   => $message,
            'raw'                       => [],
        ];
    }

    /**
     * Build a successful no-op for an intentionally detached subscription.
     *
     * @return array
     */
    private function buildDetachedCaptureResult(): array
    {
        return [
            'success'                   => true,
            'skipped'                   => true,
            'gateway_slug'              => $this->id,
            'remote_customer_id'        => '',
            'remote_payment_method_id'  => '',
            'remote_transaction_id'     => '',
            'brand'                     => '',
            'last4'                     => '',
            'payment_method_type'       => '',
            'message'                   => __('PayPal context capture was skipped because the subscription is detached.', 'arraysubs'),
            'raw'                       => [],
        ];
    }
}
