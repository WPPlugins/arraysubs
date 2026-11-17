<?php

/**
 * Pay Pal Remote Billing Trait
 *
 * Split from PayPalGateway.php — verbatim method moves only, no logic changes.
 *
 * @package ArraySubs\Features\AutomaticPayments\Gateways\PayPal\Traits
 */

namespace ArraySubs\Features\AutomaticPayments\Gateways\PayPal\Traits;

defined('ABSPATH') || exit;

use ArraySubs\Supports\GatewayMetaStore;
use ArraySubs\Supports\GatewayRemoteCancellation;
use ArraySubs\Features\AutomaticPayments\Services\TwoWaySyncGuard;

trait PayPalRemoteBillingTrait
{
    /**
     * Cancel the remote PayPal subscription.
     *
     * @param int   $subscription_id The subscription ID.
     * @param array $context         Cancellation context.
     * @return array{success: bool, outcome: string, message: string, raw: array}
     */
    public function cancelRemoteBillingContext(int $subscription_id, array $context = []): array
    {
        $paypal_sub_id = (string) get_post_meta($subscription_id, self::META_PAYPAL_SUBSCRIPTION_ID, true);
        $expected_id   = trim((string) ($context['expected_remote_subscription_id'] ?? ''));

        if ('' !== $expected_id && ! hash_equals($expected_id, $paypal_sub_id)) {
            return [
                'success'    => false,
                'outcome'    => 'failed',
                'error_code' => 'binding_changed',
                'message'    => __('The PayPal subscription binding changed before cancellation.', 'arraysubs'),
                'raw'        => [],
            ];
        }

        if ('' === $paypal_sub_id) {
            return [
                'success' => true,
                'outcome' => GatewayRemoteCancellation::OUTCOME_ALREADY_ABSENT,
                'message' => __('No PayPal subscription exists to cancel.', 'arraysubs'),
                'raw'     => [],
            ];
        }

        if (1 !== preg_match('/^I-[A-Za-z0-9_-]+$/', $paypal_sub_id)) {
            return [
                'success'    => false,
                'outcome'    => 'failed',
                'error_code' => 'invalid_remote_identifier',
                'message'    => __('The stored PayPal subscription identifier is invalid.', 'arraysubs'),
                'raw'        => [],
            ];
        }

        TwoWaySyncGuard::markInitiated('cancel', $subscription_id);

        $reason  = sanitize_text_field((string) ($context['reason'] ?? __('Cancelled by merchant.', 'arraysubs')));
        $result  = $this->getApi()->cancelSubscription($paypal_sub_id, $reason);
        $outcome = GatewayRemoteCancellation::OUTCOME_CANCELLED;

        if (is_wp_error($result)) {
            // A lost cancel response or a concurrent webhook can make a safe
            // retry return an error even though PayPal is already terminal.
            // A read-only status check makes that outcome explicit without
            // replaying any monetary operation.
            if ($this->isPayPalCancellationSatisfied($paypal_sub_id)) {
                $outcome = GatewayRemoteCancellation::OUTCOME_ALREADY_ABSENT;
                $result  = [];
            } else {
                TwoWaySyncGuard::clear('cancel', $subscription_id);

                return [
                    'success'    => false,
                    'outcome'    => 'failed',
                    'error_code' => sanitize_key((string) $result->get_error_code()) ?: 'paypal_cancellation_failed',
                    'message'    => $result->get_error_message(),
                    'raw'        => [],
                ];
            }
        }

        if (
            true !== ($context['preserve_local_context'] ?? false)
            && ! $this->persistCanonicalGatewayMeta($subscription_id, ['_gateway_status' => 'inactive'])
        ) {
            return [
                'success'    => false,
                'outcome'    => 'failed',
                'error_code' => 'local_persistence_failed',
                'message'    => __('PayPal was cancelled, but its local billing status could not be saved.', 'arraysubs'),
                'raw'        => [],
            ];
        }

        $this->addSubscriptionPrivateNote(
            $subscription_id,
            GatewayRemoteCancellation::OUTCOME_CANCELLED === $outcome
                ? sprintf(
                    /* translators: %s: PayPal subscription ID */
                    __('PayPal subscription %s cancelled.', 'arraysubs'),
                    $paypal_sub_id
                )
                : sprintf(
                    /* translators: %s: PayPal subscription ID */
                    __('PayPal subscription %s was already cancelled or absent.', 'arraysubs'),
                    $paypal_sub_id
                )
        );

        return [
            'success' => true,
            'outcome' => $outcome,
            'message' => GatewayRemoteCancellation::OUTCOME_CANCELLED === $outcome
                ? __('PayPal subscription cancelled.', 'arraysubs')
                : __('PayPal subscription was already cancelled or absent.', 'arraysubs'),
            'raw'     => $result,
        ];
    }

