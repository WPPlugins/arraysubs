<?php

/**
 * Paddle Gateway
 *
 * Concrete implementation of AbstractArraySubsGateway for Paddle.
 * Paddle is the Merchant of Record (MoR) — it manages billing, tax, and invoicing.
 *
 * Key differences from Stripe:
 * - Paddle manages the recurring billing schedule (no off-session PI)
 * - Product/Price sync is REQUIRED before checkout
 * - Checkout uses Paddle.js overlay (not redirect)
 * - Native pause/resume support
 * - Refunds via Paddle Adjustment API
 * - Paddle handles tax, SCA, disputes internally
 *
 * Settings: WooCommerce > Settings > Payments > Paddle (ArraySubs)
 * Checkout: Paddle.js overlay via Transaction
 * Renewals: Paddle-managed (webhooks confirm charges)
 * Trials: Paddle native trial period on Price object
 *
 * @package ArraySubs\Features\AutomaticPayments\Gateways\Paddle
 * @since 1.0.0
 */

namespace ArraySubs\Features\AutomaticPayments\Gateways\Paddle;

defined('ABSPATH') || exit;

use ArraySubs\Features\AutomaticPayments\Abstracts\AbstractArraySubsGateway;
use ArraySubs\Supports\GatewayMetaStore;
use ArraySubs\Features\AutomaticPayments\Gateways\Paddle\Traits\PaddleCheckoutTrait;
use ArraySubs\Features\AutomaticPayments\Gateways\Paddle\Traits\PaddleCheckoutItemsTrait;
use ArraySubs\Features\AutomaticPayments\Gateways\Paddle\Traits\PaddlePlanSwitchCheckoutTrait;
use ArraySubs\Features\AutomaticPayments\Gateways\Paddle\Traits\PaddlePlanSwitchRefundsTrait;
use ArraySubs\Features\AutomaticPayments\Gateways\Paddle\Traits\PaddlePlanSwitchPricingTrait;
use ArraySubs\Features\AutomaticPayments\Gateways\Paddle\Traits\PaddlePlanSwitchFinalizationTrait;
use ArraySubs\Features\AutomaticPayments\Gateways\Paddle\Traits\PaddleWebhooksTrait;
use ArraySubs\Features\AutomaticPayments\Gateways\Paddle\Traits\PaddleRefundsTrait;
use ArraySubs\Features\AutomaticPayments\Gateways\Paddle\Traits\PaddlePaymentProcessingTrait;
use ArraySubs\Features\AutomaticPayments\Gateways\Paddle\Traits\PaddleBillingTrait;
use ArraySubs\Features\AutomaticPayments\Gateways\Paddle\Traits\PaddleDiscountsTrait;
use ArraySubs\Features\AutomaticPayments\Gateways\Paddle\Traits\PaddleProductsTrait;

/**
 * Paddle Gateway
 */
class PaddleGateway extends AbstractArraySubsGateway
{
    use PaddleCheckoutTrait;
    use PaddleCheckoutItemsTrait;
    use PaddlePlanSwitchCheckoutTrait;
    use PaddlePlanSwitchRefundsTrait;
    use PaddlePlanSwitchPricingTrait;
    use PaddlePlanSwitchFinalizationTrait;
    use PaddleWebhooksTrait;
    use PaddleRefundsTrait;
    use PaddlePaymentProcessingTrait;
    use PaddleBillingTrait;
    use PaddleDiscountsTrait;
    use PaddleProductsTrait;

    /**
     * WooCommerce refund id currently being processed, captured on the way in so
     * it can fence the adjustment request.
     *
     * @var int
     */
    private int $pending_refund_id = 0;

    /**
     * Paddle discount resolver instance.
     *
     * @var PaddleDiscountResolver|null
     */
    private ?PaddleDiscountResolver $discount_resolver = null;

    /**
     * Paddle API client instance.
     *
     * @var PaddleApiClient|null
     */
    private ?PaddleApiClient $api = null;

    /**
     * Product sync service.
     *
     * @var PaddleProductSync|null
     */
    private ?PaddleProductSync $product_sync = null;

    /**
     * Hash of the request body most recently authenticated by this instance.
     *
     * @var string
     */
    private string $verified_webhook_body_hash = '';

