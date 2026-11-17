<?php

namespace ArraySubs\Supports\Translation;

use ArraySubs\Supports\DynamicTranslations;

defined('ABSPATH') || exit;

/**
 * Resolve the one saved-text provider for this request.
 *
 * Both multilingual plugins are final once ArraySubs boots (plugins_loaded 10),
 * so detection reads their state directly; never hook pll_init from here.
 */
final class Providers
{
    private static bool $resolved = false;
    private static ?ProviderInterface $active = null;

    /** Boot::__construct: register the active provider's hooks, the Polylang strings registry, the REST bridge and the conflict notice. */
    public static function boot(): void
    {
        $provider = self::active();
        if ($provider) {
            $provider->registerHooks();
        }
        // Polylang's "Clean strings translation database" drops every string not
        // registered, so keys saved earlier stay listed whichever provider is active.
        if (self::polylangLoaded()) {
            add_filter('pll_get_strings', [new PolylangStrings(), 'registerStrings']);
        }
        new DynamicTranslations();
        if (is_admin() && self::conflict()) {
            new ConflictNotice();
        }
    }

    /** Cached per request. Precedence: TranslatePress, then Polylang, then none. */
    public static function active(): ?ProviderInterface
    {
        if (!self::$resolved) {
            self::$resolved = true;
            $candidates = [];
            if (self::translatePressActive()) {
                $candidates[] = new TranslatePressProvider();
            }
            if (self::polylangActive()) {
                $candidates[] = new PolylangProvider();
            }
            /**
             * Choose the saved-text provider for this request.
             *
             * @param ProviderInterface|null $provider   Detected provider, highest precedence first.
             * @param ProviderInterface[]    $candidates Every active provider in precedence order.
             */
            $provider = apply_filters('arraysubs_translation_provider', $candidates[0] ?? null, $candidates);
            self::$active = $provider instanceof ProviderInterface ? $provider : null;
        }
        return self::$active;
    }

    /** TranslatePress and Polylang are both active. */
    public static function conflict(): bool
    {
        return self::translatePressActive() && self::polylangLoaded();
    }

    /**
     * The one gate for the translate icon and the translations REST routes: the
     * ArraySubs admin rule plus the provider's own translator capability, since
     * dictionary rows are shared with everything the provider translates.
     */
    public static function userCanTranslate(): bool
    {
        $provider = self::active();
        return $provider !== null
            && (current_user_can('manage_woocommerce') || current_user_can('manage_options'))
            && $provider->canTranslate();
    }

    /**
     * Runtime data for the translate control (admin app and Elementor host).
     * Languages are listed only for users who pass userCanTranslate(), so others get no icon.
     *
     * adminLanguage is the target language picked in the provider's admin switcher
     * (Polylang's top bar); admin screens then show translatable fields in it.
     * conflict is reported only to users who can deactivate a plugin, as ConflictNotice does.
     *
     * @return array{provider: string|null, languages: array<int, array{code: string, name: string, locale: string}>, sourceLanguage: array{code: string, name: string, locale: string}|null, adminLanguage: array{code: string, name: string, locale: string}|null, conflict: bool}
     */
    public static function env(): array
    {
        $provider = self::active();
        $metadata = $provider ? $provider->metadata() : [];
        $usable = $provider && !empty($metadata['available']) && self::userCanTranslate();
        return [
            'provider' => $provider ? $provider->id() : null,
            'languages' => $usable ? $metadata['languages'] : [],
            'sourceLanguage' => $usable ? $metadata['source_language'] : null,
            'adminLanguage' => $usable ? $provider->adminLanguage() : null,
            'conflict' => self::conflict() && current_user_can('manage_options'),
        ];
    }

    /** @internal Forget the resolved provider so a test can change plugin state between scenarios. */
    public static function reset(): void
    {
        self::$resolved = false;
        self::$active = null;
    }

    private static function translatePressActive(): bool
    {
        return class_exists('TRP_Translate_Press', false) && defined('TRP_PLUGIN_VERSION');
    }

    /** Polylang booted a context (api.php loaded); on the frontend with zero languages it does not. */
    private static function polylangLoaded(): bool
    {
        return defined('POLYLANG_ACTIVE') && function_exists('PLL') && !empty($GLOBALS['polylang']);
    }

    private static function polylangActive(): bool
    {
        return self::polylangLoaded() && PLL()->model->has_languages();
    }
}
