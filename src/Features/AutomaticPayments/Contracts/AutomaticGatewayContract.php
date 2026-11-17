<?php

/**
 * Automatic Gateway Contract
 *
 * Shared contract for automatic-payment integrations. Implementations may be
 * WooCommerce checkout gateways (PayPal/Paddle) or non-checkout delegates
 * (Stripe via the official WooCommerce Stripe gateway).
 *
 * @package ArraySubs\Features\AutomaticPayments\Contracts
 */

namespace ArraySubs\Features\AutomaticPayments\Contracts;

defined('ABSPATH') || exit;

/**
 * Automatic gateway contract.
 */
interface AutomaticGatewayContract
{
    const EVENT_PAYMENT_SUCCEEDED       = 'payment_succeeded';
    const EVENT_PAYMENT_FAILED          = 'payment_failed';
    const EVENT_PAYMENT_REQUIRES_ACTION = 'payment_requires_action';
    const EVENT_PAYMENT_METHOD_UPDATED  = 'payment_method_updated';
    const EVENT_CARD_EXPIRING           = 'card_expiring';
    const EVENT_REFUND_CREATED          = 'refund_created';
    const EVENT_DISPUTE_CREATED         = 'dispute_created';
    const EVENT_DISPUTE_RESOLVED        = 'dispute_resolved';
    const EVENT_SUBSCRIPTION_CANCELLED  = 'subscription_cancelled';
    const EVENT_IGNORED                 = 'ignored';

    public function getGatewaySlug(): string;

    public function getGatewayTitle(): string;

    public function getGatewayDescription(): string;

    public function isGatewayEnabled(): bool;

    public function isGatewayAvailable(): bool;

    public function gatewayNeedsSetup(): bool;

    public function isTestMode(): bool;

    public function getSubscriptionCapabilities(): array;

    public function supportsSubscriptionCapability(string $capability): bool;

    /**
     * Does the payment provider own this gateway's billing clock?
     *
     * True when the provider decides when the next charge happens (PayPal
     * Subscriptions, Paddle). False when ArraySubs owns the schedule locally
     * in `_next_payment_date` + Action Scheduler and merely charges a stored
     * credential (Stripe, Mollie).
     *
     * This is the canonical predicate for "does a local date change have to be
     * propagated remotely, or refused?". Never re-derive it from a gateway
     * slug list or the presence of a remote-id meta key.
     *
     * @return bool
     */
    public function ownsBillingClock(): bool;

    /**
     * Update the amount the provider will charge on the next renewal.
     *
     * Used by retention discounts and by the "different renewal price"
     * transition. Implementations must return `success => false` rather than
     * silently doing nothing, so the caller can refuse the offer instead of
     * promising a discount that never reaches the provider.
     *
     * The `effective` key reports when the new amount starts applying:
     * `immediately` (mid-cycle) or `next_cycle`.
     *
     * @param int   $subscription_id Subscription post ID.
     * @param float $new_amount      The new recurring amount.
     * @param array $context         Update context.
     * @return array{success: bool, message: string, effective: string, raw: array}
     */
    public function updateNextRenewalAmount(int $subscription_id, float $new_amount, array $context = []): array;

    /**
     * Propagate a coupon/discount context to the provider.
     *
     * Distinct from updateNextRenewalAmount(): this carries the discount's own
     * shape (percentage vs fixed, recurring vs one-off, how many cycles) so a
     * provider with a native discount object can model it faithfully instead
     * of receiving a flattened amount.
     *
     * @param int   $subscription_id Subscription post ID.
     * @param array $discount        Discount descriptor.
     * @return array{success: bool, message: string, raw: array}
     */
    public function applyDiscountContext(int $subscription_id, array $discount): array;

