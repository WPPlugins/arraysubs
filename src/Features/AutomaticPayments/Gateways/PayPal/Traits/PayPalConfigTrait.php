<?php

/**
 * Pay Pal Config Trait
 *
 * Split from PayPalGateway.php — verbatim method moves only, no logic changes.
 *
 * @package ArraySubs\Features\AutomaticPayments\Gateways\PayPal\Traits
 */

namespace ArraySubs\Features\AutomaticPayments\Gateways\PayPal\Traits;

defined('ABSPATH') || exit;


trait PayPalConfigTrait
{
    /**
     * The PayPal webhook events ArraySubs needs subscribed.
     *
     * Kept beside the event map deliberately: an event handled here but not
     * subscribed at PayPal is a silent gap, and PayPal has no API to configure a
     * webhook's event list on the merchant's behalf, so this list is what the
     * settings screen tells them to tick.
     *
     * @return array<int, string>
     */
    public static function getRequiredWebhookEvents(): array
    {
        return [
            'BILLING.SUBSCRIPTION.ACTIVATED',
            'BILLING.SUBSCRIPTION.CANCELLED',
            'BILLING.SUBSCRIPTION.EXPIRED',
            'BILLING.SUBSCRIPTION.SUSPENDED',
            'BILLING.SUBSCRIPTION.UPDATED',
            'BILLING.SUBSCRIPTION.PAYMENT.FAILED',
            'PAYMENT.SALE.COMPLETED',
            'PAYMENT.SALE.DENIED',
            'PAYMENT.SALE.REFUNDED',
            'PAYMENT.SALE.REVERSED',
            'CUSTOMER.DISPUTE.CREATED',
            'CUSTOMER.DISPUTE.RESOLVED',
        ];
    }

    /**
     * PayPal's capability overrides.
     *
     * Only keys that differ from the canonical defaults appear here; the trait
     * merges them so PayPal reports the same key set as every other gateway.
     *
     * @return array<string, bool>
     */
    protected function declareCapabilities(): array
    {
        return [
            'trials'                    => true,
            'refunds'                   => true,
            // /suspend holds billing and /activate releases it. The pause has a
            // duration locally; PayPal's does not, so the scheduled auto-resume
            // is what calls /activate.
            'pause'                     => true,
            'resume'                    => true,
            // Plans are created with quantity_supported and the subscription
            // carries the quantity; PayPal multiplies the per-unit price.
            'quantity'                  => true,
            // Next-cycle switches only, through revise. A switch that needs a
            // payment now is refused, because PayPal does not prorate.
            'plan_switch'               => true,
            // Implemented as a revise onto a cheaper plan. PayPal cannot
            // prorate, so midcycle_amount_update stays false and the retention
            // UI says the discount starts at the next renewal.
            'retention_amount_update'   => true,
            'midcycle_amount_update'    => false,
            // A one-off discount is baked into the plan as a discounted first
            // cycle. PayPal has no coupon object, so a discount that recurs for
            // a set number of cycles cannot be modelled and is refused at
            // checkout rather than silently dropped.
            'coupons'                   => true,
            'recurring_coupons'         => false,
            // GET /v1/billing/subscriptions/{id}/transactions, used to
            // reconcile a renewal whose webhook never arrived.
            'charge_history'            => true,
            // Recurring shipping is sent as a subscription-level shipping_amount
            // that PayPal adds to every cycle.
            'shipping'                  => true,
            // PayPal reports a card-funded subscription's expiry on
            // subscriber.payment_source.card.expiry, which the context capture
            // now stores. A wallet-funded subscription has no card to warn
            // about, and simply produces no warning.
            'card_expiry_notice'        => true,
            // The funding source belongs to the customer's PayPal account and is
            // changed there. ArraySubs has no PayPal call that swaps it on an
            // existing subscription, so My Account shows no update link.
            'payment_method_update'     => false,
            // ArraySubs honours cancel-at-period-end by cancelling the PayPal
            // agreement immediately and keeping local access until the
            // scheduled date — PayPal itself has no scheduled-cancel call, and
            // once cancelled the agreement cannot be reinstated.
            'cancel_at_period_end'      => true,
            'remote_cancel_at_period_end' => false,
            'cancel_at_period_end_reversible' => false,
            // /v1/payments/sale/{id}/refund accepts a partial amount.
            'partial_refunds'           => true,
            'disputes'                  => true,
            'supports_sync'             => true,
            // The gateway creates catalog products and billing plans on
            // checkout; this is product sync in everything but name.
            'product_sync'              => true,
            // A plan's setup_fee covers the ArraySubs signup fee.
            'signup_fee'                => true,
            // PayPal's Subscriptions API owns the billing schedule and fires
            // PAYMENT.SALE.COMPLETED on its own cadence. We cannot initiate a
            // charge, and /capture only takes an already-outstanding balance on
            // a subscription past its failure threshold — it is not an
            // arbitrary off-cycle charge and would not move
            // billing_info.next_billing_time. Early renewal stays unsafe.
            'early_renewal'             => false,
            // There is no PayPal Subscriptions call that moves
            // billing_info.next_billing_time, so a local skip or manual date
            // change cannot be propagated and must be refused.
            'remote_billing_date'       => false,
            // Real limits of the Billing Subscriptions API: one plan per
            // subscription, one subscription per approval. See §7 of the
            // build-out plan for the reference-transactions option that would
            // remove all three.
            'mixed_cart'                => false,
            'multiple_subscriptions'    => false,
            'different_billing_cycles'  => false,
            // A PayPal plan is built from the subscription's own stored
            // schedule and cached per pricing signature, so a customer-chosen
            // interval simply yields its own plan.
            'customer_defined_billing_cycles' => true,
            // The same per-pricing-signature plan cache means a member or
            // dynamic discounted price simply yields its own plan too.
            'customer_defined_pricing'  => true,
        ];
    }

