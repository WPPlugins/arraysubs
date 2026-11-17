<?php

/**
 * PayPal Gateway
 *
 * Concrete implementation of AbstractArraySubsGateway for PayPal.
 * Uses PayPal Subscriptions API for recurring billing agreements.
 *
 * Key differences from Stripe/Paddle:
 * - PayPal manages the billing schedule (no off-session charges)
 * - Uses PayPal Billing Plans + Subscriptions API
 * - Product + Plan sync required before checkout
 * - Checkout via PayPal Smart Payment Buttons (JS SDK overlay)
 * - Pause/resume via the Subscriptions suspend/activate calls. PayPal's suspend
 *   carries no duration, so the ArraySubs pause duration is enforced by the
 *   local scheduled auto-resume, which calls activate and verifies the result.
 * - No card expiry notices (the funding source belongs to the customer's PayPal
 *   account and its expiry is not exposed to the merchant)
 * - Payment method update requires new Billing Agreement
 * - Disputes handled via PayPal Resolution Center
 * - Webhook verification via PayPal API endpoint (not HMAC)
 *
 * Settings: WooCommerce > Settings > Payments > PayPal (ArraySubs)
 * Checkout: PayPal Smart Payment Buttons (JS SDK)
 * Renewals: PayPal-managed (PAYMENT.SALE.COMPLETED webhooks)
 * Trials: PayPal Billing Cycle with tenure_type=TRIAL
 *
 * @package ArraySubs\Features\AutomaticPayments\Gateways\PayPal
 * @since 1.0.0
 */

namespace ArraySubs\Features\AutomaticPayments\Gateways\PayPal;

defined('ABSPATH') || exit;

use ArraySubs\Supports\ActionScheduler;

use ArraySubs\Features\AutomaticPayments\Abstracts\AbstractArraySubsGateway;
use ArraySubs\Features\AutomaticPayments\Services\ChargeAttemptGuard;
use ArraySubs\Features\AutomaticPayments\Services\PaymentLoggingService;
use ArraySubs\Features\PlanSwitching\Services\PlanManager;
use ArraySubs\Features\AutomaticPayments\Gateways\PayPal\Traits\PayPalConfigTrait;
use ArraySubs\Features\AutomaticPayments\Gateways\PayPal\Traits\PayPalCheckoutTrait;
use ArraySubs\Features\AutomaticPayments\Gateways\PayPal\Traits\PayPalRefundsTrait;
use ArraySubs\Features\AutomaticPayments\Gateways\PayPal\Traits\PayPalRenewalsTrait;
use ArraySubs\Features\AutomaticPayments\Gateways\PayPal\Traits\PayPalRemoteBillingTrait;
use ArraySubs\Features\AutomaticPayments\Gateways\PayPal\Traits\PayPalPlanSwitchingTrait;
use ArraySubs\Features\AutomaticPayments\Gateways\PayPal\Traits\PayPalSyncTrait;
use ArraySubs\Features\AutomaticPayments\Gateways\PayPal\Traits\PayPalWebhooksTrait;
use ArraySubs\Features\AutomaticPayments\Gateways\PayPal\Traits\PayPalPlansTrait;
use ArraySubs\Features\AutomaticPayments\Gateways\PayPal\Traits\PayPalSaleCompletionTrait;

/**
 * PayPal Gateway
 */
class PayPalGateway extends AbstractArraySubsGateway
{
    use PayPalConfigTrait;
    use PayPalCheckoutTrait;
    use PayPalRefundsTrait;
    use PayPalRenewalsTrait;
    use PayPalRemoteBillingTrait;
    use PayPalPlanSwitchingTrait;
    use PayPalSyncTrait;
    use PayPalWebhooksTrait;
    use PayPalPlansTrait;
    use PayPalSaleCompletionTrait;

    /**
     * PayPal API client instance.
     *
     * @var PayPalApiClient|null
     */
    private ?PayPalApiClient $api = null;

    /**
     * WooCommerce refund id currently being processed, captured on the way in
     * so it can become the PayPal per-attempt idempotency key.
     *
     * @var int
     */
    private int $pending_refund_id = 0;

    /**
     * PayPal subscription ID meta key.
     *
     * @var string
     */
    const META_PAYPAL_SUBSCRIPTION_ID = '_gateway_paypal_subscription_id';

