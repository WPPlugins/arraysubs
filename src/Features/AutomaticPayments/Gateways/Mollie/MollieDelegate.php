<?php

/**
 * Mollie Delegate
 *
 * Non-checkout automatic-payment adapter. The customer's first purchase and
 * any refunds stay with the official Mollie Payments for WooCommerce plugin;
 * this class owns the renewal charge, reconciliation and the ArraySubs
 * reporting contract.
 *
 * ArraySubs never creates a Mollie Subscription object: the schedule lives in
 * Action Scheduler and each renewal is a plain `sequenceType=recurring`
 * payment against the customer's mandate.
 *
 * @package ArraySubs\Features\AutomaticPayments\Gateways\Mollie
 */

namespace ArraySubs\Features\AutomaticPayments\Gateways\Mollie;

defined('ABSPATH') || exit;

use ArraySubs\Supports\ActionScheduler;
use ArraySubs\Supports\Config;
use ArraySubs\Supports\GatewayMetaStore;
use ArraySubs\Supports\GatewayRemoteCancellation;
use ArraySubs\Features\AutomaticPayments\Contracts\AutomaticGatewayContract;
use ArraySubs\Features\AutomaticPayments\Gateways\Mollie\Traits\MollieReconciliationTrait;
use ArraySubs\Features\AutomaticPayments\Gateways\Mollie\Traits\MollieRefundsTrait;
use ArraySubs\Features\AutomaticPayments\Services\ChargeAttemptGuard;
use ArraySubs\Features\AutomaticPayments\Services\DatabaseMigration;
use ArraySubs\Features\AutomaticPayments\Services\MandateRegistry;
use ArraySubs\Features\AutomaticPayments\Services\MollieApiClient;
use ArraySubs\Features\AutomaticPayments\Services\MollieAvailability;
use ArraySubs\Features\AutomaticPayments\Services\MollieFailureClassifier;
use ArraySubs\Features\AutomaticPayments\Services\MollieMandateResolver;
use ArraySubs\Features\AutomaticPayments\Services\MollieTrialAvailability;
use ArraySubs\Features\AutomaticPayments\Services\MollieOrderContextBridge;
use ArraySubs\Features\AutomaticPayments\Services\PaymentLoggingService;
use ArraySubs\Features\AutomaticPayments\Services\PaymentMetaNormalizer;
use ArraySubs\Features\AutomaticPayments\Services\ProviderPaymentCompletion;
use ArraySubs\Features\AutomaticPayments\Traits\SubscriptionCapabilities;
use ArraySubs\Features\RecurringBilling\Services\RenewalProcessor;
use ArraySubs\Features\AutomaticPayments\Traits\RemoteBillingOperationDefaults;

/**
 * Mollie automatic-payment delegate.
 */
class MollieDelegate implements AutomaticGatewayContract
{
    use SubscriptionCapabilities;
    use RemoteBillingOperationDefaults;
    use MollieReconciliationTrait;
    use MollieRefundsTrait;

    /**
     * Canonical ArraySubs gateway slug.
     *
     * @var string
     */
    const GATEWAY_SLUG = 'mollie';

    /**
     * Order meta: the renewal's own Mollie payment that settled while the
     * order was paid, or set to be paid, another way. It keeps the note about
     * that payment from being written twice, and while the order stays unpaid
     * it records that Mollie took the payment ({@see self::takenRenewalPayment()}).
     *
     * @var string
     */
    const PAID_AFTER_ORDER_META = '_arraysubs_mollie_paid_after_order';

    /**
     * Webhook idempotency namespace.
     *
     * @var string
     */
    const SECONDARY_WEBHOOK_SLUG = 'arraysubs_mollie';

    /**
     * Mollie WooCommerce gateway IDs this delegate resolves for.
     *
     * `creditcard` is unconditionally mandate-capable. `directdebit` is not a
     * checkout method and cannot mint a mandate, but it is the method a SEPA
     * renewal is charged on, so a renewal order carrying it must still resolve
     * back to this delegate.
     *
     * @var array<string>
     */
    const SUPPORTED_WC_GATEWAY_IDS = [
        'mollie_wc_gateway_creditcard',
        'mollie_wc_gateway_directdebit',
    ];

    /**
     * Days a SEPA Direct Debit renewal may stay unsettled before it is failed.
     *
     * Matches the host plugin's own waiting period; SEPA settles in about nine
     * business days and can fail after that.
     *
     * @var int
     */
    const SEPA_PENDING_DAYS = 21;

    /**
     * Days a card renewal may stay unsettled before it is failed.
     *
     * @var int
     */
    const CARD_PENDING_DAYS = 3;

    /**
     * Days past a failed renewal order's settlement deadline during which the
     * reconcile sweep keeps asking about a payment Mollie could not report on.
     *
     * @var int
     */
    const UNREADABLE_PAYMENT_GRACE_DAYS = 3;

    /**
     * Mollie statuses that mean the money moved.
     *
     * @var array<string>
     */
    private array $paid_statuses = ['paid'];

    /**
     * Mollie statuses that are still in flight.
     *
     * @var array<string>
     */
    private array $pending_statuses = ['open', 'pending', 'authorized'];

    /**
     * Mollie statuses that are terminal failures.
     *
     * @var array<string>
     */
    private array $failed_statuses = ['failed', 'canceled', 'expired'];


    /**
     * Payment object fetched while verifying an incoming webhook.
     *
     * @var array<string, mixed>|null
     */
    private ?array $verified_payment = null;

    /**
     * Mode the verified webhook payment was fetched in.
     *
     * @var string
     */
    private string $verified_mode = '';

    /**
     * Constructor.
     */
    public function __construct()
    {
        $this->initSubscriptionCapabilities();

        add_action('arraysubs_register_automatic_gateway', [$this, 'registerGateway']);
        add_filter('arraysubs_payment_retry_config', [$this, 'publishRetryConfigForSubscription'], 10, 2);
        add_action('woocommerce_create_refund', [$this, 'guardRefund'], 5, 2);

        // While Mollie holds a renewal's own payment that the order was not
        // marked paid with, the order cannot be paid again or cancelled by the
        // customer (RenewalPaySettlementGuard).
        add_filter('arraysubs_renewal_payment_is_settling', [$this, 'keepTakenRenewalFromPayment'], 10, 2);
    }

    /**
     * Register this delegate.
     *
     * @param array<string, AutomaticGatewayContract> $gateways Gateways.
     * @return void
     */
    public function registerGateway(array &$gateways): void
    {
        $gateways[self::GATEWAY_SLUG] = $this;
    }

    /**
     * WooCommerce payment-method IDs this delegate is responsible for.
     *
     * @return array<string>
     */
    public function getGatewayAliases(): array
    {
        $gateway_ids = (array) apply_filters('arraysubs_mollie_supported_gateway_ids', self::SUPPORTED_WC_GATEWAY_IDS);

        return (array) apply_filters('arraysubspro_mollie_supported_gateway_ids', $gateway_ids);
    }

    public function getGatewaySlug(): string
    {
        return self::GATEWAY_SLUG;
    }

    public function getGatewayTitle(): string
    {
        return __('Mollie', 'arraysubs');
    }

    public function getGatewayDescription(): string
    {
        return __('Mollie payments are processed by the Mollie Payments for WooCommerce plugin. ArraySubs charges the customer\'s Mollie mandate for renewals and handles subscription lifecycle automation.', 'arraysubs');
    }

    public function isGatewayEnabled(): bool
    {
        return MollieAvailability::isAvailable()
            && MollieAvailability::anyGatewayEnabled($this->getGatewayAliases());
    }

    public function isGatewayAvailable(): bool
    {
        if (! $this->isGatewayEnabled()) {
            return false;
        }

        // Any live, enabled, mandate-capable Mollie method makes the delegate
        // available — including SEPA-first methods (iDEAL, Bancontact) that
        // are not in the renewal alias list.
        if (! empty(MollieAvailability::subscriptionCapableGatewayIds())) {
            return true;
        }

        // Gateways not loaded yet (early admin/REST): fall back to the same
        // option probe isGatewayEnabled() passed.
        return ! function_exists('WC') || ! WC()->payment_gateways();
    }

    public function gatewayNeedsSetup(): bool
    {
        if (! MollieAvailability::isAvailable()) {
            return true;
        }

        return '' === MollieAvailability::getApiKey(MollieAvailability::getGlobalMode());
    }

    public function isTestMode(): bool
    {
        return MollieAvailability::isTestMode();
    }

    /**
     * Mollie's capability overrides.
     *
     * A capability here means "this delegate implements the operation", not
     * "ArraySubs can do it locally". ArraySubs owns the billing clock: Mollie
     * holds a mandate, not a subscription, so scheduling is entirely local and
     * renewals are mandate charges for the local renewal order's total.
     *
     * @return array<string, bool>
     */
    protected function declareCapabilities(): array
    {
        return [
            // Card and PayPal accept Mollie's zero-amount first payment, so a
            // trial genuinely works on them. SEPA, iDEAL and Bancontact do not,
            // and MollieTrialAvailability removes those from checkout while a
            // trial is in the cart — the shopper gets a correct method list
            // rather than a late failure.
            'trials'                          => true,
            'refunds'                         => true,
            'partial_refunds'                 => true,
            'sca'                             => true,
            'supports_sync'                   => true,
            // syncFromGateway() already refreshes the card's brand, last four
            // and expiry from the mandate, and the warning is computed locally
            // on a daily sweep rather than waiting for a Mollie notification
            // that does not exist.
            'card_expiry_notice'              => true,
            // A new mandate needs a new first payment, which ArraySubs does
            // not take for an existing subscription, and Mollie for
            // WooCommerce cannot add a payment method from My Account. An
            // update link would lead nowhere.
            'payment_method_update'           => false,
            'disputes'                        => true,
            'hosted_payment_page'             => true,
            'mixed_cart'                      => true,
            'multiple_subscriptions'          => true,
            'different_billing_cycles'        => true,
            'customer_defined_billing_cycles' => true,
            // Renewals charge the subscription's stored recurring amount
            // against the mandate, so a discounted price is honoured.
            'customer_defined_pricing'        => true,
            'quantity'                        => true,
            'signup_fee'                      => true,
            'shipping'                        => true,
            'coupons'                         => true,
            'recurring_coupons'               => true,
            'plan_switch'                     => true,
            'retention_amount_update'         => true,
            'midcycle_amount_update'          => true,
            // Purely local scheduling decisions for a WP-owned gateway: there
            // is no Mollie object that ever received a scheduled cancellation.
            'cancel_at_period_end'            => true,
            'cancel_at_period_end_reversible' => true,
            'early_renewal'                   => true,
            'charge_history'                  => true,
        ];
    }

    /**
     * Admin/customer-facing explanations for capabilities Mollie does not support.
     *
     * @return array<string, string>
     */
    public function getUnsupportedCapabilityMessages(): array
    {
        return [
            'pause'                           => __('Mollie holds no billing agreement to pause, so pausing is managed entirely by ArraySubs and nothing is sent to Mollie.', 'arraysubs'),
            'resume'                          => __('Resuming is handled locally by ArraySubs; Mollie has no paused billing object to reactivate.', 'arraysubs'),
            'product_sync'                    => __('Mollie has no product or plan catalogue, so there is nothing to keep in sync with your WooCommerce products.', 'arraysubs'),
            'customer_portal'                 => __('Mollie has no customer self-service portal.', 'arraysubs'),
            'card_auto_update'                => __('Mollie does not publish whether it runs a card-updater service, so ArraySubs does not claim that a reissued card keeps working.', 'arraysubs'),
            'payment_method_update'           => __('A Mollie mandate can only be replaced by a new first payment, which ArraySubs does not take for an existing subscription. A customer whose card or account changes pays each renewal from its payment link.', 'arraysubs'),
        ];
    }

