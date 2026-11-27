<?php

/**
 * Email Manager Service
 *
 * Manages all subscription-related emails and integrates with WooCommerce.
 *
 * @package ArraySubs\Features\Emails\Services
 * @since 1.0.0
 */

namespace ArraySubs\Features\Emails\Services;

defined('ABSPATH') || exit;

use ArraySubs\Features\Emails\Abstracts\BaseSubscriptionEmail;
use ArraySubs\Features\Emails\Emails\NewSubscriptionEmail;
use ArraySubs\Features\Emails\Emails\RenewalReminderEmail;
use ArraySubs\Features\Emails\Emails\RenewalInvoiceEmail;
use ArraySubs\Features\Emails\Emails\PaymentSuccessfulEmail;
use ArraySubs\Features\Emails\Emails\PaymentFailedEmail;
use ArraySubs\Features\Emails\Emails\SubscriptionOnHoldEmail;
use ArraySubs\Features\Emails\Emails\SubscriptionCancelledEmail;
use ArraySubs\Features\Emails\Emails\SubscriptionPendingCancellationEmail;
use ArraySubs\Features\Emails\Emails\SubscriptionExpiredEmail;
use ArraySubs\Features\Emails\Emails\SubscriptionExpiringSoonEmail;
use ArraySubs\Features\Emails\Emails\RetentionDiscountAcceptedEmail;
use ArraySubs\Features\Emails\Emails\SkipUndoneEmail;
use ArraySubs\Features\Emails\Emails\SubscriptionReactivatedEmail;
use ArraySubs\Features\Emails\Emails\SubscriptionPausedEmail;
use ArraySubs\Features\Emails\Emails\SubscriptionResumedEmail;
use ArraySubs\Features\Emails\Emails\SubscriptionSkippedEmail;
use ArraySubs\Features\Emails\Emails\TrialStartedEmail;
use ArraySubs\Features\Emails\Emails\TrialConvertedEmail;
use ArraySubs\Features\Emails\Emails\AutoDowngradeEmail;
use ArraySubs\Features\Emails\Emails\CustomerCardExpiringEmail;
use ArraySubs\Features\Emails\Emails\RenewalRequiresVerificationEmail;
use ArraySubs\Features\PlanSwitching\Services\AutoDowngradeHandler;
use ArraySubs\Features\PlanSwitching\Services\PlanManager;
use ArraySubs\Features\RecurringBilling\Services\TrialChargeNotice;
use ArraySubs\Features\RecurringBilling\Services\TrialConverter;
use ArraySubs\Features\Emails\Emails\AdminNewSubscriptionEmail;
use ArraySubs\Features\Emails\Emails\AdminPaymentFailedEmail;
use ArraySubs\Features\Emails\Emails\AdminSubscriptionCancelledEmail;
use ArraySubs\Features\Emails\Emails\AdminSubscriptionPendingCancellationEmail;
use ArraySubs\Features\AutomaticPayments\Gateways\Stripe\StripeDelegate;
use ArraySubs\Features\AutomaticPayments\Services\PaymentLoggingService;
use ArraySubs\Supports\ActionScheduler;
use ArraySubs\Supports\Config;

/**
 * Email Manager class
 */
class EmailManager
{
    /** The service initialized by the normal core feature boot. */
    private static ?self $instance = null;

    /** Per-recipient delivery dates for a pending-cancellation notification. */
    private const PENDING_CANCELLATION_DELIVERIES_META = '_arraysubs_pending_cancel_email_deliveries';

    /**
     * Subscription ledger for exact payment-failure email effects.
     *
     * @var string
     */
    private const PAYMENT_FAILURE_EMAIL_EFFECTS_META = '_arraysubs_gateway_payment_failure_email_effects';

    /**
     * Keep the failure-email ledger bounded on long-running subscriptions.
     *
     * @var int
     */
    private const PAYMENT_FAILURE_EMAIL_EFFECTS_LIMIT = 100;

    /**
     * Seconds before an interrupted email-delivery claim can be recovered.
     *
     * Email delivery happens synchronously. One hour comfortably exceeds the
     * bundled PHPMailer connection/command timeout (300 seconds), its doubled
     * DATA-command limit, and normal template/mail-hook runtime without letting
     * another worker steal a live claim. An interrupted worker is recoverable
     * after the lease expires.
     *
     * @var int
     */
    private const PAYMENT_FAILURE_EMAIL_CLAIM_TTL = 3600;

    /**
     * Exact WooCommerce failure-email effects claimed by this PHP request.
     *
     * The durable pending claim excludes competing workers. This request-local
     * map lets repeated recipient reads belonging to the winning delivery pass
     * until WooCommerce reports the actual mail result. The delivery callback
     * clears the map so a second trigger in the same request consults the
     * finalized ledger instead of bypassing it.
     *
     * @var array<string, array<string, mixed>>
     */
    private array $woocommerce_failure_email_request_claims = [];

    /**
     * Nested exact-delivery frames, keyed by WC_Email object ID.
     *
     * WooCommerce reuses singleton email objects. A hook fired by a nested
     * trigger of the same class must not finalize the outer payment attempt,
     * so each observed trigger owns a unique LIFO frame containing its exact
     * subscription and renewal order.
     *
     * @var array<int, array<int, array<string, mixed>>>
     */
    private array $payment_failure_email_delivery_frames = [];

    /**
     * Enable auto-loading
     *
     * @var bool
     */
    public static $loadable = true;

    /**
     * Registered email classes
     *
     * @var array
     */
    private array $email_classes = [];

    /**
     * Constructor
     */
    public function __construct()
    {
        self::$instance = $this;
        $this->register_email_classes();

        // Register with WooCommerce
        add_filter('woocommerce_email_classes', [$this, 'add_email_classes']);
        $this->suppress_woocommerce_renewal_order_emails();

        // Enqueue placeholder helper script on WooCommerce email settings
        add_action('admin_enqueue_scripts', [$this, 'enqueue_placeholder_helper']);

        // Subscription lifecycle hooks
        add_action('arraysubs_data_status_changed', [$this, 'on_status_change'], 10, 3);
        add_action('arraysubs_data_created', [$this, 'on_subscription_created'], 10, 2);

        // Scheduled (end-of-period) cancellation hooks
        // 'arraysubs_data_waiting_cancellation' fired in: cancellation-helpers.php,
        // SubscriptionAdmin/REST/SubscriptionController.php, CancellationFlow/REST/CancellationController.php
        add_action('arraysubs_data_waiting_cancellation', [$this, 'on_waiting_cancellation'], 10, 2);

        // Reset the pending-cancel email-sent guard when a scheduled
        // cancellation is undone, so a future re-schedule can email again.
        add_action('arraysubs_data_cancellation_undone', [$this, 'on_cancellation_undone'], 10, 1);

        // Renewal invoice hooks
        // 'arraysubs_renewal_invoice_created' fired in: RecurringBilling/RenewalProcessor::createRenewalInvoice()
        // This is the main flow when invoice is created X hours before due date
        // Send after recurring coupons (5), Pro credit (10) and carried
        // checkout fields (20), before lifecycle consumers (30).
        add_action('arraysubs_renewal_invoice_created', [$this, 'on_renewal_invoice_created'], 25, 2);

        // Payment hooks
        add_action('arraysubs_order_paid', [$this, 'on_payment_complete'], 10, 2);
        add_action('arraysubs_payment_failed', [$this, 'on_payment_failed'], 10, 3);
        add_action('arraysubs_renewal_payment_failed', [$this, 'on_renewal_payment_failed'], 10, 3);
        add_action('arraysubs_gateway_payment_failed', [$this, 'on_gateway_payment_failed'], 10, 5);
        add_action('arraysubs_renewal_requires_verification', [$this, 'on_renewal_requires_verification'], 10, 4);
        add_action('arraysubs_card_expiring', [$this, 'on_card_expiring'], 10, 3);

        // Renewal payment complete (after renewal order is paid)
        // 'arraysubs_renewal_payment_complete' fired in: Subscriptions/Services/OrderIntegration::processRenewalPayment()
        add_action('arraysubs_renewal_payment_complete', [$this, 'on_renewal_payment_complete'], 10, 2);

        // Trial hooks
        // 'arraysubs_trial_started' fired in: Subscriptions/Services/OrderIntegration.php
        add_action('arraysubs_trial_started', [$this, 'on_trial_started'], 10, 1);
        // 'arraysubs_trial_converted' fired in: RecurringBilling/Services/TrialConverter.php
        // (announcePaidConversion() for a paid trial-end renewal, convertTrialToActive() for End Trial)
        add_action('arraysubs_trial_converted', [$this, 'on_trial_converted'], 10, 2);

        // Subscription reactivated
        // 'arraysubs_data_reactivated' fired in: Subscriptions/Services/Hooks.php::reactivateSubscription()
        add_action('arraysubs_data_reactivated', [$this, 'on_subscription_reactivated'], 10, 2);

        // Auto-downgrade completed
        // 'arraysubs_auto_downgrade_completed' fired in: PlanSwitching/Services/AutoDowngradeHandler::executeAutoDowngrade()
        add_action('arraysubs_auto_downgrade_completed', [$this, 'on_auto_downgrade_completed'], 10, 3);

        // Retention discount accepted
        // 'arraysubs_retention_offer_accepted' is fired by ArraySubs Pro
        // (CancellationFlow/Services/RetentionOfferProcessor::processOffer());
        // without Pro the hook never fires and this email stays dormant. It
        // also never fires while the Cancellation Flow module is switched off.
        add_action('arraysubs_retention_offer_accepted', [$this, 'on_retention_offer_accepted'], 10, 3);

        // Scheduled email hooks (from Action Scheduler)
        add_action(ActionScheduler::HOOK_SEND_RENEWAL_REMINDER, [$this, 'send_renewal_reminder'], 10, 2);
        add_action(ActionScheduler::HOOK_SEND_PAYMENT_FAILED, [$this, 'send_payment_failed_email'], 10, 2);
        add_action(ActionScheduler::HOOK_SEND_EXPIRING_SOON, [$this, 'send_expiring_soon_email'], 10, 1);
    }