    /**
     * PayPal plan ID meta key.
     *
     * @var string
     */
    const META_PAYPAL_PLAN_ID = '_gateway_paypal_plan_id';

    /**
     * PayPal product ID meta key (on WC product).
     *
     * @var string
     */
    const META_PAYPAL_PRODUCT_ID = '_arraysubs_gateway_paypal_product_id';

    /**
     * PayPal plan cache meta key (on WC product): pricing signature => plan ID.
     *
     * @var string
     */
    const META_PAYPAL_PLAN_CACHE = '_arraysubs_gateway_paypal_plan_cache';

    /**
     * Constructor.
     */
    public function __construct()
    {
        $this->id                 = 'arraysubs_paypal';
        $this->method_title       = __('PayPal (ArraySubs)', 'arraysubs');
        $this->method_description = __('Accept payments via PayPal for subscriptions managed by ArraySubs.', 'arraysubs');
        $this->has_fields         = false;
        $this->icon               = '';

        $this->supports = [
            'products',
            'refunds',
            'subscriptions',
        ];


        $this->eventMap = [
            'BILLING.SUBSCRIPTION.ACTIVATED'      => self::EVENT_PAYMENT_SUCCEEDED,
            'BILLING.SUBSCRIPTION.CANCELLED'      => self::EVENT_SUBSCRIPTION_CANCELLED,
            'BILLING.SUBSCRIPTION.EXPIRED'        => self::EVENT_SUBSCRIPTION_CANCELLED,
            // SUSPENDED is routed to a dedicated handler (handleBillingSubscriptionSuspended)
            // via the raw event name — a suspension is a hold, not necessarily a
            // payment failure, so it must not flip the subscription to "errored".
            'BILLING.SUBSCRIPTION.PAYMENT.FAILED' => self::EVENT_PAYMENT_FAILED,
            // UPDATED is routed to its own handler by raw event name: it is how
            // PayPal confirms a revised plan, and it is the only evidence that
            // may commit a pending plan switch.
            'BILLING.SUBSCRIPTION.UPDATED'        => '',
            'PAYMENT.SALE.COMPLETED'              => self::EVENT_PAYMENT_SUCCEEDED,
            'PAYMENT.SALE.DENIED'                 => self::EVENT_PAYMENT_FAILED,
            'PAYMENT.SALE.REFUNDED'               => self::EVENT_REFUND_CREATED,
            'PAYMENT.SALE.REVERSED'               => self::EVENT_REFUND_CREATED,
            'CUSTOMER.DISPUTE.CREATED'            => self::EVENT_DISPUTE_CREATED,
            'CUSTOMER.DISPUTE.RESOLVED'           => self::EVENT_DISPUTE_RESOLVED,
        ];

        $this->init_form_fields();
        $this->init_settings();

        // After init_settings(), so declareCapabilities() may read a setting —
        // a capability that is switched off by the merchant must read false.
        $this->initSubscriptionCapabilities();

        $this->title       = $this->get_option('title', __('PayPal', 'arraysubs'));
        $this->description = $this->get_option('description', __('Pay securely via PayPal.', 'arraysubs'));
        $this->enabled     = $this->get_option('enabled', 'no');

        add_action('woocommerce_update_options_payment_gateways_' . $this->id, [$this, 'process_admin_options']);
        add_filter('arraysubs_payment_retry_config', [$this, 'publishRetryConfigForSubscription'], 10, 2);
        add_action('woocommerce_create_refund', [$this, 'captureRefundContext'], 5, 2);
        add_filter('arraysubs_plan_switch_pre_mutation', [$this, 'preparePayPalPlanSwitchMutation'], 10, 3);
        add_filter('arraysubs_plan_switch_order_pre_payment', [$this, 'refusePayPalProratedPlanSwitch'], 10, 4);
        add_filter('arraysubs_plan_switch_order_pre_finalize', [$this, 'refusePayPalProratedPlanSwitch'], 10, 4);
        add_action(
            ActionScheduler::HOOK_EXPIRE_PAYPAL_PLAN_SWITCH,
            [$this, 'expirePayPalPendingPlanSwitch'],
            10,
            1
        );

        // Return-side confirmation: when the customer lands back on the
        // order-received page after approving at PayPal, proactively confirm
        // the subscription and complete the order instead of waiting solely on
        // the (possibly delayed) PAYMENT.SALE.COMPLETED webhook.
        add_action('woocommerce_thankyou_' . $this->id, [$this, 'confirmOrderOnReturn'], 10, 1);
    }


