<?php

/**
 * Stripe Delegate
 *
 * Non-checkout automatic-payment adapter that delegates first-purchase UI and
 * refunds to the official WooCommerce Stripe Gateway while keeping ArraySubs
 * renewal, retry, webhook, and reporting contracts intact.
 *
 * @package ArraySubs\Features\AutomaticPayments\Gateways\Stripe
 */

namespace ArraySubs\Features\AutomaticPayments\Gateways\Stripe;

defined('ABSPATH') || exit;

use ArraySubs\Supports\ActionScheduler;
use ArraySubs\Features\AutomaticPayments\Contracts\AutomaticGatewayContract;
use ArraySubs\Features\AutomaticPayments\Services\StripeAvailability;
use ArraySubs\Features\AutomaticPayments\Services\StripeRecurringPaymentPolicy;
use ArraySubs\Features\AutomaticPayments\Traits\SubscriptionCapabilities;
use ArraySubs\Features\AutomaticPayments\Traits\RemoteBillingOperationDefaults;
use ArraySubs\Features\AutomaticPayments\Gateways\Stripe\Traits\StripeRenewalPaymentTrait;
use ArraySubs\Features\AutomaticPayments\Gateways\Stripe\Traits\StripeIntentResolutionTrait;
use ArraySubs\Features\AutomaticPayments\Gateways\Stripe\Traits\StripeAsyncFailureTrait;
use ArraySubs\Features\AutomaticPayments\Gateways\Stripe\Traits\StripeCancellationTrait;
use ArraySubs\Features\AutomaticPayments\Gateways\Stripe\Traits\StripeWebhooksTrait;
use ArraySubs\Features\AutomaticPayments\Gateways\Stripe\Traits\StripeWebhookEventsTrait;
use ArraySubs\Features\AutomaticPayments\Gateways\Stripe\Traits\StripeRefundsTrait;
use ArraySubs\Features\AutomaticPayments\Gateways\Stripe\Traits\StripeRequiresActionTrait;
use ArraySubs\Features\AutomaticPayments\Gateways\Stripe\Traits\StripePaymentMethodsTrait;
use ArraySubs\Features\AutomaticPayments\Gateways\Stripe\Traits\StripeApiTrait;
use ArraySubs\Features\AutomaticPayments\Gateways\Stripe\Traits\StripeContextRecoveryTrait;

/**
 * Stripe automatic-payment delegate.
 */
class StripeDelegate implements AutomaticGatewayContract
{
    use StripeRenewalPaymentTrait;
    use StripeIntentResolutionTrait;
    use StripeAsyncFailureTrait;
    use StripeCancellationTrait;
    use StripeWebhooksTrait;
    use StripeWebhookEventsTrait;
    use StripeRefundsTrait;
    use StripeRequiresActionTrait;
    use StripePaymentMethodsTrait;
    use StripeApiTrait;
    use StripeContextRecoveryTrait;

    use SubscriptionCapabilities;
    use RemoteBillingOperationDefaults;

    /**
     * Gateway slug used by the official plugin.
     *
     * @var string
     */
    public const GATEWAY_SLUG = 'stripe';

    /**
     * Secondary webhook slug kept for existing ArraySubs webhook endpoint.
     *
     * @var string
     */
    public const SECONDARY_WEBHOOK_SLUG = 'arraysubs_stripe';

    /**
     * Durable per-intent outbox for requires-action customer communication.
     */
    public const REQUIRES_ACTION_NOTICE_META = '_arraysubs_stripe_requires_action_notice_key';

    /**
     * The renewal PaymentIntent last found processing or awaiting capture. Its
     * money is moving, so the Pay page takes no second payment while the
     * order's settlement deadline runs (RenewalPaySettlementGuard).
     */
    public const SETTLING_INTENT_META = '_arraysubs_stripe_settling_intent_id';

    /**
     * The renewal's own PaymentIntent that succeeded while the order could
     * not be marked paid with it. The renewal is not paid again until the
     * merchant resolves the order (StripeAsyncFailureTrait::takenRenewalPayment()).
     * Meanwhile the unpaid order does not hold that payment
     * (StripeAsyncFailureTrait::detachTakenRenewalPayment()), so WooCommerce
     * Stripe matches none of its charge, refund, dispute and review webhooks
     * to the order. Its PaymentIntent webhooks still find the order through
     * the PaymentIntent's metadata, and leave it unchanged
     * (StripeAsyncFailureTrait::skipOfficialProcessingOfTakenRenewal()).
     */
    public const PAID_AFTER_ORDER_META = '_arraysubs_stripe_paid_after_order';

