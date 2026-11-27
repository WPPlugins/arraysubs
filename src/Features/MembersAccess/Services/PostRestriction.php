<?php

/**
 * Per-post restriction admin wiring.
 *
 * Adds the "Access Restriction" configurator to every editable post type:
 *
 * - Block editor post types get a document-sidebar panel (registered from the
 *   `admin/post-restriction-gutenberg` bundle).
 * - Classic editor post types get a side metabox rendered below the Publish box
 *   (`admin/post-restriction-classic` bundle).
 *
 * Both surfaces render the same summary + "Configure" modal and share the same
 * select-options REST endpoint used by the Restricted Content block.
 *
 * The configuration itself lives in PostRestrictionConfig; the access decision
 * lives in PostRestrictionGate.
 *
 * @package ArraySubs\Features\MembersAccess\Services
 */

namespace ArraySubs\Features\MembersAccess\Services;

defined('ABSPATH') || exit;

use ArraySubs\Supports\Config;

/**
 * Class PostRestriction
 */
class PostRestriction
{
    /**
     * Enable auto-loading.
     *
     * @var bool
     */
    public static $loadable = true;

    /**
     * Nonce action/name used by the classic metabox.
     */
    const NONCE_ACTION = 'arraysubs_post_restriction_save';
    const NONCE_NAME   = 'arraysubs_post_restriction_nonce';

    /**
     * Form field carrying the JSON configuration in the classic editor.
     */
    const FORM_FIELD = 'arraysubs_post_restriction_config';

    /**
     * Constructor.
     */
    public function __construct()
    {
        if (!arraysubs_is_members_access_enabled()) {
            return;
        }

        add_action('rest_api_init', [$this, 'registerRestField']);
        add_action('add_meta_boxes', [$this, 'registerMetaBox'], 10, 2);
        add_action('save_post', [$this, 'saveClassicMetaBox'], 10, 2);
        add_action('enqueue_block_editor_assets', [$this, 'enqueueBlockEditorAssets']);
        add_action('admin_enqueue_scripts', [$this, 'enqueueClassicAssets']);

        // Runs before UrlRestrictor (priority 10) so a per-post rule wins, which
        // matches the precedence the access-rule conflict detector reports.
        add_action('template_redirect', [$this, 'maybeRedirect'], 9);
    }

    /**
     * Post types that can carry a per-post restriction.
     *
     * @return string[]
     */
    public static function supportedPostTypes(): array
    {
        $types = get_post_types(['show_ui' => true], 'objects');
        $out   = [];

        foreach ($types as $type) {
            if (!$type->public || 'attachment' === $type->name) {
                continue;
            }

            $out[] = $type->name;
        }

        /**
         * Filter the post types that expose the per-post access restriction UI.
         *
         * @param string[] $out Post type names.
         */
        return array_values(array_unique((array) apply_filters('arraysubs_post_restriction_post_types', $out)));
    }

    /**
     * Expose the configuration as a JSON string field on every supported type.
     *
     * A top-level REST field is used rather than `register_post_meta` because
     * meta is only present in the posts REST schema for post types that support
     * `custom-fields`, which many custom post types do not.
     *
     * @return void
     */
    public function registerRestField(): void
    {
        register_rest_field(
            self::supportedPostTypes(),
            PostRestrictionConfig::REST_FIELD,
            [
                'get_callback'    => static function ($post) {
                    return (string) wp_json_encode(PostRestrictionConfig::get((int) ($post['id'] ?? 0)));
                },
                'update_callback' => static function ($value, $post) {
                    if (!$post instanceof \WP_Post || !current_user_can('edit_post', $post->ID)) {
                        return;
                    }

                    PostRestrictionConfig::save($post->ID, $value);
                },
                'schema'          => [
                    'description' => __('ArraySubs per-post access restriction configuration (JSON).', 'arraysubs'),
                    'type'        => 'string',
                    'context'     => ['view', 'edit'],
                ],
            ]
        );
    }

    /**
     * Register the classic-editor metabox for non-block post types.
     *
     * @param string   $post_type Current post type.
     * @param \WP_Post $post      Current post.
     * @return void
     */
    public function registerMetaBox($post_type, $post): void
    {
        if (!in_array($post_type, self::supportedPostTypes(), true)) {
            return;
        }

        if (use_block_editor_for_post_type($post_type)) {
            return; // Block editor gets the document sidebar panel instead.
        }

        add_meta_box(
            'arraysubs-post-restriction',
            __('ArraySubs Access Restriction', 'arraysubs'),
            [$this, 'renderMetaBox'],
            $post_type,
            'side',
            'low'
        );
    }

