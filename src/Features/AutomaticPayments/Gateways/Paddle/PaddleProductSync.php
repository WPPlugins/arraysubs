<?php

/**
 * Paddle Product Sync
 *
 * @package ArraySubs\Features\AutomaticPayments\Gateways\Paddle
 * @since 1.0.0
 */

namespace ArraySubs\Features\AutomaticPayments\Gateways\Paddle;

defined('ABSPATH') || exit;

/**
 * Synchronize ArraySubs subscription products with the Paddle catalogue.
 */
class PaddleProductSync
{
    /**
     * Current binding format.
     *
     * @var int
     */
    private const BINDING_VERSION = 1;

    /**
     * Fingerprint field stored on Paddle prices.
     *
     * @var string
     */
    private const PRICE_FINGERPRINT_KEY = 'arraysubs_catalog_price_fingerprint';

    /**
     * Paddle API client.
     *
     * @var PaddleApiClient
     */
    private PaddleApiClient $api;

    /**
     * Current Paddle environment.
     *
     * @var string
     */
    private string $environment;

    /**
     * Product resolver called while the shared catalogue lock is held.
     *
     * @var callable
     */
    private $product_resolver;

    /**
     * Shared Paddle catalogue lock runner.
     *
     * @var callable
     */
    private $lock_runner;

    /**
     * Constructor.
     *
     * @param PaddleApiClient $api              Paddle API client.
     * @param string          $environment      Sandbox or production.
     * @param callable        $product_resolver Product resolver used under the lock.
     * @param callable        $lock_runner      Shared catalogue lock runner.
     */
    public function __construct(
        PaddleApiClient $api,
        string $environment,
        callable $product_resolver,
        callable $lock_runner
    ) {
        $this->api              = $api;
        $this->environment      = 'production' === $environment ? 'production' : 'sandbox';
        $this->product_resolver = $product_resolver;
        $this->lock_runner      = $lock_runner;
    }

    /**
     * Get the current-environment product meta key.
     *
     * @param string $environment Paddle environment.
     * @return string
     */
    public static function productMetaKey(string $environment): string
    {
        return '_arraysubs_gateway_paddle_product_id_' . self::normalizeEnvironment($environment);
    }

    /**
     * Get the current-environment product binding meta key.
     *
     * @param string $environment Paddle environment.
     * @return string
     */
    public static function productBindingMetaKey(string $environment): string
    {
        return '_arraysubs_gateway_paddle_product_binding_' . self::normalizeEnvironment($environment);
    }

    /**
     * Get the current-environment price meta key.
     *
     * @param string $environment Paddle environment.
     * @return string
     */
    public static function priceMetaKey(string $environment): string
    {
        return '_arraysubs_gateway_paddle_price_id_' . self::normalizeEnvironment($environment);
    }

    /**
     * Get the current-environment sync timestamp meta key.
     *
     * @param string $environment Paddle environment.
     * @return string
     */
    public static function syncedMetaKey(string $environment): string
    {
        return '_arraysubs_gateway_paddle_synced_at_' . self::normalizeEnvironment($environment);
    }

    /**
     * Get the current-environment price binding meta key.
     *
     * @param string $environment Paddle environment.
     * @return string
     */
    public static function priceBindingMetaKey(string $environment): string
    {
        return '_arraysubs_gateway_paddle_price_binding_' . self::normalizeEnvironment($environment);
    }

    /**
     * Sync a WooCommerce subscription product to Paddle.
     *
     * @param \WC_Product $product WooCommerce product.
     * @return array{success: bool, remote_product_id: string, remote_price_id: string, message: string}
     */
    public function syncProduct(\WC_Product $product): array
    {
        $product_id = (int) $product->get_id();
        $this->log('info', 'attempt', $product_id);

        if (
            $product_id <= 0
            || ! function_exists('arraysubs_is_subscription_product')
            || ! arraysubs_is_subscription_product($product_id)
        ) {
            return $this->failure(
                $product_id,
                'not_subscription',
                __('Product is not an ArraySubs subscription product.', 'arraysubs')
            );
        }

        try {
            $result = call_user_func(
                $this->lock_runner,
                $product_id,
                function () use ($product_id) {
                    return $this->syncProductUnderLock($product_id);
                }
            );
        } catch (\Throwable) {
            return $this->failure(
                $product_id,
                'unexpected_exception',
                __('Paddle catalogue synchronization failed. Review the Paddle sync log and retry.', 'arraysubs')
            );
        }

        if (is_wp_error($result)) {
            return $this->failure(
                $product_id,
                $result->get_error_code(),
                __('Paddle catalogue synchronization failed. Review the Paddle sync log and retry.', 'arraysubs')
            );
        }

        if (! is_array($result) || empty($result['success'])) {
            return $this->failure(
                $product_id,
                'invalid_sync_result',
                __('Paddle catalogue synchronization returned an invalid result.', 'arraysubs')
            );
        }

        $remote_product_id = (string) ($result['remote_product_id'] ?? '');
        $remote_price_id   = (string) ($result['remote_price_id'] ?? '');

        if (! $this->isProductId($remote_product_id) || ! $this->isPriceId($remote_price_id)) {
            return $this->failure(
                $product_id,
                'invalid_provider_ids',
                __('Paddle catalogue synchronization returned invalid identifiers.', 'arraysubs')
            );
        }

        $this->log(
            'info',
            'success',
            $product_id,
            '',
            $remote_product_id,
            $remote_price_id
        );

        return [
            'success'           => true,
            'remote_product_id' => $remote_product_id,
            'remote_price_id'   => $remote_price_id,
            'message'           => __('Product synced to Paddle successfully.', 'arraysubs'),
        ];
    }

