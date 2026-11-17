<?php

/**
 * Paddle Checkout Trait
 *
 * Split from PaddleGateway.php — verbatim method moves only, no logic changes.
 *
 * @package ArraySubs\Features\AutomaticPayments\Gateways\Paddle\Traits
 */

namespace ArraySubs\Features\AutomaticPayments\Gateways\Paddle\Traits;

defined('ABSPATH') || exit;

use ArraySubs\Features\AutomaticPayments\Services\ChargeAttemptGuard;
use ArraySubs\Features\PlanSwitching\Services\PlanManager;
use ArraySubs\Supports\Config;
use ArraySubs\Features\AutomaticPayments\Gateways\Paddle\PaddleTaxResolver;

trait PaddleCheckoutTrait
{
    /**
     * Enqueue Paddle.js and the classic checkout bridge.
     *
     * @return void
     */
    public function enqueueCheckoutAssets(): void
    {
        if (is_admin() || ! function_exists('is_checkout') || ! is_checkout()) {
            return;
        }

        if (! $this->is_available()) {
            return;
        }

        self::registerCheckoutScripts(['jquery']);
        wp_enqueue_script('arraysubspro-paddle-checkout');
        $this->addCheckoutScriptConfig();
    }

    /**
     * Register Paddle checkout frontend scripts.
     *
     * @param array $dependencies Additional dependencies for the shared checkout bridge.
     * @return void
     */
    public static function registerCheckoutScripts(array $dependencies = []): void
    {
        if (! wp_script_is('arraysubspro-paddle-js', 'registered')) {
            wp_register_script(
                'arraysubspro-paddle-js',
                'https://cdn.paddle.com/paddle/v2/paddle.js',
                [],
                null,
                true
            );
        }

        if (wp_script_is('arraysubspro-paddle-checkout', 'registered')) {
            return;
        }

        $asset_file = Config::get('plugin.public_path') . 'build/paddle-checkout.asset.php';
        $asset      = file_exists($asset_file)
            ? include $asset_file
            : ['dependencies' => [], 'version' => ARRAYSUBS_VERSION];

        wp_register_script(
            'arraysubspro-paddle-checkout',
            Config::get('plugin.public_url') . 'build/paddle-checkout.js',
            array_values(array_unique(array_merge(
                $asset['dependencies'] ?? [],
                $dependencies,
                ['arraysubspro-paddle-js']
            ))),
            $asset['version'] ?? ARRAYSUBS_VERSION,
            true
        );
    }

    /**
     * Add checkout defaults used when Paddle auto-opens a payment link.
     *
     * @return void
     */
    private function addCheckoutScriptConfig(): void
    {
        $config = [
            'clientToken' => $this->get_option('client_token', ''),
            'environment' => $this->isTestMode() ? 'sandbox' : 'production',
            'settings'    => [
                'displayMode' => 'overlay',
                'variant'     => 'multi-page',
            ],
            'messages'    => $this->getCheckoutMessages(),
        ];

        $order_pay_checkout = $this->getVerifiedOrderPayCheckoutData();
        if (! empty($order_pay_checkout)) {
            $config['orderPayCheckout'] = $order_pay_checkout;
        }

        wp_add_inline_script(
            'arraysubspro-paddle-checkout',
            'window.ArraySubsPaddleConfig = ' . wp_json_encode($config) . ';' .
                'window.ArraySubsProPaddleConfig = window.ArraySubsPaddleConfig;',
            'before'
        );
    }

    /**
     * Build the order-pay bootstrap only from an authenticated local and
     * provider checkout relationship.
     *
     * The transaction ID is intentionally never inferred from the URL. The
     * logged-in customer, WooCommerce order key, signed plan-switch contract,
     * committed item set, and current Paddle transaction must all agree before
     * Paddle.js receives anything it can open.
     *
     * @return array Empty when this request is not an authorized Paddle order-pay request.
     */
    private function getVerifiedOrderPayCheckoutData(): array
    {
        if (
            ! function_exists('is_checkout_pay_page')
            || ! is_checkout_pay_page()
            || ! is_user_logged_in()
        ) {
            return [];
        }

        $order_id = absint(get_query_var('order-pay'));
        $order = $order_id > 0 ? $this->reloadOrder($order_id) : null;
        $request_key = isset($_GET['key'])
            ? wc_clean(wp_unslash((string) $_GET['key']))
            : '';

        if (
            ! $order instanceof \WC_Order
            || $this->id !== $order->get_payment_method()
            || ! $this->isPaddlePlanSwitchOrder($order)
            || ! $order->needs_payment()
            || (int) $order->get_customer_id() <= 0
            || (int) $order->get_customer_id() !== get_current_user_id()
            || '' === $request_key
            || ! hash_equals((string) $order->get_order_key(), $request_key)
        ) {
            return [];
        }

        $payment_guard = PlanManager::validateProrationOrderForPayment(
            $order,
            $this->id
        );
        if (is_wp_error($payment_guard)) {
            return [];
        }

        $context = $this->getPaddlePlanSwitchContext($order, false);
        $transaction_id = trim((string) $order->get_meta('_paddle_transaction_id', true));
        if (
            empty($context['valid'])
            || ! $this->paddlePlanSwitchProviderContextIsCurrent($order, $context)
            || 1 !== preg_match('/^txn_[A-Za-z0-9_-]+$/D', $transaction_id)
        ) {
            return [];
        }

        $items = [
            [
                'priceId'  => (string) $context['charge_price_id'],
                'quantity' => 1,
            ],
        ];
        $transaction = $this->getApi()->getTransaction($transaction_id);
        if (
            is_wp_error($transaction)
            || ! is_array($transaction)
            || ! $this->recoverableCheckoutTransactionMatches(
                $transaction,
                $order,
                $items,
                0
            )
        ) {
            return [];
        }

        return $this->buildCheckoutData($order, $items, 0, $transaction_id);
    }