    /**
     * Paddle subscription ID meta key.
     *
     * @var string
     */
    const META_PADDLE_SUBSCRIPTION_ID = '_gateway_paddle_subscription_id';

    /**
     * Immutable Paddle price selected for this subscription contract.
     *
     * @var string
     */
    const META_PADDLE_PRICE_ID = '_gateway_paddle_price_id';

    /**
     * Paddle payout amount meta key (for MoR reconciliation).
     *
     * @var string
     */
    const META_PADDLE_PAYOUT_AMOUNT = '_gateway_paddle_payout_amount';

    /**
     * Paddle transaction origin used only to collect a replacement method.
     *
     * @var string
     */
    const ORIGIN_PAYMENT_METHOD_CHANGE = 'subscription_payment_method_change';

    /**
     * Subscription-meta ledger key for handled recurring payment failures.
     *
     * @var string
     */
    const META_PADDLE_FAILED_TRANSACTION_ID = '_paddle_failed_transaction_id';

    /**
     * Order-meta ledger for Paddle's provider-schedule finalization.
     *
     * WooCommerce persists the paid order before firing its
     * `woocommerce_payment_complete` callbacks. A later callback can throw,
     * causing payment_complete() to report failure even though the exact paid
     * transaction is already durable. Keeping provider finalization separate
     * and replayable prevents a redelivery from acknowledging that paid order
     * while leaving Paddle's next billing date unsynchronized.
     *
     * @var string
     */
    const META_PADDLE_RENEWAL_FINALIZED_TRANSACTION_ID = '_paddle_renewal_finalized_transaction_id';

    /**
     * Durable marker written before the non-idempotent checkout create call.
     */
    const META_PADDLE_CHECKOUT_CREATION_KEY = '_paddle_checkout_creation_key';

    /**
     * UTC timestamp written with the checkout-create reservation.
     *
     * This bounds provider reconciliation to the exact creation attempt. It
     * avoids scanning an account-wide transaction history and is deliberately
     * committed before the non-idempotent API request.
     */
    const META_PADDLE_CHECKOUT_CREATION_AT = '_paddle_checkout_creation_at';

    /**
     * Exact Paddle item multiset committed before checkout creation.
     */
    const META_PADDLE_CHECKOUT_ITEMS_HASH = '_paddle_checkout_items_hash';

    /**
     * Product-level cache of immutable dynamic recurring Paddle prices.
     */
    const META_PADDLE_RECURRING_PRICE_CACHE = '_arraysubs_gateway_paddle_recurring_price_cache';

    /**
     * Product-level cache of exact one-time Paddle plan-switch prices.
     */
    const META_PADDLE_PLAN_SWITCH_PRICE_CACHE = '_arraysubs_gateway_paddle_plan_switch_price_cache';

    /**
     * Exact frozen plan-switch contract committed before Paddle checkout.
     */
    const META_PADDLE_PLAN_SWITCH_CONTRACT_HASH = '_paddle_plan_switch_contract_hash';

    /**
     * Existing Paddle subscription that the paid switch must update.
     */
    const META_PADDLE_PLAN_SWITCH_SUBSCRIPTION_ID = '_paddle_plan_switch_subscription_id';

    /**
     * Exact Paddle customer that owned the recurring agreement at checkout.
     */
    const META_PADDLE_PLAN_SWITCH_CUSTOMER_ID = '_paddle_plan_switch_customer_id';

    /**
     * Existing recurring price observed before the paid switch.
     */
    const META_PADDLE_PLAN_SWITCH_OLD_PRICE_ID = '_paddle_plan_switch_old_price_id';

    /**
     * Exact remote product owning the source recurring price.
     */
    const META_PADDLE_PLAN_SWITCH_OLD_PRODUCT_ID = '_paddle_plan_switch_old_product_id';

    /**
     * Exact target recurring price installed after payment.
     */
    const META_PADDLE_PLAN_SWITCH_TARGET_PRICE_ID = '_paddle_plan_switch_target_price_id';

    /**
     * Exact target remote product selected for the switch.
     */
    const META_PADDLE_PLAN_SWITCH_TARGET_PRODUCT_ID = '_paddle_plan_switch_target_product_id';

    /**
     * Exact one-time price used to collect the committed switch balance.
     */
    const META_PADDLE_PLAN_SWITCH_CHARGE_PRICE_ID = '_paddle_plan_switch_charge_price_id';

