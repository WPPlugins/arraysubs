<?php

/**
 * Subscription Capabilities Trait
 *
 * Single source of truth for the ArraySubs capability key set, shared by every
 * automatic gateway — the WooCommerce-registered gateways that extend
 * AbstractArraySubsGateway (PayPal, Paddle) and the non-checkout delegates that
 * implement AutomaticGatewayContract directly (Stripe, Mollie).
 *
 * Gateways never assign `$subscriptionCapabilities` themselves. They override
 * `declareCapabilities()` and return only the keys whose value differs from the
 * canonical default; `initSubscriptionCapabilities()` merges that over the
 * defaults so every gateway reports the identical key set. A key an author
 * forgets therefore reads its documented default rather than silently reading
 * `false` through a `?? false`, and a misspelled key raises a notice under
 * WP_DEBUG instead of reading `false` forever.
 *
 * @package ArraySubs\Features\AutomaticPayments\Traits
 * @since 1.0.0
 */

namespace ArraySubs\Features\AutomaticPayments\Traits;

defined('ABSPATH') || exit;

/**
 * Shared capability declaration, merge, and lookup.
 */
trait SubscriptionCapabilities
{
    /**
     * Resolved capability map. Populated by initSubscriptionCapabilities().
     *
     * @var array<string, bool>
     */
    protected array $subscriptionCapabilities = [];

    /**
     * The canonical capability key set and its defaults.
     *
     * Every key that exists anywhere in ArraySubs must exist here. A gateway
     * may override a value, never add a key.
     *
     * @return array<string, bool>
     */
    public static function defaultSubscriptionCapabilities(): array
    {
        return [
            // ─── Core billing ────────────────────────────────────────────
            'automatic_payments'              => true,
            'trials'                          => false,
            'refunds'                         => false,
            // Refund a fraction of a settled transaction. A gateway that can
            // only refund in full must leave this false so the refund UI
            // refuses instead of silently refunding everything.
            'partial_refunds'                 => false,
            'sca'                             => false,
            'supports_sync'                   => false,

            // ─── Lifecycle ───────────────────────────────────────────────
            // "pause" means the provider exposes a remote pause/suspend call.
            // It does NOT mean "ArraySubs can pause". For a WP-owned gateway
            // pausing is purely local and correctly reports false here.
            'pause'                           => false,
            'resume'                          => false,
            // Can ArraySubs honour "cancel at the end of the paid period" for
            // this gateway at all? For a WP-owned gateway that is a purely
            // local scheduling decision and is therefore true.
            'cancel_at_period_end'            => false,
            // Can the *provider* be told to cancel at the end of the current
            // period? Distinct from the above: false here means ArraySubs must
            // stop the provider some other way (PayPal: cancel the agreement
            // immediately and keep local access until the scheduled date).
            'remote_cancel_at_period_end'     => false,
            // Can a scheduled provider-side cancellation be reversed?
            'cancel_at_period_end_reversible' => false,

            // ─── Plans and pricing ───────────────────────────────────────
            'product_sync'                    => false,
            // Move an existing subscription onto a different plan/price.
            'plan_switch'                     => false,
            'retention_amount_update'         => false,
            // A retention or renewal-amount change takes effect immediately
            // rather than at the next cycle. Providers that can only revise
            // forward (PayPal) leave this false so the UI can say so.
            'midcycle_amount_update'          => false,

            // ─── Cart composition ────────────────────────────────────────
            'mixed_cart'                      => false,
            'multiple_subscriptions'          => false,
            'different_billing_cycles'        => false,
            // A customer-selected billing schedule that differs from the
            // product's own stored schedule (flexible subscriptions). False
            // for a gateway that bills renewals from a per-product synced
            // price, because the per-item schedule would be silently ignored.
            'customer_defined_billing_cycles' => false,
            // A cart-time recurring price that differs from the product's
            // stored price (member discounts, dynamic pricing filters). False
            // for a gateway that bills renewals from a per-product synced
            // price, because it would charge the stored price instead of the
            // discounted one the customer agreed to.
            'customer_defined_pricing'        => false,
            // Quantity greater than one on a subscription line.
            'quantity'                        => false,
            // A one-off signup fee charged with the first payment.
            'signup_fee'                      => false,
            // Recurring shipping charged alongside the subscription price.
            'shipping'                        => false,
            // A discount applied at checkout, however the gateway models it.
            'coupons'                         => false,
            // A discount that keeps applying to renewals (and can be limited
            // to N renewals). A gateway with `coupons` but not this one can
            // only discount the first payment.
            'recurring_coupons'               => false,

            // ─── Payment method ──────────────────────────────────────────
            'payment_method_update'           => true,
            'card_auto_update'                => false,
            'card_expiry_notice'              => false,

            // ─── Disputes ────────────────────────────────────────────────
            'disputes'                        => false,

            // ─── Hosted surfaces ─────────────────────────────────────────
            'hosted_payment_page'             => false,
            'customer_portal'                 => false,

            // ─── Scheduling ──────────────────────────────────────────────
            // Can this gateway be charged off-cycle, for an arbitrary amount,
            // at a moment of our choosing? True only when ArraySubs owns the
            // billing schedule locally and the gateway exposes a
            // merchant-initiated charge primitive.
            'early_renewal'                   => false,
            // Can the provider's own next-billing date be moved by ArraySubs?
            // Required by skip, manual date changes, and pause duration
            // arithmetic whenever ownsBillingClock() is true.
            'remote_billing_date'             => false,
            // Can the provider's settled charges be listed for reconciliation?
            'charge_history'                  => false,
        ];
    }

