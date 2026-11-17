<?php

/**
 * Current store setup facts, independent of the dashboard reporting cache.
 *
 * @package ArraySubs\Features\MainAdmin\Support\Overview
 */

namespace ArraySubs\Features\MainAdmin\Support\Overview;

use ArraySubs\Features\AutomaticPayments\Services\GatewayRegistry;

defined('ABSPATH') || exit;

class Onboarding
{
    public const OPTION_DISMISSED = 'arraysubs_onboarding_dismissed';

    /**
     * Each task is evaluated independently; there is no required sequence.
     *
     * @return array<string, bool>
     */
    public static function snapshot(): array
    {
        return [
            'dismissed' => (bool) get_option(self::OPTION_DISMISSED, false),
            'settings' => (int) get_option('arraysubs_settings_last_saved_at', 0) > 0,
            'product'  => arraysubs_has_subscription_products(),
            'payment'  => self::hasConfiguredAutomaticGateway(),
        ];
    }

    /**
     * Setup is complete when an automatic gateway is enabled and configured.
     * Checkout availability can vary with cart/currency and is not a setup task.
     *
     * @return bool
     */
    private static function hasConfiguredAutomaticGateway(): bool
    {
        foreach (GatewayRegistry::getAll() as $gateway) {
            if ($gateway->isGatewayEnabled() && !$gateway->gatewayNeedsSetup()) {
                return true;
            }
        }

        return false;
    }
}
