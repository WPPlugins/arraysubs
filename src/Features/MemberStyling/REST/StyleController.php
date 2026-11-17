<?php

/**
 * Member Styling REST Controller
 *
 * REST API endpoints for the Member Styling admin page.
 * Handles loading and saving the per-member body class / custom CSS rules.
 *
 * @package ArraySubs\Features\MemberStyling\REST
 * @since 1.13.0
 */

namespace ArraySubs\Features\MemberStyling\REST;

defined('ABSPATH') || exit;

use ArraySubs\Supports\BaseRestController;
use WP_REST_Request;
use WP_REST_Response;

/**
 * StyleController class
 */
class StyleController extends BaseRestController
{
    /**
     * Enable auto-loading
     *
     * @var bool
     */
    public static $loadable = true;

    /**
     * Constructor
     */
    public function __construct(bool $register_routes = true)
    {
        if ($register_routes) {
            parent::__construct();
        }
    }

    /**
     * Register REST routes
     *
     * @return void
     */
    public function registerRoutes(): void
    {
        register_rest_route(
            $this->namespace,
            '/member-styling/settings',
            [
                [
                    'methods'             => 'GET',
                    'callback'            => [$this, 'getSettings'],
                    'permission_callback' => [$this, 'checkAdminPermission'],
                ],
                [
                    'methods'             => 'POST',
                    'callback'            => [$this, 'saveSettings'],
                    'permission_callback' => [$this, 'checkAdminPermission'],
                ],
            ]
        );
    }

    /**
     * Check admin permission
     *
     * @return bool
     */
    public function checkAdminPermission(): bool
    {
        return current_user_can('manage_woocommerce') || current_user_can('manage_options');
    }

    /**
     * Get member styling settings
     *
     * @param WP_REST_Request $request Request object.
     * @return WP_REST_Response
     */
    public function getSettings(WP_REST_Request $request): WP_REST_Response
    {
        unset($request);

        $settings = arraysubs_get_setting('member_styling', []);

        if (!is_array($settings)) {
            $settings = [];
        }

        $settings = wp_parse_args($settings, $this->getDefaultSettings());

        return new WP_REST_Response([
            'success' => true,
            'data'    => $settings,
            'settings_last_saved_at' => arraysubs_format_timestamp_local((int) get_option('arraysubs_settings_last_saved_at', 0)),
        ], 200);
    }

    /**
     * Save member styling settings
     *
     * Handles partial updates — only the provided known keys are merged
     * into the currently stored member styling settings.
     *
     * @param WP_REST_Request $request Request object.
     * @return WP_REST_Response
     */
    public function saveSettings(WP_REST_Request $request): WP_REST_Response
    {
        $all_settings = arraysubs_get_settings();
        $current      = $all_settings['member_styling'] ?? [];

        if (!is_array($current)) {
            $current = [];
        }

        $body = $request->get_json_params();

        if (!is_array($body)) {
            $body = [];
        }

        $known_keys = ['enabled', 'rules'];

        foreach ($known_keys as $key) {
            if (isset($body[$key])) {
                $current[$key] = $body[$key];
            }
        }

        $sanitized = $this->sanitizeSettings($current);

        $all_settings['member_styling'] = $sanitized;
        if (!arraysubs_save_settings($all_settings)) {
            return new WP_REST_Response([
                'success' => false,
                'message' => __('Failed to save settings.', 'arraysubs'),
            ], 500);
        }

        return new WP_REST_Response([
            'success' => true,
            'message' => __('Settings saved successfully.', 'arraysubs'),
            'data' => $sanitized,
            'settings_last_saved_at' => arraysubs_format_timestamp_local((int) get_option('arraysubs_settings_last_saved_at', 0)),
        ], 200);
    }

    /**
     * Get default member styling settings
     *
     * @return array
     */
    private function getDefaultSettings(): array
    {
        $defaults = [
            'enabled' => true,
            'rules'   => [],
        ];

        /**
         * Filter the default member styling settings.
         *
         * @since 1.13.0
         *
         * @param array $defaults Default settings.
         */
        return apply_filters('arraysubs_member_styling_default_settings', $defaults);
    }

    /**
     * Sanitize member styling settings
     *
     * Supports the partial updates documented on saveSettings(): when the
     * `enabled` key is absent from the incoming array it is left at its default
     * instead of being coerced to false, so posting only `rules` on a site that
     * never saved these settings cannot silently switch the feature off.
     *
     * @param array $settings Settings to sanitize.
     * @return array
     */
    public function sanitizeSettings(array $settings): array
    {
        $defaults = $this->getDefaultSettings();

        $sanitized = [
            'enabled' => array_key_exists('enabled', $settings)
                ? (bool) $settings['enabled']
                : !empty($defaults['enabled']),
            'rules'   => $this->sanitizeRules(is_array($settings['rules'] ?? null) ? $settings['rules'] : []),
        ];

        /**
         * Filter the sanitized member styling settings before saving.
         *
         * @since 1.13.0
         *
         * @param array $sanitized The sanitized settings.
         * @param array $settings  The raw settings received.
         */
        return apply_filters('arraysubs_member_styling_sanitize_settings', $sanitized, $settings);
    }