    /**
     * Verify that a failed PayPal cancellation is already safely satisfied.
     *
     * @param string $paypal_sub_id PayPal subscription ID.
     * @return bool True when the object is absent or terminal.
     */
    private function isPayPalCancellationSatisfied(string $paypal_sub_id): bool
    {
        $subscription = $this->getApi()->getSubscription($paypal_sub_id);

        if (is_wp_error($subscription)) {
            $error_data = $subscription->get_error_data();

            return is_array($error_data) && 404 === (int) ($error_data['status_code'] ?? 0);
        }

        $status = strtoupper((string) ($subscription['status'] ?? ''));

        return in_array($status, ['CANCELLED', 'EXPIRED'], true);
    }

    /**
     * Check whether the stored provider object is already absent or terminal.
     *
     * This is read-only and is used by the core auto-downgrade gate to avoid
     * replaying an already-completed cancellation request.
     *
     * @param int $subscription_id Subscription post ID.
     * @return bool
     */
    public function isRemoteBillingCancellationSatisfied(int $subscription_id): bool
    {
        $paypal_sub_id = (string) get_post_meta($subscription_id, self::META_PAYPAL_SUBSCRIPTION_ID, true);

        return '' === $paypal_sub_id || $this->isPayPalCancellationSatisfied($paypal_sub_id);
    }

    /**
     * Verify cancellation for an exact persisted PayPal binding.
     *
     * @param int   $subscription_id Subscription post ID.
     * @param array $context         Verification context.
     * @return string Successful outcome, or empty when cancellation is needed.
     */
    public function getRemoteBillingCancellationOutcome(int $subscription_id, array $context = []): string
    {
        $paypal_sub_id = (string) get_post_meta($subscription_id, self::META_PAYPAL_SUBSCRIPTION_ID, true);
        $expected_id   = trim((string) ($context['expected_remote_subscription_id'] ?? ''));

        if ('' !== $expected_id && ! hash_equals($expected_id, $paypal_sub_id)) {
            return '';
        }

        if ('' === $paypal_sub_id) {
            return GatewayRemoteCancellation::OUTCOME_ALREADY_ABSENT;
        }

        return $this->isPayPalCancellationSatisfied($paypal_sub_id)
            ? GatewayRemoteCancellation::OUTCOME_ALREADY_ABSENT
            : '';
    }