    /**
     * Perform the complete synchronization while holding the shared lock.
     *
     * @param int $product_id WooCommerce product ID.
     * @return array|\WP_Error
     */
    private function syncProductUnderLock(int $product_id)
    {
        $product = wc_get_product($product_id);
        if (! $product instanceof \WC_Product) {
            return new \WP_Error('product_missing');
        }

        $product->read_meta_data(true);

        if (
            ! function_exists('arraysubs_is_subscription_product')
            || ! arraysubs_is_subscription_product($product)
        ) {
            return new \WP_Error('not_subscription');
        }

        $remote_product_id = (string) call_user_func($this->product_resolver, $product);
        if (! $this->isProductId($remote_product_id)) {
            return new \WP_Error('product_resolution_failed');
        }

        $contract = $this->buildRecurringContract($product, $remote_product_id);
        if (is_wp_error($contract)) {
            return $contract;
        }

        $updated_product = $this->api->updateProduct(
            $remote_product_id,
            [
                'name'        => $product->get_name(),
                'description' => wp_strip_all_tags(
                    substr(
                        $product->get_short_description() ?: $product->get_description(),
                        0,
                        1000
                    )
                ),
            ]
        );

        if (
            is_wp_error($updated_product)
            || ! is_array($updated_product)
            || ! hash_equals($remote_product_id, (string) ($updated_product['id'] ?? ''))
            || 'active' !== sanitize_key((string) ($updated_product['status'] ?? ''))
        ) {
            return new \WP_Error('product_update_failed');
        }

        $price_result = $this->resolvePriceUnderLock($product, $contract);
        if (is_wp_error($price_result)) {
            return $price_result;
        }

        $remote_price_id = (string) ($price_result['price_id'] ?? '');
        if (! $this->isPriceId($remote_price_id)) {
            return new \WP_Error('price_resolution_failed');
        }

        $synced_at = time();
        $product->update_meta_data(self::syncedMetaKey($this->environment), $synced_at);
        $product->save_meta_data();
        $product->read_meta_data(true);

        if ($synced_at !== (int) $product->get_meta(self::syncedMetaKey($this->environment), true)) {
            return new \WP_Error('sync_timestamp_persist_failed');
        }

        return [
            'success'           => true,
            'remote_product_id' => $remote_product_id,
            'remote_price_id'   => $remote_price_id,
        ];
    }

    /**
     * Build the immutable recurring price contract for a product.
     *
     * @param \WC_Product $product           WooCommerce product.
     * @param string      $remote_product_id Paddle product ID.
     * @return array|\WP_Error
     */
    private function buildRecurringContract(\WC_Product $product, string $remote_product_id)
    {
        if (! function_exists('arraysubs_get_product_subscription_data')) {
            return new \WP_Error('subscription_contract_unavailable');
        }

        $subscription_data = arraysubs_get_product_subscription_data($product);
        if (! is_array($subscription_data)) {
            return new \WP_Error('subscription_contract_invalid');
        }

        $price        = (string) ($subscription_data['price'] ?? '');
        $period       = sanitize_key((string) ($subscription_data['period'] ?? ''));
        $interval     = (int) ($subscription_data['interval'] ?? 0);
        $trial_length = (int) ($subscription_data['trial_length'] ?? 0);
        $trial_period = $trial_length > 0
            ? sanitize_key((string) ($subscription_data['trial_period'] ?? ''))
            : '';
        $currency     = strtoupper((string) get_woocommerce_currency());

        // Paddle is told its prices already contain tax, so the catalogue price
        // carries the gross at the store's base tax location. A subscriber whose
        // jurisdiction differs resolves to a per-contract dynamic price instead
        // of being charged this one.
        $tax = PaddleTaxResolver::resolveInclusiveAmount(
            $product,
            is_numeric($price) ? (float) $price : 0.0,
            PaddleTaxResolver::getBaseLocation()
        );

        $minor_amount = $this->formatAmountForPaddle((string) $tax['gross'], $currency);
        $periods      = ['day', 'week', 'month', 'year'];

        if (
            ! $this->isProductId($remote_product_id)
            || ! is_numeric($price)
            || (float) $price <= 0
            || ! in_array($period, $periods, true)
            || $interval <= 0
            || $trial_length < 0
            || ($trial_length > 0 && ! in_array($trial_period, $periods, true))
            || 1 !== preg_match('/^[A-Z]{3}$/D', $currency)
            || 1 !== preg_match('/^[1-9][0-9]*$/D', $minor_amount)
        ) {
            return new \WP_Error('subscription_contract_invalid');
        }

        return [
            'version'           => self::BINDING_VERSION,
            'environment'       => $this->environment,
            'site_url'          => arraysubs_get_site_identity_key(),
            'wc_product_id'     => (int) $product->get_id(),
            'remote_product_id' => $remote_product_id,
            'amount'            => $minor_amount,
            'currency'          => $currency,
            'period'            => $period,
            'interval'          => $interval,
            'trial_length'      => $trial_length,
            'trial_period'      => $trial_period,
            // In the contract, therefore in the fingerprint: a price created
            // under a different tax mode or rate is a different price.
            'tax_mode'          => PaddleTaxResolver::getTaxMode(),
            'tax_signature'     => (string) $tax['signature'],
        ];
    }

