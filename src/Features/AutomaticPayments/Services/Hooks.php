<?php

/**
 * Automatic Payments Hooks
 *
 * WordPress lifecycle integration for the gateway system.
 * Registers gateways via WooCommerce, responds to core filters,
 * listens to core subscription lifecycle hooks.
 *
 * @package ArraySubs\Features\AutomaticPayments\Services
 * @since 1.0.0
 */

namespace ArraySubs\Features\AutomaticPayments\Services;

defined('ABSPATH') || exit;

use ArraySubs\Supports\ActionScheduler;
use ArraySubs\Supports\GatewayRemoteCancellation;
use ArraySubs\Features\AutomaticPayments\Gateways\Mollie\MollieDelegate;
use ArraySubs\Features\AutomaticPayments\Gateways\Paddle\PaddleBlocksPaymentMethod;
use ArraySubs\Features\AutomaticPayments\Gateways\Stripe\StripeDelegate;
use ArraySubs\Features\AutomaticPayments\Services\Traits\PaymentHooksGatewayRegistrationTrait;
use ArraySubs\Features\AutomaticPayments\Services\Traits\PaymentHooksPaymentFiltersTrait;
use ArraySubs\Features\AutomaticPayments\Services\Traits\PaymentHooksGatewaySyncTrait;
use ArraySubs\Features\AutomaticPayments\Services\Traits\PaymentHooksRenewalsTrait;
use ArraySubs\Features\AutomaticPayments\Services\Traits\PaymentHooksLifecycleTrait;
use ArraySubs\Features\AutomaticPayments\Services\Traits\PaymentHooksScheduledJobsTrait;
use ArraySubs\Features\AutomaticPayments\Services\Traits\PaymentHooksReconciliationTrait;
use ArraySubs\Features\AutomaticPayments\Services\Traits\PaymentHooksGatewayMetaTrait;

/**
 * Automatic Payments Hooks
 */
class Hooks
{
    use PaymentHooksGatewayRegistrationTrait;
    use PaymentHooksPaymentFiltersTrait;
    use PaymentHooksGatewaySyncTrait;
    use PaymentHooksRenewalsTrait;
    use PaymentHooksLifecycleTrait;
    use PaymentHooksScheduledJobsTrait;
    use PaymentHooksReconciliationTrait;
    use PaymentHooksGatewayMetaTrait;

    /**
     * Recurring gateway actions whose successors are currently being created.
     *
     * @var array<int, array<string, mixed>>
     */
    private array $gatewayRecurringScheduleTransitions = [];

    /**
     * Cursor for the bounded Paddle plan-switch recovery sweep.
     */
    private const PADDLE_PLAN_SWITCH_SWEEP_OFFSET_OPTION = 'arraysubspro_paddle_plan_switch_sweep_offset';

    /**
     * Per-order timestamp of the last discovery sweep for a finalized switch.
     */
    private const PADDLE_PLAN_SWITCH_LAST_REFUND_SWEEP_META = '_paddle_plan_switch_last_refund_sweep_at';

    /**
     * Cursor page for the bounded Stripe renewal-verification recovery sweep.
     */
    private const STRIPE_REQUIRES_ACTION_SWEEP_PAGE_OPTION = 'arraysubs_stripe_requires_action_sweep_page';

    /**
     * Enable auto-loading via AbstractLoader.
     *
     * @var bool
     */
    public static $loadable = true;