    public function processRenewalPayment(int $subscription_id, \WC_Order $order): array
    {
        if (! ChargeAttemptGuard::acquireChargeLock($order)) {
            return $this->buildPending(
                '',
                __('Another process is already charging this renewal. Awaiting its outcome.', 'arraysubs')
            );
        }

        try {
            $fresh_order = wc_get_order($order->get_id());

            if (! $fresh_order instanceof \WC_Order) {
                return $this->buildFailure('processing_error', __('The renewal order could not be reloaded.', 'arraysubs'));
            }

            $order = $fresh_order;

            if ($order->is_paid()) {
                return $this->buildSuccess(
                    (string) $order->get_transaction_id(),
                    __('This renewal is already paid.', 'arraysubs')
                );
            }

            return $this->processRenewalPaymentUnderLock($subscription_id, $order);
        } finally {
            ChargeAttemptGuard::releaseChargeLock($order);
        }
    }

    /**
     * Process a Mollie renewal while holding the per-order charge mutex.
     *
     * @param int       $subscription_id Subscription ID.
     * @param \WC_Order $order           Fresh renewal order.
     * @return array<string, mixed>
     */
    private function processRenewalPaymentUnderLock(int $subscription_id, \WC_Order $order): array
    {
        // ── Guards ───────────────────────────────────────────────────────────
        $status = MollieAvailability::getStatus();
        if ('available' !== $status) {
            return $this->buildFailure(
                'processing_error',
                'misconfigured' === $status
                    ? __('Mollie is not configured to store customer details, so no mandate exists to charge.', 'arraysubs')
                    : __('The Mollie Payments for WooCommerce plugin is not available.', 'arraysubs')
            );
        }

        $mode   = $this->resolveMode($subscription_id, $order);
        $client = MollieApiClient::forMode($mode);

        if (! $client) {
            return $this->buildFailure('processing_error', __('No Mollie API key is configured for this subscription\'s mode.', 'arraysubs'));
        }

        $customer_id = (string) get_post_meta($subscription_id, '_gateway_customer_id', true);
        if ('' === $customer_id) {
            if (! $this->markNeedsPaymentMethod($subscription_id, __('No Mollie customer is linked to this subscription, so renewals cannot be charged.', 'arraysubs'))) {
                return $this->buildFailure(
                    'processing_error',
                    __('Could not save the Mollie payment-method-required status. The renewal was not charged.', 'arraysubs')
                );
            }

            return $this->buildFailure('invalid_card', __('No Mollie customer is linked to this subscription.', 'arraysubs'));
        }

        // ── Idempotency ──────────────────────────────────────────────────────
        $existing_payment_id = (string) $order->get_meta('_mollie_payment_id', true);
        if ('' !== $existing_payment_id) {
            $existing = $this->resolveExistingPayment($subscription_id, $order, $client, $existing_payment_id);
            if (null !== $existing) {
                return $existing;
            }

            // The earlier payment ended without charging and has been cleared.
            // This run is the retry, so it goes on to create a fresh payment
            // instead of only reporting the old failure again.
        }

        if (ChargeAttemptGuard::requireReconcileBeforeRetry($order)) {
            $verification = $this->verifyRecentChargeForOrder($subscription_id, $order);

            if (! empty($verification['charged'])) {
                $transaction_id = (string) $verification['transaction_id'];
                if (!$this->completeRenewal($subscription_id, $order, $transaction_id, $verification['raw'] ?? [])) {
                    return $this->buildPending($transaction_id, __('The prior Mollie payment could not be authorized against this renewal.', 'arraysubs'));
                }

                return $this->buildSuccess($transaction_id, __('A previous Mollie payment for this renewal was found and reconciled.', 'arraysubs'), $verification['raw'] ?? []);
            }

            if (! empty($verification['found'])) {
                $found_status = (string) ($verification['raw']['status'] ?? '');

                // A terminally failed payment is a conclusive non-charge, and
                // so is one whose money went back in full: release the attempt
                // so this run can create a fresh payment. Without this the one
                // dead payment keeps the renewal "in progress" forever — never
                // charged, never failed. The key is salted too, or Mollie's
                // idempotency cache would replay the dead payment instead of
                // creating the fresh one.
                if (in_array($found_status, $this->failed_statuses, true) || ! empty($verification['returned'])) {
                    ChargeAttemptGuard::closeAttempt($order, '');
                    $this->bumpAttemptSequence($order);
                } else {
                    // Record the payment like one this attempt created: its
                    // webhooks and later runs then resolve it, and the Pay
                    // page takes no second payment while it settles.
                    $found_payment_id = (string) ($verification['transaction_id'] ?? '');
                    if (0 === strpos($found_payment_id, 'tr_')) {
                        $this->storePaymentMeta($order, [
                            'id'        => $found_payment_id,
                            'mode'      => (string) ($verification['raw']['mode'] ?? ''),
                            'mandateId' => (string) ($verification['raw']['mandate_id'] ?? ''),
                        ]);
                        ChargeAttemptGuard::closeAttempt($order, $found_payment_id);
                        $this->noteAdoptedLostCreatePayment($subscription_id, $order, $found_payment_id);
                    }

                    $this->markOrderPendingDeadline(
                        $order,
                        'directdebit' === (string) ($verification['raw']['method'] ?? '') ? self::SEPA_PENDING_DAYS : self::CARD_PENDING_DAYS
                    );

                    return $this->buildPending((string) $verification['transaction_id'], __('A previous Mollie payment for this renewal is still in progress.', 'arraysubs'), $verification['raw'] ?? []);
                }
            }

            // An unanswered reconciliation is not permission to charge: a
            // previous attempt reached Mollie and its outcome is unknown.
            if (empty($verification['conclusive'])) {
                $this->markOrderPendingDeadline($order, self::CARD_PENDING_DAYS);

                return $this->buildPending('', __('Mollie could not confirm whether an earlier attempt charged this renewal, so it was not charged again.', 'arraysubs'));
            }
        }

        // ── Mandate ──────────────────────────────────────────────────────────
        $stored_mandate_id = (string) (MandateRegistry::getMandateForSubscription($subscription_id) ?? '');
        if ('' === $stored_mandate_id) {
            $stored_mandate_id = (string) get_post_meta($subscription_id, '_gateway_payment_method_id', true);
        }

        $prefer_method = (string) get_post_meta($subscription_id, '_payment_method_type', true);
        $mandate       = MollieMandateResolver::resolve($client, $customer_id, $stored_mandate_id, $prefer_method);

        if ('error' === $mandate['status']) {
            // A transport or credential problem is not evidence that the
            // customer has no mandate, so the subscription stays chargeable.
            return $this->buildFailure('processing_error', $mandate['message'] ?: __('Could not read the Mollie mandate for this subscription.', 'arraysubs'));
        }

        if ('valid' !== $mandate['status']) {
            $message = __('The customer has no valid Mollie mandate, so this renewal cannot be charged automatically.', 'arraysubs');
            if (! $this->markNeedsPaymentMethod($subscription_id, $message)) {
                return $this->buildFailure(
                    'processing_error',
                    __('Could not save the Mollie payment-method-required status. The renewal was not charged.', 'arraysubs')
                );
            }

            return $this->buildFailure('invalid_card', $message);
        }

        if ($mandate['mandate_id'] !== $stored_mandate_id) {
            // Mollie rotates mandates: an iDEAL or Bancontact first payment
            // becomes a SEPA mandate with a new ID. Persisting it immediately
            // is what stops every later renewal from failing — but the switch
            // must never be silent, because the debited instrument may change.
            if (! $this->persistGatewayMetadata(
                $subscription_id,
                [
                    '_gateway_mandate_id'        => $mandate['mandate_id'],
                    '_gateway_payment_method_id' => $mandate['mandate_id'],
                ]
            )) {
                return $this->buildFailure(
                    'processing_error',
                    __('Could not save the renewed Mollie mandate. The renewal was not charged.', 'arraysubs')
                );
            }

            PaymentLoggingService::logPayment(
                self::GATEWAY_SLUG,
                $subscription_id,
                sprintf(
                    /* translators: 1: old mandate ID, 2: new mandate ID, 3: mandate method */
                    __('Mollie mandate changed for this subscription: %1$s → %2$s (%3$s). Renewals will be charged on the new mandate.', 'arraysubs'),
                    $stored_mandate_id ?: __('none', 'arraysubs'),
                    $mandate['mandate_id'],
                    $mandate['method'] ?: 'unknown'
                ),
                'warning'
            );
        }

        $method = $mandate['method'] ?: $prefer_method;

        // ── Pre-flight ───────────────────────────────────────────────────────
        $currency = strtoupper($order->get_currency());

        if ('directdebit' === $method && 'EUR' !== $currency) {
            $message = sprintf(
                /* translators: %s: currency code */
                __('Mollie SEPA Direct Debit only supports EUR, so this %s renewal cannot be charged against the customer\'s mandate.', 'arraysubs'),
                $currency
            );
            if (! $this->markNeedsPaymentMethod($subscription_id, $message)) {
                return $this->buildFailure(
                    'processing_error',
                    __('Could not save the Mollie payment-method-required status. The renewal was not charged.', 'arraysubs')
                );
            }

            return $this->buildFailure('processing_error', $message);
        }

        $total = (float) $order->get_total();
        if ($total <= 0) {
            $order->payment_complete('renewal_zero_amount');

            return $this->buildSuccess('renewal_zero_amount', __('Zero-amount renewal completed.', 'arraysubs'));
        }

        $amount = MollieApiClient::formatAmount($total, $currency);

        if (! MollieApiClient::isValidAmount($amount)) {
            return $this->buildFailure('processing_error', __('The renewal amount could not be formatted for the Mollie API.', 'arraysubs'));
        }

        // ── Charge ───────────────────────────────────────────────────────────
        $this->prepareRenewalOrderMeta($order, $subscription_id, $mandate, $method, $mode, $customer_id);
        ChargeAttemptGuard::beginAttempt($order, self::GATEWAY_SLUG);

        $body = [
            'amount'       => [
                'currency' => $currency,
                'value'    => $amount,
            ],
            'customerId'   => $customer_id,
            'mandateId'    => $mandate['mandate_id'],
            'sequenceType' => 'recurring',
            'description'  => sprintf(
                /* translators: %s: order number */
                __('Renewal for order %s', 'arraysubs'),
                $order->get_order_number()
            ),
            'webhookUrl'   => $this->getWebhookUrl(),
            'metadata'     => [
                'order_id'        => (string) $order->get_id(),
                'subscription_id' => (string) $subscription_id,
                'renewal'         => 'true',
                'site_url'        => arraysubs_get_site_identity_url(),
            ],
        ];

        if ('' !== $method) {
            $body['method'] = $method;
        }

        // redirectUrl is deliberately omitted: Mollie allows that for recurring
        // payments, and there is no browser session to return to.

        $body = (array) apply_filters('arraysubs_mollie_renewal_request', $body, $subscription_id, $order);
        $body = (array) apply_filters('arraysubspro_mollie_renewal_request', $body, $subscription_id, $order);

        PaymentLoggingService::logPayment(
            self::GATEWAY_SLUG,
            $subscription_id,
            sprintf('Creating Mollie recurring payment for renewal order #%d.', $order->get_id())
        );

        // The key is derived from the order, not from the attempt, so a retry
        // after a lost response replays the original payment instead of
        // charging the customer twice. Mollie caches it for one hour; beyond
        // that the stored payment ID guard above takes over.
        $payment = $client->post('payments', $body, $this->idempotencyKey($order));

        if (is_wp_error($payment)) {
            return $this->handleCreateError($subscription_id, $order, $client, $payment);
        }

        // A 2xx with no payment ID is a mangled response (proxy page,
        // truncated body), not proof of a non-charge. Leave the attempt open
        // so the sweeper reconciles before anything charges again.
        if ('' === (string) ($payment['id'] ?? '')) {
            $this->markOrderPendingDeadline($order, self::CARD_PENDING_DAYS);

            return $this->buildPending('', __('Mollie returned an unreadable response for this renewal charge. It will be reconciled before it is charged again.', 'arraysubs'));
        }

        return $this->interpretPayment($subscription_id, $order, $payment, $method);
    }