    /**
     * Resolve or create one exact Paddle price while holding the lock.
     *
     * @param \WC_Product $product  WooCommerce product.
     * @param array       $contract Exact recurring contract.
     * @return array|\WP_Error
     */
    private function resolvePriceUnderLock(\WC_Product $product, array $contract)
    {
        $fingerprint = hash('sha256', (string) wp_json_encode($contract));
        $binding_key = self::priceBindingMetaKey($this->environment);
        $binding     = $product->get_meta($binding_key, true);
        $binding     = is_array($binding) ? $binding : [];

        if ('creating' === (string) ($binding['state'] ?? '')) {
            $settled = $this->settleCreatingReservation(
                $product,
                $binding,
                (string) $contract['remote_product_id']
            );
            if (is_wp_error($settled)) {
                return $settled;
            }

            $product->read_meta_data(true);
            $binding = $product->get_meta($binding_key, true);
            $binding = is_array($binding) ? $binding : [];
        }

        if ($this->bindingMatches($binding, $fingerprint, $contract)) {
            $price_id = (string) ($binding['price_id'] ?? '');
            $price    = $this->api->getPrice($price_id);

            if (
                ! is_wp_error($price)
                && $this->priceMatches($price, $fingerprint, $contract)
            ) {
                if (! $this->persistBinding($product, $binding, true)) {
                    return new \WP_Error('price_binding_repair_failed');
                }

                return ['price_id' => $price_id];
            }

            if (is_wp_error($price)) {
                return new \WP_Error('price_verification_failed');
            }
        }

        $matches = $this->findExactPrices($fingerprint, $contract);
        if (is_wp_error($matches)) {
            return $matches;
        }

        if (count($matches) > 1) {
            return new \WP_Error('multiple_exact_prices');
        }

        if (1 === count($matches)) {
            return $this->commitResolvedPrice(
                $product,
                $contract,
                $fingerprint,
                (string) $matches[0]
            );
        }

        $reservation = $this->buildBinding(
            'creating',
            $fingerprint,
            $contract,
            '',
            wp_generate_uuid4()
        );

        if (! $this->persistBinding($product, $reservation, false)) {
            return new \WP_Error('price_creation_reservation_failed');
        }

        $price_params = [
            'product_id'    => (string) $contract['remote_product_id'],
            'description'   => sprintf(
                /* translators: 1: product name, 2: interval count, 3: period. */
                __('%1$s — every %2$d %3$s', 'arraysubs'),
                $product->get_name(),
                (int) $contract['interval'],
                (string) $contract['period']
            ),
            'billing_cycle' => [
                'interval'  => (string) $contract['period'],
                'frequency' => (int) $contract['interval'],
            ],
            'tax_mode'      => (string) $contract['tax_mode'],
            'unit_price'    => [
                'amount'        => (string) $contract['amount'],
                'currency_code' => (string) $contract['currency'],
            ],
            'custom_data'   => [
                self::PRICE_FINGERPRINT_KEY => $fingerprint,
            ],
        ];

        if ((int) $contract['trial_length'] > 0) {
            $price_params['trial_period'] = [
                'interval'  => (string) $contract['trial_period'],
                'frequency' => (int) $contract['trial_length'],
            ];
        }

        $price = $this->api->createPrice($price_params);
        if (is_wp_error($price)) {
            if ($this->isDefinitiveApiFailure($price)) {
                $this->restorePreviousBinding($product, $binding);
            }

            return new \WP_Error('price_create_failed');
        }

        // Surface an account-level tax-mode override before the contract check
        // rejects the price, so the operator sees the cause rather than a
        // generic "invalid response".
        PaddleTaxResolver::recordTaxModeDrift((string) ($price['tax_mode'] ?? ''));

        if (! $this->priceMatches($price, $fingerprint, $contract)) {
            return new \WP_Error('price_create_response_invalid');
        }

        return $this->commitResolvedPrice(
            $product,
            $contract,
            $fingerprint,
            (string) $price['id']
        );
    }

    /**
     * Reconcile an ambiguous price creation before processing any new contract.
     *
     * A transport failure may hide a successful provider-side POST. The exact
     * reserved contract must therefore be settled before a later product edit
     * is allowed to replace its marker and issue another non-idempotent create.
     *
     * @param \WC_Product $product                   WooCommerce product.
     * @param array       $binding                   Creating binding.
     * @param string      $current_remote_product_id Current resolved product ID.
     * @return true|\WP_Error
     */
    private function settleCreatingReservation(
        \WC_Product $product,
        array $binding,
        string $current_remote_product_id
    ) {
        $reserved_contract = $this->getReservedContract(
            $product,
            $binding,
            $current_remote_product_id
        );
        if (is_wp_error($reserved_contract)) {
            return $reserved_contract;
        }

        $fingerprint = (string) $binding['fingerprint'];
        $matches     = $this->findExactPrices($fingerprint, $reserved_contract);
        if (is_wp_error($matches)) {
            return $matches;
        }

        if (count($matches) > 1) {
            return new \WP_Error('multiple_exact_prices');
        }

        if (1 !== count($matches)) {
            return new \WP_Error('price_creation_awaiting_reconciliation');
        }

        $committed = $this->commitResolvedPrice(
            $product,
            $reserved_contract,
            $fingerprint,
            (string) $matches[0]
        );

        return is_wp_error($committed) ? $committed : true;
    }

