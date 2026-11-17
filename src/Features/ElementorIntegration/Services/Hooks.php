<?php

/**
 * Elementor Integration hooks.
 *
 * Wires the "ArraySubs Content Restrictions" controls onto Elementor Container
 * widgets (Flexbox + Grid layouts share the `container` element) and applies the
 * gating at render time by delegating to the already-registered
 * [arraysubs_restrict] shortcode callback. No
 * restriction logic is reimplemented here.
 *
 * @package ArraySubs\Features\ElementorIntegration\Services
 */

namespace ArraySubs\Features\ElementorIntegration\Services;

defined('ABSPATH') || exit;

use ArraySubs\Supports\Config;
use ArraySubs\Supports\Translation\Providers;
use ArraySubs\Features\ElementorIntegration\Controls\AjaxSelect;
use ArraySubs\Features\ElementorIntegration\Controls\LoginSwitcher;
use ArraySubs\Features\ElementorIntegration\Controls\CompatibilityNotice;
use ArraySubs\Features\MembersAccess\Services\RestrictionCache;
use ArraySubs\Features\MembersAccess\Services\RestrictionCompatibility;
use Elementor\Controls_Manager;
use Elementor\Controls_Stack;

/**
 * Class Hooks
 */
class Hooks
{
    /**
     * Auto-load flag for AbstractLoader.
     *
     * @var bool
     */
    public static $loadable = true;

    /**
     * LIFO stack of open restriction buffers. Each frame is
     * ['oid' => spl_object_id($element), 'level' => ob_get_level()].
     *
     * Using the element's live object id (not its saved get_id() string) keeps
     * start/stop balanced and collision-proof even when duplicate saved ids are
     * rendered in one pass (self-embedding/global/loop templates). The buffer
     * level lets the shutdown safety net fail closed on an aborted inner render.
     *
     * @var array<int,array{oid:int,level:int}>
     */
    private $bufferStack = [];

    /**
     * Whether the fail-closed shutdown safety net has been registered.
     *
     * @var bool
     */
    private $shutdownHooked = false;

    /**
     * Element ids that already received our controls (guards double registration
     * when both Attributes-section hooks resolve).
     *
     * @var array<string,bool>
     */
    private $registered = [];

    /** Target languages of the active saved-text provider, resolved once per request. */
    private ?array $translation_languages = null;

    /**
     * Hooks constructor.
     */
    public function __construct()
    {
        // Register the custom AJAX select control type.
        add_action('elementor/controls/register', [$this, 'registerControlTypes']);

        // Inject our section right after the native "Attributes" section in the
        // Advanced tab of the Container element (covers Flexbox + Grid layouts).
        // Free Elementor exposes the Attributes section as `section_custom_attributes_pro`
        // (an upgrade teaser); Elementor Pro replaces it with `_section_attributes`.
        // Hooking both lands our section after Attributes regardless of which is active.
        add_action(
            'elementor/element/container/section_custom_attributes_pro/after_section_end',
            [$this, 'registerControls'],
            10,
            2
        );
        add_action(
            'elementor/element/container/_section_attributes/after_section_end',
            [$this, 'registerControls'],
            10,
            2
        );

        // Editor-side assets (custom control view + REST config).
        add_action('elementor/editor/after_enqueue_scripts', [$this, 'enqueueEditorAssets']);

        // Wrap container output with the restriction shortcode at render time.
        add_action('elementor/frontend/before_render', [$this, 'beforeRender']);
        add_action('elementor/frontend/after_render', [$this, 'afterRender']);
    }

    /**
     * Register the custom control type with Elementor.
     *
     * @param Controls_Manager $controls_manager Elementor controls manager.
     * @return void
     */
    public function registerControlTypes($controls_manager): void
    {
        if (!class_exists('\Elementor\Control_Select2')) {
            return;
        }

        $controls_manager->register(new AjaxSelect());
        $controls_manager->register(new LoginSwitcher());
        $controls_manager->register(new CompatibilityNotice());
    }

