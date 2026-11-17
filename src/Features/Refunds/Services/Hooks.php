<?php

/**
 * Refunds Hooks
 *
 * Integrates with WooCommerce native refund system to handle
 * subscription-related refunds.
 *
 * @package ArraySubs\Features\Refunds\Services
 * @since 1.0.0
 */

namespace ArraySubs\Features\Refunds\Services;

use ArraySubs\Supports\ActionScheduler;
use ArraySubs\Features\Refunds\Services\Traits\RefundCreationGuardTrait;
use ArraySubs\Features\Refunds\Services\Traits\RefundPlanSwitchTrait;
use ArraySubs\Features\Refunds\Services\Traits\RefundOrderEventsTrait;
use ArraySubs\Features\Refunds\Services\Traits\RefundReplayLockTrait;
use ArraySubs\Features\Refunds\Services\Traits\RefundAttributionTrait;
use ArraySubs\Features\Refunds\Services\Traits\RefundAmountsTrait;
use ArraySubs\Features\Refunds\Services\Traits\RefundLifecycleAdminTrait;

defined('ABSPATH') || exit;

/**
 * Refunds hooks integration
 */
class Hooks
{
    use RefundCreationGuardTrait;
    use RefundPlanSwitchTrait;
    use RefundOrderEventsTrait;
    use RefundReplayLockTrait;
    use RefundAttributionTrait;
    use RefundAmountsTrait;
    use RefundLifecycleAdminTrait;

    /**
     * Source-order index for authenticated plan-switch credit reservations.
     *
     * @var string
     */
    private const PLAN_SWITCH_CREDIT_RESERVATIONS_META = '_arraysubs_plan_switch_credit_reservations';

    /**
     * Enable auto-loading via AbstractLoader
     *
     * @var bool
     */
    public static $loadable = true;

    /**
     * Orders whose definitive WooCommerce full-refund hook ran this request.
     *
     * @var bool[]
     */
    private $definitive_full_refund_orders = [];

    /**
     * Order-scoped refund creation locks owned by this request.
     *
     * @var bool[]
     */
    private $refund_order_locks = [];

    /**
     * Constructor - Register hooks
     */
    public function __construct()
    {
        // Serialize a subscription-linked refund before any gateway-specific
        // preparation, persistence, or remote refund call can run.
        add_action('woocommerce_create_refund', [$this, 'guardRefundCreation'], 1, 2);

        // Stamp validated subscription context before WooCommerce saves the
        // refund or fires its full-refund/status hooks.
        add_action('woocommerce_create_refund', [$this, 'stampRefundSubscriptionContext'], 10, 2);

        // Hook into WooCommerce refund creation
        add_action('woocommerce_order_refunded', [$this, 'onOrderRefunded'], 10, 2);

        // Keep the order lock until all normal refund listeners have run.
        add_action(
            'woocommerce_order_refunded',
            [$this, 'releaseRefundOrderCreationLock'],
            PHP_INT_MAX,
            1
        );

        // Resume idempotent ledger/lifecycle work after transient contention.
        add_action(
            ActionScheduler::HOOK_REPLAY_ORDER_REFUND,
            [$this, 'onOrderRefunded'],
            10,
            2
        );

        // WooCommerce determines this before the generic refunded hook runs.
        add_action('woocommerce_order_fully_refunded', [$this, 'onOrderFullyRefunded'], 10, 2);

        // Fallback for orders moved to Refunded without a normal refund object.
        add_action('woocommerce_order_status_refunded', [$this, 'onOrderStatusRefunded'], 20, 2);

        // Handle subscription cancellation after full refund
        add_action('arraysubs_subscription_fully_refunded', [$this, 'handleFullRefund'], 1, 2);

        // Add refund info to order edit screen
        add_action('woocommerce_admin_order_data_after_billing_address', [$this, 'displaySubscriptionRefundInfo']);

        // Add prorated refund button to subscription admin
        add_action('arraysubs_admin_subscription_actions', [$this, 'addProratedRefundAction'], 10, 2);
    }


    /**
     * Resolve subscription IDs for an order.
     *
     * @param \WC_Order $order Order object.
     * @return int[]
     */
    private function getSubscriptionIdsForOrder(\WC_Order $order): array
    {
        return function_exists('arraysubs_get_subscription_ids_for_order')
            ? arraysubs_get_subscription_ids_for_order($order)
            : [];
    }

    /**
     * Resolve subscriptions that own a billed amount on an order.
     *
     * Composite child subscriptions may retain the parent order in their
     * history without owning a separately refundable charge.
     *
     * @param \WC_Order $order Source order.
     * @return int[]
     */
    private function getChargeOwnerIdsForOrder(\WC_Order $order): array
    {
        if (function_exists('arraysubs_get_order_charge_owner_ids')) {
            return arraysubs_get_order_charge_owner_ids($order);
        }

        return array_values(array_filter(
            $this->getSubscriptionIdsForOrder($order),
            static function ($subscription_id) use ($order) {
                if (function_exists('arraysubs_subscription_owns_order_charge')) {
                    return arraysubs_subscription_owns_order_charge(
                        $order,
                        absint($subscription_id)
                    );
                }

                return true;
            }
        ));
    }

    /**
     * Resolve subscriptions that may own a refund line or lifecycle change.
     *
     * This includes legitimate zero-value subscription lines while allowing
     * Pro composite filters to veto included child subscriptions.
     *
     * @param \WC_Order $order Source order.
     * @return int[]
     */
    private function getRefundEligibleIdsForOrder(\WC_Order $order): array
    {
        return array_values(array_filter(
            $this->getSubscriptionIdsForOrder($order),
            static function ($subscription_id) use ($order) {
                return (bool) apply_filters(
                    'arraysubs_subscription_owns_order_charge',
                    true,
                    $order,
                    absint($subscription_id)
                );
            }
        ));
    }


}