    /**
     * The charge of the PaymentIntent in PAID_AFTER_ORDER_META, kept with it
     * while the unpaid order does not hold the payment.
     */
    public const TAKEN_CHARGE_META = '_arraysubs_stripe_paid_after_order_charge';

    /**
     * That PaymentIntent once Stripe reported it refunded in full: the
     * renewal awaits payment again, and the refunded payment is never
     * recorded as taken for it again
     * (StripeAsyncFailureTrait::releaseRefundedTakenRenewalPayment()).
     */
    public const REFUNDED_TAKEN_META = '_arraysubs_stripe_taken_refunded';

    /**
     * Exact PI whose provider cancellation/local retirement is in progress.
     */
    private const RETIRING_AUTHENTICATION_INTENT_META = '_arraysubs_stripe_retiring_authentication_intent_id';

    /**
     * When the customer last opened the Stripe billing portal from a subscription.
     */
    private const PORTAL_REQUEST_META = '_arraysubs_stripe_portal_requested_at';

    /**
     * How long a billing-portal visit counts as updating that subscription.
     */
    private const PORTAL_REQUEST_TTL = HOUR_IN_SECONDS;

    /**
     * When the customer last submitted payment for a renewal on the Pay page.
     */
    private const CUSTOMER_PAY_STARTED_META = '_arraysubs_customer_pay_started_at';

    /**
     * How long a renewal attempt leaves the customer's own unfinished
     * Pay-page payment alone before treating it as abandoned.
     */
    private const CUSTOMER_ATTEMPT_GRACE = 30 * MINUTE_IN_SECONDS;

    /**
     * Longest a customer's Stripe payment on the Pay page holds the renewal's
     * charge lock when its request dies before releasing it.
     */
    private const PAY_PAGE_CHARGE_LOCK_TTL = 10 * MINUTE_IN_SECONDS;

    /**
     * Longest a processing renewal charge is waited for, counted from the
     * charge attempt, before the reconcile sweep gives up on it.
     */
    private const SETTLEMENT_MAX_DAYS = 30;

    /**
     * Maximum historical requires-action delivery records kept per order.
     */
    private const REQUIRES_ACTION_NOTICE_LIMIT = 50;

    /**
     * Time before an interrupted notification worker may be recovered.
     */
    private const REQUIRES_ACTION_SENDING_LEASE = 1200;

    /**
     * Maximum SMTP attempts before operator intervention is required.
     */
    private const REQUIRES_ACTION_MAX_ATTEMPTS = 5;

    /**
     * Stripe list pagination stays bounded while exhausting the created cutoff.
     */
    private const RECONCILIATION_PAGE_SIZE = 50;

    private const RECONCILIATION_MAX_PAGES = 100;

    /**
     * Fail-safe lease for one serialized renewal resolution.
     *
     * Exhaustive reconciliation can issue 100 sequential Stripe requests at
     * the official gateway's 70-second timeout. The lease also covers the
     * stored-intent read, payment-method verification, and replacement create.
     */
    private const RENEWAL_CHARGE_LOCK_TTL = 9000;

    /**
     * Signed official-webhook auth failures that Woo Stripe must not turn
     * into terminal order failures during this request.
     *
     * @var array<int, string>
     */
    private array $officialAuthenticationRequiredRenewals = [];

    /**
     * Stripe UPE method types the official plugin registers as their own
     * WooCommerce gateways (`stripe_<type>`). The live list is read from the
     * official plugin when it is loaded; this covers requests where it is not.
     *
     * @var array<int, string>
     */
    private const KNOWN_UPE_METHOD_TYPES = [
        'sepa_debit',
        'us_bank_account',
        'bacs_debit',
        'au_becs_debit',
        'acss_debit',
        'ideal',
        'bancontact',
        'sofort',
        'klarna',
        'affirm',
        'afterpay_clearpay',
        'eps',
        'p24',
        'giropay',
        'multibanco',
        'boleto',
        'oxxo',
        'alipay',
        'wechat_pay',
        'cashapp',
        'link',
        'amazon_pay',
        'blik',
    ];