    /**
     * Register the "ArraySubs Content Restrictions" controls.
     *
     * @param Controls_Stack $element Element the controls are added to.
     * @param array          $args    Section args (unused).
     * @return void
     */
    public function registerControls($element, $args = []): void
    {
        if ($element instanceof \Elementor\Element_Base) {
            $id = $element->get_id();
            if (!empty($this->registered[$id])) {
                return;
            }
            $this->registered[$id] = true;
        }

        $element->start_controls_section(
            'arraysubs_content_restrictions',
            [
                'label' => esc_html__('ArraySubs Content Restrictions', 'arraysubs'),
                'tab'   => Controls_Manager::TAB_ADVANCED,
            ]
        );

        $element->add_control(
            'arraysubs_enable',
            [
                'label'        => esc_html__('Enable Restriction', 'arraysubs'),
                'type'         => Controls_Manager::SWITCHER,
                'label_on'     => esc_html__('Yes', 'arraysubs'),
                'label_off'    => esc_html__('No', 'arraysubs'),
                'return_value' => 'yes',
                'default'      => '',
            ]
        );

        foreach (['access_version', 'mode', 'vis_show', 'vis_fallback', 'use_default_message'] as $key) {
            $element->add_control('arraysubs_' . $key, [
                'type' => Controls_Manager::HIDDEN,
                'default' => '',
            ]);
        }
        $element->add_control('arraysubs_compatibility', [
            'type' => CompatibilityNotice::CONTROL_TYPE,
            'raw' => '<div class="arraysubs-elementor-legacy"><strong>'
                . esc_html__('Original access rules are preserved', 'arraysubs')
                . '</strong><p>' . esc_html__('Opening or saving this page keeps its existing access behavior. These original rules are read-only until you choose to convert them.', 'arraysubs')
                . '</p><p data-arraysubs-legacy-summary></p><p>'
                . esc_html__('Conversion changes this draft to the current rules and requires login. Logged-out visibility and login-only overrides may change. Review every condition before publishing.', 'arraysubs')
                . '</p><button type="button" class="arraysubs-elementor-convert" data-arraysubs-convert>'
                . esc_html__('Convert to current rules', 'arraysubs') . '</button></div>',
            'condition' => ['arraysubs_enable' => 'yes'],
        ]);

        $this->addRestrictControls($element);

        $element->end_controls_section();
    }