    /**
     * Initialize hooks.
     */
    public function __construct()
    {
        // Run database migrations
        add_action('init', [DatabaseMigration::class, 'maybeRunMigrations']);

        // Delegates ride third-party WooCommerce gateways rather than
        // registering one of their own. Constructing them is side-effect free
        // beyond adding hooks; each one soft-gates itself on its host plugin.
        new StripeDelegate();
        new MollieDelegate();

        // The delegates are already loaded on every request. Materialize their
        // former Pro aliases now so legacy instanceof/is_a checks work without
        // forcing the much larger checkout gateway classes to load globally.
        class_exists('ArraySubsPro\\Features\\AutomaticPayments\\Gateways\\Stripe\\StripeDelegate');
        class_exists('ArraySubsPro\\Features\\AutomaticPayments\\Gateways\\Mollie\\MollieDelegate');

        // ─── Gateway Registration via WooCommerce ────────────────────────
        add_filter('woocommerce_payment_gateways', [$this, 'registerGateways']);
        add_action('woocommerce_blocks_payment_method_type_registration', [$this, 'registerBlocksPaymentMethods']);
        add_action('woocommerce_rest_checkout_process_payment_with_context', [PaddleBlocksPaymentMethod::class, 'processPaymentWithContext'], 10, 2);
        add_action('admin_enqueue_scripts', [$this, 'enqueueStripePlaceholderAdminScript']);

        // ─── Core Filter Responses ───────────────────────────────────────
        add_filter('arraysubs_is_automatic_payment', [$this, 'filterIsAutomaticPayment'], 10, 2);
        add_filter('arraysubs_should_process_automatic_payment', [$this, 'filterShouldProcessPayment'], 10, 3);
        add_filter('arraysubs_has_automatic_gateways', [$this, 'filterHasAutomaticGateways']);
        add_filter('arraysubs_subscription_supports_retention_offers', [$this, 'filterRetentionOfferSupport'], 10, 3);
        add_filter('arraysubs_pre_retry_charge_verification', [$this, 'filterPreRetryChargeVerification'], 10, 3);
        add_filter('arraysubs_gateway_sync_subscription', [$this, 'filterGatewaySyncSubscription'], 10, 2);
        add_filter('arraysubs_is_awaiting_gateway_settlement', [$this, 'filterAwaitingGatewaySettlement'], 10, 3);
        add_filter('arraysubs_plan_switch_target_eligibility', [$this, 'filterPlanSwitchTargetEligibility'], 10, 4);
        add_filter(GatewayRemoteCancellation::FILTER_AUTO_DOWNGRADE, [$this, 'filterAutoDowngradeRemoteCancellation'], 10, 4);

        // ─── Core Subscription Lifecycle Hooks ───────────────────────────
        add_filter('arraysubs_process_automatic_renewal_payment', [$this, 'processAutomaticRenewalPayment'], 10, 3);
        add_action('arraysubs_data_cancelled', [$this, 'onSubscriptionCancelled'], 10, 3);

        // Webhook-independent gateway context capture. The free plugin
        // fires this synchronously when a paid order is linked to a
        // subscription (initial or renewal). Mirroring the webhook capture
        // here ensures the gateway customer/PM IDs are persisted on the
        // subscription even if the webhook is delayed or missed.
        add_action('arraysubs_gateway_context_captured', [$this, 'onGatewayContextCaptured'], 10, 3);
        add_action('arraysubs_gateway_context_persist_failed', [$this, 'onGatewayContextPersistFailed'], 10, 3);
        add_action('arraysubs_data_cancelled_overdue', [$this, 'onSubscriptionCancelledOverdue'], 10, 2);
        add_action('arraysubs_gateway_subscription_cancelled', [$this, 'onGatewaySubscriptionCancelled'], 10, 2);

        // Bridge the canonical cancellation event to the gateway-cleanup
        // action so automatic gateways can tear down remote billing context
        // regardless of which flow performed the cancel.
        add_action('arraysubs_data_cancelled', [$this, 'refireGatewayCancelledOnDataCancelled'], 10, 1);

        // Pending cancellation gateway-side handling (PayPal/Paddle): the
        // free-plugin layers prevent the local renewal pipeline from charging,
        // but for gateway-controlled subscriptions (PayPal billing agreements,
        // Paddle subscriptions) the gateway runs its own billing schedule and
        // would still charge during the pending-cancel window unless told to
        // stop. Stripe is plugin-controlled and is already covered by the
        // free-plugin layers.
        add_action('arraysubs_data_waiting_cancellation', [$this, 'onPendingCancellationScheduled'], 10, 2);
        add_action('arraysubs_data_cancellation_undone', [$this, 'onPendingCancellationUndone'], 10, 1);

        // Future lifecycle hooks (wired now, core will fire them when features are implemented)
        add_filter('arraysubs_pause_remote_billing', [$this, 'onSubscriptionPaused'], 10, 3);
        add_filter('arraysubs_resume_remote_billing', [$this, 'onSubscriptionResumed'], 10, 2);
        add_action('arraysubs_plan_switch_completed', [$this, 'onPlanSwitchCompleted'], 10, 5);

        // ─── Scheduled Jobs ──────────────────────────────────────────────
        add_action(ActionScheduler::HOOK_CLEANUP_WEBHOOK_EVENTS, [$this, 'cleanupWebhookEvents']);
        add_action(ActionScheduler::HOOK_GATEWAY_RECONCILE, [$this, 'reconcileGateways']);
        add_action(ActionScheduler::HOOK_GATEWAY_META_RETRY, [$this, 'retryGatewayMetaCapture'], 10, 4);
        add_action(
            ActionScheduler::HOOK_SEND_STRIPE_RENEWAL_VERIFICATION,
            [$this, 'sendStripeRenewalVerification'],
            10,
            4
        );
        add_action(
            ActionScheduler::HOOK_SWEEP_STRIPE_RENEWAL_VERIFICATIONS,
            [$this, 'sweepStripeRenewalVerifications']
        );
        add_action(
            ActionScheduler::HOOK_EXPIRE_PADDLE_PLAN_SWITCH_CHECKOUT,
            [$this, 'expirePaddlePlanSwitchCheckout'],
            10,
            4
        );
        add_action(
            ActionScheduler::HOOK_SWEEP_PADDLE_PLAN_SWITCH_CHECKOUTS,
            [$this, 'sweepPaddlePlanSwitchCheckouts']
        );

        // Action Scheduler marks a recurring action complete immediately
        // before it inserts the successor. Keep the same scheduling mutex
        // across that narrow gap so the boot-time ensure pass cannot start a
        // second recurring chain.
        add_action('action_scheduler_begin_execute', [$this, 'holdGatewayRecurringScheduleLock'], 10, 2);
        add_action('action_scheduler_after_execute', [$this, 'holdGatewayRecurringScheduleLock'], 10, 3);
        add_action('action_scheduler_stored_action', [$this, 'releaseGatewayRecurringScheduleLockForSuccessor'], 10, 1);
        add_action(
            'action_scheduler_failed_to_schedule_next_instance',
            [$this, 'releaseGatewayRecurringScheduleLockAfterFailure'],
            10,
            3
        );

        // Schedule recurring cleanup job only after Action Scheduler is initialized.
        \add_action('action_scheduler_init', [$this, 'scheduleRecurringJobs'], 20);
    }