    /**
     * Checkout-facing Paddle messages shared by classic and block checkout.
     *
     * @return array<string, string>
     */
    private function getCheckoutMessages(): array
    {
        return [
            'closed'     => __('Payment is not completed. Please complete the Paddle checkout to finish your order.', 'arraysubs'),
            'failed'     => __('Paddle checkout could not be opened. Please try again.', 'arraysubs'),
            'opening'    => __('Opening secure Paddle checkout…', 'arraysubs'),
            'processing' => __('Your Paddle transaction is being processed. This usually takes a few seconds. We will update the order automatically as soon as Paddle confirms the payment.', 'arraysubs'),
        ];
    }

    /**
     * Process a subscription order payment via Paddle.
     *
     * Returns Paddle.js checkout params for the frontend to open the overlay.
     *
     * @param \WC_Order $order The WooCommerce order.
     * @return array{result: string, redirect: string}
     */
    protected function processSubscriptionPayment(\WC_Order $order): array
    {
        return $this->prepareCheckoutPayment($order);
    }

    /**
     * Process a standard (non-subscription) order payment via Paddle.
     *
     * @param \WC_Order $order The WooCommerce order.
     * @return array{result: string, redirect: string}
     */
    protected function processStandardPayment(\WC_Order $order): array
    {
        return $this->prepareCheckoutPayment($order);
    }

    /**
     * Prepare checkout data shared by classic and block checkout.
     *
     * @param \WC_Order $order The WooCommerce order.
     * @return array
     */
    public function prepareCheckoutPayment(\WC_Order $order): array
    {
        $fresh_order = $this->reloadOrder($order->get_id());
        if (! $fresh_order instanceof \WC_Order) {
            return ['result' => 'failure', 'redirect' => ''];
        }

        if ($this->isPaddlePlanSwitchOrder($fresh_order)) {
            return $this->preparePaddlePlanSwitchCheckoutPayment($fresh_order);
        }

        if (! ChargeAttemptGuard::acquireChargeLock($order)) {
            wc_add_notice(__('Paddle checkout setup is already in progress. Please wait and try again.', 'arraysubs'), 'notice');
            return ['result' => 'failure', 'redirect' => ''];
        }

        try {
            $fresh_order = $this->reloadOrder($order->get_id());
            if (! $fresh_order instanceof \WC_Order) {
                return ['result' => 'failure', 'redirect' => ''];
            }

            return $this->prepareCheckoutPaymentUnderLock($fresh_order);
        } finally {
            ChargeAttemptGuard::releaseChargeLock($order);
        }
    }