    // ─── Capabilities ────────────────────────────────────────────────────


    // ─── Settings ────────────────────────────────────────────────────────


    // ─── API Client ──────────────────────────────────────────────────────

    /**
     * Get or create the API client instance.
     *
     * @return PayPalApiClient
     */
    private function getApi(): PayPalApiClient
    {
        if (null === $this->api) {
            $environment = $this->isTestMode() ? 'sandbox' : 'production';

            $client = new PayPalApiClient(
                $this->get_option('client_id', ''),
                $this->get_option('client_secret', ''),
                $environment
            );

            /**
             * Filter the PayPal API client instance.
             *
             * The seam exists so the gateway's decision-making can be exercised
             * without reaching PayPal — every branch that decides whether money
             * moved is worth testing, and most of them are unreachable if the
             * only way in is a live API call.
             *
             * @param PayPalApiClient $client      API client.
             * @param string          $environment sandbox or production.
             */
            $filtered = apply_filters('arraysubs_paypal_api_client', $client, $environment);

            $this->api = $filtered instanceof PayPalApiClient ? $filtered : $client;
        }

        return $this->api;
    }


    // ─── Credentials ─────────────────────────────────────────────────────


    // ─── Checkout ────────────────────────────────────────────────────────

    /**
     * Process subscription payment via PayPal.
     *
     * Creates a PayPal Product + Plan + Subscription, then returns
     * data for the frontend to render the PayPal Smart Payment Buttons.
     *
     * @param \WC_Order $order The order.
     * @return array WC process_payment result.
     */
    protected function processSubscriptionPayment(\WC_Order $order): array
    {
        if (! ChargeAttemptGuard::acquireChargeLock($order)) {
            wc_add_notice(__('Payment setup is already in progress. Please wait and try again.', 'arraysubs'), 'notice');
            return ['result' => 'failure'];
        }

        try {
            $fresh_order = wc_get_order($order->get_id());
            if (! $fresh_order instanceof \WC_Order) {
                return ['result' => 'failure'];
            }

            $order = $fresh_order;
            return $this->processSubscriptionPaymentUnderLock($order);
        } finally {
            ChargeAttemptGuard::releaseChargeLock($order);
        }
    }


    // ─── Recurring Payment ───────────────────────────────────────────────


    // ─── Trial Setup ─────────────────────────────────────────────────────


    // ─── Payment Context Capture ─────────────────────────────────────────


    // ─── Cancellation ────────────────────────────────────────────────────


    // ─── Renewal Amount ──────────────────────────────────────────────────

