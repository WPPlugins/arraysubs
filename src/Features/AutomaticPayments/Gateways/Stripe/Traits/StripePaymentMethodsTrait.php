<?php

/**
 * Stripe Payment Methods Trait
 *
 * Split from StripeDelegate.php.
 *
 * @package ArraySubs\Features\AutomaticPayments\Gateways\Stripe\Traits
 */

namespace ArraySubs\Features\AutomaticPayments\Gateways\Stripe\Traits;

defined('ABSPATH') || exit;

use ArraySubs\Supports\ActionScheduler;
use ArraySubs\Supports\GatewayMetaStore;
use ArraySubs\Features\AutomaticPayments\Services\PaymentLoggingService;
use ArraySubs\Features\AutomaticPayments\Services\PaymentMetaNormalizer;
use ArraySubs\Features\AutomaticPayments\Services\StripeRecurringPaymentPolicy;

trait StripePaymentMethodsTrait
{
    public function syncFromGateway(int $subscription_id): array
    {
        $customer_id = (string) get_post_meta($subscription_id, '_gateway_customer_id', true);
        $pm_id       = (string) get_post_meta($subscription_id, '_gateway_payment_method_id', true);

        if ('' === $customer_id) {
            return $this->buildSyncFailure(__('No Stripe customer linked to this subscription.', 'arraysubs'));
        }

        $customer = $this->stripeRetrieve('customers/' . rawurlencode($customer_id));
        if (is_wp_error($customer)) {
            return $this->buildSyncFailure($customer->get_error_message());
        }

        $pm_data = [];
        if ('' !== $pm_id) {
            $pm = $this->stripeRetrieve('payment_methods/' . rawurlencode($pm_id));
            if (! is_wp_error($pm)) {
                $type = (string) ($pm['type'] ?? 'card');
                $card = is_array($pm[$type] ?? null) ? $pm[$type] : ($pm['card'] ?? []);
                $pm_data = [
                    'brand'        => $card['brand'] ?? '',
                    'last4'        => $card['last4'] ?? '',
                    'expiry_month' => $card['exp_month'] ?? '',
                    'expiry_year'  => $card['exp_year'] ?? '',
                    'wallet'       => $card['wallet']['type'] ?? '',
                    'detached'     => empty($pm['customer']),
                ];
            }
        }

        $charges_list = $this->stripeRequest(
            [
                'customer' => $customer_id,
                'created'  => ['gte' => time() - 30 * DAY_IN_SECONDS],
                'limit'    => 20,
            ],
            'payment_intents',
            'GET'
        );

        $recent_charges = [];
        if (! is_wp_error($charges_list) && ! empty($charges_list['data'])) {
            foreach ($charges_list['data'] as $pi) {
                $metadata = is_array($pi['metadata'] ?? null) ? $pi['metadata'] : [];
                if ((string) ($metadata['subscription_id'] ?? '') !== (string) $subscription_id) {
                    continue;
                }

                $recent_charges[] = [
                    'transaction_id'    => $this->extractChargeIdFromIntent($pi) ?: (string) ($pi['id'] ?? ''),
                    'payment_intent_id' => (string) ($pi['id'] ?? ''),
                    'order_id'          => (int) ($metadata['order_id'] ?? 0),
                    'status'            => (string) ($pi['status'] ?? ''),
                    'amount'            => (int) ($pi['amount'] ?? 0),
                    'currency'          => strtoupper((string) ($pi['currency'] ?? '')),
                    'created'           => (int) ($pi['created'] ?? 0),
                    'site_url'          => (string) ($metadata['site_url'] ?? ''),
                    'subscription_id'   => (int) ($metadata['subscription_id'] ?? 0),
                    'remote_customer_id'=> (string) ($pi['customer'] ?? ''),
                ];
            }
        }

        return [
            'success'           => true,
            'message'           => __('Stripe state retrieved.', 'arraysubs'),
            // Deliberately empty, and marked as not authoritative below.
            //
            // There is no Stripe subscription object here: ArraySubs owns the
            // schedule and Stripe holds only a customer and a payment method. So
            // Stripe has no opinion about whether this subscription is active,
            // paused, or on hold. Reporting a hardcoded "active" made the
            // reconciler write that invention over real local state — a paused or
            // dunning subscription silently became active again.
            'gateway_status'    => '',
            'gateway_status_authoritative' => false,
            // Nor does Stripe hold a next billing date to report.
            'next_payment_date' => '',
            'next_payment_date_authoritative' => false,
            // These two *are* provable, and are the whole point of the sync: the
            // payment method still exists and is still attached, and these are
            // the charges Stripe actually took.
            'payment_method'    => $pm_data,
            'recent_charges'    => $recent_charges,
            'raw'               => ['customer' => $customer],
        ];
    }