    /**
     * Stripe bank-debit methods requiring mandate forwarding.
     *
     * @var array<string>
     */
    private array $mandate_methods = [
        'sepa_debit',
        'us_bank_account',
        'bacs_debit',
        'au_becs_debit',
        'acss_debit',
    ];

    /**
     * Secondary webhook event map.
     *
     * @var array<string, string>
     */
    private array $event_map = [
        'payment_intent.succeeded'                  => self::EVENT_PAYMENT_SUCCEEDED,
        'payment_intent.payment_failed'             => self::EVENT_PAYMENT_FAILED,
        'payment_intent.requires_action'            => self::EVENT_PAYMENT_REQUIRES_ACTION,
        'invoice.payment_succeeded'                 => self::EVENT_PAYMENT_SUCCEEDED,
        'invoice.payment_failed'                    => self::EVENT_PAYMENT_FAILED,
        'charge.succeeded'                          => self::EVENT_PAYMENT_SUCCEEDED,
        'charge.refunded'                           => self::EVENT_REFUND_CREATED,
        'charge.dispute.created'                    => self::EVENT_DISPUTE_CREATED,
        'charge.dispute.closed'                     => self::EVENT_DISPUTE_RESOLVED,
        'setup_intent.succeeded'                    => self::EVENT_PAYMENT_METHOD_UPDATED,
        'customer.source.expiring'                  => self::EVENT_CARD_EXPIRING,
        'payment_method.updated'                    => self::EVENT_PAYMENT_METHOD_UPDATED,
        'payment_method.automatically_updated'      => self::EVENT_PAYMENT_METHOD_UPDATED,
        'payment_method.card_automatically_updated' => self::EVENT_PAYMENT_METHOD_UPDATED,
        // An attached card is not yet anyone's choice; this only refreshes a
        // card a subscription is already billed to.
        'payment_method.attached'                   => self::EVENT_PAYMENT_METHOD_UPDATED,
        // Fires when the customer's default payment method changes at Stripe
        // (Billing Portal, or My Account "Make default"). This binds new cards.
        'customer.updated'                          => self::EVENT_PAYMENT_METHOD_UPDATED,
        // Not a shared lifecycle event: the router derives
        // StripeWebhookEventsTrait::handleMandateUpdated() from the raw type.
        'mandate.updated'                           => '',
    ];

    /**
     * Constructor.
     *
     * @param bool $register_hooks Whether to register the runtime gateway hook graph.
     */
    public function __construct(bool $register_hooks = true)
    {
        // A core-first rolling update may need this delegate solely to retire
        // one pending PI while an older Pro provider still owns the automatic-
        // payment hook graph. That compatibility instance must remain inert so
        // it cannot duplicate gateway, webhook, retry, or refund callbacks.
        $this->initSubscriptionCapabilities();

        if (! $register_hooks) {
            return;
        }

        add_action('arraysubs_register_automatic_gateway', [$this, 'registerGateway']);
        add_filter('arraysubs_payment_retry_config', [$this, 'publishRetryConfigForSubscription'], 10, 2);
        add_action('wc_stripe_webhook_received', [$this, 'handleOfficialStripeWebhook'], 30, 3);
        add_action('wc_stripe_deferred_webhook', [$this, 'handleDeferredOfficialStripeWebhook'], 20, 3);
        add_action('woocommerce_api_wc_stripe', [$this, 'captureOfficialAuthenticationRequiredRenewalWebhook'], 4);
        add_action('woocommerce_api_wc_stripe', [$this, 'rememberSkippedOfficialPaymentIntentWebhook'], 5);
        add_filter('wc_stripe_allowed_payment_processing_statuses', [$this, 'skipOfficialAuthenticationRequiredFailure'], 5, 2);
        add_filter('wc_stripe_allowed_payment_processing_statuses', [$this, 'skipOfficialProcessingOfTakenRenewal'], 20, 2);
        add_action('woocommerce_create_refund', [$this, 'prepareOrderForStripeRefund'], 5, 2);
        add_action('woocommerce_payment_complete', [$this, 'retireAbandonedAttemptAfterPayment'], 30, 1);
        add_action('woocommerce_before_pay_action', [$this, 'holdChargeLockForPayPage'], 4, 1);
        add_filter('rest_dispatch_request', [$this, 'holdChargeLockForStoreApiPayment'], 11, 4);
        add_action('woocommerce_before_pay_action', [$this, 'rememberPayPageSubmission'], 7, 1);
        add_action('woocommerce_store_api_checkout_order_processed', [$this, 'rememberPayPageSubmission'], 5, 1);
        add_action('woocommerce_order_status_on-hold', [$this, 'rememberSettlingPayment'], 20, 3);
        // Before the paid-order processing (OrderIntegration, priority 10).
        add_action('woocommerce_order_status_changed', [$this, 'reattachTakenPaymentWhenPaid'], 5, 4);
        add_filter('arraysubs_pre_retry_charge_verification', [$this, 'rememberTakenPaymentFromRetryCheck'], 20, 3);
        // Before the reconcile sweep, which asks only the gateway each
        // subscription pays with now.
        add_action(ActionScheduler::HOOK_GATEWAY_RECONCILE, [$this, 'reconcileSettlingIntentsElsewhere'], 5);
    }