    /**
     * Rebuild a recurring contract stored with a binding in the exact key
     * order of buildRecurringContract(), so its fingerprint can be checked.
     *
     * @param array $stored_contract Contract stored with a binding.
     * @return array
     */
    private function rebuildStoredRecurringContract(array $stored_contract): array
    {
        return [
            'version'           => (int) ($stored_contract['version'] ?? 0),
            'environment'       => (string) ($stored_contract['environment'] ?? ''),
            'site_url'          => (string) ($stored_contract['site_url'] ?? ''),
            'wc_product_id'     => (int) ($stored_contract['wc_product_id'] ?? 0),
            'remote_product_id' => (string) ($stored_contract['remote_product_id'] ?? ''),
            'amount'            => (string) ($stored_contract['amount'] ?? ''),
            'currency'          => (string) ($stored_contract['currency'] ?? ''),
            'period'            => (string) ($stored_contract['period'] ?? ''),
            'interval'          => (int) ($stored_contract['interval'] ?? 0),
            'trial_length'      => (int) ($stored_contract['trial_length'] ?? -1),
            'trial_period'      => (string) ($stored_contract['trial_period'] ?? ''),
            'tax_mode'          => (string) ($stored_contract['tax_mode'] ?? ''),
            'tax_signature'     => (string) ($stored_contract['tax_signature'] ?? ''),
        ];
    }

    /**
     * Authenticate the exact contract stored in a creating reservation.
     *
     * @param \WC_Product $product                   WooCommerce product.
     * @param array       $binding                   Creating binding.
     * @param string      $current_remote_product_id Current resolved product ID.
     * @return array|\WP_Error
     */
    private function getReservedContract(
        \WC_Product $product,
        array $binding,
        string $current_remote_product_id
    ) {
        $stored_contract = is_array($binding['contract'] ?? null)
            ? $binding['contract']
            : [];
        $contract = $this->rebuildStoredRecurringContract($stored_contract);
        $fingerprint = (string) ($binding['fingerprint'] ?? '');
        $owner_token = (string) ($binding['owner_token'] ?? '');
        if (
            self::BINDING_VERSION !== (int) ($binding['version'] ?? 0)
            || 'creating' !== (string) ($binding['state'] ?? '')
            || ! hash_equals($this->environment, (string) ($binding['environment'] ?? ''))
            || '' !== (string) ($binding['price_id'] ?? '')
            || 1 !== preg_match('/^[a-f0-9]{64}$/D', $fingerprint)
            || 1 !== preg_match('/^[a-f0-9-]{36}$/D', $owner_token)
            || self::BINDING_VERSION !== $contract['version']
            || ! hash_equals($this->environment, $contract['environment'])
            || ! arraysubs_is_this_site_url((string) ($contract['site_url'] ?? ''))
            || (int) $product->get_id() !== $contract['wc_product_id']
            || ! $this->isProductId($current_remote_product_id)
            || ! hash_equals($current_remote_product_id, $contract['remote_product_id'])
            || ! hash_equals(
                $current_remote_product_id,
                (string) ($binding['remote_product_id'] ?? '')
            )
            || 1 !== preg_match('/^[1-9][0-9]*$/D', $contract['amount'])
            || 1 !== preg_match('/^[A-Z]{3}$/D', $contract['currency'])
            || ! in_array($contract['period'], ['day', 'week', 'month', 'year'], true)
            || $contract['interval'] <= 0
            || $contract['trial_length'] < 0
            || (
                $contract['trial_length'] > 0
                && ! in_array($contract['trial_period'], ['day', 'week', 'month', 'year'], true)
            )
            || (
                0 === $contract['trial_length']
                && '' !== $contract['trial_period']
            )
            || ! hash_equals(
                $fingerprint,
                hash('sha256', (string) wp_json_encode($contract))
            )
        ) {
            return new \WP_Error('price_creation_reservation_invalid');
        }

        return $contract;
    }

    /**
     * Find all active Paddle prices matching an exact contract.
     *
     * @param string $fingerprint Contract fingerprint.
     * @param array  $contract    Exact recurring contract.
     * @return array|\WP_Error
     */
    private function findExactPrices(string $fingerprint, array $contract)
    {
        $prices = $this->api->listAllPrices(
            [
                'product_id' => (string) $contract['remote_product_id'],
                'status'     => 'active',
            ]
        );

        if (is_wp_error($prices)) {
            return new \WP_Error('price_reconciliation_unavailable');
        }

        $matches = [];
        foreach ((array) $prices as $price) {
            if (is_array($price) && $this->priceMatches($price, $fingerprint, $contract)) {
                $matches[] = (string) $price['id'];
            }
        }

        return array_values(array_unique($matches));
    }

    /**
     * Commit a resolved price.
     *
     * Superseded prices intentionally remain active. An initial checkout may
     * already have durably bound the prior price before a concurrent product
     * edit selects this replacement. The current local binding controls future
     * checkout selection without invalidating that in-flight contract.
     *
     * @param \WC_Product $product           WooCommerce product.
     * @param array       $contract          Exact recurring contract.
     * @param string      $fingerprint       Contract fingerprint.
     * @param string      $price_id          Resolved Paddle price ID.
     * @return array|\WP_Error
     */
    private function commitResolvedPrice(
        \WC_Product $product,
        array $contract,
        string $fingerprint,
        string $price_id
    ) {
        if (! $this->isPriceId($price_id)) {
            return new \WP_Error('resolved_price_invalid');
        }

        $binding = $this->buildBinding(
            'ready',
            $fingerprint,
            $contract,
            $price_id
        );

        if (! $this->persistBinding($product, $binding, true)) {
            return new \WP_Error('price_binding_persist_failed');
        }

        return ['price_id' => $price_id];
    }