    /**
     * Access conditions, their match logic, and denial handling.
     *
     * @param Controls_Stack $element Element.
     * @return void
     */
    private function addRestrictControls($element): void
    {
        $restrict_condition = [
            'arraysubs_enable' => 'yes',
            'arraysubs_access_version' => '2',
        ];

        $element->add_control(
            'arraysubs_access_heading',
            [
                'label'     => esc_html__('Who can access it', 'arraysubs'),
                'type'      => Controls_Manager::HEADING,
                'separator' => 'before',
                'condition' => $restrict_condition,
            ]
        );

        $element->add_control(
            'arraysubs_login_required',
            [
                'label'        => esc_html__('Logged-in users', 'arraysubs'),
                'description'  => esc_html__('Required while any condition below is set. Login is checked separately from Match Logic.', 'arraysubs'),
                'type'         => LoginSwitcher::CONTROL_TYPE,
                'classes'      => 'elementor-control-type-switcher',
                'label_on'     => esc_html__('Yes', 'arraysubs'),
                'label_off'    => esc_html__('No', 'arraysubs'),
                'return_value' => 'yes',
                'default'      => '',
                'condition'    => $restrict_condition,
            ]
        );

        $element->add_control(
            'arraysubs_status',
            [
                'label'       => esc_html__('Subscription Status', 'arraysubs'),
                'type'        => Controls_Manager::SELECT2,
                'multiple'    => true,
                'label_block' => true,
                'separator'   => 'before',
                'options'     => $this->getStatusOptions(),
                'select2options' => ['dropdownCssClass' => 'arraysubs-elementor-select-results'],
                'condition'   => $restrict_condition,
            ]
        );

        $element->add_control(
            'arraysubs_products',
            [
                'label'           => esc_html__('Active Subscription To Products', 'arraysubs'),
                'type'            => AjaxSelect::CONTROL_TYPE,
                'multiple'        => true,
                'label_block'     => true,
                'arraysubs_select' => [
                    'type'  => 'products',
                    // Subscription filter carried on a dedicated param so it does
                    // not collide with the dispatcher's `type` (route) param.
                    'query' => ['product_type' => 'subscription'],
                ],
                'condition'       => $restrict_condition,
            ]
        );

        $element->add_control(
            'arraysubs_variations',
            [
                'label'           => esc_html__('Active Subscription To Variations', 'arraysubs'),
                'type'            => AjaxSelect::CONTROL_TYPE,
                'multiple'        => true,
                'label_block'     => true,
                // Subscription filter rides on the non-colliding `product_type`
                // param (a top-level `type` would clobber the dispatcher route).
                'arraysubs_select' => [
                    'type'  => 'variations',
                    'query' => ['product_type' => 'subscription'],
                ],
                'condition'       => $restrict_condition,
            ]
        );

        $element->add_control(
            'arraysubs_purchased',
            [
                'label'           => esc_html__('Purchased Products (any purchase)', 'arraysubs'),
                'type'            => AjaxSelect::CONTROL_TYPE,
                'multiple'        => true,
                'label_block'     => true,
                'arraysubs_select' => [
                    'type' => 'products',
                ],
                'condition'       => $restrict_condition,
            ]
        );

        $element->add_control(
            'arraysubs_roles',
            [
                'label'       => esc_html__('User Roles', 'arraysubs'),
                'type'        => AjaxSelect::CONTROL_TYPE,
                'multiple'    => true,
                'label_block' => true,
                'arraysubs_select' => ['type' => 'roles'],
                'condition'   => $restrict_condition,
            ]
        );

        $element->add_control(
            'arraysubs_lifetime_spent',
            [
                'label'       => esc_html__('Minimum Lifetime Spend', 'arraysubs'),
                'type'        => Controls_Manager::NUMBER,
                'min'         => 0,
                'step'        => 0.01,
                'default'     => '',
                'condition'   => $restrict_condition,
            ]
        );

        // --- Feature Manager (Pro) gating ---
        $feature_set = array_merge($restrict_condition, ['arraysubs_feature!' => '']);

        $element->add_control(
            'arraysubs_feature',
            [
                'label'           => esc_html__('Plan Feature (Pro)', 'arraysubs'),
                'type'            => AjaxSelect::CONTROL_TYPE,
                'multiple'        => false,
                'label_block'     => true,
                'description'     => esc_html__('Choose a feature from your subscription plans. Requires ArraySubs Pro.', 'arraysubs'),
                'arraysubs_select' => [
                    'type' => 'features',
                ],
                'condition'       => $restrict_condition,
            ]
        );

        $element->add_control(
            'arraysubs_feature_match',
            [
                'label'       => esc_html__('How To Check It', 'arraysubs'),
                'type'        => Controls_Manager::SELECT,
                'default'     => 'has',
                'options'     => [
                    'has'        => esc_html__('Has the feature (on/off features)', 'arraysubs'),
                    'min_total'  => esc_html__('Combined amount across their plans is at least…', 'arraysubs'),
                    'min_single' => esc_html__('At least one plan provides at least…', 'arraysubs'),
                    'custom'     => esc_html__('Custom comparison (advanced)', 'arraysubs'),
                ],
                'description' => esc_html__('On/off (toggle) features: use "Has the feature". Numeric features (e.g. seats, API calls): use one of the "at least" options.', 'arraysubs'),
                'condition'   => $feature_set,
            ]
        );

        $element->add_control(
            'arraysubs_feature_value',
            [
                'label'       => esc_html__('Required Amount', 'arraysubs'),
                'type'        => Controls_Manager::NUMBER,
                'min'         => 0,
                'default'     => '',
                'description' => esc_html__('The number the feature must reach.', 'arraysubs'),
                'condition'   => array_merge($feature_set, [
                    'arraysubs_feature_match' => ['min_total', 'min_single', 'custom'],
                ]),
            ]
        );

        $element->add_control(
            'arraysubs_feature_op',
            [
                'label'     => esc_html__('Comparison', 'arraysubs'),
                'type'      => Controls_Manager::SELECT,
                'default'   => 'gte',
                'options'   => [
                    'gte' => esc_html__('At least (>=)', 'arraysubs'),
                    'gt'  => esc_html__('More than (>)', 'arraysubs'),
                    'eq'  => esc_html__('Exactly (=)', 'arraysubs'),
                    'neq' => esc_html__('Not equal (!=)', 'arraysubs'),
                    'lt'  => esc_html__('Less than (<)', 'arraysubs'),
                    'lte' => esc_html__('At most (<=)', 'arraysubs'),
                ],
                'condition' => array_merge($feature_set, ['arraysubs_feature_match' => 'custom']),
            ]
        );

        $element->add_control(
            'arraysubs_aggregation',
            [
                'label'       => esc_html__('Combine Multiple Plans By', 'arraysubs'),
                'type'        => Controls_Manager::SELECT,
                'default'     => 'sum',
                'description' => esc_html__('For presence (on/off) checks use the "Has the feature" mode instead.', 'arraysubs'),
                'options'     => [
                    'sum' => esc_html__('Sum — add values across plans', 'arraysubs'),
                    'max' => esc_html__('Max — highest single plan', 'arraysubs'),
                ],
                'condition'   => array_merge($feature_set, ['arraysubs_feature_match' => 'custom']),
            ]
        );

        $element->add_control(
            'arraysubs_logic_heading',
            [
                'label'     => esc_html__('Match Logic', 'arraysubs'),
                'type'      => Controls_Manager::HEADING,
                'separator' => 'before',
                'condition' => $restrict_condition,
            ]
        );

        $element->add_control(
            'arraysubs_condition',
            [
                'label'       => esc_html__('Match Logic', 'arraysubs'),
                'type'        => Controls_Manager::SELECT,
                'default'     => 'and',
                'options'     => [
                    'and' => esc_html__('Match ALL conditions (AND)', 'arraysubs'),
                    'or'  => esc_html__('Match ANY condition (OR)', 'arraysubs'),
                ],
                'description' => esc_html__('Applies to the conditions above. Visitors must still be logged in when a condition is set.', 'arraysubs'),
                'condition'   => $restrict_condition,
            ]
        );

        $element->add_control(
            'arraysubs_admin_heading',
            [
                'label'     => esc_html__('Always Show To Admins', 'arraysubs'),
                'type'      => Controls_Manager::HEADING,
                'separator' => 'before',
                'condition' => $restrict_condition,
            ]
        );

        $element->add_control(
            'arraysubs_show_to_admins',
            [
                'label'        => esc_html__('Always Show To Admins', 'arraysubs'),
                'description'  => esc_html__('Administrators can view this content without meeting any other condition.', 'arraysubs'),
                'type'         => Controls_Manager::SWITCHER,
                'label_on'     => esc_html__('Yes', 'arraysubs'),
                'label_off'    => esc_html__('No', 'arraysubs'),
                'return_value' => 'yes',
                'default'      => 'yes',
                'condition'    => $restrict_condition,
            ]
        );

        // --- Denial behaviour ---
        $element->add_control(
            'arraysubs_behaviour_heading',
            [
                'label'     => esc_html__('How denied access is handled', 'arraysubs'),
                'type'      => Controls_Manager::HEADING,
                'separator' => 'before',
                'condition' => $restrict_condition,
            ]
        );

        $element->add_control(
            'arraysubs_custom_message_enabled',
            [
                'label'        => esc_html__('Use custom message', 'arraysubs'),
                'description'  => $this->getMessageDescription(true),
                'type'         => Controls_Manager::SWITCHER,
                'label_on'     => esc_html__('Yes', 'arraysubs'),
                'label_off'    => esc_html__('No', 'arraysubs'),
                'return_value' => 'yes',
                'default'      => '',
                'condition'    => $restrict_condition,
            ]
        );

        $element->add_control(
            'arraysubs_message',
            [
                'label'       => esc_html__('Custom message', 'arraysubs'),
                'description' => $this->getMessageDescription(),
                'type'        => Controls_Manager::WYSIWYG,
                'default'     => '',
                'condition'   => array_merge($restrict_condition, ['arraysubs_custom_message_enabled' => 'yes']),
            ]
        );

        if ($this->translationLanguages() !== []) {
            // Elementor's panel is Backbone, so the shared React translate dialog
            // is opened through an editor event (assets/editor.js) rather than
            // rendered beside the control like form-builder fields.
            $element->add_control(
                'arraysubs_translate_message',
                [
                    'type'        => Controls_Manager::BUTTON,
                    'label'       => esc_html__('Translations', 'arraysubs'),
                    'text'        => esc_html__('Translate message', 'arraysubs'),
                    'button_type' => 'default',
                    'event'       => 'arraysubs:translate-message',
                    'description' => esc_html__('Enter this message in the other languages. The saved message stays in the default language.', 'arraysubs'),
                    'condition'   => array_merge($restrict_condition, ['arraysubs_custom_message_enabled' => 'yes', 'arraysubs_message!' => '']),
                ]
            );
        }

        // Note: the shortcode's `redirect` attribute is intentionally not exposed.
        // It performs wp_safe_redirect()+exit on denial, which cannot run safely
        // at container render time (output has already started inside the_content)
        // and would redirect the whole page — defeating partial, inline gating.
    }