    /**
     * Prepare Paddle checkout under the per-order setup mutex.
     *
     * @param \WC_Order $order Fresh checkout order.
     * @return array
     */
    private function prepareCheckoutPaymentUnderLock(\WC_Order $order): array
    {
        $this->getApi()->clearLastError();
        $plan_switch_context = $this->getPaddlePlanSwitchContext($order, true);
        $is_plan_switch      = $this->isPaddlePlanSwitchOrder($order);

        if ($is_plan_switch && empty($plan_switch_context['valid'])) {
            wc_add_notice(
                __('This Paddle plan-switch payment could not be verified. Please refresh and try again.', 'arraysubs'),
                'error'
            );
            return ['result' => 'failure', 'redirect' => ''];
        }

        if (
            $is_plan_switch
            && ! $this->refreshPaddlePlanSwitchCheckoutLocks(
                (int) ($plan_switch_context['subscription_id'] ?? 0),
                $order->get_id()
            )
        ) {
            wc_add_notice(
                __('Paddle checkout setup lost its lifecycle lock. Please refresh and try again.', 'arraysubs'),
                'error'
            );

            return ['result' => 'failure', 'redirect' => ''];
        }

        $subscription_id = 0;
        if (! $is_plan_switch) {
            $billing_context = $this->getPaddleCheckoutCompositeContext(
                $order,
                $order->get_items('line_item')
            );
            $subscription_ids = ! empty($billing_context['valid'])
                ? (array) ($billing_context['billing_owners'] ?? [])
                : [];
            $subscription_id  = 1 === count($subscription_ids) ? (int) $subscription_ids[0] : 0;

            if ($this->isSubscriptionOrder($order) && $subscription_id <= 0) {
                wc_add_notice(__('A single billable subscription could not be verified for this order.', 'arraysubs'), 'error');
                return ['result' => 'failure', 'redirect' => ''];
            }
        }

        $items_result = $this->buildCheckoutItems($order, $plan_switch_context);

        if (! $items_result['success']) {
            $api_error = $this->getApi()->getLastError();
            $message = $api_error instanceof \WP_Error && $this->isPaddleAuthenticationError($api_error)
                ? $this->getCheckoutSetupFailureMessage($api_error)
                : sprintf(
                    /* translators: %s: error message */
                    __('Paddle checkout setup failed: %s', 'arraysubs'),
                    $items_result['message']
                );

            wc_add_notice(
                $message,
                'error'
            );
            return ['result' => 'failure', 'redirect' => ''];
        }

        $items_hash        = $this->getPaddleItemsHash($items_result['items']);
        $stored_items_hash = (string) $order->get_meta(
            self::META_PADDLE_CHECKOUT_ITEMS_HASH,
            true
        );

        if (
            '' === $items_hash
            || ('' !== $stored_items_hash && ! hash_equals($stored_items_hash, $items_hash))
        ) {
            wc_add_notice(__('The Paddle checkout items no longer match the committed order.', 'arraysubs'), 'error');
            return ['result' => 'failure', 'redirect' => ''];
        }

        if ('' === $stored_items_hash) {
            $this->persistOrderGatewayMeta(
                $order,
                [self::META_PADDLE_CHECKOUT_ITEMS_HASH => $items_hash]
            );
            $order = $this->reloadOrder($order->get_id());

            if (
                ! $order instanceof \WC_Order
                || ! hash_equals(
                    $items_hash,
                    (string) $order->get_meta(self::META_PADDLE_CHECKOUT_ITEMS_HASH, true)
                )
            ) {
                wc_add_notice(__('The Paddle checkout items could not be committed safely.', 'arraysubs'), 'error');
                return ['result' => 'failure', 'redirect' => ''];
            }
        }

        $stored_transaction_id = (string) $order->get_meta('_paddle_transaction_id', true);
        if (1 === preg_match('/^txn_[A-Za-z0-9_-]+$/', $stored_transaction_id)) {
            $stored_transaction = $this->getApi()->getTransaction($stored_transaction_id);

            if (
                is_wp_error($stored_transaction)
                || ! $this->recoverableCheckoutTransactionMatches(
                    $stored_transaction,
                    $order,
                    $items_result['items'],
                    $subscription_id
                )
            ) {
                $message = is_wp_error($stored_transaction) && $this->isPaddleAuthenticationError($stored_transaction)
                    ? $this->getCheckoutSetupFailureMessage($stored_transaction)
                    : __('The existing Paddle checkout could not be verified. Please contact support before retrying.', 'arraysubs');
                wc_add_notice($message, 'error');
                return ['result' => 'failure', 'redirect' => ''];
            }

            if (
                $is_plan_switch
                && ! $this->refreshPaddlePlanSwitchCheckoutLocks(
                    (int) ($plan_switch_context['subscription_id'] ?? 0),
                    $order->get_id()
                )
            ) {
                wc_add_notice(
                    __('Paddle checkout setup lost its lifecycle lock. Please refresh and try again.', 'arraysubs'),
                    'error'
                );

                return ['result' => 'failure', 'redirect' => ''];
            }

            if (
                $is_plan_switch
                && ! $this->ensurePaddlePlanSwitchCheckoutExpiryScheduled(
                    $order,
                    $plan_switch_context,
                    $stored_transaction_id
                )
            ) {
                $closed = $this->closePaddlePlanSwitchCheckoutTransaction(
                    $order,
                    $plan_switch_context,
                    $stored_transaction_id
                );
                wc_add_notice(
                    $closed
                        ? __('The Paddle plan-switch checkout could not be protected from late payment. Please start the switch again.', 'arraysubs')
                        : __('The Paddle plan-switch checkout could not be protected or conclusively closed. Please contact support before starting another switch.', 'arraysubs'),
                    'error'
                );

                return ['result' => 'failure', 'redirect' => ''];
            }

            if (
                $subscription_id > 0
                && ! $this->persistCanonicalGatewayMeta(
                    $subscription_id,
                    [
                        '_payment_gateway'    => $this->id,
                        '_gateway_session_id' => $stored_transaction_id,
                        '_gateway_status'     => 'pending',
                    ]
                )
            ) {
                wc_add_notice(__('Paddle checkout setup could not be saved. Please try again.', 'arraysubs'), 'error');
                return ['result' => 'failure', 'redirect' => ''];
            }

            return [
                'result'      => 'success',
                'redirect'    => $is_plan_switch
                    ? $order->get_checkout_payment_url(false)
                    : '',
                'paddle_data' => $this->buildCheckoutData(
                    $order,
                    $items_result['items'],
                    $subscription_id,
                    $stored_transaction_id
                ),
            ];
        }

        // Paddle transaction creation has no provider idempotency key. Always
        // reconcile our immutable custom key before POST, and write a durable
        // marker before the call so a lost response can never cause a second
        // remote checkout object on the next request.
        $transaction = $this->findRecoverableCheckoutTransaction(
            $order,
            $items_result['items'],
            $subscription_id
        );

        if (is_wp_error($transaction)) {
            $message = $this->isPaddleAuthenticationError($transaction)
                ? $this->getCheckoutSetupFailureMessage($transaction)
                : $transaction->get_error_message();
            wc_add_notice($message, 'error');
            return ['result' => 'failure', 'redirect' => ''];
        }

        if (
            $is_plan_switch
            && ! $this->refreshPaddlePlanSwitchCheckoutLocks(
                (int) ($plan_switch_context['subscription_id'] ?? 0),
                $order->get_id()
            )
        ) {
            wc_add_notice(
                __('Paddle checkout setup lost its lifecycle lock. Please refresh and try again.', 'arraysubs'),
                'error'
            );

            return ['result' => 'failure', 'redirect' => ''];
        }

        if (empty($transaction)) {
            $creation_key        = $this->getCheckoutCreationKey($order->get_id(), $subscription_id);
            $stored_creation_key = (string) $order->get_meta(self::META_PADDLE_CHECKOUT_CREATION_KEY, true);

            if ('' !== $stored_creation_key) {
                wc_add_notice(
                    __('Paddle checkout creation is awaiting reconciliation. Please contact support before retrying.', 'arraysubs'),
                    'error'
                );
                return ['result' => 'failure', 'redirect' => ''];
            }

            $creation_at = gmdate('Y-m-d\TH:i:s\Z');
            $this->persistOrderGatewayMeta(
                $order,
                [
                    self::META_PADDLE_CHECKOUT_CREATION_KEY => $creation_key,
                    self::META_PADDLE_CHECKOUT_CREATION_AT  => $creation_at,
                ]
            );
            $order = $this->reloadOrder($order->get_id());

            if (
                ! $order instanceof \WC_Order
                || ! hash_equals(
                    $creation_key,
                    (string) $order->get_meta(self::META_PADDLE_CHECKOUT_CREATION_KEY, true)
                )
                || ! hash_equals(
                    $creation_at,
                    (string) $order->get_meta(self::META_PADDLE_CHECKOUT_CREATION_AT, true)
                )
            ) {
                wc_add_notice(__('Paddle checkout creation could not be recorded safely.', 'arraysubs'), 'error');
                return ['result' => 'failure', 'redirect' => ''];
            }

            $transaction = $this->createCheckoutTransaction($order, $items_result['items'], $subscription_id);

            if (
                $is_plan_switch
                && ! is_wp_error($transaction)
                && ! $this->refreshPaddlePlanSwitchCheckoutLocks(
                    (int) ($plan_switch_context['subscription_id'] ?? 0),
                    $order->get_id()
                )
            ) {
                wc_add_notice(
                    __('Paddle checkout was created but is awaiting safe reconciliation. Please refresh and try again.', 'arraysubs'),
                    'error'
                );

                return ['result' => 'failure', 'redirect' => ''];
            }

            if (is_wp_error($transaction)) {
                $error_data  = $transaction->get_error_data();
                $status_code = is_array($error_data) ? (int) ($error_data['status_code'] ?? 0) : 0;

                // Clear the reservation only for explicit provider rejections.
                // Request timeout/conflict/rate-limit statuses can follow an
                // accepted POST and therefore remain ambiguous.
                if ($this->isDefinitivePaddleCreateFailure($status_code)) {
                    $order->delete_meta_data(self::META_PADDLE_CHECKOUT_CREATION_KEY);
                    $order->delete_meta_data(self::META_PADDLE_CHECKOUT_CREATION_AT);
                    $order->save();
                }
            }
        }

        if (is_wp_error($transaction)) {
            $message = $this->getCheckoutSetupFailureMessage($transaction);

            $this->log('error', 'Paddle transaction creation failed: ' . $transaction->get_error_message());
            wc_add_notice($message, 'error');

            return ['result' => 'failure', 'redirect' => ''];
        }

        $transaction_id = $transaction['id'] ?? '';

        if (
            '' === $transaction_id
            || ! $this->recoverableCheckoutTransactionMatches(
                $transaction,
                $order,
                $items_result['items'],
                $subscription_id
            )
        ) {
            wc_add_notice(__('Paddle checkout setup failed: Paddle returned an invalid transaction.', 'arraysubs'), 'error');
            return ['result' => 'failure', 'redirect' => ''];
        }

        $this->persistOrderGatewayMeta($order, [
            '_arraysubs_paddle_checkout_mode' => 'paddle_js_transaction',
            '_paddle_transaction_id'          => $transaction_id,
        ]);
        $order = $this->reloadOrder($order->get_id());
        if (
            ! $order instanceof \WC_Order
            || ! $this->orderMatchesPaddleTransaction($order, $transaction_id)
            || ! hash_equals(
                'paddle_js_transaction',
                (string) $order->get_meta('_arraysubs_paddle_checkout_mode', true)
            )
        ) {
            wc_add_notice(__('Paddle checkout setup could not be recorded safely.', 'arraysubs'), 'error');
            return ['result' => 'failure', 'redirect' => ''];
        }

        if (
            $subscription_id > 0
            && ! $this->persistCanonicalGatewayMeta(
                $subscription_id,
                [
                    '_payment_gateway'    => $this->id,
                    '_gateway_session_id' => $transaction_id,
                    '_gateway_status'     => 'pending',
                ]
            )
        ) {
            wc_add_notice(__('Paddle checkout setup could not be saved. Please try again.', 'arraysubs'), 'error');
            return ['result' => 'failure', 'redirect' => ''];
        }

        $order->update_status('pending', __('Awaiting Paddle checkout completion.', 'arraysubs'));
        $order = $this->reloadOrder($order->get_id());
        if (
            ! $order instanceof \WC_Order
            || ! $order->has_status('pending')
            || ! $this->orderMatchesPaddleTransaction($order, $transaction_id)
        ) {
            wc_add_notice(__('Paddle checkout setup could not be finalized safely.', 'arraysubs'), 'error');
            return ['result' => 'failure', 'redirect' => ''];
        }

        if (
            $is_plan_switch
            && ! $this->ensurePaddlePlanSwitchCheckoutExpiryScheduled(
                $order,
                $plan_switch_context,
                $transaction_id
            )
        ) {
            $closed = $this->closePaddlePlanSwitchCheckoutTransaction(
                $order,
                $plan_switch_context,
                $transaction_id
            );
            wc_add_notice(
                $closed
                    ? __('The Paddle plan-switch checkout could not be protected from late payment. Please start the switch again.', 'arraysubs')
                    : __('The Paddle plan-switch checkout could not be protected or conclusively closed. Please contact support before starting another switch.', 'arraysubs'),
                'error'
            );

            return ['result' => 'failure', 'redirect' => ''];
        }

        $this->log('info', sprintf(
            'Paddle checkout prepared for order %d%s',
            $order->get_id(),
            $subscription_id > 0 ? sprintf(', subscription %d', $subscription_id) : ''
        ));

        return [
            'result'      => 'success',
            'redirect'    => $is_plan_switch
                ? $order->get_checkout_payment_url(false)
                : '',
            'paddle_data' => $this->buildCheckoutData($order, $items_result['items'], $subscription_id, $transaction_id),
        ];
    }

