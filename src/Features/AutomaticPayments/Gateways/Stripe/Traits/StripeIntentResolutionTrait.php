<?php

/**
 * Stripe Intent Resolution Trait
 *
 * Split from StripeDelegate.php — verbatim method moves only, no logic changes.
 *
 * @package ArraySubs\Features\AutomaticPayments\Gateways\Stripe\Traits
 */

namespace ArraySubs\Features\AutomaticPayments\Gateways\Stripe\Traits;

defined('ABSPATH') || exit;

use ArraySubs\Supports\GatewayMetaStore;
use ArraySubs\Features\AutomaticPayments\Services\ChargeAttemptGuard;
use ArraySubs\Features\AutomaticPayments\Services\PaymentLoggingService;
use ArraySubs\Features\AutomaticPayments\Services\PaymentMetaNormalizer;

trait StripeIntentResolutionTrait
{
    /**
     * Prove no sibling attempt charged before releasing a terminal PI.
     *
     * @return array|null Paid/pending result, or null only after exhaustive absence proof.
     */
    private function reconcileTerminalIntentBeforeReplacement(
        int $subscription_id,
        \WC_Order $order,
        string $intent_id,
        array $terminal_intent
    ): ?array {
        $verification = $this->searchPaymentIntentsForOrder(
            $subscription_id,
            $order,
            [],
            $terminal_intent
        );

        $this->clearUnresolvedSearchStamp($order, $verification);

        if (! empty($verification['charged'])) {
            $paid_intent    = (array) ($verification['raw'] ?? []);
            $paid_intent_id = $this->extractStripeObjectId($paid_intent['id'] ?? '');
            $charge_id      = $this->extractChargeIdFromIntent($paid_intent);
            $transaction_id = $charge_id ?: $paid_intent_id;

            if (
                'payment_intent' !== (string) ($paid_intent['object'] ?? '')
                || ! str_starts_with($paid_intent_id, 'pi_')
                || 'succeeded' !== (string) ($paid_intent['status'] ?? '')
                || '' === $transaction_id
            ) {
                return $this->buildExistingIntentPendingResult(
                    $order,
                    $intent_id,
                    __('Stripe reconciliation returned invalid paid-intent evidence. No replacement charge was created.', 'arraysubs'),
                    $paid_intent
                );
            }

            $this->storeIntentMeta($order, $paid_intent_id, $charge_id);
            ChargeAttemptGuard::closeAttempt($order, $paid_intent_id);

            if (! $order->is_paid()) {
                $order->add_order_note(sprintf(
                    /* translators: %s: transaction ID. */
                    __('Stripe reconciliation found another successful attempt (%s). Completing without a replacement charge.', 'arraysubs'),
                    $transaction_id
                ));
                if (! $this->completeVerifiedPaymentIntent($subscription_id, $order, $paid_intent, $transaction_id)) {
                    return $this->buildExistingIntentPendingResult(
                        $order,
                        $paid_intent_id,
                        __('The reconciled Stripe payment does not match this renewal exactly. No replacement charge was created.', 'arraysubs'),
                        $paid_intent
                    );
                }
            }

            $persisted = GatewayMetaStore::persist(
                $subscription_id,
                ['_last_gateway_transaction_id' => $transaction_id]
            );
            if (is_wp_error($persisted)) {
                $this->logGatewayMetaFailure($subscription_id, $persisted);
                $this->scheduleGatewayMetaRepair($subscription_id, $order);
            }

            return [
                'success'        => true,
                'status'         => 'paid',
                'transaction_id' => $transaction_id,
                'message'        => __('Renewal was already charged by Stripe; reconciled without re-charging.', 'arraysubs'),
                'raw'            => $paid_intent,
            ];
        }

        if (empty($verification['conclusive'])) {
            $pending_id = $this->extractStripeObjectId($verification['transaction_id'] ?? '');
            $this->queueUnresolvedSearchRecheck($subscription_id, $order);

            return $this->buildExistingIntentPendingResult(
                $order,
                str_starts_with($pending_id, 'pi_') ? $pending_id : $intent_id,
                __('Stripe has not exhaustively ruled out another attempt for this renewal. No replacement charge was created.', 'arraysubs'),
                (array) ($verification['raw'] ?? $terminal_intent)
            );
        }

        return $this->closeCustomerPayPageAttempts(
            $subscription_id,
            $order,
            (array) ($verification['customer_attempts'] ?? [])
        );
    }