    /**
     * Interpret a Mollie payment object.
     *
     * @param int       $subscription_id Subscription ID.
     * @param \WC_Order $order           Renewal order.
     * @param array     $payment         Mollie payment.
     * @param string    $method          Mandate method.
     * @return array
     */
    private function interpretPayment(int $subscription_id, \WC_Order $order, array $payment, string $method): array
    {
        $payment_id = (string) ($payment['id'] ?? '');
        $status     = (string) ($payment['status'] ?? '');
        $needs_meta_repair = false;

        // Mollie can settle the payment against a different mandate than the
        // one we asked for; persist whatever it actually used, on the order too.
        $used_mandate_id = (string) ($payment['mandateId'] ?? '');
        if ('' !== $used_mandate_id) {
            $order->update_meta_data('_gateway_payment_method_id', sanitize_text_field($used_mandate_id));
            $order->update_meta_data('_mollie_mandate_id', sanitize_text_field($used_mandate_id));

            $gateway_meta = [
                '_gateway_mandate_id'        => $used_mandate_id,
                '_gateway_payment_method_id' => $used_mandate_id,
            ];
            $used_method = (string) ($payment['method'] ?? '');
            if ('' !== $used_method) {
                // Keep the display and the next renewal's method preference in
                // step with the instrument Mollie actually debited.
                $gateway_meta['_payment_method_type'] = $used_method;
            }

            // The payment already exists at Mollie. A local metadata failure
            // must be logged, but must never turn this into permission to
            // charge the order again.
            if (! $this->persistGatewayMetadata($subscription_id, $gateway_meta)) {
                $needs_meta_repair = true;
                $order->update_meta_data('_mollie_mandate_id', sanitize_text_field($used_mandate_id));
                if ('' !== $used_method) {
                    $order->update_meta_data(
                        '_arraysubs_mollie_payment_method',
                        sanitize_text_field($used_method)
                    );
                }
                $order->save();
            }
        }

        if (in_array($status, $this->failed_statuses, true)) {
            // A terminal decline must not leave `_mollie_payment_id` on the
            // order: the next dunning attempt would find it, report the old
            // failure again and never actually charge — so every other retry
            // becomes a no-op that still burns an attempt.
            ChargeAttemptGuard::closeAttempt($order, '');
            $order->delete_meta_data('_arraysubs_pending_deadline');
            $order->save();
            $this->bumpAttemptSequence($order);

            if ($needs_meta_repair) {
                $this->queueGatewayMetaRepair($subscription_id, $order);
            }

            return $this->buildFailure(
                MollieFailureClassifier::code($payment),
                sprintf(
                    /* translators: %s: Mollie payment status and failure reason */
                    __('Mollie could not take the renewal payment (%s).', 'arraysubs'),
                    MollieFailureClassifier::reason($payment)
                ),
                $payment_id,
                $this->summarizePayment($payment)
            );
        }

        // Money moved or is moving: persist the payment before anything else
        // so an interrupted request still leaves the ID for reconciliation.
        $this->storePaymentMeta($order, $payment);
        ChargeAttemptGuard::closeAttempt($order, $payment_id);

        if ($needs_meta_repair) {
            $this->queueGatewayMetaRepair($subscription_id, $order);
        }

        if (in_array($status, $this->paid_statuses, true)) {
            if (!$this->completeRenewal($subscription_id, $order, $payment_id, $this->summarizePayment($payment))) {
                return $this->buildPending($payment_id, __('The Mollie payment could not be authorized against this renewal.', 'arraysubs'));
            }

            return $this->buildSuccess($payment_id, __('Renewal charge completed by Mollie.', 'arraysubs'), $this->summarizePayment($payment));
        }

        if (in_array($status, $this->pending_statuses, true)) {
            $deadline_days = ('directdebit' === ($payment['method'] ?? $method)) ? self::SEPA_PENDING_DAYS : self::CARD_PENDING_DAYS;

            // Mollie sends no webhook for open or pending, only for the
            // terminal status, so the clock starts now rather than on a
            // notification that will never arrive.
            $this->markOrderPendingDeadline($order, $deadline_days);

            if ('authorized' === $status) {
                $order->add_order_note(__('Mollie authorised this renewal but has not captured it. Capture it in your Mollie dashboard, or the renewal will not complete.', 'arraysubs'));
            }

            if (! $this->persistGatewayMetadata(
                $subscription_id,
                ['_last_gateway_transaction_id' => $payment_id]
            )) {
                $this->queueGatewayMetaRepair($subscription_id, $order);
            }

            return $this->buildPending(
                $payment_id,
                __('Renewal charge submitted to Mollie; awaiting confirmation.', 'arraysubs'),
                $this->summarizePayment($payment)
            );
        }

        // Unknown status: treat as in flight, never as failed — Mollie may
        // still settle it, and failing it now double-tracks the money.
        $this->markOrderPendingDeadline($order, self::CARD_PENDING_DAYS);

        return $this->buildPending(
            $payment_id,
            sprintf(
                /* translators: %s: Mollie payment status */
                __('Unexpected Mollie payment status: %s. The renewal will be reconciled.', 'arraysubs'),
                $status ?: 'unknown'
            ),
            $this->summarizePayment($payment)
        );
    }

    /**
     * Park a renewal order as awaiting settlement.
     *
     * The reconciliation sweeper only sees orders carrying this deadline; a
     * pending return without one is stranded forever.
     *
     * @param \WC_Order $order Renewal order.
     * @param int       $days  Days before the sweeper gives up.
     * @return void
     */
    private function markOrderPendingDeadline(\WC_Order $order, int $days): void
    {
        $order->update_meta_data('_arraysubs_pending_deadline', gmdate('Y-m-d H:i:s', time() + ($days * DAY_IN_SECONDS)));
        $order->save();

        // The order deliberately STAYS in wc-pending: the free plugin's
        // duplicate-invoice guard only recognises pending renewal orders, so
        // any other status here would let a second renewal order be generated
        // for the same cycle. The Mollie host plugin's optional expiry cron
        // (which cancels old pending mollie orders) is countered by the
        // sweeper refreshing the order's modified date each pass.
    }

    /**
     * Handle an error returned by the create-payment call.
     *
     * @param int             $subscription_id Subscription ID.
     * @param \WC_Order       $order           Renewal order.
     * @param MollieApiClient $client          API client.
     * @param \WP_Error       $error           Error.
     * @return array
     */
    private function handleCreateError(int $subscription_id, \WC_Order $order, MollieApiClient $client, \WP_Error $error): array
    {
        $data        = (array) $error->get_error_data();
        $http_status = (int) ($data['status'] ?? 0);
        $message     = $error->get_error_message();

        PaymentLoggingService::logPayment(
            self::GATEWAY_SLUG,
            $subscription_id,
            sprintf('Mollie renewal for order #%d failed with HTTP %d: %s', $order->get_id(), $http_status, $message),
            'error'
        );

        // Only these statuses PROVE Mollie rejected the request before creating
        // a payment. Everything else — transport failure (0), 409 (identical
        // request in flight), 400 (idempotency key replayed with different
        // params, which implies an earlier create), and every 5xx (a gateway
        // or proxy error AFTER Mollie may have accepted the create) — leaves
        // the outcome unknown and must never release the attempt.
        $proven_no_payment = in_array($http_status, [401, 403, 404, 422], true);

        if (! $proven_no_payment) {
            $verification = $this->verifyRecentChargeForOrder($subscription_id, $order);

            if (! empty($verification['charged'])) {
                $transaction_id = (string) $verification['transaction_id'];
                if (!$this->completeRenewal($subscription_id, $order, $transaction_id, $verification['raw'] ?? [])) {
                    return $this->buildPending($transaction_id, __('The reconciled Mollie payment could not be authorized against this renewal.', 'arraysubs'));
                }

                return $this->buildSuccess($transaction_id, __('The Mollie request failed but the payment succeeded and was reconciled.', 'arraysubs'), $verification['raw'] ?? []);
            }

            // A conclusive "no payment exists" answer releases the attempt so
            // the next dunning try charges normally instead of waiting out a
            // three-day reconcile window for nothing. A payment found whose
            // money went back in full is an earlier one: the newer payment
            // this request may have created would have been found first.
            if (! empty($verification['conclusive']) && (empty($verification['found']) || ! empty($verification['returned']))) {
                ChargeAttemptGuard::closeAttempt($order, '');

                return $this->buildFailure('processing_error', $message);
            }

            // The payment this request created reached Mollie after all and
            // is still in flight: record it like a created one, so its
            // webhooks and later runs resolve it and the Pay page takes no
            // second payment while it settles.
            $found_payment_id = (string) ($verification['transaction_id'] ?? '');

            // Created after all, and already failed (a card declined at once):
            // a conclusive non-charge with its real reason.
            if (
                ! empty($verification['found'])
                && 0 === strpos($found_payment_id, 'tr_')
                && in_array((string) ($verification['raw']['status'] ?? ''), $this->failed_statuses, true)
            ) {
                $failed_payment = $client->get('payments/' . rawurlencode($found_payment_id));
                $failed_payment = is_array($failed_payment) ? $failed_payment : (array) ($verification['raw'] ?? []);

                ChargeAttemptGuard::closeAttempt($order, '');
                $this->bumpAttemptSequence($order);

                return $this->buildFailure(
                    MollieFailureClassifier::code($failed_payment),
                    sprintf(
                        /* translators: %s: Mollie payment status and failure reason */
                        __('Mollie could not take the renewal payment (%s).', 'arraysubs'),
                        MollieFailureClassifier::reason($failed_payment)
                    ),
                    $found_payment_id,
                    $this->summarizePayment($failed_payment)
                );
            }

            if (
                ! empty($verification['found'])
                && 0 === strpos($found_payment_id, 'tr_')
                && ! in_array((string) ($verification['raw']['status'] ?? ''), $this->failed_statuses, true)
            ) {
                $this->storePaymentMeta($order, [
                    'id'        => $found_payment_id,
                    'mode'      => (string) ($verification['raw']['mode'] ?? ''),
                    'mandateId' => (string) ($verification['raw']['mandate_id'] ?? ''),
                ]);
                ChargeAttemptGuard::closeAttempt($order, $found_payment_id);
                $this->markOrderPendingDeadline(
                    $order,
                    'directdebit' === (string) ($verification['raw']['method'] ?? '') ? self::SEPA_PENDING_DAYS : self::CARD_PENDING_DAYS
                );
                $this->noteAdoptedLostCreatePayment($subscription_id, $order, $found_payment_id);

                return $this->buildPending($found_payment_id, __('Renewal charge submitted to Mollie; awaiting confirmation.', 'arraysubs'), $verification['raw'] ?? []);
            }

            // The attempt marker stays open and the deadline makes the order
            // visible to the sweeper; nothing charges until this resolves.
            $this->markOrderPendingDeadline($order, self::CARD_PENDING_DAYS);

            return $this->buildPending('', __('Could not confirm the Mollie renewal charge. It will be reconciled before it is charged again.', 'arraysubs'));
        }

        // The request never created a payment: safe to release the attempt so
        // the next dunning try can charge normally.
        ChargeAttemptGuard::closeAttempt($order, '');

        if (401 === $http_status || 403 === $http_status) {
            return $this->buildFailure('processing_error', __('Mollie rejected the store\'s API credentials.', 'arraysubs'));
        }

        if (404 === $http_status) {
            if (! $this->markNeedsPaymentMethod($subscription_id, __('Mollie no longer recognises the customer or mandate behind this subscription.', 'arraysubs'))) {
                return $this->buildFailure(
                    'processing_error',
                    __('Could not save the Mollie payment-method-required status. The renewal was not charged.', 'arraysubs')
                );
            }

            return $this->buildFailure('invalid_card', __('Mollie no longer recognises the customer or mandate behind this subscription.', 'arraysubs'));
        }

        return $this->buildFailure('processing_error', $message);
    }