    /**
     * Provider billing boundary captured before the remote item replacement.
     */
    const META_PADDLE_PLAN_SWITCH_NEXT_BILLED_AT = '_paddle_plan_switch_next_billed_at';

    /**
     * Exact provider billing boundary required after the switch.
     */
    const META_PADDLE_PLAN_SWITCH_TARGET_NEXT_BILLED_AT = '_paddle_plan_switch_target_next_billed_at';

    /**
     * Last instant at which the one-time checkout may remain payable.
     */
    const META_PADDLE_PLAN_SWITCH_CHECKOUT_CUTOFF_AT = '_paddle_plan_switch_checkout_cutoff_at';

    /**
     * Durable proof that the existing Paddle subscription was aligned.
     */
    const META_PADDLE_PLAN_SWITCH_REMOTE_ALIGNED = '_paddle_plan_switch_remote_aligned';

    /**
     * HMAC authenticating the provider-specific plan-switch marker.
     */
    const META_PADDLE_PLAN_SWITCH_PROVIDER_KEY = '_paddle_plan_switch_provider_key';

    /**
     * Durable ledger for an acknowledged failed plan-switch checkout.
     */
    const META_PADDLE_PLAN_SWITCH_FAILED_TRANSACTION_ID = '_paddle_plan_switch_failed_transaction_id';

    /**
     * Exact transaction conclusively cancelled before local abandonment.
     */
    const META_PADDLE_PLAN_SWITCH_CHECKOUT_CLOSED = '_paddle_plan_switch_checkout_closed';

    /**
     * Durable reservation for one compensating full refund.
     */
    const META_PADDLE_PLAN_SWITCH_COMPENSATION_KEY = '_paddle_plan_switch_compensation_key';

    /**
     * Exact Paddle adjustment created for a failed paid switch.
     */
    const META_PADDLE_PLAN_SWITCH_COMPENSATION_ID = '_paddle_plan_switch_compensation_id';

    /**
     * Last authoritative status of the compensating adjustment.
     */
    const META_PADDLE_PLAN_SWITCH_COMPENSATION_STATUS = '_paddle_plan_switch_compensation_status';

    /**
     * Exact covering full adjustment observed for the one-time switch charge.
     */
    const META_PADDLE_PLAN_SWITCH_REFUND_ID = '_paddle_plan_switch_refund_id';

    /**
     * Last authoritative status of the covering full adjustment.
     */
    const META_PADDLE_PLAN_SWITCH_REFUND_STATUS = '_paddle_plan_switch_refund_status';

    /**
     * Durable fail-closed evidence of any non-covering or conflicting refund
     * activity for the exact one-time plan-switch charge.
     */
    const META_PADDLE_PLAN_SWITCH_REFUND_BLOCKED = '_paddle_plan_switch_refund_blocked';

    /**
     * Signed provider-clock boundary established after core finalization.
     *
     * A later external full refund may be mirrored as accounting-only only
     * when Paddle says that its adjustment was created strictly after this
     * complete, empty adjustment-list snapshot.
     */
    const META_PADDLE_PLAN_SWITCH_REFUND_FENCE = '_paddle_plan_switch_refund_fence';

    /**
     * Current signed refund-fence payload version.
     */
    private const PADDLE_PLAN_SWITCH_REFUND_FENCE_VERSION = 1;

    /**
     * Current immutable one-time charge-price contract version.
     */
    private const PADDLE_PLAN_SWITCH_CHARGE_PRICE_CONTRACT_VERSION = 2;

    /**
     * Paddle tax mode that keeps the signed WooCommerce amount fixed gross.
     */
    private const PADDLE_PLAN_SWITCH_CHARGE_TAX_MODE = 'internal';

    /**
     * Independent fallback ledger when the order data store cannot persist a
     * security-critical unsafe-refund marker.
     */
    private const PADDLE_PLAN_SWITCH_REFUND_BLOCK_OPTION_PREFIX = 'arraysubspro_paddle_switch_refund_block_';

    /**
     * Keep checkout closure two hours ahead of Paddle's 30-minute hard limit.
     */
    const PADDLE_PLAN_SWITCH_CHECKOUT_BUFFER = 7200;

    /**
     * Require a useful checkout window before preparing provider objects.
     */
    const PADDLE_PLAN_SWITCH_MIN_CHECKOUT_WINDOW = 600;

