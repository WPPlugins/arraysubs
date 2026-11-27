<?php

/**
 * Gateway Registry
 *
 * Collects ArraySubs automatic payment gateways and delegates.
 *
 * @package ArraySubs\Features\AutomaticPayments\Services
 * @since 1.0.0
 */

namespace ArraySubs\Features\AutomaticPayments\Services;

defined('ABSPATH') || exit;

use ArraySubs\Features\AutomaticPayments\Abstracts\AbstractArraySubsGateway;
use ArraySubs\Features\AutomaticPayments\Contracts\AutomaticGatewayContract;

/**
 * Gateway Registry Service
 */
class GatewayRegistry
{
    /**
     * Cached gateway instances for current request.
     *
     * @var array<string, AutomaticGatewayContract>|null
     */
    private static ?array $cache = null;

    /**
     * Cached host-gateway alias → canonical slug map for current request.
     *
     * @var array<string, string>|null
     */
    private static ?array $alias_cache = null;

    /**
     * Get all registered ArraySubs gateways.
     *
     * @return array<string, AutomaticGatewayContract>
     */
    public static function getAll(): array
    {
        if (null !== self::$cache) {
            return self::$cache;
        }

        self::$cache = [];

        $wc_gateways = \function_exists('WC') && \WC()->payment_gateways()
            ? \WC()->payment_gateways()->payment_gateways()
            : [];

        foreach ($wc_gateways as $gateway) {
            if ($gateway instanceof AbstractArraySubsGateway) {
                self::$cache[$gateway->id] = $gateway;
            }
        }

        /**
         * Register non-WooCommerce automatic gateway delegates.
         *
         * The first argument is intentionally passed by reference so delegates
         * can add themselves without maintaining a parallel global registry.
         *
         * @param array<string, AutomaticGatewayContract> $gateways Registered gateways.
         */
        $registered_gateways =& self::$cache;
        \call_user_func('do_action_ref_array', 'arraysubs_register_automatic_gateway', [&$registered_gateways]);

        return self::$cache;
    }

    /**
     * Get a specific ArraySubs gateway by slug.
     *
     * @param string $slug The gateway ID/slug.
     * @return AutomaticGatewayContract|null
     */
    public static function get(string $slug): ?AutomaticGatewayContract
    {
        $gateways = self::getAll();
        $normalized_slug = self::normalizeSlug($slug, $gateways);

        return $normalized_slug ? ($gateways[$normalized_slug] ?? null) : null;
    }

    /**
     * Check if a specific gateway is registered and enabled.
     *
     * @param string $slug The gateway ID/slug.
     * @return bool
     */
    public static function isRegistered(string $slug): bool
    {
        $gateway = self::get($slug);
        return null !== $gateway && $gateway->isGatewayEnabled();
    }

    /**
     * Whether a slug only resolves through a host-gateway alias.
     *
     * A subscription created before a delegate existed carries the host
     * gateway's own payment-method ID and no stored credential. Callers that
     * decide whether a subscription is on automatic payments must treat those
     * differently from a subscription that genuinely opted in, otherwise the
     * upgrade alone would reclassify them.
     *
     * @param string $slug Requested slug.
     * @return bool
     */
    public static function isAlias(string $slug): bool
    {
        $gateways = self::getAll();
        $slug     = self::sanitizeKey($slug);

        if ('' === $slug || isset($gateways[$slug])) {
            return false;
        }

        return isset(self::aliasMap($gateways)[$slug]);
    }

    /**
     * Every host-gateway alias → canonical slug pair currently declared.
     *
     * A subscription written before a delegate claimed its host gateway can
     * still carry the host's own payment-method ID (`stripe_sepa_debit`,
     * `mollie_wc_gateway_directdebit`); callers that query stored routing
     * keys need these alongside the canonical slugs.
     *
     * @return array<string, string> Alias slug → canonical gateway slug.
     */
    public static function getAliasMap(): array
    {
        return self::aliasMap(self::getAll());
    }

    /**
     * Check if any ArraySubs gateways are registered and enabled.
     *
     * @return bool
     */
    public static function hasEnabledGateways(): bool
    {
        foreach (self::getAll() as $gateway) {
            if ($gateway->isGatewayEnabled()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Clear the cached gateway list.
     * Useful for testing or after gateway configuration changes.
     *
     * @return void
     */
    public static function clearCache(): void
    {
        self::$cache       = null;
        self::$alias_cache = null;
    }

    /**
     * Normalize a requested slug to a registered gateway ID.
     *
     * Supports current slugs such as `stripe` alongside legacy IDs like
     * older prefixed Stripe IDs, plus host-gateway aliases declared by
     * delegates (see aliasMap()).
     *
     * @param string                                  $slug     Requested slug.
     * @param array<string, AutomaticGatewayContract> $gateways Registered gateways.
     * @return string
     */
    private static function normalizeSlug(string $slug, array $gateways): string
    {
        $slug = self::sanitizeKey($slug);

        if (isset($gateways[$slug])) {
            return $slug;
        }

        $aliases = self::aliasMap($gateways);
        if (isset($aliases[$slug]) && isset($gateways[$aliases[$slug]])) {
            return $aliases[$slug];
        }

        if (0 === \strpos($slug, 'arraysubs_')) {
            $unprefixed_slug = \substr($slug, 10);
            return isset($gateways[$unprefixed_slug]) ? $unprefixed_slug : '';
        }

        $prefixed_slug = 'arraysubs_' . $slug;

        return isset($gateways[$prefixed_slug]) ? $prefixed_slug : '';
    }

    /**
     * Build the host-gateway alias → canonical slug map.
     *
     * A delegate that rides a third-party WooCommerce gateway is registered
     * once under its own canonical slug, so `getAll()` (and therefore the
     * gateway health dashboard) lists it exactly once. The WooCommerce
     * payment-method IDs it is responsible for — `mollie_wc_gateway_creditcard`,
     * `mollie_wc_gateway_directdebit`, … — are declared separately through the
     * optional `getGatewayAliases()` method and resolved here.
     *
     * The method is duck-typed rather than added to AutomaticGatewayContract
     * so existing gateways stay valid without changes.
     *
     * @param array<string, AutomaticGatewayContract> $gateways Registered gateways.
     * @return array<string, string>
     */
    private static function aliasMap(array $gateways): array
    {
        if (null !== self::$alias_cache) {
            return self::$alias_cache;
        }

        self::$alias_cache = [];

        foreach ($gateways as $canonical_slug => $gateway) {
            if (! \method_exists($gateway, 'getGatewayAliases')) {
                continue;
            }

            foreach ((array) $gateway->getGatewayAliases() as $alias) {
                $alias = self::sanitizeKey((string) $alias);

                // A real registration always wins over an alias, and the first
                // delegate to claim an alias keeps it.
                if ('' === $alias || isset($gateways[$alias]) || isset(self::$alias_cache[$alias])) {
                    continue;
                }

                self::$alias_cache[$alias] = (string) $canonical_slug;
            }
        }

        return self::$alias_cache;
    }

    /**
     * Sanitize a gateway key using WordPress when available.
     *
     * @param string $value Raw key value.
     * @return string
     */
    private static function sanitizeKey(string $value): string
    {
        if (! \function_exists('sanitize_key')) {
            return \strtolower(\preg_replace('/[^a-z0-9_\-]/', '', $value) ?? '');
        }

        return (string) \call_user_func('sanitize_key', $value);
    }
}