    /**
     * Reconcile a renewal order that already carries a Mollie payment ID.
     *
     * @param int             $subscription_id Subscription ID.
     * @param \WC_Order       $order           Renewal order.
     * @param MollieApiClient $client          API client.
     * @param string          $payment_id      Stored payment ID.
     * @return array|null Result for a paid, pending, or unreadable payment; null
     *                    when the payment ended without charging and was cleared,
     *                    so the caller can create a fresh one.
     */
    private function resolveExistingPayment(int $subscription_id, \WC_Order $order, MollieApiClient $client, string $payment_id): ?array
    {
        $payment = $client->get('payments/' . rawurlencode($payment_id));

        if (is_wp_error($payment)) {
            // The payment exists on the order but could not be looked up: its
            // outcome is unknown, so stay pending and let the sweeper retry the
            // lookup rather than reporting a failure that starts dunning.
            $this->markOrderPendingDeadline($order, self::CARD_PENDING_DAYS);

            return $this->buildPending(
                $payment_id,
                __('This renewal already has a Mollie payment that could not be looked up, so it was not charged again.', 'arraysubs')
            );
        }

        $status   = (string) ($payment['status'] ?? '');
        $returned = $this->paymentMoneyReturned($payment);

        // Mollie keeps a payment `paid` after refunding or charging it back in
        // full. Such a payment no longer pays the renewal: it is forgotten
        // below like a failed one, and a fresh payment is created.
        if (in_array($status, $this->paid_statuses, true) && ! $returned) {
            if (!$this->completeRenewal($subscription_id, $order, $payment_id, $this->summarizePayment($payment))) {
                return $this->buildPending($payment_id, __('The stored Mollie payment does not match this renewal.', 'arraysubs'));
            }

            return $this->buildSuccess($payment_id, __('This renewal was already paid at Mollie.', 'arraysubs'), $this->summarizePayment($payment));
        }

        if (in_array($status, $this->pending_statuses, true)) {
            $this->markOrderPendingDeadline(
                $order,
                'directdebit' === (string) ($payment['method'] ?? '') ? self::SEPA_PENDING_DAYS : self::CARD_PENDING_DAYS
            );

            return $this->buildPending($payment_id, __('This renewal is already in progress at Mollie.', 'arraysubs'), $this->summarizePayment($payment));
        }

        // The earlier attempt is terminally failed, or its money went back:
        // clear every reference so this run creates a fresh payment instead of
        // resolving the dead one over and over. The deadline goes too, or the
        // sweeper would fire a second failure event days after dunning
        // handled this.
        $this->clearTerminalPayment($order, $payment_id);

        PaymentLoggingService::logPayment(
            self::GATEWAY_SLUG,
            $subscription_id,
            $returned
                ? sprintf(
                    'Previous Mollie payment %1$s for renewal order #%2$d was refunded or charged back in full; creating a fresh payment.',
                    $payment_id,
                    $order->get_id()
                )
                : sprintf(
                    'Previous Mollie payment %1$s for renewal order #%2$d ended as %3$s; creating a fresh payment.',
                    $payment_id,
                    $order->get_id(),
                    MollieFailureClassifier::reason($payment)
                )
        );

        return null;
    }

    /**
     * Whether Mollie has given a payment's money back in full: refunded,
     * charged back, or both. Mollie keeps such a payment's status `paid`.
     *
     * @param array<string, mixed> $payment Mollie payment.
     * @return bool
     */
    private function paymentMoneyReturned(array $payment): bool
    {
        $amount   = round((float) ($payment['amount']['value'] ?? 0), 2);
        $returned = round(
            (float) ($payment['amountRefunded']['value'] ?? 0) + (float) ($payment['amountChargedBack']['value'] ?? 0),
            2
        );

        return $amount > 0 && $returned >= $amount;
    }

    /**
     * Log a Mollie payment found and recorded after its create response was
     * lost, and keep it as the subscription's latest gateway transaction, as
     * a created pending payment is.
     *
     * @param int       $subscription_id Subscription ID.
     * @param \WC_Order $order           Renewal order.
     * @param string    $payment_id      Mollie payment ID.
     * @return void
     */
    private function noteAdoptedLostCreatePayment(int $subscription_id, \WC_Order $order, string $payment_id): void
    {
        PaymentLoggingService::logPayment(
            self::GATEWAY_SLUG,
            $subscription_id,
            sprintf('Found Mollie payment %s for renewal order #%d after its create response was lost; tracking it until it settles.', $payment_id, $order->get_id())
        );

        if (! $this->persistGatewayMetadata($subscription_id, ['_last_gateway_transaction_id' => $payment_id])) {
            $this->queueGatewayMetaRepair($subscription_id, $order);
        }
    }

    /**
     * Forget a renewal order's terminally failed Mollie payment.
     *
     * The next attempt then creates a fresh payment. The idempotency key is
     * salted as well, or Mollie's one-hour cache would replay the dead payment.
     * While pending, the payment also stood as the order's transaction: left
     * there, the unpaid renewal would count as paid, so its retry would start
     * a second order for the cycle and Retry Payment would find none to retry.
     *
     * @param \WC_Order $order      Renewal order.
     * @param string    $payment_id The failed payment's ID.
     * @return void
     */
    private function clearTerminalPayment(\WC_Order $order, string $payment_id): void
    {
        if ('' !== $payment_id && ! $order->is_paid() && hash_equals($payment_id, (string) $order->get_transaction_id())) {
            $order->set_transaction_id('');
        }

        $order->delete_meta_data('_mollie_payment_id');
        $order->delete_meta_data('_arraysubs_pending_transaction_id');
        $order->delete_meta_data('_arraysubs_pending_deadline');
        $order->save();

        $this->bumpAttemptSequence($order);
    }

    public function setupTrialPaymentMethod(\WC_Order $order, int $subscription_id, array $trial_data): array
    {
        unset($trial_data);

        $this->captureContextFromOrder($order, $subscription_id);

        $mandate_id  = (string) get_post_meta($subscription_id, '_gateway_mandate_id', true);
        $method      = (string) $order->get_payment_method();

        // A trial only works on a method that accepts Mollie's zero-amount first
        // payment — card and PayPal. The checkout method list is already filtered
        // to those while a trial is in the cart, so reaching here on another
        // method means something bypassed that, and it must not be reported as a
        // completed setup: no mandate exists, so no renewal could ever be charged.
        if (
            '' === $mandate_id
            && class_exists(MollieTrialAvailability::class)
            && ! MollieTrialAvailability::methodSupportsTrial($method)
        ) {
            return [
                'success'                  => false,
                'remote_customer_id'       => (string) get_post_meta($subscription_id, '_gateway_customer_id', true),
                'remote_payment_method_id' => '',
                'message'                  => __('This Mollie payment method cannot start a free trial because it needs a real first payment to authorise future charges. Please choose a card or PayPal.', 'arraysubs'),
                'raw'                      => [],
            ];
        }

        return [
            'success'                  => true,
            'remote_customer_id'       => (string) get_post_meta($subscription_id, '_gateway_customer_id', true),
            'remote_payment_method_id' => (string) get_post_meta($subscription_id, '_gateway_payment_method_id', true),
            'message'                  => '' !== $mandate_id
                ? __('The Mollie mandate for this trial is in place.', 'arraysubs')
                : __('Mollie mandate setup is handled by the Mollie checkout flow.', 'arraysubs'),
            'raw'                      => [],
        ];
    }

    public function capturePaymentContext(\WC_Order $order, int $subscription_id): array
    {
        if (GatewayMetaStore::isDetached($subscription_id)) {
            return $this->buildDetachedCaptureResult();
        }

        if ('yes' === (string) $order->get_meta('_is_renewal_order', true)) {
            return $this->captureRenewalPaymentContext($order, $subscription_id);
        }

        return (new MollieOrderContextBridge(false))->capture($order, $subscription_id);
    }

    /**
     * Repair metadata from a renewal order created and charged by this delegate.
     *
     * The order marker is load-bearing: a customer-paid manual renewal must
     * never be adopted as a reusable mandate. This method performs no provider
     * mutation and no order or lifecycle transition, so scheduled retries can
     * safely call it after a known charge result.
     *
     * @param \WC_Order $order           Exact linked renewal order.
     * @param int       $subscription_id Subscription ID.
     * @return array Standard gateway-context capture result.
     */
    private function captureRenewalPaymentContext(\WC_Order $order, int $subscription_id): array
    {
        if (
            self::GATEWAY_SLUG !== (string) $order->get_meta(ChargeAttemptGuard::META_ATTEMPT_GATEWAY, true)
            || ! in_array(
                $subscription_id,
                PaymentMetaNormalizer::findSubscriptionIdsForOrder($order->get_id()),
                true
            )
        ) {
            return $this->buildContextCaptureFailure(
                __('The renewal order is not an exact Mollie automatic-payment match.', 'arraysubs')
            );
        }

        $payment_id = (string) (
            $order->get_meta('_mollie_payment_id', true)
            ?: $order->get_meta('_arraysubs_pending_transaction_id', true)
            ?: ChargeAttemptGuard::attemptResult($order)
            ?: $order->get_transaction_id()
        );
        $mandate_id = (string) $order->get_meta('_mollie_mandate_id', true);
        $method     = (string) $order->get_meta('_arraysubs_mollie_payment_method', true);
        $mode       = (string) $order->get_meta('_mollie_payment_mode', true);
        $meta       = [
            '_payment_gateway'     => self::GATEWAY_SLUG,
            '_gateway_host_plugin' => self::GATEWAY_SLUG,
        ];

        if ('' !== $payment_id) {
            $meta['_last_gateway_transaction_id'] = $payment_id;
        }

        if ('' !== $mandate_id) {
            $meta['_gateway_mandate_id']        = $mandate_id;
            $meta['_gateway_payment_method_id'] = $mandate_id;
        }

        if ('' !== $method) {
            $meta['_payment_method_type'] = $method;
        }

        if (in_array($mode, ['test', 'live'], true)) {
            $meta['_gateway_environment'] = $mode;
        }

        if (2 === count($meta)) {
            return $this->buildContextCaptureFailure(
                __('The renewal order has no Mollie metadata to repair.', 'arraysubs')
            );
        }

        if (! $this->persistGatewayMetadata($subscription_id, $meta)) {
            return $this->buildContextCaptureFailure(
                __('Mollie renewal metadata could not be persisted.', 'arraysubs')
            );
        }

        return [
            'success'                  => true,
            'gateway_slug'             => self::GATEWAY_SLUG,
            'remote_customer_id'       => (string) get_post_meta($subscription_id, '_gateway_customer_id', true),
            'remote_payment_method_id' => $mandate_id,
            'remote_transaction_id'    => $payment_id,
            'brand'                    => (string) get_post_meta($subscription_id, '_payment_method_brand', true),
            'last4'                    => (string) get_post_meta($subscription_id, '_payment_method_last4', true),
            'payment_method_type'      => $method,
            'message'                  => __('Mollie renewal metadata repaired.', 'arraysubs'),
            'raw'                      => [],
        ];
    }

    /**
     * Build a standardized context-capture failure response.
     *
     * @param string $message Failure message.
     * @return array
     */
    private function buildContextCaptureFailure(string $message): array
    {
        return [
            'success'                  => false,
            'gateway_slug'             => self::GATEWAY_SLUG,
            'remote_customer_id'       => '',
            'remote_payment_method_id' => '',
            'remote_transaction_id'    => '',
            'brand'                    => '',
            'last4'                    => '',
            'payment_method_type'      => '',
            'message'                  => $message,
            'raw'                      => [],
        ];
    }

    public function captureContextFromOrder(\WC_Order $order, int $subscription_id): void
    {
        $this->capturePaymentContext($order, $subscription_id);
    }

    public function retryOfficialMetadataEvent(string $event_id, int $subscription_id, \WC_Order $order): array
    {
        return ['success' => false, 'message' => __('Mollie has no official event retry path.', 'arraysubs')];
    }

    public function cancelRemoteBillingContext(int $subscription_id, array $context = []): array
    {
        // The mandate is the customer's standing authorization and may back
        // other subscriptions, so it is never revoked from here.
        // ArraySubs owns the recurring schedule; preserving local context lets
        // core perform its serialized detach after this explicit no-op result.
        if (true === ($context['preserve_local_context'] ?? false)) {
            return [
                'success' => true,
                'outcome' => GatewayRemoteCancellation::OUTCOME_NOT_REQUIRED,
                'message' => __('Mollie has no provider-owned subscription to cancel.', 'arraysubs'),
                'raw'     => [],
            ];
        }

        if (! $this->persistGatewayMetadata($subscription_id, ['_gateway_status' => 'inactive'])) {
            return [
                'success'    => false,
                'outcome'    => 'failed',
                'error_code' => 'local_persistence_failed',
                'message'    => __('Mollie billing context could not be marked inactive locally.', 'arraysubs'),
                'raw'        => [],
            ];
        }

        PaymentLoggingService::logPayment(
            self::GATEWAY_SLUG,
            $subscription_id,
            __('Mollie billing context marked inactive locally. The customer\'s mandate remains valid at Mollie.', 'arraysubs')
        );

        return [
            'success' => true,
            'outcome' => GatewayRemoteCancellation::OUTCOME_NOT_REQUIRED,
            'message' => __('Mollie billing context marked inactive locally.', 'arraysubs'),
            'raw'     => [],
        ];
    }