    public function formatPaymentMethodForDisplay(int $subscription_id): array
    {
        $meta    = $this->getGatewayMeta($subscription_id);
        $type    = sanitize_key((string) $meta['payment_method_type']);
        $is_bank = $this->isBankDebitType($type);
        $last4   = $meta['last4'] ?: '****';
        $wallet  = $is_bank ? '' : (string) get_post_meta($subscription_id, '_payment_method_wallet', true);
        $expiry  = '';

        if (! $is_bank && $meta['expiry_month'] > 0 && $meta['expiry_year'] > 0) {
            $expiry = sprintf('%02d/%d', $meta['expiry_month'], $meta['expiry_year']);
        }

        $title = $this->describeStoredPaymentMethod($type, (string) $meta['brand'], (string) $meta['last4']);

        if ('' !== $wallet) {
            $title = sprintf(
                /* translators: 1: wallet type, 2: card title */
                _x('%1$s (%2$s)', 'wallet and card description', 'arraysubs'),
                ucwords(str_replace('_', ' ', $wallet)),
                $title
            );
        }

        return [
            'gateway'     => self::GATEWAY_SLUG,
            'title'       => $title,
            // What the customer saved: a card or a bank account (SEPA Direct
            // Debit, ACH, …), so screens label it correctly.
            'kind'        => $is_bank ? 'bank_account' : 'card',
            'brand'       => $meta['brand'],
            'last4'       => $last4,
            'expiry'      => $expiry,
            'is_expired'  => ! $is_bank && $this->isExpired($meta['expiry_month'], $meta['expiry_year']),
            'can_update'  => true,
            'update_url'  => '',
            'update_type' => 'stripe_portal',
        ];
    }

    /**
     * Whether a Stripe PaymentMethod type is a bank debit backed by a mandate.
     *
     * @param string $type Stripe PaymentMethod type.
     * @return bool
     */
    private function isBankDebitType(string $type): bool
    {
        return in_array(sanitize_key($type), $this->mandate_methods, true);
    }

    /**
     * Human-readable name of a stored Stripe payment method: "Visa ending in
     * 4242" for a card, "SEPA Direct Debit ending in 3201" for a bank debit.
     *
     * @param string $type  Stripe PaymentMethod type.
     * @param string $brand Card brand, when a card.
     * @param string $last4 Last four digits of the card or account.
     * @return string
     */
    private function describeStoredPaymentMethod(string $type, string $brand, string $last4): string
    {
        $type  = sanitize_key($type);
        $last4 = sanitize_text_field($last4);

        $bank_labels = [
            'sepa_debit'      => __('SEPA Direct Debit', 'arraysubs'),
            'us_bank_account' => __('Bank account', 'arraysubs'),
            'bacs_debit'      => __('Bacs Direct Debit', 'arraysubs'),
            'au_becs_debit'   => __('BECS Direct Debit', 'arraysubs'),
            'acss_debit'      => __('Pre-authorized debit', 'arraysubs'),
        ];

        if (isset($bank_labels[$type])) {
            $label = $bank_labels[$type];
        } elseif ($this->isBankDebitType($type)) {
            $label = __('Bank account', 'arraysubs');
        } else {
            $label = '' !== $brand ? ucfirst($brand) : __('Card', 'arraysubs');
        }

        // Unknown digits are not worth printing.
        if ('' === $last4 || '****' === $last4) {
            return $label;
        }

        return sprintf(
            /* translators: 1: card brand or bank-debit scheme, 2: last 4 digits */
            __('%1$s ending in %2$s', 'arraysubs'),
            $label,
            $last4
        );
    }

    public function getPaymentMethodUpdateMechanism(int $subscription_id, array $context = []): array
    {
        $customer_id = (string) get_post_meta($subscription_id, '_gateway_customer_id', true);
        if ('' === $customer_id) {
            return ['success' => false, 'type' => '', 'url' => '', 'message' => __('No Stripe customer found for this subscription.', 'arraysubs'), 'raw' => []];
        }

        $fallback_url = wc_get_account_endpoint_url('subscriptions');
        $return_url   = wp_validate_redirect(
            esc_url_raw((string) ($context['return_url'] ?? '')) ?: $fallback_url,
            $fallback_url
        );
        $session    = $this->stripeRequest(
            [
                'customer'   => $customer_id,
                'return_url' => $return_url,
            ],
            'billing_portal/sessions',
            'POST'
        );

        if (is_wp_error($session)) {
            return ['success' => false, 'type' => 'stripe_portal', 'url' => '', 'message' => $session->get_error_message(), 'raw' => []];
        }

        // The portal manages the customer's cards, not this subscription's. Remember
        // which subscription the customer is updating, so the default card they
        // choose there is bound to it even when it was on a different card.
        update_post_meta($subscription_id, self::PORTAL_REQUEST_META, time());

        return [
            'success' => true,
            'type'    => 'stripe_portal',
            'url'     => (string) ($session['url'] ?? ''),
            'message' => __('Redirecting to Stripe customer portal.', 'arraysubs'),
            'raw'     => $session,
        ];
    }

    /**
     * The live subscriptions bound to a Stripe customer.
     *
     * @param string $customer_id Stripe customer ID.
     * @return array<int, int>
     */
    private function findSubscriptionIdsForStripeCustomer(string $customer_id): array
    {
        if (1 !== preg_match('/^cus_[A-Za-z0-9]+$/', $customer_id)) {
            return [];
        }

        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $ids = array_map('intval', (array) $wpdb->get_col(
            $wpdb->prepare(
                "SELECT p.ID
                   FROM {$wpdb->posts} p
                   INNER JOIN {$wpdb->postmeta} cust
                     ON cust.post_id = p.ID AND cust.meta_key = '_gateway_customer_id'
                   INNER JOIN {$wpdb->postmeta} gw
                     ON gw.post_id = p.ID AND gw.meta_key = '_payment_gateway'
                  WHERE p.post_type = 'arraysubs_data'
                    AND p.post_status IN ('arraysubs-active', 'arraysubs-trial', 'arraysubs-on-hold', 'arraysubs-paused')
                    AND cust.meta_value = %s
                    AND gw.meta_value = %s
                  LIMIT 50",
                $customer_id,
                self::GATEWAY_SLUG
            )
        ));

        return array_values(array_filter($ids));
    }

