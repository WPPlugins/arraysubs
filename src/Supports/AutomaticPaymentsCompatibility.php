<?php

namespace ArraySubs\Supports;

defined('ABSPATH') || exit;

/**
 * Preserve the former Pro automatic-payments namespace during the move to core.
 */
class AutomaticPaymentsCompatibility
{
    /**
     * Whether the legacy namespace autoloader has been registered.
     *
     * @var bool
     */
    private static $registered = false;

    /**
     * Legacy namespace loader so it can be moved ahead of a later Pro loader.
     *
     * ArraySubsPro registers its Composer loader while handling
     * `arraysubs_before_boot`, after core has installed this bridge. Composer
     * prepends that loader, so registering again from the new Pro Boot must
     * restore this bridge to the front before any legacy payment type loads.
     *
     * @var callable|null
     */
    private static $legacyAutoloader;

    /**
     * Register the legacy-to-core namespace bridge.
     *
     * The provider is deliberately excluded because constructing a second
     * provider would duplicate gateway, webhook, and renewal callbacks.
     *
     * @return void
     */
    public static function register(): void
    {
        if (self::$registered) {
            if (is_callable(self::$legacyAutoloader)) {
                spl_autoload_unregister(self::$legacyAutoloader);
                spl_autoload_register(self::$legacyAutoloader, true, true);
            }

            return;
        }

        self::$registered = true;

        $legacy_prefix   = 'ArraySubsPro\\Features\\AutomaticPayments\\';
        $core_prefix     = 'ArraySubs\\Features\\AutomaticPayments\\';
        $legacy_provider = $legacy_prefix . 'Provider';

        self::$legacyAutoloader =
            static function (string $class) use ($legacy_prefix, $core_prefix, $legacy_provider): void {
                if ($class === $legacy_provider || strpos($class, $legacy_prefix) !== 0) {
                    return;
                }

                $core_class = $core_prefix . substr($class, strlen($legacy_prefix));

                if (
                    (class_exists($core_class) || interface_exists($core_class))
                    && ! class_exists($class, false)
                    && ! interface_exists($class, false)
                ) {
                    class_alias($core_class, $class);
                }
            };

        spl_autoload_register(
            self::$legacyAutoloader,
            true,
            true
        );

        // PHP does not autoload the right-hand side of every instanceof/is_a
        // check. Materialize the former public contract immediately so core
        // gateway objects satisfy legacy type checks and parameter types.
        interface_exists(
            'ArraySubsPro\\Features\\AutomaticPayments\\Contracts\\AutomaticGatewayContract'
        );
    }

}