    /**
     * Change the amount PayPal will charge from the next cycle onward.
     *
     * PayPal Subscriptions has no "amount" to set: the price lives on the plan.
     * So a cheaper amount means a cheaper plan and a `revise` onto it, and the
     * change necessarily takes effect from the **next** cycle — PayPal will not
     * prorate the current one.
     *
     * A PayPal-balance-funded subscription needs the customer to approve the
     * revision. That cannot be resolved inside this call, so it is reported as a
     * refusal carrying the approval URL rather than as a success. A discount
     * reported as applied and then silently not applied is worse than one that
     * was never offered.
     *
     * @param int   $subscription_id Subscription post ID.
     * @param float $new_amount      New per-unit recurring amount.
     * @param array $context         Update context.
     * @return array{success: bool, message: string, effective: string, raw: array}
     */
    public function updateNextRenewalAmount(int $subscription_id, float $new_amount, array $context = []): array
    {
        $refusal = [
            'success'   => false,
            'message'   => '',
            'effective' => '',
            'raw'       => [],
        ];

        if ($new_amount <= 0) {
            $refusal['message'] = __('A renewal amount must be greater than zero.', 'arraysubs');
            return $refusal;
        }

        $paypal_sub_id = $this->resolvePayPalSubscriptionIdForMutation($subscription_id);

        if (is_wp_error($paypal_sub_id)) {
            $refusal['message'] = $paypal_sub_id->get_error_message();
            return $refusal;
        }

        if (PayPalPendingPlanSwitch::isPending($subscription_id)) {
            $refusal['message'] = __('This subscription already has a change waiting for approval at PayPal. Finish that one first.', 'arraysubs');
            return $refusal;
        }

        $product_id = (int) get_post_meta($subscription_id, '_variation_id', true)
            ?: (int) get_post_meta($subscription_id, '_product_id', true);
        $product    = $product_id > 0 ? wc_get_product($product_id) : null;

        if (! $product instanceof \WC_Product) {
            $refusal['message'] = __('The subscription product could not be found, so PayPal cannot be changed.', 'arraysubs');
            return $refusal;
        }

        $parent_order_id = (int) get_post_meta($subscription_id, '_parent_order_id', true);
        $parent_order    = $parent_order_id > 0 ? wc_get_order($parent_order_id) : null;

        $plan_id = $this->resolvePayPalPlanForTerms($product, [
            'billing_period'   => (string) get_post_meta($subscription_id, '_billing_period', true),
            'billing_interval' => (int) get_post_meta($subscription_id, '_billing_interval', true),
            'recurring_amount' => $new_amount,
            // A discount never re-charges the signup fee or restarts a trial.
            'signup_fee'       => 0.0,
            'trial_length'     => 0,
            'trial_period'     => '',
            'currency'         => (string) get_post_meta($subscription_id, '_currency', true)
                ?: get_woocommerce_currency(),
            'tax_order'        => $parent_order instanceof \WC_Order ? $parent_order : null,
        ]);

        if (is_wp_error($plan_id)) {
            $refusal['message'] = $plan_id->get_error_message();
            return $refusal;
        }

        $current_plan_id = (string) get_post_meta($subscription_id, self::META_PAYPAL_PLAN_ID, true);

        if (hash_equals($current_plan_id, $plan_id)) {
            return [
                'success'   => true,
                'message'   => __('PayPal already charges this amount.', 'arraysubs'),
                'effective' => 'next_cycle',
                'raw'       => [],
            ];
        }

        $revision = $this->getApi()->reviseSubscription($paypal_sub_id, [
            'plan_id'  => $plan_id,
            'quantity' => (string) max(1, (int) get_post_meta($subscription_id, '_quantity', true)),
        ]);

        if (is_wp_error($revision)) {
            $refusal['message'] = sprintf(
                /* translators: %s: reason reported by PayPal */
                __('PayPal did not accept the new renewal amount: %s', 'arraysubs'),
                $revision->get_error_message()
            );

            return $refusal;
        }

        $approval_url = $this->extractPayPalApprovalUrl(is_array($revision) ? $revision : []);

        if ('' !== $approval_url) {
            $refusal['message']           = __('PayPal needs the customer to approve a price change on their subscription, so it could not be applied here.', 'arraysubs');
            $refusal['requires_approval'] = true;
            $refusal['approval_url']      = $approval_url;

            return $refusal;
        }

        if (! $this->payPalSubscriptionHoldsPlan($paypal_sub_id, $plan_id)) {
            $refusal['message'] = __('PayPal accepted the price change but does not yet show it. Nothing was changed locally.', 'arraysubs');
            return $refusal;
        }

        if (! $this->persistCanonicalGatewayMeta(
            $subscription_id,
            [self::META_PAYPAL_PLAN_ID => $plan_id]
        )) {
            $refusal['message'] = __('PayPal now charges the new amount but the change could not be recorded locally.', 'arraysubs');
            return $refusal;
        }

        $this->addSubscriptionPrivateNote(
            $subscription_id,
            sprintf(
                /* translators: %s: new PayPal plan ID */
                __('PayPal moved to plan %s for the new renewal amount. It applies from the next billing cycle.', 'arraysubs'),
                $plan_id
            )
        );

        return [
            'success'   => true,
            'message'   => __('PayPal will charge the new amount from the next billing cycle.', 'arraysubs'),
            // PayPal cannot prorate, so this is never immediate.
            'effective' => 'next_cycle',
            'raw'       => is_array($revision) ? $revision : [],
        ];
    }

    // ─── Plan Switching ──────────────────────────────────────────────────