    /**
     * Move the subscriptions that follow a customer's default card to the new default.
     *
     * A changed default payment method is the customer's choice of card for
     * future payments (Stripe billing portal, or My Account "Make default"
     * through Woo Stripe). It moves the subscriptions billed to the previous
     * default, plus the one the customer opened the billing portal from.
     * Subscriptions deliberately on another card stay on it, and a first default
     * (WooCommerce makes a customer's first saved card the default on its own)
     * moves nothing. Only a card Stripe proves is attached to the customer and
     * reusable off-session is bound.
     *
     * @param string $customer_id    Stripe customer ID.
     * @param string $previous_pm_id Default payment method before the change, or ''.
     * @return array{success: bool, message: string}
     */
    private function bindStripeCustomerDefaultPaymentMethod(string $customer_id, string $previous_pm_id): array
    {
        if (1 !== preg_match('/^cus_[A-Za-z0-9]+$/', $customer_id)) {
            return ['success' => true, 'message' => 'No Stripe customer in event'];
        }

        // A Stripe account can serve other stores too; their customers are none
        // of this site's business and must not cost a Stripe request.
        $customer_subscription_ids = $this->findSubscriptionIdsForStripeCustomer($customer_id);
        if ([] === $customer_subscription_ids) {
            return ['success' => true, 'message' => 'No subscriptions for this Stripe customer'];
        }

        // Re-read the customer instead of trusting the event payload, so a late
        // or redelivered event binds the current default, never an older one.
        $customer = $this->stripeRetrieve('customers/' . rawurlencode($customer_id));
        if (is_wp_error($customer)) {
            $error_data = (array) $customer->get_error_data();

            // A customer Stripe no longer has will not appear on a redelivery.
            return [
                'success' => 'resource_missing' === (string) ($error_data['code'] ?? ''),
                'message' => 'Stripe customer could not be retrieved',
            ];
        }

        if (! empty($customer['deleted']) || $customer_id !== $this->extractStripeObjectId($customer['id'] ?? '')) {
            return ['success' => true, 'message' => 'Stripe customer is not available'];
        }

        $invoice_settings = is_array($customer['invoice_settings'] ?? null) ? $customer['invoice_settings'] : [];
        $default_pm_id    = $this->extractStripeObjectId($invoice_settings['default_payment_method'] ?? '');
        if ('' === $default_pm_id || $default_pm_id === $previous_pm_id) {
            return ['success' => true, 'message' => 'Stripe customer default payment method is unchanged'];
        }

        $subscription_ids = '' !== $previous_pm_id
            ? PaymentMetaNormalizer::findSubscriptionIdsByGatewayPaymentMethod($customer_id, $previous_pm_id, self::GATEWAY_SLUG)
            : [];
        $subscription_ids = array_values(array_unique(array_merge(
            array_intersect($subscription_ids, $customer_subscription_ids),
            $this->findSubscriptionIdsWithOpenPortalRequest($customer_id),
            // A subscription whose card is no longer attached cannot be charged
            // at all; it follows whatever card the customer chooses next.
            $this->findSubscriptionIdsWithDetachedCard($customer_id, $customer_subscription_ids)
        )));

        $verified = null;
        $bound    = 0;

        foreach ($subscription_ids as $subscription_id) {
            if (GatewayMetaStore::isDetached($subscription_id)) {
                continue;
            }

            $current_pm_id = (string) get_post_meta($subscription_id, '_gateway_payment_method_id', true);
            if ($default_pm_id === $current_pm_id) {
                delete_post_meta($subscription_id, self::PORTAL_REQUEST_META);
                continue;
            }

            if (null === $verified) {
                $verified = $this->verifyStripePaymentMethodIsReusable($customer_id, $default_pm_id);
            }

            if (is_wp_error($verified)) {
                PaymentLoggingService::logWebhook(
                    self::GATEWAY_SLUG,
                    'warning',
                    sprintf(
                        'Did not bind the new default Stripe payment method %1$s for customer %2$s: %3$s',
                        $default_pm_id,
                        $customer_id,
                        sanitize_key((string) $verified->get_error_code())
                    )
                );

                // Only a provider read failure is worth a redelivery.
                return [
                    'success' => 'renewal_payment_method_verification_failed' !== $verified->get_error_code(),
                    'message' => 'The new default Stripe payment method is not reusable for subscriptions.',
                ];
            }

            $result = $this->bindStripePaymentMethod($subscription_id, $customer_id, $verified, $current_pm_id);
            if (empty($result['success'])) {
                return $result;
            }

            delete_post_meta($subscription_id, self::PORTAL_REQUEST_META);
            ++$bound;
        }

        if ($bound > 0) {
            $this->clearOfficialCustomerCache($customer_id);
        }

        return [
            'success' => true,
            'message' => sprintf('Default Stripe payment method bound to %d subscription(s)', $bound),
        ];
    }