    /**
     * PayPal Subscriptions decides when the next charge happens.
     *
     * @return bool
     */
    public function ownsBillingClock(): bool
    {
        return true;
    }

    /**
     * Why PayPal cannot do the things its capability map says it cannot.
     *
     * Surfaced in the Gateway Health panel and on the subscription screen, so a
     * merchant reads a reason rather than finding a missing button.
     *
     * @return array<string, string>
     */
    public function getUnsupportedCapabilityMessages(): array
    {
        return [
            'payment_method_update'     => __('The customer changes the card or bank account that pays a PayPal subscription in their own PayPal account. ArraySubs cannot replace it, so My Account shows no update link.', 'arraysubs'),
            'card_auto_update'          => __('The funding source belongs to the customer\'s PayPal account, so PayPal manages card replacement itself and ArraySubs is not told about it.', 'arraysubs'),
            'early_renewal'             => __('PayPal can only capture a balance a subscription already owes; it cannot be asked to charge early. Doing so would also leave PayPal\'s own billing date unchanged, so the customer would be charged twice.', 'arraysubs'),
            'remote_billing_date'       => __('PayPal Subscriptions has no call that moves the next billing date, so skipping a payment or changing the renewal date is not possible for PayPal subscriptions.', 'arraysubs'),
            'mixed_cart'                => __('A PayPal subscription covers exactly one plan, so a subscription cannot be bought in the same checkout as ordinary products.', 'arraysubs'),
            'multiple_subscriptions'    => __('PayPal approves one subscription per checkout, so several subscription plans cannot be bought together.', 'arraysubs'),
            'different_billing_cycles'  => __('Each PayPal subscription carries a single billing cycle, so plans on different schedules cannot share one checkout.', 'arraysubs'),
            'recurring_coupons'         => __('PayPal Subscriptions has no coupon object. A discount is built into the plan price instead, which means a discount that should stop after a set number of cycles cannot be modelled.', 'arraysubs'),
            'customer_portal'           => __('PayPal has no merchant-scoped customer portal. Customers manage the agreement from their own PayPal account.', 'arraysubs'),
        ];
    }