    /**
     * Paddle rejects subscription mutations inside either billing boundary's
     * final 30 minutes.
     */
    const PADDLE_PLAN_SWITCH_PROVIDER_HARD_BUFFER = 1800;

    /**
     * Last authoritative Paddle billing boundary stored on a subscription.
     *
     * @var string
     */
    const META_PADDLE_REFUND_ATTEMPT_FENCE = '_arraysubs_paddle_refund_attempt_fence';

    /**
     * Order meta holding the state of an early-renewal charge-then-move sequence.
     *
     * @var string
     */
    const META_PADDLE_EARLY_RENEWAL_INTENT = '_arraysubs_paddle_early_renewal_intent';

    /**
     * Subscription meta blocking early renewal until an admin resolves it.
     *
     * @var string
     */
    const META_PADDLE_EARLY_RENEWAL_BLOCKED = '_arraysubs_paddle_early_renewal_blocked';

    /**
     * Paddle schedule boundary meta key.
     *
     * @var string
     */
    const META_PADDLE_SCHEDULE_BOUNDARY = '_gateway_paddle_schedule_boundary';

    /**
     * Paddle event timestamp in nanoseconds that established the stored
     * billing boundary.
     *
     * @var string
     */
    const META_PADDLE_SCHEDULE_EVENT_TIMESTAMP = '_gateway_paddle_schedule_event_timestamp';

    /**
     * Paddle event timestamp that established the displayed payment method.
     *
     * @var string
     */
    const META_PADDLE_PAYMENT_METHOD_EVENT_TIMESTAMP = '_gateway_paddle_payment_method_event_timestamp';

    /**
     * Paddle event timestamp that established the latest successful renewal
     * transaction on the subscription.
     *
     * @var string
     */
    const META_PADDLE_LAST_TRANSACTION_EVENT_TIMESTAMP = '_gateway_paddle_last_transaction_event_timestamp';

    /**
     * Optional Pro composite-product metadata keys.
     *
     * These identifiers are persisted data contracts, so core can validate a
     * Paddle item graph without loading Pro classes. Product-type detection
     * still soft-gates through class_exists() when the addon is active.
     */
    private const BOX_CONTENTS_META = '_arraysubs_box_contents';
    private const BUNDLE_CONTENTS_META = '_arraysubs_bundle_contents';
    private const BOX_PARENT_META = '_arraysubs_box_parent_subscription';
    private const BUNDLE_PARENT_META = '_arraysubs_bundle_parent_subscription';
    private const BOX_CHILDREN_META = '_arraysubs_box_child_subscriptions';
    private const BUNDLE_CHILDREN_META = '_arraysubs_bundle_child_subscriptions';