    /**
     * Suspend billing at PayPal so a local pause actually stops the money.
     *
     * PayPal owns this subscription's billing clock, so a local-only pause does
     * not stop it charging — that is why the pause is refused outright unless
     * this call lands and is verified.
     *
     * PayPal's suspend has no duration. The ArraySubs pause does, and its
     * scheduled auto-resume is what eventually calls `activate`.
     *
     * @param int   $subscription_id Subscription post ID.
     * @param array $context         Pause context (`reason`, `duration_days`).
     * @return array{success: bool, outcome: string, message: string, raw: array}
     */
    public function pauseRemoteBillingContext(int $subscription_id, array $context = []): array
    {
        $paypal_sub_id = $this->resolvePayPalSubscriptionIdForMutation($subscription_id);

        if (is_wp_error($paypal_sub_id)) {
            return [
                'success' => false,
                'outcome' => 'failed',
                'message' => $paypal_sub_id->get_error_message(),
                'raw'     => [],
            ];
        }

        $status = $this->readPayPalSubscriptionStatus($paypal_sub_id);

        if ('' === $status) {
            return [
                'success' => false,
                'outcome' => 'unknown',
                'message' => __('PayPal could not be reached to confirm the subscription\'s state, so it was not paused.', 'arraysubs'),
                'raw'     => [],
            ];
        }

        if ('SUSPENDED' === $status) {
            $this->persistCanonicalGatewayMeta($subscription_id, ['_gateway_status' => 'paused']);

            return [
                'success' => true,
                'outcome' => 'already_paused',
                'message' => __('Billing at PayPal was already suspended.', 'arraysubs'),
                'raw'     => [],
            ];
        }

        if ('ACTIVE' !== $status) {
            return [
                'success' => false,
                'outcome' => 'failed',
                'message' => sprintf(
                    /* translators: %s: PayPal subscription status */
                    __('PayPal reports this subscription as %s, which cannot be paused.', 'arraysubs'),
                    $status
                ),
                'raw'     => [],
            ];
        }

        // Marked before the call so PayPal's own BILLING.SUBSCRIPTION.SUSPENDED
        // echo is not mistaken for a customer-initiated pause.
        TwoWaySyncGuard::markInitiated('pause', $subscription_id);

        $reason = sanitize_text_field(
            (string) ($context['reason'] ?? __('Paused at the customer\'s request.', 'arraysubs'))
        );

        $result = $this->getApi()->suspendSubscription($paypal_sub_id, $reason);

        // A 422 usually means "already in that state", and a 5xx or a timeout
        // means the outcome is unknown. Neither is answered by guessing: the
        // subscription is re-read and its actual status decides.
        if (is_wp_error($result)) {
            $verified = $this->readPayPalSubscriptionStatus($paypal_sub_id);

            if ('SUSPENDED' !== $verified) {
                TwoWaySyncGuard::clear('pause', $subscription_id);

                return [
                    'success' => false,
                    'outcome' => '' === $verified ? 'unknown' : 'failed',
                    'message' => '' === $verified
                        ? __('PayPal did not confirm the pause, so the subscription was left running. Try again shortly.', 'arraysubs')
                        : $result->get_error_message(),
                    'raw'     => [],
                ];
            }

            $result = [];
        } elseif ('SUSPENDED' !== $this->readPayPalSubscriptionStatus($paypal_sub_id)) {
            // PayPal accepted the request but is not actually suspended. Never
            // report a pause that did not happen.
            TwoWaySyncGuard::clear('pause', $subscription_id);

            return [
                'success' => false,
                'outcome' => 'unknown',
                'message' => __('PayPal accepted the pause but still reports the subscription as billing. It has not been paused locally.', 'arraysubs'),
                'raw'     => [],
            ];
        }

        if (! $this->persistCanonicalGatewayMeta($subscription_id, ['_gateway_status' => 'paused'])) {
            return [
                'success' => false,
                'outcome' => 'failed',
                'message' => __('PayPal billing was suspended but its local status could not be saved.', 'arraysubs'),
                'raw'     => $result,
            ];
        }

        $this->addSubscriptionPrivateNote(
            $subscription_id,
            sprintf(
                /* translators: %s: PayPal subscription ID */
                __('PayPal subscription %s suspended, so no further payments will be taken while the subscription is paused.', 'arraysubs'),
                $paypal_sub_id
            )
        );

        return [
            'success' => true,
            'outcome' => 'paused',
            'message' => __('Billing suspended at PayPal.', 'arraysubs'),
            'raw'     => $result,
        ];
    }