    /**
     * Restricted Message help, linking to the default message it falls back to.
     *
     * Opens in a new tab so the Elementor editor keeps unsaved changes.
     *
     * @return string Escaped HTML.
     */
    private function getMessageDescription(bool $use_default = false): string
    {
        $link = sprintf(
            '<a href="%1$s" target="_blank" rel="noopener noreferrer">%2$s<span aria-hidden="true">&nbsp;&#8599;</span><span class="elementor-screen-only"> %3$s</span></a>',
            esc_url(arraysubs_get_content_gate_admin_url('default-message')),
            esc_html__('ArraySubs → Settings → Content Gate', 'arraysubs'),
            esc_html__('(opens in a new tab)', 'arraysubs')
        );

        if ($use_default) {
            return sprintf(
                /* translators: %s: "ArraySubs → Settings → Content Gate" link. */
                esc_html__('Turn this on to write a custom message. When off, show the default message from %s.', 'arraysubs'),
                $link
            );
        }

        return sprintf(
            /* translators: %s: "ArraySubs → Settings → Content Gate" link. */
            esc_html__('Shown in place of the content. Leave empty to use the default message from %s.', 'arraysubs'),
            $link
        );
    }

    /**
     * Start buffering a container's output when restriction is enabled.
     *
     * @param mixed $element Elementor element being rendered.
     * @return void
     */
    public function beforeRender($element): void
    {
        if (!$this->isTargetElement($element) || $this->isBuilderContext()) {
            return;
        }

        $raw = $element->get_data('settings');
        $raw = is_array($raw) ? $raw : [];
        $settings = $element->get_settings_for_display();
        if (($settings['arraysubs_enable'] ?? '') !== 'yes') {
            return;
        }

        $this->ensureShutdownGuard();
        $this->bufferStack[] = ['oid' => spl_object_id($element), 'level' => ob_get_level(), 'raw' => $raw];
        ob_start();
    }

