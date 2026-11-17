<?php

namespace ArraySubs\Supports;

use ArraySubs\Supports\Translation\ProviderInterface;
use ArraySubs\Supports\Translation\Providers;

defined('ABSPATH') || exit;

/**
 * Translate customer presentation fields of REST responses without changing stored settings.
 *
 * Route-scoped display fields share one contract (filter arraysubs_translation_rest_fields).
 * TranslatePress receives them through its own REST configuration and translates after
 * serialization; a provider without an output pass has the response walked here.
 */
final class DynamicTranslations
{
    private const MAX_DEPTH = 8;

    private ?\WP_REST_Request $request = null;
    private ?ProviderInterface $provider;

    public function __construct()
    {
        $this->provider = Providers::active();
        // TranslatePress translates REST fields at priority 10. Capture the
        // actual request first so its native configuration stays route-scoped.
        add_filter('rest_pre_echo_response', [$this, 'captureRestRequest'], 9, 3);
        if ($this->provider && $this->provider->translatesOutput()) {
            add_filter('trp_rest_api_translation_config', [$this, 'restTranslationConfig']);
            add_filter('trp_rest_api_translation_max_depth', [$this, 'restTranslationDepth']);
        }
    }

    /** Remember the request; translate the serialized response for providers without an output pass. */
    public function captureRestRequest($result, $server, \WP_REST_Request $request)
    {
        $this->request = $request;
        if (!$this->provider || $this->provider->translatesOutput() || !is_array($result) || $this->provider->currentLanguage() === null) {
            return $result;
        }
        $fields = $this->restFields();
        return $fields === [] ? $result : $this->translateFields($result, $fields, 0);
    }

    /** Add only customer display fields for the current supported endpoint. */
    public function restTranslationConfig(array $config): array
    {
        $fields = $this->restFields();
        if ($fields === []) {
            return $config;
        }

        $route = $this->request->get_route();
        $existing = isset($config[$route]) && is_array($config[$route]) ? $config[$route] : [];

        // The provider matches patterns in order. This exact request route
        // must take precedence over any broader third-party route pattern.
        return [$route => array_values(array_unique(array_merge($existing, $fields)))] + $config;
    }

    /** Reach nested offer/product labels while retaining the provider's cap elsewhere. */
    public function restTranslationDepth($depth)
    {
        return $this->restFields() === [] ? $depth : max((int) $depth, self::MAX_DEPTH);
    }

    /** String leaves under a configured field name are translated; arrays are walked to the depth cap. */
    private function translateFields(array $data, array $fields, int $depth): array
    {
        foreach ($data as $key => $value) {
            if (is_string($value)) {
                if ($value !== '' && in_array((string) $key, $fields, true)) {
                    $data[$key] = arraysubs_translate_dynamic_text($value);
                }
            } elseif (is_array($value) && $depth + 1 < self::MAX_DEPTH) {
                $data[$key] = $this->translateFields($value, $fields, $depth + 1);
            }
        }
        return $data;
    }

    /**
     * Presentation endpoints opt in explicitly; editable config stays raw.
     *
     * Numeric values, identifiers, option values, and quote tokens are never
     * included. Premium providers extend the same contract with exact routes
     * and methods rather than registering the complete ArraySubs namespace.
     */
    private function restFields(): array
    {
        if (!$this->request || $this->request->get_param('context') === 'edit') {
            return [];
        }

        $fields = [];
        $route = $this->request->get_route();
        // Plan names are plain text. TranslatePress's REST pass would hand them
        // back HTML-encoded and register new originals, so for the POST switch
        // routes it keeps translating the rendered names in the page instead.
        $plainPass = $this->request->get_method() === 'GET' || !$this->provider || !$this->provider->translatesOutput();
        if ($plainPass && preg_match('~^/arraysubs/v1/subscriptions/\d+/(?:switch-options|switch-preview)$~', $route)) {
            $fields = ['name', 'product_name', 'target_product_name'];
        } elseif (preg_match('~^/arraysubs/v1/subscriptions/\d+/switch-history$~', $route)) {
            $fields = ['old_product_name', 'new_product_name'];
        }

        /**
         * Select display-only fields for an exact customer REST route/method.
         *
         * @param string[]         $fields  Field names translated recursively in the response.
         * @param \WP_REST_Request $request Current request; source-editing context is excluded.
         */
        $fields = apply_filters('arraysubs_translation_rest_fields', $fields, $this->request);

        return is_array($fields)
            ? array_values(array_unique(array_filter($fields, static fn($field) => is_string($field) && $field !== '')))
            : [];
    }
}