    /**
     * Move the provider's own next-billing date.
     *
     * Required whenever `ownsBillingClock()` is true and something local wants
     * to change `_next_payment_date` — skip, a manual date change, or pause
     * duration arithmetic. A gateway that cannot move its clock must refuse
     * here so the caller refuses the local change too.
     *
     * @param int    $subscription_id Subscription post ID.
     * @param string $date_gmt        Target date, `Y-m-d H:i:s` in UTC.
     * @param array  $context         Change context.
     * @return array{success: bool, message: string, next_billing_date: string, raw: array}
     */
    public function scheduleRemoteBillingDate(int $subscription_id, string $date_gmt, array $context = []): array;

    /**
     * List the provider's settled charges for a subscription in a window.
     *
     * Feeds reconciliation. `conclusive` must be false whenever the lookup
     * could not be completed — an empty list from a failed call must never be
     * read as "the customer was not charged".
     *
     * @param int   $subscription_id Subscription post ID.
     * @param array $window          `['start' => ISO-8601, 'end' => ISO-8601]`.
     * @return array{success: bool, conclusive: bool, charges: array, message: string, raw: array}
     */
    public function getRemoteChargeHistory(int $subscription_id, array $window = []): array;

    public function formatPaymentMethodForDisplay(int $subscription_id): array;

    public function getPaymentMethodUpdateMechanism(int $subscription_id, array $context = []): array;

    public function processRenewalPayment(int $subscription_id, \WC_Order $order): array;

    public function setupTrialPaymentMethod(\WC_Order $order, int $subscription_id, array $trial_data): array;

    public function verifyRecentChargeForOrder(int $subscription_id, \WC_Order $order, array $context = []): array;

    public function syncFromGateway(int $subscription_id): array;

    /**
     * Cancel provider-owned recurring billing when one exists.
     *
     * Successful results must include an `outcome` of `cancelled`,
     * `not_required`, or `already_absent`. When `preserve_local_context` is
     * true, implementations must leave all local gateway metadata untouched so
     * the core caller can detach it only after validating the remote result.
     *
     * @param int   $subscription_id Subscription post ID.
     * @param array $context         Cancellation context.
     * @return array
     */
    public function cancelRemoteBillingContext(int $subscription_id, array $context = []): array;

    /**
     * Read-only proof that provider-owned recurring billing is already absent.
     *
     * @param int $subscription_id Subscription post ID.
     * @return bool
     */
    public function isRemoteBillingCancellationSatisfied(int $subscription_id): bool;

    public function pauseRemoteBillingContext(int $subscription_id, array $context = []): array;

    public function resumeRemoteBillingContext(int $subscription_id, array $context = []): array;

    public function restoreScheduledCancel(int $subscription_id, array $context = []): array;

    public function capturePaymentContext(\WC_Order $order, int $subscription_id): array;

    public function captureContextFromOrder(\WC_Order $order, int $subscription_id): void;

    /**
     * Retry an immutable provider event whose metadata-only handler failed.
     *
     * @param string    $event_id        Provider event ID.
     * @param int       $subscription_id Subscription post ID.
     * @param \WC_Order $order           Exact linked order.
     * @return array
     */
    public function retryOfficialMetadataEvent(string $event_id, int $subscription_id, \WC_Order $order): array;

    public function getRetryConfig(): array;

    public function publishRetryConfigForSubscription(array $config, int $subscription_id): array;

    public function verifyWebhookSignature(\WP_REST_Request $request): bool;

    public function parseWebhook(\WP_REST_Request $request): array;

    public function resolveEntityIds(array $parsed_webhook): array;

    public function normalizeEventType(string $gateway_event_type): string;

    public function isDuplicateEvent(string $event_id): bool;

    public function rememberEvent(string $event_id, string $event_type = ''): void;

    public function handlePaymentSucceeded(array $context): array;

    public function handlePaymentFailed(array $context): array;

    public function handlePaymentRequiresAction(array $context): array;

    public function handlePaymentMethodUpdated(array $context): array;

    public function handleCardExpiring(array $context): array;

    public function handleRefundCreated(array $context): array;

    public function handleDisputeCreated(array $context): array;

    public function handleDisputeResolved(array $context): array;

    public function handleSubscriptionCancelled(array $context): array;
}