    /**
     * Apply the restriction shortcode to a buffered container's output.
     *
     * @param mixed $element Elementor element being rendered.
     * @return void
     */
    public function afterRender($element): void
    {
        if (!($element instanceof \Elementor\Element_Base) || empty($this->bufferStack)) {
            return;
        }

        // Only close the buffer for the exact element instance that opened it.
        // Matching by live object id (not the saved get_id() string) is immune to
        // duplicate saved ids rendered in one pass.
        $top = end($this->bufferStack);
        if ($top['oid'] !== spl_object_id($element)) {
            return;
        }

        array_pop($this->bufferStack);

        $html = ob_get_clean();

        echo $this->applyRestriction($element->get_settings_for_display(), (string) $html, $top['raw']); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
    }

    /**
     * Register a one-time shutdown safety net that discards any restriction
     * buffer left open by an aborted inner render (exit/wp_die/wp_redirect inside
     * a gated container). Discarding — rather than flushing — keeps the gate
     * fail-closed: restricted content is never emitted ungated.
     *
     * @return void
     */
    private function ensureShutdownGuard(): void
    {
        if ($this->shutdownHooked) {
            return;
        }

        $this->shutdownHooked = true;

        add_action('shutdown', function () {
            // Drain LIFO: discard any output buffered above each unclosed frame.
            while (!empty($this->bufferStack)) {
                $frame = array_pop($this->bufferStack);
                while (ob_get_level() > $frame['level']) {
                    ob_end_clean();
                }
            }
        }, 0);
    }