    /**
     * Reconcile a potentially response-lost Paddle checkout create.
     *
     * @param \WC_Order $order           Exact local order.
     * @param array     $items           Expected Paddle checkout items.
     * @param int       $subscription_id Subscription ID or zero.
     * @return array|\WP_Error Empty array means a first create is safe.
     */
    private function findRecoverableCheckoutTransaction(
        \WC_Order $order,
        array $items,
        int $subscription_id
    ) {
        $creation_key = trim((string) $order->get_meta(
            self::META_PADDLE_CHECKOUT_CREATION_KEY,
            true
        ));
        if ('' === $creation_key) {
            return [];
        }

        if (! hash_equals(
            $this->getCheckoutCreationKey($order->get_id(), $subscription_id),
            $creation_key
        )) {
            return new \WP_Error(
                'paddle_checkout_reconciliation_contract_invalid',
                __('The Paddle checkout reservation could not be authenticated.', 'arraysubs')
            );
        }

        $creation_at = trim((string) $order->get_meta(
            self::META_PADDLE_CHECKOUT_CREATION_AT,
            true
        ));
        $creation_timestamp = strtotime($creation_at);
        if (
            false === $creation_timestamp
            || $creation_timestamp > time() + MINUTE_IN_SECONDS
        ) {
            return new \WP_Error(
                'paddle_checkout_reconciliation_contract_invalid',
                __('The Paddle checkout reservation timestamp is invalid.', 'arraysubs')
            );
        }

        $params = [
            'status'          => 'draft,ready',
            'origin'          => 'api',
            'collection_mode' => 'automatic',
            'subscription_id' => 'null',
            'created_at[GTE]' => gmdate(
                'Y-m-d\TH:i:s\Z',
                max(0, $creation_timestamp - MINUTE_IN_SECONDS)
            ),
            'created_at[LTE]' => gmdate(
                'Y-m-d\TH:i:s\Z',
                $creation_timestamp + (2 * MINUTE_IN_SECONDS)
            ),
        ];
        if ($this->isPaddlePlanSwitchOrder($order)) {
            $context = $this->getPaddlePlanSwitchContext($order, false);
            $customer_id = ! empty($context['valid'])
                ? trim((string) ($context['remote_customer_id'] ?? ''))
                : '';
            if (1 !== preg_match('/^ctm_[A-Za-z0-9_-]+$/D', $customer_id)) {
                return new \WP_Error(
                    'paddle_checkout_reconciliation_contract_invalid',
                    __('The Paddle checkout customer could not be authenticated.', 'arraysubs')
                );
            }
            $params['customer_id'] = $customer_id;
        }

        $transactions = $this->getApi()->listAllTransactions($params);

        if (is_wp_error($transactions)) {
            return new \WP_Error(
                'paddle_checkout_reconciliation_unavailable',
                __('Paddle checkout safety reconciliation is unavailable. Please try again later.', 'arraysubs')
            );
        }

        $matches = [];
        foreach ((array) $transactions as $transaction) {
            if (
                is_array($transaction)
                && $this->recoverableCheckoutTransactionMatches(
                    $transaction,
                    $order,
                    $items,
                    $subscription_id
                )
            ) {
                $matches[] = $transaction;
            }
        }

        if (count($matches) > 1) {
            return new \WP_Error(
                'paddle_checkout_reconciliation_ambiguous',
                __('Multiple Paddle checkouts match this order. Please contact support.', 'arraysubs')
            );
        }

        return 1 === count($matches) ? $matches[0] : [];
    }