    /**
     * Register email classes
     */
    private function register_email_classes(): void
    {
        // Customer emails
        $this->email_classes = [
            'new_subscription'           => NewSubscriptionEmail::class,
            'renewal_reminder'           => RenewalReminderEmail::class,
            'renewal_invoice'            => RenewalInvoiceEmail::class,
            'payment_successful'         => PaymentSuccessfulEmail::class,
            'payment_failed'             => PaymentFailedEmail::class,
            'subscription_on_hold'       => SubscriptionOnHoldEmail::class,
            'subscription_pending_cancellation' => SubscriptionPendingCancellationEmail::class,
            'subscription_cancelled'     => SubscriptionCancelledEmail::class,
            'subscription_expired'       => SubscriptionExpiredEmail::class,
            'expiring_soon'              => SubscriptionExpiringSoonEmail::class,
            'auto_downgrade'             => AutoDowngradeEmail::class,
            'retention_discount_accepted' => RetentionDiscountAcceptedEmail::class,
            'subscription_reactivated'   => SubscriptionReactivatedEmail::class,
            'subscription_skipped'       => SubscriptionSkippedEmail::class,
            'skip_undone'                => SkipUndoneEmail::class,
            'subscription_paused'        => SubscriptionPausedEmail::class,
            'subscription_resumed'       => SubscriptionResumedEmail::class,
            'trial_started'              => TrialStartedEmail::class,
            'trial_converted'            => TrialConvertedEmail::class,
            'renewal_requires_verification' => RenewalRequiresVerificationEmail::class,
            'card_expiring'              => CustomerCardExpiringEmail::class,
            // Admin emails
            'admin_new_subscription'     => AdminNewSubscriptionEmail::class,
            'admin_payment_failed'       => AdminPaymentFailedEmail::class,
            'admin_subscription_pending_cancellation' => AdminSubscriptionPendingCancellationEmail::class,
            'admin_subscription_cancelled' => AdminSubscriptionCancelledEmail::class,
        ];
    }

    /**
     * Add email classes to WooCommerce
     *
     * @param array $emails Existing email classes
     * @return array
     */
    public function add_email_classes(array $emails): array
    {
        foreach ($this->email_classes as $id => $class) {
            $email_key = 'arraysubs_' . $id;
            $emails[$email_key] = new $class();
        }
        return $emails;
    }

    /**
     * Send renewal verification email.
     *
     * @param int    $subscription_id Subscription ID.
     * @param int    $order_id        Renewal order ID.
     * @param string $intent_id       Stripe PaymentIntent ID.
     * @param string $gateway         Gateway slug.
     * @return void
     */
    public function on_renewal_requires_verification(int $subscription_id, int $order_id, string $intent_id = '', string $gateway = ''): void
    {
        if (! arraysubs_is_email_enabled('renewal_requires_verification')) {
            return;
        }

        $order      = wc_get_order($order_id);
        $action_url = $order instanceof \WC_Order
            ? add_query_arg('wc-stripe-confirmation', 1, $order->get_checkout_payment_url(false))
            : (string) get_post_meta($subscription_id, '_arraysubs_payment_action_url', true);

        arraysubs_send_subscription_email(
            'renewal_requires_verification',
            $subscription_id,
            [
                'order_id'   => $order_id,
                'intent_id'  => $intent_id,
                'gateway'    => $gateway,
                'action_url' => $action_url,
            ]
        );
    }

    /**
     * Send card expiring email.
     *
     * @param int    $subscription_id Subscription ID.
     * @param array  $payload         Stripe payload.
     * @param string $gateway         Gateway slug.
     * @return void
     */
    public function on_card_expiring(int $subscription_id, array $payload = [], string $gateway = ''): void
    {
        if (! arraysubs_is_email_enabled('card_expiring')) {
            return;
        }

        arraysubs_send_subscription_email(
            'card_expiring',
            $subscription_id,
            [
                'payload' => $payload,
                'gateway' => $gateway,
            ]
        );
    }

    /**
     * Suppress generic WooCommerce order emails for ArraySubs-owned flows.
     *
     * Renewal orders keep WooCommerce's admin notifications but suppress its
     * customer messages in favor of ArraySubs lifecycle emails. Authenticated
     * credit-only plan switches suppress both customer and admin messages
     * because they are audit settlements rather than sales.
     *
     * @return void
     */
    private function suppress_woocommerce_renewal_order_emails(): void
    {
        $customer_email_filters = [
            'woocommerce_email_recipient_customer_processing_order',
            'woocommerce_email_recipient_customer_completed_order',
            'woocommerce_email_recipient_customer_on_hold_order',
            'woocommerce_email_recipient_customer_invoice',
            'woocommerce_email_recipient_customer_failed_order',
        ];

        foreach ($customer_email_filters as $filter) {
            add_filter($filter, [$this, 'suppress_woocommerce_renewal_order_email'], 10, 3);
        }

        // A synchronous renewal failure and its Stripe webhook can race from
        // the same pending order snapshot. WooCommerce would then deliver its
        // admin failed-order email twice even though both requests describe
        // one provider attempt. Claim that one exact email effect before the
        // generic mailer runs; ArraySubs customer/admin lifecycle emails keep
        // their own independent effect keys.
        add_filter(
            'woocommerce_email_recipient_failed_order',
            [$this, 'dedupe_woocommerce_stripe_renewal_failed_order_email'],
            9,
            3
        );
        add_action(
            'woocommerce_email_sent',
            [$this, 'on_woocommerce_failure_email_sent'],
            10,
            3
        );
        add_action(
            'woocommerce_email_disabled',
            [$this, 'on_woocommerce_failure_email_disabled'],
            10,
            2
        );
        add_action(
            'woocommerce_email_skipped',
            [$this, 'on_woocommerce_failure_email_skipped'],
            10,
            3
        );

        $credit_only_email_filters = [
            'woocommerce_email_recipient_new_order',
            'woocommerce_email_recipient_cancelled_order',
            'woocommerce_email_recipient_failed_order',
            'woocommerce_email_recipient_customer_refunded_order',
        ];

        foreach ($credit_only_email_filters as $filter) {
            add_filter($filter, [$this, 'suppress_woocommerce_credit_only_order_email'], 10, 3);
        }
    }

    /**
     * Suppress WooCommerce customer email recipient for ArraySubs-owned orders.
     *
     * @param string          $recipient Email recipient.
     * @param \WC_Order|mixed $order     Order object.
     * @param mixed           $email     Email object.
     * @return string Recipient or empty string.
     */
    public function suppress_woocommerce_renewal_order_email(string $recipient, $order, $email = null): string
    {
        if ($order instanceof \WC_Order && 'yes' === $order->get_meta('_is_renewal_order', true)) {
            return '';
        }

        if (
            $order instanceof \WC_Order
            && PlanManager::isProrationOrderCreditOnlySettlement($order)
        ) {
            return '';
        }

        return $recipient;
    }

    /**
     * Deliver WooCommerce's admin failed-order email once per Stripe attempt.
     *
     * This filter only obtains a short-lived pending claim. It deliberately
     * does not mark the effect sent: WooCommerce reports the real wp_mail()
     * result through woocommerce_email_sent, where the claim is finalized or
     * released. Ambiguous legacy failures fail open and retain WooCommerce's
     * historical delivery behavior.
     *
     * @param string          $recipient Email recipient.
     * @param \WC_Order|mixed $order     Order object.
     * @param mixed           $email     Email object.
     * @return string
     */
    public function dedupe_woocommerce_stripe_renewal_failed_order_email(
        string $recipient,
        $order,
        $email = null
    ): string {
        if (
            '' === $recipient
            || ! $order instanceof \WC_Order
            || ! $email instanceof \WC_Email
            || 'failed_order' !== (string) $email->id
            || ! $email->object instanceof \WC_Order
            || $email->object->get_id() !== $order->get_id()
            || 'yes' !== (string) $order->get_meta('_is_renewal_order', true)
            || ! StripeDelegate::ownsGatewayId((string) $order->get_payment_method())
        ) {
            return $recipient;
        }

        $subscription_id = absint($order->get_meta('_subscription_id', true));
        if ($subscription_id <= 0) {
            return $recipient;
        }

        try {
            $provider_attempt = PaymentLoggingService::resolveLegacyStripeFailureAttempt(
                'stripe',
                $subscription_id,
                $order->get_id()
            );
        } catch (\Throwable $throwable) {
            // A generic WooCommerce email is preferable to silently losing a
            // failure notification when exact legacy scope cannot be proven.
            return $recipient;
        }

        if ('' === $provider_attempt) {
            return $recipient;
        }

        $effect_key = PaymentLoggingService::paymentFailureEffectKey(
            'woocommerce_admin_email',
            'stripe',
            $subscription_id,
            $order->get_id(),
            $provider_attempt
        );
        if ('' === $effect_key) {
            return $recipient;
        }

        $request_claim = $this->woocommerce_failure_email_request_claims[$effect_key] ?? null;
        if (
            is_array($request_claim)
            && spl_object_id($email) === (int) ($request_claim['email_object_id'] ?? 0)
            && $order->get_id() === (int) ($request_claim['order_id'] ?? 0)
            && (int) ($request_claim['expires_at'] ?? 0) > time()
        ) {
            return $recipient;
        }
        if (is_array($request_claim)) {
            unset($this->woocommerce_failure_email_request_claims[$effect_key]);
        }

        try {
            $claim = $this->claim_payment_failure_email_effect(
                $subscription_id,
                $effect_key,
                [
                    'effect'           => 'woocommerce_admin_email',
                    'gateway'          => 'stripe',
                    'order_id'         => $order->get_id(),
                    'provider_attempt' => $provider_attempt,
                ]
            );
        } catch (\Throwable $throwable) {
            $this->log_payment_failure_email_exception(
                'stripe',
                'claim WooCommerce admin email',
                $subscription_id,
                $throwable
            );

            return $recipient;
        }

        if (is_wp_error($claim)) {
            $this->log_payment_failure_email_ledger_error(
                'stripe',
                'claim WooCommerce admin email',
                $subscription_id,
                $claim
            );

            return $recipient;
        }

        if (empty($claim['claimed'])) {
            return '';
        }

        $this->woocommerce_failure_email_request_claims[$effect_key] = [
            'subscription_id' => $subscription_id,
            'order_id'        => $order->get_id(),
            'email_object_id' => spl_object_id($email),
            'token'           => (string) $claim['token'],
            'expires_at'      => (int) $claim['expires_at'],
        ];

        return $recipient;
    }