    public function isRemoteBillingCancellationSatisfied(int $subscription_id): bool
    {
        return true;
    }

    /**
     * Build a successful no-op for an intentionally detached subscription.
     *
     * @return array
     */
    private function buildDetachedCaptureResult(): array
    {
        return [
            'success'                  => true,
            'skipped'                  => true,
            'gateway_slug'             => self::GATEWAY_SLUG,
            'remote_customer_id'       => '',
            'remote_payment_method_id' => '',
            'remote_transaction_id'    => '',
            'brand'                    => '',
            'last4'                    => '',
            'payment_method_type'      => '',
            'message'                  => __('Mollie context capture was skipped because the subscription is detached.', 'arraysubs'),
            'raw'                      => [],
        ];
    }

    public function pauseRemoteBillingContext(int $subscription_id, array $context = []): array
    {
        return ['success' => false, 'message' => __('Mollie has no billing agreement to pause; the schedule is managed by ArraySubs.', 'arraysubs'), 'raw' => []];
    }

    public function resumeRemoteBillingContext(int $subscription_id, array $context = []): array
    {
        return ['success' => false, 'message' => __('Mollie has no paused billing object to resume; the schedule is managed by ArraySubs.', 'arraysubs'), 'raw' => []];
    }

    public function restoreScheduledCancel(int $subscription_id, array $context = []): array
    {
        return ['success' => false, 'message' => __('Mollie does not hold scheduled cancellations for ArraySubs subscriptions.', 'arraysubs'), 'raw' => []];
    }

    /**
     * Retry rules for this gateway's renewals.
     *
     * ArraySubs owns the billing clock here, so it owns dunning too: the ladder
     * comes from the store's own retry settings rather than being hardcoded. The
     * engine has to stay local — there is no provider Invoice object for a
     * provider-side retry service to act on — but the *shape* of the ladder is
     * the merchant's decision.
     *
     * @return array{enabled: bool, max_attempts: int, interval_seconds: int, intervals: array<int, int>}
     */
    public function getRetryConfig(): array
    {
        $settings = Config::get('settings.payment_retry', []);
        $settings = is_array($settings) ? $settings : [];

        $intervals = function_exists('arraysubs_normalize_retry_intervals')
            ? arraysubs_normalize_retry_intervals($settings['interval_hours'] ?? [24, 24, 24])
            : [DAY_IN_SECONDS, DAY_IN_SECONDS, DAY_IN_SECONDS];

        return [
            'enabled'              => true,
            'max_attempts'         => count($intervals),
            'interval_seconds'     => $intervals[0],
            'intervals'            => $intervals,
        ];
    }

    public function publishRetryConfigForSubscription(array $config, int $subscription_id): array
    {
        $slug = (string) get_post_meta($subscription_id, '_payment_gateway', true);

        return in_array($slug, array_merge([self::GATEWAY_SLUG], $this->getGatewayAliases()), true)
            ? array_merge($config, $this->getRetryConfig())
            : $config;
    }

    public function formatPaymentMethodForDisplay(int $subscription_id): array
    {
        $method = (string) get_post_meta($subscription_id, '_payment_method_type', true);
        $brand  = (string) get_post_meta($subscription_id, '_payment_method_brand', true);
        $last4  = (string) get_post_meta($subscription_id, '_payment_method_last4', true);
        $month  = (int) get_post_meta($subscription_id, '_payment_method_expiry_month', true);
        $year   = (int) get_post_meta($subscription_id, '_payment_method_expiry_year', true);
        $expiry = ($month > 0 && $year > 0) ? sprintf('%02d/%d', $month, $year) : '';

        if ('directdebit' === $method) {
            $title = '' !== $last4
                ? sprintf(
                    /* translators: %s: last 4 digits of the IBAN */
                    __('SEPA Direct Debit ending in %s', 'arraysubs'),
                    $last4
                )
                : __('SEPA Direct Debit mandate', 'arraysubs');
        } elseif ('' !== $last4) {
            $title = sprintf(
                /* translators: 1: card brand, 2: last 4 digits */
                __('%1$s ending in %2$s', 'arraysubs'),
                ucfirst($brand ?: __('Card', 'arraysubs')),
                $last4
            );
        } else {
            $title = __('Mollie mandate', 'arraysubs');
        }

        return [
            'gateway'     => self::GATEWAY_SLUG,
            'title'       => $title,
            'kind'        => 'directdebit' === $method ? 'bank_account' : 'card',
            'brand'       => $brand,
            'last4'       => $last4 ?: '****',
            'expiry'      => $expiry,
            'is_expired'  => $this->isExpired($month, $year),
            'can_update'  => false,
            'update_url'  => '',
            'update_type' => '',
        ];
    }

    public function getPaymentMethodUpdateMechanism(int $subscription_id, array $context = []): array
    {
        return [
            'success' => false,
            'type'    => '',
            'url'     => '',
            'message' => $this->getUnsupportedCapabilityMessages()['payment_method_update'],
            'raw'     => [],
        ];
    }

    public function verifyWebhookSignature(\WP_REST_Request $request): bool
    {
        $this->verified_payment = null;
        $this->verified_mode    = '';

        // Mollie's classic webhook is unsigned by design: it carries only a
        // payment ID, and authenticity is established by fetching that payment
        // with the store's own secret API key. An ID that does not resolve in
        // our account is not ours.
        $payment_id = (string) $request->get_param('id');

        if (1 !== preg_match('/^tr_[A-Za-z0-9]+$/', $payment_id)) {
            return false;
        }

        // The endpoint is public and every verification costs an outbound API
        // call. A single fixed-key counter caps the amplification a flood of
        // made-up IDs can produce, without letting the flood itself grow the
        // options table one transient per ID.
        if (! $this->webhookLookupAllowed()) {
            return false;
        }

        foreach ($this->candidateModes() as $mode) {
            $client = MollieApiClient::forMode($mode);

            if (! $client) {
                continue;
            }

            $payment = $client->get('payments/' . rawurlencode($payment_id));

            if (! is_wp_error($payment) && ! empty($payment['id'])) {
                $this->verified_payment = $payment;
                $this->verified_mode    = $mode;

                return true;
            }
        }

        return false;
    }

    /**
     * Cap Mollie webhook verification lookups per time window.
     *
     * Legitimate traffic is one delivery (plus a handful of retries) per
     * payment event; the cap only exists to blunt floods of forged IDs.
     *
     * Sized for renewal-day bursts: with Renewal Sync concentrating renewals
     * onto shared billing days, a large store legitimately produces tens of
     * thousands of Mollie webhooks in a day. The old 120/10min ceiling
     * (~17k/day) rejected legitimate settlement webhooks faster than Mollie's
     * retry window could re-deliver them. 600/10min (~86k/day) absorbs a 50k
     * renewal day while remaining a hard global cap against forged-ID floods
     * (each forged ID still costs at most two API lookups). The counter stays
     * GLOBAL on purpose — per-order scoping would let an attacker rotate IDs
     * around the cap. The filter can raise it further but never below 120.
     *
     * @return bool
     */
    private function webhookLookupAllowed(): bool
    {
        /**
         * Filter the Mollie webhook verification lookup cap per 10-minute window.
         *
         * @param int $limit          Maximum verification lookups per window.
         * @param int $window_seconds The window length in seconds.
         */
        $limit = (int) apply_filters('arraysubs_mollie_webhook_lookup_limit', 600, 10 * MINUTE_IN_SECONDS);
        $limit = max(120, (int) apply_filters('arraysubspro_mollie_webhook_lookup_limit', $limit, 10 * MINUTE_IN_SECONDS));

        $count = (int) get_transient('arraysubs_mollie_wh_lookups');

        if ($count >= $limit) {
            PaymentLoggingService::logWebhook(
                self::GATEWAY_SLUG,
                'warning',
                sprintf(
                    'Mollie webhook verification rate limit reached (%d per 10 minutes); further deliveries in this window are rejected and Mollie will retry them. Raise arraysubspro_mollie_webhook_lookup_limit if this recurs on renewal days.',
                    $limit
                )
            );

            return false;
        }

        set_transient('arraysubs_mollie_wh_lookups', $count + 1, 10 * MINUTE_IN_SECONDS);

        return true;
    }

    public function parseWebhook(\WP_REST_Request $request): array
    {
        $payment = $this->verified_payment;

        if (! is_array($payment)) {
            return [
                'success'               => false,
                'gateway_event_id'      => '',
                'gateway_event_type'    => '',
                'normalized_event_type' => '',
                'occurred_at'           => 0,
                'payload'               => [],
                'raw_body'              => '',
            ];
        }

        $event_type = $this->deriveEventType($payment);

        return [
            'success'               => true,
            // Mollie sends no event ID, so derive one that is stable for a
            // given payment in a given observable state.
            'gateway_event_id'      => $this->buildEventId($payment, $event_type),
            'gateway_event_type'    => $event_type,
            'normalized_event_type' => $this->normalizeEventType($event_type),
            'occurred_at'           => time(),
            'payload'               => $payment,
            'raw_body'              => '',
        ];
    }

    public function resolveEntityIds(array $parsed_webhook): array
    {
        $payload  = $parsed_webhook['payload'] ?? [];
        $metadata = is_array($payload['metadata'] ?? null) ? $payload['metadata'] : [];
        $result   = ['subscription_id' => 0, 'order_id' => 0, 'customer_id' => 0];

        if (! empty($metadata['order_id'])) {
            $result['order_id'] = absint($metadata['order_id']);
        }

        if (! empty($metadata['subscription_id'])) {
            $result['subscription_id'] = absint($metadata['subscription_id']);
        }

        if ($result['order_id'] <= 0 && ! empty($payload['id'])) {
            $order = $this->findOrderByPaymentId((string) $payload['id']);

            if ($order instanceof \WC_Order) {
                $result['order_id'] = $order->get_id();
            }
        }

        if ($result['order_id'] > 0) {
            $subscription_ids = PaymentMetaNormalizer::findSubscriptionIdsForOrder($result['order_id']);

            if (
                $result['subscription_id'] > 0
                && in_array($result['subscription_id'], $subscription_ids, true)
            ) {
                $result['subscription_id'] = (int) $result['subscription_id'];
            } elseif (1 === count($subscription_ids)) {
                $result['subscription_id'] = (int) $subscription_ids[0];
            } else {
                $result['subscription_id'] = 0;
            }
        }

        if ($result['subscription_id'] <= 0 && ! empty($payload['customerId'])) {
            $result['subscription_id'] = PaymentMetaNormalizer::findSubscriptionByGatewayCustomer((string) $payload['customerId'], self::GATEWAY_SLUG);
        }

        if ($result['order_id'] <= 0 && $result['subscription_id'] > 0) {
            $result['order_id'] = PaymentMetaNormalizer::findOrderForSubscription($result['subscription_id'], 'renewal')
                ?: PaymentMetaNormalizer::findOrderForSubscription($result['subscription_id'], 'initial');
        }

        if ($result['subscription_id'] > 0) {
            $result['customer_id'] = absint(get_post_meta($result['subscription_id'], '_customer_id', true));
        }

        return $result;
    }

    public function normalizeEventType(string $gateway_event_type): string
    {
        $map = [
            'payment.paid'         => self::EVENT_PAYMENT_SUCCEEDED,
            'payment.failed'       => self::EVENT_PAYMENT_FAILED,
            'payment.canceled'     => self::EVENT_PAYMENT_FAILED,
            'payment.expired'      => self::EVENT_PAYMENT_FAILED,
            'payment.refunded'     => self::EVENT_REFUND_CREATED,
            'chargeback.received'  => self::EVENT_DISPUTE_CREATED,
        ];

        return $map[$gateway_event_type] ?? '';
    }

