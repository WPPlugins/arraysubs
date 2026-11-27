<?php

/**
 * Restriction REST Controller
 *
 * REST API endpoints for Members Access admin functionality.
 * Handles saving/loading restriction rules and select options.
 *
 * @package ArraySubs\Features\MembersAccess\REST
 * @since 1.0.0
 */

namespace ArraySubs\Features\MembersAccess\REST;

defined('ABSPATH') || exit;

use ArraySubs\Features\MembersAccess\Services\AccessRuleConflictDetector;
use ArraySubs\Features\MembersAccess\Services\DownloadManager;
use ArraySubs\Features\MembersAccess\Services\RoleManager;
use ArraySubs\Features\MembersAccess\Services\UrlRuleMatcher;
use ArraySubs\Supports\BaseRestController;
use ArraySubs\Supports\ProductSelectOptions;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * RestrictionController class
 */
class RestrictionController extends BaseRestController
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
        // Get all restriction settings
        register_rest_route(
            $this->namespace,
            '/members-access/settings',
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

        // Detect and resolve access-rule conflicts.
        register_rest_route(
            $this->namespace,
            '/members-access/conflicts',
            [
                'methods'             => 'GET',
                'callback'            => [$this, 'getConflicts'],
                'permission_callback' => [$this, 'checkAdminPermission'],
            ]
        );

        register_rest_route(
            $this->namespace,
            '/members-access/conflicts/(?P<conflict_id>[a-f0-9]+)/disable-rule',
            [
                'methods'             => 'POST',
                'callback'            => [$this, 'disableConflictSiteRule'],
                'permission_callback' => [$this, 'checkAdminPermission'],
                'args'                => [
                    'conflict_id' => [
                        'required'          => true,
                        'type'              => 'string',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                ],
            ]
        );

        // Get select options for products
        register_rest_route(
            $this->namespace,
            '/members-access/select/products',
            [
                'methods'             => 'GET',
                'callback'            => [$this, 'getProductOptions'],
                'permission_callback' => [$this, 'checkAdminPermission'],
                'args'                => [
                    'search' => [
                        'type'              => 'string',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'type' => [
                        'type'              => 'string',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                ],
            ]
        );

        // Get select options for variations
        register_rest_route(
            $this->namespace,
            '/members-access/select/variations',
            [
                'methods'             => 'GET',
                'callback'            => [$this, 'getVariationOptions'],
                'permission_callback' => [$this, 'checkAdminPermission'],
                'args'                => [
                    'search' => [
                        'type'              => 'string',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'product_id' => [
                        'type'              => 'integer',
                        'sanitize_callback' => 'absint',
                    ],
                ],
            ]
        );

        // Get select options for taxonomies
        register_rest_route(
            $this->namespace,
            '/members-access/select/taxonomies',
            [
                'methods'             => 'GET',
                'callback'            => [$this, 'getTaxonomyOptions'],
                'permission_callback' => [$this, 'checkAdminPermission'],
            ]
        );

        // Get content taxonomies for CPT rules.
        register_rest_route(
            $this->namespace,
            '/members-access/select/content-taxonomies',
            [
                'methods'             => 'GET',
                'callback'            => [$this, 'getContentTaxonomyOptions'],
                'permission_callback' => [$this, 'checkAdminPermission'],
            ]
        );

        // Get select options for terms
        register_rest_route(
            $this->namespace,
            '/members-access/select/terms',
            [
                'methods'             => 'GET',
                'callback'            => [$this, 'getTermOptions'],
                'permission_callback' => [$this, 'checkAdminPermission'],
                'args'                => [
                    'taxonomy' => [
                        'required'          => true,
                        'type'              => 'string',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'search' => [
                        'type'              => 'string',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                ],
            ]
        );

        // Get select options for WordPress roles
        register_rest_route(
            $this->namespace,
            '/members-access/select/roles',
            [
                'methods'             => 'GET',
                'callback'            => [$this, 'getRoleOptions'],
                'permission_callback' => [$this, 'checkAdminPermission'],
            ]
        );

        // Get select options for post types
        register_rest_route(
            $this->namespace,
            '/members-access/select/post-types',
            [
                'methods'             => 'GET',
                'callback'            => [$this, 'getPostTypeOptions'],
                'permission_callback' => [$this, 'checkAdminPermission'],
            ]
        );

        // Get select options for posts/pages/CPT entries.
        register_rest_route(
            $this->namespace,
            '/members-access/select/posts',
            [
                'methods'             => 'GET',
                'callback'            => [$this, 'getPostOptions'],
                'permission_callback' => [$this, 'checkAdminPermission'],
                'args'                => [
                    'search' => [
                        'type'              => 'string',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'post_type' => [
                        'type'              => 'string',
                        'sanitize_callback' => 'sanitize_key',
                    ],
                ],
            ]
        );

        // Get select options for features (from Feature Manager)
        register_rest_route(
            $this->namespace,
            '/members-access/select/features',
            [
                'methods'             => 'GET',
                'callback'            => [$this, 'getFeatureOptions'],
                'permission_callback' => [$this, 'checkAdminPermission'],
            ]
        );

        // Unified select options endpoint (routes based on 'type' param)
        register_rest_route(
            $this->namespace,
            '/members-access/select-options',
            [
                'methods'             => 'GET',
                'callback'            => [$this, 'getSelectOptions'],
                'permission_callback' => [$this, 'checkSelectOptionsPermission'],
                'args'                => [
                    'type' => [
                        'required'          => true,
                        'type'              => 'string',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'search' => [
                        'type'              => 'string',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'taxonomy' => [
                        'type'              => 'string',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'product_id' => [
                        'type'              => 'integer',
                        'sanitize_callback' => 'absint',
                    ],
                    'product_type' => [
                        'type'              => 'string',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'post_type' => [
                        'type'              => 'string',
                        'sanitize_callback' => 'sanitize_key',
                    ],
                    'include' => [
                        'type'              => 'string',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'assignable' => [
                        'type'    => 'boolean',
                        'default' => false,
                    ],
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
     * Permission for the read-only select-options endpoint.
     *
     * These are non-sensitive option lists (product/variation/feature/role names)
     * consumed by the editor pickers, so any user who can edit content may read
     * them. Write/settings routes keep the stricter checkAdminPermission().
     *
     * @return bool
     */
    public function checkSelectOptionsPermission(): bool
    {
        return current_user_can('edit_posts')
            || current_user_can('manage_woocommerce')
            || current_user_can('manage_options');
    }

    /**
     * Unified select options endpoint
     *
     * Routes to the appropriate handler based on 'type' parameter.
     *
     * @param WP_REST_Request $request Request object.
     * @return WP_REST_Response
     */
    public function getSelectOptions(WP_REST_Request $request): WP_REST_Response
    {
        $type = $request->get_param('type');

        switch ($type) {
            case 'products':
                return $this->getProductOptions($request);

            case 'variations':
                return $this->getVariationOptions($request);

            case 'taxonomies':
                return $this->getTaxonomyOptions($request);

            case 'content-taxonomies':
                return $this->getContentTaxonomyOptions($request);

            case 'terms':
                return $this->getTermOptions($request);

            case 'roles':
                return $this->getRoleOptions($request);

            case 'post-types':
            case 'postTypes':
                return $this->getPostTypeOptions($request);

            case 'posts':
                return $this->getPostOptions($request);

            case 'features':
                return $this->getFeatureOptions($request);

            default:
                return new WP_REST_Response([
                    'success' => false,
                    'message' => sprintf(
                        /* translators: %s: option type */
                        __('Unknown select option type: %s', 'arraysubs'),
                        $type
                    ),
                ], 400);
        }
    }

    /**
     * Get restriction settings
     *
     * @param WP_REST_Request $request Request object.
     * @return WP_REST_Response
     */
    public function getSettings(WP_REST_Request $request): WP_REST_Response
    {
        $settings = arraysubs_get_setting('members_access', []);

        // Apply defaults
        $defaults = $this->getDefaultSettings();
        $settings = wp_parse_args($settings, $defaults);

        return new WP_REST_Response([
            'success' => true,
            'data'    => $settings,
            'download_urls' => $this->getDownloadUrls($settings['download_rules'] ?? []),
            'settings_last_saved_at' => arraysubs_format_timestamp_local((int) get_option('arraysubs_settings_last_saved_at', 0)),
        ], 200);
    }

    /**
     * Save restriction settings
     *
     * Handles partial updates - only saves the keys that are provided.
     *
     * @param WP_REST_Request $request Request object.
     * @return WP_REST_Response
     */
    public function saveSettings(WP_REST_Request $request): WP_REST_Response
    {
        // Work against the raw option. arraysubs_get_settings() includes
        // runtime defaults and would persist unrelated absent keys whenever a
        // single Member Access rule is saved.
        $all_settings = get_option('arraysubs_settings', []);
        $all_settings = is_array($all_settings) ? $all_settings : [];
        $current      = isset($all_settings['members_access']) && is_array($all_settings['members_access'])
            ? $all_settings['members_access']
            : [];

        // Get all JSON body params
        $body = $request->get_json_params();

        // Merge provided settings with current
        // This allows partial updates (e.g., just role_mapping_rules)
        $known_keys = [
            'enabled',
            'cache_compatibility',
            'default_redirect_url',
            'default_message',
            'default_member_message',
            'role_mapping_rules',
            'url_rules',
            'cpt_rules',
            'download_rules',
            'download_settings',
            'discount_rules',
            'ecommerce_rules',
            'comment_rules',
            'purchase_limit_rules',
        ];

        $known_keys = apply_filters('arraysubs_members_access_known_keys', $known_keys);

        $payload = [];

        foreach ($known_keys as $key) {
            if (array_key_exists($key, $body)) {
                $payload[$key] = $body[$key];
            }
        }

        $sanitized = arraysubs_filter_settings_to_payload_shape(
            $this->sanitizeSettings($payload),
            $payload
        );
        if (isset($sanitized['url_rules'])) {
            $error = $this->validateUrlRules($sanitized['url_rules']);
            if ($error !== null) {
                return new WP_REST_Response(['success' => false, 'message' => $error], 400);
            }
        }
        $current = arraysubs_merge_settings_recursive($current, $sanitized);

        // Save to options
        $all_settings['members_access'] = $current;
        if (!arraysubs_save_settings($all_settings)) {
            return new WP_REST_Response([
                'success' => false,
                'message' => __('Failed to save settings.', 'arraysubs'),
            ], 500);
        }

        return new WP_REST_Response([
            'success' => true,
            'message' => __('Settings saved successfully.', 'arraysubs'),
            'data' => $current,
            'download_urls' => $this->getDownloadUrls($current['download_rules'] ?? []),
            'settings_last_saved_at' => arraysubs_format_timestamp_local((int) get_option('arraysubs_settings_last_saved_at', 0)),
        ], 200);
    }

    /** Validate only supplied URL rules; disabled rules may remain incomplete drafts. */
    private function validateUrlRules(array $rules): ?string
    {
        foreach ($rules as $index => $rule) {
            if (empty($rule['enabled'])) {
                continue;
            }
            $pattern = (string) ($rule['pattern'] ?? '');
            $type = $rule['pattern_type'] ?? 'prefix';
            $error = null;
            if (trim($pattern) === '') {
                $error = __('Enter a URL pattern.', 'arraysubs');
            } elseif (!in_array($type, ['exact', 'prefix', 'contains', 'regex'], true)) {
                $error = __('Choose a valid pattern type.', 'arraysubs');
            } elseif ($type === 'regex') {
                if (UrlRuleMatcher::matchRegex($pattern, '') === false) {
                    $error = __('Enter a valid regular expression.', 'arraysubs');
                }
            } elseif (preg_match('#^(?:[a-z][a-z0-9+.-]*://|//)#i', $pattern)) {
                $error = __('Enter a site path or path fragment, not a full URL.', 'arraysubs');
            } elseif (in_array($type, ['exact', 'prefix'], true) && !str_starts_with($pattern, '/')) {
                $error = __('Site paths must start with a slash (/).', 'arraysubs');
            }
            if ($error !== null) {
                /* translators: 1: URL rule number, 2: validation message. */
                return sprintf(__('URL rule %1$d: %2$s', 'arraysubs'), $index + 1, $error);
            }
        }
        return null;
    }

    /** Return protected links for saved files without granting or consuming download access. */
    private function getDownloadUrls(array $rules): array
    {
        $manager = new DownloadManager();
        $urls = [];

        foreach ($rules as $rule) {
            if (empty($rule['id'])) {
                continue;
            }
            foreach ($rule['files'] ?? [] as $file) {
                if (!empty($file['id']) && !empty($file['url'])) {
                    $urls[$rule['id']][$file['id']] = $manager->getFileDownloadUrl($rule, $file);
                }
            }
        }

        return $urls;
    }

    /**
     * Get detected access-rule conflicts.
     *
     * @param WP_REST_Request $request Request object.
     * @return WP_REST_Response
     */
    public function getConflicts(WP_REST_Request $request): WP_REST_Response
    {
        unset($request);

        $detector = new AccessRuleConflictDetector();

        return arraysubs_rest_response([
            'conflicts'      => $detector->detect(),
            'priority_order' => $detector->priorityOrder(),
        ]);
    }

    /**
     * Disable the site-wide rule (URL pattern or content rule) behind a conflict.
     *
     * The per-post restriction always wins at runtime, so resolving a conflict
     * means switching off the site-wide rule that can never apply here.
     *
     * @param WP_REST_Request $request Request object.
     * @return WP_REST_Response|WP_Error
     */
    public function disableConflictSiteRule(WP_REST_Request $request)
    {
        $conflict_id = sanitize_text_field((string) $request->get_param('conflict_id'));
        $conflict    = (new AccessRuleConflictDetector())->find($conflict_id);

        if (null === $conflict) {
            return new WP_Error(
                'conflict_not_found',
                __('Access-rule conflict not found.', 'arraysubs'),
                ['status' => 404]
            );
        }

        $group    = 'cpt_rule' === $conflict['source'] ? 'cpt_rules' : 'url_rules';
        $settings = get_option('arraysubs_settings', []);
        $settings = is_array($settings) ? $settings : [];
        $rules    = $settings['members_access'][$group] ?? [];
        $updated  = false;

        foreach ($rules as $index => $rule) {
            if (! $this->conflictRuleMatches($rule, $index, $conflict['site_rule'])) {
                continue;
            }

            $rules[$index]['enabled'] = false;
            $updated = true;
            break;
        }

        if (! $updated) {
            return new WP_Error(
                'access_rule_not_found',
                __('The rule for this conflict could not be found.', 'arraysubs'),
                ['status' => 404]
            );
        }

        $settings['members_access'][$group] = $rules;
        arraysubs_save_settings($settings);

        $this->logConflictResolution($conflict);

        return arraysubs_rest_response(
            [
                'conflict_id' => $conflict_id,
                'rule_id'     => (string) $conflict['site_rule']['id'],
            ],
            200,
            __('Rule disabled and conflict resolved.', 'arraysubs')
        );
    }

    /**
     * Match a stored rule against the site rule captured in a conflict.
     *
     * CPT rules are not guaranteed to carry an id, so the detector falls back to
     * the array index; both identifiers are honoured here.
     *
     * @param mixed $rule      Stored rule.
     * @param mixed $index     Stored rule index.
     * @param array $site_rule Site rule summary from the conflict.
     * @return bool
     */
    private function conflictRuleMatches($rule, $index, array $site_rule): bool
    {
        if (! is_array($rule)) {
            return false;
        }

        $rule_id = (string) ($rule['id'] ?? '');

        if ('' !== $rule_id && $rule_id === (string) $site_rule['id']) {
            return true;
        }

        return isset($site_rule['index']) && (int) $index === (int) $site_rule['index'];
    }

    /**
     * Record an audit note for a resolved conflict.
     *
     * @param array $conflict Conflict row.
     * @return void
     */
    private function logConflictResolution(array $conflict): void
    {
        if (! function_exists('arraysubs_add_global_note')) {
            return;
        }

        arraysubs_add_global_note(
            sprintf(
                /* translators: 1: rule type, 2: rule name, 3: content title. */
                __('Access-rule conflict resolved by disabling %1$s "%2$s" for %3$s.', 'arraysubs'),
                esc_html((string) $conflict['site_rule']['type']),
                esc_html((string) $conflict['site_rule']['name']),
                esc_html((string) $conflict['target']['title'])
            ),
            'private',
            get_current_user_id(),
            [
                [
                    'field'          => 'access_rule_enabled',
                    'label'          => (string) $conflict['site_rule']['type'],
                    'previous_value' => __('Enabled', 'arraysubs'),
                    'changed_value'  => __('Disabled', 'arraysubs'),
                ],
            ],
            'settings'
        );
    }

    /**
     * Get product options for select
     *
     * @param WP_REST_Request $request Request object.
     * @return WP_REST_Response
     */
    public function getProductOptions(WP_REST_Request $request): WP_REST_Response
    {
        return new WP_REST_Response([
            'success' => true,
            'data'    => ProductSelectOptions::get($request),
        ], 200);
    }

    /**
     * Get variation options for select
     *
     * @param WP_REST_Request $request Request object.
     * @return WP_REST_Response
     */
    public function getVariationOptions(WP_REST_Request $request): WP_REST_Response
    {
        $search = $request->get_param('search') ?? '';
        $product_id = $request->get_param('product_id') ?? 0;
        $include = $request->get_param('include') ?? '';
        $product_type = $request->get_param('product_type') ?? '';
        $type = $request->get_param('type') ?? '';

        // Subscription-only filtering. Via the unified select-options dispatcher
        // `type` carries the route ("variations"), so the subscription flag is
        // read from `product_type`; `type` is accepted too for parity with the
        // products endpoint.
        $subscription_only = ($product_type === 'subscription') || ($type === 'subscription');

        $options = [];

        // Resolve specific variation IDs (used to render labels for saved selections).
        if (!empty($include)) {
            $ids = array_filter(array_map('absint', explode(',', $include)));
            foreach ($ids as $variation_id) {
                $variation = wc_get_product($variation_id);
                if ($variation) {
                    $parent = wc_get_product($variation->get_parent_id());
                    $label = $parent ? $parent->get_name() . ' - ' : '';
                    $label .= $variation->get_attribute_summary();

                    $options[] = [
                        'value' => $variation->get_id(),
                        'label' => $label,
                    ];
                }
            }

            return new WP_REST_Response([
                'success' => true,
                'data'    => $options,
            ], 200);
        }

        if ($product_id > 0) {
            // Get variations for specific product
            $product = wc_get_product($product_id);
            if ($product && $product->is_type('variable')) {
                foreach ($product->get_children() as $variation_id) {
                    $variation = wc_get_product($variation_id);
                    if ($variation) {
                        $options[] = [
                            'value' => $variation_id,
                            'label' => $product->get_name() . ' - ' . $variation->get_attribute_summary(),
                        ];
                    }
                }
            }
        } else {
            // Search all variations
            $args = [
                'post_type'      => 'product_variation',
                'post_status'    => 'publish',
                'posts_per_page' => 20,
                'orderby'        => 'title',
                'order'          => 'ASC',
            ];

            if (!empty($search)) {
                $args['s'] = $search;
            } else {
                // No search yet: seed with the 10 most-recently-created
                // variations so the picker isn't empty before typing.
                $args['orderby']        = 'date';
                $args['order']          = 'DESC';
                $args['posts_per_page'] = 10;
            }

            // Subscription variations are flagged per-variation with the
            // `_is_subscription` meta (see arraysubs_is_subscription_product()).
            if ($subscription_only) {
                $args['meta_key']   = '_is_subscription';
                $args['meta_value'] = 'yes';
            }

            $variations = get_posts($args);

            foreach ($variations as $variation_post) {
                $variation = wc_get_product($variation_post->ID);
                if ($variation) {
                    $parent = wc_get_product($variation->get_parent_id());
                    $label = $parent ? $parent->get_name() . ' - ' : '';
                    $label .= $variation->get_attribute_summary();

                    $options[] = [
                        'value' => $variation->get_id(),
                        'label' => $label,
                    ];
                }
            }
        }

        return new WP_REST_Response([
            'success' => true,
            'data'    => $options,
        ], 200);
    }

    /**
     * Get taxonomy options for select
     *
     * @param WP_REST_Request $request Request object.
     * @return WP_REST_Response
     */
    public function getTaxonomyOptions(WP_REST_Request $request): WP_REST_Response
    {
        $taxonomies = get_taxonomies(['object_type' => ['product']], 'objects');
        $options = [];

        foreach ($taxonomies as $taxonomy) {
            $options[] = [
                'value' => $taxonomy->name,
                'label' => $taxonomy->label,
            ];
        }

        return new WP_REST_Response([
            'success' => true,
            'data'    => $options,
        ], 200);
    }

    /**
     * Get content taxonomy options for CPT rules.
     *
     * @param WP_REST_Request $request Request object.
     * @return WP_REST_Response
     */
    public function getContentTaxonomyOptions(WP_REST_Request $request): WP_REST_Response
    {
        $taxonomies = get_taxonomies(['show_ui' => true], 'objects');
        $excluded_taxonomies = [
            'nav_menu',
            'link_category',
            'post_format',
        ];

        $content_taxonomies = [];

        foreach ($taxonomies as $taxonomy) {
            if (in_array($taxonomy->name, $excluded_taxonomies, true)) {
                continue;
            }

            $content_taxonomies[$taxonomy->name] = [
                'value' => $taxonomy->name,
                'label' => $taxonomy->label,
            ];
        }

        uasort(
            $content_taxonomies,
            static function (array $left, array $right): int {
                return strcasecmp($left['label'], $right['label']);
            }
        );

        return new WP_REST_Response([
            'success' => true,
            'data'    => array_values($content_taxonomies),
        ], 200);
    }

    /**
     * Get term options for select
     *
     * @param WP_REST_Request $request Request object.
     * @return WP_REST_Response
     */
    public function getTermOptions(WP_REST_Request $request): WP_REST_Response
    {
        $taxonomy = $request->get_param('taxonomy');
        $search = $request->get_param('search') ?? '';
        $include = $request->get_param('include') ?? '';

        $args = [
            'taxonomy'   => $taxonomy,
            'hide_empty' => false,
            'number'     => 50,
        ];

        // Resolve specific term IDs (used to render labels for saved
        // selections). Without this a saved term outside the first result
        // window would render as a bare id in the picker.
        $ids = !empty($include)
            ? array_filter(array_map('absint', explode(',', (string) $include)))
            : [];

        if (!empty($ids)) {
            $args['include'] = $ids;
            $args['number']  = count($ids);
            $args['orderby'] = 'include';
            // Term IDs are globally unique, so resolving a label by id must not
            // depend on the taxonomy the picker happens to be scoped to.
            unset($args['taxonomy']);
        } elseif (!empty($search)) {
            $args['search'] = $search;
        }

        $terms = get_terms($args);
        $options = [];

        if (!is_wp_error($terms)) {
            foreach ($terms as $term) {
                $options[] = [
                    'value' => $term->term_id,
                    'label' => $term->name,
                ];
            }
        }

        return new WP_REST_Response([
            'success' => true,
            'data'    => $options,
        ], 200);
    }

    /**
     * Get role options for select
     *
     * @param WP_REST_Request $request Request object.
     * @return WP_REST_Response
     */
    public function getRoleOptions(WP_REST_Request $request): WP_REST_Response
    {
        global $wp_roles;
        $options = [];

        // Role mapping actions request only roles they are allowed to assign.
        // Roles already used by saved rules stay listed so selections render.
        $assignable_only = rest_sanitize_boolean($request->get_param('assignable'));
        $can_grant       = $assignable_only
            ? $this->getRoleGrantCheck(['add_roles', 'remove_roles', 'fallback_role'])
            : null;

        foreach ($wp_roles->roles as $slug => $role) {
            if (
                $assignable_only
                && (!RoleManager::isAssignableRole((string) $slug) || !$can_grant((string) $slug))
            ) {
                continue;
            }

            $options[] = [
                'value' => $slug,
                'label' => $role['name'],
            ];
        }

        return new WP_REST_Response([
            'success' => true,
            'data'    => $options,
        ], 200);
    }

    /**
     * Get post type options for select
     *
     * @param WP_REST_Request $request Request object.
     * @return WP_REST_Response
     */
    public function getPostTypeOptions(WP_REST_Request $request): WP_REST_Response
    {
        $post_types = get_post_types(['show_ui' => true], 'objects');
        $options = [];

        foreach ($post_types as $post_type) {
            if (in_array($post_type->name, ['attachment', 'revision', 'nav_menu_item'], true)) {
                continue;
            }

            $options[] = [
                'value' => $post_type->name,
                'label' => $post_type->label,
            ];
        }

        usort(
            $options,
            static function (array $left, array $right): int {
                return strcasecmp($left['label'], $right['label']);
            }
        );

        return new WP_REST_Response([
            'success' => true,
            'data'    => $options,
        ], 200);
    }

    /**
     * Get post options for select.
     *
     * @param WP_REST_Request $request Request object.
     * @return WP_REST_Response
     */
    public function getPostOptions(WP_REST_Request $request): WP_REST_Response
    {
        $search = $request->get_param('search') ?? '';
        $include = $request->get_param('include') ?? '';
        $post_type = sanitize_key((string) ($request->get_param('post_type') ?? 'post'));

        // Content editors reach this through the shared select-options route;
        // they may only browse public content they can read, never private
        // types such as coupons, orders, or plugin data.
        $is_admin = $this->checkAdminPermission();
        $allowed_types = $is_admin ? [] : $this->getEditorReadablePostTypes();

        if (empty($post_type) || !post_type_exists($post_type) || (!$is_admin && !in_array($post_type, $allowed_types, true))) {
            $post_type = 'post';
        }

        $query_args = [
            'post_type'              => $post_type,
            'post_status'            => ['publish', 'private'],
            'posts_per_page'         => 20,
            'orderby'                => 'title',
            'order'                  => 'ASC',
            's'                      => $search,
            'ignore_sticky_posts'    => true,
            'no_found_rows'          => true,
            'update_post_meta_cache' => false,
            'update_post_term_cache' => false,
        ];

        // Resolve specific post IDs (used to render labels for saved
        // selections). Any status is allowed here so a saved draft still shows
        // its title instead of a bare id; the search path stays unchanged.
        $ids = !empty($include)
            ? array_filter(array_map('absint', explode(',', (string) $include)))
            : [];

        if (!empty($ids)) {
            $query_args['post__in']       = $ids;
            $query_args['posts_per_page'] = count($ids);
            $query_args['orderby']        = 'post__in';
            $query_args['post_status']    = 'any';
            // `post_type` only scopes the *search*; a rule may legitimately mix
            // entries from several post types (see the Comment rules picker), so
            // resolving by id must not be limited to the scope in use right now.
            $query_args['post_type']      = $is_admin ? 'any' : $allowed_types;
            unset($query_args['s'], $query_args['order']);
        }

        if (!$is_admin) {
            $query_args['perm'] = 'readable';
        }

        $query = new \WP_Query($query_args);

        $options = [];

        foreach ($query->posts as $post) {
            if (!$post instanceof \WP_Post) {
                continue;
            }

            if (!$is_admin && !current_user_can('read_post', $post->ID)) {
                continue;
            }

            $title = get_the_title($post);

            if ('' === $title) {
                /* translators: %d: post ID */
                $title = sprintf(__('(no title) #%d', 'arraysubs'), $post->ID);
            }

            $options[] = [
                'value' => $post->ID,
                'label' => $title,
            ];
        }

        return new WP_REST_Response([
            'success' => true,
            'data'    => $options,
        ], 200);
    }

    /**
     * Post types a non-admin content editor may browse: public types plus products.
     *
     * @return string[]
     */
    private function getEditorReadablePostTypes(): array
    {
        $types = array_values(get_post_types(['public' => true]));
        if (post_type_exists('product')) {
            $types[] = 'product';
        }

        return array_values(array_unique(array_diff($types, ['attachment'])));
    }

    /**
     * Get feature options for select (from Feature Manager)
     *
     * @param WP_REST_Request $request Request object.
     * @return WP_REST_Response
     */
    public function getFeatureOptions(WP_REST_Request $request): WP_REST_Response
    {
        // Get all defined features from products
        global $wpdb;

        $search = $request->get_param('search') ?? '';

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Aggregate query for unique features
        $features_data = $wpdb->get_col(
            "SELECT DISTINCT meta_value FROM {$wpdb->postmeta}
            WHERE meta_key = '_arraysubs_features'
            AND meta_value != ''
            AND meta_value != '[]'"
        );

        $feature_keys = [];

        foreach ($features_data as $features_json) {
            $features = json_decode($features_json, true);
            if (is_array($features)) {
                foreach ($features as $feature) {
                    // Feature rows are stored as { id, name, type, value, enabled, order };
                    // `name` is both the identifier (matched by the gate) and the label.
                    $name = isset($feature['name']) ? trim((string) $feature['name']) : '';
                    if ($name === '') {
                        continue;
                    }
                    if ($search !== '' && stripos($name, (string) $search) === false) {
                        continue;
                    }
                    $feature_keys[$name] = $name;
                }
            }
        }

        $options = [];
        foreach ($feature_keys as $key => $label) {
            $options[] = [
                'value' => $key,
                'label' => $label,
            ];
        }

        return new WP_REST_Response([
            'success' => true,
            'data'    => $options,
        ], 200);
    }

    /**
     * Get default settings
     *
     * @return array
     */
    private function getDefaultSettings(): array
    {
        $defaults = [
            'enabled'              => true,
            'default_redirect_url' => '/pricing',
            'default_message'      => __('This content is restricted. Please subscribe to access.', 'arraysubs'),
            'default_member_message' => '',
            'cache_compatibility'  => true,
            'role_mapping_rules'   => [],
            'url_rules'            => [],
            'cpt_rules'            => [],
            'download_rules'       => [],
            'discount_rules'       => [],
            'ecommerce_rules'      => [],
            'comment_rules'        => [],
            'purchase_limit_rules' => [],
            'download_settings'    => [
                'protected_directories' => [],
                'serve_via_php'         => false,
                'signed_url_expiry'     => 3600,
            ],
        ];

        return apply_filters('arraysubs_members_access_default_settings', $defaults);
    }

    /**
     * Sanitize settings
     *
     * @param array $settings Settings to sanitize.
     * @return array
     */
    public function sanitizeSettings(array $settings): array
    {
        $sanitized = [];

        // Boolean settings
        $sanitized['enabled'] = !empty($settings['enabled']);
        $sanitized['cache_compatibility'] = !empty($settings['cache_compatibility']);

        // String settings
        $sanitized['default_redirect_url'] = sanitize_text_field($settings['default_redirect_url'] ?? '/pricing');
        $sanitized['default_message'] = wp_kses_post($settings['default_message'] ?? '');
        $sanitized['default_member_message'] = wp_kses_post($settings['default_member_message'] ?? '');

        // Rule arrays (sanitize each rule)
        $sanitized['role_mapping_rules'] = $this->sanitizeRoleMappingRules(
            $this->sanitizeRules($settings['role_mapping_rules'] ?? [])
        );
        $sanitized['url_rules'] = $this->sanitizeRules($settings['url_rules'] ?? []);
        $sanitized['cpt_rules'] = $this->sanitizeRules($settings['cpt_rules'] ?? []);
        $sanitized['download_rules'] = $this->sanitizeRules($settings['download_rules'] ?? []);
        $sanitized['discount_rules'] = $this->sanitizeRules($settings['discount_rules'] ?? []);
        $sanitized['ecommerce_rules'] = $this->sanitizeRules($settings['ecommerce_rules'] ?? []);
        $sanitized['comment_rules'] = $this->sanitizeRules($settings['comment_rules'] ?? []);
        $sanitized['purchase_limit_rules'] = $this->sanitizeRules($settings['purchase_limit_rules'] ?? []);

        // Download settings
        $download_settings = $settings['download_settings'] ?? [];
        $sanitized['download_settings'] = [
            'protected_directories' => array_map('sanitize_text_field', $download_settings['protected_directories'] ?? []),
            'serve_via_php'         => !empty($download_settings['serve_via_php']),
            'signed_url_expiry'     => absint($download_settings['signed_url_expiry'] ?? 3600),
        ];

        return apply_filters('arraysubs_members_access_sanitize_settings', $sanitized, $settings);
    }

    /**
     * Sanitize rules array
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

            $sanitized_rule = [
                'id'      => sanitize_text_field($rule['id'] ?? uniqid('rule_')),
                'enabled' => !empty($rule['enabled']),
            ];

            // Copy other fields based on rule type
            foreach ($rule as $key => $value) {
                if (in_array($key, ['id', 'enabled'], true)) {
                    continue;
                }

                if ($key === 'conditions') {
                    $sanitized_rule[$key] = $this->sanitizeConditions($value);
                } elseif (in_array($key, ['download_limit', 'download_expiry'], true)) {
                    $sanitized_rule[$key] = is_scalar($value) && is_numeric($value)
                        ? max(0, (int) $value)
                        : '';
                } elseif ($key === 'custom_message_enabled') {
                    $sanitized_rule[$key] = rest_sanitize_boolean($value);
                } elseif ($key === 'schedule_enabled') {
                    $sanitized_rule[$key] = !empty($value);
                } elseif ($key === 'schedule_value') {
                    $sanitized_rule[$key] = max(0, absint($value));
                } elseif ($key === 'schedule_unit') {
                    $allowed_units = ['days', 'weeks', 'months'];
                    $sanitized_rule[$key] = in_array($value, $allowed_units, true) ? $value : 'days';
                } elseif ($key === 'action') {
                    $sanitized_rule[$key] = sanitize_text_field($value);
                } elseif ($key === 'pattern') {
                    $pattern = is_scalar($value) ? (string) $value : '';
                    $sanitized_rule[$key] = ($rule['pattern_type'] ?? '') === 'regex'
                        ? wp_check_invalid_utf8($pattern) : trim(wp_strip_all_tags(wp_check_invalid_utf8($pattern)));
                } elseif ($key === 'exclusions') {
                    $sanitized_rule[$key] = array_map(static function ($path) {
                        $path = is_scalar($path) ? (string) $path : '';
                        return trim(wp_strip_all_tags(wp_check_invalid_utf8($path)));
                    }, (array) $value);
                } elseif ($key === 'message') {
                    $sanitized_rule[$key] = wp_kses_post($value);
                } elseif ($key === 'redirect_url') {
                    $sanitized_rule[$key] = esc_url_raw($value);
                } elseif ($key === 'files') {
                    // Handle files array (for download rules)
                    $sanitized_rule[$key] = $this->sanitizeFilesList($value);
                } elseif (is_array($value)) {
                    $sanitized_rule[$key] = array_map(function ($v) {
                        return is_numeric($v) ? absint($v) : sanitize_text_field($v);
                    }, $value);
                } elseif (is_bool($value)) {
                    $sanitized_rule[$key] = $value;
                } elseif (is_numeric($value)) {
                    $sanitized_rule[$key] = is_float($value) ? floatval($value) : absint($value);
                } else {
                    $sanitized_rule[$key] = sanitize_text_field($value);
                }
            }

            $sanitized[] = $sanitized_rule;
        }

        return $sanitized;
    }

    /**
     * Restrict role mapping rules to existing, non-privileged roles.
     *
     * Shop managers can save these rules, so privileged roles (administrators,
     * user and shop managers, unfiltered HTML, code-editing roles) are dropped
     * from add/remove/fallback, and granted roles are limited to what the
     * saving user may hand out (see getRoleGrantCheck()).
     *
     * @param array $rules Generically sanitized role mapping rules.
     * @return array
     */
    private function sanitizeRoleMappingRules(array $rules): array
    {
        $can_grant = $this->getRoleGrantCheck();

        foreach ($rules as &$rule) {
            $rule['add_roles'] = array_values(array_filter(
                RoleManager::filterAssignableRoles($rule['add_roles'] ?? []),
                $can_grant
            ));
            $rule['remove_roles'] = RoleManager::filterAssignableRoles($rule['remove_roles'] ?? []);

            $fallback = is_scalar($rule['fallback_role'] ?? null) ? sanitize_key((string) $rule['fallback_role']) : '';
            $rule['fallback_role'] = RoleManager::isAssignableRole($fallback) && $can_grant($fallback) ? $fallback : '';

            $rule['on_hold_behavior'] = ($rule['on_hold_behavior'] ?? '') === 'keep' ? 'keep' : 'remove';
        }
        unset($rule);

        return $rules;
    }

    /**
     * Which roles the current user may grant through role mapping rules.
     *
     * Users with manage_options may grant any assignable role. Everyone else
     * may grant only roles whose capabilities they already hold, plus roles
     * the saved rules already use, so nobody hands out more than they have.
     *
     * @param string[] $saved_fields Saved rule fields whose roles stay allowed.
     * @return callable(string): bool
     */
    private function getRoleGrantCheck(array $saved_fields = ['add_roles', 'fallback_role']): callable
    {
        if (current_user_can('manage_options')) {
            return static fn(string $role): bool => true;
        }

        $user        = wp_get_current_user();
        $saved_roles = [];
        foreach ((array) arraysubs_get_setting('members_access.role_mapping_rules', []) as $saved_rule) {
            foreach ($saved_fields as $field) {
                $saved_roles = array_merge($saved_roles, (array) (is_array($saved_rule) ? ($saved_rule[$field] ?? []) : []));
            }
        }
        $saved_roles = RoleManager::filterAssignableRoles($saved_roles);

        return static fn(string $role): bool => in_array($role, $saved_roles, true)
            || RoleManager::userHoldsRoleCapabilities($role, $user);
    }

    /**
     * Sanitize files list for download rules
     *
     * @param array $files Files array.
     * @return array
     */
    private function sanitizeFilesList(array $files): array
    {
        $sanitized = [];

        foreach ($files as $file) {
            if (!is_array($file)) {
                continue;
            }

            // Skip files without URL (not selected from media library)
            $url = esc_url_raw($file['url'] ?? '');
            if (empty($url)) {
                continue;
            }

            $sanitized[] = [
                'id'       => is_numeric($file['id'] ?? '') ? absint($file['id']) : sanitize_text_field($file['id'] ?? uniqid()),
                'name'     => sanitize_text_field($file['name'] ?? ''),
                'url'      => $url,
                'filename' => sanitize_file_name($file['filename'] ?? basename($url)),
            ];
        }

        return $sanitized;
    }

    /**
     * Sanitize conditions
     *
     * @param array $conditions Conditions to sanitize.
     * @return array
     */
    private function sanitizeConditions(array $conditions): array
    {
        return [
            'logic' => arraysubs_normalize_condition_logic($conditions['logic'] ?? null),
            'rules' => $this->sanitizeConditionRules($conditions['rules'] ?? []),
        ];
    }

    /**
     * Sanitize condition rules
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

            // Handle nested groups
            if ($type === 'group') {
                // The editor keys groups by ID, like the conditions inside them.
                if (isset($rule['id']) && is_scalar($rule['id'])) {
                    $sanitized_rule['id'] = sanitize_text_field((string) $rule['id']);
                }
                $sanitized_rule['logic'] = arraysubs_normalize_condition_logic($rule['logic'] ?? null);
                $sanitized_rule['rules'] = $this->sanitizeConditionRules($rule['rules'] ?? []);
                $sanitized[] = $sanitized_rule;
                continue;
            }

            // Copy other fields
            foreach ($rule as $key => $value) {
                if ($key === 'type') {
                    continue;
                }

                if ($key === 'operator') {
                    $sanitized_rule[$key] = in_array($value, ['>=', '>', '=', '<', '<='], true) ? $value : '';
                } elseif (is_array($value)) {
                    $sanitized_rule[$key] = array_map(function ($v) {
                        return is_numeric($v) ? absint($v) : sanitize_text_field($v);
                    }, $value);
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
