<?php

/**
 * Paddle Plan Switch Pricing Trait
 *
 * Split from PaddleGateway.php — verbatim method moves only, no logic changes.
 *
 * @package ArraySubs\Features\AutomaticPayments\Gateways\Paddle\Traits
 */

namespace ArraySubs\Features\AutomaticPayments\Gateways\Paddle\Traits;

defined('ABSPATH') || exit;

use ArraySubs\Features\PlanSwitching\Services\PlanManager;
use ArraySubs\Supports\GatewayMetaStore;
use ArraySubs\Features\AutomaticPayments\Gateways\Paddle\PaddleProductSync;
use ArraySubs\Features\AutomaticPayments\Gateways\Paddle\PaddleTaxResolver;

trait PaddlePlanSwitchPricingTrait
{
    /**
     * Check whether an order claims the core plan-switch payment contract.
     *
     * @param \WC_Order $order Order.
     * @return bool
     */
    private function isPaddlePlanSwitchOrder(\WC_Order $order): bool
    {
        return 'plan_switch' === (string) $order->get_meta('_arraysubs_order_type', true);
    }

    /**
     * Authenticate and optionally prepare a Paddle plan-switch checkout.
     *
     * Core owns the signed local order contract. Pro adds the exact existing
     * Paddle subscription, old/target recurring prices, billing boundary, and
     * one-time charge price. Every value is read back before a transaction may
     * be created, so editable order metadata cannot redirect a paid switch.
     *
     * @param \WC_Order $order          Plan-switch order.
     * @param bool      $prepare_remote Whether provider catalogue preparation is allowed.
     * @return array
     */
    private function getPaddlePlanSwitchContext(
        \WC_Order $order,
        bool $prepare_remote = false,
        bool $recovery = false
    ): array {
        $invalid = ['valid' => false];

        if (
            ! $this->isPaddlePlanSwitchOrder($order)
            || ! class_exists(PlanManager::class)
            || ! method_exists(PlanManager::class, 'getProrationOrderContract')
            || $this->id !== (string) $order->get_payment_method()
            || 'yes' === (string) $order->get_meta('_is_renewal_order', true)
        ) {
            return $invalid;
        }

        if (
            $prepare_remote
            && (
                ! $order->needs_payment()
                || ! $order->has_status(['pending', 'failed', 'on-hold'])
            )
        ) {
            return $invalid;
        }

        $allow_cancelled = $order->has_status('cancelled');
        $allow_compensation_refund = $order->has_status('refunded')
            && (
                is_array($order->get_meta('_arraysubs_switch_compensated', true))
                || is_array($order->get_meta('_arraysubs_switch_compensation_pending', true))
                || is_array($order->get_meta('_arraysubs_switch_accounting_refund', true))
                || is_array($order->get_meta('_arraysubs_switch_accounting_refund_pending', true))
                || '' !== $order->get_meta(
                    self::META_PADDLE_PLAN_SWITCH_REFUND_BLOCKED,
                    true
                )
            );
        $contract = PlanManager::getProrationOrderContract(
            $order,
            $allow_cancelled,
            ! $recovery,
            $allow_compensation_refund
        );
        if (is_wp_error($contract) || ! is_array($contract)) {
            return $invalid;
        }

        $contract_json = wp_json_encode($contract);
        $contract_hash = is_string($contract_json) ? hash('sha256', $contract_json) : '';
        $subscription_id = (int) ($contract['subscription_id'] ?? 0);
        $target_product_id = (int) ($contract['new_product_id'] ?? 0);
        $quantity = $this->getStrictPositiveInteger($contract['quantity'] ?? null);
        $currency = strtoupper((string) ($contract['currency'] ?? ''));
        $subscription = arraysubs_get_subscription($subscription_id);
        $target_product = wc_get_product($target_product_id);
        $local_remote_subscription_id = trim((string) get_post_meta(
            $subscription_id,
            self::META_PADDLE_SUBSCRIPTION_ID,
            true
        ));
        $local_remote_customer_id = trim((string) get_post_meta(
            $subscription_id,
            '_gateway_customer_id',
            true
        ));
        $local_price_id = trim((string) get_post_meta(
            $subscription_id,
            self::META_PADDLE_PRICE_ID,
            true
        ));
        $marker = $this->readPaddlePlanSwitchMarker($order);
        $remote_subscription_id = $recovery && ! empty($marker)
            ? (string) ($marker['remote_subscription_id'] ?? '')
            : $local_remote_subscription_id;
        $remote_customer_id = $recovery && ! empty($marker)
            ? (string) ($marker['remote_customer_id'] ?? '')
            : $local_remote_customer_id;
        $old_price_id = $recovery && ! empty($marker)
            ? (string) ($marker['old_price_id'] ?? '')
            : $local_price_id;

        if (
            1 !== preg_match('/^[a-f0-9]{64}$/D', $contract_hash)
            || ! $subscription instanceof \WP_Post
            || 'arraysubs_data' !== $subscription->post_type
            || $subscription_id <= 0
            || $target_product_id <= 0
            || $quantity <= 0
            || 1 !== preg_match('/^[A-Z]{3}$/D', $currency)
            || ! hash_equals($currency, strtoupper((string) $order->get_currency()))
            || 'arraysubs-active' !== sanitize_key(
                (string) ($contract['old_plan']['status'] ?? '')
            )
            || 1 !== preg_match('/^sub_[A-Za-z0-9_-]+$/D', $remote_subscription_id)
            || 1 !== preg_match('/^ctm_[A-Za-z0-9_-]+$/D', $remote_customer_id)
            || 1 !== preg_match('/^pri_[A-Za-z0-9_-]+$/D', $old_price_id)
        ) {
            return $invalid;
        }

        if (
            ! $recovery
            && (
                ! $target_product instanceof \WC_Product
                || GatewayMetaStore::isDetached($subscription_id)
                || ! hash_equals(
                    $this->id,
                    sanitize_key((string) get_post_meta($subscription_id, '_payment_gateway', true))
                )
                || ! function_exists('arraysubs_is_subscription_product')
                || ! arraysubs_is_subscription_product($target_product_id)
            )
        ) {
            return $invalid;
        }

        if (! empty($marker)) {
            $alignment_marker = 'yes' === (string) $order->get_meta(
                self::META_PADDLE_PLAN_SWITCH_REMOTE_ALIGNED,
                true
            );
            $current_is_old = hash_equals(
                $local_price_id,
                (string) ($marker['old_price_id'] ?? '')
            );
            $current_is_target = hash_equals(
                $local_price_id,
                (string) ($marker['target_price_id'] ?? '')
            );
            // The provider PATCH and local CAS cannot be one transaction. A
            // target local binding without the final order marker is the only
            // safe crash-recovery state; provider verification below decides
            // whether it may be completed.
            $remote_aligned = $current_is_target || ($recovery && $alignment_marker);

            if (
                ! hash_equals($contract_hash, (string) ($marker['contract_hash'] ?? ''))
                || (! $recovery && ! hash_equals(
                    $local_remote_subscription_id,
                    (string) ($marker['remote_subscription_id'] ?? '')
                ))
                || (! $recovery && ! hash_equals(
                    $local_remote_customer_id,
                    (string) ($marker['remote_customer_id'] ?? '')
                ))
                || (! $recovery && ! $current_is_old && ! $current_is_target)
                || (! $recovery && $alignment_marker && ! $current_is_target)
                || 1 !== preg_match(
                    '/^sub_[A-Za-z0-9_-]+$/D',
                    (string) ($marker['remote_subscription_id'] ?? '')
                )
                || 1 !== preg_match(
                    '/^ctm_[A-Za-z0-9_-]+$/D',
                    (string) ($marker['remote_customer_id'] ?? '')
                )
                || 1 !== preg_match(
                    '/^pri_[A-Za-z0-9_-]+$/D',
                    (string) ($marker['old_price_id'] ?? '')
                )
                || hash_equals(
                    (string) ($marker['old_price_id'] ?? ''),
                    (string) ($marker['target_price_id'] ?? '')
                )
                || 1 !== preg_match(
                    '/^pri_[A-Za-z0-9_-]+$/D',
                    (string) ($marker['target_price_id'] ?? '')
                )
                || 1 !== preg_match(
                    '/^pro_[A-Za-z0-9_-]+$/D',
                    (string) ($marker['old_product_id'] ?? '')
                )
                || 1 !== preg_match(
                    '/^pro_[A-Za-z0-9_-]+$/D',
                    (string) ($marker['target_product_id'] ?? '')
                )
                || 1 !== preg_match(
                    '/^pri_[A-Za-z0-9_-]+$/D',
                    (string) ($marker['charge_price_id'] ?? '')
                )
                || '' === (string) ($marker['next_billed_at'] ?? '')
                || '' === (string) ($marker['target_next_billed_at'] ?? '')
                || ! $this->paddlePlanSwitchCutoffMatchesMarker($marker)
                || ! hash_equals(
                    $this->getPaddlePlanSwitchProviderKey($order->get_id(), $marker),
                    (string) ($marker['provider_key'] ?? '')
                )
            ) {
                return $invalid;
            }

            $context = array_merge(
                $marker,
                [
                    'valid'              => true,
                    'contract'           => $contract,
                    'subscription_id'    => $subscription_id,
                    'target_product_id_local' => $target_product_id,
                    'quantity'           => $quantity,
                    'currency'           => $currency,
                    'remote_customer_id' => $remote_customer_id,
                    'remote_aligned'     => $remote_aligned,
                ]
            );

            if (
                $prepare_remote
                && ! $this->paddlePlanSwitchProviderContextIsCurrent($order, $context)
            ) {
                return $invalid;
            }

            return $context;
        }

        if (! $prepare_remote) {
            return $invalid;
        }

        $old_remote_product_id = $this->getVerifiedPaddlePlanSwitchSourceProductId(
            absint($contract['old_product_id'] ?? 0)
        );
        $old_price = $this->getApi()->getPrice($old_price_id);
        if (
            is_wp_error($old_price)
            || ! $this->paddlePlanSwitchRecurringPriceMatchesPlan(
                (array) $old_price,
                $old_price_id,
                $old_remote_product_id,
                (array) ($contract['old_plan'] ?? []),
                $currency
            )
        ) {
            return $invalid;
        }

        $remote_subscription = $this->getApi()->getSubscription($remote_subscription_id);
        if (
            is_wp_error($remote_subscription)
            || ! $this->paddlePlanSwitchRemoteSubscriptionMatches(
                (array) $remote_subscription,
                $remote_subscription_id,
                $remote_customer_id,
                $currency,
                $old_price_id,
                (int) ($contract['old_plan']['quantity'] ?? 0),
                (array) $old_price
            )
        ) {
            return $invalid;
        }

        $next_billed_at = trim((string) ($remote_subscription['next_billed_at'] ?? ''));
        $local_next_payment = trim((string) ($contract['old_plan']['next_payment_date'] ?? ''));
        $target_local_next_payment = trim((string) (
            $contract['new_plan']['next_payment_date']
            ?? $local_next_payment
        ));
        $remote_next_timestamp = strtotime($next_billed_at);
        $local_next_timestamp = strtotime($local_next_payment . ' UTC');
        $target_next_timestamp = strtotime($target_local_next_payment . ' UTC');
        $checkout_cutoff_timestamp = false !== $remote_next_timestamp
            && false !== $target_next_timestamp
            ? min($remote_next_timestamp, $target_next_timestamp)
                - self::PADDLE_PLAN_SWITCH_CHECKOUT_BUFFER
            : 0;
        if (
            '' === $next_billed_at
            || false === $remote_next_timestamp
            || '' === $local_next_payment
            || false === $local_next_timestamp
            || '' === $target_local_next_payment
            || false === $target_next_timestamp
            || $remote_next_timestamp !== $local_next_timestamp
            || $target_next_timestamp <= time()
            || $checkout_cutoff_timestamp < time() + self::PADDLE_PLAN_SWITCH_MIN_CHECKOUT_WINDOW
        ) {
            return $invalid;
        }
        $target_next_billed_at = $target_next_timestamp === $remote_next_timestamp
            ? $next_billed_at
            : gmdate('Y-m-d\TH:i:s\Z', $target_next_timestamp);

        $sync = $this->getProductSync()->syncProduct($target_product);
        $target_remote_product_id = (string) ($sync['remote_product_id'] ?? '');
        $target_price_id = (string) ($sync['remote_price_id'] ?? '');
        if (
            empty($sync['success'])
            || 1 !== preg_match('/^pro_[A-Za-z0-9_-]+$/D', $target_remote_product_id)
            || 1 !== preg_match('/^pri_[A-Za-z0-9_-]+$/D', $target_price_id)
        ) {
            return $invalid;
        }

        $target_price = $this->getApi()->getPrice($target_price_id);
        if (
            is_wp_error($target_price)
            || ! $this->paddlePlanSwitchTargetPriceMatchesContract(
                (array) $target_price,
                $target_price_id,
                $target_remote_product_id,
                $contract
            )
        ) {
            $target_price_result = $this->getPaddlePlanSwitchTargetRecurringPriceId(
                $target_product,
                $target_remote_product_id,
                $contract
            );
            $target_price_id = (string) ($target_price_result['price_id'] ?? '');
            if (empty($target_price_result['success'])) {
                return $invalid;
            }
        }

        if (hash_equals($old_price_id, $target_price_id)) {
            return $invalid;
        }

        $minor_amount = $this->formatAmountForPaddle((string) $order->get_total(), $currency);
        if (1 !== preg_match('/^[1-9][0-9]*$/D', $minor_amount)) {
            return $invalid;
        }

        $charge_price = $this->getPaddlePlanSwitchChargePriceId(
            $target_product,
            $target_remote_product_id,
            $minor_amount,
            $currency
        );
        if (empty($charge_price['success'])) {
            return $invalid;
        }

        $marker = [
            'contract_hash'         => $contract_hash,
            'remote_subscription_id' => $remote_subscription_id,
            'remote_customer_id'     => $remote_customer_id,
            'old_price_id'          => $old_price_id,
            'old_product_id'        => $old_remote_product_id,
            'target_price_id'       => $target_price_id,
            'target_product_id'     => $target_remote_product_id,
            'charge_price_id'       => (string) $charge_price['price_id'],
            'next_billed_at'        => $next_billed_at,
            'target_next_billed_at' => $target_next_billed_at,
            'checkout_cutoff_at'    => gmdate('Y-m-d\TH:i:s\Z', $checkout_cutoff_timestamp),
        ];
        $marker['provider_key'] = $this->getPaddlePlanSwitchProviderKey(
            $order->get_id(),
            $marker
        );

        $this->persistOrderGatewayMeta(
            $order,
            [
                self::META_PADDLE_PLAN_SWITCH_CONTRACT_HASH     => $marker['contract_hash'],
                self::META_PADDLE_PLAN_SWITCH_SUBSCRIPTION_ID   => $marker['remote_subscription_id'],
                self::META_PADDLE_PLAN_SWITCH_CUSTOMER_ID       => $marker['remote_customer_id'],
                self::META_PADDLE_PLAN_SWITCH_OLD_PRICE_ID      => $marker['old_price_id'],
                self::META_PADDLE_PLAN_SWITCH_OLD_PRODUCT_ID    => $marker['old_product_id'],
                self::META_PADDLE_PLAN_SWITCH_TARGET_PRICE_ID   => $marker['target_price_id'],
                self::META_PADDLE_PLAN_SWITCH_TARGET_PRODUCT_ID => $marker['target_product_id'],
                self::META_PADDLE_PLAN_SWITCH_CHARGE_PRICE_ID   => $marker['charge_price_id'],
                self::META_PADDLE_PLAN_SWITCH_NEXT_BILLED_AT    => $marker['next_billed_at'],
                self::META_PADDLE_PLAN_SWITCH_TARGET_NEXT_BILLED_AT => $marker['target_next_billed_at'],
                self::META_PADDLE_PLAN_SWITCH_CHECKOUT_CUTOFF_AT => $marker['checkout_cutoff_at'],
                self::META_PADDLE_PLAN_SWITCH_PROVIDER_KEY      => $marker['provider_key'],
            ]
        );

        $fresh_order = $this->reloadOrder($order->get_id());
        if (! $fresh_order instanceof \WC_Order || $marker !== $this->readPaddlePlanSwitchMarker($fresh_order)) {
            return $invalid;
        }

        return array_merge(
            $marker,
            [
                'valid'                   => true,
                'contract'                => $contract,
                'subscription_id'         => $subscription_id,
                'target_product_id_local' => $target_product_id,
                'quantity'                => $quantity,
                'currency'                => $currency,
                'remote_customer_id'      => $remote_customer_id,
                'remote_aligned'          => false,
            ]
        );
    }