    /**
     * Decide a PayPal plan switch that has no payable balance.
     *
     * PayPal's `revise` moves the subscription to a new plan from the **next**
     * cycle and performs no proration of its own. That makes it a good fit for a
     * deferred switch and a bad fit for anything that promises the customer an
     * immediate change: charging nothing now and changing nothing now is what
     * PayPal will actually do, so those switches are refused rather than
     * silently deferred.
     *
     * A revise on a PayPal-balance-funded subscription needs customer approval.
     * When it does, this returns an error carrying the approval URL and commits
     * nothing; the switch lands later, from PayPal's own confirmation.
     *
     * @param mixed $result       Current provider approval.
     * @param mixed $subscription Source subscription.
     * @param array $context      Server-owned switch context.
     * @return true|\WP_Error
     */
    public function preparePayPalPlanSwitchMutation($result, $subscription, array $context)
    {
        if (is_wp_error($result)) {
            return $result;
        }

        if (! $subscription instanceof \WP_Post) {
            return $result;
        }

        $subscription_id = (int) $subscription->ID;

        // Only speak for our own subscriptions; every other gateway's result
        // passes through untouched.
        if (! hash_equals(
            $this->id,
            sanitize_key((string) get_post_meta($subscription_id, '_payment_gateway', true))
        )) {
            return $result;
        }

        if (
            $subscription_id !== (int) ($context['subscription_id'] ?? 0)
            || ! hash_equals($this->id, sanitize_key((string) ($context['billing_gateway'] ?? '')))
            || empty($context['requires_gateway_approval'])
        ) {
            return new \WP_Error(
                'paypal_plan_switch_context_invalid',
                __('The PayPal plan-switch request could not be authenticated.', 'arraysubs')
            );
        }

        if ('deferred' !== (string) ($context['mode'] ?? '')) {
            return new \WP_Error(
                'paypal_plan_switch_immediate_unsupported',
                __('PayPal applies a plan change from the next billing cycle and cannot prorate the current one. Choose a change that takes effect at the end of this period.', 'arraysubs')
            );
        }

        $existing = PayPalPendingPlanSwitch::getActive($subscription_id);

        if ([] !== $existing) {
            return new \WP_Error(
                'paypal_plan_switch_awaiting_approval',
                __('This subscription already has a plan change waiting for approval at PayPal. Finish or cancel that one first.', 'arraysubs'),
                ['approval_url' => (string) ($existing['approval_url'] ?? '')]
            );
        }

        $paypal_sub_id = $this->resolvePayPalSubscriptionIdForMutation($subscription_id);

        if (is_wp_error($paypal_sub_id)) {
            return $paypal_sub_id;
        }

        $target_plan_id = $this->resolvePayPalPlanForSwitch($subscription_id, $context);

        if (is_wp_error($target_plan_id)) {
            return $target_plan_id;
        }

        $source_plan_id = (string) get_post_meta($subscription_id, self::META_PAYPAL_PLAN_ID, true);

        if (hash_equals($source_plan_id, $target_plan_id)) {
            // Same billing terms on both sides: nothing for PayPal to change,
            // so the local switch may proceed on its own.
            return true;
        }

        $revision = $this->getApi()->reviseSubscription($paypal_sub_id, [
            'plan_id'  => $target_plan_id,
            'quantity' => (string) max(1, (int) ($context['quantity'] ?? 1)),
        ]);

        if (is_wp_error($revision)) {
            return new \WP_Error(
                'paypal_plan_switch_revise_failed',
                sprintf(
                    /* translators: %s: reason reported by PayPal */
                    __('PayPal did not accept the plan change: %s', 'arraysubs'),
                    $revision->get_error_message()
                )
            );
        }

        $approval_url = $this->extractPayPalApprovalUrl(is_array($revision) ? $revision : []);

        // No approval link: card-funded, so PayPal should already hold the new
        // plan. Verify it rather than assuming — a revise that reported success
        // but did not land would otherwise commit a local switch PayPal will
        // never bill.
        if ('' === $approval_url) {
            if ($this->payPalSubscriptionHoldsPlan($paypal_sub_id, $target_plan_id)) {
                $this->persistCanonicalGatewayMeta(
                    $subscription_id,
                    [self::META_PAYPAL_PLAN_ID => $target_plan_id]
                );

                return true;
            }

            return new \WP_Error(
                'paypal_plan_switch_unverified',
                __('PayPal accepted the plan change but does not yet show the new plan. Nothing has been changed locally; please try again shortly.', 'arraysubs')
            );
        }

        $persisted = PayPalPendingPlanSwitch::persist($subscription_id, [
            'remote_subscription_id' => $paypal_sub_id,
            'target_plan_id'         => $target_plan_id,
            'source_plan_id'         => $source_plan_id,
            'new_product_id'         => (int) ($context['new_product_id'] ?? 0),
            'old_product_id'         => (int) ($context['old_product_id'] ?? 0),
            'quantity'               => (int) ($context['quantity'] ?? 1),
            'proration'              => $this->buildPayPalPlanSwitchProration($context),
            'approval_url'           => $approval_url,
            'requires_approval'      => true,
        ]);

        if (! $persisted) {
            return new \WP_Error(
                'paypal_plan_switch_marker_failed',
                __('The pending PayPal plan change could not be recorded, so it was not started. Please try again.', 'arraysubs')
            );
        }

        $this->schedulePayPalPlanSwitchExpiry($subscription_id);

        $this->addSubscriptionPrivateNote(
            $subscription_id,
            __('A PayPal plan change is waiting for the customer to approve it at PayPal. The subscription will change plan only once PayPal confirms it.', 'arraysubs')
        );

        return new \WP_Error(
            'paypal_plan_switch_requires_approval',
            __('PayPal needs the customer to approve this plan change before it takes effect. Send them to PayPal to approve it; the subscription changes plan once PayPal confirms.', 'arraysubs'),
            ['approval_url' => $approval_url, 'requires_approval' => true]
        );
    }


