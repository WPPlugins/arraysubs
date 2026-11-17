<?php

namespace ArraySubs\Supports\Translation;

defined('ABSPATH') || exit;

/**
 * Request-language integration for Polylang (free). Polylang resolves the page
 * language from the URL only, so WooCommerce AJAX, REST and background requests
 * need help to run in the visitor's language. Every hook stands down when
 * Polylang for WooCommerce (PLLWC) owns that behaviour.
 */
final class PolylangRequests
{
    private static bool $guardsRegistered = false;

    /** The language defineRestLanguage() gave this REST request (frontend referer or explicit `lang`). */
    private ?\PLL_Language $restLanguage = null;

    /**
     * Polylang decides its AJAX context and the page language at plugins_loaded 1,
     * before ArraySubs boots. arraysubs.php calls this at file load so the two
     * guards exist by then; they stand down while TranslatePress is loaded.
     */
    public static function registerEarly(): void
    {
        if (self::$guardsRegistered) {
            return;
        }
        self::$guardsRegistered = true;
        add_filter('pll_is_ajax_on_front', [self::class, 'backgroundRunnerIsAdmin']);
        add_filter('pll_get_current_language', [self::class, 'ajaxLanguageFromReferer']);
    }

    public function register(): void
    {
        self::registerEarly();
        add_filter('woocommerce_ajax_get_endpoint', [$this, 'localizeAjaxEndpoint'], 10, 2);
        add_action('init', [$this, 'defineRestLanguage'], 1);
        // Not the shop page: products stay single-language without Polylang for
        // WooCommerce, so the product archive only exists at the original shop URL.
        foreach (['myaccount', 'cart', 'checkout', 'terms'] as $page) {
            add_filter('woocommerce_get_' . $page . '_page_id', [$this, 'translatePageId']);
        }
    }

    /** The current frontend language, or null in admin, REST, cron and when none is set. */
    public function frontendLanguage(): ?\PLL_Language
    {
        if (!function_exists('PLL') || empty($GLOBALS['polylang']) || !(PLL() instanceof \PLL_Frontend)) {
            return null;
        }
        $language = PLL()->curlang;
        return $language instanceof \PLL_Language ? $language : null;
    }

    /**
     * woocommerce_ajax_get_endpoint: carry the page language in the wc-ajax URL.
     *
     * WooCommerce builds `/?wc-ajax=%%endpoint%%` from the relative home URL,
     * which Polylang never prefixes, so every update_order_review, fragments and
     * checkout request would run in the default language.
     *
     * @param mixed $url
     * @param mixed $request The raw wc-ajax value, such as the `%%endpoint%%` placeholder.
     * @return mixed
     */
    public function localizeAjaxEndpoint($url, $request = '')
    {
        $language = $this->frontendLanguage();
        if (self::delegated() || !$language || !is_string($url) || $url === '') {
            return $url;
        }
        // The plain-permalink model adds `lang` with add_query_arg(), which would
        // encode the placeholder WooCommerce's scripts replace. Localize the URL
        // without wc-ajax and append the raw value again, as PLLWC does.
        $base = remove_query_arg('wc-ajax', $url);
        $links = PLL()->links_model;
        if ($links instanceof \PLL_Links_Abstract_Domain && strpos($base, '://') === false) {
            // Domain and subdomain models swap hosts, so a relative URL is rebuilt on the language home.
            $home_path = trailingslashit((string) wp_parse_url($links->home, PHP_URL_PATH));
            if (strpos($base, $home_path) !== 0) {
                return $url;
            }
            $base = $links->home_url($language) . substr($base, strlen($home_path));
        } else {
            $base = $links->add_language_to_link($base, $language);
        }
        return add_query_arg('wc-ajax', is_scalar($request) ? (string) $request : '', $base);
    }

    /**
     * pll_get_current_language: wc-ajax and admin-ajax requests that resolved to
     * the default language (or none) take the language of the referring page,
     * unless the request names its language with a `lang` parameter.
     *
     * @param mixed $language PLL_Language|false
     * @return mixed
     */
    public static function ajaxLanguageFromReferer($language)
    {
        if (self::delegated() || !self::isAjaxRequest() || self::requestedSlug() !== '' || ($language instanceof \PLL_Language && !$language->is_default)) {
            return $language;
        }
        $slug = self::refererSlug();
        $resolved = $slug !== '' ? PLL()->model->get_language($slug) : false;
        return $resolved instanceof \PLL_Language ? $resolved : $language;
    }