    /**
     * Match every immutable checkout field on a remote draft transaction.
     *
     * @param array     $transaction    Paddle transaction.
     * @param \WC_Order $order           Local order.
     * @param array     $items           Expected checkout items.
     * @param int       $subscription_id Subscription ID or zero.
     * @param string[]  $allowed_statuses Exact provider statuses allowed.
     * @return bool
     */
    private function recoverableCheckoutTransactionMatches(
        array $transaction,
        \WC_Order $order,
        array $items,
        int $subscription_id,
        array $allowed_statuses = ['draft', 'ready'],
        ?array $plan_switch_context = null
    ): bool {
        $is_plan_switch = $this->isPaddlePlanSwitchOrder($order);
        if ($is_plan_switch && ! is_array($plan_switch_context)) {
            $plan_switch_context = $this->getPaddlePlanSwitchContext(
                $order,
                false
            );
        }

        $transaction_id = (string) ($transaction['id'] ?? '');
        if (
            1 !== preg_match('/^txn_[A-Za-z0-9_-]+$/', $transaction_id)
            || $this->id !== $order->get_payment_method()
            || ($is_plan_switch && empty($plan_switch_context['valid']))
            || ! $this->paddleCheckoutObjectMatches(
                $transaction,
                $order,
                $subscription_id,
                $transaction_id,
                $allowed_statuses,
                $plan_switch_context
            )
        ) {
            return false;
        }

        $currency     = strtoupper((string) ($transaction['currency_code'] ?? ''));
        $expected_gross = $this->formatAmountForPaddle(
            (string) $order->get_total(),
            $currency
        );
        $settlement = $is_plan_switch
            ? $this->getPaddlePlanSwitchSettlement(
                $transaction,
                $expected_gross,
                false
            )
            : ['valid' => false];
        $remote_total = (string) (
            $transaction['details']['totals']['grand_total']
            ?? $transaction['details']['totals']['total']
            ?? ''
        );
        if (
            '' === $currency
            || ! hash_equals(strtoupper((string) $order->get_currency()), $currency)
            || (
                $is_plan_switch
                && (
                    empty($settlement['valid'])
                    || ! $this->paddlePlanSwitchTransactionChargeItemMatches(
                        $transaction,
                        $order,
                        (array) $plan_switch_context
                    )
                )
            )
            || (
                ! $is_plan_switch
                && (
                    '' === $remote_total
                    || ! hash_equals($expected_gross, $remote_total)
                )
            )
        ) {
            return false;
        }

        $expected = array_map(
            static fn(array $item): string => sprintf(
                '%s:%d',
                (string) ($item['priceId'] ?? $item['price_id'] ?? ''),
                max(1, (int) ($item['quantity'] ?? 1))
            ),
            $items
        );
        $remote = array_map(
            static fn(array $item): string => sprintf(
                '%s:%d',
                (string) ($item['price']['id'] ?? $item['price_id'] ?? ''),
                max(1, (int) ($item['quantity'] ?? 1))
            ),
            is_array($transaction['items'] ?? null) ? $transaction['items'] : []
        );
        sort($expected);
        sort($remote);

        $expected_hash = $this->getPaddleItemsHash($items);
        $stored_hash = (string) $order->get_meta(
            self::META_PADDLE_CHECKOUT_ITEMS_HASH,
            true
        );

        return ! empty($expected)
            && $expected === $remote
            && '' !== $expected_hash
            && hash_equals($expected_hash, $stored_hash);
    }

