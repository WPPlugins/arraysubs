<?php

/**
 * Refund Creation Guard Trait
 *
 * Split from Hooks.php — verbatim method moves only, no logic changes.
 *
 * @package ArraySubs\Features\Refunds\Services\Traits
 */

namespace ArraySubs\Features\Refunds\Services\Traits;

defined('ABSPATH') || exit;

use ArraySubs\Supports\ActionScheduler;

trait RefundCreationGuardTrait
{
    /**
     * Lock subscription-linked refund creation before WooCommerce saves or
     * asks the payment gateway to move money.
     *
     * Direct calls to this callback are intentionally inert. The lock lifetime
     * is defined by WooCommerce's create-refund action chain and must not poison
     * reflection/unit calls that only exercise attribution logic.
     *
     * @param mixed $refund Refund object being created.
     * @param array $args   WooCommerce refund arguments.
     * @return void
     * @throws \Exception When the refund cannot be serialized or authenticated safely.
     */
    public function guardRefundCreation($refund, array $args): void
    {
        if (
            array_key_exists('arraysubs_plan_switch_compensation', $args)
            || array_key_exists('arraysubs_plan_switch_accounting_refund', $args)
        ) {
            if (!$this->isProtectedPlanSwitchRefundArgs($args)) {
                throw new \RuntimeException(
                    __('The protected plan-switch refund context is invalid.', 'arraysubs')
                );
            }

            $order_id = absint($args['order_id'] ?? 0);
            if (
                $order_id <= 0
                || !ActionScheduler::ownsLock(
                    ActionScheduler::HOOK_ORDER_REFUND_CREATION,
                    [$order_id]
                )
            ) {
                throw new \RuntimeException(
                    __('The protected plan-switch refund is not serialized. Please retry recovery.', 'arraysubs')
                );
            }

            return;
        }

        if (
            !$refund instanceof \WC_Order_Refund
            || !doing_action('woocommerce_create_refund')
        ) {
            return;
        }

        $order = wc_get_order(absint($args['order_id'] ?? 0));
        if (!$order instanceof \WC_Order) {
            return;
        }

        if ($this->isAuthenticatedPlanSwitchOrder($order)) {
            throw new \RuntimeException(
                __('Authenticated plan-switch charges cannot be refunded through ordinary WooCommerce refund actions. Use the verified ArraySubs plan-switch refund workflow.', 'arraysubs')
            );
        }

        if (
            empty($this->getRefundEligibleIdsForOrder($order))
            && !$order->meta_exists(self::PLAN_SWITCH_CREDIT_RESERVATIONS_META)
        ) {
            return;
        }

        $order_id = $order->get_id();
        if (
            !empty($this->refund_order_locks[$order_id])
            || !ActionScheduler::acquireLock(
                ActionScheduler::HOOK_ORDER_REFUND_CREATION,
                [$order_id]
            )
        ) {
            throw new \RuntimeException(
                __('Another refund is already being processed for this subscription order. Please try again.', 'arraysubs')
            );
        }

        $this->refund_order_locks[$order_id] = true;

        // wc_create_refund() returns early when a gateway rejects a refund and
        // therefore never fires woocommerce_order_refunded. Shutdown is the
        // only universal cleanup point for that error path.
        register_shutdown_function(
            [$this, 'releaseRefundOrderCreationLock'],
            $order_id
        );

        // Reload only after the source-order refund lock is owned. Plan-switch
        // creation uses the same lock when it persists a paid-cycle credit
        // reservation, so this read is the serialized source of truth.
        $order = wc_get_order($order_id);
        if (!$order instanceof \WC_Order) {
            $this->rejectUnsafeRefundCreation(
                $refund,
                __('The source order could not be verified for this refund.', 'arraysubs')
            );
        }

        $this->assertPlanSwitchCreditRefundCapacity($refund, $order, $args);
    }

    /**
     * Release an order refund lock owned by this request.
     *
     * @param int $order_id Order ID.
     * @return void
     */
    public function releaseRefundOrderCreationLock(int $order_id): void
    {
        if (empty($this->refund_order_locks[$order_id])) {
            return;
        }

        ActionScheduler::releaseLock(
            ActionScheduler::HOOK_ORDER_REFUND_CREATION,
            [$order_id]
        );
        unset($this->refund_order_locks[$order_id]);
    }