    /**
     * Validate a Paddle price against every immutable contract field.
     *
     * @param array  $price       Paddle price response.
     * @param string $fingerprint Expected fingerprint.
     * @param array  $contract    Exact recurring contract.
     * @return bool
     */
    private function priceMatches(array $price, string $fingerprint, array $contract): bool
    {
        $billing_cycle = is_array($price['billing_cycle'] ?? null)
            ? $price['billing_cycle']
            : [];
        $unit_price = is_array($price['unit_price'] ?? null)
            ? $price['unit_price']
            : [];
        $trial_period = is_array($price['trial_period'] ?? null)
            ? $price['trial_period']
            : [];
        $custom_data = is_array($price['custom_data'] ?? null)
            ? $price['custom_data']
            : [];
        $actual_trial_length = empty($trial_period)
            ? 0
            : (int) ($trial_period['frequency'] ?? 0);
        $actual_trial_period = empty($trial_period)
            ? ''
            : sanitize_key((string) ($trial_period['interval'] ?? ''));

        return $this->isPriceId((string) ($price['id'] ?? ''))
            && hash_equals(
                (string) $contract['remote_product_id'],
                (string) ($price['product_id'] ?? '')
            )
            && 'active' === sanitize_key((string) ($price['status'] ?? ''))
            && hash_equals((string) $contract['amount'], (string) ($unit_price['amount'] ?? ''))
            && hash_equals(
                (string) $contract['currency'],
                strtoupper((string) ($unit_price['currency_code'] ?? ''))
            )
            && hash_equals(
                (string) $contract['period'],
                sanitize_key((string) ($billing_cycle['interval'] ?? ''))
            )
            && (int) $contract['interval'] === (int) ($billing_cycle['frequency'] ?? 0)
            && (int) $contract['trial_length'] === $actual_trial_length
            && hash_equals((string) $contract['trial_period'], $actual_trial_period)
            && hash_equals(
                (string) ($contract['tax_mode'] ?? ''),
                sanitize_key((string) ($price['tax_mode'] ?? ''))
            )
            && hash_equals(
                $fingerprint,
                (string) ($custom_data[self::PRICE_FINGERPRINT_KEY] ?? '')
            );
    }

    /**
     * Build a local price binding.
     *
     * @param string $state             Binding state.
     * @param string $fingerprint       Contract fingerprint.
     * @param array  $contract          Exact recurring contract.
     * @param string $price_id          Current Paddle price ID.
     * @param string $owner_token       Non-idempotent create reservation owner.
     * @return array
     */
    private function buildBinding(
        string $state,
        string $fingerprint,
        array $contract,
        string $price_id = '',
        string $owner_token = ''
    ): array {
        return [
            'version'           => self::BINDING_VERSION,
            'state'             => sanitize_key($state),
            'environment'       => $this->environment,
            'fingerprint'       => sanitize_text_field($fingerprint),
            'remote_product_id' => sanitize_text_field((string) $contract['remote_product_id']),
            'price_id'          => sanitize_text_field($price_id),
            'owner_token'       => sanitize_text_field($owner_token),
            'contract'          => [
                'version'           => (int) $contract['version'],
                'environment'       => sanitize_key((string) $contract['environment']),
                // Stored exactly as hashed: the site's own key from the saved
                // site address. sanitize_text_field() would strip %XX octets and
                // esc_url_raw() would add a scheme, so neither would match again.
                'site_url'          => (string) $contract['site_url'],
                'wc_product_id'     => (int) $contract['wc_product_id'],
                'remote_product_id' => sanitize_text_field((string) $contract['remote_product_id']),
                'amount'            => (string) $contract['amount'],
                'currency'          => (string) $contract['currency'],
                'period'            => (string) $contract['period'],
                'interval'          => (int) $contract['interval'],
                'trial_length'      => (int) $contract['trial_length'],
                'trial_period'      => (string) $contract['trial_period'],
                'tax_mode'          => sanitize_key((string) ($contract['tax_mode'] ?? '')),
                'tax_signature'     => sanitize_text_field((string) ($contract['tax_signature'] ?? '')),
            ],
        ];
    }

    /**
     * Determine whether a local binding exactly matches the contract.
     *
     * @param array  $binding     Stored binding.
     * @param string $fingerprint Contract fingerprint.
     * @param array  $contract    Exact recurring contract.
     * @return bool
     */
    private function bindingMatches(array $binding, string $fingerprint, array $contract): bool
    {
        $state           = (string) ($binding['state'] ?? '');
        $stored_contract = is_array($binding['contract'] ?? null)
            ? $binding['contract']
            : [];

        return self::BINDING_VERSION === (int) ($binding['version'] ?? 0)
            && 'ready' === $state
            && hash_equals($this->environment, (string) ($binding['environment'] ?? ''))
            && hash_equals($fingerprint, (string) ($binding['fingerprint'] ?? ''))
            && hash_equals(
                (string) $contract['remote_product_id'],
                (string) ($binding['remote_product_id'] ?? '')
            )
            && $this->isPriceId((string) ($binding['price_id'] ?? ''))
            && (int) $contract['version'] === (int) ($stored_contract['version'] ?? 0)
            && hash_equals(
                (string) $contract['environment'],
                (string) ($stored_contract['environment'] ?? '')
            )
            && hash_equals((string) $contract['site_url'], (string) ($stored_contract['site_url'] ?? ''))
            && (int) $contract['wc_product_id'] === (int) ($stored_contract['wc_product_id'] ?? 0)
            && hash_equals(
                (string) $contract['remote_product_id'],
                (string) ($stored_contract['remote_product_id'] ?? '')
            )
            && hash_equals((string) $contract['amount'], (string) ($stored_contract['amount'] ?? ''))
            && hash_equals((string) $contract['currency'], (string) ($stored_contract['currency'] ?? ''))
            && hash_equals((string) $contract['period'], (string) ($stored_contract['period'] ?? ''))
            && (int) $contract['interval'] === (int) ($stored_contract['interval'] ?? 0)
            && (int) $contract['trial_length'] === (int) ($stored_contract['trial_length'] ?? -1)
            && hash_equals(
                (string) $contract['trial_period'],
                (string) ($stored_contract['trial_period'] ?? '')
            )
            && hash_equals(
                (string) ($contract['tax_mode'] ?? ''),
                (string) ($stored_contract['tax_mode'] ?? '')
            )
            && hash_equals(
                (string) ($contract['tax_signature'] ?? ''),
                (string) ($stored_contract['tax_signature'] ?? '')
            );
    }