    /**
     * The customer's subscriptions billed to a card Stripe no longer has attached.
     *
     * @param string          $customer_id      Stripe customer ID.
     * @param array<int, int> $subscription_ids The customer's live subscriptions.
     * @return array<int, int>
     */
    private function findSubscriptionIdsWithDetachedCard(string $customer_id, array $subscription_ids): array
    {
        $detached = [];
        $checked  = [];

        foreach ($subscription_ids as $subscription_id) {
            $pm_id = (string) get_post_meta($subscription_id, '_gateway_payment_method_id', true);
            if (! str_starts_with($pm_id, 'pm_')) {
                continue;
            }

            if (! array_key_exists($pm_id, $checked)) {
                $payment_method = $this->stripeRetrieve('payment_methods/' . rawurlencode($pm_id));
                $error_data     = is_wp_error($payment_method) ? (array) $payment_method->get_error_data() : [];

                // Only Stripe's own answer counts: a failed request proves nothing.
                $checked[$pm_id] = is_wp_error($payment_method)
                    ? 'resource_missing' === (string) ($error_data['code'] ?? '')
                    : $customer_id !== $this->extractStripeObjectId($payment_method['customer'] ?? '');
            }

            if ($checked[$pm_id]) {
                $detached[] = $subscription_id;
            }
        }

        return $detached;
    }

    /**
     * The customer's subscriptions whose billing-portal visit is still open.
     *
     * @param string $customer_id Stripe customer ID.
     * @return array<int, int>
     */
    private function findSubscriptionIdsWithOpenPortalRequest(string $customer_id): array
    {
        return array_values(array_filter(
            $this->findSubscriptionIdsForStripeCustomer($customer_id),
            static fn(int $subscription_id): bool => time() - (int) get_post_meta($subscription_id, self::PORTAL_REQUEST_META, true)
                <= self::PORTAL_REQUEST_TTL
        ));
    }

    /**
     * Let Woo Stripe list a card the customer added at Stripe.
     *
     * Woo Stripe caches the customer's card list for a day, so a card added in
     * the billing portal would not appear in My Account until then.
     *
     * @param string $customer_id Stripe customer ID.
     * @return void
     */
    private function clearOfficialCustomerCache(string $customer_id): void
    {
        if (! class_exists('\WC_Stripe_Customer')) {
            return;
        }

        foreach ($this->findSubscriptionIdsForStripeCustomer($customer_id) as $subscription_id) {
            $user_id = absint(get_post_meta($subscription_id, '_customer_id', true));
            if ($user_id <= 0) {
                continue;
            }

            try {
                (new \WC_Stripe_Customer($user_id))->clear_cache();
            } catch (\Throwable $throwable) {
                // A stale card list is cosmetic; the binding is already saved.
            }

            return;
        }
    }

    /**
     * Persist a verified Stripe PaymentMethod as a subscription's renewal card.
     *
     * A new card does not settle anything by itself: an open failed renewal,
     * its failure record, and any queued retry stay as they are, so the Retry
     * Payment actions keep working with the new card.
     *
     * @param int    $subscription_id Subscription ID.
     * @param string $customer_id     Stripe customer the card is attached to.
     * @param array  $verified        Result of verifyStripePaymentMethodIsReusable().
     * @return array{success: bool, message: string}
     */
    private function bindStripePaymentMethod(
        int $subscription_id,
        string $customer_id,
        array $verified,
        string $expected_pm_id
    ): array {
        $payment_method = is_array($verified['payment_method'] ?? null) ? $verified['payment_method'] : [];
        $pm_id          = $this->extractStripeObjectId($payment_method['id'] ?? '');
        $old_data       = $this->getPaymentMethodHookData($subscription_id);
        $display        = $this->stripePaymentMethodDisplayMeta($payment_method, (string) ($verified['type'] ?? ''));

        // Details the new card does not have must not survive from the old one.
        $delete = array_keys(array_filter($display, static fn($value): bool => '' === (string) $value));
        $meta   = array_diff_key($display, array_flip($delete));

        // A mandate belongs to one PaymentMethod: forwarding the old one with
        // the new method makes Stripe reject every renewal.
        if ($pm_id !== $expected_pm_id) {
            $delete[] = '_gateway_mandate_id';
        }

        $meta['_gateway_payment_method_id'] = $pm_id;
        $meta['_gateway_customer_id']       = $customer_id;
        $meta['_gateway_status']            = 'active';
        $meta['_payment_method_updated_at'] = current_time('mysql', true);
        $meta['_payment_method_source']     = 'stripe';

        // Swap only from the card this decision was made on, so a renewal
        // charge or another binding that ran in the meantime wins.
        $expected  = GatewayMetaStore::captureContext($subscription_id);
        $persisted = is_wp_error($expected)
            ? $expected
            : (
                (string) ($expected['_gateway_payment_method_id']['value'] ?? '') === $expected_pm_id
                    ? GatewayMetaStore::compareAndMutate($subscription_id, $expected, $meta, $delete)
                    : new \WP_Error('arraysubs_gateway_meta_context_changed', __('The Stripe binding changed before the update.', 'arraysubs'))
            );
        if (is_wp_error($persisted)) {
            $this->logGatewayMetaFailure($subscription_id, $persisted);

            return [
                'success' => false,
                'message' => 'Stripe payment method metadata could not be persisted.',
            ];
        }

        PaymentLoggingService::logPayment(
            self::GATEWAY_SLUG,
            $subscription_id,
            sprintf(
                /* translators: %s: payment method description, e.g. "Visa ending in 4242" */
                __('Payment method updated by Stripe: %s', 'arraysubs'),
                $this->describeStoredPaymentMethod(
                    (string) ($meta['_payment_method_type'] ?? ''),
                    (string) ($meta['_payment_method_brand'] ?? ''),
                    (string) ($meta['_payment_method_last4'] ?? '')
                )
            )
        );

        $this->doAction('arraysubs_payment_method_updated', $subscription_id, $old_data, $this->getPaymentMethodHookData($subscription_id));

        $this->queueRenewalAttemptWithNewCard($subscription_id);

        return ['success' => true, 'message' => 'Payment method updated'];
    }