    /**
     * Read a complete plan-switch provider marker.
     *
     * @param \WC_Order $order Order.
     * @return array Empty when no marker is present.
     */
    private function readPaddlePlanSwitchMarker(\WC_Order $order): array
    {
        $marker = [
            'contract_hash'          => trim((string) $order->get_meta(self::META_PADDLE_PLAN_SWITCH_CONTRACT_HASH, true)),
            'remote_subscription_id' => trim((string) $order->get_meta(self::META_PADDLE_PLAN_SWITCH_SUBSCRIPTION_ID, true)),
            'remote_customer_id'     => trim((string) $order->get_meta(self::META_PADDLE_PLAN_SWITCH_CUSTOMER_ID, true)),
            'old_price_id'           => trim((string) $order->get_meta(self::META_PADDLE_PLAN_SWITCH_OLD_PRICE_ID, true)),
            'old_product_id'         => trim((string) $order->get_meta(self::META_PADDLE_PLAN_SWITCH_OLD_PRODUCT_ID, true)),
            'target_price_id'        => trim((string) $order->get_meta(self::META_PADDLE_PLAN_SWITCH_TARGET_PRICE_ID, true)),
            'target_product_id'      => trim((string) $order->get_meta(self::META_PADDLE_PLAN_SWITCH_TARGET_PRODUCT_ID, true)),
            'charge_price_id'        => trim((string) $order->get_meta(self::META_PADDLE_PLAN_SWITCH_CHARGE_PRICE_ID, true)),
            'next_billed_at'         => trim((string) $order->get_meta(self::META_PADDLE_PLAN_SWITCH_NEXT_BILLED_AT, true)),
            'target_next_billed_at'  => trim((string) $order->get_meta(self::META_PADDLE_PLAN_SWITCH_TARGET_NEXT_BILLED_AT, true)),
            'checkout_cutoff_at'     => trim((string) $order->get_meta(self::META_PADDLE_PLAN_SWITCH_CHECKOUT_CUTOFF_AT, true)),
            'provider_key'           => trim((string) $order->get_meta(self::META_PADDLE_PLAN_SWITCH_PROVIDER_KEY, true)),
        ];

        foreach ($marker as $value) {
            if ('' !== $value) {
                return $marker;
            }
        }

        return [];
    }