    /**
     * Commit a pending plan switch once PayPal confirms the new plan.
     *
     * Driven by `BILLING.SUBSCRIPTION.UPDATED`, which is PayPal telling us what
     * it now holds. The plan on the event is checked against the plan the pending
     * marker asked for, so an unrelated update cannot complete a switch.
     *
     * @param array $context Event context.
     * @return array{success: bool, message: string}
     */
    public function handleBillingSubscriptionUpdated(array $context): array
    {
        $subscription_id = (int) ($context['subscription_id'] ?? 0);
        $resource        = is_array($context['payload'] ?? null) ? $context['payload'] : [];

        if ($subscription_id <= 0) {
            return ['success' => true, 'ignored' => true, 'message' => 'No subscription resolved for the update event.'];
        }

        $marker = PayPalPendingPlanSwitch::getActive($subscription_id);

        if ([] === $marker) {
            // Not a plan switch. Keep the local billing date aligned with
            // whatever PayPal now holds and acknowledge.
            $this->syncNextPaymentDate($subscription_id, $resource);

            return ['success' => true, 'message' => 'Subscription update acknowledged.'];
        }

        $target_plan_id = (string) $marker['target_plan_id'];
        $event_plan_id  = (string) ($resource['plan_id'] ?? '');

        // Prefer PayPal's own current state over the event body: the event may
        // describe an intermediate step, and this is an irreversible local
        // mutation.
        if (
            ! hash_equals($target_plan_id, $event_plan_id)
            && ! $this->payPalSubscriptionHoldsPlan((string) $marker['remote_subscription_id'], $target_plan_id)
        ) {
            return ['success' => true, 'message' => 'Subscription update did not carry the pending target plan.'];
        }

        return $this->commitPayPalPendingPlanSwitch($subscription_id, $marker);
    }

    /**
     * Apply a confirmed PayPal plan switch to the local subscription.
     *
     * @param int   $subscription_id Subscription post ID.
     * @param array $marker          Pending switch marker.
     * @return array{success: bool, message: string}
     */
    private function commitPayPalPendingPlanSwitch(int $subscription_id, array $marker): array
    {
        if (! class_exists(PlanManager::class) || ! method_exists(PlanManager::class, 'updateSubscriptionProduct')) {
            return ['success' => false, 'message' => 'The plan-switch service is unavailable.'];
        }

        // The plan id is committed first: it is what proves to every later call
        // which PayPal plan this subscription is on, and PayPal already holds it.
        if (! $this->persistCanonicalGatewayMeta(
            $subscription_id,
            [self::META_PAYPAL_PLAN_ID => (string) $marker['target_plan_id']]
        )) {
            return ['success' => false, 'message' => 'The confirmed PayPal plan could not be persisted.'];
        }

        $proration = is_array($marker['proration'] ?? null) ? $marker['proration'] : [];

        // `switch_type` is not optional downstream — it is passed straight into a
        // typed action argument, so a marker missing it would fatal inside the
        // webhook rather than fail cleanly.
        if ('' === (string) ($proration['switch_type'] ?? '')) {
            $proration['switch_type'] = 'crossgrade';
        }

        $result = PlanManager::updateSubscriptionProduct(
            $subscription_id,
            (int) $marker['new_product_id'],
            $proration,
            max(1, (int) $marker['quantity'])
        );

        if (is_wp_error($result)) {
            // The marker stays so a redelivery can retry. PayPal has already
            // changed the plan, so abandoning it here would leave the two sides
            // disagreeing with nothing recording why.
            PaymentLoggingService::logPayment(
                $this->id,
                $subscription_id,
                sprintf(
                    'PayPal confirmed the plan change but the local switch failed (%s); it will be retried.',
                    sanitize_key((string) $result->get_error_code())
                ),
                'error'
            );

            return ['success' => false, 'message' => 'The confirmed PayPal plan switch could not be applied locally.'];
        }

        PayPalPendingPlanSwitch::clear($subscription_id);
        $this->syncNextPaymentDateFromSubscription($subscription_id);

        $this->addSubscriptionPrivateNote(
            $subscription_id,
            __('PayPal confirmed the plan change. The new plan applies from the next billing cycle.', 'arraysubs')
        );

        return ['success' => true, 'message' => 'Pending PayPal plan switch applied.'];
    }