    /**
     * Try an overdue unpaid renewal with the card the customer just chose.
     *
     * A renewal that declined for good, or that waits for authentication on
     * the previous card, has no attempt queued. Without one it stays unpaid:
     * the previous card's verification link no longer matches the subscription,
     * and nothing would charge the new card before the grace period ends. A
     * retry already queued is left alone; it uses the new card when it runs.
     *
     * Only an active or trial subscription is charged: on-hold is not billable.
     * An invoice whose payment is still settling (a bank debit, a payment held
     * for review) is never charged a second time.
     *
     * @param int $subscription_id Subscription ID.
     * @return void
     */
    private function queueRenewalAttemptWithNewCard(int $subscription_id): void
    {
        $order_id = absint(get_post_meta($subscription_id, '_pending_renewal_order_id', true));
        $order    = $order_id > 0 ? wc_get_order($order_id) : null;
        $due_raw  = (string) get_post_meta($subscription_id, '_next_payment_date', true);
        $due_at   = '' !== $due_raw ? strtotime($due_raw . ' UTC') : false;

        if (
            ! $order instanceof \WC_Order
            || $order->is_paid()
            || null !== $order->get_date_paid()
            || ! $order->has_status(['pending', 'failed'])
            || ! self::ownsGatewayId((string) $order->get_payment_method())
            || '' !== (string) $order->get_transaction_id()
            || '' !== (string) $order->get_meta('_arraysubs_renewal_settled_at', true)
            || (function_exists('arraysubs_is_awaiting_gateway_settlement') && arraysubs_is_awaiting_gateway_settlement($subscription_id, $order))
            || ! StripeRecurringPaymentPolicy::isAutomaticRenewalOrder($order)
            || false === $due_at
            || $due_at > time()
            || ! in_array(get_post_status($subscription_id), ['arraysubs-active', 'arraysubs-trial'], true)
            || (function_exists('arraysubs_is_waiting_cancellation') && arraysubs_is_waiting_cancellation($subscription_id))
        ) {
            return;
        }

        // An attempt running right now (as_next_scheduled_action() answers true
        // only then) may already have charged the old card; the attempt queued
        // here, a few minutes later, charges the new card if that one ends
        // without a retry.
        $minutes = true === ActionScheduler::getNextScheduledTime(
            ActionScheduler::HOOK_PROCESS_RENEWAL,
            [$subscription_id],
            ActionScheduler::GROUP_RENEWALS
        ) ? 5 : 1;

        // A retry queued later than that waits for the old card's schedule,
        // which a hold can remove first; the new card goes first instead.
        if (! $this->queueRenewalAttempt($subscription_id, $minutes * MINUTE_IN_SECONDS, true)) {
            return;
        }

        PaymentLoggingService::logPayment(
            self::GATEWAY_SLUG,
            $subscription_id,
            sprintf(
                /* translators: 1: renewal order ID, 2: number of minutes. */
                _n(
                    'Renewal order #%1$d is still unpaid, so the new payment method will be charged in about %2$d minute.',
                    'Renewal order #%1$d is still unpaid, so the new payment method will be charged in about %2$d minutes.',
                    $minutes,
                    'arraysubs'
                ),
                $order_id,
                $minutes
            )
        );
    }

    /**
     * Queue one renewal attempt unless one is already waiting.
     *
     * Only an active or trial subscription with auto-renew on is charged
     * automatically. Each attempt first resolves the payment the renewal order
     * already holds, so an extra attempt never charges the cycle twice.
     *
     * @param int  $subscription_id Subscription ID.
     * @param int  $delay           Seconds from now.
     * @param bool $replace_later   Move a pending attempt that is due later to this time.
     * @return bool Whether an attempt was queued.
     */
    private function queueRenewalAttempt(int $subscription_id, int $delay, bool $replace_later = false): bool
    {
        $at      = time() + max(MINUTE_IN_SECONDS, $delay);
        $pending = ActionScheduler::getNextPendingTime(
            ActionScheduler::HOOK_PROCESS_RENEWAL,
            [$subscription_id],
            ActionScheduler::GROUP_RENEWALS
        );

        if (
            ! in_array(get_post_status($subscription_id), ['arraysubs-active', 'arraysubs-trial'], true)
            || (function_exists('arraysubs_is_auto_renew_enabled') && ! arraysubs_is_auto_renew_enabled($subscription_id))
            || (function_exists('arraysubs_is_waiting_cancellation') && arraysubs_is_waiting_cancellation($subscription_id))
            || (null !== $pending && (! $replace_later || $pending <= $at))
        ) {
            return false;
        }

        // scheduleSingle() replaces the pending attempt, if any.
        return (bool) ActionScheduler::scheduleSingle(
            ActionScheduler::HOOK_PROCESS_RENEWAL,
            $at,
            [$subscription_id],
            ActionScheduler::GROUP_RENEWALS
        );
    }