    /**
     * Verify the signed checkout cutoff against the captured billing boundary.
     *
     * @param array $marker Provider marker.
     * @return bool True when the cutoff is the exact supported boundary.
     */
    private function paddlePlanSwitchCutoffMatchesMarker(array $marker): bool
    {
        $next_billed_timestamp = strtotime((string) ($marker['next_billed_at'] ?? ''));
        $target_next_billed_timestamp = strtotime(
            (string) ($marker['target_next_billed_at'] ?? '')
        );
        $checkout_cutoff_timestamp = strtotime((string) ($marker['checkout_cutoff_at'] ?? ''));

        return false !== $next_billed_timestamp
            && false !== $target_next_billed_timestamp
            && false !== $checkout_cutoff_timestamp
            && $checkout_cutoff_timestamp === (
                min($next_billed_timestamp, $target_next_billed_timestamp)
                    - self::PADDLE_PLAN_SWITCH_CHECKOUT_BUFFER
            );
    }

    /**
     * Authenticate the provider IDs captured for a frozen plan-switch order.
     *
     * @param int   $order_id Order ID.
     * @param array $marker   Provider marker values.
     * @return string HMAC for the exact provider contract.
     */
    private function getPaddlePlanSwitchProviderKey(int $order_id, array $marker): string
    {
        $payload = [
            'environment'            => $this->getPaddleEnvironment(),
            'site_url'               => arraysubs_get_site_identity_key(),
            'order_id'               => $order_id,
            'contract_hash'          => (string) ($marker['contract_hash'] ?? ''),
            'remote_subscription_id' => (string) ($marker['remote_subscription_id'] ?? ''),
            'remote_customer_id'     => (string) ($marker['remote_customer_id'] ?? ''),
            'old_price_id'           => (string) ($marker['old_price_id'] ?? ''),
            'old_product_id'         => (string) ($marker['old_product_id'] ?? ''),
            'target_price_id'        => (string) ($marker['target_price_id'] ?? ''),
            'target_product_id'      => (string) ($marker['target_product_id'] ?? ''),
            'charge_price_id'        => (string) ($marker['charge_price_id'] ?? ''),
            'next_billed_at'         => (string) ($marker['next_billed_at'] ?? ''),
            'target_next_billed_at'  => (string) ($marker['target_next_billed_at'] ?? ''),
            'checkout_cutoff_at'     => (string) ($marker['checkout_cutoff_at'] ?? ''),
        ];
        $secret = function_exists('wp_salt')
            ? wp_salt('secure_auth')
            : (defined('SECURE_AUTH_KEY') ? (string) SECURE_AUTH_KEY : 'arraysubs-paddle-provider');

        return hash_hmac('sha256', (string) wp_json_encode($payload), $secret);
    }