    /**
     * Persist a binding and verify the exact readback.
     *
     * @param \WC_Product $product       WooCommerce product.
     * @param array       $binding       Binding to persist.
     * @param bool        $publish_price Also publish the direct scoped price ID.
     * @return bool
     */
    private function persistBinding(\WC_Product $product, array $binding, bool $publish_price): bool
    {
        $binding_key = self::priceBindingMetaKey($this->environment);
        $product->update_meta_data($binding_key, $binding);

        if ($publish_price) {
            $price_id = (string) ($binding['price_id'] ?? '');
            if (! $this->isPriceId($price_id)) {
                return false;
            }
            $product->update_meta_data(self::priceMetaKey($this->environment), $price_id);
        }

        $product->save_meta_data();
        $product->read_meta_data(true);

        $stored_binding = $product->get_meta($binding_key, true);
        if (! is_array($stored_binding) || $stored_binding !== $binding) {
            return false;
        }

        return ! $publish_price
            || hash_equals(
                (string) $binding['price_id'],
                (string) $product->get_meta(self::priceMetaKey($this->environment), true)
            );
    }

    /**
     * Restore a trusted previous binding after a definitive create rejection.
     *
     * @param \WC_Product $product           WooCommerce product.
     * @param array       $previous_binding  Binding that preceded the reservation.
     * @return void
     */
    private function restorePreviousBinding(
        \WC_Product $product,
        array $previous_binding
    ): void {
        if ($this->isRestorableReadyBinding($product, $previous_binding)) {
            $this->persistBinding($product, $previous_binding, true);
            return;
        }

        $product->delete_meta_data(self::priceBindingMetaKey($this->environment));
        $product->delete_meta_data(self::priceMetaKey($this->environment));
        $product->delete_meta_data(self::syncedMetaKey($this->environment));
        $product->save_meta_data();
    }

    /**
     * Authenticate a prior ready binding before restoring it.
     *
     * A definitive provider rejection allows the creating reservation to be
     * removed, but it does not make arbitrary historical product metadata safe.
     * The complete stored contract, direct indexes, timestamp, and remote price
     * must all agree before the previous ready state can be restored.
     *
     * @param \WC_Product $product Product under the catalogue lock.
     * @param array       $binding Candidate ready binding.
     * @return bool
     */
    private function isRestorableReadyBinding(\WC_Product $product, array $binding): bool
    {
        $stored_contract = is_array($binding['contract'] ?? null)
            ? $binding['contract']
            : [];
        $contract = $this->rebuildStoredRecurringContract($stored_contract);
        $fingerprint = (string) ($binding['fingerprint'] ?? '');
        $product_id  = (string) ($binding['remote_product_id'] ?? '');
        $price_id    = (string) ($binding['price_id'] ?? '');

        if (
            self::BINDING_VERSION !== (int) ($binding['version'] ?? 0)
            || 'ready' !== (string) ($binding['state'] ?? '')
            || ! hash_equals($this->environment, (string) ($binding['environment'] ?? ''))
            || '' !== (string) ($binding['owner_token'] ?? '')
            || 1 !== preg_match('/^[a-f0-9]{64}$/D', $fingerprint)
            || ! $this->isProductId($product_id)
            || ! $this->isPriceId($price_id)
            || self::BINDING_VERSION !== $contract['version']
            || ! hash_equals($this->environment, $contract['environment'])
            || ! arraysubs_is_this_site_url((string) ($contract['site_url'] ?? ''))
            || (int) $product->get_id() !== $contract['wc_product_id']
            || ! hash_equals($product_id, $contract['remote_product_id'])
            || 1 !== preg_match('/^[1-9][0-9]*$/D', $contract['amount'])
            || 1 !== preg_match('/^[A-Z]{3}$/D', $contract['currency'])
            || ! in_array($contract['period'], ['day', 'week', 'month', 'year'], true)
            || $contract['interval'] <= 0
            || $contract['trial_length'] < 0
            || (
                $contract['trial_length'] > 0
                && ! in_array($contract['trial_period'], ['day', 'week', 'month', 'year'], true)
            )
            || (0 === $contract['trial_length'] && '' !== $contract['trial_period'])
            || ! hash_equals(
                $fingerprint,
                hash('sha256', (string) wp_json_encode($contract))
            )
            || ! hash_equals(
                $product_id,
                (string) $product->get_meta(self::productMetaKey($this->environment), true)
            )
            || ! hash_equals(
                $price_id,
                (string) $product->get_meta(self::priceMetaKey($this->environment), true)
            )
            || (int) $product->get_meta(self::syncedMetaKey($this->environment), true) <= 0
        ) {
            return false;
        }

        $price = $this->api->getPrice($price_id);

        return ! is_wp_error($price)
            && is_array($price)
            && $this->priceMatches($price, $fingerprint, $contract);
    }