    /**
     * init 1 in REST requests: Polylang defines a language only from a `lang`
     * param, at rest_pre_dispatch. A frontend referer gives Store API and
     * arraysubs/v1 requests the visitor language early enough for gettext,
     * pll__() and the block checkout field registration at init 20.
     */
    public function defineRestLanguage(): void
    {
        if (self::delegated() || !function_exists('PLL') || empty($GLOBALS['polylang']) || !(PLL() instanceof \PLL_REST_Request)) {
            return;
        }
        if (PLL()->curlang instanceof \PLL_Language || !PLL()->model->has_languages()) {
            return;
        }
        $referer = wp_get_referer();
        $referer = is_string($referer) ? $referer : '';
        $requested = self::requestedSlug();
        if ($requested !== '') {
            // Our own JS appends lang=<slug>; define it now so gettext and the
            // init 20 block checkout registration run in that language too.
            // Polylang's block editor also sends `lang`: admin screens stay with
            // Polylang's own rest_pre_dispatch handler and the admin's locale.
            if ($referer !== '' && $this->isSiteUrl($referer) && $this->isAdminPath($referer)) {
                return;
            }
            $language = PLL()->model->get_language($requested);
        } else {
            if ($referer === '' || !$this->isFrontendUrl($referer)) {
                return;
            }
            $language = $this->refererLanguage($referer);
        }
        if (!$language instanceof \PLL_Language) {
            return;
        }
        // Polylang's own rest_pre_dispatch handler reads the request's `lang` and must agree.
        $_GET['lang'] = $language->slug;
        $_REQUEST['lang'] = $language->slug;
        PLL()->curlang = $language;
        $this->restLanguage = $language;
        $this->useRequestLocale();
        /** This action is documented in polylang/src/frontend/choose-lang.php */
        do_action('pll_language_defined', $language->slug, $language);
    }

    /**
     * locale, determine_locale: the REST request language, the way Polylang
     * filters the locale on the frontend; it also wins over the `_locale=user`
     * profile locale apiFetch requests ask for. It runs before WP_Locale_Switcher
     * (10), so switch_to_locale() still wins while something is switched.
     *
     * @param mixed $locale
     * @return mixed
     */
    public function filterLocale($locale)
    {
        return $this->restLanguage instanceof \PLL_Language ? $this->restLanguage->locale : $locale;
    }

    /**
     * restore_previous_locale: once nothing is switched, WP_Locale_Switcher
     * reloads the locale it captured before init, not this request's; reload the
     * request locale over it.
     *
     * @param mixed $locale The locale the switcher restored.
     */
    public function reloadRequestLocale($locale): void
    {
        if (!is_locale_switched() && $locale !== determine_locale()) {
            $this->loadTranslations(determine_locale());
        }
    }

    /**
     * woocommerce_get_{page}_page_id: the visitor-language translation of the
     * WooCommerce page, so is_account_page()/is_checkout(), endpoint URLs and
     * wc_get_page_permalink() follow the language. REST requests map only with
     * the language defineRestLanguage() gave them (block checkout order-received
     * redirect, Early Renew order-pay link), never when referred from admin.
     *
     * @param mixed $page_id
     * @return mixed
     */
    public function translatePageId($page_id)
    {
        $language = $this->frontendLanguage() ?? $this->restLanguage;
        if (self::delegated() || !$language || !function_exists('pll_get_post') || (int) $page_id <= 0) {
            return $page_id;
        }
        $translated = (int) pll_get_post((int) $page_id, $language);
        return $translated > 0 ? $translated : $page_id;
    }