    /**
     * Hash an exact Paddle price-ID and quantity multiset.
     *
     * Accepts checkout item shape (`priceId`) and provider item shape
     * (`price.id`). Invalid or duplicate-overflow input returns an empty hash.
     *
     * @param array $items Candidate Paddle items.
     * @return string SHA-256 hash, or empty string when invalid.
     */
    private function getPaddleItemsHash(array $items): string
    {
        if (empty($items)) {
            return '';
        }

        $normalized = [];
        foreach ($items as $item) {
            if (! is_array($item)) {
                return '';
            }

            $price = is_array($item['price'] ?? null) ? $item['price'] : [];
            $price_id = trim((string) (
                $item['priceId']
                ?? $item['price_id']
                ?? $price['id']
                ?? ''
            ));
            $quantity = $this->getStrictPositiveInteger($item['quantity'] ?? null);

            if (
                1 !== preg_match('/^pri_[A-Za-z0-9_-]+$/D', $price_id)
                || $quantity <= 0
            ) {
                return '';
            }

            if (! isset($normalized[$price_id])) {
                $normalized[$price_id] = 0;
            }

            if ($normalized[$price_id] > PHP_INT_MAX - $quantity) {
                return '';
            }

            $normalized[$price_id] += $quantity;
        }

        ksort($normalized, SORT_STRING);
        return hash('sha256', (string) wp_json_encode($normalized));
    }

    /**
     * Replace Woo's generic order-received text for pending Paddle returns.
     *
     * @param string          $message Existing message.
     * @param \WC_Order|false $order   Order object.
     * @return string
     */
    public function filterOrderReceivedText(string $message, $order): string
    {
        if (! $this->isPendingPaddleCheckoutOrder($order)) {
            return $message;
        }

        return esc_html__('Your order has been received and Paddle is confirming the payment.', 'arraysubs');
    }

    /**
     * Render a pending notice on My Account > View Order.
     *
     * The order-received page already says this through its replaced
     * order-received text, so it gets no second notice.
     *
     * @param \WC_Order $order Order object.
     * @return void
     */
    public function renderPendingOrderNotice($order): void
    {
        if (is_order_received_page() || ! $this->isPendingPaddleCheckoutOrder($order)) {
            return;
        }

        wc_print_notice(
            esc_html__('Paddle is still confirming the payment for this order.', 'arraysubs'),
            'notice'
        );
    }

    /**
     * Check whether an order is waiting for a Paddle webhook confirmation.
     *
     * @param mixed $order Order-like value from WooCommerce hooks.
     * @return bool
     */
    private function isPendingPaddleCheckoutOrder($order): bool
    {
        if (! $order instanceof \WC_Order) {
            return false;
        }

        if ($order->get_payment_method() !== $this->id || $order->is_paid()) {
            return false;
        }

        if (! $order->has_status(['pending', 'on-hold'])) {
            return false;
        }

        return '' !== (string) $order->get_meta('_paddle_transaction_id');
    }

    /**
     * Get or create a Paddle one-time price for a standard product amount.
     *
     * @param \WC_Product $product     Product.
     * @param float       $unit_amount Line unit amount after discounts.
     * @param string      $currency    Currency code.
     * @return array{success: bool, price_id: string, message: string}
     */
    private function getOneTimeCheckoutPriceId(
        \WC_Product $product,
        float $unit_amount,
        string $currency,
        string $label = ''
    ): array {
        $paddle_product_id = $this->getOrCreatePaddleProductId($product);

        if ('' === $paddle_product_id) {
            return [
                'success'  => false,
                'price_id' => '',
                'message'  => __('Unable to create Paddle product for checkout.', 'arraysubs'),
            ];
        }

        $normalized_amount = wc_format_decimal($unit_amount, wc_get_price_decimals());
        $tax_mode          = PaddleTaxResolver::getTaxMode();
        $label             = sanitize_text_field($label);
        $cache_key         = md5(
            $this->getPaddleEnvironment() . '|' . $currency . '|' . $normalized_amount
            . '|' . $tax_mode . '|' . $label
        );
        $cache             = $product->get_meta('_arraysubs_gateway_paddle_one_time_price_cache', true);

        if (! is_array($cache)) {
            $cache = [];
        }

        if (! empty($cache[$cache_key])) {
            return [
                'success'  => true,
                'price_id' => (string) $cache[$cache_key],
                'message'  => '',
            ];
        }

        $price_result = $this->getApi()->createPrice([
            'product_id'  => $paddle_product_id,
            'description' => '' !== $label
                ? substr(sprintf(
                    /* translators: 1: line label, 2: amount, 3: currency code */
                    __('%1$s — one-time %2$s %3$s', 'arraysubs'),
                    $label,
                    $normalized_amount,
                    $currency
                ), 0, 255)
                : sprintf(
                    /* translators: 1: product name, 2: amount, 3: currency code */
                    __('%1$s — one-time %2$s %3$s', 'arraysubs'),
                    $product->get_name(),
                    $normalized_amount,
                    $currency
                ),
            'tax_mode'    => $tax_mode,
            'unit_price'  => [
                'amount'        => $this->formatAmountForPaddle($normalized_amount, $currency),
                'currency_code' => $currency,
            ],
        ]);

        if (is_wp_error($price_result)) {
            return [
                'success'  => false,
                'price_id' => '',
                'message'  => $price_result->get_error_message(),
            ];
        }

        $price_id = $price_result['id'] ?? '';

        if ('' === $price_id) {
            return [
                'success'  => false,
                'price_id' => '',
                'message'  => __('Failed to retrieve Paddle price ID.', 'arraysubs'),
            ];
        }

        $cache[$cache_key] = sanitize_text_field($price_id);
        $product->update_meta_data('_arraysubs_gateway_paddle_one_time_price_cache', $cache);
        $product->save();

        return [
            'success'  => true,
            'price_id' => $price_id,
            'message'  => '',
        ];
    }