    /**
     * Re-read every provider object needed by a prepared plan-switch checkout.
     *
     * @param \WC_Order $order   Frozen plan-switch order.
     * @param array     $context Authenticated plan-switch context.
     * @return bool True only while the provider contract is still exact.
     */
    private function paddlePlanSwitchProviderContextIsCurrent(
        \WC_Order $order,
        array $context
    ): bool {
        $checkout_cutoff_timestamp = strtotime((string) ($context['checkout_cutoff_at'] ?? ''));
        if (
            empty($context['valid'])
            || false === $checkout_cutoff_timestamp
            || $checkout_cutoff_timestamp <= time()
        ) {
            return false;
        }

        $contract = is_array($context['contract'] ?? null) ? $context['contract'] : [];
        $remote_aligned = ! empty($context['remote_aligned']);
        $expected_price_id = $remote_aligned
            ? (string) ($context['target_price_id'] ?? '')
            : (string) ($context['old_price_id'] ?? '');
        $expected_quantity = $remote_aligned
            ? (int) ($context['quantity'] ?? 0)
            : (int) ($contract['old_plan']['quantity'] ?? 0);
        $expected_next_billed_at = $remote_aligned
            ? (string) ($context['target_next_billed_at'] ?? '')
            : (string) ($context['next_billed_at'] ?? '');
        $expected_product_id = $remote_aligned
            ? (string) ($context['target_product_id'] ?? '')
            : (string) ($context['old_product_id'] ?? '');
        $expected_plan = $remote_aligned
            ? (array) ($contract['new_plan'] ?? [])
            : (array) ($contract['old_plan'] ?? []);
        $expected_price = $this->getApi()->getPrice($expected_price_id);
        if (
            is_wp_error($expected_price)
            || ! $this->paddlePlanSwitchRecurringPriceMatchesPlan(
                (array) $expected_price,
                $expected_price_id,
                $expected_product_id,
                $expected_plan,
                (string) ($context['currency'] ?? '')
            )
        ) {
            return false;
        }
        $remote_subscription = $this->getApi()->getSubscription(
            (string) ($context['remote_subscription_id'] ?? '')
        );

        if (
            is_wp_error($remote_subscription)
            || ! $this->paddlePlanSwitchRemoteSubscriptionMatches(
                (array) $remote_subscription,
                (string) ($context['remote_subscription_id'] ?? ''),
                (string) ($context['remote_customer_id'] ?? ''),
                (string) ($context['currency'] ?? ''),
                $expected_price_id,
                $expected_quantity,
                (array) $expected_price
            )
            || ! hash_equals(
                (string) strtotime($expected_next_billed_at),
                (string) strtotime((string) ($remote_subscription['next_billed_at'] ?? ''))
            )
        ) {
            return false;
        }

        $target_price = $this->getApi()->getPrice(
            (string) ($context['target_price_id'] ?? '')
        );
        if (
            is_wp_error($target_price)
            || ! $this->paddlePlanSwitchTargetPriceMatchesContract(
                (array) $target_price,
                (string) ($context['target_price_id'] ?? ''),
                (string) ($context['target_product_id'] ?? ''),
                $contract
            )
        ) {
            return false;
        }

        $charge_contract = $this->buildPaddlePlanSwitchChargePriceContract(
            $order,
            $context
        );
        $charge_fingerprint = ! empty($charge_contract)
            ? hash('sha256', (string) wp_json_encode($charge_contract))
            : '';
        $charge_price = $this->getApi()->getPrice(
            (string) ($context['charge_price_id'] ?? '')
        );

        return '' !== $charge_fingerprint
            && ! is_wp_error($charge_price)
            && $this->paddlePlanSwitchChargePriceMatches(
                (array) $charge_price,
                (string) ($context['charge_price_id'] ?? ''),
                $charge_fingerprint,
                $charge_contract
            );
    }