    /**
     * Constructor.
     */
    public function __construct()
    {
        $this->id                 = 'arraysubs_paddle';
        $this->method_title       = __('Paddle (ArraySubs)', 'arraysubs');
        $this->method_description = __('Accept payments via Paddle for subscriptions managed by ArraySubs. Paddle is the Merchant of Record.', 'arraysubs');
        $this->has_fields         = false;
        $this->icon               = '';

        $this->supports = [
            'products',
            'refunds',
            'subscriptions',
            'subscription_cancellation',
            'subscription_suspension',
            'subscription_reactivation',
        ];


        // Paddle v2 Billing API event types → normalized
        $this->eventMap = [
            'transaction.completed'       => self::EVENT_PAYMENT_SUCCEEDED,
            'transaction.payment_failed'  => self::EVENT_PAYMENT_FAILED,
            'subscription.canceled'       => self::EVENT_SUBSCRIPTION_CANCELLED,
            'subscription.updated'        => self::EVENT_PAYMENT_METHOD_UPDATED,
            'adjustment.created'          => self::EVENT_REFUND_CREATED,
            'adjustment.updated'          => self::EVENT_REFUND_CREATED,
            // Paddle emits these routine transaction states before the
            // authoritative completed or payment_failed event. They carry no
            // independent ArraySubs lifecycle action and must be acknowledged
            // so Paddle does not retry an intentionally ignored delivery.
            'transaction.created'         => self::EVENT_IGNORED,
            'transaction.ready'           => self::EVENT_IGNORED,
            'transaction.billed'          => self::EVENT_IGNORED,
            'transaction.updated'         => self::EVENT_IGNORED,
            'transaction.paid'            => self::EVENT_IGNORED,
            // Custom Paddle events handled in handleWebhookEvent
            'subscription.created'        => '',
            'subscription.paused'         => '',
            'subscription.resumed'        => '',
        ];

        $this->init_form_fields();
        $this->init_settings();

        // After init_settings(), so declareCapabilities() may read a setting —
        // a capability that is switched off by the merchant must read false.
        $this->initSubscriptionCapabilities();

        $this->title       = $this->get_option('title', __('Paddle', 'arraysubs'));
        $this->description = $this->get_option('description', __('Pay securely via Paddle.', 'arraysubs'));
        $this->enabled     = $this->get_option('enabled', 'no');

        add_action('woocommerce_update_options_payment_gateways_' . $this->id, [$this, 'process_admin_options']);
        add_filter('arraysubs_payment_retry_config', [$this, 'publishRetryConfigForSubscription'], 10, 2);
        add_action('woocommerce_create_refund', [$this, 'captureRefundContext'], 5, 2);
        add_action('wp_enqueue_scripts', [$this, 'enqueueCheckoutAssets']);
        add_filter('woocommerce_thankyou_order_received_text', [$this, 'filterOrderReceivedText'], 10, 2);
        add_action('woocommerce_order_details_before_order_table', [$this, 'renderPendingOrderNotice'], 5);
        add_filter(
            'arraysubs_plan_switch_order_pre_payment',
            [$this, 'preparePlanSwitchOrderPayment'],
            10,
            4
        );
        add_filter(
            'arraysubs_plan_switch_order_pre_finalize',
            [$this, 'preparePlanSwitchOrderFinalization'],
            10,
            4
        );
        add_filter(
            'arraysubs_plan_switch_order_post_finalize',
            [$this, 'persistPlanSwitchRefundOrderingFence'],
            10,
            5
        );
        add_filter(
            'arraysubs_plan_switch_pre_mutation',
            [$this, 'prepareUnpaidPlanSwitchMutation'],
            10,
            3
        );
    }

    // ─── Capabilities ────────────────────────────────────────────────────

    /**
     * Paddle's capability overrides.
     *
     * Only keys that differ from the canonical defaults appear here; the trait
     * merges them so Paddle reports the same key set as every other gateway.
     *
     * @return array<string, bool>
     */
    protected function declareCapabilities(): array
    {
        return [
            'trials'                            => true,
            'refunds'                           => true,
            'supports_sync'                     => true,
            'product_sync'                      => true,
            'plan_switch'                       => true,
            'pause'                             => true,
            'resume'                            => true,
            'cancel_at_period_end'              => true,
            // PATCH /subscriptions/{id} with scheduled_change
            // {action: cancel, effective_at: next_billing_period}, removable.
            'remote_cancel_at_period_end'       => true,
            'cancel_at_period_end_reversible'   => true,
            'card_auto_update'                  => true,
            // Paddle reports the funding card's expiry on a transaction's
            // payments[].method_details.card, which the payment-method handler
            // already persists; the warning itself is computed locally.
            'card_expiry_notice'                => true,
            'hosted_payment_page'               => true,
            'customer_portal'                   => true,
            'mixed_cart'                        => true,
            'multiple_subscriptions'            => true,
            'different_billing_cycles'          => false,
            // Renewals are billed from a per-product synced Paddle price, so a
            // customer-chosen interval would be silently ignored.
            'customer_defined_billing_cycles'   => false,
            // Same synced-price constraint: a member/dynamic discount changes
            // the recurring amount away from the synced Paddle price, and the
            // checkout contract check would reject the transaction anyway.
            'customer_defined_pricing'          => false,
            // Checkout items already carry a per-line quantity.
            'quantity'                          => true,
            // Fee and shipping lines are sent as their own one-time prices, so
            // Paddle's total matches the order's.
            'signup_fee'                        => true,
            'shipping'                          => true,
            // Paddle raises chargeback adjustments itself and reverses them when
            // the seller wins; both are routed to the dispute handlers.
            'disputes'                          => true,
            // Adjustment `type: partial` with an exact allocation across the
            // transaction's own txnitm_* items, behind a per-attempt fence.
            'partial_refunds'                   => true,
            // PATCH /subscriptions/{id} moves next_billed_at, which is what
            // makes skip and manual date changes possible on Paddle.
            'remote_billing_date'               => true,
            // GET /transactions filtered by subscription, used to reconcile a
            // renewal whose notification never arrived.
            'charge_history'                    => true,
            // Paddle discounts: percentage or flat, `recur` for renewals, and
            // `maximum_recurring_intervals` for "for the next N renewals".
            'coupons'                           => true,
            'recurring_coupons'                 => true,
            // PATCH /subscriptions/{id} with effective_from "immediately" is a
            // genuine mid-cycle change, which PayPal cannot do.
            'retention_amount_update'           => true,
            'midcycle_amount_update'            => true,
            // POST /subscriptions/{id}/charge bills immediately but explicitly
            // does not move next_billed_at — the charge is not held against the
            // subscription entity. So an early renewal is two operations that
            // must both land, and the failure mode of the second one is a
            // double charge. It stays behind a merchant setting that is off by
            // default rather than being simply on.
            'early_renewal'                     => 'yes' === $this->get_option('early_renewal_enabled', 'no'),
        ];
    }