    /**
     * Register this non-WC gateway delegate.
     *
     * @param array<string, AutomaticGatewayContract> $gateways Gateways.
     * @return void
     */
    public function registerGateway(array &$gateways): void
    {
        $gateways[self::GATEWAY_SLUG] = $this;
    }

    public function getGatewaySlug(): string
    {
        return self::GATEWAY_SLUG;
    }

    /**
     * WooCommerce payment-method IDs the official Stripe plugin stamps on
     * orders besides `stripe` itself.
     *
     * With Optimized Checkout off (ArraySubs turns it off for recurring
     * carts), every non-card method is its own WooCommerce gateway named
     * `stripe_<type>`: a SEPA Direct Debit order carries `stripe_sepa_debit`.
     * All of them are this delegate's responsibility. The registry resolves
     * them here (GatewayRegistry::aliasMap()), and the capture bridge rewrites
     * the subscription to the canonical `stripe` slug.
     *
     * @return array<int, string>
     */
    public function getGatewayAliases(): array
    {
        return self::subGatewayIds();
    }

    /**
     * The official plugin's sub-gateway IDs: `stripe_<type>` for every UPE
     * method type it can register, plus its legacy SEPA gateway ID.
     *
     * A closed list on purpose: other Stripe plugins also prefix their
     * gateway IDs with `stripe_`, and their orders carry none of the context
     * this delegate reads.
     *
     * @return array<int, string>
     */
    private static function subGatewayIds(): array
    {
        static $ids = null;

        if (null !== $ids) {
            return $ids;
        }

        $types = self::KNOWN_UPE_METHOD_TYPES;

        if (
            class_exists('\WC_Stripe_UPE_Payment_Gateway')
            && defined('\WC_Stripe_UPE_Payment_Gateway::UPE_AVAILABLE_METHODS')
        ) {
            $types = array_merge($types, array_keys((array) \WC_Stripe_UPE_Payment_Gateway::UPE_AVAILABLE_METHODS));
        }

        // The official plugin's legacy SEPA gateway ID.
        $types[] = 'sepa';

        $aliases = [];
        foreach (array_unique(array_map('sanitize_key', $types)) as $type) {
            if ('' !== $type && 'card' !== $type) {
                $aliases[] = self::GATEWAY_SLUG . '_' . $type;
            }
        }

        /**
         * Filter the WooCommerce gateway IDs the Stripe delegate answers for.
         *
         * @param array<int, string> $aliases Sub-gateway IDs (`stripe_sepa_debit`, …).
         */
        $aliases = (array) apply_filters('arraysubs_stripe_gateway_aliases', $aliases);

        $ids = array_values(array_unique(array_filter(array_map('sanitize_key', $aliases))));

        return $ids;
    }

    /**
     * Whether a WooCommerce payment-method ID belongs to the official Stripe
     * plugin: `stripe` itself or one of its `stripe_<type>` sub-gateways.
     *
     * @param string $gateway_id WooCommerce payment-method ID.
     * @return bool
     */
    public static function ownsGatewayId(string $gateway_id): bool
    {
        $gateway_id = sanitize_key($gateway_id);

        return self::GATEWAY_SLUG === $gateway_id
            || in_array($gateway_id, self::subGatewayIds(), true);
    }