    /**
     * Check whether an API error is a definitive client rejection.
     *
     * @param \WP_Error $error Paddle API error.
     * @return bool
     */
    private function isDefinitiveApiFailure(\WP_Error $error): bool
    {
        $data        = $error->get_error_data();
        $status_code = is_array($data) ? (int) ($data['status_code'] ?? 0) : 0;

        return in_array($status_code, [400, 401, 403, 404, 405, 422], true);
    }

    /**
     * Archive a product in the current Paddle environment.
     *
     * @param \WC_Product $product WooCommerce product.
     * @return array{success: bool, message: string}
     */
    public function archiveProduct(\WC_Product $product): array
    {
        $product_id = (int) $product->get_id();

        if ($product_id <= 0) {
            return [
                'success' => false,
                'message' => __('The Paddle product binding is invalid.', 'arraysubs'),
            ];
        }

        try {
            $result = call_user_func(
                $this->lock_runner,
                $product_id,
                function () use ($product_id) {
                    return $this->archiveProductUnderLock($product_id);
                }
            );
        } catch (\Throwable) {
            $result = new \WP_Error('archive_exception');
        }

        if (is_wp_error($result) || ! is_array($result) || empty($result['success'])) {
            $this->log('error', 'archive_failed', $product_id);

            return [
                'success' => false,
                'message' => __('The Paddle product could not be archived safely.', 'arraysubs'),
            ];
        }

        return $result;
    }

    /**
     * Authenticate and archive the exact environment-scoped product under lock.
     *
     * @param int $product_id WooCommerce product ID.
     * @return array|\WP_Error
     */
    private function archiveProductUnderLock(int $product_id)
    {
        $product = wc_get_product($product_id);
        if (! $product instanceof \WC_Product) {
            return new \WP_Error('archive_product_missing');
        }

        $product->read_meta_data(true);
        $binding_key = self::productBindingMetaKey($this->environment);
        $binding     = $product->get_meta($binding_key, true);
        $remote_id   = (string) $product->get_meta(
            self::productMetaKey($this->environment),
            true
        );

        if ('' === $remote_id && ('' === $binding || [] === $binding)) {
            return [
                'success' => true,
                'message' => __('No Paddle product is bound in this environment.', 'arraysubs'),
            ];
        }

        $binding = is_array($binding) ? $binding : [];
        $fingerprint = hash(
            'sha256',
            (string) wp_json_encode([
                'version'       => self::BINDING_VERSION,
                'environment'   => $this->environment,
                'site_url'      => arraysubs_get_site_identity_key(),
                'wc_product_id' => $product_id,
            ])
        );

        if (
            ! $this->isProductId($remote_id)
            || 'ready' !== (string) ($binding['state'] ?? '')
            || ! hash_equals($this->environment, (string) ($binding['environment'] ?? ''))
            || ! hash_equals($fingerprint, (string) ($binding['fingerprint'] ?? ''))
            || ! hash_equals($remote_id, (string) ($binding['product_id'] ?? ''))
            || '' !== (string) ($binding['owner_token'] ?? '')
        ) {
            return new \WP_Error('archive_binding_invalid');
        }

        $remote = $this->api->getProduct($remote_id);
        if (
            is_wp_error($remote)
            || ! is_array($remote)
            || ! $this->productMatches($remote, $remote_id, $fingerprint, ['active', 'archived'])
        ) {
            return new \WP_Error('archive_verification_failed');
        }

        if ('archived' !== sanitize_key((string) ($remote['status'] ?? ''))) {
            $remote = $this->api->updateProduct($remote_id, ['status' => 'archived']);
        }

        if (
            is_wp_error($remote)
            || ! is_array($remote)
            || ! $this->productMatches($remote, $remote_id, $fingerprint, ['archived'])
        ) {
            return new \WP_Error('archive_response_invalid');
        }

        $this->log('info', 'archive_success', $product_id, '', $remote_id);

        return [
            'success' => true,
            'message' => __('Paddle product archived.', 'arraysubs'),
        ];
    }

    /**
     * Validate an exact fingerprinted Paddle product response.
     *
     * @param array    $product      Paddle product response.
     * @param string   $product_id   Expected Paddle product ID.
     * @param string   $fingerprint  Expected ownership fingerprint.
     * @param string[] $statuses     Allowed product statuses.
     * @return bool
     */
    private function productMatches(
        array $product,
        string $product_id,
        string $fingerprint,
        array $statuses
    ): bool {
        $custom_data = is_array($product['custom_data'] ?? null)
            ? $product['custom_data']
            : [];

        return $this->isProductId($product_id)
            && hash_equals($product_id, (string) ($product['id'] ?? ''))
            && in_array(sanitize_key((string) ($product['status'] ?? '')), $statuses, true)
            && hash_equals(
                $fingerprint,
                (string) ($custom_data['arraysubs_product_fingerprint'] ?? '')
            );
    }