    /**
     * Why Paddle cannot do the things its capability map says it cannot.
     *
     * Surfaced in the Gateway Health panel so a merchant reads a reason
     * rather than finding a payment method silently missing at checkout.
     *
     * @return array<string, string>
     */
    public function getUnsupportedCapabilityMessages(): array
    {
        return [
            'customer_defined_billing_cycles' => __('Paddle bills renewals from a per-product synced price on the product\'s own schedule, so a customer-selected billing cycle would be silently ignored.', 'arraysubs'),
            'customer_defined_pricing'        => __('Paddle bills renewals from a per-product synced price, so a member or dynamic discount that changes the recurring amount cannot be honoured on renewals.', 'arraysubs'),
        ];
    }

    /**
     * Paddle owns the subscription schedule through next_billed_at.
     *
     * @return bool
     */
    public function ownsBillingClock(): bool
    {
        return true;
    }

    /**
     * Paddle runs its own dunning; ArraySubs must not run a second ladder.
     *
     * As Merchant of Record Paddle owns recovery entirely — it retries failed
     * transactions on its own schedule and emails the customer itself.
     * ArraySubs cannot initiate a Paddle subscription charge, so a local retry
     * ladder would only consume attempts and duplicate dunning mail.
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

    // ─── Settings ────────────────────────────────────────────────────────

    /**
     * Define gateway settings fields.
     *
     * @return void
     */
    public function init_form_fields(): void
    {
        parent::init_form_fields();

        $webhook_url = rest_url('arraysubs/v1/webhooks/' . $this->getGatewaySlug());
        $checkout_url = function_exists('wc_get_checkout_url') ? wc_get_checkout_url() : home_url('/checkout/');

        // Override test_mode label for Paddle
        $this->form_fields['test_mode']['label'] = __('Enable Paddle Sandbox mode', 'arraysubs');

        $this->form_fields = array_merge($this->form_fields, [
            'api_key'        => [
                'title'       => __('API Key', 'arraysubs'),
                'type'        => 'password',
                'description' => __('Your Paddle API key from Paddle Dashboard → Developer Tools → Authentication.', 'arraysubs'),
                'default'     => '',
            ],
            'client_token'   => [
                'title'       => __('Client-Side Token', 'arraysubs'),
                'type'        => 'text',
                'description' => __('Client-side token for Paddle.js frontend initialization.', 'arraysubs'),
                'default'     => '',
            ],
            'seller_id'      => [
                'title'       => __('Seller ID', 'arraysubs'),
                'type'        => 'text',
                'description' => __('Your Paddle Seller/Vendor ID from Paddle Dashboard.', 'arraysubs'),
                'default'     => '',
            ],
            'default_tax_category' => [
                'title'       => __('Default tax category', 'arraysubs'),
                'type'        => 'select',
                'options'     => PaddleTaxResolver::getTaxCategoryLabels(),
                'default'     => 'standard',
                'description' => __('Used for subscription products that do not set their own category on the product screen. As Merchant of Record, Paddle remits tax on your behalf using this value, so choose the one that describes what you sell rather than the cheapest. Standard is right for physical goods and little else.', 'arraysubs'),
                'desc_tip'    => false,
            ],
            'early_renewal_enabled' => [
                'title'       => __('Allow early renewal', 'arraysubs'),
                'type'        => 'checkbox',
                'label'       => __('Let customers pay a renewal before it is due', 'arraysubs'),
                'default'     => 'no',
                'description' => __('Off by default, and deliberately so. Paddle bills an early renewal as a separate charge that does not move the subscription\'s next billing date, so ArraySubs has to charge and then move that date as two operations. If the second one fails the customer has paid and Paddle would bill again on the original date, so ArraySubs stops all further early renewals for that subscription and asks an administrator to resolve it. Only turn this on once you have tested it on your own account.', 'arraysubs'),
                'desc_tip'    => false,
            ],
            'webhook_secret' => [
                'title'       => __('Webhook Secret', 'arraysubs'),
                'type'        => 'password',
                'description' => __('Required. Notification destination secret key from Paddle Dashboard → Developer Tools → Notifications. Paddle notifications are the only way payments are recognised, so Paddle stays hidden at checkout until this is set.', 'arraysubs'),
                'default'     => '',
            ],
            'default_payment_link' => [
                'title'       => __('Default Payment Link', 'arraysubs'),
                'type'        => 'title',
                'description' => sprintf(
                    /* translators: 1: recommended checkout URL, 2: Paddle sandbox settings link, 3: Paddle live settings link */
                    __('Paddle requires a Default Payment Link before checkout transactions can be created. In Paddle Dashboard, open Checkout → Checkout settings → Default payment link and set it to your WooCommerce checkout page: %1$s. Use %2$s for sandbox setup and %3$s for live setup. Sandbox can use this test domain; live mode requires an approved domain. Paddle adds _ptxn to this URL and ArraySubs opens the transaction in the Paddle overlay.', 'arraysubs'),
                    '<code>' . esc_url($checkout_url) . '</code>',
                    '<a href="' . esc_url('https://sandbox-vendors.paddle.com/checkout-settings') . '" target="_blank" rel="noopener noreferrer">' . esc_html__('Sandbox Checkout settings', 'arraysubs') . '</a>',
                    '<a href="' . esc_url('https://vendors.paddle.com/checkout-settings') . '" target="_blank" rel="noopener noreferrer">' . esc_html__('Live Checkout settings', 'arraysubs') . '</a>'
                ),
            ],
            'webhook_url'    => [
                'title'       => __('Webhook URL', 'arraysubs'),
                'type'        => 'title',
                'description' => sprintf(
                    /* translators: %s: webhook endpoint URL */
                    __('Configure this URL as a notification destination in your Paddle Dashboard: %s', 'arraysubs'),
                    '<code>' . esc_url($webhook_url) . '</code>'
                ),
            ],
            'checkout_restrictions' => [
                'title'       => __('Checkout Restrictions', 'arraysubs'),
                'type'        => 'title',
                'description' => __('Paddle supports multiple subscriptions only with the same billing cycle. Different billing cycles are not supported. Use the arraysubs_arraysubs_paddle_allow_* filters to customize.', 'arraysubs'),
            ],
        ]);
    }