    /**
     * Build the exact immutable one-time price contract for a switch order.
     *
     * @param \WC_Order $order   Plan-switch order.
     * @param array     $context Authenticated provider context.
     * @return array Exact price contract, or an empty array when invalid.
     */
    private function buildPaddlePlanSwitchChargePriceContract(
        \WC_Order $order,
        array $context
    ): array {
        $product_id = (int) ($context['target_product_id_local'] ?? 0);
        $remote_product_id = (string) ($context['target_product_id'] ?? '');
        $currency = strtoupper((string) ($context['currency'] ?? ''));
        $amount = $this->formatAmountForPaddle((string) $order->get_total(), $currency);

        if (
            $product_id <= 0
            || 1 !== preg_match('/^pro_[A-Za-z0-9_-]+$/D', $remote_product_id)
            || 1 !== preg_match('/^[A-Z]{3}$/D', $currency)
            || 1 !== preg_match('/^[1-9][0-9]*$/D', $amount)
        ) {
            return [];
        }

        return [
            'version'           => self::PADDLE_PLAN_SWITCH_CHARGE_PRICE_CONTRACT_VERSION,
            'kind'              => 'plan_switch_charge',
            'environment'       => $this->getPaddleEnvironment(),
            'site_url'          => arraysubs_get_site_identity_key(),
            'wc_product_id'     => $product_id,
            'remote_product_id' => $remote_product_id,
            'amount'            => $amount,
            'currency'          => $currency,
            'quantity'          => 1,
            'tax_mode'          => self::PADDLE_PLAN_SWITCH_CHARGE_TAX_MODE,
        ];
    }

    /**
     * Resolve the Paddle price for a plan switch's target terms.
     *
     * @param int   $subscription_id Subscription post ID.
     * @param array $context         Switch context.
     * @return string|\WP_Error
     */
    private function resolvePaddleSwitchTargetPrice(int $subscription_id, array $context)
    {
        $new_plan   = is_array($context['new_plan'] ?? null) ? $context['new_plan'] : [];
        $product_id = (int) ($new_plan['variation_id'] ?? 0) > 0
            ? (int) $new_plan['variation_id']
            : (int) ($context['new_product_id'] ?? 0);
        $product    = $product_id > 0 ? wc_get_product($product_id) : null;

        if (! $product instanceof \WC_Product) {
            return new \WP_Error(
                'paddle_plan_switch_target_missing',
                __('The plan being switched to could not be found.', 'arraysubs')
            );
        }

        $amount   = (float) ($new_plan['price'] ?? 0);
        $period   = sanitize_key((string) ($new_plan['billing_period'] ?? ''));
        $interval = (int) ($new_plan['billing_interval'] ?? 0);

        if ($amount <= 0 || ! in_array($period, ['day', 'week', 'month', 'year'], true) || $interval <= 0) {
            return new \WP_Error(
                'paddle_plan_switch_target_invalid',
                __('The target plan does not have complete billing terms.', 'arraysubs')
            );
        }

        return $this->resolvePaddleRecurringPriceForTerms(
            $product,
            $subscription_id,
            $amount,
            $period,
            $interval,
            strtoupper((string) ($context['currency'] ?? get_woocommerce_currency()))
        );
    }

    /**
     * Get or create a Paddle recurring price for explicit terms.
     *
     * Reuses the dynamic-price resolver so the price is fingerprinted, cached and
     * validated exactly like a checkout price, including its tax mode and the
     * WooCommerce rate it was built for.
     *
     * @param \WC_Product $product         Product the price belongs to.
     * @param int         $subscription_id Subscription post ID (for tax location).
     * @param float       $amount          Per-unit recurring amount, before tax handling.
     * @param string      $period          day|week|month|year.
     * @param int         $interval        Billing interval.
     * @param string      $currency        Currency code.
     * @return string|\WP_Error
     */
    private function resolvePaddleRecurringPriceForTerms(
        \WC_Product $product,
        int $subscription_id,
        float $amount,
        string $period,
        int $interval,
        string $currency
    ) {
        $tax = PaddleTaxResolver::resolveInclusiveAmount(
            $product,
            $amount,
            $this->getPaddleSubscriptionTaxLocation($subscription_id)
        );

        $gross = wc_format_decimal((string) $tax['gross'], wc_get_price_decimals());

        $result = $this->getDynamicSubscriptionCheckoutPriceId(
            $product,
            $subscription_id,
            [
                'valid'         => true,
                'amount'        => $gross,
                'minor_amount'  => $this->formatAmountForPaddle($gross, $currency),
                'currency'      => $currency,
                'period'        => $period,
                'interval'      => $interval,
                // A switch never restarts a trial.
                'trial_length'  => 0,
                'trial_period'  => '',
                'tax_mode'      => PaddleTaxResolver::getTaxMode(),
                'tax_signature' => (string) $tax['signature'],
            ]
        );

        if (empty($result['success']) || '' === (string) ($result['price_id'] ?? '')) {
            return new \WP_Error(
                'paddle_price_resolution_failed',
                '' !== (string) ($result['message'] ?? '')
                    ? (string) $result['message']
                    : __('The Paddle price for the new amount could not be prepared.', 'arraysubs')
            );
        }

        return (string) $result['price_id'];
    }

    /**
     * Replace a Paddle subscription's items and verify the result.
     *
     * @param string $remote_subscription_id Paddle subscription ID.
     * @param string $price_id               Target Paddle price ID.
     * @param int    $quantity               Target quantity.
     * @param string $proration_mode         Paddle proration_billing_mode.
     * @return true|\WP_Error
     */
    private function patchPaddleSubscriptionItems(
        string $remote_subscription_id,
        string $price_id,
        int $quantity,
        string $proration_mode
    ) {
        $result = $this->getApi()->updateSubscription($remote_subscription_id, [
            'items' => [
                [
                    'price_id' => $price_id,
                    'quantity' => $quantity,
                ],
            ],
            'proration_billing_mode' => $proration_mode,
            // A price change must never take a payment that then fails and leaves
            // the subscription half-changed.
            'on_payment_failure'     => 'prevent_change',
        ]);

        if (is_wp_error($result)) {
            return new \WP_Error(
                'paddle_subscription_update_failed',
                sprintf(
                    /* translators: %s: reason reported by Paddle */
                    __('Paddle did not accept the plan change: %s', 'arraysubs'),
                    $result->get_error_message()
                )
            );
        }

        // Verify against Paddle's own state rather than the response body: this
        // is the last checkpoint before an irreversible local change.
        $confirmed = $this->getApi()->getSubscription($remote_subscription_id);

        if (is_wp_error($confirmed)) {
            return new \WP_Error(
                'paddle_subscription_update_unverified',
                __('Paddle accepted the plan change but it could not be confirmed, so nothing was changed locally.', 'arraysubs')
            );
        }

        foreach ((array) ($confirmed['items'] ?? []) as $item) {
            if (is_array($item) && hash_equals($price_id, (string) ($item['price']['id'] ?? ''))) {
                return true;
            }
        }

        return new \WP_Error(
            'paddle_subscription_update_mismatch',
            __('Paddle does not show the new plan on this subscription, so nothing was changed locally.', 'arraysubs')
        );
    }