    /**
     * Finalize or release a WooCommerce failed-order email delivery claim.
     *
     * @param mixed  $sent     Whether WooCommerce's mail callback succeeded.
     * @param string $email_id WooCommerce email ID.
     * @param mixed  $email    WooCommerce email object.
     * @return void
     */
    public function on_woocommerce_failure_email_sent($sent, $email_id, $email): void
    {
        if ('failed_order' !== (string) $email_id) {
            return;
        }

        $this->settle_woocommerce_failure_email_claims($email, (bool) $sent);
    }

    /**
     * Release a claim when WooCommerce disables the email before delivery.
     *
     * @param string $email_id WooCommerce email ID.
     * @param mixed  $email    WooCommerce email object.
     * @return void
     */
    public function on_woocommerce_failure_email_disabled($email_id, $email): void
    {
        if ('failed_order' !== (string) $email_id) {
            return;
        }

        $this->settle_woocommerce_failure_email_claims($email, false);
    }

    /**
     * Release a claim when WooCommerce skips an email without a recipient.
     *
     * @param string $reason   Skip reason.
     * @param string $email_id WooCommerce email ID.
     * @param mixed  $email    WooCommerce email object.
     * @return void
     */
    public function on_woocommerce_failure_email_skipped($reason, $email_id, $email): void
    {
        if ('failed_order' !== (string) $email_id) {
            return;
        }

        $this->settle_woocommerce_failure_email_claims($email, false);
    }

    /**
     * Settle the request-local claim matching one WooCommerce delivery.
     *
     * @param mixed $email WooCommerce email object.
     * @param bool  $sent  Whether the mail callback succeeded.
     * @return void
     */
    private function settle_woocommerce_failure_email_claims($email, bool $sent): void
    {
        if (! $email instanceof \WC_Email) {
            return;
        }

        $email_object_id = spl_object_id($email);
        $email_order     = $email->object instanceof \WC_Order ? $email->object : null;

        foreach ($this->woocommerce_failure_email_request_claims as $effect_key => $claim) {
            if ($email_object_id !== (int) ($claim['email_object_id'] ?? 0)) {
                continue;
            }

            // WC_Email objects are singletons. A nested or later send can use
            // the same object for another order; its callback owns neither
            // this token nor its request-local bypass. Leave this claim alone
            // for the exact order's callback (or lease recovery).
            if (
                ! $email_order instanceof \WC_Order
                || $email_order->get_id() !== (int) ($claim['order_id'] ?? 0)
            ) {
                continue;
            }

            try {
                $result = $this->settle_payment_failure_email_effect(
                    (int) $claim['subscription_id'],
                    (string) $effect_key,
                    (string) $claim['token'],
                    $sent
                );

                if (is_wp_error($result)) {
                    $this->log_payment_failure_email_ledger_error(
                        'stripe',
                        $sent ? 'finalize WooCommerce admin email' : 'release WooCommerce admin email',
                        (int) $claim['subscription_id'],
                        $result
                    );
                }
            } catch (\Throwable $throwable) {
                $this->log_payment_failure_email_exception(
                    'stripe',
                    $sent ? 'finalize WooCommerce admin email' : 'release WooCommerce admin email',
                    (int) $claim['subscription_id'],
                    $throwable
                );
            } finally {
                // The callback is the end of this delivery. A subsequent
                // trigger in this PHP request must consult durable state.
                unset($this->woocommerce_failure_email_request_claims[$effect_key]);
            }
        }
    }

    /**
     * Suppress WooCommerce email recipient for a credit-only settlement.
     *
     * @param string          $recipient Email recipient.
     * @param \WC_Order|mixed $order     Order object.
     * @param mixed           $email     Email object.
     * @return string Recipient or empty string.
     */
    public function suppress_woocommerce_credit_only_order_email(
        string $recipient,
        $order,
        $email = null
    ): string {
        if (
            $order instanceof \WC_Order
            && PlanManager::isProrationOrderCreditOnlySettlement($order, true)
        ) {
            return '';
        }

        return $recipient;
    }