    /**
     * Refresh the card details of the PaymentMethod a subscription already uses.
     *
     * Card-updater events, billing-details edits, and redelivered events name
     * the bound card itself. They change at most its brand, last four digits,
     * or expiry, and never the subscription's renewal or retry state.
     *
     * @param int        $subscription_id Subscription ID.
     * @param string     $pm_id           Bound PaymentMethod ID.
     * @param array|null $payment_method  Signed PaymentMethod payload, when the event carries one.
     * @return array{success: bool, message: string}
     */
    private function refreshBoundStripePaymentMethod(int $subscription_id, string $pm_id, ?array $payment_method = null): array
    {
        if (
            GatewayMetaStore::isDetached($subscription_id)
            || $pm_id !== (string) get_post_meta($subscription_id, '_gateway_payment_method_id', true)
        ) {
            return ['success' => true, 'message' => 'Payment method is not bound to this subscription'];
        }

        if (
            null === $payment_method
            || 'payment_method' !== (string) ($payment_method['object'] ?? '')
            || $pm_id !== $this->extractStripeObjectId($payment_method['id'] ?? '')
        ) {
            $payment_method = $this->stripeRetrieve('payment_methods/' . rawurlencode($pm_id));
            if (is_wp_error($payment_method)) {
                return ['success' => false, 'message' => 'Stripe payment method details could not be retrieved.'];
            }
        }

        $changes = [];
        foreach ($this->stripePaymentMethodDisplayMeta($payment_method) as $meta_key => $value) {
            if ('' !== (string) $value && (string) get_post_meta($subscription_id, $meta_key, true) !== (string) $value) {
                $changes[$meta_key] = $value;
            }
        }

        if ([] === $changes) {
            return ['success' => true, 'message' => 'Bound payment method is unchanged'];
        }

        // `_payment_method_updated_at` is not stamped: it marks a change of
        // card, which the order bridge compares with payment times.
        $old_data = $this->getPaymentMethodHookData($subscription_id);

        // Write only while the card is still the one refreshed; a rebind that
        // ran meanwhile must not receive this card's details.
        $expected  = GatewayMetaStore::captureContext($subscription_id);
        $persisted = is_wp_error($expected)
            ? $expected
            : (
                (string) ($expected['_gateway_payment_method_id']['value'] ?? '') === $pm_id
                    ? GatewayMetaStore::compareAndMutate($subscription_id, $expected, $changes)
                    : new \WP_Error('arraysubs_gateway_meta_context_changed', __('The Stripe binding changed before the update.', 'arraysubs'))
            );
        if (is_wp_error($persisted)) {
            $this->logGatewayMetaFailure($subscription_id, $persisted);

            return [
                'success' => false,
                'message' => 'Stripe payment method metadata could not be persisted.',
            ];
        }

        $display = $this->getGatewayMeta($subscription_id);
        PaymentLoggingService::logPayment(
            self::GATEWAY_SLUG,
            $subscription_id,
            sprintf(
                /* translators: %s: payment method description, e.g. "Visa ending in 4242" */
                __('Payment method details updated by Stripe: %s', 'arraysubs'),
                $this->describeStoredPaymentMethod(
                    (string) $display['payment_method_type'],
                    (string) $display['brand'],
                    (string) $display['last4']
                )
            )
        );

        $this->doAction('arraysubs_payment_method_updated', $subscription_id, $old_data, $this->getPaymentMethodHookData($subscription_id));

        return ['success' => true, 'message' => 'Bound payment method details refreshed'];
    }

    /**
     * Display metadata for one Stripe PaymentMethod.
     *
     * @param array  $payment_method Stripe PaymentMethod (or legacy card/source).
     * @param string $type           Provider type when already resolved.
     * @return array<string, string>
     */
    private function stripePaymentMethodDisplayMeta(array $payment_method, string $type = ''): array
    {
        $type = '' !== $type ? $type : sanitize_key((string) ($payment_method['type'] ?? 'card'));
        $card = is_array($payment_method[$type] ?? null)
            ? $payment_method[$type]
            : (is_array($payment_method['card'] ?? null) ? $payment_method['card'] : $payment_method);

        return [
            '_payment_method_type'         => $type,
            '_payment_method_brand'        => (string) ($card['brand'] ?? ''),
            '_payment_method_last4'        => (string) ($card['last4'] ?? ''),
            '_payment_method_expiry_month' => (string) ($card['exp_month'] ?? ''),
            '_payment_method_expiry_year'  => (string) ($card['exp_year'] ?? ''),
            '_payment_method_wallet'       => (string) ($card['wallet']['type'] ?? ('link' === $type ? 'link' : '')),
        ];
    }