    /**
     * Resolve a PaymentIntent already stored on the renewal order instead of
     * creating a new one.
     *
     * @param int       $subscription_id Subscription ID.
     * @param \WC_Order $order           Renewal order.
     * @param string    $intent_id       Stored PaymentIntent id.
     * @param int       $depth           1 while resolving the renewal's own
     *                                   intent after a customer intent was released.
     * @return array|null Result array, or null when the intent is
     *                    conclusively dead and a fresh charge may proceed.
     */
    private function resolveExistingIntent(int $subscription_id, \WC_Order $order, string $intent_id, int $depth = 0): ?array
    {
        $pi = $this->stripeRetrieve('payment_intents/' . rawurlencode($intent_id));

        if (is_wp_error($pi)) {
            // Cannot see the intent — ambiguity is never permission to
            // re-charge. Report pending; the reconcile sweep resolves it.
            $this->markOrderPendingDeadline($order);
            $this->queueUnreadableIntentRecheck($subscription_id, $order, $intent_id);

            return [
                'success'        => true,
                'status'         => 'pending',
                'transaction_id' => $intent_id,
                'message'        => sprintf(
                    /* translators: %s: PaymentIntent id */
                    __('Could not verify existing Stripe PaymentIntent %s. Awaiting reconciliation before any new charge.', 'arraysubs'),
                    $intent_id
                ),
                'raw'            => [],
            ];
        }

        if ('' !== (string) $order->get_meta('_arraysubs_stripe_unreadable_since', true)) {
            $order->delete_meta_data('_arraysubs_stripe_unreadable_since');
            $order->save();
        }

        $remote_intent_id = $this->extractStripeObjectId($pi['id'] ?? '');
        if (
            'payment_intent' !== (string) ($pi['object'] ?? '')
            || ! str_starts_with($remote_intent_id, 'pi_')
            || ! hash_equals($intent_id, $remote_intent_id)
        ) {
            return $this->buildExistingIntentPendingResult(
                $order,
                $intent_id,
                __('Stripe returned an invalid identity for the stored renewal PaymentIntent. No replacement charge was created.', 'arraysubs'),
                $pi
            );
        }

        $status = (string) ($pi['status'] ?? '');

        // Stripe proved this intent ended without moving money, so it no
        // longer keeps the renewal's Pay page closed, whatever comes next.
        if ($this->isProviderProvenTerminalZeroMoneyIntent($pi)) {
            $this->forgetSettlingIntent($order, $intent_id);
        }

        if ('succeeded' === $status) {
            $charge_id      = $this->extractChargeIdFromIntent($pi);
            $transaction_id = $charge_id ?: $intent_id;

            $this->storeIntentMeta($order, $intent_id, $charge_id);
            ChargeAttemptGuard::closeAttempt($order, $intent_id);

            if (! $order->is_paid()) {
                $order->add_order_note(sprintf(
                    /* translators: %s: transaction id */
                    __('Existing Stripe PaymentIntent already succeeded (%s). Completing without a new charge.', 'arraysubs'),
                    $transaction_id
                ));
                if (!$this->completeVerifiedPaymentIntent($subscription_id, $order, $pi, $transaction_id)) {
                    $this->markOrderPendingDeadline($order);

                    return [
                        'success'        => true,
                        'status'         => 'pending',
                        'transaction_id' => $transaction_id,
                        'message'        => __('The stored Stripe payment does not match this renewal exactly.', 'arraysubs'),
                        'raw'            => $pi,
                    ];
                }
            }

            $persisted = GatewayMetaStore::persist($subscription_id, ['_last_gateway_transaction_id' => $transaction_id]);
            if (is_wp_error($persisted)) {
                $this->logGatewayMetaFailure($subscription_id, $persisted);
                $this->scheduleGatewayMetaRepair($subscription_id, $order);
            }

            return [
                'success'        => true,
                'status'         => 'paid',
                'transaction_id' => $transaction_id,
                'message'        => __('Renewal already charged by Stripe; reconciled without re-charging.', 'arraysubs'),
                'raw'            => $pi,
            ];
        }

        if (in_array($status, ['processing', 'requires_capture'], true)) {
            $types = array_map('strval', (array) ($pi['payment_method_types'] ?? []));
            $order->update_meta_data(self::SETTLING_INTENT_META, $intent_id);
            $this->markOrderPendingDeadline($order, max(array_map([$this, 'settlementWindowDays'], $types ?: [''])));

            return [
                'success'        => true,
                'status'         => 'pending',
                'transaction_id' => $intent_id,
                'message'        => 'requires_capture' === $status
                    ? __('Existing Stripe payment is authorized and awaiting capture; no replacement charge was created.', 'arraysubs')
                    : __('Existing Stripe charge is still processing; awaiting confirmation.', 'arraysubs'),
                'raw'            => $pi,
            ];
        }

        // When the customer pays on the Pay page and the stored intent cannot
        // be reused (one waiting for authentication, for example),
        // WooCommerce Stripe starts its own intent and stores it on the order.
        // That payment is the customer's: once it is closed, the renewal
        // resolves the intent its own attempt created.
        if (
            $this->isCustomerPayPageIntent($subscription_id, $order, $pi)
            && (
                $this->isOpenZeroMoneyIntent($pi)
                || ('canceled' === $status && $this->isProviderProvenTerminalZeroMoneyIntent($pi))
            )
        ) {
            if ($depth > 0) {
                return $this->buildExistingIntentPendingResult(
                    $order,
                    $intent_id,
                    __('The existing Stripe payment could not be matched safely to this renewal. No replacement charge was created.', 'arraysubs'),
                    $pi
                );
            }

            return $this->releaseCustomerPayPageIntent($subscription_id, $order, $intent_id, $pi);
        }

        // From the Pay page the customer can start authenticating another card
        // on this renewal's PaymentIntent and leave. That attempt is theirs and
        // published no verification link; cancelled while it holds no money,
        // it is replaced below like any other dead intent.
        if (
            $this->isAuthenticationActionIntent($pi)
            && $this->isAbandonedCustomerAttemptIntent($subscription_id, $order, $intent_id, $pi)
        ) {
            $deferred = $this->deferWhileCustomerIsPaying($subscription_id, $order, $pi, false);
            if (null !== $deferred) {
                return $deferred;
            }

            $pi = $this->cancelAbandonedCustomerAttemptIntent($subscription_id, $order, $intent_id);
            if (null === $pi) {
                return $this->unconfirmedCustomerCancellationResult($subscription_id, $order, $intent_id);
            }

            $status = (string) ($pi['status'] ?? '');
        }

        if ($this->isAuthenticationActionIntent($pi)) {
            $binding = $this->classifyAuthenticationIntentCredentials(
                $subscription_id,
                $order,
                $intent_id,
                $pi
            );

            if ('invalid' === $binding) {
                return $this->buildExistingIntentPendingResult(
                    $order,
                    $intent_id,
                    __('The existing Stripe authentication request could not be matched safely to this renewal. No replacement charge was created.', 'arraysubs'),
                    $pi
                );
            }

            if ('superseded' === $binding) {
                return $this->retireSupersededAuthenticationIntentWhileLocked(
                    $subscription_id,
                    $order,
                    $intent_id
                );
            }

            return $this->handleRequiresActionResult($subscription_id, $order, $pi);
        }

        $retiring_intent_id = (string) $order->get_meta(self::RETIRING_AUTHENTICATION_INTENT_META, true);
        if ('canceled' === $status && '' !== $retiring_intent_id) {
            if (! hash_equals($retiring_intent_id, $intent_id)) {
                return $this->buildExistingIntentPendingResult(
                    $order,
                    $intent_id,
                    __('The Stripe authentication-retirement context changed unexpectedly. No replacement charge was created.', 'arraysubs'),
                    $pi
                );
            }

            if (! $this->isProviderProvenTerminalZeroMoneyIntent($pi)) {
                return $this->buildExistingIntentPendingResult(
                    $order,
                    $intent_id,
                    __('Stripe has not proven that the canceled authentication PaymentIntent has zero received or capturable money. No replacement charge was created.', 'arraysubs'),
                    $pi
                );
            }

            return $this->retireSupersededAuthenticationIntentWhileLocked(
                $subscription_id,
                $order,
                $intent_id
            );
        }

        if (! $this->isProviderProvenTerminalZeroMoneyIntent($pi)) {
            return $this->buildExistingIntentPendingResult(
                $order,
                $intent_id,
                sprintf(
                    /* translators: %s: Stripe PaymentIntent status. */
                    __('Existing Stripe PaymentIntent status "%s" is not a provider-proven terminal zero-money outcome. No replacement charge was created.', 'arraysubs'),
                    $status ?: 'unknown'
                ),
                $pi
            );
        }

        $reconciled = $this->reconcileTerminalIntentBeforeReplacement(
            $subscription_id,
            $order,
            $intent_id,
            $pi
        );
        if (null !== $reconciled) {
            return $reconciled;
        }

        // The exact PI is zero-money terminal and the complete metadata-bound
        // search proved that no sibling attempt charged this renewal. Refresh
        // once more after that potentially long search, then compare-delete
        // only values that still name this exact PI.
        $cleared = $this->clearTerminalIntentForReplacementWhileLocked(
            $subscription_id,
            $order,
            $intent_id
        );
        if (is_wp_error($cleared)) {
            return $this->buildExistingIntentPendingResult(
                $order,
                $intent_id,
                $cleared->get_error_message(),
                $pi
            );
        }

        return null;
    }