    /**
     * Fires the gateway-cleanup action when a subscription reaches its
     * terminal cancelled state, allowing automatic gateways to clean up
     * remote billing context (billing agreements, gateway subscriptions).
     *
     * @param int $subscription_id Subscription ID.
     * @return void
     */
    public function refireGatewayCancelledOnDataCancelled(int $subscription_id): void
    {
        $subscription_id = absint($subscription_id);
        if ($subscription_id <= 0) {
            return;
        }

        $gateway_slug = \get_post_meta($subscription_id, '_payment_gateway', true);
        if (!empty($gateway_slug)) {
            /**
             * Fires when a subscription is cancelled, allowing automatic gateways
             * to clean up remote billing context.
             *
             * @param int    $subscription_id Subscription ID.
             * @param string $gateway_slug    Payment gateway slug.
             */
            \do_action('arraysubs_gateway_subscription_cancelled', $subscription_id, $gateway_slug);
        }
    }

    // Gateway registration, filter responses, subscription lifecycle handlers,
    // scheduled jobs, sync, reconciliation, and gateway-meta capture live in
    // the composed Traits\PaymentHooks*Trait files.

    // The private "does this subscription have a remote billing agreement?"
    // probe that used to live here — three hard-coded meta keys — is gone.
    // BillingClockOwnership is the single canonical predicate.
}