    /**
     * Stamp the subscriptions a refund is allowed to affect before it is saved.
     *
     * @param \WC_Order_Refund $refund Refund object.
     * @param array            $args   WooCommerce refund arguments.
     * @return void
     */
    public function stampRefundSubscriptionContext($refund, array $args): void
    {
        if (!$refund instanceof \WC_Order_Refund) {
            return;
        }

        if ($this->isPlanSwitchCompensationArgs($args)) {
            $compensation = $args['arraysubs_plan_switch_compensation'];
            $refund->update_meta_data(
                '_arraysubs_switch_compensation_contract',
                sanitize_text_field((string) ($compensation['contract_key'] ?? ''))
            );
            $refund->update_meta_data(
                '_arraysubs_switch_transaction_id',
                sanitize_text_field((string) ($compensation['transaction_id'] ?? ''))
            );
            $refund->update_meta_data(
                '_arraysubs_switch_provider_refund_id',
                sanitize_text_field((string) ($compensation['provider_refund_id'] ?? ''))
            );
            $refund->update_meta_data('_arraysubs_switch_compensation', 'yes');
            return;
        }

        if ($this->isPlanSwitchAccountingRefundArgs($args)) {
            $accounting = $args['arraysubs_plan_switch_accounting_refund'];
            $refund->update_meta_data(
                '_arraysubs_switch_accounting_refund_contract',
                sanitize_text_field((string) ($accounting['contract_key'] ?? ''))
            );
            $refund->update_meta_data(
                '_arraysubs_switch_transaction_id',
                sanitize_text_field((string) ($accounting['transaction_id'] ?? ''))
            );
            $refund->update_meta_data(
                '_arraysubs_switch_provider_refund_id',
                sanitize_text_field((string) ($accounting['provider_refund_id'] ?? ''))
            );
            $refund->update_meta_data('_arraysubs_switch_accounting_refund', 'yes');
            return;
        }

        $order = wc_get_order(absint($args['order_id'] ?? 0));
        if (!$order instanceof \WC_Order) {
            return;
        }

        // A signed plan-switch charge is never a subscription-renewal charge.
        // Its refunds are reconciled by the protected compensation workflow,
        // so generic attribution must not write refund lifecycle context that
        // could later cancel the source subscription.
        if ($this->isAuthenticatedPlanSwitchOrder($order)) {
            return;
        }

        // Guard priority owns the source-order lock for the complete WooCommerce
        // refund chain. Repeat the monetary assertion here immediately before
        // context is stamped so later hook callbacks cannot bypass the global
        // paid-cycle reservation barrier.
        $this->assertPlanSwitchCreditRefundCapacity($refund, $order, $args);

        // WooCommerce's refund object already has an ID by the time this
        // pre-save action runs because update_taxes() persists it. Exclude
        // that in-flight record from existing-refund reservations or it would
        // consume its own capacity before its validated context is stamped.
        $current_refund_id = absint($refund->get_id());

        $charge_owner_ids = $this->getChargeOwnerIdsForOrder($order);
        $refund_eligible_ids = $this->getRefundEligibleIdsForOrder($order);
        $requested_ids = [];
        $has_requested_context = array_key_exists('arraysubs_subscription_id', $args)
            || array_key_exists('arraysubs_subscription_ids', $args);

        if (!empty($args['arraysubs_subscription_id'])) {
            $requested_ids[] = absint($args['arraysubs_subscription_id']);
        }

        if (!empty($args['arraysubs_subscription_ids']) && is_array($args['arraysubs_subscription_ids'])) {
            $requested_ids = array_merge(
                $requested_ids,
                array_map('absint', $args['arraysubs_subscription_ids'])
            );
        }

        $requested_ids = array_values(array_unique(array_filter($requested_ids)));
        if (
            $has_requested_context
            && (
                empty($requested_ids)
                || !empty(array_diff($requested_ids, $refund_eligible_ids))
            )
        ) {
            $this->rejectExplicitRefundContext(
                $refund,
                __('Refund subscription context does not own this order charge.', 'arraysubs')
            );
        }

        $subscription_ids = $has_requested_context ? $requested_ids : $charge_owner_ids;
        $remaining_amount = max(0.0, (float) $order->get_remaining_refund_amount());
        $refund_amount = abs((float) ($args['amount'] ?? 0));
        $line_items = is_array($args['line_items'] ?? null) ? $args['line_items'] : [];
        $refund_item_count = array_sum(array_map(
            static function ($line_data) {
                return is_array($line_data) ? abs((float) ($line_data['qty'] ?? 0)) : 0;
            },
            $line_items
        ));
        $is_partial_refund = ($remaining_amount - $refund_amount) > 0
            || (
                !empty($line_items)
                && $order->has_free_item()
                && ((float) $order->get_remaining_refund_items() - $refund_item_count) > 0
            );
        $line_context = $this->getSubscriptionIdsForRefundLineItems($order, $line_items);
        $refund_amounts = [];
        $quantity_subscription_ids = [];

        if (!$line_context['valid']) {
            if ($has_requested_context) {
                $this->rejectExplicitRefundContext(
                    $refund,
                    __('Refund line-item charge attribution is invalid.', 'arraysubs')
                );
            }

            $refund->update_meta_data('_arraysubs_refund_context_invalid', 'yes');
            return;
        }

        if (
            $line_context['has_material_line']
            && $line_context['requested_amount_units']
                !== $this->toCurrencyUnits($refund_amount)
        ) {
            if ($has_requested_context) {
                $this->rejectExplicitRefundContext(
                    $refund,
                    __('Refund line totals do not match the WooCommerce refund amount.', 'arraysubs')
                );
            }

            $refund->update_meta_data('_arraysubs_refund_context_invalid', 'yes');
            return;
        }

        // Source order-item ownership is stronger evidence than caller-supplied
        // metadata. Validate it for single-owner, multi-owner, and explicit
        // refunds alike so an unrelated line can never debit a subscription.
        if ($line_context['has_material_line']) {
            if (empty($line_context['subscription_ids'])) {
                if ($has_requested_context) {
                    $this->rejectExplicitRefundContext(
                        $refund,
                        __('Refund line items do not match the requested subscription context.', 'arraysubs')
                    );
                }

                $refund->update_meta_data('_arraysubs_refund_context_unrelated', 'yes');
                return;
            }

            if (
                $has_requested_context
                && (
                    !empty(array_diff($requested_ids, $line_context['subscription_ids']))
                    || !empty(array_diff($line_context['subscription_ids'], $requested_ids))
                )
            ) {
                $this->rejectExplicitRefundContext(
                    $refund,
                    __('Refund line items do not match the requested subscription context.', 'arraysubs')
                );
            }

            $subscription_ids = $line_context['subscription_ids'];
            $refund_amounts = $line_context['amounts'];
            $quantity_subscription_ids = $line_context['quantity_subscription_ids'];
        } else {
            $capacities = $this->getRemainingRefundCapacities(
                $order,
                $subscription_ids,
                $current_refund_id
            );
            $capacity_total = array_sum($capacities);

            // An implicit amount-only partial is ambiguous when more than one
            // subscription owns the charge or when an ordinary mixed-cart line
            // accounts for some of the order's still-refundable amount.
            if (
                !$has_requested_context
                && $is_partial_refund
                && (
                    count($subscription_ids) > 1
                    || $this->toCurrencyUnits($capacity_total)
                        < $this->toCurrencyUnits($remaining_amount)
                )
            ) {
                $refund->update_meta_data('_arraysubs_refund_context_ambiguous', 'yes');
                return;
            }

            if (
                $has_requested_context
                && $this->toCurrencyUnits($refund_amount)
                    > $this->toCurrencyUnits($capacity_total)
            ) {
                $this->rejectExplicitRefundContext(
                    $refund,
                    __('Refund amount exceeds the subscription charge remaining on this order.', 'arraysubs')
                );
            }

            // A full mixed-order refund may contain ordinary product value.
            // Attribute only the subscription-owned portion; the remainder is
            // deliberately absent from subscription ledgers.
            $attributable_amount = min($refund_amount, $capacity_total);
            $refund_amounts = $this->allocateCurrencyAmount(
                $attributable_amount,
                $capacities,
                $capacities
            );
        }

        $is_amount_only_full_refund = !$is_partial_refund
            && !$line_context['has_material_line'];

        if (
            empty($subscription_ids)
            && (
                !$is_amount_only_full_refund
                || empty($refund_eligible_ids)
            )
        ) {
            return;
        }

        if (
            !$line_context['has_material_line']
            && $this->toCurrencyUnits(array_sum($refund_amounts))
                > $this->toCurrencyUnits($refund_amount)
        ) {
            if ($has_requested_context) {
                $this->rejectExplicitRefundContext(
                    $refund,
                    __('Refund line allocation exceeds the WooCommerce refund amount.', 'arraysubs')
                );
            }

            $refund->update_meta_data('_arraysubs_refund_context_invalid', 'yes');
            return;
        }

        $capacities = $this->getRemainingRefundCapacities(
            $order,
            $subscription_ids,
            $current_refund_id
        );
        foreach ($refund_amounts as $subscription_id => $allocated_amount) {
            if (
                !array_key_exists($subscription_id, $capacities)
                || $this->toCurrencyUnits((float) $allocated_amount)
                    > $this->toCurrencyUnits((float) $capacities[$subscription_id])
            ) {
                if ($has_requested_context) {
                    $this->rejectExplicitRefundContext(
                        $refund,
                        __('Refund amount exceeds the subscription charge remaining on this order.', 'arraysubs')
                    );
                }

                $refund->update_meta_data('_arraysubs_refund_context_invalid', 'yes');
                return;
            }
        }

        $refund->delete_meta_data('_arraysubs_refund_context_invalid');
        $refund->delete_meta_data('_arraysubs_refund_context_ambiguous');
        $refund->delete_meta_data('_arraysubs_refund_context_unrelated');
        $refund->update_meta_data('_arraysubs_refund_allocations', $refund_amounts);
        $refund->update_meta_data(
            '_arraysubs_refund_quantity_subscription_ids',
            $quantity_subscription_ids
        );
        $refund->update_meta_data(
            '_arraysubs_refund_has_line_items',
            $line_context['has_material_line'] ? 'yes' : 'no'
        );
        $refund->update_meta_data(
            '_arraysubs_refund_full_order',
            $is_partial_refund ? 'no' : 'yes'
        );

        if (1 === count($subscription_ids)) {
            $refund->delete_meta_data('_subscription_ids');
            $refund->update_meta_data('_subscription_id', $subscription_ids[0]);
            return;
        }

        $refund->delete_meta_data('_subscription_id');
        $refund->update_meta_data('_subscription_ids', $subscription_ids);
    }