    /**
     * Resolve an existing ArraySubs-owned Paddle product without creating one.
     *
     * Product edits may make the current recurring price binding stale, but
     * the product identity binding remains immutable. That lets an existing
     * subscription authenticate its frozen source price without mistaking a
     * newly edited catalogue price for the original agreement.
     *
     * @param int $product_id Frozen source WooCommerce product ID.
     * @return string Verified Paddle product ID, or an empty string.
     */
    private function getVerifiedPaddlePlanSwitchSourceProductId(int $product_id): string
    {
        $product = $product_id > 0 ? wc_get_product($product_id) : null;
        if (! $product instanceof \WC_Product) {
            return '';
        }

        $product->read_meta_data(true);
        $environment = $this->getPaddleEnvironment();
        $fingerprint = hash(
            'sha256',
            (string) wp_json_encode([
                'version'       => 1,
                'environment'   => $environment,
                'site_url'      => arraysubs_get_site_identity_key(),
                'wc_product_id' => $product_id,
            ])
        );
        $binding = $product->get_meta(
            PaddleProductSync::productBindingMetaKey($environment),
            true
        );
        $binding = is_array($binding) ? $binding : [];
        $remote_product_id = trim((string) ($binding['product_id'] ?? ''));
        if (
            'ready' !== (string) ($binding['state'] ?? '')
            || ! hash_equals($environment, (string) ($binding['environment'] ?? ''))
            || ! hash_equals($fingerprint, (string) ($binding['fingerprint'] ?? ''))
            || '' !== (string) ($binding['owner_token'] ?? '')
            || 1 !== preg_match('/^pro_[A-Za-z0-9_-]+$/D', $remote_product_id)
        ) {
            return '';
        }

        $remote_product = $this->getApi()->getProduct($remote_product_id);
        $custom_data = is_array($remote_product['custom_data'] ?? null)
            ? $remote_product['custom_data']
            : [];

        return ! is_wp_error($remote_product)
            && is_array($remote_product)
            && hash_equals($remote_product_id, (string) ($remote_product['id'] ?? ''))
            && in_array(
                sanitize_key((string) ($remote_product['status'] ?? '')),
                ['active', 'archived'],
                true
            )
            && hash_equals(
                $fingerprint,
                (string) ($custom_data['arraysubs_product_fingerprint'] ?? '')
            )
                ? $remote_product_id
                : '';
    }

    /**
     * Validate a synced recurring price against the frozen target contract.
     *
     * Existing subscribers do not receive a target product's signup trial, so
     * trial-bearing catalogue prices are rejected rather than changing the
     * provider schedule unexpectedly during a paid switch.
     *
     * @param array  $price             Paddle price object.
     * @param string $price_id          Expected price ID.
     * @param string $remote_product_id Expected Paddle product ID.
     * @param array  $contract          Signed core switch contract.
     * @return bool
     */
    private function paddlePlanSwitchTargetPriceMatchesContract(
        array $price,
        string $price_id,
        string $remote_product_id,
        array $contract
    ): bool {
        return 'active' === sanitize_key((string) ($price['status'] ?? ''))
            && $this->paddlePlanSwitchRecoveryTargetPriceMatchesContract(
                $price,
                $price_id,
                $remote_product_id,
                $contract
            );
    }

    /**
     * Validate an immutable target price while classifying recovery state.
     *
     * Archived prices cannot be used for a new checkout or subscription
     * mutation, but they remain authoritative evidence for determining whether
     * an already charged switch left Paddle on the source or target agreement.
     * The active-only wrapper above remains mandatory for every mutation path.
     *
     * @param array  $price             Paddle price object.
     * @param string $price_id          Expected price ID.
     * @param string $remote_product_id Expected Paddle product ID.
     * @param array  $contract          Signed core switch contract.
     * @return bool
     */
    private function paddlePlanSwitchRecoveryTargetPriceMatchesContract(
        array $price,
        string $price_id,
        string $remote_product_id,
        array $contract
    ): bool {
        $new_plan = is_array($contract['new_plan'] ?? null) ? $contract['new_plan'] : [];
        $currency = strtoupper((string) ($contract['currency'] ?? ''));

        return $this->paddlePlanSwitchRecurringPriceMatchesPlan(
            $price,
            $price_id,
            $remote_product_id,
            $new_plan,
            $currency
        )
            && null === ($price['trial_period'] ?? null);
    }

    /**
     * Resolve a selection-specific recurring target price without a new trial.
     *
     * Product catalogue prices may legitimately carry a signup trial. Existing
     * subscribers must not receive that trial when switching, so the existing
     * hardened dynamic-price resolver creates/reconciles the exact frozen
     * recurring contract with trial length zero when the catalogue price is
     * not suitable.
     *
     * @param \WC_Product $product           Target product.
     * @param string      $remote_product_id Verified Paddle product ID.
     * @param array       $contract          Signed core switch contract.
     * @return array{success: bool, price_id: string}
     */
    private function getPaddlePlanSwitchTargetRecurringPriceId(
        \WC_Product $product,
        string $remote_product_id,
        array $contract
    ): array {
        $new_plan = is_array($contract['new_plan'] ?? null) ? $contract['new_plan'] : [];
        $currency = strtoupper((string) ($contract['currency'] ?? ''));
        $contract_data = [
            'version'       => 1,
            'environment'   => $this->getPaddleEnvironment(),
            'wc_product_id' => (int) $product->get_id(),
            'amount'        => $this->formatAmountForPaddle(
                (string) ($new_plan['price'] ?? ''),
                $currency
            ),
            'currency'      => $currency,
            'period'        => sanitize_key((string) ($new_plan['billing_period'] ?? '')),
            'interval'      => (int) ($new_plan['billing_interval'] ?? 0),
            'trial_length'  => 0,
            'trial_period'  => '',
            'product_id'    => $remote_product_id,
        ];

        if (
            $contract_data['wc_product_id'] <= 0
            || 1 !== preg_match('/^[1-9][0-9]*$/D', $contract_data['amount'])
            || 1 !== preg_match('/^[A-Z]{3}$/D', $contract_data['currency'])
            || ! in_array($contract_data['period'], ['day', 'week', 'month', 'year'], true)
            || $contract_data['interval'] <= 0
            || 1 !== preg_match('/^pro_[A-Za-z0-9_-]+$/D', $remote_product_id)
        ) {
            return ['success' => false, 'price_id' => ''];
        }

        $result = $this->withPaddleRecurringPriceLock(
            $this->getPaddleEnvironment(),
            (int) $product->get_id(),
            function () use ($product, $remote_product_id, $contract_data) {
                $fresh_product = wc_get_product($product->get_id());
                if (! $fresh_product instanceof \WC_Product) {
                    return [];
                }

                $fresh_product->read_meta_data(true);
                $resolved_product_id = $this->resolvePaddleProductIdUnderLock($fresh_product);
                if (! hash_equals($remote_product_id, $resolved_product_id)) {
                    return [];
                }

                $fingerprint = hash('sha256', (string) wp_json_encode($contract_data));

                return $this->resolveDynamicPaddlePriceUnderLock(
                    $fresh_product,
                    $remote_product_id,
                    $fingerprint,
                    $contract_data
                );
            }
        );

        $price_id = is_array($result) ? (string) ($result['price_id'] ?? '') : '';
        if (
            is_wp_error($result)
            || empty($result['success'])
            || 1 !== preg_match('/^pri_[A-Za-z0-9_-]+$/D', $price_id)
        ) {
            return ['success' => false, 'price_id' => ''];
        }

        $price = $this->getApi()->getPrice($price_id);

        return ! is_wp_error($price)
            && $this->paddlePlanSwitchTargetPriceMatchesContract(
                (array) $price,
                $price_id,
                $remote_product_id,
                $contract
            )
                ? ['success' => true, 'price_id' => $price_id]
                : ['success' => false, 'price_id' => ''];
    }