    /**
     * pll_is_ajax_on_front: Action Scheduler's async runner is a background
     * request; it must boot the admin context instead of inheriting the
     * triggering admin's cookie language.
     *
     * @param mixed $on_front
     * @return mixed
     */
    public static function backgroundRunnerIsAdmin($on_front)
    {
        if (self::delegated()) {
            return $on_front;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- request type detection only.
        $action = isset($_REQUEST['action']) && is_string($_REQUEST['action']) ? sanitize_key(wp_unslash($_REQUEST['action'])) : '';
        return $action === 'as_async_request_queue_runner' ? false : $on_front;
    }

    /**
     * Filter the locale for the rest of the request instead of pushing a
     * switch_to_locale() entry: WooCommerce's email switch/restore pair would pop
     * that entry, and the switch fails for languages without a core pack.
     */
    private function useRequestLocale(): void
    {
        $previous = determine_locale();
        add_filter('locale', [$this, 'filterLocale'], 5);
        add_filter('determine_locale', [$this, 'filterLocale'], 5);
        add_action('restore_previous_locale', [$this, 'reloadRequestLocale'], PHP_INT_MAX);
        if (determine_locale() !== $previous) {
            $this->loadTranslations(determine_locale());
        }
    }

    /** Reload loaded catalogs for a filtered locale, as WP_Locale_Switcher::change_locale() does. */
    private function loadTranslations(string $locale): void
    {
        global $l10n;
        $domains = $l10n ? array_keys($l10n) : [];
        load_default_textdomain($locale);
        foreach ($domains as $domain) {
            if ($domain !== 'default') {
                unload_textdomain($domain, true);
                get_translations_for_domain($domain);
            }
        }
        $GLOBALS['wp_locale'] = new \WP_Locale();
        \WP_Translation_Controller::get_instance()->set_locale($locale);
        if (($GLOBALS['phpmailer'] ?? null) instanceof \WP_PHPMailer) {
            $GLOBALS['phpmailer']->setLanguage();
        }
        /** This action is documented in wp-includes/class-wp-locale-switcher.php */
        do_action('change_locale', $locale);
    }

    /**
     * The language of a frontend referer. URL modes: its URL language, else the
     * hidden default. With the language set from content (force_lang 0) URLs
     * carry none, so the referring post decides; anything else stays undefined.
     *
     * @return \PLL_Language|false
     */
    private function refererLanguage(string $referer)
    {
        $slug = (string) PLL()->links_model->get_language_from_url($referer);
        if ($slug !== '') {
            return PLL()->model->get_language($slug);
        }
        if ((int) PLL()->options['force_lang'] > 0) {
            return !empty(PLL()->options['hide_default']) ? PLL()->model->get_default_language() : false;
        }
        $post_id = url_to_postid($referer);
        $slug = $post_id > 0 && function_exists('pll_get_post_language') ? pll_get_post_language($post_id) : false;
        return is_string($slug) && $slug !== '' ? PLL()->model->get_language($slug) : false;
    }

    /**
     * Polylang for WooCommerce owns request-language behaviour when it is active,
     * and TranslatePress takes precedence while both multilingual plugins load.
     */
    private static function delegated(): bool
    {
        return defined('PLLWC_VERSION') || class_exists('TRP_Translate_Press', false);
    }

    private static function isAjaxRequest(): bool
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- request type detection only.
        return isset($_GET['wc-ajax']) || wp_doing_ajax();
    }

    /** The language the request names with a `lang` parameter, or ''. */
    private static function requestedSlug(): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- language selection only.
        return isset($_REQUEST['lang']) && is_string($_REQUEST['lang']) ? sanitize_key(wp_unslash($_REQUEST['lang'])) : '';
    }

    private static function refererSlug(): string
    {
        $referer = wp_get_referer();
        if (!is_string($referer) || $referer === '' || !function_exists('PLL')) {
            return '';
        }
        return (string) PLL()->links_model->get_language_from_url($referer);
    }

    /** Same site (any language host), outside wp-admin and wp-login.php. */
    private function isFrontendUrl(string $url): bool
    {
        return $this->isSiteUrl($url) && !$this->isAdminPath($url);
    }

    /** A URL on one of the site's language hosts. */
    private function isSiteUrl(string $url): bool
    {
        $host = wp_parse_url($url, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return false;
        }
        $strip = static fn(string $value): string => strtolower(preg_replace('/^www\./i', '', $value) ?? $value);
        $hosts = array_map($strip, array_filter((array) PLL()->links_model->get_hosts(), 'is_string'));
        return in_array($strip($host), $hosts, true);
    }

    /** wp-admin or wp-login.php. */
    private function isAdminPath(string $url): bool
    {
        $path = (string) wp_parse_url($url, PHP_URL_PATH);
        $admin_path = untrailingslashit((string) wp_parse_url(admin_url(), PHP_URL_PATH));
        return $admin_path !== '' && (strpos($path, $admin_path . '/') === 0 || $path === $admin_path)
            || str_contains($path, 'wp-login.php');
    }
}