    /**
     * Create a Paddle transaction for checkout.
     *
     * @param \WC_Order $order           Order.
     * @param array     $items           Paddle.js item payloads.
     * @param int       $subscription_id Subscription ID or 0.
     * @return array|\WP_Error
     */
    private function createCheckoutTransaction(\WC_Order $order, array $items, int $subscription_id)
    {
        $transaction_items = array_map(
            static function (array $item): array {
                return [
                    'price_id' => (string) ($item['priceId'] ?? $item['price_id'] ?? ''),
                    'quantity' => max(1, (int) ($item['quantity'] ?? 1)),
                ];
            },
            $items
        );

        $transaction_items = array_values(array_filter(
            $transaction_items,
            static fn(array $item): bool => '' !== $item['price_id']
        ));

        if (empty($transaction_items)) {
            return new \WP_Error(
                'paddle_checkout_items_missing',
                __('No valid Paddle items found for checkout.', 'arraysubs')
            );
        }

        $params = [
            'items'       => $transaction_items,
            'custom_data' => $this->buildCheckoutCustomData($order, $subscription_id),
        ];

        if ($this->isPaddlePlanSwitchOrder($order)) {
            $context = $this->getPaddlePlanSwitchContext($order, false);
            if (empty($context['valid'])) {
                return new \WP_Error(
                    'paddle_plan_switch_context_invalid',
                    __('The Paddle plan-switch payment could not be authenticated.', 'arraysubs')
                );
            }
            $params['customer_id'] = (string) $context['remote_customer_id'];
        }

        return $this->getApi()->createTransaction($params);
    }

    /**
     * Build custom data stored on Paddle transactions and webhooks.
     *
     * @param \WC_Order $order           Order.
     * @param int       $subscription_id Subscription ID or 0.
     * @return array<string, string>
     */
    private function buildCheckoutCustomData(\WC_Order $order, int $subscription_id): array
    {
        $custom_data = [
            'order_id'     => (string) $order->get_id(),
            'site_url'     => arraysubs_get_site_identity_url(),
            'checkout_key' => $this->getCheckoutCreationKey($order->get_id(), $subscription_id),
        ];

        if ($subscription_id > 0) {
            $custom_data['subscription_id'] = (string) $subscription_id;
        }

        if (0 === $subscription_id && $this->isPaddlePlanSwitchOrder($order)) {
            $context = $this->getPaddlePlanSwitchContext($order, false);
            if (! empty($context['valid'])) {
                $related_subscription_id = (int) $context['subscription_id'];
                $contract_hash = (string) $context['contract_hash'];
                $custom_data['order_type'] = 'plan_switch';
                $custom_data['related_subscription_id'] = (string) $related_subscription_id;
                $custom_data['switch_contract_hash'] = $contract_hash;
                $custom_data['plan_switch_key'] = $this->getPaddlePlanSwitchKey(
                    $order->get_id(),
                    $related_subscription_id,
                    $contract_hash
                );
            }
        }

        return $custom_data;
    }

    /**
     * Build the immutable server-authenticated key for one checkout attempt.
     *
     * @param int $order_id        Local order ID.
     * @param int $subscription_id Local subscription ID or zero.
     * @return string
     */
    private function getCheckoutCreationKey(int $order_id, int $subscription_id): string
    {
        $secret = function_exists('wp_salt')
            ? wp_salt('auth')
            : (defined('AUTH_KEY') ? (string) AUTH_KEY : 'arraysubs-paddle-checkout');

        return substr(
            hash_hmac(
                'sha256',
                implode('|', [arraysubs_get_site_identity_key(), $order_id, $subscription_id]),
                $secret
            ),
            0,
            40
        );
    }