    /**
     * Get or create an exact one-time price for a plan-switch balance.
     *
     * @param \WC_Product $product             Target subscription product.
     * @param string      $paddle_product_id   Verified Paddle product ID.
     * @param string      $minor_amount        Exact order amount in minor units.
     * @param string      $currency            Currency code.
     * @return array{success: bool, price_id: string, message: string}
     */
    private function getPaddlePlanSwitchChargePriceId(
        \WC_Product $product,
        string $paddle_product_id,
        string $minor_amount,
        string $currency
    ): array {
        $contract = [
            'version'           => self::PADDLE_PLAN_SWITCH_CHARGE_PRICE_CONTRACT_VERSION,
            'kind'              => 'plan_switch_charge',
            'environment'       => $this->getPaddleEnvironment(),
            'site_url'          => arraysubs_get_site_identity_key(),
            'wc_product_id'     => (int) $product->get_id(),
            'remote_product_id' => $paddle_product_id,
            'amount'            => $minor_amount,
            'currency'          => $currency,
            'quantity'          => 1,
            'tax_mode'          => self::PADDLE_PLAN_SWITCH_CHARGE_TAX_MODE,
        ];
        $fingerprint = hash('sha256', (string) wp_json_encode($contract));

        $result = $this->withPaddleRecurringPriceLock(
            $this->getPaddleEnvironment(),
            (int) $product->get_id(),
            function () use ($product, $contract, $fingerprint) {
                return $this->resolvePaddlePlanSwitchChargePriceUnderLock(
                    $product,
                    $contract,
                    $fingerprint
                );
            }
        );

        if (is_wp_error($result) || ! is_array($result) || empty($result['success'])) {
            return [
                'success'  => false,
                'price_id' => '',
                'message'  => __('The Paddle plan-switch price could not be resolved safely.', 'arraysubs'),
            ];
        }

        return $result;
    }

    /**
     * Resolve a fingerprinted one-time plan-switch price under its product lock.
     *
     * @param \WC_Product $product     Target product.
     * @param array       $contract    Exact price contract.
     * @param string      $fingerprint Contract fingerprint.
     * @return array{success: bool, price_id: string, message: string}
     */
    private function resolvePaddlePlanSwitchChargePriceUnderLock(
        \WC_Product $product,
        array $contract,
        string $fingerprint
    ): array {
        $product = wc_get_product($product->get_id());
        if (! $product instanceof \WC_Product) {
            return ['success' => false, 'price_id' => '', 'message' => ''];
        }

        $product->read_meta_data(true);
        $cache = $product->get_meta(self::META_PADDLE_PLAN_SWITCH_PRICE_CACHE, true);
        $cache = is_array($cache) ? $cache : [];
        $entry = is_array($cache[$fingerprint] ?? null) ? $cache[$fingerprint] : [];
        $cached_price_id = trim((string) ($entry['price_id'] ?? ''));

        if (
            'ready' === (string) ($entry['state'] ?? '')
            && hash_equals($fingerprint, (string) ($entry['fingerprint'] ?? ''))
            && $contract === (array) ($entry['contract'] ?? [])
            && 1 === preg_match('/^pri_[A-Za-z0-9_-]+$/D', $cached_price_id)
        ) {
            $remote = $this->getApi()->getPrice($cached_price_id);
            if (
                is_wp_error($remote)
                || ! $this->paddlePlanSwitchChargePriceMatches(
                    (array) $remote,
                    $cached_price_id,
                    $fingerprint,
                    $contract
                )
            ) {
                return ['success' => false, 'price_id' => '', 'message' => ''];
            }

            return ['success' => true, 'price_id' => $cached_price_id, 'message' => ''];
        }

        $prices = $this->getApi()->listAllPrices([
            'product_id' => (string) $contract['remote_product_id'],
            'status'     => 'active',
        ]);
        if (is_wp_error($prices)) {
            return ['success' => false, 'price_id' => '', 'message' => ''];
        }

        $matches = [];
        foreach ((array) $prices as $price) {
            if (
                is_array($price)
                && $this->paddlePlanSwitchChargePriceMatches(
                    $price,
                    (string) ($price['id'] ?? ''),
                    $fingerprint,
                    $contract
                )
            ) {
                $matches[] = (string) $price['id'];
            }
        }
        $matches = array_values(array_unique($matches));

        if (1 === count($matches)) {
            $cache[$fingerprint] = [
                'state'       => 'ready',
                'fingerprint' => $fingerprint,
                'contract'    => $contract,
                'price_id'    => $matches[0],
                'owner_token' => '',
            ];

            return $this->persistPaddlePlanSwitchPriceCache($product, $cache, $fingerprint, 'ready')
                ? ['success' => true, 'price_id' => $matches[0], 'message' => '']
                : ['success' => false, 'price_id' => '', 'message' => ''];
        }

        if (! empty($matches)) {
            return ['success' => false, 'price_id' => '', 'message' => ''];
        }

        if ('creating' === (string) ($entry['state'] ?? '')) {
            // A transport failure may mean Paddle accepted the POST but its
            // response was lost. Paddle provides no idempotency key for price
            // creation and does not document a catalogue-consistency window,
            // so absence from a later list response is not sufficient proof
            // that a second POST is safe. Keep the exact reservation and fail
            // closed for operator reconciliation instead of risking duplicate
            // billable catalogue objects.
            return ['success' => false, 'price_id' => '', 'message' => ''];
        }

        $owner_token = wp_generate_uuid4();
        $cache[$fingerprint] = [
            'state'       => 'creating',
            'fingerprint' => $fingerprint,
            'contract'    => $contract,
            'price_id'    => '',
            'owner_token' => $owner_token,
        ];
        if (! $this->persistPaddlePlanSwitchPriceCache(
            $product,
            $cache,
            $fingerprint,
            'creating',
            $owner_token
        )) {
            return ['success' => false, 'price_id' => '', 'message' => ''];
        }

        $created = $this->getApi()->createPrice([
            'product_id'    => (string) $contract['remote_product_id'],
            'description'   => sprintf(
                /* translators: %s: target subscription product name. */
                __('%s — one-time plan-switch balance', 'arraysubs'),
                $product->get_name()
            ),
            'billing_cycle' => null,
            'trial_period'  => null,
            'tax_mode'      => (string) $contract['tax_mode'],
            'unit_price'    => [
                'amount'        => (string) $contract['amount'],
                'currency_code' => (string) $contract['currency'],
            ],
            'quantity'      => [
                'minimum' => 1,
                'maximum' => 1,
            ],
            'custom_data'   => [
                'arraysubs_plan_switch_price_fingerprint' => $fingerprint,
            ],
        ]);

        if (is_wp_error($created)) {
            $error_data = $created->get_error_data();
            $status_code = is_array($error_data) ? (int) ($error_data['status_code'] ?? 0) : 0;
            if ($this->isDefinitivePaddleCreateFailure($status_code)) {
                unset($cache[$fingerprint]);
                $this->persistPaddlePlanSwitchPriceCache($product, $cache, $fingerprint, 'absent');
            }

            return ['success' => false, 'price_id' => '', 'message' => ''];
        }

        $price_id = (string) ($created['id'] ?? '');
        if (! $this->paddlePlanSwitchChargePriceMatches(
            (array) $created,
            $price_id,
            $fingerprint,
            $contract
        )) {
            return ['success' => false, 'price_id' => '', 'message' => ''];
        }

        $cache[$fingerprint] = [
            'state'       => 'ready',
            'fingerprint' => $fingerprint,
            'contract'    => $contract,
            'price_id'    => $price_id,
            'owner_token' => '',
        ];

        return $this->persistPaddlePlanSwitchPriceCache($product, $cache, $fingerprint, 'ready')
            ? ['success' => true, 'price_id' => $price_id, 'message' => '']
            : ['success' => false, 'price_id' => '', 'message' => ''];
    }