    /**
     * Build shortcode attributes from settings and delegate to the registered
     * shortcode callback (no restriction logic is duplicated here).
     *
     * @param array  $s    Resolved element settings.
     * @param string $html Rendered inner HTML.
     * @return string
     */
    private function applyRestriction(array $s, string $html, ?array $raw = null): string
    {
        $raw = $raw ?? $s;
        $legacy = RestrictionSettings::isLegacy($raw);
        // Conditional controls can remove stored fields from display settings,
        // including imported numeric version markers. Keep source values except
        // genuine dynamic values that Elementor successfully parsed.
        $display = $s;
        $s = array_replace($s, $raw);
        foreach (($raw['__dynamic__'] ?? []) as $key => $value) {
            if (array_key_exists($key, $display)) {
                $s[$key] = $display[$key];
            }
        }
        if (($s['arraysubs_enable'] ?? '') !== 'yes') {
            return $html;
        }

        // The administrator's copy differs from everyone else's as well.
        RestrictionCache::markUncacheable('gate');

        if (($s['arraysubs_show_to_admins'] ?? 'yes') === 'yes' && current_user_can('manage_options')) {
            return $html;
        }

        $descriptor = $legacy ? RestrictionCompatibility::legacy(RestrictionSettings::canonicalRaw($raw), 'elementor') : [];
        if ($legacy && $descriptor['mode'] === 'visibility' && !$descriptor['loginOnly']) {
            return $this->callShortcode('arraysubs_visibility', [
                'show' => $descriptor['show'],
                'fallback' => $descriptor['fallback'],
                'prerendered' => 'true',
            ], $html);
        }

        $feature = $this->featureAttributes($s);

        $status     = $this->toCsv($s['arraysubs_status'] ?? '');
        $products   = $this->toCsv($s['arraysubs_products'] ?? '');
        $variations = $this->toCsv($s['arraysubs_variations'] ?? '');
        $purchased  = $this->toCsv($s['arraysubs_purchased'] ?? '');
        $lifetime   = (string) ($s['arraysubs_lifetime_spent'] ?? '');
        $roles      = $this->toCsv($s['arraysubs_roles'] ?? '');
        // Login is a prerequisite, never an alternative in the AND/OR group.
        // Enforce it again at render time for saved or externally supplied data
        // that has not passed through the editor's automatic login switch.
        $has_conditions = $status !== '' || $products !== '' || $variations !== ''
            || $purchased !== '' || $roles !== '' || $feature['feature'] !== ''
            || ($lifetime !== '' && is_numeric($lifetime));
        $login_required = (!$legacy && $has_conditions) || ($s['arraysubs_login_required'] ?? '') === 'yes';
        $use_custom_message = RestrictionSettings::useCustomMessage($raw, $legacy);
        $message = $legacy && $descriptor['mode'] === 'visibility' ? $descriptor['fallback'] : (string) ($s['arraysubs_message'] ?? '');

        $atts = [
            'status'         => $status,
            'products'       => $products,
            'variations'     => $variations,
            'purchased'      => $purchased,
            'lifetime_spent' => $lifetime,
            'feature'        => $feature['feature'],
            'feature_min'    => $feature['feature_min'],
            'feature_op'     => $feature['feature_op'],
            'aggregation'    => $feature['aggregation'],
            'roles'          => $roles,
            'condition'      => arraysubs_normalize_condition_logic($s['arraysubs_condition'] ?? null),
            'message'        => $use_custom_message ? wp_kses_post($message) : '',
            'access_version' => $legacy ? '1' : '2',
            // Force empty: redirect-on-deny is unsafe at render time (see addRestrictControls()).
            'redirect'       => '',
            'login_required' => $login_required ? 'true' : 'false',
            'show_to_admins' => (($s['arraysubs_show_to_admins'] ?? 'yes') === 'yes') ? 'true' : 'false',
            // The buffered HTML is already shortcode-expanded by Elementor.
            'prerendered'    => 'true',
        ];

        return $this->callShortcode('arraysubs_restrict', $atts, $html);
    }