    /**
     * Sanitize the styling rules array
     *
     * @param array $rules Rules to sanitize.
     * @return array
     */
    private function sanitizeRules(array $rules): array
    {
        $sanitized = [];

        foreach ($rules as $rule) {
            if (!is_array($rule)) {
                continue;
            }

            $allowed_units = ['days', 'weeks', 'months'];
            $schedule_unit = $rule['schedule_unit'] ?? 'days';

            $sanitized[] = [
                'id'               => sanitize_text_field($rule['id'] ?? uniqid('rule_')),
                'enabled'          => !empty($rule['enabled']),
                'name'             => sanitize_text_field($rule['name'] ?? ''),
                'conditions'       => $this->sanitizeConditions(
                    is_array($rule['conditions'] ?? null) ? $rule['conditions'] : []
                ),
                'body_classes'     => $this->sanitizeBodyClasses($rule['body_classes'] ?? ''),
                'custom_css'       => $this->sanitizeCustomCss($rule['custom_css'] ?? ''),
                'apply_admin'      => !empty($rule['apply_admin']),
                'schedule_enabled' => !empty($rule['schedule_enabled']),
                'schedule_value'   => max(0, absint($rule['schedule_value'] ?? 0)),
                'schedule_unit'    => in_array($schedule_unit, $allowed_units, true) ? $schedule_unit : 'days',
            ];
        }

        return $sanitized;
    }

    /**
     * Sanitize a body class list
     *
     * Accepts a whitespace and/or comma separated list and returns a single
     * space-separated string of valid HTML class names.
     *
     * @param mixed $value Raw body class list.
     * @return string
     */
    private function sanitizeBodyClasses($value): string
    {
        if (!is_string($value) && !is_numeric($value)) {
            return '';
        }

        $tokens = preg_split('/[\s,]+/', (string) $value);

        if (!is_array($tokens)) {
            return '';
        }

        $classes = [];

        foreach ($tokens as $token) {
            $class = sanitize_html_class((string) $token);

            if ('' === $class) {
                continue;
            }

            $classes[] = $class;
        }

        return implode(' ', array_unique($classes));
    }

    /**
     * Sanitize a custom CSS block
     *
     * The CSS is injected into an inline <style> element, which the HTML parser
     * treats as raw text: the only sequences that can terminate that element or
     * introduce a tag inside it are real tag openings. This filter is CSS aware
     * rather than HTML aware and neutralises exactly those sequences:
     *
     * - `</` — the end-tag opener, and therefore the only way to close <style>.
     * - `<!--` and `-->` — the HTML comment delimiters.
     * - `<` immediately followed by an ASCII letter, `!` or `?` — the start of a
     *   tag, declaration or processing instruction (covers `<script`, `<style`,
     *   `<img`, `<!DOCTYPE`, …).
     *
     * Everything else is preserved verbatim. A lone `>` is safe because it can
     * neither open nor close an element on its own, so the child combinator in
     * `.menu > li a` keeps working; a `<` followed by whitespace, a digit or a
     * quote is equally inert, so `content: "<"` survives too.
     *
     * The replacement is repeated until the string stops changing. A single
     * pass is NOT enough: preg_replace() never re-scans its own output, so
     * deleting one match can splice the surrounding characters into a brand new
     * one — `.x{}<-->/style>` collapses to `.x{}</style>` after one pass. Each
     * pass can only shorten the string, so the loop always terminates, and once
     * it is stable no forbidden sequence can remain by definition.
     *
     * @param mixed $value Raw CSS.
     * @return string
     */
    private function sanitizeCustomCss($value): string
    {
        if (!is_string($value) && !is_numeric($value)) {
            return '';
        }

        $css = (string) $value;

        do {
            $previous = $css;
            $css      = preg_replace('#<!--|-->|</|<(?=[a-zA-Z!?])#', '', $css);

            if (!is_string($css)) {
                return '';
            }
        } while ($css !== $previous);

        return trim($css);
    }

    /**
     * Sanitize a conditions tree
     *
     * @param array $conditions Conditions to sanitize.
     * @return array
     */
    private function sanitizeConditions(array $conditions): array
    {
        $logic = $conditions['logic'] ?? 'and';

        return [
            'logic' => arraysubs_normalize_condition_logic($logic),
            'rules' => $this->sanitizeConditionRules(
                is_array($conditions['rules'] ?? null) ? $conditions['rules'] : []
            ),
        ];
    }

    /**
     * Sanitize condition rules recursively
     *
     * @param array $rules Condition rules.
     * @return array
     */
    private function sanitizeConditionRules(array $rules): array
    {
        $sanitized = [];

        foreach ($rules as $rule) {
            if (!is_array($rule)) {
                continue;
            }

            $type = sanitize_text_field($rule['type'] ?? '');

            if (empty($type)) {
                continue;
            }

            $sanitized_rule = ['type' => $type];

            // Nested groups keep their own ID, logic + rules.
            if ($type === 'group') {
                if (isset($rule['id']) && is_scalar($rule['id'])) {
                    $sanitized_rule['id'] = sanitize_text_field((string) $rule['id']);
                }

                $logic = $rule['logic'] ?? 'and';

                $sanitized_rule['logic'] = arraysubs_normalize_condition_logic($logic);
                $sanitized_rule['rules'] = $this->sanitizeConditionRules(
                    is_array($rule['rules'] ?? null) ? $rule['rules'] : []
                );

                $sanitized[] = $sanitized_rule;
                continue;
            }

            foreach ($rule as $key => $value) {
                if ($key === 'type') {
                    continue;
                }

                if ($key === 'operator') {
                    $sanitized_rule[$key] = in_array($value, ['>=', '>', '=', '<', '<='], true) ? $value : '';
                } elseif (is_array($value)) {
                    $sanitized_rule[$key] = array_map(function ($item) {
                        return is_numeric($item) ? absint($item) : sanitize_text_field($item);
                    }, $value);
                } elseif (is_bool($value)) {
                    $sanitized_rule[$key] = $value;
                } elseif (is_numeric($value)) {
                    $sanitized_rule[$key] = is_float($value + 0) ? floatval($value) : absint($value);
                } else {
                    $sanitized_rule[$key] = sanitize_text_field($value);
                }
            }

            $sanitized[] = $sanitized_rule;
        }

        return $sanitized;
    }
}