    /**
     * Enqueue placeholder helper script on WooCommerce email settings page
     *
     * @param string $hook Current admin page hook
     */
    public function enqueue_placeholder_helper(string $hook): void
    {
        // Only load on WooCommerce settings page
        if ($hook !== 'woocommerce_page_wc-settings') {
            return;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Reading tab parameter only
        $tab = isset($_GET['tab']) ? sanitize_text_field(wp_unslash($_GET['tab'])) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Reading section parameter only
        $section = isset($_GET['section']) ? sanitize_text_field(wp_unslash($_GET['section'])) : '';

        // Only load on email tab with arraysubs email sections
        if ($tab !== 'email' || strpos($section, 'arraysubs_') !== 0) {
            return;
        }

        $asset_file = Config::get('plugin.public_path') . 'build/admin/email-placeholders.asset.php';
        $asset = file_exists($asset_file)
            ? require $asset_file
            : ['dependencies' => [], 'version' => ARRAYSUBS_VERSION];

        wp_enqueue_script(
            'arraysubs-email-placeholders',
            Config::get('plugin.public_url') . 'build/admin/email-placeholders.js',
            $asset['dependencies'],
            $asset['version'],
            true
        );
    }

    /**
     * Handle subscription status change
     *
     * @param int    $subscription_id Subscription ID
     * @param string $new_status      New status
     * @param string $old_status      Old status
     */
    public function on_status_change(int $subscription_id, string $new_status, string $old_status): void
    {
        $suppress_lifecycle_email = class_exists(AutoDowngradeHandler::class)
            && (
                AutoDowngradeHandler::shouldSuppressLifecycleEmail($subscription_id, $new_status, $old_status)
                || AutoDowngradeHandler::isProcessing()
            );
        $status_context = (string) get_post_meta($subscription_id, '_arraysubs_status_change_context', true);

        switch ($new_status) {
            case 'arraysubs-active':
                if (get_post_meta($subscription_id, '_arraysubs_renewal_activation_in_progress', true)) {
                    break;
                }

                if ('initial_payment' === $status_context && !$suppress_lifecycle_email) {
                    $this->trigger('new_subscription', $subscription_id);
                    $this->send_admin_new_subscription_once($subscription_id);
                    $this->schedule_renewal_reminder($subscription_id);
                    break;
                }

                // New subscription activated (from pending/trial). A trial
                // already told the admin about this subscription when it began.
                if (in_array($old_status, ['arraysubs-pending', 'arraysubs-trial', 'auto-draft'], true) && !$suppress_lifecycle_email) {
                    $this->trigger('new_subscription', $subscription_id);
                    $this->send_admin_new_subscription_once($subscription_id);

                    // Schedule renewal reminder
                    $this->schedule_renewal_reminder($subscription_id);
                }
                // Reactivated from on-hold or cancelled
                if (in_array($old_status, ['arraysubs-on-hold', 'arraysubs-cancelled'], true) && !$suppress_lifecycle_email) {
                    // arraysubs_data_reactivated handles the email and reminder after
                    // reactivation-specific billing checks finish.
                }
                break;

            case 'arraysubs-trial':
                // Trial started.
                //
                // A payment-driven transition into trial is announced by
                // OrderIntegration::processInitialPayment() through the
                // arraysubs_trial_started action (see on_trial_started below),
                // which also writes the trial note and drives integrations.
                // Bail here so that path does not email twice. Manual/admin
                // transitions carry no context and still email as before.
                if ('initial_payment' === $status_context) {
                    break;
                }

                if ($old_status === 'arraysubs-pending' || $old_status === 'auto-draft') {
                    $this->announce_trial_start($subscription_id);
                }
                break;

            case 'arraysubs-on-hold':
                $this->trigger('subscription_on_hold', $subscription_id);
                break;

            case 'arraysubs-cancelled':
                if ($suppress_lifecycle_email) {
                    break;
                }

                $this->trigger('subscription_cancelled', $subscription_id);
                $this->trigger('admin_subscription_cancelled', $subscription_id);
                break;

            case 'arraysubs-expired':
                if ($suppress_lifecycle_email) {
                    break;
                }

                $this->trigger('subscription_expired', $subscription_id);
                break;
        }
    }

    /**
     * Handle scheduled (end-of-period) cancellation.
     *
     * Hook signature: arraysubs_data_waiting_cancellation ($subscription_id, $reason)
     *
     * Sends both the customer-facing pending-cancellation notice and an
     * admin notification, guarded by a per-scheduled-date sentinel so a
     * second fire (e.g. the scheduler retrying or an integration replaying
     * the action) does not produce duplicate emails. The sentinel is
     * cleared by on_cancellation_undone so that re-scheduling after an
     * undo will email again. Track each recipient independently until both
     * deliver, so retrying one failure does not resend its successful sibling.
     *
     * @param int   $subscription_id Subscription ID.
     * @param mixed $reason          Cancellation reason key or post object (legacy callers).
     * @return void
     */
    public function on_waiting_cancellation(int $subscription_id, $reason = ''): void
    {
        // Suppress lifecycle emails during auto-downgrade churn.
        if (
            class_exists(AutoDowngradeHandler::class)
            && (
                AutoDowngradeHandler::shouldSuppressLifecycleEmail($subscription_id, '', '')
                || AutoDowngradeHandler::isProcessing()
            )
        ) {
            return;
        }

        $scheduled_date = (string) get_post_meta($subscription_id, '_cancellation_scheduled_date', true);
        $sent_for       = (string) get_post_meta($subscription_id, '_arraysubs_pending_cancel_email_sent_for', true);

        // Idempotency: only skip when we have a definitive scheduled date
        // and we've already sent for that exact date. Empty scheduled_date
        // falls through so degraded data still produces a notice.
        if ('' !== $scheduled_date && $sent_for === $scheduled_date) {
            return;
        }

        $deliveries = get_post_meta($subscription_id, self::PENDING_CANCELLATION_DELIVERIES_META, true);
        $deliveries = is_array($deliveries) ? $deliveries : [];
        $all_delivered = true;

        foreach (['subscription_pending_cancellation', 'admin_subscription_pending_cancellation'] as $email_id) {
            if ('' !== $scheduled_date && ($deliveries[$email_id] ?? '') === $scheduled_date) {
                continue;
            }

            if (!$this->trigger($email_id, $subscription_id)) {
                $all_delivered = false;
                continue;
            }

            if ('' !== $scheduled_date) {
                $deliveries[$email_id] = $scheduled_date;
                update_post_meta($subscription_id, self::PENDING_CANCELLATION_DELIVERIES_META, $deliveries);
            }
        }

        if ('' !== $scheduled_date && $all_delivered) {
            update_post_meta(
                $subscription_id,
                '_arraysubs_pending_cancel_email_sent_for',
                $scheduled_date
            );
        }
    }

    /**
     * Reset the pending-cancellation email-sent guard when a scheduled
     * cancellation is undone. Without this, re-scheduling for the same
     * date after an undo would silently skip the notification.
     *
     * Scheduling the cancellation removed every renewal leg, the reminder
     * included (RenewalScheduler::unschedule()). RecurringBilling queues the
     * invoice and charge legs again; the reminder is queued here, the same
     * way activation and reactivation queue it.
     *
     * Hook: arraysubs_data_cancellation_undone (subscription_id)
     *
     * @param int $subscription_id Subscription ID.
     * @return void
     */
    public function on_cancellation_undone(int $subscription_id): void
    {
        delete_post_meta($subscription_id, '_arraysubs_pending_cancel_email_sent_for');
        delete_post_meta($subscription_id, self::PENDING_CANCELLATION_DELIVERIES_META);

        $this->schedule_renewal_reminder($subscription_id);
    }

    /**
     * Handle new subscription created
     *
     * Fired once by Subscriptions\Services\Hooks via wp_after_insert_post.
     *
     * @param int   $subscription_id Subscription ID
     * @param mixed $data            Post object expected; mixed kept for backwards compatibility
     */
    public function on_subscription_created(int $subscription_id, $data): void
    {
        // Get WP_Post object - handle both WP_Post and array (backwards compat)
        if ($data instanceof \WP_Post) {
            $subscription = $data;
        } else {
            // Fallback: fetch the post if array was passed (legacy support)
            $subscription = arraysubs_get_subscription($subscription_id);
            if (!$subscription) {
                return;
            }
        }

        // Schedule renewal reminder if subscription is active
        if ($subscription->post_status === 'arraysubs-active') {
            $this->schedule_renewal_reminder($subscription_id);
        }
    }

    /**
     * Handle renewal invoice created (main flow)
     * This is fired when a renewal invoice is generated X hours before due date
     *
     * Hook: arraysubs_renewal_invoice_created (subscription_id, order_id)
     *
     * @param int $subscription_id Subscription ID
     * @param int $order_id        Order ID
     */
    public function on_renewal_invoice_created(int $subscription_id, int $order_id): void
    {
        // Automatic-payment subscriptions (e.g. Stripe with a saved payment
        // method) are charged off-session moments after the invoice order is
        // created, so a "please pay" renewal invoice email would be wrong and
        // confusing. Those customers only get the payment-success email (or a
        // payment-failed email if the auto-charge fails). Subscriptions where
        // the customer disabled auto-renew fall back to manual invoices and
        // must still receive the invoice email.
        if (
            function_exists('arraysubs_is_automatic_payment_subscription')
            && arraysubs_is_automatic_payment_subscription($subscription_id)
            && (!function_exists('arraysubs_is_auto_renew_enabled') || arraysubs_is_auto_renew_enabled($subscription_id))
        ) {
            return;
        }

        $this->trigger_renewal_invoice_once($subscription_id, $order_id);
    }

    /**
     * Handle renewal payment complete
     * This is fired when a renewal order is paid
     *
     * Hook: arraysubs_renewal_payment_complete (subscription_id, order_id)
     *
     * @param int $subscription_id Subscription ID
     * @param int $order_id        Order ID
     */
    public function on_renewal_payment_complete(int $subscription_id, int $order_id): void
    {
        $order = wc_get_order($order_id);

        if ($order instanceof \WC_Order) {
            // Read-then-write, but single-writer in practice: this hook only
            // fires from OrderIntegration::processRenewalPayment, which runs
            // under the per-order HOOK_ORDER_PAID_PROCESSING lock.
            if ('yes' === $order->get_meta('_arraysubs_renewal_payment_success_email_sent', true)) {
                return;
            }

            if ($this->trigger('payment_successful', $subscription_id, ['order_id' => $order_id])) {
                $order->update_meta_data('_arraysubs_renewal_payment_success_email_sent', 'yes');
                $order->save();
            }
        } else {
            $this->trigger('payment_successful', $subscription_id, ['order_id' => $order_id]);
        }

        // Reschedule renewal reminder for next payment
        $this->schedule_renewal_reminder($subscription_id);
    }

    /**
     * Trigger the renewal invoice email once per renewal order.
     *
     * @param int $subscription_id Subscription ID.
     * @param int $order_id        Renewal order ID.
     * @return void
     */
    private function trigger_renewal_invoice_once(int $subscription_id, int $order_id): void
    {
        $order = wc_get_order($order_id);

        // Extensions may settle an invoice or cover its entire balance before
        // this listener runs. Only a durable, related order still due payment
        // may ask the customer to pay or generate its invoice PDF attachment.
        if (!$order instanceof \WC_Order
            || !arraysubs_order_belongs_to_subscription($order, $subscription_id)
            || $order->is_paid()
            || !$order->needs_payment()) {
            return;
        }

        if ('yes' === $order->get_meta('_arraysubs_renewal_invoice_email_sent', true)) {
            return;
        }

        if ($this->trigger('renewal_invoice', $subscription_id, ['order_id' => $order_id])) {
            $order->update_meta_data('_arraysubs_renewal_invoice_email_sent', 'yes');
            $order->save();
        }
    }

    /**
     * Handle payment complete
     *
     * Note: This hook fires for ALL paid orders (initial and renewal).
     * For RENEWAL orders, emails are handled by on_renewal_payment_complete()
     * which listens to the more specific arraysubs_renewal_payment_complete hook.
     *
     * This method is kept for potential future use (e.g., initial order payment emails)
     * but currently does nothing to avoid duplicate emails.
     *
     * @param int       $order_id Order ID
     * @param \WC_Order $order    Order object
     */
    public function on_payment_complete(int $order_id, \WC_Order $order): void
    {
        // IMPORTANT: Do NOT send payment_successful email here for renewals.
        // Renewal payment emails are handled by on_renewal_payment_complete()
        // which listens to arraysubs_renewal_payment_complete hook.
        // Sending here would cause duplicate emails.

        // For renewal orders, just return - handled by on_renewal_payment_complete
        if ($order->get_meta('_is_renewal_order') === 'yes') {
            return;
        }

        // For initial orders, we don't currently send a payment successful email
        // because new subscription emails are triggered by status change.
        // This method is reserved for future use if we want separate payment emails.
    }

    /**
     * Handle payment failed
     *
     * Hook signature: arraysubs_payment_failed ($subscription_id, $order_id, $error_data)
     *
     * @param int   $subscription_id Subscription ID
     * @param int   $order_id        Order ID
     * @param array $error_data      Error details (optional)
     */
    public function on_payment_failed(int $subscription_id, int $order_id, array $error_data = []): void
    {
        $gateway_slug = sanitize_key((string) ($error_data['gateway'] ?? ''));

        foreach (
            [
                'payment_failed'       => 'customer_email',
                'admin_payment_failed' => 'admin_email',
            ] as $email_id => $effect
        ) {
            try {
                $this->trigger(
                    $email_id,
                    $subscription_id,
                    [
                        'order_id'   => $order_id,
                        'error_data' => $error_data,
                    ]
                );
            } catch (\Throwable $throwable) {
                // Historical/unscoped failures cannot use the exact-attempt
                // ledger, but one broken recipient must not hide its sibling
                // notification or abort payment/webhook processing.
                $this->log_payment_failure_email_exception(
                    $gateway_slug,
                    'deliver untracked ' . $effect,
                    $subscription_id,
                    $throwable
                );
            }
        }
    }

    /**
     * Handle renewal payment failed.
     *
     * Hook signature: arraysubs_renewal_payment_failed ($subscription_id, $order_id, $error_message)
     *
     * @param int    $subscription_id Subscription ID.
     * @param int    $order_id        Order ID.
     * @param string $error_message   Error message.
     * @return void
     */
    public function on_renewal_payment_failed(int $subscription_id, int $order_id, string $error_message = ''): void
    {
        $gateway_slug = (string) \get_post_meta($subscription_id, '_payment_gateway', true);

        // Gateway-backed renewal failures also emit arraysubs_gateway_payment_failed.
        // Defer to that hook so shared email handling runs once with gateway context.
        if (! empty($gateway_slug)) {
            return;
        }

        $this->on_payment_failed(
            $subscription_id,
            $order_id,
            [
                'message' => $error_message,
                'source' => 'renewal_processor',
            ]
        );
    }

    /**
     * Handle gateway payment failed.
     *
     * Hook signature: arraysubs_gateway_payment_failed ($subscription_id, $order_id, $error_message, $gateway_slug, $provider_attempt)
     *
     * @param int    $subscription_id Subscription ID.
     * @param int    $order_id        Order ID.
     * @param string $error_message   Error message.
     * @param string $gateway_slug    Gateway slug.
     * @param string $provider_attempt Exact provider payment/attempt ID.
     * @return void
     */
    public function on_gateway_payment_failed(
        int $subscription_id,
        int $order_id,
        string $error_message = '',
        string $gateway_slug = '',
        string $provider_attempt = ''
    ): void {
        $error_data = [
            'message' => $error_message,
            'gateway' => $gateway_slug,
            'source'  => 'gateway_webhook',
        ];

        // Recover old Stripe emitters only when the renewal order itself proves
        // one exact PaymentIntent attempt. Every ambiguous legacy event keeps
        // the historical append behavior.
        if ('' === $provider_attempt) {
            try {
                $provider_attempt = PaymentLoggingService::resolveLegacyStripeFailureAttempt(
                    $gateway_slug,
                    $subscription_id,
                    $order_id
                );
            } catch (\Throwable $throwable) {
                $this->log_payment_failure_email_exception(
                    $gateway_slug,
                    'resolve legacy failure attempt',
                    $subscription_id,
                    $throwable
                );
                $this->on_payment_failed($subscription_id, $order_id, $error_data);
                return;
            }
        }

        if ('' === $provider_attempt) {
            $this->on_payment_failed($subscription_id, $order_id, $error_data);
            return;
        }

        $this->trigger_gateway_payment_failed_email_once(
            'payment_failed',
            'customer_email',
            $subscription_id,
            $order_id,
            $gateway_slug,
            $provider_attempt,
            $error_data
        );
        $this->trigger_gateway_payment_failed_email_once(
            'admin_payment_failed',
            'admin_email',
            $subscription_id,
            $order_id,
            $gateway_slug,
            $provider_attempt,
            $error_data
        );
    }

    /**
     * Deliver one email effect for an exact provider failure attempt.
     *
     * Customer and admin delivery use different semantic keys. A successful
     * customer send therefore cannot hide a failed admin send, and a new
     * provider attempt on the same renewal order always receives fresh keys.
     *
     * @param string $email_id          Registered ArraySubs email ID.
     * @param string $effect            Consumer-specific effect name.
     * @param int    $subscription_id   Subscription post ID.
     * @param int    $order_id          Renewal order ID.
     * @param string $gateway_slug      Gateway slug.
     * @param string $provider_attempt  Exact provider payment/attempt ID.
     * @param array  $error_data        Failure context for the email.
     * @return void
     */
    private function trigger_gateway_payment_failed_email_once(
        string $email_id,
        string $effect,
        int $subscription_id,
        int $order_id,
        string $gateway_slug,
        string $provider_attempt,
        array $error_data
    ): void {
        $effect_key = PaymentLoggingService::paymentFailureEffectKey(
            $effect,
            $gateway_slug,
            $subscription_id,
            $order_id,
            $provider_attempt
        );

        if ('' === $effect_key) {
            $this->trigger($email_id, $subscription_id, [
                'order_id'   => $order_id,
                'error_data' => $error_data,
            ]);
            return;
        }

        try {
            $claim = $this->claim_payment_failure_email_effect(
                $subscription_id,
                $effect_key,
                [
                    'effect'           => $effect,
                    'gateway'          => $gateway_slug,
                    'order_id'         => $order_id,
                    'provider_attempt' => $provider_attempt,
                ]
            );
        } catch (\Throwable $throwable) {
            $this->log_payment_failure_email_exception(
                $gateway_slug,
                'claim ' . sanitize_key($effect),
                $subscription_id,
                $throwable
            );
            $this->trigger_untracked_gateway_failure_email(
                $email_id,
                $effect,
                $subscription_id,
                $order_id,
                $gateway_slug,
                $error_data
            );
            return;
        }

        if (is_wp_error($claim)) {
            $this->log_payment_failure_email_ledger_error(
                $gateway_slug,
                'claim ' . sanitize_key($effect),
                $subscription_id,
                $claim
            );
            $this->trigger_untracked_gateway_failure_email(
                $email_id,
                $effect,
                $subscription_id,
                $order_id,
                $gateway_slug,
                $error_data
            );
            return;
        }

        if (empty($claim['claimed'])) {
            return;
        }

        $token          = (string) $claim['token'];
        $delivery_error = null;

        // Never hold the gateway metadata lock across template rendering,
        // SMTP, or third-party mail callbacks.
        $sent = $this->trigger_email_and_observe_delivery(
            $email_id,
            $subscription_id,
            [
                'order_id'   => $order_id,
                'error_data' => $error_data,
            ],
            $delivery_error
        );

        try {
            $result = $this->settle_payment_failure_email_effect(
                $subscription_id,
                $effect_key,
                $token,
                $sent
            );
            if (is_wp_error($result)) {
                $this->log_payment_failure_email_ledger_error(
                    $gateway_slug,
                    $sent ? 'finalize ' . sanitize_key($effect) : 'release ' . sanitize_key($effect),
                    $subscription_id,
                    $result
                );
            }
        } catch (\Throwable $throwable) {
            $this->log_payment_failure_email_exception(
                $gateway_slug,
                $sent ? 'finalize ' . sanitize_key($effect) : 'release ' . sanitize_key($effect),
                $subscription_id,
                $throwable
            );
        }

        if ($delivery_error instanceof \Throwable) {
            // Email transport/template failures must not prevent the
            // independent admin/customer effect or abort provider processing.
            $this->log_payment_failure_email_exception(
                $gateway_slug,
                'deliver ' . sanitize_key($effect),
                $subscription_id,
                $delivery_error
            );
        }
    }

    /**
     * Fail open when exact-effect storage is unavailable.
     *
     * Losing a one-shot payment-failure notice is worse than the bounded risk
     * of a duplicate while the ledger/lock is unavailable. Delivery remains
     * outside the failed lock, and any transport exception is logged without
     * aborting the sibling customer/admin effect or provider lifecycle.
     *
     * @param string $email_id        Registered ArraySubs email ID.
     * @param string $effect          Consumer-specific effect name.
     * @param int    $subscription_id Subscription post ID.
     * @param int    $order_id        Renewal order ID.
     * @param string $gateway_slug    Gateway slug.
     * @param array  $error_data      Failure context for the email.
     * @return void
     */
    private function trigger_untracked_gateway_failure_email(
        string $email_id,
        string $effect,
        int $subscription_id,
        int $order_id,
        string $gateway_slug,
        array $error_data
    ): void {
        $delivery_error = null;

        $this->trigger_email_and_observe_delivery(
            $email_id,
            $subscription_id,
            [
                'order_id'   => $order_id,
                'error_data' => $error_data,
            ],
            $delivery_error
        );

        if ($delivery_error instanceof \Throwable) {
            $this->log_payment_failure_email_exception(
                $gateway_slug,
                'deliver untracked ' . sanitize_key($effect),
                $subscription_id,
                $delivery_error
            );
        }
    }

    /**
     * Trigger one registered email and observe its actual WooCommerce result.
     *
     * Email trigger methods return void, so invoking one is not evidence that
     * an enabled email with a recipient reached the mail transport. WC_Email
     * emits woocommerce_email_sent after its callback and includes both the
     * boolean result and exact email object; use that as the delivery boundary.
     *
     * @param string $email_id        Registered ArraySubs email ID.
     * @param int    $subscription_id Subscription post ID.
     * @param array  $args            Email trigger arguments.
     * @param mixed  $delivery_error  Captures an exception thrown by the trigger.
     * @return bool True only when the exact email object's mail callback succeeded.
     */
    private function trigger_email_and_observe_delivery(
        string $email_id,
        int $subscription_id,
        array $args,
        &$delivery_error = null
    ): bool {
        $delivery_error = null;
        $observed       = false;
        $successful = false;

        try {
            if (! $this->is_email_enabled($email_id) || ! function_exists('WC')) {
                return false;
            }

            $woocommerce = WC();
            if (! $woocommerce) {
                return false;
            }

            $mailer = $woocommerce->mailer();
            if (! is_object($mailer) || ! isset($mailer->emails) || ! is_array($mailer->emails)) {
                return false;
            }

            $email_key = 'arraysubs_' . $email_id;
            $email     = $mailer->emails[$email_key] ?? null;
            if (! $email instanceof BaseSubscriptionEmail) {
                return false;
            }

            $email_state = $this->snapshot_payment_failure_email_state($email);
            $frame = [
                'token'           => wp_generate_uuid4(),
                'email_object_id' => spl_object_id($email),
                'email_id'        => (string) $email->id,
                'subscription_id' => $subscription_id,
                'order_id'        => absint($args['order_id'] ?? 0),
            ];
            $this->push_payment_failure_email_delivery_frame($frame);

            $observer = function ($sent, $sent_email_id, $sent_email) use (
                $email,
                $frame,
                &$observed,
                &$successful
            ): void {
                if (
                    $sent_email !== $email
                    || (string) $sent_email_id !== (string) $frame['email_id']
                    || ! $this->is_current_payment_failure_email_delivery_frame($frame)
                    || ! $this->payment_failure_email_context_matches($email, $frame)
                ) {
                    return;
                }

                $observed   = true;
                $successful = $successful || (bool) $sent;
            };

            $observer_added = false;
            try {
                try {
                    add_action('woocommerce_email_sent', $observer, 1, 3);
                    $observer_added = true;
                    $email->trigger($subscription_id, $args);
                } finally {
                    if ($observer_added) {
                        remove_action('woocommerce_email_sent', $observer, 1);
                    }
                }
            } finally {
                try {
                    // A nested trigger mutates Woo's singleton email object.
                    // Restore the state that belonged to its caller before
                    // returning into an outer wp_mail()/WC_Email::send frame.
                    $this->restore_payment_failure_email_state($email, $email_state);
                } finally {
                    $this->pop_payment_failure_email_delivery_frame($frame);
                }
            }
        } catch (\Throwable $throwable) {
            $delivery_error = $throwable;
        }

        return $observed && $successful;
    }

    /**
     * Snapshot mutable singleton state before one managed email trigger.
     *
     * @param BaseSubscriptionEmail $email ArraySubs email singleton.
     * @return array<string, mixed>
     */
    private function snapshot_payment_failure_email_state(BaseSubscriptionEmail $email): array
    {
        $reader = \Closure::bind(
            static function (BaseSubscriptionEmail $target): array {
                return [
                    'subscription_id' => $target->subscription_id,
                    'subscription'    => $target->subscription,
                    'order'           => $target->order,
                    'recipient'       => $target->recipient,
                    'placeholders'    => $target->placeholders,
                    'object'          => $target->object,
                    'sending'         => $target->sending,
                    'delivery_context' => $target->arraysubs_delivery_context,
                ];
            },
            null,
            BaseSubscriptionEmail::class
        );

        if (! $reader instanceof \Closure) {
            throw new \RuntimeException('Could not read the ArraySubs email delivery state.');
        }

        return $reader($email);
    }

    /**
     * Restore the caller's singleton state after a managed nested trigger.
     *
     * @param BaseSubscriptionEmail $email ArraySubs email singleton.
     * @param array                 $state Previously captured mutable state.
     * @return void
     */
    private function restore_payment_failure_email_state(
        BaseSubscriptionEmail $email,
        array $state
    ): void {
        $writer = \Closure::bind(
            static function (BaseSubscriptionEmail $target, array $snapshot): void {
                $target->subscription_id = $snapshot['subscription_id'];
                $target->subscription    = $snapshot['subscription'];
                $target->order           = $snapshot['order'];
                $target->recipient       = $snapshot['recipient'];
                $target->placeholders    = $snapshot['placeholders'];
                $target->object          = $snapshot['object'];
                $target->sending         = $snapshot['sending'];
                $target->arraysubs_delivery_context = $snapshot['delivery_context'];
            },
            null,
            BaseSubscriptionEmail::class
        );

        if (! $writer instanceof \Closure) {
            throw new \RuntimeException('Could not restore the ArraySubs email delivery state.');
        }

        $writer($email, $state);
    }

    /**
     * Push one exact nested delivery frame for a singleton email object.
     *
     * @param array $frame Exact email/subscription/order frame.
     * @return void
     */
    private function push_payment_failure_email_delivery_frame(array $frame): void
    {
        $object_id = (int) $frame['email_object_id'];
        if (! isset($this->payment_failure_email_delivery_frames[$object_id])) {
            $this->payment_failure_email_delivery_frames[$object_id] = [];
        }

        $this->payment_failure_email_delivery_frames[$object_id][] = $frame;
    }

    /**
     * Remove only the frame owned by the completed trigger invocation.
     *
     * @param array $frame Exact email/subscription/order frame.
     * @return void
     */
    private function pop_payment_failure_email_delivery_frame(array $frame): void
    {
        $object_id = (int) $frame['email_object_id'];
        $frames    = $this->payment_failure_email_delivery_frames[$object_id] ?? [];

        for ($index = count($frames) - 1; $index >= 0; --$index) {
            if (hash_equals((string) $frame['token'], (string) ($frames[$index]['token'] ?? ''))) {
                array_splice($frames, $index, 1);
                break;
            }
        }

        if (empty($frames)) {
            unset($this->payment_failure_email_delivery_frames[$object_id]);
            return;
        }

        $this->payment_failure_email_delivery_frames[$object_id] = $frames;
    }

    /**
     * Whether this is the innermost active frame for the singleton email.
     *
     * @param array $frame Exact email/subscription/order frame.
     * @return bool
     */
    private function is_current_payment_failure_email_delivery_frame(array $frame): bool
    {
        $frames  = $this->payment_failure_email_delivery_frames[(int) $frame['email_object_id']] ?? [];
        $current = end($frames);

        return is_array($current)
            && hash_equals((string) $frame['token'], (string) ($current['token'] ?? ''))
            && (int) $frame['subscription_id'] === (int) ($current['subscription_id'] ?? 0)
            && (int) $frame['order_id'] === (int) ($current['order_id'] ?? 0);
    }

    /**
     * Verify the hook's mutable singleton still represents the exact frame.
     *
     * BaseSubscriptionEmail keeps its subscription/order context protected.
     * Read those inherited properties in the declaring-class scope so a direct
     * nested trigger that bypasses this manager cannot masquerade as the outer
     * delivery merely because WooCommerce reports the same object and ID.
     *
     * @param BaseSubscriptionEmail $email Exact ArraySubs email object.
     * @param array                 $frame Expected delivery frame.
     * @return bool
     */
    private function payment_failure_email_context_matches(
        BaseSubscriptionEmail $email,
        array $frame
    ): bool {
        $reader = \Closure::bind(
            static function (BaseSubscriptionEmail $target): array {
                return [
                    'subscription_id' => (int) $target->subscription_id,
                    'order_id'        => $target->order instanceof \WC_Order
                        ? $target->order->get_id()
                        : 0,
                ];
            },
            null,
            BaseSubscriptionEmail::class
        );

        if (! $reader instanceof \Closure) {
            return false;
        }

        try {
            $context = $reader($email);
        } catch (\Throwable $throwable) {
            return false;
        }

        return (int) $frame['subscription_id'] === (int) ($context['subscription_id'] ?? 0)
            && (int) $frame['order_id'] === (int) ($context['order_id'] ?? 0);
    }

    /**
     * Claim one exact payment-failure email effect for synchronous delivery.
     *
     * @param int    $subscription_id Subscription post ID.
     * @param string $effect_key      Exact provider-attempt effect key.
     * @param array  $details         Sanitized effect context.
     * @return array|\WP_Error Claim result.
     */
    private function claim_payment_failure_email_effect(
        int $subscription_id,
        string $effect_key,
        array $details
    ) {
        $token      = wp_generate_uuid4();
        $claimed_at = time();

        return PaymentLoggingService::withSubscriptionLock(
            $subscription_id,
            function () use ($subscription_id, $effect_key, $details, $token, $claimed_at) {
                $effects = $this->read_payment_failure_email_effects_fresh($subscription_id);
                $current = is_array($effects[$effect_key] ?? null)
                    ? $effects[$effect_key]
                    : [];
                $status  = (string) ($current['status'] ?? '');

                if ('sent' === $status) {
                    return [
                        'claimed' => false,
                        'reason'  => 'sent',
                        'token'   => '',
                    ];
                }

                if (
                    'pending' === $status
                    && '' !== (string) ($current['token'] ?? '')
                    && (int) ($current['expires_at'] ?? 0) > $claimed_at
                ) {
                    return [
                        'claimed' => false,
                        'reason'  => 'pending',
                        'token'   => '',
                    ];
                }

                // Re-append a recovered key so ledger trimming cannot discard
                // the claim currently responsible for a delivery.
                unset($effects[$effect_key]);
                $effects[$effect_key] = [
                    'status'           => 'pending',
                    'token'            => $token,
                    'expires_at'       => $claimed_at + self::PAYMENT_FAILURE_EMAIL_CLAIM_TTL,
                    'claimed_at'       => current_time('mysql', true),
                    'effect'           => sanitize_key((string) ($details['effect'] ?? '')),
                    'gateway'          => sanitize_key((string) ($details['gateway'] ?? '')),
                    'order_id'         => max(0, (int) ($details['order_id'] ?? 0)),
                    'provider_attempt' => sanitize_text_field((string) ($details['provider_attempt'] ?? '')),
                ];
                $effects = $this->trim_payment_failure_email_effects(
                    $effects,
                    $effect_key,
                    $claimed_at
                );

                update_post_meta(
                    $subscription_id,
                    self::PAYMENT_FAILURE_EMAIL_EFFECTS_META,
                    $effects
                );

                $persisted = $this->read_payment_failure_email_effects_fresh($subscription_id);
                if (
                    'pending' !== (string) ($persisted[$effect_key]['status'] ?? '')
                    || ! hash_equals($token, (string) ($persisted[$effect_key]['token'] ?? ''))
                ) {
                    return new \WP_Error(
                        'arraysubs_payment_failure_email_claim_not_saved',
                        __('The payment failure email claim could not be recorded safely.', 'arraysubs')
                    );
                }

                return [
                    'claimed'    => true,
                    'reason'     => 'claimed',
                    'token'      => $token,
                    'expires_at' => $claimed_at + self::PAYMENT_FAILURE_EMAIL_CLAIM_TTL,
                ];
            }
        );
    }

    /**
     * Finalize a successful exact email effect or release a failed claim.
     *
     * @param int    $subscription_id Subscription post ID.
     * @param string $effect_key      Exact provider-attempt effect key.
     * @param string $token           Unique pending claim token.
     * @param bool   $sent            Whether WooCommerce confirmed success.
     * @return true|\WP_Error
     */
    private function settle_payment_failure_email_effect(
        int $subscription_id,
        string $effect_key,
        string $token,
        bool $sent
    ) {
        return PaymentLoggingService::withSubscriptionLock(
            $subscription_id,
            function () use ($subscription_id, $effect_key, $token, $sent) {
                $effects = $this->read_payment_failure_email_effects_fresh($subscription_id);
                $current = is_array($effects[$effect_key] ?? null)
                    ? $effects[$effect_key]
                    : [];

                // A stale worker must never finalize or release a newer claim.
                if (
                    'pending' !== (string) ($current['status'] ?? '')
                    || '' === $token
                    || ! hash_equals($token, (string) ($current['token'] ?? ''))
                ) {
                    return true;
                }

                if ($sent) {
                    $current['status']  = 'sent';
                    $current['sent_at'] = current_time('mysql', true);
                    unset(
                        $current['token'],
                        $current['expires_at'],
                        $current['claimed_at']
                    );
                    $effects[$effect_key] = $current;
                } else {
                    unset($effects[$effect_key]);
                }

                update_post_meta(
                    $subscription_id,
                    self::PAYMENT_FAILURE_EMAIL_EFFECTS_META,
                    $effects
                );

                $persisted = $this->read_payment_failure_email_effects_fresh($subscription_id);
                if ($sent) {
                    if ('sent' !== (string) ($persisted[$effect_key]['status'] ?? '')) {
                        return new \WP_Error(
                            'arraysubs_payment_failure_email_effect_not_saved',
                            __('The payment failure email state could not be recorded safely.', 'arraysubs')
                        );
                    }
                } elseif (
                    'pending' === (string) ($persisted[$effect_key]['status'] ?? '')
                    && hash_equals($token, (string) ($persisted[$effect_key]['token'] ?? ''))
                ) {
                    return new \WP_Error(
                        'arraysubs_payment_failure_email_claim_not_released',
                        __('The failed payment email claim could not be released safely.', 'arraysubs')
                    );
                }

                return true;
            }
        );
    }

    /**
     * Read the email-effect ledger directly after invalidating WP meta caches.
     *
     * Call only while holding the subscription advisory lock.
     *
     * @param int $subscription_id Subscription post ID.
     * @return array
     */
    private function read_payment_failure_email_effects_fresh(int $subscription_id): array
    {
        clean_post_cache($subscription_id);
        wp_cache_delete($subscription_id, 'post_meta');

        $stored = get_post_meta(
            $subscription_id,
            self::PAYMENT_FAILURE_EMAIL_EFFECTS_META,
            true
        );

        return is_array($stored) ? $stored : [];
    }

    /**
     * Bound old finalized effects without evicting an in-flight delivery.
     *
     * A plain array_slice() can discard another worker's live pending token,
     * which would allow a duplicate send before that worker reports success.
     * Keep every unexpired pending claim and the newly claimed key; trim the
     * oldest finalized or stale entries first. A brief burst can therefore
     * exceed the soft limit, then contract as claims settle.
     *
     * @param array  $effects      Complete effect ledger.
     * @param string $preserve_key Newly claimed effect key.
     * @param int    $now          Current Unix timestamp.
     * @return array
     */
    private function trim_payment_failure_email_effects(
        array $effects,
        string $preserve_key,
        int $now
    ): array {
        if (count($effects) <= self::PAYMENT_FAILURE_EMAIL_EFFECTS_LIMIT) {
            return $effects;
        }

        foreach ($effects as $key => $entry) {
            if (count($effects) <= self::PAYMENT_FAILURE_EMAIL_EFFECTS_LIMIT) {
                break;
            }

            $is_live_pending = is_array($entry)
                && 'pending' === (string) ($entry['status'] ?? '')
                && (int) ($entry['expires_at'] ?? 0) > $now;

            if ((string) $key === $preserve_key || $is_live_pending) {
                continue;
            }

            unset($effects[$key]);
        }

        return $effects;
    }

    /**
     * Log a ledger error without masking the provider lifecycle event.
     *
     * @param string    $gateway_slug   Gateway slug.
     * @param string    $operation      Failed ledger operation.
     * @param int       $subscription_id Subscription post ID.
     * @param \WP_Error $error          Storage error.
     * @return void
     */
    private function log_payment_failure_email_ledger_error(
        string $gateway_slug,
        string $operation,
        int $subscription_id,
        \WP_Error $error
    ): void {
        PaymentLoggingService::log(
            $gateway_slug ?: 'unknown',
            'warning',
            sprintf(
                'Could not %1$s for subscription #%2$d: %3$s',
                $operation,
                $subscription_id,
                $error->get_error_message()
            )
        );
    }

    /**
     * Log an unexpected ledger exception without breaking email/lifecycle hooks.
     *
     * @param string     $gateway_slug   Gateway slug.
     * @param string     $operation      Failed ledger operation.
     * @param int        $subscription_id Subscription post ID.
     * @param \Throwable $throwable      Unexpected storage exception.
     * @return void
     */
    private function log_payment_failure_email_exception(
        string $gateway_slug,
        string $operation,
        int $subscription_id,
        \Throwable $throwable
    ): void {
        PaymentLoggingService::log(
            $gateway_slug ?: 'unknown',
            'warning',
            sprintf(
                'Could not %1$s for subscription #%2$d: %3$s',
                $operation,
                $subscription_id,
                $throwable->getMessage()
            )
        );
    }

    /**
     * Shared delivery contract without constructing another hook-registering service.
     */
    public static function sendSubscriptionEmail(string $email_id, int $subscription_id, array $args = []): bool
    {
        return self::$instance?->trigger($email_id, $subscription_id, $args) ?? false;
    }

    /**
     * Trigger an email
     *
     * @param string $email_id        Email identifier
     * @param int    $subscription_id Subscription ID
     * @param array  $args            Additional arguments
     * @return bool True only when the exact email's mail callback succeeds.
     */
    public function trigger(string $email_id, int $subscription_id, array $args = []): bool
    {
        return $this->trigger_email_and_observe_delivery($email_id, $subscription_id, $args);
    }

    /**
     * Check if email is enabled
     *
     * @param string $email_id Email identifier
     * @return bool
     */
    private function is_email_enabled(string $email_id): bool
    {
        return arraysubs_is_email_enabled($email_id);
    }

    /**
     * Schedule renewal reminder email
     *
     * @param int $subscription_id Subscription ID
     */
    public function schedule_renewal_reminder(int $subscription_id): void
    {
        self::scheduleRenewalReminder($subscription_id);
    }

    /**
     * Schedule the renewal reminder email for a subscription (static so the
     * respreader can call it without instantiating EmailManager, whose
     * constructor registers a large hook set).
     *
     * @param int $subscription_id Subscription ID.
     * @return void
     */
    public static function scheduleRenewalReminder(int $subscription_id): void
    {
        $days_before = (int) arraysubs_get_setting('emails.renewal_upcoming.days_before', 3);
        $next_payment = get_post_meta($subscription_id, '_next_payment_date', true);

        if (empty($next_payment) || $days_before <= 0) {
            return;
        }

        // Calculate reminder time
        $reminder_time = strtotime("-{$days_before} days", strtotime($next_payment));

        // Deterministic renewal spread — same per-subscription offset as the
        // charge/invoice legs. Offsets are < 24h so the reminder stays on
        // its intended calendar day; the per-cycle dedupe key below is built
        // from the LOGICAL due date, so spreading can never double-send.
        $reminder_time += arraysubs_get_renewal_spread_offset($subscription_id);

        // Only schedule if reminder time is in the future
        if ($reminder_time > time()) {
            // Unschedule any existing reminder first
            ActionScheduler::unscheduleAll(
                ActionScheduler::HOOK_SEND_RENEWAL_REMINDER,
                [$subscription_id, $days_before],
                ActionScheduler::GROUP_EMAILS
            );

            ActionScheduler::scheduleSingle(
                ActionScheduler::HOOK_SEND_RENEWAL_REMINDER,
                $reminder_time,
                [$subscription_id, $days_before],
                ActionScheduler::GROUP_EMAILS
            );
        }
    }

    /**
     * Send renewal reminder email (called by Action Scheduler)
     *
     * @param int $subscription_id Subscription ID
     * @param int $days_before     Days before renewal
     */
    public function send_renewal_reminder(int $subscription_id, int $days_before): void
    {
        // Only a subscription that will still be charged gets a reminder: an
        // active one renewing, or a trial whose end is charged as its first
        // renewal. The email picks the trial copy for a trial.
        $subscription = arraysubs_get_subscription($subscription_id);
        if (!$subscription || !in_array($subscription->post_status, ['arraysubs-active', 'arraysubs-trial'], true)) {
            return;
        }

        // A subscription set to cancel at the end of its period is not renewed,
        // and a trial that changes to its downgrade plan is not charged. Both
        // are checked when the reminder is due, not when it was queued, so a
        // later settings change still finds the reminder in place.
        if (arraysubs_is_waiting_cancellation($subscription_id)) {
            return;
        }

        if (arraysubs_trial_ends_with_downgrade($subscription_id)) {
            TrialChargeNotice::rememberPromise($subscription_id, 'reminder_suppressed');
            return;
        }

        $next_payment = (string) get_post_meta($subscription_id, '_next_payment_date', true);

        if ($next_payment === '') {
            return;
        }

        $sent_key = sanitize_text_field($next_payment . '|' . $days_before);
        $sent_for = (string) get_post_meta($subscription_id, '_arraysubs_renewal_reminder_sent_for', true);

        // A trial is told about one due date once, whatever lead time a
        // respread or a settings change queued the reminder with.
        if (
            $sent_for === $sent_key
            || ('arraysubs-trial' === $subscription->post_status && 0 === strpos($sent_for, $next_payment . '|'))
        ) {
            return;
        }

        // Per-minute send rate limit. Reminder actions have no gateway
        // round-trip, so a queue runner can rip through hundreds per minute
        // — more than many SMTP relays accept. When the configured budget
        // for this minute is spent, DEFER (reschedule with jitter so the
        // deferred batch does not re-herd), never drop; the sent_key dedupe
        // above keeps every path single-send per cycle.
        if (!$this->reminderSendAllowed()) {
            ActionScheduler::scheduleSingle(
                ActionScheduler::HOOK_SEND_RENEWAL_REMINDER,
                time() + MINUTE_IN_SECONDS + wp_rand(0, 2 * MINUTE_IN_SECONDS),
                [$subscription_id, $days_before],
                ActionScheduler::GROUP_EMAILS
            );
            return;
        }

        if ($this->trigger('renewal_reminder', $subscription_id, ['days_before' => $days_before])) {
            update_post_meta($subscription_id, '_arraysubs_renewal_reminder_sent_for', $sent_key);
            update_post_meta($subscription_id, '_arraysubs_renewal_reminder_sent_at', current_time('mysql', true));

            if ('arraysubs-trial' === $subscription->post_status) {
                TrialChargeNotice::markNoticeGiven($subscription_id, $next_payment);
            }
        }
    }

    /**
     * Check-and-consume one slot of the per-minute reminder send budget.
     *
     * Minute-bucketed transient counter. The read-increment pair is not
     * atomic across concurrent runner lanes, so a couple of extra sends per
     * minute are possible under contention — acceptable for provider rate
     * limiting (the alternative, an options-table row per send, is not
     * worth the write cost).
     *
     * @return bool True when sending is allowed right now.
     */
    private function reminderSendAllowed(): bool
    {
        $limit = (int) arraysubs_get_setting('emails.renewal_reminder_rate_limit', 0);

        if ($limit <= 0) {
            return true;
        }

        $bucket_key = 'arraysubs_reminder_rate_' . (int) floor(time() / MINUTE_IN_SECONDS);
        $count      = (int) get_transient($bucket_key);

        if ($count >= $limit) {
            return false;
        }

        set_transient($bucket_key, $count + 1, 2 * MINUTE_IN_SECONDS);

        return true;
    }

    /**
     * Send payment failed email (called by Action Scheduler)
     *
     * @param int $subscription_id Subscription ID
     * @param int $order_id        Order ID
     */
    public function send_payment_failed_email(int $subscription_id, int $order_id): void
    {
        $this->trigger('payment_failed', $subscription_id, ['order_id' => $order_id]);
        $this->trigger('admin_payment_failed', $subscription_id, ['order_id' => $order_id]);
    }

    /**
     * Send expiring soon email (called by Action Scheduler)
     *
     * @param int $subscription_id Subscription ID
     */
    public function send_expiring_soon_email(int $subscription_id): void
    {
        if (!ActionScheduler::acquireLock(ActionScheduler::HOOK_SEND_EXPIRING_SOON, [$subscription_id])) {
            return;
        }

        $reschedule = false;
        try {
            $days_before = (int) arraysubs_get_setting('emails.expiring_soon.days_before', 7);
            $target_date = ExpiringSoonScheduler::getTargetDate($subscription_id);
            $target_time = '' !== $target_date ? strtotime($target_date . ' UTC') : false;

            if ($days_before <= 0 || false === $target_time || $target_time <= time()) {
                return;
            }

            // An edited date or lead time can make an already-claimed job stale.
            if ($target_time - $days_before * DAY_IN_SECONDS > time()) {
                $reschedule = true;
                return;
            }

            $sent_key = sanitize_text_field($target_date . '|' . $days_before);

            if ((string) get_post_meta($subscription_id, '_arraysubs_expiring_soon_sent_for', true) === $sent_key) {
                return;
            }

            if ($this->trigger_email_and_observe_delivery('expiring_soon', $subscription_id, [
                'days_before' => max(1, (int) ceil(($target_time - time()) / DAY_IN_SECONDS)),
                'expiration_date' => $target_date,
            ])) {
                update_post_meta($subscription_id, '_arraysubs_expiring_soon_sent_for', $sent_key);
                update_post_meta($subscription_id, '_arraysubs_expiring_soon_sent_at', current_time('mysql', true));
            }
        } finally {
            ActionScheduler::releaseLock(ActionScheduler::HOOK_SEND_EXPIRING_SOON, [$subscription_id]);
            if ($reschedule) {
                ExpiringSoonScheduler::reconcile($subscription_id);
            }
        }
    }

    /**
     * Handle trial started
     *
     * Hook: arraysubs_trial_started
     *
     * @param int $subscription_id Subscription ID
     */
    public function on_trial_started(int $subscription_id): void
    {
        $this->announce_trial_start($subscription_id);
    }

    /**
     * Announce a trial that has begun and queue its trial-ending reminder.
     *
     * A trial is how this subscription was signed up for, so the admin hears
     * about it now rather than when the trial ends. The reminder is scheduled
     * against the trial end, which is when the first renewal is charged.
     *
     * @param int $subscription_id Subscription ID
     */
    private function announce_trial_start(int $subscription_id): void
    {
        // Recorded before the Trial Started email names the downgrade plan,
        // so a later change of configuration cannot charge without notice.
        TrialChargeNotice::rememberPromise($subscription_id, 'trial_start');

        $this->send_trial_started_once($subscription_id);
        $this->send_admin_new_subscription_once($subscription_id);
        $this->schedule_renewal_reminder($subscription_id);
    }

    /**
     * Send the admin New Subscription email at most once per subscription
     *
     * A trial signup and that trial's later activation are the same new
     * subscription, so the admin is told once, at whichever comes first. The
     * sentinel is written only after a successful send, so a disabled or
     * failed email does not stop a later activation from notifying the admin.
     *
     * @param int $subscription_id Subscription ID
     */
    private function send_admin_new_subscription_once(int $subscription_id): void
    {
        if ('yes' === get_post_meta($subscription_id, '_arraysubs_admin_new_subscription_email_sent', true)) {
            return;
        }

        if ($this->trigger('admin_new_subscription', $subscription_id)) {
            update_post_meta($subscription_id, '_arraysubs_admin_new_subscription_email_sent', 'yes');
        }
    }

    /**
     * Send the trial started email at most once per trial
     *
     * This email has two entry points: the arraysubs_trial_started action
     * (payment-confirmed trials) and a manual pending -> trial status change
     * that never reaches processInitialPayment(). The sentinel below belongs to
     * the email layer only. It must not be confused with
     * '_arraysubs_trial_started_fired', which gates the action itself and
     * therefore also gates the subscription note and every integration grant —
     * the email layer must never be able to veto those.
     *
     * @param int $subscription_id Subscription ID
     */
    private function send_trial_started_once(int $subscription_id): void
    {
        if ('yes' === get_post_meta($subscription_id, '_arraysubs_trial_started_email_sent', true)) {
            return;
        }

        if ($this->trigger('trial_started', $subscription_id)) {
            update_post_meta($subscription_id, '_arraysubs_trial_started_email_sent', 'yes');
        }
    }

    /**
     * Handle trial converted to paid subscription
     *
     * Hook: arraysubs_trial_converted. It fires once per trial, when the
     * trial-end renewal is paid or an administrator ends the trial, and never
     * for a trial that changes to its auto-downgrade plan instead, so there
     * is nothing left to predict here. The sentinel keeps a repeated call
     * from a third-party emitter to one email.
     *
     * @param int   $subscription_id Subscription ID
     * @param array $context         'source', 'order_id' and 'paid'.
     */
    public function on_trial_converted(int $subscription_id, $context = []): void
    {
        $context = is_array($context) ? $context : [];

        if ('yes' !== get_post_meta($subscription_id, '_arraysubs_trial_converted_email_sent', true)
            && $this->trigger('trial_converted', $subscription_id, [
                'order_id' => absint($context['order_id'] ?? 0),
                'paid'     => !empty($context['paid']),
            ])
        ) {
            update_post_meta($subscription_id, '_arraysubs_trial_converted_email_sent', 'yes');
        }

        $this->schedule_renewal_reminder($subscription_id);
    }

    /**
     * Handle subscription reactivated
     *
     * Hook: arraysubs_data_reactivated
     *
     * @param int            $subscription_id Subscription ID
     * @param \WP_Post|mixed $subscription    Subscription post object
     */
    public function on_subscription_reactivated(int $subscription_id, $subscription): void
    {
        // A trial whose unpaid trial-end renewal put it on hold is converted,
        // not reactivated, when that renewal is paid: Trial converted tells
        // the customer, so Reactivated would be a second email for one event.
        // The paid flip sets the in-progress marker to the paying order.
        $paying_order_id = (int) get_post_meta($subscription_id, '_arraysubs_renewal_activation_in_progress', true);

        if (!TrialConverter::paidRenewalConvertsTrial($subscription_id, $paying_order_id)) {
            $this->trigger('subscription_reactivated', $subscription_id);
        }

        // Also schedule renewal reminder for the reactivated subscription
        $this->schedule_renewal_reminder($subscription_id);
    }

    /**
     * Handle auto-downgrade completed.
     *
     * Hook: arraysubs_auto_downgrade_completed
     *
     * @param int $subscription_id Subscription ID.
     * @param int $old_product_id  Old product ID.
     * @param int $new_product_id  New product ID.
     */
    public function on_auto_downgrade_completed(int $subscription_id, int $old_product_id, int $new_product_id): void
    {
        $this->trigger('auto_downgrade', $subscription_id, [
            'old_product_id' => $old_product_id,
            'new_product_id' => $new_product_id,
        ]);

        // The downgrade rebuilt the renewal legs for the new plan, which
        // removes the reminder; queue it again for the new billing date.
        $this->schedule_renewal_reminder($subscription_id);
    }

    /**
     * Handle retention offer accepted.
     *
     * Hook: arraysubs_retention_offer_accepted
     *
     * @param int    $subscription_id Subscription ID.
     * @param string $offer_type      Accepted offer type.
     * @param array  $offer_data      Offer data payload.
     * @return void
     */
    public function on_retention_offer_accepted(int $subscription_id, string $offer_type, array $offer_data = []): void
    {
        if (!in_array($offer_type, ['discount', 'coupon'], true)) {
            return;
        }

        $this->trigger('retention_discount_accepted', $subscription_id, [
            'offer_type' => $offer_type,
            'offer_data' => $offer_data,
        ]);
    }
}