    /**
     * Translate the guided "How to check it" mode into the shortcode's raw
     * feature attributes (feature_op / aggregation / feature_min).
     *
     * - has        -> presence test: aggregation=any, op>=, min 1 (works for toggle features)
     * - min_total  -> aggregation=sum, op>=, min=amount  (numeric: total across plans)
     * - min_single -> aggregation=max, op>=, min=amount  (numeric: best single plan)
     * - custom     -> user-chosen operator + aggregation + amount
     *
     * @param array $s Resolved element settings.
     * @return array{feature:string,feature_min:string,feature_op:string,aggregation:string}
     */
    private function featureAttributes(array $s): array
    {
        $feature = trim((string) ($s['arraysubs_feature'] ?? ''));

        if ($feature === '') {
            return ['feature' => '', 'feature_min' => '', 'feature_op' => '>=', 'aggregation' => 'sum'];
        }

        $match  = $s['arraysubs_feature_match'] ?? 'has';
        $amount = (string) ($s['arraysubs_feature_value'] ?? '');

        switch ($match) {
            case 'min_total':
                return ['feature' => $feature, 'feature_min' => ($amount !== '' ? $amount : '1'), 'feature_op' => '>=', 'aggregation' => 'sum'];

            case 'min_single':
                return ['feature' => $feature, 'feature_min' => ($amount !== '' ? $amount : '1'), 'feature_op' => '>=', 'aggregation' => 'max'];

            case 'custom':
                // Entity-safe control keys keep Elementor's escaped default
                // values selectable, then translate to the shared operators.
                $operator = html_entity_decode((string) ($s['arraysubs_feature_op'] ?? 'gte'), ENT_QUOTES, 'UTF-8');
                $operators = ['gte' => '>=', 'gt' => '>', 'eq' => '=', 'neq' => '!=', 'lt' => '<', 'lte' => '<='];
                return [
                    'feature'     => $feature,
                    'feature_min' => $amount,
                    'feature_op'  => $operators[$operator] ?? $operator,
                    'aggregation' => (string) ($s['arraysubs_aggregation'] ?? 'sum'),
                ];

            case 'has':
            default:
                return ['feature' => $feature, 'feature_min' => '1', 'feature_op' => '>=', 'aggregation' => 'any'];
        }
    }

    /**
     * Invoke a registered shortcode callback directly with an attributes array.
     *
     * Reuses the live handler instance registered by the plugin's own shortcode
     * services, avoiding both re-instantiation side effects and shortcode-string
     * escaping. Falls back to the raw content if the shortcode is not registered
     * (e.g. Members Access feature disabled).
     *
     * @param string $tag     Shortcode tag.
     * @param array  $atts    Attributes.
     * @param string $content Inner content.
     * @return string
     */
    private function callShortcode(string $tag, array $atts, string $content): string
    {
        global $shortcode_tags;

        if (isset($shortcode_tags[$tag]) && is_callable($shortcode_tags[$tag])) {
            return (string) call_user_func($shortcode_tags[$tag], $atts, $content, $tag);
        }

        return $content;
    }