    /**
     * Render the metabox mount point.
     *
     * The React app mounts into the container and keeps the hidden input in
     * sync, so the configuration is submitted with the post form.
     *
     * @param \WP_Post $post Current post.
     * @return void
     */
    public function renderMetaBox($post): void
    {
        wp_nonce_field(self::NONCE_ACTION, self::NONCE_NAME);

        $config = PostRestrictionConfig::get((int) $post->ID);

        printf(
            '<div class="arraysubs-post-restriction-metabox" data-arraysubs-post-restriction="1"></div>'
            . '<input type="hidden" name="%1$s" id="%1$s" value="%2$s" />',
            esc_attr(self::FORM_FIELD),
            esc_attr((string) wp_json_encode($config))
        );
    }

    /**
     * Persist the classic-editor metabox value.
     *
     * @param int      $post_id Post ID.
     * @param \WP_Post $post    Post object.
     * @return void
     */
    public function saveClassicMetaBox($post_id, $post): void
    {
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return;
        }

        // Absent nonce means this is not the classic metabox submission (e.g. a
        // REST save from the block editor), so leave the stored value alone.
        $nonce = isset($_POST[self::NONCE_NAME]) ? sanitize_text_field(wp_unslash($_POST[self::NONCE_NAME])) : '';
        if ($nonce === '' || !wp_verify_nonce($nonce, self::NONCE_ACTION)) {
            return;
        }

        // save_post also fires for posts created while handling this request
        // (notes, revisions, child objects). Only the submitted editor post
        // of a type that renders the metabox may receive its configuration.
        $submitted_id = isset($_POST['post_ID']) ? absint(wp_unslash($_POST['post_ID'])) : 0;
        if (
            !$post instanceof \WP_Post
            || $submitted_id !== (int) $post_id
            || wp_is_post_revision($post_id)
            || wp_is_post_autosave($post_id)
            || !in_array($post->post_type, self::supportedPostTypes(), true)
            || !current_user_can('edit_post', $post_id)
        ) {
            return;
        }

        $raw = isset($_POST[self::FORM_FIELD]) ? wp_unslash($_POST[self::FORM_FIELD]) : '';