    /**
     * Gateway IDs an order or subscription may carry while this delegate
     * bills it: the canonical slug plus every sub-gateway alias. Used for
     * ProviderPaymentCompletion allow-lists.
     *
     * @return array<int, string>
     */
    public function completionGatewayIds(): array
    {
        return array_values(array_unique(array_merge([self::GATEWAY_SLUG], $this->getGatewayAliases())));
    }

    public function getGatewayTitle(): string
    {
        return __('Stripe', 'arraysubs');
    }

    public function getGatewayDescription(): string
    {
        return __('Stripe payments are processed by the official WooCommerce Stripe Gateway. ArraySubs handles subscription renewals and lifecycle automation.', 'arraysubs');
    }

    public function isGatewayEnabled(): bool
    {
        $settings = get_option('woocommerce_stripe_settings', []);
        return StripeAvailability::isAvailable() && is_array($settings) && 'yes' === ($settings['enabled'] ?? 'no');
    }

    public function isGatewayAvailable(): bool
    {
        if (! $this->isGatewayEnabled() || ! function_exists('WC')) {
            return false;
        }

        $gateways = WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : [];
        $gateway  = $gateways[self::GATEWAY_SLUG] ?? null;

        if (! $gateway || ! method_exists($gateway, 'is_available')) {
            return true;
        }

        if ((bool) $gateway->is_available()) {
            return true;
        }

        // A store that offers only a reusable bank-debit method (SEPA-only)
        // still renews through this delegate.
        foreach ($this->getGatewayAliases() as $alias) {
            $sub_gateway = $gateways[$alias] ?? null;

            if (
                is_object($sub_gateway)
                && method_exists($sub_gateway, 'is_available')
                && 'yes' === (string) ($sub_gateway->enabled ?? 'no')
                && StripeRecurringPaymentPolicy::isReusablePaymentType(substr($alias, strlen(self::GATEWAY_SLUG) + 1))
                && (bool) $sub_gateway->is_available()
            ) {
                return true;
            }
        }

        return false;
    }

    public function gatewayNeedsSetup(): bool
    {
        return ! StripeAvailability::isAvailable() || ! $this->hasOfficialCredentials();
    }

    public function isTestMode(): bool
    {
        if (class_exists('\WC_Stripe_Mode')) {
            return (bool) \WC_Stripe_Mode::is_test();
        }

        $settings = get_option('woocommerce_stripe_settings', []);
        return is_array($settings) && 'yes' === ($settings['testmode'] ?? 'no');
    }

    /**
     * Stripe's capability overrides.
     *
     * ArraySubs owns the billing clock here: there is no remote Stripe
     * subscription object, the schedule lives in `_next_payment_date` plus
     * Action Scheduler, and renewals are plain off-session PaymentIntents
     * charged for whatever the local renewal order totals. Everything that is
     * purely a local scheduling or pricing decision is therefore supported.
     *
     * @return array<string, bool>
     */
    protected function declareCapabilities(): array
    {
        return [
            'trials'                          => true,
            'refunds'                         => true,
            'partial_refunds'                 => true,
            'sca'                             => true,
            'supports_sync'                   => true,
            'disputes'                        => true,
            'card_auto_update'                => true,
            'card_expiry_notice'              => true,
            'hosted_payment_page'             => true,
            'customer_portal'                 => true,
            'mixed_cart'                      => true,
            'multiple_subscriptions'          => true,
            'different_billing_cycles'        => true,
            'customer_defined_billing_cycles' => true,
            // Renewals charge the subscription's stored recurring amount
            // off-session, so a member/dynamic discounted price is honoured.
            'customer_defined_pricing'        => true,
            'quantity'                        => true,
            'signup_fee'                      => true,
            'shipping'                        => true,
            'coupons'                         => true,
            'recurring_coupons'               => true,
            'plan_switch'                     => true,
            // Purely local: the renewal order is built at the discounted
            // amount, so the change lands mid-cycle by construction.
            'retention_amount_update'         => true,
            'midcycle_amount_update'          => true,
            // A pause or a scheduled cancellation is an ArraySubs-side
            // scheduling decision. There is nothing remote to call, and
            // nothing remote that can drift.
            'cancel_at_period_end'            => true,
            'cancel_at_period_end_reversible' => true,
            // Stripe has no remote subscription object here, so an early
            // charge cannot desynchronise a provider-side bill date.
            'early_renewal'                   => true,
            // Charges are listable for reconciliation.
            'charge_history'                  => true,
        ];
    }


}