    /**
     * Validate every immutable field of a plan-switch one-time price.
     *
     * @param array  $price       Paddle price.
     * @param string $price_id    Expected price ID.
     * @param string $fingerprint Contract fingerprint.
     * @param array  $contract    Exact price contract.
     * @return bool
     */
    private function paddlePlanSwitchChargePriceMatches(
        array $price,
        string $price_id,
        string $fingerprint,
        array $contract
    ): bool {
        $unit_price = is_array($price['unit_price'] ?? null) ? $price['unit_price'] : [];
        $quantity = is_array($price['quantity'] ?? null) ? $price['quantity'] : [];
        $custom_data = is_array($price['custom_data'] ?? null) ? $price['custom_data'] : [];

        return 1 === preg_match('/^pri_[A-Za-z0-9_-]+$/D', $price_id)
            && hash_equals($price_id, (string) ($price['id'] ?? ''))
            && hash_equals((string) $contract['remote_product_id'], (string) ($price['product_id'] ?? ''))
            && 'active' === sanitize_key((string) ($price['status'] ?? ''))
            && null === ($price['billing_cycle'] ?? null)
            && null === ($price['trial_period'] ?? null)
            && hash_equals(
                (string) $contract['tax_mode'],
                sanitize_key((string) ($price['tax_mode'] ?? ''))
            )
            && hash_equals((string) $contract['amount'], (string) ($unit_price['amount'] ?? ''))
            && hash_equals(
                (string) $contract['currency'],
                strtoupper((string) ($unit_price['currency_code'] ?? ''))
            )
            && 1 === $this->getStrictPositiveInteger($quantity['minimum'] ?? null)
            && 1 === $this->getStrictPositiveInteger($quantity['maximum'] ?? null)
            && hash_equals(
                $fingerprint,
                (string) ($custom_data['arraysubs_plan_switch_price_fingerprint'] ?? '')
            );
    }

    /**
     * Persist and verify one plan-switch price-cache transition.
     *
     * @param \WC_Product $product        Product under its shared lock.
     * @param array       $cache          Complete cache.
     * @param string      $fingerprint    Entry fingerprint.
     * @param string      $expected_state Expected state, or absent.
     * @param string      $owner_token    Optional reservation owner.
     * @return bool
     */
    private function persistPaddlePlanSwitchPriceCache(
        \WC_Product $product,
        array $cache,
        string $fingerprint,
        string $expected_state,
        string $owner_token = ''
    ): bool {
        $product->update_meta_data(self::META_PADDLE_PLAN_SWITCH_PRICE_CACHE, $cache);
        $product->save_meta_data();
        $product->read_meta_data(true);
        $stored = $product->get_meta(self::META_PADDLE_PLAN_SWITCH_PRICE_CACHE, true);
        if (! is_array($stored)) {
            return false;
        }

        if ('absent' === $expected_state) {
            return ! isset($stored[$fingerprint]);
        }

        $entry = is_array($stored[$fingerprint] ?? null) ? $stored[$fingerprint] : [];

        return hash_equals($expected_state, (string) ($entry['state'] ?? ''))
            && (
                '' === $owner_token
                || hash_equals($owner_token, (string) ($entry['owner_token'] ?? ''))
            );
    }

    /**
     * Build a server-authenticated key for a frozen Paddle plan switch.
     *
     * @param int    $order_id        Order ID.
     * @param int    $subscription_id Subscription ID.
     * @param string $contract_hash   Frozen contract hash.
     * @return string
     */
    private function getPaddlePlanSwitchKey(
        int $order_id,
        int $subscription_id,
        string $contract_hash
    ): string {
        $secret = function_exists('wp_salt')
            ? wp_salt('auth')
            : (defined('AUTH_KEY') ? (string) AUTH_KEY : 'arraysubs-paddle-plan-switch');

        return hash_hmac(
            'sha256',
            implode('|', [arraysubs_get_site_identity_key(), $order_id, $subscription_id, $contract_hash]),
            $secret
        );
    }
}