    // ─── API Client & Services ───────────────────────────────────────────

    /**
     * Get or create the Paddle API client.
     *
     * @return PaddleApiClient
     */
    private function getApi(): PaddleApiClient
    {
        if (null === $this->api) {
            $api_key     = $this->get_option('api_key', '');
            $environment = $this->isTestMode() ? 'sandbox' : 'production';

            $this->api = new PaddleApiClient($api_key, $environment);
        }

        return $this->api;
    }

    /**
     * Get or create the product sync service.
     *
     * @return PaddleProductSync
     */
    private function getProductSync(): PaddleProductSync
    {
        if (null === $this->product_sync) {
            $environment = $this->getPaddleEnvironment();
            $this->product_sync = new PaddleProductSync(
                $this->getApi(),
                $environment,
                function (\WC_Product $product): string {
                    return $this->resolvePaddleProductIdUnderLock($product);
                },
                function (int $product_id, callable $callback) use ($environment) {
                    return $this->withPaddleRecurringPriceLock(
                        $environment,
                        $product_id,
                        $callback
                    );
                }
            );
        }

        return $this->product_sync;
    }

    /**
     * Return the exact configured Paddle environment.
     *
     * @return string
     */
    private function getPaddleEnvironment(): string
    {
        return $this->isTestMode() ? 'sandbox' : 'production';
    }