    /**
     * Check whether the exact current-environment binding is complete.
     *
     * @param \WC_Product $product WooCommerce product.
     * @return bool
     */
    public function isProductSynced(\WC_Product $product): bool
    {
        $product_id = (string) $product->get_meta(self::productMetaKey($this->environment), true);
        $price_id   = (string) $product->get_meta(self::priceMetaKey($this->environment), true);
        $synced_at  = (int) $product->get_meta(self::syncedMetaKey($this->environment), true);
        $binding    = $product->get_meta(self::priceBindingMetaKey($this->environment), true);
        $product_binding = $product->get_meta(
            self::productBindingMetaKey($this->environment),
            true
        );

        if (
            ! $this->isProductId($product_id)
            || ! is_array($binding)
            || ! is_array($product_binding)
        ) {
            return false;
        }

        $contract = $this->buildRecurringContract($product, $product_id);
        if (is_wp_error($contract)) {
            return false;
        }

        $fingerprint = hash('sha256', (string) wp_json_encode($contract));
        $product_fingerprint = hash(
            'sha256',
            (string) wp_json_encode([
                'version'       => self::BINDING_VERSION,
                'environment'   => $this->environment,
                'site_url'      => arraysubs_get_site_identity_key(),
                'wc_product_id' => (int) $product->get_id(),
            ])
        );

        return $this->isPriceId($price_id)
            && $synced_at > 0
            && 'ready' === (string) ($product_binding['state'] ?? '')
            && hash_equals(
                $this->environment,
                (string) ($product_binding['environment'] ?? '')
            )
            && hash_equals(
                $product_fingerprint,
                (string) ($product_binding['fingerprint'] ?? '')
            )
            && hash_equals($product_id, (string) ($product_binding['product_id'] ?? ''))
            && '' === (string) ($product_binding['owner_token'] ?? '')
            && 'ready' === (string) ($binding['state'] ?? '')
            && $this->bindingMatches($binding, $fingerprint, $contract)
            && hash_equals($price_id, (string) ($binding['price_id'] ?? ''));
    }

    /**
     * Return the exact locally committed price for the current product contract.
     *
     * This deliberately performs no provider request. Checkout can rely on the
     * authenticated durable binding created during product save without turning
     * every purchase into a Paddle catalogue-management dependency.
     *
     * @param \WC_Product $product WooCommerce product.
     * @return string Paddle price ID, or an empty string when not ready.
     */
    public function getReadyPriceId(\WC_Product $product): string
    {
        $product->read_meta_data(true);

        if (! $this->isProductSynced($product)) {
            return '';
        }

        return (string) $product->get_meta(self::priceMetaKey($this->environment), true);
    }

    /**
     * Build a failure response and write a sanitized log entry.
     *
     * @param int    $product_id WooCommerce product ID.
     * @param string $code       Internal failure code.
     * @param string $message    Translated safe message.
     * @return array
     */
    private function failure(int $product_id, string $code, string $message): array
    {
        $this->log('error', 'failure', $product_id, $code);

        return [
            'success'           => false,
            'remote_product_id' => '',
            'remote_price_id'   => '',
            'message'           => $message,
        ];
    }

    /**
     * Write a credential-safe Paddle catalogue log entry.
     *
     * @param string $level             Log level.
     * @param string $phase             Synchronization phase.
     * @param int    $product_id        WooCommerce product ID.
     * @param string $code              Sanitized internal code.
     * @param string $remote_product_id Verified Paddle product ID.
     * @param string $remote_price_id   Verified Paddle price ID.
     * @return void
     */
    private function log(
        string $level,
        string $phase,
        int $product_id,
        string $code = '',
        string $remote_product_id = '',
        string $remote_price_id = ''
    ): void {
        if (! function_exists('wc_get_logger')) {
            return;
        }

        $fields = [
            'phase=' . sanitize_key($phase),
            'product=' . max(0, $product_id),
            'environment=' . $this->environment,
        ];

        if ('' !== $code) {
            $fields[] = 'code=' . sanitize_key($code);
        }
        if ($this->isProductId($remote_product_id)) {
            $fields[] = 'remote_product=' . $remote_product_id;
        }
        if ($this->isPriceId($remote_price_id)) {
            $fields[] = 'remote_price=' . $remote_price_id;
        }

        wc_get_logger()->log(
            in_array($level, ['debug', 'info', 'notice', 'warning', 'error'], true) ? $level : 'error',
            'Paddle catalogue sync ' . implode(' ', $fields),
            ['source' => 'arraysubs_paddle_sync']
        );
    }

    /**
     * Format a decimal amount in Paddle minor units.
     *
     * @param string $amount   Decimal amount.
     * @param string $currency Currency code.
     * @return string
     */
    private function formatAmountForPaddle(string $amount, string $currency): string
    {
        $zero_decimal = [
            'BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW', 'MGA', 'PYG',
            'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF',
        ];

        if (in_array(strtoupper($currency), $zero_decimal, true)) {
            return (string) (int) round((float) $amount);
        }

        return (string) (int) round((float) $amount * 100);
    }

    /**
     * Validate a Paddle product ID.
     *
     * @param string $product_id Candidate ID.
     * @return bool
     */
    private function isProductId(string $product_id): bool
    {
        return 1 === preg_match('/^pro_[A-Za-z0-9_-]+$/D', $product_id);
    }

    /**
     * Validate a Paddle price ID.
     *
     * @param string $price_id Candidate ID.
     * @return bool
     */
    private function isPriceId(string $price_id): bool
    {
        return 1 === preg_match('/^pri_[A-Za-z0-9_-]+$/D', $price_id);
    }

    /**
     * Normalize a Paddle environment name.
     *
     * @param string $environment Environment name.
     * @return string
     */
    private static function normalizeEnvironment(string $environment): string
    {
        return 'production' === $environment ? 'production' : 'sandbox';
    }
}