    /**
     * Enqueue the editor-side custom control view and its REST config.
     *
     * @return void
     */
    public function enqueueEditorAssets(): void
    {
        $handle = 'arraysubs-elementor-editor';

        // Elementor uses its own editor document, omitting the normal admin
        // scheme class and variables. Reuse WordPress's native definitions.
        wp_enqueue_style(
            $handle,
            Config::get('plugin.url') . 'src/Features/ElementorIntegration/assets/editor.css',
            ['wp-components', 'wp-base-styles'],
            Config::get('plugin.version')
        );

        wp_enqueue_script(
            $handle,
            Config::get('plugin.url') . 'src/Features/ElementorIntegration/assets/editor.js',
            ['jquery', 'elementor-editor', 'underscore', 'wp-api-fetch'],
            Config::get('plugin.version'),
            true
        );

        wp_add_inline_script($handle, 'window.ArraySubsElementor = ' . wp_json_encode([
            // Full URL for the jQuery fallback; `path` is used by wp.apiFetch,
            // whose nonce middleware survives nonce rotation in long sessions.
            'restUrl' => esc_url_raw(rest_url('arraysubs/v1/members-access/select-options')),
            'path'    => '/arraysubs/v1/members-access/select-options',
            'nonce'   => wp_create_nonce('wp_rest'),
            'adminColorClass' => 'admin-color-' . sanitize_html_class((string) get_user_option('admin_color'), 'modern'),
            'savedSettings' => RestrictionSettings::savedMap((int) (get_the_ID() ?: absint($_GET['post'] ?? 0))),
            'compatibility' => [
                'loginOnly' => __('Any logged-in user can access this content; the other conditions are ignored.', 'arraysubs'),
                'loggedIn' => __('Shown to logged-in users. Everyone else sees the saved fallback, which can be empty.', 'arraysubs'),
                'loggedOut' => __('Shown to logged-out visitors. Logged-in users see the saved fallback, which can be empty.', 'arraysubs'),
                'conditions' => __('Uses the original subscription, role, purchase, and plan-feature conditions.', 'arraysubs'),
            ],
            'translateTitle' => __('Translate custom message', 'arraysubs'),
        ]) . ';', 'before');

        $languages = $this->translationLanguages();
        if ($languages === []) {
            return;
        }

        // The translate dialog is React; the Backbone button control calls it through
        // window.arraySubsTranslateField (see assets/editor.js).
        $translate_asset_file = Config::get('plugin.public_path') . 'build/admin/elementor-translate.asset.php';
        $translate_asset = file_exists($translate_asset_file)
            ? require $translate_asset_file
            : ['dependencies' => ['react', 'react-dom', 'wp-i18n'], 'version' => Config::get('plugin.version')];
        wp_enqueue_style(
            'arraysubs-elementor-translate',
            Config::get('plugin.public_url') . 'build/admin/elementor-translate.css',
            ['buttons'],
            $translate_asset['version']
        );
        wp_enqueue_script(
            'arraysubs-elementor-translate',
            Config::get('plugin.public_url') . 'build/admin/elementor-translate.js',
            $translate_asset['dependencies'],
            $translate_asset['version'],
            true
        );
        wp_add_inline_script('arraysubs-elementor-translate', 'window.arraySubsTranslateEnv = ' . wp_json_encode([
            'apiBaseUrl'   => esc_url_raw(rest_url()),
            'nonce'        => wp_create_nonce('wp_rest'),
            // Same shape as window.arraySubs.env.translations in the admin app.
            'translations' => Providers::env(),
        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';', 'before');
    }

    /**
     * Target languages of the active saved-text provider; empty without a
     * provider, without targets, or for users who may not translate.
     *
     * @return array<int, array{code: string, name: string, locale: string}>
     */
    private function translationLanguages(): array
    {
        if ($this->translation_languages === null) {
            $this->translation_languages = Providers::env()['languages'];
        }
        return $this->translation_languages;
    }

    /**
     * Whether the element is a Container (Flexbox or Grid layout).
     *
     * @param mixed $element Elementor element.
     * @return bool
     */
    private function isTargetElement($element): bool
    {
        return ($element instanceof \Elementor\Element_Base)
            && $element->get_name() === 'container';
    }

    /**
     * Whether we are in the Elementor editor or its preview (never gate there).
     *
     * @return bool
     */
    private function isBuilderContext(): bool
    {
        if (!class_exists('\Elementor\Plugin')) {
            return false;
        }

        $plugin = \Elementor\Plugin::$instance;

        return ($plugin->editor && $plugin->editor->is_edit_mode())
            || ($plugin->preview && $plugin->preview->is_preview_mode());
    }

    /**
     * Normalise a control value (array or scalar) to a comma-separated string.
     *
     * @param mixed $value Control value.
     * @return string
     */
    private function toCsv($value): string
    {
        if (is_array($value)) {
            $value = array_filter(array_map(static function ($v) {
                return trim((string) $v);
            }, $value), static function ($v) {
                return $v !== '';
            });

            return implode(',', $value);
        }

        return trim((string) $value);
    }

    /**
     * Subscription status options (short slugs the shortcode expects).
     *
     * @return array<string,string>
     */
    private function getStatusOptions(): array
    {
        $options = [];

        if (function_exists('arraysubs_get_subscription_statuses')) {
            foreach (arraysubs_get_subscription_statuses() as $slug => $label) {
                $short = preg_replace('/^arraysubs-/', '', $slug);
                $options[$short] = $label;
            }
        }

        return $options;
    }
}