    /**
     * PayPal runs its own dunning; ArraySubs must not run a second ladder.
     *
     * The plan's `payment_failure_threshold` decides how many times PayPal
     * retries a failed cycle before suspending the subscription. A local retry
     * would attempt nothing — ArraySubs cannot initiate a PayPal subscription
     * charge — while still burning attempts and sending dunning mail about a
     * charge that PayPal is already retrying on its own cadence.
     *
     * @return array{enabled: bool, max_attempts: int, interval_seconds: int}
     */
    public function getRetryConfig(): array
    {
        return [
            'enabled'          => false,
            'max_attempts'     => 0,
            'interval_seconds' => 0,
        ];
    }

    /**
     * Define gateway settings fields.
     *
     * @return void
     */
    public function init_form_fields(): void
    {
        parent::init_form_fields();

        $webhook_url = rest_url('arraysubs/v1/webhooks/' . $this->getGatewaySlug());

        $this->form_fields['test_mode']['label'] = __('Enable PayPal Sandbox mode', 'arraysubs');

        $this->form_fields = array_merge($this->form_fields, [
            'client_id'     => [
                'title'       => __('Client ID', 'arraysubs'),
                'type'        => 'text',
                'description' => __('Get your credentials from the PayPal Developer Dashboard.', 'arraysubs'),
                'default'     => '',
            ],
            'client_secret' => [
                'title'       => __('Client Secret', 'arraysubs'),
                'type'        => 'password',
                'description' => __('Your PayPal REST API app secret.', 'arraysubs'),
                'default'     => '',
            ],
            'webhook_id'    => [
                'title'       => __('Webhook ID', 'arraysubs'),
                'type'        => 'text',
                'description' => __('Required. The ID of the webhook configured in your PayPal Developer Dashboard. Without it PayPal\'s notifications cannot be verified and no payment can be recognised, so PayPal stays hidden at checkout until it is set.', 'arraysubs'),
                'default'     => '',
            ],
            'webhook_events' => [
                'title'       => __('Required webhook events', 'arraysubs'),
                'type'        => 'title',
                'description' => sprintf(
                    /* translators: %s: comma-separated list of PayPal webhook event names */
                    __('Subscribe your PayPal webhook to these events: %s', 'arraysubs'),
                    '<code>' . implode('</code>, <code>', self::getRequiredWebhookEvents()) . '</code>'
                ),
            ],
            'webhook_url'   => [
                'title'       => __('Webhook URL', 'arraysubs'),
                'type'        => 'title',
                'description' => sprintf(
                    /* translators: %s: webhook endpoint URL */
                    __('Configure this URL as a webhook in your PayPal Developer Dashboard: %s', 'arraysubs'),
                    '<code>' . esc_url($webhook_url) . '</code>'
                ),
            ],
            'checkout_restrictions' => [
                'title'       => __('Checkout Restrictions', 'arraysubs'),
                'type'        => 'title',
                'description' => __('PayPal supports only one subscription per checkout with no mixed items or different billing cycles. Use the arraysubs_arraysubs_paypal_allow_* filters to customize.', 'arraysubs'),
            ],
        ]);
    }

    /**
     * Check if sandbox mode is enabled.
     *
     * @return bool
     */
    public function isTestMode(): bool
    {
        return 'yes' === $this->get_option('test_mode', 'yes');
    }

    /**
     * Check if required API credentials are configured.
     *
     * @return bool
     */
    protected function hasRequiredCredentials(): bool
    {
        $client_id     = $this->get_option('client_id', '');
        $client_secret = $this->get_option('client_secret', '');

        // The Webhook ID is a credential, not a nicety. PayPal owns this
        // subscription's billing clock and every payment is recognised through a
        // webhook; without the ID, verifyWebhookSignature() rejects all of them,
        // so a checkout would take the customer's money and strand the order.
        // Refusing checkout until it is configured is the kinder failure.
        $webhook_id = $this->get_option('webhook_id', '');

        return ! empty($client_id) && ! empty($client_secret) && ! empty($webhook_id);
    }
}
