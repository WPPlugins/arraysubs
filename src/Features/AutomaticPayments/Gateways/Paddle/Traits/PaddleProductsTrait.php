<?php

/**
 * Paddle Products Trait
 *
 * Split from PaddleGateway.php — verbatim method moves only, no logic changes.
 *
 * @package ArraySubs\Features\AutomaticPayments\Gateways\Paddle\Traits
 */

namespace ArraySubs\Features\AutomaticPayments\Gateways\Paddle\Traits;

defined('ABSPATH') || exit;

use ArraySubs\Features\AutomaticPayments\Gateways\Paddle\PaddleProductSync;
use ArraySubs\Features\AutomaticPayments\Gateways\Paddle\PaddleTaxResolver;

trait PaddleProductsTrait
{
    /**
     * Sync a WooCommerce product to Paddle's catalog.
     *
     * @param \WC_Product $product The product to sync.
     * @return array{success: bool, remote_product_id: string, message: string, raw: array}
     */
    public function syncProduct(\WC_Product $product): array
    {
        $result = $this->getProductSync()->syncProduct($product);

        return [
            'success'           => $result['success'],
            'remote_product_id' => $result['remote_product_id'] ?? '',
            'message'           => $result['message'],
            'raw'               => [],
        ];
    }

    /**
     * Archive a product from Paddle's catalog.
     *
     * @param \WC_Product $product The product to delete remotely.
     * @return array{success: bool, message: string, raw: array}
     */
    public function deleteRemoteProduct(\WC_Product $product): array
    {
        $result = $this->getProductSync()->archiveProduct($product);

        return [
            'success' => $result['success'],
            'message' => $result['message'],
            'raw'     => [],
        ];
    }

    /**
     * Get or create a Paddle product ID for a WC product (for non-subscription one-time items).
     *
     * @param \WC_Product $product The WooCommerce product.
     * @return string Paddle product ID or empty string.
     */
    private function getOrCreatePaddleProductId(\WC_Product $product): string
    {
        $environment = $this->getPaddleEnvironment();
        $result = $this->withPaddleRecurringPriceLock(
            $environment,
            (int) $product->get_id(),
            function () use ($product): string {
                return $this->resolvePaddleProductIdUnderLock($product);
            }
        );

        return is_string($result) ? $result : '';
    }

    /**
     * Resolve one current-environment Paddle product while holding its lock.
     *
     * Product creation is non-idempotent. A durable creating marker is written
     * before POST, and every retry reconciles the exact remote fingerprint
     * before another create can be considered.
     *
     * @param \WC_Product $product WooCommerce product.
     * @return string Exact Paddle product ID, or an empty string.
     */
    private function resolvePaddleProductIdUnderLock(\WC_Product $product): string
    {
        $fresh_product = wc_get_product($product->get_id());
        if (! $fresh_product instanceof \WC_Product) {
            return '';
        }

        $fresh_product->read_meta_data(true);
        $environment = $this->getPaddleEnvironment();
        $fingerprint = hash(
            'sha256',
            (string) wp_json_encode([
                'version'       => 1,
                'environment'   => $environment,
                'site_url'      => arraysubs_get_site_identity_key(),
                'wc_product_id' => (int) $fresh_product->get_id(),
            ])
        );
        $binding_key = PaddleProductSync::productBindingMetaKey($environment);
        $binding = $fresh_product->get_meta($binding_key, true);
        $binding = is_array($binding) ? $binding : [];
        $stored_product_id = trim((string) ($binding['product_id'] ?? ''));

        if (
            'ready' === (string) ($binding['state'] ?? '')
            && hash_equals($environment, (string) ($binding['environment'] ?? ''))
            && hash_equals($fingerprint, (string) ($binding['fingerprint'] ?? ''))
            && 1 === preg_match('/^pro_[A-Za-z0-9_-]+$/D', $stored_product_id)
            && '' === (string) ($binding['owner_token'] ?? '')
        ) {
            $remote = $this->getApi()->getProduct($stored_product_id);

            if (
                ! is_wp_error($remote)
                && $this->paddleProductObjectMatches(
                    (array) $remote,
                    $stored_product_id,
                    $fingerprint
                )
            ) {
                return $this->persistPaddleProductBinding(
                    $fresh_product,
                    $binding_key,
                    $environment,
                    $fingerprint,
                    $stored_product_id,
                    'ready',
                    ''
                ) ? $stored_product_id : '';
            }

            return '';
        }

        $remote_products = $this->getApi()->listAllProducts(['status' => 'active']);
        if (is_wp_error($remote_products)) {
            return '';
        }

        $matches = [];
        foreach ((array) $remote_products as $remote_product) {
            if (
                is_array($remote_product)
                && $this->paddleProductObjectMatches(
                    $remote_product,
                    (string) ($remote_product['id'] ?? ''),
                    $fingerprint
                )
            ) {
                $matches[] = (string) $remote_product['id'];
            }
        }
        $matches = array_values(array_unique($matches));

        if (1 === count($matches)) {
            return $this->persistPaddleProductBinding(
                $fresh_product,
                $binding_key,
                $environment,
                $fingerprint,
                $matches[0],
                'ready',
                ''
            ) ? $matches[0] : '';
        }

        if (
            ! empty($matches)
            || 'creating' === (string) ($binding['state'] ?? '')
        ) {
            return '';
        }

        $owner_token = wp_generate_uuid4();
        if (! $this->persistPaddleProductBinding(
            $fresh_product,
            $binding_key,
            $environment,
            $fingerprint,
            '',
            'creating',
            $owner_token
        )) {
            return '';
        }

        $result = $this->getApi()->createProduct([
            'name'         => $fresh_product->get_name(),
            'description'  => wp_strip_all_tags(substr(
                $fresh_product->get_short_description() ?: $fresh_product->get_description(),
                0,
                1000
            )),
            // Paddle remits tax on the seller's behalf using this field, so a
            // wrong value is a compliance problem rather than a cosmetic one.
            'tax_category' => PaddleTaxResolver::getTaxCategory($fresh_product),
            'custom_data'  => [
                'arraysubs_product_fingerprint' => $fingerprint,
            ],
        ]);

        if (is_wp_error($result)) {
            $error_data = $result->get_error_data();
            $status_code = is_array($error_data)
                ? (int) ($error_data['status_code'] ?? 0)
                : 0;

            if ($this->isDefinitivePaddleCreateFailure($status_code)) {
                $fresh_product->delete_meta_data($binding_key);
                $fresh_product->save_meta_data();
            }

            return '';
        }

        $product_id = (string) ($result['id'] ?? '');
        if (! $this->paddleProductObjectMatches((array) $result, $product_id, $fingerprint)) {
            return '';
        }

        return $this->persistPaddleProductBinding(
            $fresh_product,
            $binding_key,
            $environment,
            $fingerprint,
            $product_id,
            'ready',
            ''
        ) ? $product_id : '';
    }