    /**
     * Resolve WooCommerce cash capacity before the current refund is committed.
     *
     * The in-flight refund may already have an ID because WooCommerce persists
     * tax items before this hook. Summing every other refund avoids counting the
     * current request and avoids subtracting prior Woo refunds more than once.
     *
     * @param \WC_Order $order             Locked source order.
     * @param int       $current_refund_id In-flight refund ID, when allocated.
     * @return int|null Remaining minor units, or null for unverifiable history.
     */
    private function getWooRefundUnitsBeforeCurrent(
        \WC_Order $order,
        int $current_refund_id
    ): ?int
    {
        $order_total = $order->get_total();
        if (!is_numeric($order_total) || !is_finite((float) $order_total)) {
            return null;
        }

        $total_units = $this->toCurrencyUnits((float) $order_total);
        $refunded_units = 0;

        foreach ($order->get_refunds() as $existing_refund) {
            if (!$existing_refund instanceof \WC_Order_Refund) {
                return null;
            }

            $existing_refund_id = absint($existing_refund->get_id());
            if ($current_refund_id > 0 && $existing_refund_id === $current_refund_id) {
                continue;
            }

            if ($existing_refund->get_parent_id() !== $order->get_id()) {
                return null;
            }

            $existing_total = $existing_refund->get_total();
            if (!is_numeric($existing_total) || !is_finite((float) $existing_total)) {
                return null;
            }

            $refunded_units += $this->toCurrencyUnits(abs((float) $existing_total));
        }

        return max(0, $total_units - $refunded_units);
    }