        PostRestrictionConfig::save((int) $post_id, is_string($raw) ? $raw : '');
    }

    /**
     * Enqueue the block-editor document sidebar panel.
     *
     * @return void
     */
    public function enqueueBlockEditorAssets(): void
    {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;

        if (!$screen || 'post' !== $screen->base) {
            return; // Not the post editor (site editor, widgets screen, ...).
        }

        if (!in_array((string) $screen->post_type, self::supportedPostTypes(), true)) {
            return;
        }

        wp_enqueue_editor();

        $this->enqueueBundle(
            'arraysubs-post-restriction-gutenberg',
            'admin/post-restriction-gutenberg',
            ['wp-plugins', 'wp-editor', 'wp-components', 'wp-element', 'wp-data', 'wp-i18n', 'wp-api-fetch', 'wp-url']
        );
    }

    /**
     * Enqueue the classic-editor metabox app.
     *
     * @param string $hook Current admin page hook.
     * @return void
     */
    public function enqueueClassicAssets($hook): void
    {
        if (!in_array($hook, ['post.php', 'post-new.php'], true)) {
            return;
        }

        $screen = function_exists('get_current_screen') ? get_current_screen() : null;

        if (!$screen || !in_array((string) $screen->post_type, self::supportedPostTypes(), true)) {
            return;
        }

        if (use_block_editor_for_post_type((string) $screen->post_type)) {
            return;
        }

        wp_enqueue_style('wp-components');
        wp_enqueue_editor();

        $this->enqueueBundle(
            'arraysubs-post-restriction-classic',
            'admin/post-restriction-classic',
            ['wp-components', 'wp-element', 'wp-i18n', 'wp-api-fetch', 'wp-url']
        );
    }

    /**
     * Enqueue a built bundle plus its stylesheet and runtime data.
     *
     * @param string   $handle   Script handle.
     * @param string   $bundle   Bundle path under public/build (no extension).
     * @param string[] $fallback Fallback dependencies when the asset file is missing.
     * @return void
     */
    private function enqueueBundle(string $handle, string $bundle, array $fallback): void
    {
        $build_url  = Config::get('plugin.public_url') . 'build/' . $bundle;
        $build_path = Config::get('plugin.public_path') . 'build/' . $bundle;
        $asset_file = $build_path . '.asset.php';

        $asset = file_exists($asset_file)
            ? require $asset_file
            : ['dependencies' => $fallback, 'version' => Config::get('plugin.version')];

        wp_enqueue_script(
            $handle,
            $build_url . '.js',
            $asset['dependencies'] ?? $fallback,
            $asset['version'] ?? Config::get('plugin.version'),
            true
        );

        if (file_exists($build_path . '.css')) {
            wp_enqueue_style(
                $handle,
                $build_url . '.css',
                ['wp-components'],
                $asset['version'] ?? Config::get('plugin.version')
            );

            if (file_exists($build_path . '-rtl.css')) {
                wp_style_add_data($handle, 'rtl', 'replace');
            }
        }

        wp_add_inline_script(
            $handle,
            'window.ArraySubsPostRestriction = ' . wp_json_encode($this->runtimeData()) . ';',
            'before'
        );

        wp_set_script_translations($handle, 'arraysubs', Config::get('plugin.path') . 'languages');
    }

    /**
     * Runtime data shared by both editor surfaces.
     *
     * @return array<string,mixed>
     */
    private function runtimeData(): array
    {
        return [
            'restPath'       => '/arraysubs/v1/members-access/select-options',
            'restField'      => PostRestrictionConfig::REST_FIELD,
            'formField'      => self::FORM_FIELD,
            'statuses'       => $this->statusOptions(),
            'roles'          => $this->roleOptions(),
            'defaults'       => PostRestrictionConfig::defaults(),
            'defaultMessage' => wp_strip_all_tags(arraysubs_resolve_restricted_message('', 0)),
            'contentGateUrl' => esc_url_raw(arraysubs_get_content_gate_admin_url('default-message')),
        ];
    }

    /**
     * Subscription status options as { value, label } (short slugs).
     *
     * @return array<int,array{value:string,label:string}>
     */
    private function statusOptions(): array
    {
        $options = [];

        if (function_exists('arraysubs_get_subscription_statuses')) {
            foreach (arraysubs_get_subscription_statuses() as $slug => $label) {
                $options[] = [
                    'value' => (string) preg_replace('/^arraysubs-/', '', $slug),
                    'label' => $label,
                ];
            }
        }

        return $options;
    }

    /**
     * WordPress role options as { value, label }.
     *
     * @return array<int,array{value:string,label:string}>
     */
    private function roleOptions(): array
    {
        $options = [];

        if (function_exists('wp_roles')) {
            foreach (wp_roles()->get_names() as $slug => $label) {
                $options[] = ['value' => $slug, 'label' => $label];
            }
        }

        return $options;
    }

    /**
     * Redirect a denied visitor away from a gated singular view.
     *
     * @return void
     */
    public function maybeRedirect(): void
    {
        if (is_admin() || !is_singular() || is_feed() || (defined('REST_REQUEST') && REST_REQUEST)) {
            return;
        }

        $post_id = (int) get_queried_object_id();
        if ($post_id <= 0) {
            return;
        }

        $config = PostRestrictionConfig::get($post_id);

        if (!PostRestrictionConfig::isActive($config) || $config['deniedAction'] !== 'redirect') {
            return;
        }

        if (PostRestrictionGate::evaluate(get_current_user_id(), $config)) {
            return;
        }

        $target = PostRestrictionGate::redirectUrl($config);

        // No target, or a target that would bounce the visitor back here: fall
        // through so the_content still renders the restricted message.
        if ($target === '' || $this->isCurrentRequest($target, $config, $post_id)) {
            return;
        }

        $host = wp_parse_url($target, PHP_URL_HOST);

        if ($host) {
            add_filter('allowed_redirect_hosts', static function ($hosts) use ($host) {
                $hosts[] = $host;
                return $hosts;
            });
        }

        RestrictionCache::markUncacheable('denial');
        wp_safe_redirect($target, 302);
        exit;
    }

    /**
     * Whether a redirect target points back at the page being rendered.
     *
     * @param string $target  Resolved redirect URL.
     * @param array  $config  Sanitised configuration.
     * @param int    $post_id Current post ID.
     * @return bool
     */
    private function isCurrentRequest(string $target, array $config, int $post_id): bool
    {
        if ($config['redirectType'] === 'page' && absint($config['redirectPageId']) === $post_id) {
            return true;
        }

        $target_path  = (string) wp_parse_url($target, PHP_URL_PATH);
        $current_path = isset($_SERVER['REQUEST_URI'])
            ? (string) wp_parse_url(sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'])), PHP_URL_PATH)
            : '';

        if ($target_path === '' || $current_path === '') {
            return false;
        }

        return untrailingslashit($target_path) === untrailingslashit($current_path);
    }
}