    public function isDuplicateEvent(string $event_id): bool
    {
        if (! DatabaseMigration::tableExists()) {
            return false;
        }

        global $wpdb;
        $table = $wpdb->prefix . 'arraysubs_webhook_events';

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM {$table} WHERE gateway_slug = %s AND event_id = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                self::SECONDARY_WEBHOOK_SLUG,
                $event_id
            )
        ) > 0;
    }

    public function rememberEvent(string $event_id, string $event_type = ''): void
    {
        if (! DatabaseMigration::tableExists()) {
            return;
        }

        global $wpdb;
        $table = $wpdb->prefix . 'arraysubs_webhook_events';

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
        $wpdb->query(
            $wpdb->prepare(
                "INSERT IGNORE INTO {$table} (gateway_slug, event_id, event_type, processed_at) VALUES (%s, %s, %s, %s)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                self::SECONDARY_WEBHOOK_SLUG,
                sanitize_text_field($event_id),
                sanitize_text_field($event_type),
                current_time('mysql', true)
            )
        );
    }

    /**
     * Atomically claim a webhook event before its handler runs. See
     * WebhookRouter::process() — exactly one concurrent delivery wins the
     * INSERT IGNORE against the UNIQUE (gateway_slug, event_id) key.
     *
     * @param string $event_id   Gateway event ID.
     * @param string $event_type Gateway event type.
     * @return bool|null True = claimed; false = duplicate; null = table
     *                   unavailable/DB error (caller falls back to legacy flow).
     */
    public function claimEvent(string $event_id, string $event_type = ''): ?bool
    {
        if (! DatabaseMigration::tableExists()) {
            return null;
        }

        global $wpdb;
        $table = $wpdb->prefix . 'arraysubs_webhook_events';

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
        $result = $wpdb->query(
            $wpdb->prepare(
                "INSERT IGNORE INTO {$table} (gateway_slug, event_id, event_type, processed_at) VALUES (%s, %s, %s, %s)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                self::SECONDARY_WEBHOOK_SLUG,
                sanitize_text_field($event_id),
                sanitize_text_field($event_type),
                current_time('mysql', true)
            )
        );

        if (false === $result) {
            return null;
        }

        return $result > 0;
    }

    /**
     * Release a claimed webhook event so Mollie's redelivery can be
     * processed after a handler failure.
     *
     * @param string $event_id Gateway event ID.
     * @return void
     */
    public function releaseEvent(string $event_id): void
    {
        if (! DatabaseMigration::tableExists()) {
            return;
        }

        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
        $wpdb->delete(
            $wpdb->prefix . 'arraysubs_webhook_events',
            [
                'gateway_slug' => self::SECONDARY_WEBHOOK_SLUG,
                'event_id'     => sanitize_text_field($event_id),
            ],
            ['%s', '%s']
        );
    }

    public function handlePaymentSucceeded(array $context): array
    {
        $payload         = $context['payload'] ?? [];
        $order           = $context['order'] ?? null;
        $subscription_id = (int) ($context['subscription_id'] ?? 0);
        $payment_id      = (string) ($payload['id'] ?? '');

        // A payment no order of this store holds completes nothing, whatever
        // else entity resolution found: its metadata names an order this store
        // does not have (or no longer has), or it names no order at all. Nor
        // may it stand for a subscription's latest payment or be announced as
        // a success.
        if (! $order instanceof \WC_Order) {
            $named_order_id = (int) ($context['order_id'] ?? 0);
            $message        = $named_order_id > 0
                ? sprintf('Ignored Mollie payment %1$s: its order #%2$d does not exist in this store.', $payment_id, $named_order_id)
                : sprintf('Ignored Mollie payment %s: no order in this store holds it.', $payment_id);

            if ($subscription_id > 0) {
                PaymentLoggingService::logPayment(self::GATEWAY_SLUG, $subscription_id, $message, 'warning');
            } else {
                PaymentLoggingService::logWebhook(self::GATEWAY_SLUG, 'warning', $message);
            }

            return ['success' => true, 'ignored' => true, 'message' => 'Mollie payment is not for an order of this store; ignored'];
        }

        $belongs = $this->webhookPaymentBelongsToOrder($order, $payload);

        // The order was paid with this very payment, and its payment details
        // changed afterwards (gateway detached, another Mollie customer): a
        // late or repeated notification of a payment that was not taken twice.
        $paid_by_this_payment = $this->orderPaidWithPayment($order, $payment_id);

        // This renewal's own Mollie payment (a bank debit, say) settled while
        // the order was paid, or set to be paid, another way, such as on the
        // Pay page: the customer may pay twice. Being the renewal attempt's own
        // payment proves it is this renewal's, whatever the order says now.
        if (
            '' !== $payment_id
            && ! $paid_by_this_payment
            && hash_equals(ChargeAttemptGuard::attemptResult($order), $payment_id)
            && (! $belongs || ($order->is_paid() && ! hash_equals((string) $order->get_transaction_id(), $payment_id)))
        ) {
            if ($payment_id !== (string) $order->get_meta(self::PAID_AFTER_ORDER_META, true)) {
                $cancelled = $order->has_status('cancelled');

                // Note first: a repeated note beats a lost one.
                if ($cancelled) {
                    $order->add_order_note(sprintf(
                        /* translators: %s: Mollie payment ID */
                        __('Mollie payment %s settled after this renewal was cancelled. Refund it in your Mollie dashboard — the subscription was not reactivated.', 'arraysubs'),
                        $payment_id
                    ));
                } elseif ($order->is_paid()) {
                    $order->add_order_note(sprintf(
                        /* translators: %1$s: Mollie payment ID */
                        __('Mollie payment %1$s for this renewal was paid after the order had already been paid another way, so the customer may have paid twice. Check both payments and, if so, refund %1$s in your Mollie dashboard.', 'arraysubs'),
                        $payment_id
                    ));
                } else {
                    $order->add_order_note(sprintf(
                        /* translators: %s: Mollie payment ID */
                        __('Mollie took payment %s for this renewal, but the order was not marked paid because its payment details have changed since, such as another payment method chosen on the Pay page. Check the order before accepting another payment for it.', 'arraysubs'),
                        $payment_id
                    ));
                }

                $order->update_meta_data(self::PAID_AFTER_ORDER_META, $payment_id);
                $order->save();

                if ($subscription_id > 0) {
                    PaymentLoggingService::logPayment(
                        self::GATEWAY_SLUG,
                        $subscription_id,
                        $cancelled
                            ? sprintf('Late Mollie settlement %s arrived for cancelled renewal order #%d. Manual refund required.', $payment_id, $order->get_id())
                            : sprintf('Mollie payment %s for renewal order #%d settled while the order was paid or set to be paid another way. Manual check required.', $payment_id, $order->get_id()),
                        'warning'
                    );
                }
            }

            return ['success' => true, 'ignored' => true, 'message' => 'Mollie payment for a renewal paid another way recorded for a manual check'];
        }

        if (! $belongs) {
            // Entity resolution guessed an order that does not actually hold
            // this payment. Completing it would mark an unpaid renewal paid on
            // somebody else's money and overwrite its real transaction ID.
            PaymentLoggingService::logWebhook(
                self::GATEWAY_SLUG,
                'warning',
                $paid_by_this_payment
                    ? sprintf('Ignored Mollie payment %s for order #%d: the order was already paid with it.', $payment_id, $order->get_id())
                    : sprintf('Ignored Mollie payment %s for order #%d: the order does not reference this payment.', $payment_id, $order->get_id())
            );

            // Nor may it stand for the subscription's latest payment or be
            // announced as a success.
            return ['success' => true, 'ignored' => true, 'message' => 'Mollie payment does not belong to the resolved order; ignored'];
        }

        // Money that arrives for an already-cancelled subscription must not
        // silently extend it: the customer was told it ended.
        if ($order->has_status('cancelled')) {
            $order->add_order_note(sprintf(
                /* translators: %s: Mollie payment ID */
                __('Mollie payment %s settled after this renewal was cancelled. Refund it in your Mollie dashboard — the subscription was not reactivated.', 'arraysubs'),
                $payment_id
            ));

            if ($subscription_id > 0) {
                PaymentLoggingService::logPayment(
                    self::GATEWAY_SLUG,
                    $subscription_id,
                    sprintf('Late Mollie settlement %s arrived for cancelled renewal order #%d. Manual refund required.', $payment_id, $order->get_id()),
                    'warning'
                );
            }

            return ['success' => true, 'message' => 'Late settlement on cancelled order recorded for manual refund'];
        }

        $completion = ProviderPaymentCompletion::complete(
            $subscription_id,
            $order,
            [
                'transaction_id'               => $payment_id,
                'order_id'                     => $order->get_id(),
                'subscription_id'              => $subscription_id,
                'allowed_order_gateways'       => array_merge([self::GATEWAY_SLUG], $this->getGatewayAliases()),
                'allowed_subscription_gateways'=> array_merge([self::GATEWAY_SLUG], $this->getGatewayAliases()),
                'site_url'                     => (string) (($payload['metadata']['site_url'] ?? '') ?: ''),
                'amount'                       => (string) ($payload['amount']['value'] ?? ''),
                'currency'                     => (string) ($payload['amount']['currency'] ?? ''),
                'remote_customer_id'           => (string) ($payload['customerId'] ?? ''),
            ]
        );

        if (empty($completion['success'])) {
            return ['success' => false, 'message' => 'Mollie payment did not pass exact renewal authorization.'];
        }

        $this->storePaymentMeta($order, $payload);
        $order->delete_meta_data('_arraysubs_pending_deadline');
        $order->save();

        if ($subscription_id > 0) {
            if (! $this->persistGatewayMetadata(
                $subscription_id,
                ['_last_gateway_transaction_id' => $payment_id]
            )) {
                return ['success' => false, 'message' => 'Mollie payment metadata could not be persisted.'];
            }

            PaymentLoggingService::logPayment(
                self::GATEWAY_SLUG,
                $subscription_id,
                sprintf('Mollie confirmed payment for order #%d.', $order->get_id())
            );
        }

        do_action('arraysubs_gateway_payment_succeeded', $subscription_id, $order->get_id(), $payment_id, self::GATEWAY_SLUG);

        return ['success' => true, 'message' => 'Payment succeeded processed'];
    }

    public function handlePaymentFailed(array $context): array
    {
        $payload         = $context['payload'] ?? [];
        $order           = $context['order'] ?? null;
        $subscription_id = (int) ($context['subscription_id'] ?? 0);
        $payment_id      = (string) ($payload['id'] ?? '');
        $error_code      = MollieFailureClassifier::code($payload);

        $message = sprintf(
            /* translators: %s: Mollie payment status and failure reason */
            __('Mollie reported the renewal payment as %s.', 'arraysubs'),
            MollieFailureClassifier::reason($payload)
        );

        // As in handlePaymentSucceeded(): a payment no order of this store
        // holds fails no renewal. Reporting it would email "Payment failed"
        // for an order that does not exist.
        if (! $order instanceof \WC_Order) {
            $named_order_id = (int) ($context['order_id'] ?? 0);
            $ignored        = $named_order_id > 0
                ? sprintf('Ignored Mollie failure of payment %1$s: its order #%2$d does not exist in this store.', $payment_id, $named_order_id)
                : sprintf('Ignored Mollie failure of payment %s: no order in this store holds it.', $payment_id);

            if ($subscription_id > 0) {
                PaymentLoggingService::logPayment(self::GATEWAY_SLUG, $subscription_id, $ignored, 'warning');
            } else {
                PaymentLoggingService::logWebhook(self::GATEWAY_SLUG, 'warning', $ignored);
            }

            return ['success' => true, 'ignored' => true, 'message' => 'Mollie payment is not for an order of this store; ignored'];
        }

        // Only the order's CURRENT payment may act on it. A late webhook
        // for a superseded payment (its metadata still names this order)
        // must not wipe the deadline that is watching the live payment.
        $current_payment_id = (string) ($order->get_meta('_mollie_payment_id', true) ?: $order->get_transaction_id());

        if ('' === $payment_id || $payment_id !== $current_payment_id) {
            PaymentLoggingService::logWebhook(
                self::GATEWAY_SLUG,
                'info',
                sprintf('Ignored Mollie failure webhook for payment %s: order #%d is tracking payment %s.', $payment_id, $order->get_id(), $current_payment_id ?: 'none')
            );

            return ['success' => true, 'message' => 'Failure webhook for a superseded payment ignored'];
        }

        // Hold the lifecycle lock while the payment is cleared and the failure
        // recorded. If it is busy, nothing changes and Mollie redelivers.
        if ($subscription_id > 0 && ! ActionScheduler::acquireLock(ActionScheduler::HOOK_SUBSCRIPTION_MUTATION, [$subscription_id])) {
            return ['success' => false, 'message' => 'Subscription lifecycle is busy; Mollie will redeliver the failure.'];
        }

        try {
            // The payment is terminal, so the next attempt must create a fresh
            // one. Leaving it on the order made the first retry only rediscover
            // this failure without charging.
            $this->clearTerminalPayment($order, $payment_id);

            PaymentLoggingService::logPaymentFailure(self::GATEWAY_SLUG, $subscription_id, $order, $error_code, $message);

            // A renewal failure reported later gets the same treatment as one
            // returned while charging: classification, the retry ladder, and the
            // failure events and emails. Only ArraySubs' own recurring payment
            // is the renewal attempt's charge on the mandate the order records.
            $recorded = $subscription_id > 0
                ? (new RenewalProcessor())->recordProviderPaymentFailure(
                    $subscription_id,
                    $order,
                    $message,
                    $error_code,
                    $payment_id,
                    hash_equals(ChargeAttemptGuard::attemptResult($order), $payment_id)
                )
                : 'not_applicable';

            if ('busy' === $recorded) {
                return ['success' => false, 'message' => 'Subscription lifecycle is busy; Mollie will redeliver the failure.'];
            }

            if (! in_array($recorded, ['recorded', 'duplicate'], true)) {
                // Converge with the sweeper's missed-webhook path: the renewal is
                // terminally failed, so the order must say so instead of sitting
                // in a pending state nothing watches.
                if (! $order->has_status(['failed', 'cancelled', 'refunded']) && ! $order->is_paid()) {
                    $order->update_status('failed', $message);
                }

                do_action('arraysubs_gateway_payment_failed', $subscription_id, $order->get_id(), $message, self::GATEWAY_SLUG, $payment_id);
            }
        } finally {
            if ($subscription_id > 0) {
                ActionScheduler::releaseLock(ActionScheduler::HOOK_SUBSCRIPTION_MUTATION, [$subscription_id]);
            }
        }

        return ['success' => true, 'message' => 'Payment failure recorded'];
    }

    public function handlePaymentRequiresAction(array $context): array
    {
        // A recurring Mollie payment is merchant-initiated and never challenges.
        return ['success' => true, 'message' => 'Mollie recurring payments never require customer action'];
    }

    public function handlePaymentMethodUpdated(array $context): array
    {
        $payload         = $context['payload'] ?? [];
        $subscription_id = (int) ($context['subscription_id'] ?? 0);
        $mandate_id      = (string) ($payload['mandateId'] ?? '');

        if ($subscription_id <= 0 || '' === $mandate_id) {
            return ['success' => true, 'message' => 'No mandate change to record'];
        }

        if (! $this->persistGatewayMetadata(
            $subscription_id,
            [
                '_gateway_mandate_id'        => $mandate_id,
                '_gateway_payment_method_id' => $mandate_id,
                '_payment_method_updated_at' => current_time('mysql', true),
                '_payment_method_source'     => self::GATEWAY_SLUG,
            ]
        )) {
            return ['success' => false, 'message' => 'Mollie mandate metadata could not be persisted.'];
        }

        if (function_exists('arraysubs_reset_payment_retry_attempts')) {
            arraysubs_reset_payment_retry_attempts($subscription_id);
        }

        return ['success' => true, 'message' => 'Mandate updated'];
    }

    public function handleCardExpiring(array $context): array
    {
        // Mollie publishes no card-expiring event.
        return ['success' => true, 'message' => 'Mollie does not emit card expiry notifications'];
    }

    public function handleSubscriptionCancelled(array $context): array
    {
        return ['success' => true, 'message' => 'Mollie Subscriptions are not used by ArraySubs'];
    }

    // ─── Internals ───────────────────────────────────────────────────────────

    /**
     * Resolve which Mollie mode applies to a subscription.
     *
     * The order's own mode wins: a subscription created while the store was in
     * test mode must keep using the test key.
     *
     * @param int            $subscription_id Subscription ID.
     * @param \WC_Order|null $order           Renewal order.
     * @return string test|live
     */
    private function resolveMode(int $subscription_id, ?\WC_Order $order): string
    {
        if ($order instanceof \WC_Order) {
            $mode = (string) $order->get_meta('_mollie_payment_mode', true);

            if (in_array($mode, ['test', 'live'], true)) {
                return $mode;
            }
        }

        $mode = (string) get_post_meta($subscription_id, '_gateway_environment', true);

        if (in_array($mode, ['test', 'live'], true)) {
            return $mode;
        }

        $parent_order_id = PaymentMetaNormalizer::findOrderForSubscription($subscription_id, 'initial');
        if ($parent_order_id > 0) {
            $parent_order = wc_get_order($parent_order_id);

            if ($parent_order instanceof \WC_Order) {
                $mode = (string) $parent_order->get_meta('_mollie_payment_mode', true);

                if (in_array($mode, ['test', 'live'], true)) {
                    return $mode;
                }
            }
        }

        return MollieAvailability::getGlobalMode();
    }

    /**
     * Modes to try when verifying an inbound webhook.
     *
     * @return array<string>
     */
    private function candidateModes(): array
    {
        $global = MollieAvailability::getGlobalMode();

        return 'test' === $global ? ['test', 'live'] : ['live', 'test'];
    }

    /**
     * Build the deterministic idempotency key for a renewal order.
     *
     * Derived from the order plus a sequence that only advances after a
     * CONCLUSIVE terminal outcome. A lost response therefore replays the same
     * key (no double charge), while a retry after a proven decline mints a
     * fresh key instead of replaying the dead payment from Mollie's cache.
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
     * Get the ArraySubs webhook URL for Mollie.
     *
     * @return string
     */
    private function getWebhookUrl(): string
    {
        return rest_url('arraysubs/v1/webhooks/' . self::GATEWAY_SLUG);
    }

    /**
     * Write gateway identifiers onto a renewal order before charging it.
     *
     * @param \WC_Order $order           Renewal order.
     * @param int       $subscription_id Subscription ID.
     * @param array     $mandate         Resolved mandate.
     * @param string    $method          Mandate method.
     * @param string    $mode            Mollie mode.
     * @param string    $customer_id     Mollie customer ID.
     * @return void
     */
    private function prepareRenewalOrderMeta(\WC_Order $order, int $subscription_id, array $mandate, string $method, string $mode, string $customer_id): void
    {
        $wc_gateway_id = $this->resolveRenewalGatewayId($method, $order);

        if ('' !== $wc_gateway_id) {
            $order->set_payment_method($wc_gateway_id);

            $gateway = MollieAvailability::getHostGateway($wc_gateway_id);
            if ($gateway && method_exists($gateway, 'get_title')) {
                $order->set_payment_method_title((string) $gateway->get_title());
            }
        }

        $order->update_meta_data('_payment_gateway', self::GATEWAY_SLUG);
        $order->update_meta_data('_mollie_payment_mode', $mode);
        $order->update_meta_data('_mollie_customer_id', $customer_id);
        $order->update_meta_data('_mollie_mandate_id', $mandate['mandate_id']);
        $order->update_meta_data('_gateway_customer_id', $customer_id);
        $order->update_meta_data('_gateway_payment_method_id', $mandate['mandate_id']);

        // The host plugin's refund path checks _mollie_order_id first and would
        // route a Payments-API id into the Orders API branch, so it must stay
        // unset on anything we create.
        $order->delete_meta_data('_mollie_order_id');

        $order->save();
    }

    /**
     * Pick the WooCommerce gateway ID a renewal order should carry.
     *
     * Only a gateway that actually exists in this store can process a refund,
     * so an unregistered SEPA gateway falls back to the order's current one.
     *
     * @param string    $method Mollie method.
     * @param \WC_Order $order  Renewal order.
     * @return string
     */
    private function resolveRenewalGatewayId(string $method, \WC_Order $order): string
    {
        $candidate = MollieAvailability::GATEWAY_ID_PREFIX . $method;

        if ('' !== $method && MollieAvailability::getHostGateway($candidate)) {
            return $candidate;
        }

        $current = (string) $order->get_payment_method();

        return 0 === strpos($current, MollieAvailability::GATEWAY_ID_PREFIX) ? $current : '';
    }

    /**
     * Persist Mollie payment identifiers on an order.
     *
     * @param \WC_Order $order   Order.
     * @param array     $payment Mollie payment.
     * @return void
     */
    private function storePaymentMeta(\WC_Order $order, array $payment): void
    {
        $payment_id = (string) ($payment['id'] ?? '');

        if ('' === $payment_id) {
            return;
        }

        $order->update_meta_data('_mollie_payment_id', $payment_id);
        $order->update_meta_data('_arraysubs_pending_transaction_id', $payment_id);
        $order->update_meta_data('_last_gateway_transaction_id', $payment_id);
        $order->set_transaction_id($payment_id);

        $mode = (string) ($payment['mode'] ?? '');
        if ('' !== $mode) {
            $order->update_meta_data('_mollie_payment_mode', $mode);
        }

        $mandate_id = (string) ($payment['mandateId'] ?? '');
        if ('' !== $mandate_id) {
            $order->update_meta_data('_mollie_mandate_id', $mandate_id);
        }

        $order->save();
    }

    /**
     * Mark a renewal paid.
     *
     * @param int       $subscription_id Subscription ID.
     * @param \WC_Order $order           Renewal order.
     * @param string    $payment_id      Mollie payment ID.
     * @param array     $raw             Summarized payment.
     * @return bool True when exact provider evidence completed the order.
     */
    private function completeRenewal(int $subscription_id, \WC_Order $order, string $payment_id, array $raw = []): bool
    {
        $completion = ProviderPaymentCompletion::complete(
            $subscription_id,
            $order,
            [
                'transaction_id'              => $payment_id,
                'order_id'                    => $order->get_id(),
                'subscription_id'             => $subscription_id,
                'allowed_order_gateways'      => array_merge([self::GATEWAY_SLUG], $this->getGatewayAliases()),
                'allowed_subscription_gateways'=> array_merge([self::GATEWAY_SLUG], $this->getGatewayAliases()),
                'site_url'                    => arraysubs_get_site_identity_url(),
                'amount'                      => (string) ($raw['amount'] ?? ''),
                'currency'                    => (string) ($raw['currency'] ?? ''),
                'remote_customer_id'          => (string) ($raw['customer_id'] ?? ''),
            ]
        );

        if (empty($completion['success'])) {
            PaymentLoggingService::logPayment(
                self::GATEWAY_SLUG,
                $subscription_id,
                sprintf('Rejected Mollie renewal completion (%s).', sanitize_key((string) ($completion['error_code'] ?? 'unknown'))),
                'error'
            );
            return false;
        }

        $order->delete_meta_data('_arraysubs_pending_deadline');

        // Reconciled orders may never have gone through storePaymentMeta();
        // without the payment reference on the order the host plugin cannot
        // refund it later.
        if (0 === strpos($payment_id, 'tr_') && '' === (string) $order->get_meta('_mollie_payment_id', true)) {
            $order->update_meta_data('_mollie_payment_id', sanitize_text_field($payment_id));
            $order->update_meta_data('_last_gateway_transaction_id', sanitize_text_field($payment_id));
            $order->set_transaction_id(sanitize_text_field($payment_id));

            $mode = (string) ($raw['mode'] ?? '');
            if ('' !== $mode) {
                $order->update_meta_data('_mollie_payment_mode', $mode);
            }
        }

        $order->save();

        ChargeAttemptGuard::closeAttempt($order, $payment_id);

        if (! $this->persistGatewayMetadata(
            $subscription_id,
            ['_last_gateway_transaction_id' => $payment_id]
        )) {
            $this->queueGatewayMetaRepair($subscription_id, $order);
        }

        return true;
    }

    /**
     * Whether the order's payment method is one this delegate answers for.
     *
     * @param \WC_Order $order Order.
     * @return bool
     */
    private function orderUsesThisGateway(\WC_Order $order): bool
    {
        return in_array(
            sanitize_key((string) $order->get_payment_method()),
            array_merge([self::GATEWAY_SLUG], $this->getGatewayAliases()),
            true
        );
    }

    /**
     * Whether a Mollie payment is the one the order was paid with: the order
     * is paid, still on Mollie, and holds the payment as its transaction.
     *
     * @param \WC_Order $order      Order.
     * @param string    $payment_id Mollie payment ID.
     * @return bool
     */
    private function orderPaidWithPayment(\WC_Order $order, string $payment_id): bool
    {
        return '' !== $payment_id
            && $order->is_paid()
            && hash_equals((string) $order->get_transaction_id(), $payment_id)
            && $this->orderUsesThisGateway($order);
    }

    /**
     * Whether a webhook payment payload genuinely belongs to an order.
     *
     * Entity resolution falls back to "the subscription's newest order" when
     * the payment ID cannot be matched directly, and that guess must never be
     * enough to mark an order paid.
     *
     * @param \WC_Order $order   Resolved order.
     * @param array     $payload Mollie payment payload.
     * @return bool
     */
    private function webhookPaymentBelongsToOrder(\WC_Order $order, array $payload): bool
    {
        $payment_id = (string) ($payload['id'] ?? '');

        if ('' === $payment_id) {
            return false;
        }

        if (! $this->orderUsesThisGateway($order)) {
            return false;
        }

        // Otherwise the payment must claim the order in its own metadata, come
        // from this site, match the order's mode and carry the order's amount.
        $metadata = is_array($payload['metadata'] ?? null) ? $payload['metadata'] : [];

        if ((string) ($metadata['order_id'] ?? '') !== (string) $order->get_id()) {
            return false;
        }

        $subscription_ids = PaymentMetaNormalizer::findSubscriptionIdsForOrder($order->get_id());
        if (
            1 !== count($subscription_ids)
            || (string) ($metadata['subscription_id'] ?? '') !== (string) $subscription_ids[0]
        ) {
            return false;
        }

        $stored_customer = (string) get_post_meta((int) $subscription_ids[0], '_gateway_customer_id', true);
        if (
            '' === $stored_customer
            || '' === (string) ($payload['customerId'] ?? '')
            || !hash_equals($stored_customer, (string) $payload['customerId'])
        ) {
            return false;
        }

        // Two stores sharing one Mollie account can collide on integer order
        // IDs; the site marker is written into every payment we create.
        $site = (string) ($metadata['site_url'] ?? '');
        if ('' !== $site && !arraysubs_is_this_site_url($site)) {
            return false;
        }

        // A test-mode payment must never complete a live order.
        $order_mode   = (string) $order->get_meta('_mollie_payment_mode', true);
        $payment_mode = (string) ($payload['mode'] ?? '');
        if ('' !== $order_mode && '' !== $payment_mode && $order_mode !== $payment_mode) {
            return false;
        }

        $expected = MollieApiClient::formatAmount((float) $order->get_total(), $order->get_currency());

        return (string) ($payload['amount']['value'] ?? '') === $expected
            && hash_equals(
                strtoupper((string) $order->get_currency()),
                strtoupper((string) ($payload['amount']['currency'] ?? ''))
            );
    }

    /**
     * Derive an event type from a fetched Mollie payment.
     *
     * The classic webhook fires for status changes, refunds and chargebacks
     * with an identical body, so the payment itself is the only discriminator.
     *
     * @param array $payment Mollie payment.
     * @return string
     */
    private function deriveEventType(array $payment): string
    {
        if ((float) ($payment['amountChargedBack']['value'] ?? 0) > 0) {
            return 'chargeback.received';
        }

        if ((float) ($payment['amountRefunded']['value'] ?? 0) > 0) {
            return 'payment.refunded';
        }

        $status = (string) ($payment['status'] ?? '');

        return '' !== $status ? 'payment.' . $status : '';
    }

    /**
     * Build a stable idempotency key for a Mollie webhook delivery.
     *
     * @param array  $payment    Mollie payment.
     * @param string $event_type Derived event type.
     * @return string
     */
    private function buildEventId(array $payment, string $event_type): string
    {
        $marker = (string) ($payment['id'] ?? '')
            . '|' . $event_type
            . '|' . (string) ($payment['amountRefunded']['value'] ?? '')
            . '|' . (string) ($payment['amountChargedBack']['value'] ?? '');

        return substr(sha1($marker), 0, 40);
    }

    /**
     * Find an order by its Mollie payment ID.
     *
     * @param string $payment_id Mollie payment ID.
     * @return \WC_Order|null
     */
    private function findOrderByPaymentId(string $payment_id): ?\WC_Order
    {
        if ('' === $payment_id) {
            return null;
        }

        $orders = wc_get_orders([
            'transaction_id' => $payment_id,
            'limit'          => 1,
        ]);

        if (! empty($orders)) {
            return $orders[0];
        }

        $orders = wc_get_orders([
            'limit'      => 1,
            'meta_key'   => '_mollie_payment_id',
            'meta_value' => $payment_id,
        ]);

        return ! empty($orders) ? $orders[0] : null;
    }

    /**
     * Stop automatic renewals and ask the customer for a new payment method.
     *
     * @param int    $subscription_id Subscription ID.
     * @param string $reason          Human-readable reason.
     * @return bool True when the status was persisted.
     */
    private function markNeedsPaymentMethod(int $subscription_id, string $reason): bool
    {
        if ($subscription_id <= 0) {
            return false;
        }

        $persisted = $this->persistGatewayMetadata($subscription_id, ['_gateway_status' => 'errored']);

        PaymentLoggingService::logPayment(self::GATEWAY_SLUG, $subscription_id, $reason, 'error');

        do_action('arraysubs_gateway_payment_method_required', $subscription_id, self::GATEWAY_SLUG);

        return $persisted;
    }

    /**
     * Queue an exact, metadata-only renewal-context repair.
     *
     * @param int       $subscription_id Subscription ID.
     * @param \WC_Order $order           Exact linked renewal order.
     * @return bool True when queued or already queued.
     */
    private function queueGatewayMetaRepair(int $subscription_id, \WC_Order $order): bool
    {
        if (
            $subscription_id <= 0
            || ! in_array(
                $subscription_id,
                PaymentMetaNormalizer::findSubscriptionIdsForOrder($order->get_id()),
                true
            )
        ) {
            PaymentLoggingService::logPayment(
                self::GATEWAY_SLUG,
                $subscription_id,
                'Could not queue Mollie metadata repair because the order binding was invalid.',
                'error'
            );

            return false;
        }

        $args = [$subscription_id, $order->get_id(), '', 1];

        if (
            ActionScheduler::isScheduled(
                ActionScheduler::HOOK_GATEWAY_META_RETRY,
                $args,
                ActionScheduler::GROUP_GATEWAY
            )
        ) {
            return true;
        }

        $scheduled = ActionScheduler::scheduleIfNotExists(
            ActionScheduler::HOOK_GATEWAY_META_RETRY,
            time() + 60,
            $args,
            ActionScheduler::GROUP_GATEWAY
        );

        if (
            false !== $scheduled
            || ActionScheduler::isScheduled(
                ActionScheduler::HOOK_GATEWAY_META_RETRY,
                $args,
                ActionScheduler::GROUP_GATEWAY
            )
        ) {
            return true;
        }

        PaymentLoggingService::logPayment(
            self::GATEWAY_SLUG,
            $subscription_id,
            'Could not schedule Mollie gateway metadata repair.',
            'error'
        );

        return false;
    }

    /**
     * Persist canonical subscription gateway metadata and record failures.
     *
     * @param int   $subscription_id Subscription ID.
     * @param array $meta            Canonical metadata values.
     * @return bool True when the metadata was persisted.
     */
    private function persistGatewayMetadata(int $subscription_id, array $meta): bool
    {
        if (GatewayMetaStore::isDetached($subscription_id)) {
            return true;
        }

        $result = GatewayMetaStore::persist($subscription_id, $meta);

        if (! is_wp_error($result) || GatewayMetaStore::isDetachedError($result)) {
            return true;
        }

        PaymentLoggingService::logPayment(
            self::GATEWAY_SLUG,
            $subscription_id,
            sprintf(
                'Could not persist Mollie gateway metadata (%s).',
                sanitize_key($result->get_error_code())
            ),
            'error'
        );

        return false;
    }

    /**
     * Reduce a Mollie payment to loggable fields.
     *
     * @param array $payment Mollie payment.
     * @return array<string, mixed>
     */
    private function summarizePayment(array $payment): array
    {
        $metadata = is_array($payment['metadata'] ?? null) ? $payment['metadata'] : [];

        return array_filter([
            'payment_id'   => (string) ($payment['id'] ?? ''),
            'status'       => (string) ($payment['status'] ?? ''),
            'method'       => (string) ($payment['method'] ?? ''),
            'mode'         => (string) ($payment['mode'] ?? ''),
            'sequenceType' => (string) ($payment['sequenceType'] ?? ''),
            'mandate_id'   => (string) ($payment['mandateId'] ?? ''),
            'customer_id'  => (string) ($payment['customerId'] ?? ''),
            'amount'       => (string) ($payment['amount']['value'] ?? ''),
            'currency'     => (string) ($payment['amount']['currency'] ?? ''),
            'site_url'     => (string) ($metadata['site_url'] ?? ''),
            'order_id'     => (string) ($metadata['order_id'] ?? ''),
            'subscription_id' => (string) ($metadata['subscription_id'] ?? ''),
        ], static function ($value) {
            return '' !== $value;
        });
    }

    /**
     * Whether stored card expiry is in the past.
     *
     * @param int $month Expiry month.
     * @param int $year  Expiry year.
     * @return bool
     */
    private function isExpired(int $month, int $year): bool
    {
        if ($month <= 0 || $year <= 0) {
            return false;
        }

        if ($year < 100) {
            $year += 2000;
        }

        $now_year  = (int) gmdate('Y');
        $now_month = (int) gmdate('m');

        return $year < $now_year || ($year === $now_year && $month < $now_month);
    }

    /**
     * Build a failure result.
     *
     * @param string $code           Canonical ArraySubs error code.
     * @param string $message        Message.
     * @param string $transaction_id Transaction ID.
     * @param array  $raw            Raw payload.
     * @return array
     */
    private function buildFailure(string $code, string $message, string $transaction_id = '', array $raw = []): array
    {
        return [
            'success'        => false,
            'status'         => 'failed',
            'error_code'     => $code,
            'transaction_id' => $transaction_id,
            'message'        => $message,
            'raw'            => $raw,
        ];
    }

    /**
     * Build a success result.
     *
     * @param string $transaction_id Transaction ID.
     * @param string $message        Message.
     * @param array  $raw            Raw payload.
     * @return array
     */
    private function buildSuccess(string $transaction_id, string $message, array $raw = []): array
    {
        return [
            'success'        => true,
            'status'         => 'paid',
            'transaction_id' => $transaction_id,
            'message'        => $message,
            'raw'            => $raw,
        ];
    }

    /**
     * Build a pending result.
     *
     * @param string $transaction_id Transaction ID.
     * @param string $message        Message.
     * @param array  $raw            Raw payload.
     * @return array
     */
    private function buildPending(string $transaction_id, string $message, array $raw = []): array
    {
        return [
            'success'        => true,
            'status'         => 'pending',
            'transaction_id' => $transaction_id,
            'message'        => $message,
            'raw'            => $raw,
        ];
    }

    /**
     * Build a sync failure result.
     *
     * @param string $message Message.
     * @return array
     */
    private function buildSyncFailure(string $message): array
    {
        return [
            'success'           => false,
            'message'           => $message,
            'gateway_status'    => '',
            'next_payment_date' => '',
            'payment_method'    => [],
            'recent_charges'    => [],
            'raw'               => [],
        ];
    }
}