    /**
     * Turn Paddle setup failures into checkout-facing messages.
     *
     * @param \WP_Error $error Paddle API error.
     * @return string
     */
    private function getCheckoutSetupFailureMessage(\WP_Error $error): string
    {
        $data       = $error->get_error_data();
        $error_code = is_array($data) ? (string) ($data['code'] ?? '') : '';

        if ($this->isPaddleAuthenticationError($error)) {
            if (! current_user_can('manage_woocommerce') && ! current_user_can('manage_options')) {
                return __('Paddle payments are currently unavailable. Please choose another payment method or contact the store.', 'arraysubs');
            }

            return sprintf(
                /* translators: %s: Paddle API environment (Sandbox or Live). */
                __('Paddle rejected the %s API key. Check whether it is expired, revoked, invalid, or missing required permissions in Paddle → Authentication. Create or select an active key for the same environment, then update API Key in WooCommerce → Settings → Payments → Paddle.', 'arraysubs'),
                $this->isTestMode() ? __('Sandbox', 'arraysubs') : __('Live', 'arraysubs')
            );
        }

        if ('transaction_default_checkout_url_not_set' === $error_code) {
            $dashboard_url = $this->isTestMode()
                ? 'https://sandbox-vendors.paddle.com/checkout-settings'
                : 'https://vendors.paddle.com/checkout-settings';
            $environment = $this->isTestMode()
                ? __('Sandbox', 'arraysubs')
                : __('Production', 'arraysubs');

            return sprintf(
                /* translators: 1: Paddle environment, 2: Paddle dashboard checkout settings URL, 3: WooCommerce checkout URL. */
                __('Paddle checkout is not ready because the Paddle %1$s account has no Default Payment Link set. Open Paddle Checkout settings (%2$s), set the Default Payment Link to %3$s, then try again.', 'arraysubs'),
                $environment,
                esc_url_raw($dashboard_url),
                esc_url_raw(wc_get_checkout_url())
            );
        }

        return sprintf(
            /* translators: %s: Paddle API error message. */
            __('Paddle checkout setup failed: %s', 'arraysubs'),
            $error->get_error_message()
        );
    }

    /**
     * Identify credential failures using Paddle's structured error response.
     *
     * @param \WP_Error $error Paddle API error.
     * @return bool
     */
    private function isPaddleAuthenticationError(\WP_Error $error): bool
    {
        $data = $error->get_error_data();

        return is_array($data)
            && in_array((string) ($data['code'] ?? ''), [
                'forbidden',
                'invalid_token',
                'authentication_missing',
                'authentication_malformed',
            ], true);
    }

    /**
     * Build the Paddle.js checkout payload.
     *
     * @param \WC_Order $order           Order.
     * @param array     $items           Paddle.js items.
     * @param int       $subscription_id Subscription ID or 0.
     * @param string    $transaction_id  Paddle transaction ID.
     * @return array
     */
    private function buildCheckoutData(\WC_Order $order, array $items, int $subscription_id, string $transaction_id = ''): array
    {
        $success_url = $this->get_return_url($order);

        $payload = [
            'clientToken' => $this->get_option('client_token', ''),
            'environment' => $this->isTestMode() ? 'sandbox' : 'production',
            'successUrl'  => $success_url,
            'transactionId' => $transaction_id,
            'settings'    => [
                'displayMode' => 'overlay',
                'variant'     => 'multi-page',
                'successUrl'  => $success_url,
            ],
            'messages'    => $this->getCheckoutMessages(),
        ];

        if ('' === $transaction_id) {
            $payload['items']      = $items;
            $payload['customer']   = $this->buildCheckoutCustomerData($order);
            $payload['customData'] = $this->buildCheckoutCustomData($order, $subscription_id);
        }

        return $this->removeEmptyCheckoutValues($payload);
    }

    /**
     * Build Paddle.js customer prefill data.
     *
     * @param \WC_Order $order Order.
     * @return array
     */
    private function buildCheckoutCustomerData(\WC_Order $order): array
    {
        return $this->removeEmptyCheckoutValues([
            'email'   => is_email($order->get_billing_email()) ? $order->get_billing_email() : '',
            'address' => [
                'countryCode' => $order->get_billing_country(),
                'postalCode'  => $order->get_billing_postcode(),
                'region'      => $order->get_billing_state(),
                'city'        => $order->get_billing_city(),
                'firstLine'   => $order->get_billing_address_1(),
            ],
        ]);
    }

    /**
     * Remove empty values from nested Paddle checkout payloads.
     *
     * @param array $data Data.
     * @return array
     */
    private function removeEmptyCheckoutValues(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $value = $this->removeEmptyCheckoutValues($value);
            }

            if (null === $value || '' === $value || [] === $value) {
                unset($data[$key]);
                continue;
            }

            $data[$key] = $value;
        }

        return $data;
    }

    /**
     * Find or create a Paddle customer from order data.
     *
     * @param \WC_Order $order The WooCommerce order.
     * @return string Paddle customer ID (ctm_xxx) or empty on failure.
     */
    private function findOrCreatePaddleCustomer(\WC_Order $order): string
    {
        $email   = $order->get_billing_email();
        $user_id = $order->get_user_id();

        // Check if user already has a Paddle customer stored
        if ($user_id > 0) {
            $stored_customer_id = get_user_meta($user_id, '_arraysubs_paddle_customer_id', true);
            if (! empty($stored_customer_id)) {
                return $stored_customer_id;
            }
        }

        // Search Paddle for existing customer by email
        $search_result = $this->getApi()->listCustomers(['email' => $email]);

        if (! is_wp_error($search_result) && ! empty($search_result) && is_array($search_result)) {
            // Paddle list response: array of customer objects
            $first = $search_result[0] ?? null;
            if ($first && ! empty($first['id'])) {
                $customer_id = $first['id'];
                if ($user_id > 0) {
                    update_user_meta($user_id, '_arraysubs_paddle_customer_id', sanitize_text_field($customer_id));
                }
                return $customer_id;
            }
        }

        // Create new Paddle customer
        $name = trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name());

        $create_result = $this->getApi()->createCustomer([
            'email' => $email,
            'name'  => ! empty($name) ? $name : $email,
        ]);

        if (is_wp_error($create_result)) {
            $this->log('error', 'Failed to create Paddle customer: ' . $create_result->get_error_message());
            return '';
        }

        $customer_id = $create_result['id'] ?? '';

        if (! empty($customer_id) && $user_id > 0) {
            update_user_meta($user_id, '_arraysubs_paddle_customer_id', sanitize_text_field($customer_id));
        }

        return $customer_id;
    }
}