    /**
     * Prove the exact stored Stripe PaymentMethod is safe for this renewal.
     *
     * The provider object, not local metadata, is authoritative for attachment
     * and type. Woo Stripe's own reusable-method contract is authoritative for
     * recurring suitability. A second local read closes the credential-change
     * window opened by the provider retrieve.
     *
     * @param int   $subscription_id Subscription ID.
     * @param array $expected_meta   Credential snapshot selected by the caller.
     * @return array|\WP_Error Verified gateway metadata or a fail-closed error.
     */
    private function verifyAutomaticRenewalPaymentMethod(
        int $subscription_id,
        array $expected_meta
    ) {
        $customer_id       = sanitize_text_field((string) ($expected_meta['customer_id'] ?? ''));
        $payment_method_id = sanitize_text_field((string) ($expected_meta['payment_method_id'] ?? ''));

        $verified = $this->verifyStripePaymentMethodIsReusable($customer_id, $payment_method_id);
        if (is_wp_error($verified)) {
            return $verified;
        }

        $remote_type = (string) $verified['type'];

        $current_meta = $this->getGatewayMeta($subscription_id);
        if (
            ! hash_equals($customer_id, (string) ($current_meta['customer_id'] ?? ''))
            || ! hash_equals($payment_method_id, (string) ($current_meta['payment_method_id'] ?? ''))
        ) {
            return new \WP_Error(
                'renewal_payment_method_binding_changed',
                __('The Stripe renewal payment method changed during verification. No charge was attempted.', 'arraysubs')
            );
        }

        // Provider type is authoritative. Repair a stale legacy label only
        // after the exact customer/credential pair has been re-read unchanged.
        if ($remote_type !== sanitize_key((string) ($current_meta['payment_method_type'] ?? ''))) {
            $persisted = GatewayMetaStore::persist(
                $subscription_id,
                ['_payment_method_type' => $remote_type]
            );
            if (is_wp_error($persisted)) {
                return new \WP_Error(
                    'renewal_payment_method_type_sync_failed',
                    __('The verified Stripe payment-method type could not be saved safely. No charge was attempted.', 'arraysubs')
                );
            }
        }

        $current_meta = $this->getGatewayMeta($subscription_id);
        if (
            ! hash_equals($customer_id, (string) ($current_meta['customer_id'] ?? ''))
            || ! hash_equals($payment_method_id, (string) ($current_meta['payment_method_id'] ?? ''))
            || ! hash_equals($remote_type, sanitize_key((string) ($current_meta['payment_method_type'] ?? '')))
        ) {
            return new \WP_Error(
                'renewal_payment_method_binding_changed',
                __('The Stripe renewal payment method changed during verification. No charge was attempted.', 'arraysubs')
            );
        }

        return $current_meta;
    }

    /**
     * Whether Stripe reports the missing object as present in the other mode.
     *
     * With test keys on a live store (or the reverse) Stripe answers
     * `resource_missing` with "a similar object exists in live mode". That is
     * a store setting to fix, not a card the customer has to replace.
     *
     * @param array $error Stripe error payload of the failed lookup.
     * @return bool
     */
    private function isStripeObjectInOtherMode(array $error): bool
    {
        return false !== stripos((string) ($error['message'] ?? ''), 'similar object exists');
    }

    /**
     * Prove with Stripe that a PaymentMethod is chargeable off-session for a customer.
     *
     * The provider object, not local metadata, is authoritative for attachment
     * and type. Woo Stripe's own reusable-method contract is authoritative for
     * recurring suitability.
     *
     * @param string $customer_id       Stripe customer ID.
     * @param string $payment_method_id PaymentMethod, legacy Source, or legacy card ID.
     * @return array{payment_method: array, type: string}|\WP_Error
     */
    private function verifyStripePaymentMethodIsReusable(string $customer_id, string $payment_method_id)
    {
        if (
            '' === $customer_id
            || ! preg_match('/^(?:pm|src|card)_[A-Za-z0-9_]+$/', $payment_method_id)
        ) {
            return new \WP_Error(
                'renewal_payment_method_binding_invalid',
                __('The stored Stripe renewal payment method is incomplete. No charge was attempted.', 'arraysubs')
            );
        }

        $payment_method = $this->retrieveAutomaticRenewalPaymentMethod(
            $payment_method_id,
            $customer_id
        );
        if (is_wp_error($payment_method)) {
            // Gone from the store's Stripe account: asking again will not bring
            // it back, only a new payment method will.
            $error = $payment_method->get_error_data();
            if (
                is_array($error)
                && 'resource_missing' === (string) ($error['code'] ?? '')
                && ! $this->isStripeObjectInOtherMode($error)
            ) {
                return new \WP_Error(
                    'renewal_payment_method_binding_invalid',
                    __('Stripe no longer has the stored renewal payment method. No charge was attempted.', 'arraysubs')
                );
            }

            return new \WP_Error(
                'renewal_payment_method_verification_failed',
                __('Stripe could not verify the stored renewal payment method. No charge was attempted.', 'arraysubs'),
                ['provider_error' => sanitize_key($payment_method->get_error_code())]
            );
        }

        $remote_id       = $this->extractStripeObjectId($payment_method['id'] ?? '');
        $remote_customer = $this->extractStripeObjectId($payment_method['customer'] ?? '');
        $is_source       = str_starts_with($payment_method_id, 'src_');
        $is_legacy_card  = str_starts_with($payment_method_id, 'card_');
        $remote_type     = $is_legacy_card
            ? 'card'
            : sanitize_key((string) ($payment_method['type'] ?? ''));
        $object_matches  = $is_legacy_card
            ? 'card' === (string) ($payment_method['object'] ?? '')
            : (
                $is_source
                    ? 'source' === (string) ($payment_method['object'] ?? '')
                    : 'payment_method' === (string) ($payment_method['object'] ?? '')
            );
        // Legacy Sources use the same provider `usage=reusable` contract for
        // cards and bank-debit sources (notably SEPA). The official recurring
        // policy below remains the exact type allowlist, so single-use redirect
        // Sources still fail closed.
        $source_reusable = ! $is_source
            || 'reusable' === (string) ($payment_method['usage'] ?? '');

        try {
            $is_reusable = StripeRecurringPaymentPolicy::isReusablePaymentType($remote_type);
        } catch (\Throwable $throwable) {
            $is_reusable = false;
        }

        if (
            ! $object_matches
            || '' === $remote_id
            || ! hash_equals($payment_method_id, $remote_id)
            || '' === $remote_customer
            || ! hash_equals($customer_id, $remote_customer)
            || '' === $remote_type
            || ! $source_reusable
            || ! $is_reusable
        ) {
            return new \WP_Error(
                'renewal_payment_method_binding_invalid',
                __('The stored Stripe payment method is not an exact reusable off-session match for this subscription. No charge was attempted.', 'arraysubs')
            );
        }

        return [
            'payment_method' => $payment_method,
            'type'           => $remote_type,
        ];
    }