    /**
     * Drop a pending plan switch the customer never approved.
     *
     * Nothing local changed while it was pending, so there is nothing to undo —
     * but PayPal may have recorded the revision request, so the subscription's
     * current plan is re-read and stated rather than assumed.
     *
     * @param int $subscription_id Subscription post ID.
     * @return void
     */
    public function expirePayPalPendingPlanSwitch(int $subscription_id): void
    {
        $marker = PayPalPendingPlanSwitch::get($subscription_id);

        if ([] === $marker) {
            return;
        }

        // Approved at the last moment: complete it instead of discarding it.
        if ($this->payPalSubscriptionHoldsPlan(
            (string) $marker['remote_subscription_id'],
            (string) $marker['target_plan_id']
        )) {
            $this->commitPayPalPendingPlanSwitch($subscription_id, $marker);
            return;
        }

        if (! PayPalPendingPlanSwitch::isExpired($marker)) {
            // Still inside the window — re-arm and leave it alone.
            $this->schedulePayPalPlanSwitchExpiry($subscription_id);
            return;
        }

        PayPalPendingPlanSwitch::clear($subscription_id);

        $this->addSubscriptionPrivateNote(
            $subscription_id,
            __('The pending PayPal plan change was not approved in time and has been abandoned. The subscription stays on its current plan.', 'arraysubs')
        );

        PaymentLoggingService::logPayment(
            $this->id,
            $subscription_id,
            'Pending PayPal plan switch expired without customer approval.'
        );
    }

    /**
     * Schedule the expiry check for a pending plan switch.
     *
     * @param int $subscription_id Subscription post ID.
     * @return void
     */
    private function schedulePayPalPlanSwitchExpiry(int $subscription_id): void
    {
        ActionScheduler::unscheduleAll(
            ActionScheduler::HOOK_EXPIRE_PAYPAL_PLAN_SWITCH,
            [$subscription_id],
            ActionScheduler::GROUP_GATEWAY
        );

        ActionScheduler::scheduleSingle(
            ActionScheduler::HOOK_EXPIRE_PAYPAL_PLAN_SWITCH,
            time() + PayPalPendingPlanSwitch::APPROVAL_TTL + MINUTE_IN_SECONDS,
            [$subscription_id],
            ActionScheduler::GROUP_GATEWAY
        );
    }


    // ─── Pause / Resume ──────────────────────────────────────────────────


    // ─── Payment Method Display ──────────────────────────────────────────

    /**
     * Format stored payment method for UI display.
     *
     * @param int $subscription_id The subscription ID.
     * @return array{gateway: string, title: string, brand: string, last4: string, expiry: string, is_expired: bool, can_update: bool, update_url: string, update_type: string}
     */


    // ─── Payment Method Update ───────────────────────────────────────────


    // ─── Webhook Verification ────────────────────────────────────────────


    // ─── Webhook Parsing ─────────────────────────────────────────────────


    // ─── Entity Resolution ───────────────────────────────────────────────


    // ─── Webhook Event Handlers ──────────────────────────────────────────


    // ─── Private Helpers ─────────────────────────────────────────────────


}