    /**
     * Compare-delete the exact terminal PI pointers while the order lock is held.
     *
     * @return true|\WP_Error
     */
    private function clearTerminalIntentForReplacementWhileLocked(
        int $subscription_id,
        \WC_Order $order,
        string $intent_id
    ) {
        if (! $this->refreshLockedRenewalOrder($order)) {
            return new \WP_Error(
                'renewal_terminal_order_reload_failed',
                __('The renewal order could not be refreshed after Stripe reconciliation. No replacement charge was created.', 'arraysubs')
            );
        }

        // A PaymentIntent can briefly require authentication and then finish
        // as a normal terminal decline. Remove only that exact PI's obsolete
        // customer-action publication before minting a replacement; otherwise
        // the next attempt is ambiguous to payment links and email dedupe.
        $action_cleared = $this->clearTerminalFailureActionContext(
            $subscription_id,
            $order,
            $intent_id
        );
        if (is_wp_error($action_cleared)) {
            return $action_cleared;
        }

        if (! $this->refreshLockedRenewalOrder($order)) {
            return new \WP_Error(
                'renewal_terminal_order_action_verify_failed',
                __('The renewal order could not be verified after clearing its obsolete Stripe action. No replacement charge was created.', 'arraysubs')
            );
        }

        $stored_intent_id  = (string) $order->get_meta('_stripe_intent_id', true);
        $pending_intent_id = (string) $order->get_meta('_arraysubs_pending_transaction_id', true);
        $retiring_intent_id = (string) $order->get_meta(
            self::RETIRING_AUTHENTICATION_INTENT_META,
            true
        );
        $attempt_result = ChargeAttemptGuard::attemptResult($order);

        if (
            $order->is_paid()
            || ! hash_equals($intent_id, $stored_intent_id)
            || ('' !== $pending_intent_id && ! hash_equals($intent_id, $pending_intent_id))
            || ('' !== $retiring_intent_id && ! hash_equals($intent_id, $retiring_intent_id))
            || ('' !== $attempt_result && ! hash_equals($intent_id, $attempt_result))
        ) {
            return new \WP_Error(
                'renewal_terminal_context_changed',
                __('The Stripe renewal context changed during reconciliation. No replacement charge was created.', 'arraysubs')
            );
        }

        $order->delete_meta_data_value('_stripe_intent_id', $intent_id);
        if ('' !== $pending_intent_id) {
            $order->delete_meta_data_value('_arraysubs_pending_transaction_id', $intent_id);
        }
        if ('' !== $retiring_intent_id) {
            $order->delete_meta_data_value(self::RETIRING_AUTHENTICATION_INTENT_META, $intent_id);
        }
        $order->save();

        if (! $this->refreshLockedRenewalOrder($order)) {
            return new \WP_Error(
                'renewal_terminal_order_verify_failed',
                __('The renewal order could not be verified after terminal Stripe cleanup. No replacement charge was created.', 'arraysubs')
            );
        }

        if (
            $order->is_paid()
            || '' !== (string) $order->get_meta('_stripe_intent_id', true)
            || '' !== (string) $order->get_meta('_arraysubs_pending_transaction_id', true)
            || '' !== (string) $order->get_meta(self::RETIRING_AUTHENTICATION_INTENT_META, true)
        ) {
            return new \WP_Error(
                'renewal_terminal_context_not_cleared',
                __('The exact terminal Stripe context could not be cleared safely. No replacement charge was created.', 'arraysubs')
            );
        }

        ChargeAttemptGuard::closeAttempt($order, '');
        $this->bumpAttemptSequence($order);

        return true;
    }

    /**
     * Compare-delete one terminal failed PI's customer-action publication.
     *
     * The failed-attempt tuple and canonical PI remain intact for retry,
     * reconciliation, notes, and exact email effects. Only action URLs and
     * pointers that still name this PI are removed.
     *
     * @return true|\WP_Error
     */
    private function clearTerminalFailureActionContext(
        int $subscription_id,
        \WC_Order $order,
        string $intent_id
    ) {
        if (1 !== preg_match('/^pi_[A-Za-z0-9_\-]+$/D', $intent_id)) {
            return new \WP_Error(
                'renewal_terminal_action_intent_invalid',
                __('The terminal Stripe action reference is invalid.', 'arraysubs')
            );
        }

        return PaymentLoggingService::withSubscriptionLock(
            $subscription_id,
            function () use ($subscription_id, $order, $intent_id) {
                $locked_order = wc_get_order($order->get_id());
                if (! $locked_order instanceof \WC_Order) {
                    return new \WP_Error(
                        'renewal_terminal_action_order_missing',
                        __('The terminal Stripe renewal order could not be loaded.', 'arraysubs')
                    );
                }

                try {
                    $locked_order->get_data_store()->read($locked_order);
                    $locked_order->read_meta_data(true);
                } catch (\Throwable $throwable) {
                    return new \WP_Error(
                        'renewal_terminal_action_order_reload_failed',
                        __('The terminal Stripe renewal order could not be refreshed.', 'arraysubs')
                    );
                }

                $order_action = (string) $locked_order->get_meta(
                    '_arraysubs_payment_action_intent_id',
                    true
                );
                clean_post_cache($subscription_id);
                wp_cache_delete($subscription_id, 'post_meta');
                $subscription_action = (string) get_post_meta(
                    $subscription_id,
                    '_arraysubs_payment_action_intent_id',
                    true
                );

                if (
                    $locked_order->is_paid()
                    || 'yes' !== (string) $locked_order->get_meta('_is_renewal_order', true)
                    || self::GATEWAY_SLUG !== (string) $locked_order->get_payment_method()
                    || ! in_array(
                        $subscription_id,
                        PaymentMetaNormalizer::findSubscriptionIdsForOrder($locked_order->get_id()),
                        true
                    )
                    || ! hash_equals(
                        $intent_id,
                        (string) $locked_order->get_meta('_stripe_intent_id', true)
                    )
                    || ! hash_equals($intent_id, ChargeAttemptGuard::attemptResult($locked_order))
                    || ('' !== $order_action && ! hash_equals($intent_id, $order_action))
                    || ('' !== $subscription_action && ! hash_equals($intent_id, $subscription_action))
                ) {
                    return new \WP_Error(
                        'renewal_terminal_action_context_changed',
                        __('The terminal Stripe action context changed during cleanup.', 'arraysubs')
                    );
                }

                if ('' === $order_action && '' === $subscription_action) {
                    return true;
                }

                if (hash_equals($intent_id, $order_action)) {
                    $claim_key = $this->requiresActionClaimKey(
                        $subscription_id,
                        $locked_order->get_id(),
                        $intent_id
                    );
                    $outbox = $this->normalizeRequiresActionOutbox(
                        $locked_order->get_meta(self::REQUIRES_ACTION_NOTICE_META, true),
                        $claim_key
                    );
                    if (is_array($outbox[$claim_key] ?? null)) {
                        $outbox[$claim_key] = array_merge(
                            $outbox[$claim_key],
                            [
                                'status'     => 'suppressed',
                                'intent_id'  => $intent_id,
                                'updated_at' => current_time('mysql', true),
                            ]
                        );
                        $locked_order->update_meta_data(
                            self::REQUIRES_ACTION_NOTICE_META,
                            $this->limitRequiresActionOutbox($outbox)
                        );
                    }

                    foreach (
                        [
                            '_arraysubs_payment_action_url',
                            '_arraysubs_payment_action_intent_id',
                            '_arraysubs_payment_action_required_at',
                        ] as $meta_key
                    ) {
                        $locked_order->delete_meta_data($meta_key);
                    }
                    $locked_order->save();
                }

                if (hash_equals($intent_id, $subscription_action)) {
                    delete_post_meta($subscription_id, '_arraysubs_payment_action_url');
                    delete_post_meta($subscription_id, '_arraysubs_payment_action_intent_id');
                    delete_post_meta($subscription_id, '_arraysubs_payment_action_required_at');
                }

                $verified_order = wc_get_order($locked_order->get_id());
                if ($verified_order instanceof \WC_Order) {
                    $verified_order->read_meta_data(true);
                }
                clean_post_cache($subscription_id);
                wp_cache_delete($subscription_id, 'post_meta');

                if (
                    ! $verified_order instanceof \WC_Order
                    || $intent_id === (string) $verified_order->get_meta(
                        '_arraysubs_payment_action_intent_id',
                        true
                    )
                    || $intent_id === (string) get_post_meta(
                        $subscription_id,
                        '_arraysubs_payment_action_intent_id',
                        true
                    )
                ) {
                    return new \WP_Error(
                        'renewal_terminal_action_cleanup_failed',
                        __('The terminal Stripe action context could not be cleared.', 'arraysubs')
                    );
                }

                return true;
            }
        );
    }

    /**
     * Whether an unpaid PaymentIntent is the customer-authentication state
     * handled by the renewal verification flow.
     *
     * @param array<string, mixed> $intent PaymentIntent payload.
     * @return bool
     */
    private function isAuthenticationActionIntent(array $intent): bool
    {
        $status = (string) ($intent['status'] ?? '');

        return in_array($status, ['requires_action', 'requires_confirmation'], true)
            || (
                'requires_payment_method' === $status
                && $this->isAuthenticationRequiredPaymentIntent($intent)
            );
    }