    /**
     * Get the Paddle discount resolver.
     *
     * @return PaddleDiscountResolver
     */
    private function getDiscountResolver(): PaddleDiscountResolver
    {
        if (null === $this->discount_resolver) {
            $this->discount_resolver = new PaddleDiscountResolver(
                $this->getApi(),
                $this->getPaddleEnvironment()
            );
        }

        return $this->discount_resolver;
    }

    // ─── Discounts ───────────────────────────────────────────────────────


    // ─── WC Availability ─────────────────────────────────────────────────

    /**
     * Check if required Paddle API credentials are configured.
     *
     * @return bool
     */
    protected function hasRequiredCredentials(): bool
    {
        $api_key      = $this->get_option('api_key', '');
        $client_token = $this->get_option('client_token', '');

        // The webhook secret is a credential too. Paddle owns this
        // subscription's billing clock and processRenewalPayment() is a
        // deliberate no-op — the notification is the only channel by which money
        // is recognised. Without the secret every notification is rejected, so a
        // checkout would take money and strand the order.
        $webhook_secret = $this->get_option('webhook_secret', '');

        return ! empty($api_key) && ! empty($client_token) && ! empty($webhook_secret);
    }


    // ─── Checkout: Subscription Payment ──────────────────────────────────


    // ─── Early Renewal ───────────────────────────────────────────────────


    // ─── Reconciliation ──────────────────────────────────────────────────


    // ─── Refund ──────────────────────────────────────────────────────────


    // ─── Recurring Payment ───────────────────────────────────────────────


    // ─── Trial Setup ─────────────────────────────────────────────────────


    // ─── Payment Context Capture ─────────────────────────────────────────


    // ─── Cancellation ────────────────────────────────────────────────────


    // ─── Pause / Resume (Paddle-Specific Overrides) ──────────────────────


    // ─── Product Sync (Paddle-Specific Override) ─────────────────────────


    // ─── Payment Method Display ──────────────────────────────────────────


    // ─── Payment Method Update ───────────────────────────────────────────


    // ─── Webhook: Verify Signature ───────────────────────────────────────


    // ─── Webhook: Parse ──────────────────────────────────────────────────


    // ─── Webhook: Resolve Entity IDs ─────────────────────────────────────


    // ─── Webhook Event Handlers ──────────────────────────────────────────


    // ─── Paddle-Specific Webhook Handlers ────────────────────────────────


    // ─── Private Helpers ─────────────────────────────────────────────────


    /**
     * Format an amount for Paddle (string in minor units).
     *
     * @param string $amount   Decimal amount (e.g., "29.99").
     * @param string $currency Currency code.
     * @return string Amount in minor units.
     */
    private function formatAmountForPaddle(string $amount, string $currency): string
    {
        $zero_decimal = ['BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW', 'MGA', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'];

        if (in_array(strtoupper($currency), $zero_decimal, true)) {
            return (string) (int) round((float) $amount);
        }

        return (string) (int) round((float) $amount * 100);
    }

    /**
     * Parse an amount from Paddle minor units to decimal.
     *
     * @param string $amount   Amount in minor units.
     * @param string $currency Currency code.
     * @return string Decimal amount.
     */
    private function parseAmountFromPaddle(string $amount, string $currency): string
    {
        $zero_decimal = ['BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW', 'MGA', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'];

        if (in_array(strtoupper($currency), $zero_decimal, true)) {
            return (string) (int) $amount;
        }

        return number_format((float) $amount / 100, 2, '.', '');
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
                'Could not persist Paddle gateway metadata for subscription %1$d: %2$s',
                $subscription_id,
                sanitize_key($result->get_error_code())
            )
        );

        return false;
    }

    /**
     * Build a capture failure response.
     *
     * @param string $message Error message.
     * @return array
     */
    private function buildCaptureFailure(string $message): array
    {
        return [
            'success'                  => false,
            'gateway_slug'             => $this->id,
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
            'gateway_slug'             => $this->id,
            'remote_customer_id'       => '',
            'remote_payment_method_id' => '',
            'remote_transaction_id'    => '',
            'brand'                    => '',
            'last4'                    => '',
            'payment_method_type'      => '',
            'message'                  => __('Paddle context capture was skipped because the subscription is detached.', 'arraysubs'),
            'raw'                      => [],
        ];
    }
}