    /**
     * Abort any unsafe refund before WooCommerce saves or calls its gateway.
     *
     * @param \WC_Order_Refund $refund Refund object.
     * @param string           $message Validation error.
     * @return void
     * @throws \Exception Always.
     */
    private function rejectUnsafeRefundCreation(
        \WC_Order_Refund $refund,
        string $message
    ): void
    {
        $refund->update_meta_data('_arraysubs_refund_context_invalid', 'yes');

        // Validation aborts wc_create_refund() before its normal completion
        // hook. Release now so the caller may safely retry in this request.
        $this->releaseRefundOrderCreationLock($refund->get_parent_id());

        throw new \Exception($message);
    }

    /**
     * Abort an explicitly scoped refund before WooCommerce saves it or asks a
     * gateway to move money.
     *
     * @param \WC_Order_Refund $refund Refund object.
     * @param string           $message Validation error.
     * @return void
     * @throws \Exception When explicit refund attribution is unsafe.
     */
    private function rejectExplicitRefundContext(
        \WC_Order_Refund $refund,
        string $message
    ): void
    {
        $this->rejectUnsafeRefundCreation($refund, $message);
    }

    /**
     * Get zero-value subscription lines whose quantities this refund reverses.
     *
     * @param \WC_Order_Refund $refund          Refund object.
     * @param int[]            $allowed_ids     Validated subscription IDs.
     * @return int[]
     */
    private function getRefundQuantitySubscriptionIds(
        \WC_Order_Refund $refund,
        array $allowed_ids
    ): array
    {
        $quantity_ids = $refund->get_meta(
            '_arraysubs_refund_quantity_subscription_ids',
            true
        );
        $quantity_ids = is_array($quantity_ids)
            ? array_values(array_unique(array_filter(array_map('absint', $quantity_ids))))
            : [];

        return array_values(array_intersect($quantity_ids, $allowed_ids));
    }
}