    /**
     * Reactivate billing at PayPal when a pause ends.
     *
     * @param int   $subscription_id Subscription post ID.
     * @param array $context         Resume context (`reason`).
     * @return array{success: bool, outcome: string, message: string, raw: array}
     */
    public function resumeRemoteBillingContext(int $subscription_id, array $context = []): array
    {
        $paypal_sub_id = $this->resolvePayPalSubscriptionIdForMutation($subscription_id);

        if (is_wp_error($paypal_sub_id)) {
            return [
                'success' => false,
                'outcome' => 'failed',
                'message' => $paypal_sub_id->get_error_message(),
                'raw'     => [],
            ];
        }

        $status = $this->readPayPalSubscriptionStatus($paypal_sub_id);

        if ('' === $status) {
            return [
                'success' => false,
                'outcome' => 'unknown',
                'message' => __('PayPal could not be reached to confirm the subscription\'s state, so billing was not resumed.', 'arraysubs'),
                'raw'     => [],
            ];
        }

        if ('ACTIVE' === $status) {
            $this->persistCanonicalGatewayMeta($subscription_id, ['_gateway_status' => 'active']);

            return [
                'success' => true,
                'outcome' => 'already_active',
                'message' => __('Billing at PayPal was already active.', 'arraysubs'),
                'raw'     => [],
            ];
        }

        if ('SUSPENDED' !== $status) {
            // A cancelled or expired agreement cannot be reactivated at all;
            // the customer has to authorise a new one.
            return [
                'success' => false,
                'outcome' => 'failed',
                'message' => sprintf(
                    /* translators: %s: PayPal subscription status */
                    __('PayPal reports this subscription as %s. It cannot be reactivated, so the customer must set up payment again.', 'arraysubs'),
                    $status
                ),
                'raw'     => [],
            ];
        }

        TwoWaySyncGuard::markInitiated('resume', $subscription_id);

        $reason = sanitize_text_field(
            (string) ($context['reason'] ?? __('Pause period ended.', 'arraysubs'))
        );

        $result = $this->getApi()->activateSubscription($paypal_sub_id, $reason);

        if (is_wp_error($result)) {
            if ('ACTIVE' !== $this->readPayPalSubscriptionStatus($paypal_sub_id)) {
                TwoWaySyncGuard::clear('resume', $subscription_id);

                return [
                    'success' => false,
                    'outcome' => 'failed',
                    'message' => $result->get_error_message(),
                    'raw'     => [],
                ];
            }

            $result = [];
        } elseif ('ACTIVE' !== $this->readPayPalSubscriptionStatus($paypal_sub_id)) {
            TwoWaySyncGuard::clear('resume', $subscription_id);

            return [
                'success' => false,
                'outcome' => 'unknown',
                'message' => __('PayPal accepted the request but still reports the subscription as suspended, so it was not resumed locally.', 'arraysubs'),
                'raw'     => [],
            ];
        }

        if (! $this->persistCanonicalGatewayMeta($subscription_id, ['_gateway_status' => 'active'])) {
            return [
                'success' => false,
                'outcome' => 'failed',
                'message' => __('PayPal billing was reactivated but its local status could not be saved.', 'arraysubs'),
                'raw'     => $result,
            ];
        }

        // PayPal decides the next billing date after a suspension, so take its
        // answer rather than keeping the date the pause arithmetic produced.
        $this->syncNextPaymentDateFromSubscription($subscription_id);

        $this->addSubscriptionPrivateNote(
            $subscription_id,
            sprintf(
                /* translators: %s: PayPal subscription ID */
                __('PayPal subscription %s reactivated; automatic payments resume on PayPal\'s schedule.', 'arraysubs'),
                $paypal_sub_id
            )
        );

        return [
            'success' => true,
            'outcome' => 'resumed',
            'message' => __('Billing reactivated at PayPal.', 'arraysubs'),
            'raw'     => $result,
        ];
    }

    /**
     * Resolve and validate the PayPal subscription id for a state mutation.
     *
     * @param int $subscription_id Subscription post ID.
     * @return string|\WP_Error
     */
    private function resolvePayPalSubscriptionIdForMutation(int $subscription_id)
    {
        if (GatewayMetaStore::isDetached($subscription_id)) {
            return new \WP_Error(
                'gateway_detached',
                __('This subscription is no longer linked to PayPal.', 'arraysubs')
            );
        }

        $paypal_sub_id = (string) get_post_meta($subscription_id, self::META_PAYPAL_SUBSCRIPTION_ID, true);

        if ('' === $paypal_sub_id) {
            return new \WP_Error(
                'missing_remote_subscription',
                __('No PayPal subscription is recorded for this subscription, so PayPal cannot be changed.', 'arraysubs')
            );
        }

        if (1 !== preg_match('/^I-[A-Za-z0-9_-]+$/', $paypal_sub_id)) {
            return new \WP_Error(
                'invalid_remote_identifier',
                __('The stored PayPal subscription identifier is invalid.', 'arraysubs')
            );
        }

        return $paypal_sub_id;
    }
}