    /**
     * Gateway-specific capability overrides.
     *
     * Return only the keys whose value differs from the canonical default.
     *
     * @return array<string, bool>
     */
    protected function declareCapabilities(): array
    {
        return [];
    }

    /**
     * Resolve the capability map. Call once from the gateway constructor.
     *
     * @return void
     */
    protected function initSubscriptionCapabilities(): void
    {
        $defaults = self::defaultSubscriptionCapabilities();
        $declared = $this->declareCapabilities();

        $overrides = [];

        foreach ($declared as $key => $value) {
            if (! array_key_exists($key, $defaults)) {
                $this->reportUnknownCapabilityKey((string) $key);
                continue;
            }

            $overrides[$key] = (bool) $value;
        }

        $this->subscriptionCapabilities = array_merge($defaults, $overrides);
    }

    /**
     * Get all subscription capabilities.
     *
     * @return array<string, bool>
     */
    public function getSubscriptionCapabilities(): array
    {
        if ([] === $this->subscriptionCapabilities) {
            $this->initSubscriptionCapabilities();
        }

        return $this->subscriptionCapabilities;
    }

    /**
     * Check if a subscription-specific capability is supported.
     *
     * @param string $capability One of the canonical capability keys.
     * @return bool
     */
    public function supportsSubscriptionCapability(string $capability): bool
    {
        $capabilities = $this->getSubscriptionCapabilities();

        if (! array_key_exists($capability, $capabilities)) {
            $this->reportUnknownCapabilityKey($capability);
            return false;
        }

        return (bool) $capabilities[$capability];
    }

    /**
     * Does the payment provider own this subscription's billing clock?
     *
     * True when the provider decides when the next charge happens (PayPal
     * Subscriptions, Paddle). False when ArraySubs owns the schedule in
     * `_next_payment_date` + Action Scheduler and merely charges a stored
     * credential (Stripe, Mollie).
     *
     * This is the canonical predicate. Any code that needs to know whether a
     * local date write must be propagated remotely asks this, never a
     * hard-coded gateway-slug or meta-key list.
     *
     * @return bool
     */
    public function ownsBillingClock(): bool
    {
        return false;
    }

    /**
     * Raise a developer-visible notice for a capability key that is not in the
     * canonical set. Silent under normal operation.
     *
     * @param string $capability The offending key.
     * @return void
     */
    private function reportUnknownCapabilityKey(string $capability): void
    {
        if (! defined('WP_DEBUG') || ! WP_DEBUG) {
            return;
        }

        $message = sprintf(
            'ArraySubs: unknown subscription capability "%1$s" used by gateway "%2$s". It is not in %3$s::defaultSubscriptionCapabilities() and will always read false.',
            $capability,
            method_exists($this, 'getGatewaySlug') ? $this->getGatewaySlug() : static::class,
            static::class
        );

        if (function_exists('_doing_it_wrong')) {
            _doing_it_wrong(__METHOD__, esc_html($message), '1.0.0');
            return;
        }

        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_trigger_error
        trigger_error($message, E_USER_NOTICE); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
    }
}