    /**
     * Retrieve current PaymentMethods and official legacy reusable Sources.
     *
     * @return array|\WP_Error
     */
    private function retrieveAutomaticRenewalPaymentMethod(
        string $payment_method_id,
        string $customer_id
    )
    {
        if (str_starts_with($payment_method_id, 'card_')) {
            return $this->stripeRetrieve(
                'customers/' . rawurlencode($customer_id)
                . '/sources/' . rawurlencode($payment_method_id)
            );
        }

        if (class_exists('\WC_Stripe_API') && method_exists('\WC_Stripe_API', 'get_payment_method')) {
            try {
                return $this->normalizeStripeResponse(
                    \WC_Stripe_API::get_payment_method($payment_method_id)
                );
            } catch (\Throwable $throwable) {
                return new \WP_Error('stripe_exception', $throwable->getMessage());
            }
        }

        $endpoint = str_starts_with($payment_method_id, 'src_')
            ? 'sources/' . rawurlencode($payment_method_id)
            : 'payment_methods/' . rawurlencode($payment_method_id);

        return $this->stripeRetrieve($endpoint);
    }

    /**
     * Build an absolute, same-site return URL for server-side PI confirmation.
     */
    private function getAutomaticRenewalReturnUrl(\WC_Order $order): string
    {
        $candidates = [];
        $gateway    = StripeRecurringPaymentPolicy::getMainGateway();

        if ($gateway) {
            try {
                $candidates[] = (string) $gateway->get_return_url($order);
            } catch (\Throwable $throwable) {
                // Continue to the exact WooCommerce order fallback.
            }
        }

        try {
            $candidates[] = (string) $order->get_checkout_order_received_url();
        } catch (\Throwable $throwable) {
            // No valid fallback is safer than confirming without a return URL.
        }

        foreach (array_unique(array_filter($candidates)) as $candidate) {
            $candidate = wp_sanitize_redirect(esc_url_raw($candidate, ['http', 'https']));
            $parts     = wp_parse_url($candidate);
            if (
                '' === $candidate
                || ! is_array($parts)
                || ! in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
                || '' === (string) ($parts['host'] ?? '')
            ) {
                continue;
            }

            $candidate = wp_validate_redirect($candidate, '');
            if ('' !== $candidate) {
                return $candidate;
            }
        }

        return '';
    }

    private function getGatewayMeta(int $subscription_id): array
    {
        return [
            'customer_id'         => (string) get_post_meta($subscription_id, '_gateway_customer_id', true),
            'payment_method_id'   => (string) get_post_meta($subscription_id, '_gateway_payment_method_id', true),
            'payment_method_type' => (string) (get_post_meta($subscription_id, '_payment_method_type', true) ?: 'card'),
            'brand'               => (string) get_post_meta($subscription_id, '_payment_method_brand', true),
            'last4'               => (string) get_post_meta($subscription_id, '_payment_method_last4', true),
            'expiry_month'        => (int) get_post_meta($subscription_id, '_payment_method_expiry_month', true),
            'expiry_year'         => (int) get_post_meta($subscription_id, '_payment_method_expiry_year', true),
        ];
    }

    private function getPaymentMethodHookData(int $subscription_id): array
    {
        $meta = $this->getGatewayMeta($subscription_id);

        return [
            'gateway_slug'        => self::GATEWAY_SLUG,
            'customer_id'         => $meta['customer_id'],
            'payment_method_id'   => $meta['payment_method_id'],
            'brand'               => $meta['brand'],
            'last4'               => $meta['last4'],
            'expiry_month'        => $meta['expiry_month'],
            'expiry_year'         => $meta['expiry_year'],
            'payment_method_type' => $meta['payment_method_type'],
        ];
    }
}