    /**
     * Validate one exact Paddle product fingerprint.
     *
     * @param array  $product     Paddle product object.
     * @param string $product_id  Expected product ID.
     * @param string $fingerprint Expected fingerprint.
     * @return bool
     */
    private function paddleProductObjectMatches(
        array $product,
        string $product_id,
        string $fingerprint
    ): bool {
        $custom_data = is_array($product['custom_data'] ?? null)
            ? $product['custom_data']
            : [];

        return 1 === preg_match('/^pro_[A-Za-z0-9_-]+$/D', $product_id)
            && hash_equals($product_id, (string) ($product['id'] ?? ''))
            && 'active' === sanitize_key((string) ($product['status'] ?? ''))
            && hash_equals(
                $fingerprint,
                (string) ($custom_data['arraysubs_product_fingerprint'] ?? '')
            );
    }

    /**
     * Persist and verify an environment-scoped Paddle product transition.
     *
     * @param \WC_Product $product       Fresh product under lock.
     * @param string      $binding_key   Environment binding meta key.
     * @param string      $environment   Paddle environment.
     * @param string      $fingerprint   Immutable product fingerprint.
     * @param string      $product_id    Remote product ID.
     * @param string      $state         Creating or ready.
     * @param string      $owner_token   Creation owner token.
     * @return bool
     */
    private function persistPaddleProductBinding(
        \WC_Product $product,
        string $binding_key,
        string $environment,
        string $fingerprint,
        string $product_id,
        string $state,
        string $owner_token
    ): bool {
        $binding = [
            'state'       => sanitize_key($state),
            'environment' => sanitize_key($environment),
            'fingerprint' => sanitize_text_field($fingerprint),
            'product_id'  => sanitize_text_field($product_id),
            'owner_token' => sanitize_text_field($owner_token),
        ];
        $product->update_meta_data($binding_key, $binding);

        if ('ready' === $state) {
            $product->update_meta_data(
                PaddleProductSync::productMetaKey($environment),
                sanitize_text_field($product_id)
            );
        }

        $product->save_meta_data();
        $product->read_meta_data(true);
        $stored = $product->get_meta($binding_key, true);
        $stored = is_array($stored) ? $stored : [];

        return hash_equals($state, (string) ($stored['state'] ?? ''))
            && hash_equals($environment, (string) ($stored['environment'] ?? ''))
            && hash_equals($fingerprint, (string) ($stored['fingerprint'] ?? ''))
            && hash_equals($product_id, (string) ($stored['product_id'] ?? ''))
            && hash_equals($owner_token, (string) ($stored['owner_token'] ?? ''))
            && (
                'ready' !== $state
                || hash_equals(
                    $product_id,
                    (string) $product->get_meta(
                        PaddleProductSync::productMetaKey($environment),
                        true
                    )
                )
            );
    }

    /**
     * Determine whether Paddle definitively rejected a non-idempotent create.
     *
     * HTTP 408, 409, 425, 429, transport errors, and server errors remain
     * ambiguous because the provider may have accepted the request before the
     * caller observed the failure.
     *
     * @param int $status_code HTTP response status.
     * @return bool
     */
    private function isDefinitivePaddleCreateFailure(int $status_code): bool
    {
        return in_array($status_code, [400, 401, 403, 404, 405, 422], true);
    }
}