    /**
     * Whether Stripe has conclusively proven a replaceable zero-money outcome.
     *
     * Unknown statuses and incomplete payloads fail closed. A
     * requires_payment_method intent is replaceable only after a provider
     * confirmation error; a pristine/unconfirmed intent remains reusable and
     * must stay bound. Both received and capturable amounts must be present and
     * zero so neither a captured charge nor an uncaptured authorization can be
     * replaced.
     *
     * @param array<string, mixed> $intent PaymentIntent payload.
     */
    private function isProviderProvenTerminalZeroMoneyIntent(array $intent): bool
    {
        if ('payment_intent' !== (string) ($intent['object'] ?? '')) {
            return false;
        }

        $status = (string) ($intent['status'] ?? '');
        if (! in_array($status, ['canceled', 'requires_payment_method'], true)) {
            return false;
        }

        if (
            ! array_key_exists('amount_received', $intent)
            || ! array_key_exists('amount_capturable', $intent)
            || 0 !== (int) $intent['amount_received']
            || 0 !== (int) $intent['amount_capturable']
        ) {
            return false;
        }

        if ('requires_payment_method' === $status) {
            $last_error = is_array($intent['last_payment_error'] ?? null)
                ? $intent['last_payment_error']
                : [];
            $has_provider_failure = '' !== sanitize_key((string) ($last_error['code'] ?? ''))
                || '' !== sanitize_key((string) ($last_error['decline_code'] ?? ''))
                || '' !== sanitize_key((string) ($last_error['type'] ?? ''));

            if (! $has_provider_failure || $this->isAuthenticationRequiredPaymentIntent($intent)) {
                return false;
            }
        }

        $charges = is_array($intent['charges']['data'] ?? null)
            ? $intent['charges']['data']
            : [];
        foreach ($charges as $charge) {
            if (
                is_array($charge)
                && (
                    ! empty($charge['paid'])
                    || 'succeeded' === (string) ($charge['status'] ?? '')
                    || (int) ($charge['amount_captured'] ?? 0) > 0
                )
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Classify the exact stored authentication intent against the current
     * canonical Stripe customer/payment-method binding.
     *
     * The renewal order carries the credential snapshot used to create the
     * PaymentIntent. Provider credentials must match that snapshot before a
     * difference from the subscription's current binding can be trusted.
     *
     * @param int                  $subscription_id Subscription ID.
     * @param \WC_Order            $order           Renewal order.
     * @param string               $intent_id       Stored PaymentIntent ID.
     * @param array<string, mixed> $intent          Retrieved PaymentIntent.
     * @return string current, superseded, or invalid.
     */
    private function classifyAuthenticationIntentCredentials(
        int $subscription_id,
        \WC_Order $order,
        string $intent_id,
        array $intent
    ): string {
        if (! $this->isExactRenewalAuthenticationIntent($subscription_id, $order, $intent_id, $intent)) {
            return 'invalid';
        }

        $attempt_customer = (string) $order->get_meta('_gateway_customer_id', true);
        $attempt_method   = (string) $order->get_meta('_gateway_payment_method_id', true);
        $remote_customer  = $this->extractStripeObjectId($intent['customer'] ?? '');
        $remote_method    = $this->extractPaymentIntentMethodId($intent);
        $current_customer = (string) get_post_meta($subscription_id, '_gateway_customer_id', true);
        $current_method   = (string) get_post_meta($subscription_id, '_gateway_payment_method_id', true);

        if (
            '' === $attempt_customer
            || '' === $attempt_method
            || '' === $remote_customer
            || '' === $remote_method
            || '' === $current_customer
            || '' === $current_method
            || ! hash_equals($attempt_customer, $remote_customer)
            || ! hash_equals($attempt_method, $remote_method)
        ) {
            return 'invalid';
        }

        return hash_equals($attempt_customer, $current_customer)
            && hash_equals($attempt_method, $current_method)
                ? 'current'
                : 'superseded';
    }

    /**
     * Ask again later when Stripe could not show the renewal's stored intent.
     *
     * The reconcile sweep does not revisit a failed renewal order, so nothing
     * else would try the renewal again. Each attempt resolves this intent
     * before any new charge. After a day of failed reads the grace period
     * takes over as usual.
     *
     * @param int       $subscription_id Subscription ID.
     * @param \WC_Order $order           Renewal order.
     * @param string    $intent_id       Stored PaymentIntent ID.
     * @return void
     */
    private function queueUnreadableIntentRecheck(int $subscription_id, \WC_Order $order, string $intent_id): void
    {
        $since = (int) $order->get_meta('_arraysubs_stripe_unreadable_since', true);
        if ($since <= 0) {
            $since = time();
            $order->update_meta_data('_arraysubs_stripe_unreadable_since', (string) $since);
            $order->save();
        }

        if (time() - $since >= DAY_IN_SECONDS || ! $this->queueRenewalAttempt($subscription_id, HOUR_IN_SECONDS)) {
            return;
        }

        PaymentLoggingService::logPaymentOnce(
            self::GATEWAY_SLUG,
            $subscription_id,
            sprintf(
                /* translators: 1: Stripe PaymentIntent ID, 2: renewal order ID. */
                __('Stripe could not show the earlier payment %1$s for renewal order #%2$d, so no new charge was made. ArraySubs checks again every hour for a day.', 'arraysubs'),
                $intent_id,
                $order->get_id()
            ),
            sprintf('unreadable_intent_recheck|order:%d|since:%d', $order->get_id(), $since),
            'warning'
        );
    }

    /**
     * Search Stripe again in an hour, for a day, when the order-scoped search
     * could not rule out another payment for the renewal (a failed or
     * incomplete list request). Without it a first attempt, which has no retry
     * of its own yet, would wait for the deadline and never charge the cycle.
     * A retry already queued runs the same search. After a day no more
     * rechecks are queued: the renewal waits for its payment deadline, and the
     * reconcile sweep then closes it as unconfirmed.
     *
     * @param int       $subscription_id Subscription ID.
     * @param \WC_Order $order           Renewal order.
     * @return void
     */
    private function queueUnresolvedSearchRecheck(int $subscription_id, \WC_Order $order): void
    {
        $since = (int) $order->get_meta('_arraysubs_stripe_search_unresolved_since', true);
        if ($since <= 0) {
            $since = time();
            $order->update_meta_data('_arraysubs_stripe_search_unresolved_since', (string) $since);
            $order->save();
        }

        if (time() - $since >= DAY_IN_SECONDS || ! $this->queueRenewalAttempt($subscription_id, HOUR_IN_SECONDS)) {
            return;
        }

        PaymentLoggingService::logPaymentOnce(
            self::GATEWAY_SLUG,
            $subscription_id,
            sprintf(
                /* translators: %d: renewal order ID. */
                __('Stripe could not rule out another payment for renewal order #%d, so no new charge was made. ArraySubs checks again every hour for a day.', 'arraysubs'),
                $order->get_id()
            ),
            sprintf('unresolved_search_recheck|order:%d|since:%d', $order->get_id(), $since),
            'warning'
        );
    }

    /**
     * Forget an unresolved order-scoped search once a search has answered.
     *
     * @param \WC_Order            $order        Renewal order.
     * @param array<string, mixed> $verification Search result.
     * @return void
     */
    private function clearUnresolvedSearchStamp(\WC_Order $order, array $verification): void
    {
        if (
            (! empty($verification['charged']) || ! empty($verification['conclusive']))
            && '' !== (string) $order->get_meta('_arraysubs_stripe_search_unresolved_since', true)
        ) {
            $order->delete_meta_data('_arraysubs_stripe_search_unresolved_since');
            $order->save();
        }
    }

    /**
     * Whether the renewal's PaymentIntent holds the customer's own abandoned
     * Pay-page attempt with another card.
     *
     * The renewal attempt created this intent for the card in the order's
     * attempt snapshot. WooCommerce Stripe reuses it when the customer pays
     * on the Pay page; a different card on it, with no verification link
     * published, is that customer attempt.
     *
     * @param int                  $subscription_id Subscription ID.
     * @param \WC_Order            $order           Renewal order.
     * @param string               $intent_id       Stored PaymentIntent ID.
     * @param array<string, mixed> $intent          Retrieved PaymentIntent.
     * @return bool
     */
    private function isAbandonedCustomerAttemptIntent(
        int $subscription_id,
        \WC_Order $order,
        string $intent_id,
        array $intent
    ): bool {
        $metadata   = is_array($intent['metadata'] ?? null) ? $intent['metadata'] : [];
        $attempt_pm = (string) $order->get_meta('_gateway_payment_method_id', true);
        $remote_pm  = $this->extractPaymentIntentMethodId($intent);
        $linked_ids = PaymentMetaNormalizer::findSubscriptionIdsForOrder($order->get_id());
        sort($linked_ids, SORT_NUMERIC);

        return '' === (string) $order->get_meta('_arraysubs_payment_action_intent_id', true)
            && '' === (string) $order->get_meta(self::RETIRING_AUTHENTICATION_INTENT_META, true)
            && str_starts_with($attempt_pm, 'pm_')
            && '' !== $remote_pm
            && ! hash_equals($attempt_pm, $remote_pm)
            && $intent_id === (string) ($intent['id'] ?? '')
            && ! $order->is_paid()
            && 'yes' === (string) $order->get_meta('_is_renewal_order', true)
            && self::GATEWAY_SLUG === (string) $order->get_payment_method()
            && hash_equals($intent_id, (string) $order->get_meta('_stripe_intent_id', true))
            && hash_equals($intent_id, ChargeAttemptGuard::attemptResult($order))
            && [$subscription_id] === $linked_ids
            && in_array(strtolower((string) ($metadata['renewal'] ?? '')), ['1', 'true', 'yes'], true)
            && $order->get_id() === absint($metadata['order_id'] ?? 0)
            && $subscription_id === absint($metadata['subscription_id'] ?? 0)
            && 0 === (int) ($intent['amount_received'] ?? -1)
            && 0 === (int) ($intent['amount_capturable'] ?? -1);
    }

    /**
     * Cancel the customer's abandoned attempt and return the intent as Stripe
     * reports it afterwards.
     *
     * @param int       $subscription_id Subscription ID.
     * @param \WC_Order $order           Renewal order.
     * @param string    $intent_id       PaymentIntent to cancel.
     * @return array<string, mixed>|null The cancelled zero-money intent, or null.
     */
    private function cancelAbandonedCustomerAttemptIntent(int $subscription_id, \WC_Order $order, string $intent_id): ?array
    {
        $this->stripeRequest(
            ['cancellation_reason' => 'abandoned'],
            'payment_intents/' . rawurlencode($intent_id) . '/cancel',
            'POST'
        );

        // A cancellation response can be lost after Stripe commits it, or the
        // customer can finish at the last moment: only the read-back decides.
        $cancelled = $this->stripeRetrieve('payment_intents/' . rawurlencode($intent_id));
        if (
            is_wp_error($cancelled)
            || 'canceled' !== (string) ($cancelled['status'] ?? '')
            || ! $this->isProviderProvenTerminalZeroMoneyIntent($cancelled)
        ) {
            return null;
        }

        PaymentLoggingService::logPaymentOnce(
            self::GATEWAY_SLUG,
            $subscription_id,
            sprintf(
                /* translators: 1: Stripe PaymentIntent ID, 2: renewal order ID. */
                __('Cancelled the unfinished Stripe payment %1$s that the customer started for renewal order #%2$d, so the renewal can be charged to the payment method on file.', 'arraysubs'),
                $intent_id,
                $order->get_id()
            ),
            sprintf('abandoned_customer_attempt|order:%d|intent:%s', $order->get_id(), $intent_id)
        );

        return $cancelled;
    }

    /**
     * Whether a PaymentIntent is the customer's own Pay-page payment for this
     * renewal, created by WooCommerce Stripe rather than a renewal attempt.
     *
     * ArraySubs marks its renewal intents with the subscription. WooCommerce
     * Stripe marks its own with the order number and the site.
     *
     * @param int                  $subscription_id Subscription ID.
     * @param \WC_Order            $order           Renewal order.
     * @param array<string, mixed> $intent          Retrieved PaymentIntent.
     * @return bool
     */
    private function isCustomerPayPageIntent(int $subscription_id, \WC_Order $order, array $intent): bool
    {
        $metadata = is_array($intent['metadata'] ?? null) ? $intent['metadata'] : [];
        $customer = $this->extractStripeObjectId($intent['customer'] ?? '');

        if (
            'payment_intent' !== (string) ($intent['object'] ?? '')
            || 1 !== preg_match('/^pi_[A-Za-z0-9_\-]+$/D', $this->extractStripeObjectId($intent['id'] ?? ''))
            || '' !== (string) ($metadata['subscription_id'] ?? '')
            || '' !== (string) ($metadata['renewal'] ?? '')
            || (string) $order->get_order_number() !== (string) ($metadata['order_id'] ?? '')
            || ! arraysubs_is_this_site_url((string) ($metadata['site_url'] ?? ''))
            || '' === $customer
            || ! in_array($customer, [
                (string) $order->get_meta('_gateway_customer_id', true),
                (string) $order->get_meta('_stripe_customer_id', true),
                (string) get_post_meta($subscription_id, '_gateway_customer_id', true),
            ], true)
            || ! hash_equals(strtolower($order->get_currency()), strtolower((string) ($intent['currency'] ?? '')))
            || $order->is_paid()
            || 'yes' !== (string) $order->get_meta('_is_renewal_order', true)
            || self::GATEWAY_SLUG !== (string) $order->get_payment_method()
        ) {
            return false;
        }

        $linked_ids = PaymentMetaNormalizer::findSubscriptionIdsForOrder($order->get_id());
        sort($linked_ids, SORT_NUMERIC);

        return [$subscription_id] === $linked_ids;
    }

    /**
     * Whether an intent is unfinished and holds no money, so it could still
     * be confirmed.
     *
     * @param array<string, mixed> $intent PaymentIntent payload.
     * @return bool
     */
    private function isOpenZeroMoneyIntent(array $intent): bool
    {
        return in_array((string) ($intent['status'] ?? ''), ['requires_payment_method', 'requires_confirmation', 'requires_action'], true)
            && array_key_exists('amount_received', $intent)
            && array_key_exists('amount_capturable', $intent)
            && 0 === (int) $intent['amount_received']
            && 0 === (int) $intent['amount_capturable'];
    }

    /**
     * Leave the customer's own Pay-page payment alone while they may still be
     * finishing it.
     *
     * The customer was last active at the latest of: their last Pay-page
     * submission, the first sighting of their attempt on this intent with
     * this card, and, for an intent their Pay-page payment created, its
     * creation.
     *
     * @param int                  $subscription_id  Subscription ID.
     * @param \WC_Order            $order            Renewal order.
     * @param array<string, mixed> $intent           The customer's PaymentIntent.
     * @param bool                 $customer_created Whether the Pay-page payment created the intent.
     * @return array|null Pending result after queueing a later attempt, or
     *                    null once the payment counts as abandoned.
     */
    private function deferWhileCustomerIsPaying(int $subscription_id, \WC_Order $order, array $intent, bool $customer_created): ?array
    {
        $intent_id = $this->extractStripeObjectId($intent['id'] ?? '');
        $active_at = max(
            (int) $order->get_meta(self::CUSTOMER_PAY_STARTED_META, true),
            $this->customerAttemptSeenAt($order, $intent_id, $this->extractPaymentIntentMethodId($intent)),
            $customer_created ? (int) ($intent['created'] ?? 0) : 0
        );
        if ($active_at <= time() - self::CUSTOMER_ATTEMPT_GRACE) {
            return null;
        }

        $queued = $this->queueRenewalAttempt($subscription_id, $active_at + self::CUSTOMER_ATTEMPT_GRACE - time())
            || null !== \ArraySubs\Supports\ActionScheduler::getNextPendingTime(
                \ArraySubs\Supports\ActionScheduler::HOOK_PROCESS_RENEWAL,
                [$subscription_id],
                \ArraySubs\Supports\ActionScheduler::GROUP_RENEWALS
            );

        if (! $queued) {
            PaymentLoggingService::logPaymentOnce(
                self::GATEWAY_SLUG,
                $subscription_id,
                sprintf(
                    /* translators: %d: renewal order ID. */
                    __('The customer started paying renewal order #%d on the Pay page in the last 30 minutes, so no charge was made. No later automatic attempt could be scheduled.', 'arraysubs'),
                    $order->get_id()
                ),
                sprintf('customer_paying_not_requeued|order:%d|at:%d', $order->get_id(), $active_at),
                'warning'
            );
        }

        return [
            'success'        => true,
            'status'         => 'pending',
            'transaction_id' => $intent_id,
            'message'        => $queued
                ? __('The customer started paying this renewal on the Pay page in the last 30 minutes. No charge was made; the renewal is checked again later.', 'arraysubs')
                : __('The customer started paying this renewal on the Pay page in the last 30 minutes. No charge was made.', 'arraysubs'),
            'raw'            => $intent,
        ];
    }

    /**
     * Close the customer's own Pay-page payment stored on the renewal order
     * and hand the renewal back to the intent its own attempt created.
     *
     * @param int                  $subscription_id Subscription ID.
     * @param \WC_Order            $order           Renewal order.
     * @param string               $intent_id       Stored customer PaymentIntent ID.
     * @param array<string, mixed> $intent          Retrieved customer PaymentIntent.
     * @return array|null Result array, or null when a fresh charge may proceed.
     */
    private function releaseCustomerPayPageIntent(int $subscription_id, \WC_Order $order, string $intent_id, array $intent): ?array
    {
        if ('canceled' !== (string) ($intent['status'] ?? '')) {
            $deferred = $this->deferWhileCustomerIsPaying($subscription_id, $order, $intent, true);
            if (null !== $deferred) {
                return $deferred;
            }

            $intent = $this->cancelAbandonedCustomerAttemptIntent($subscription_id, $order, $intent_id);
            if (null === $intent) {
                return $this->unconfirmedCustomerCancellationResult($subscription_id, $order, $intent_id);
            }
        }

        if (
            ! $this->refreshLockedRenewalOrder($order)
            || $order->is_paid()
            || ! hash_equals($intent_id, (string) $order->get_meta('_stripe_intent_id', true))
        ) {
            // WooCommerce Stripe stores a new intent when the customer pays
            // again, so look again once that payment had time to finish.
            $this->queueRenewalAttempt($subscription_id, self::CUSTOMER_ATTEMPT_GRACE);

            return $this->buildExistingIntentPendingResult(
                $order,
                $intent_id,
                __('The Stripe renewal context changed during reconciliation. No replacement charge was created.', 'arraysubs'),
                $intent
            );
        }

        // The pre-retry check stores the customer's intent as the pending
        // transaction too; both pointers go back to the renewal's own intent.
        $attempt_intent_id = ChargeAttemptGuard::attemptResult($order);
        if (1 === preg_match('/^pi_[A-Za-z0-9_\-]+$/D', $attempt_intent_id) && ! hash_equals($intent_id, $attempt_intent_id)) {
            $order->update_meta_data('_stripe_intent_id', $attempt_intent_id);
            if (hash_equals($intent_id, (string) $order->get_meta('_arraysubs_pending_transaction_id', true))) {
                $order->update_meta_data('_arraysubs_pending_transaction_id', $attempt_intent_id);
            }
            $order->save();

            return $this->resolveExistingIntent($subscription_id, $order, $attempt_intent_id, 1);
        }

        // No renewal attempt has charged this order yet. The order-scoped
        // search has to rule out every other payment first; until it has, the
        // customer's intent stays stored and the search runs again hourly.
        $reconciled = $this->reconcileTerminalIntentBeforeReplacement($subscription_id, $order, $intent_id, $intent);
        if (null !== $reconciled) {
            return $reconciled;
        }

        if (
            ! $this->refreshLockedRenewalOrder($order)
            || $order->is_paid()
            || ! hash_equals($intent_id, (string) $order->get_meta('_stripe_intent_id', true))
        ) {
            $this->queueRenewalAttempt($subscription_id, self::CUSTOMER_ATTEMPT_GRACE);

            return $this->buildExistingIntentPendingResult(
                $order,
                $intent_id,
                __('The Stripe renewal context changed during reconciliation. No replacement charge was created.', 'arraysubs'),
                $intent
            );
        }

        $order->delete_meta_data_value('_stripe_intent_id', $intent_id);
        if (hash_equals($intent_id, (string) $order->get_meta('_arraysubs_pending_transaction_id', true))) {
            $order->delete_meta_data_value('_arraysubs_pending_transaction_id', $intent_id);
        }
        $order->save();

        return null;
    }

    /**
     * Close the customer's other unfinished Pay-page payments for the renewal
     * before a replacement charge, so none of them can still collect.
     *
     * @param int                              $subscription_id Subscription ID.
     * @param \WC_Order                        $order           Renewal order.
     * @param array<int, array<string, mixed>> $attempts        Open zero-money customer intents.
     * @return array|null Pending result, or null when none is left open.
     */
    private function closeCustomerPayPageAttempts(int $subscription_id, \WC_Order $order, array $attempts): ?array
    {
        foreach ($attempts as $attempt) {
            $deferred = $this->deferWhileCustomerIsPaying($subscription_id, $order, $attempt, true);
            if (null !== $deferred) {
                return $deferred;
            }

            $attempt_id = $this->extractStripeObjectId($attempt['id'] ?? '');
            if (null === $this->cancelAbandonedCustomerAttemptIntent($subscription_id, $order, $attempt_id)) {
                return $this->unconfirmedCustomerCancellationResult($subscription_id, $order, $attempt_id);
            }
        }

        return null;
    }

    /**
     * Stripe did not confirm that the customer's unfinished payment is
     * closed: no replacement charge now, and look again in an hour, for a day
     * per payment. After that the renewal waits for its payment deadline, and
     * the reconcile sweep then closes it as unconfirmed.
     *
     * @param int       $subscription_id Subscription ID.
     * @param \WC_Order $order           Renewal order.
     * @param string    $intent_id       The customer's PaymentIntent.
     * @return array
     */
    private function unconfirmedCustomerCancellationResult(int $subscription_id, \WC_Order $order, string $intent_id): array
    {
        $stamp = explode('|', (string) $order->get_meta('_arraysubs_stripe_cancel_unconfirmed', true));
        $since = ($stamp[0] ?? '') === $intent_id ? (int) ($stamp[1] ?? 0) : 0;
        if ($since <= 0) {
            $since = time();
            $order->update_meta_data('_arraysubs_stripe_cancel_unconfirmed', $intent_id . '|' . $since);
            $order->save();
        }

        if (time() - $since < DAY_IN_SECONDS) {
            $this->queueRenewalAttempt($subscription_id, HOUR_IN_SECONDS);
        }

        return $this->buildExistingIntentPendingResult(
            $order,
            $intent_id,
            __('Stripe has not confirmed cancellation of the unfinished payment the customer started for this renewal. No replacement charge was created.', 'arraysubs')
        );
    }

    /**
     * Prove the immutable provider/local scope before mutating an old PI.
     *
     * @param int                  $subscription_id Subscription ID.
     * @param \WC_Order            $order           Renewal order.
     * @param string               $intent_id       Expected PaymentIntent ID.
     * @param array<string, mixed> $intent          Retrieved PaymentIntent.
     * @return bool
     */
    private function isExactRenewalAuthenticationIntent(
        int $subscription_id,
        \WC_Order $order,
        string $intent_id,
        array $intent
    ): bool {
        $metadata           = is_array($intent['metadata'] ?? null) ? $intent['metadata'] : [];
        $linked_ids         = PaymentMetaNormalizer::findSubscriptionIdsForOrder($order->get_id());
        $action_intent_id   = (string) $order->get_meta('_arraysubs_payment_action_intent_id', true);
        $retiring_intent_id = (string) $order->get_meta(self::RETIRING_AUTHENTICATION_INTENT_META, true);
        sort($linked_ids, SORT_NUMERIC);

        return 1 === preg_match('/^pi_[A-Za-z0-9_\-]+$/', $intent_id)
            && $intent_id === (string) ($intent['id'] ?? '')
            && 'payment_intent' === (string) ($intent['object'] ?? '')
            && ! $order->is_paid()
            && 'yes' === (string) $order->get_meta('_is_renewal_order', true)
            && self::GATEWAY_SLUG === (string) $order->get_payment_method()
            && ChargeAttemptGuard::hasOpenAttempt($order)
            && self::GATEWAY_SLUG === (string) $order->get_meta(ChargeAttemptGuard::META_ATTEMPT_GATEWAY, true)
            && hash_equals($intent_id, (string) $order->get_meta('_stripe_intent_id', true))
            && ('' === $retiring_intent_id || hash_equals($intent_id, $retiring_intent_id))
            && (
                hash_equals($intent_id, $action_intent_id)
                || hash_equals($intent_id, $retiring_intent_id)
            )
            && hash_equals($intent_id, ChargeAttemptGuard::attemptResult($order))
            && [$subscription_id] === $linked_ids
            && in_array(strtolower((string) ($metadata['renewal'] ?? '')), ['1', 'true', 'yes'], true)
            && $order->get_id() === absint($metadata['order_id'] ?? 0)
            && $subscription_id === absint($metadata['subscription_id'] ?? 0)
            && arraysubs_is_this_site_url((string) ($metadata['site_url'] ?? ''))
            && self::toSmallestUnit((float) $order->get_total(), $order->get_currency()) === (int) ($intent['amount'] ?? -1)
            && hash_equals(strtolower($order->get_currency()), strtolower((string) ($intent['currency'] ?? '')));
    }

    /**
     * Cancel a credential-superseded authentication PI and retire only its
     * exact local pointers while processRenewalPayment() owns the order mutex.
     * Unknown provider state is never permission to create a replacement.
     *
     * @param int       $subscription_id Subscription ID.
     * @param \WC_Order $order           Renewal order.
     * @param string    $intent_id       Superseded PaymentIntent ID.
     * @return array|null Pending result, or null after conclusive cancellation.
     */
    private function retireSupersededAuthenticationIntentWhileLocked(
        int $subscription_id,
        \WC_Order $order,
        string $intent_id
    ): ?array {
            $locked_order = wc_get_order($order->get_id());
            if (! $locked_order instanceof \WC_Order) {
                return $this->buildExistingIntentPendingResult(
                    $order,
                    $intent_id,
                    __('The renewal order could not be refreshed while resolving its old Stripe authentication request.', 'arraysubs')
                );
            }

            try {
                $locked_order->get_data_store()->read($locked_order);
                $locked_order->read_meta_data(true);
            } catch (\Throwable $throwable) {
                return $this->buildExistingIntentPendingResult(
                    $order,
                    $intent_id,
                    __('The renewal order could not be refreshed while resolving its old Stripe authentication request.', 'arraysubs')
                );
            }

            $remote_intent = $this->stripeRetrieve('payment_intents/' . rawurlencode($intent_id));
            if (is_wp_error($remote_intent)) {
                return $this->buildExistingIntentPendingResult(
                    $locked_order,
                    $intent_id,
                    __('Stripe could not verify the old authentication request. No replacement charge was created.', 'arraysubs')
                );
            }

            $binding = $this->classifyAuthenticationIntentCredentials(
                $subscription_id,
                $locked_order,
                $intent_id,
                $remote_intent
            );

            if ('current' === $binding && $this->isAuthenticationActionIntent($remote_intent)) {
                return $this->handleRequiresActionResult($subscription_id, $locked_order, $remote_intent);
            }

            if (
                'superseded' !== $binding
                && ! (
                    'current' === $binding
                    && 'canceled' === (string) ($remote_intent['status'] ?? '')
                )
            ) {
                return $this->buildExistingIntentPendingResult(
                    $locked_order,
                    $intent_id,
                    __('The old Stripe authentication request no longer has an exact renewal binding. No replacement charge was created.', 'arraysubs'),
                    $remote_intent
                );
            }

            try {
                $locked_order->update_meta_data(self::RETIRING_AUTHENTICATION_INTENT_META, $intent_id);
                $locked_order->save();
            } catch (\Throwable $throwable) {
                return $this->buildExistingIntentPendingResult(
                    $locked_order,
                    $intent_id,
                    __('The Stripe authentication-retirement context could not be persisted. No replacement charge was created.', 'arraysubs'),
                    $remote_intent
                );
            }

            if (! hash_equals($intent_id, (string) $locked_order->get_meta(self::RETIRING_AUTHENTICATION_INTENT_META, true))) {
                return $this->buildExistingIntentPendingResult(
                    $locked_order,
                    $intent_id,
                    __('The Stripe authentication-retirement context could not be verified. No replacement charge was created.', 'arraysubs'),
                    $remote_intent
                );
            }

            $cancel = [];
            if ('canceled' !== (string) ($remote_intent['status'] ?? '')) {
                $cancel = $this->stripeRequest(
                    ['cancellation_reason' => 'abandoned'],
                    'payment_intents/' . rawurlencode($intent_id) . '/cancel',
                    'POST'
                );
            }

            // A cancellation response can be lost after Stripe commits it.
            // Always read the exact PI back; only the terminal provider state
            // authorizes local cleanup and a replacement charge.
            $cancelled_intent = $this->stripeRetrieve('payment_intents/' . rawurlencode($intent_id));
            try {
                $locked_order->get_data_store()->read($locked_order);
                $locked_order->read_meta_data(true);
            } catch (\Throwable $throwable) {
                return $this->buildExistingIntentPendingResult(
                    $locked_order,
                    $intent_id,
                    __('The renewal order could not be refreshed after Stripe cancellation. No replacement charge was created.', 'arraysubs'),
                    is_wp_error($cancelled_intent) ? [] : $cancelled_intent
                );
            }

            if (
                is_wp_error($cancelled_intent)
                || 'canceled' !== (string) ($cancelled_intent['status'] ?? '')
                || ! $this->isProviderProvenTerminalZeroMoneyIntent($cancelled_intent)
                || ! $this->isExactRenewalAuthenticationIntent(
                    $subscription_id,
                    $locked_order,
                    $intent_id,
                    $cancelled_intent
                )
            ) {
                $message = is_wp_error($cancel)
                    ? __('Stripe did not conclusively cancel the old authentication request. No replacement charge was created.', 'arraysubs')
                    : __('Stripe has not confirmed cancellation of the old authentication request. No replacement charge was created.', 'arraysubs');

                return $this->buildExistingIntentPendingResult(
                    $locked_order,
                    $intent_id,
                    $message,
                    is_wp_error($cancelled_intent) ? [] : $cancelled_intent
                );
            }

            $reconciled = $this->reconcileTerminalIntentBeforeReplacement(
                $subscription_id,
                $locked_order,
                $intent_id,
                $cancelled_intent
            );
            if (null !== $reconciled) {
                return $reconciled;
            }

            $cleared = $this->clearSupersededAuthenticationIntentContext(
                $subscription_id,
                $locked_order,
                $order,
                $intent_id
            );
            if (is_wp_error($cleared)) {
                return $this->buildExistingIntentPendingResult(
                    $locked_order,
                    $intent_id,
                    __('Stripe canceled the old authentication request, but its local context could not be cleared yet. No replacement charge was created.', 'arraysubs'),
                    $cancelled_intent
                );
            }

            PaymentLoggingService::logPaymentOnce(
                self::GATEWAY_SLUG,
                $subscription_id,
                sprintf(
                    /* translators: %s: Stripe PaymentIntent ID. */
                    __('Canceled superseded Stripe authentication request %s before retrying with the updated payment method.', 'arraysubs'),
                    $intent_id
                ),
                sprintf('superseded_authentication_intent|order:%d|intent:%s', $order->get_id(), $intent_id)
            );

            return null;
    }

    /**
     * Remove only local pointers that still name the conclusively canceled PI.
     *
     * @return true|\WP_Error
     */
    private function clearSupersededAuthenticationIntentContext(
        int $subscription_id,
        \WC_Order $locked_order,
        \WC_Order $caller_order,
        string $intent_id
    ) {
        $cleared = $this->clearRequiresActionContext($subscription_id, $locked_order, $intent_id);
        if (is_wp_error($cleared)) {
            return $cleared;
        }

        $fresh_order = wc_get_order($locked_order->get_id());
        if (! $fresh_order instanceof \WC_Order) {
            return new \WP_Error(
                'arraysubs_stripe_superseded_intent_order_missing',
                __('The renewal order could not be loaded after canceling its old Stripe authentication request.', 'arraysubs')
            );
        }

        try {
            $fresh_order->get_data_store()->read($fresh_order);
            $fresh_order->read_meta_data(true);
        } catch (\Throwable $throwable) {
            return new \WP_Error(
                'arraysubs_stripe_superseded_intent_order_reload_failed',
                __('The renewal order could not be refreshed after canceling its old Stripe authentication request.', 'arraysubs')
            );
        }

        // clearRequiresActionContext() has just removed this intent's retirement
        // marker along with its action pointers, so only a marker that names a
        // different intent means the context changed.
        $retiring_intent = (string) $fresh_order->get_meta(self::RETIRING_AUTHENTICATION_INTENT_META, true);

        if (
            $fresh_order->is_paid()
            || ! hash_equals($intent_id, (string) $fresh_order->get_meta('_stripe_intent_id', true))
            || ! hash_equals($intent_id, ChargeAttemptGuard::attemptResult($fresh_order))
            || ('' !== $retiring_intent && ! hash_equals($intent_id, $retiring_intent))
            || '' !== (string) $fresh_order->get_meta('_arraysubs_payment_action_intent_id', true)
            || $intent_id === (string) get_post_meta($subscription_id, '_arraysubs_payment_action_intent_id', true)
        ) {
            return new \WP_Error(
                'arraysubs_stripe_superseded_intent_context_changed',
                __('The Stripe renewal context changed while the old authentication request was being retired.', 'arraysubs')
            );
        }

        foreach (
            [
                '_stripe_intent_id',
                '_arraysubs_pending_transaction_id',
                '_last_gateway_transaction_id',
                self::RETIRING_AUTHENTICATION_INTENT_META,
            ] as $meta_key
        ) {
            if (hash_equals($intent_id, (string) $fresh_order->get_meta($meta_key, true))) {
                $fresh_order->delete_meta_data_value($meta_key, $intent_id);
            }
        }

        ChargeAttemptGuard::closeAttempt($fresh_order, '');
        $this->bumpAttemptSequence($fresh_order);

        try {
            $caller_order->get_data_store()->read($caller_order);
            $caller_order->read_meta_data(true);
        } catch (\Throwable $throwable) {
            return new \WP_Error(
                'arraysubs_stripe_superseded_intent_caller_reload_failed',
                __('The renewal order could not be refreshed after retiring its old Stripe authentication request.', 'arraysubs')
            );
        }

        if (
            $caller_order->is_paid()
            || $intent_id === (string) $caller_order->get_meta('_stripe_intent_id', true)
            || $intent_id === (string) $caller_order->get_meta('_arraysubs_pending_transaction_id', true)
            || $intent_id === (string) $caller_order->get_meta(self::RETIRING_AUTHENTICATION_INTENT_META, true)
            || $intent_id === (string) $caller_order->get_meta('_arraysubs_payment_action_intent_id', true)
            || $intent_id === ChargeAttemptGuard::attemptResult($caller_order)
        ) {
            return new \WP_Error(
                'arraysubs_stripe_superseded_intent_cleanup_failed',
                __('The old Stripe authentication request is still linked to the renewal order.', 'arraysubs')
            );
        }

        return true;
    }

    /**
     * Build the fail-closed result for an existing PI that cannot be retired.
     *
     * @param array<string, mixed> $raw Provider payload safe to retain.
     * @return array<string, mixed>
     */
    private function buildExistingIntentPendingResult(
        \WC_Order $order,
        string $intent_id,
        string $message,
        array $raw = []
    ): array {
        $this->markOrderPendingDeadline($order);

        return [
            'success'        => true,
            'status'         => 'pending',
            'transaction_id' => $intent_id,
            'message'        => $message,
            'raw'            => $raw,
        ];
    }

    /**
     * Extract an ID from a Stripe expandable field.
     *
     * @param mixed $value Stripe ID or expanded object payload.
     * @return string
     */
    private function extractStripeObjectId($value): string
    {
        if (is_array($value)) {
            $value = $value['id'] ?? '';
        }

        return is_string($value) ? sanitize_text_field($value) : '';
    }

    /**
     * Resolve the method attempted by a PaymentIntent, including Stripe's
     * authentication_required error payload.
     *
     * @param array<string, mixed> $intent PaymentIntent payload.
     * @return string
     */
    private function extractPaymentIntentMethodId(array $intent): string
    {
        $method_id = $this->extractStripeObjectId($intent['payment_method'] ?? '');
        if ('' !== $method_id) {
            return $method_id;
        }

        $error = is_array($intent['last_payment_error'] ?? null)
            ? $intent['last_payment_error']
            : [];

        return $this->extractStripeObjectId($error['payment_method'] ?? '');
    }

    /**
     * Deterministic idempotency key for the renewal charge.
     *
     * Derived from the order plus a sequence that only advances after a
     * CONCLUSIVE terminal outcome. A lost response therefore replays the same
     * key (no double charge), while a retry after a proven decline mints a
     * fresh key instead of replaying the dead intent from Stripe's 24h cache.
     *
     * @param \WC_Order $order Renewal order.
     * @return string
     */
    private function idempotencyKey(\WC_Order $order): string
    {
        $sequence = (int) $order->get_meta('_arraysubs_charge_attempt_seq', true);

        return 'arraysubs-renewal-' . $order->get_id() . '-' . $sequence;
    }

    /**
     * Advance the idempotency sequence after a conclusive terminal outcome.
     *
     * @param \WC_Order $order Renewal order.
     * @return void
     */
    private function bumpAttemptSequence(\WC_Order $order): void
    {
        $sequence = (int) $order->get_meta('_arraysubs_charge_attempt_seq', true);

        $order->update_meta_data('_arraysubs_charge_attempt_seq', (string) ($sequence + 1));
        $order->save();
    }

    /**
     * Give the reconcile sweep a deadline to resolve an ambiguous or
     * still-processing Stripe charge (same meta the Mollie delegate uses).
     *
     * @param \WC_Order $order Renewal order.
     * @param int       $days  Days until dunning takes over.
     * @return void
     */
    private function markOrderPendingDeadline(\WC_Order $order, int $days = 2): void
    {
        $order->update_meta_data('_arraysubs_pending_deadline', gmdate('Y-m-d H:i:s', time() + ($days * DAY_IN_SECONDS)));
        $order->save();
    }
}
