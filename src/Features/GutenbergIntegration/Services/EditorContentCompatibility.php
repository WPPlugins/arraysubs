<?php

/** Read-only editor migration before JavaScript can lose original JSON types. */
namespace ArraySubs\Features\GutenbergIntegration\Services;

defined('ABSPATH') || exit;


final class EditorContentCompatibility
{
    private static $requests = [];
    private static $activeScopes = 0;

    /** Register alongside the normal REST controllers, including synced patterns. */
    public static function register(): void
    {
        foreach (get_post_types(['show_in_rest' => true]) as $post_type) {
            // Keep the response adapter ahead of ordinary response filters.
            add_filter('rest_prepare_' . $post_type, [self::class, 'prepareResponse'], 5, 3);
        }
        add_filter('rest_prepare_revision', [self::class, 'prepareResponse'], 5, 3);
        add_filter('rest_dispatch_request', [self::class, 'prepareSiteEditorDispatch'], 20, 4);
        add_filter('rest_request_before_callbacks', [self::class, 'enterRequest'], PHP_INT_MIN, 3);
        add_filter('rest_request_after_callbacks', [self::class, 'leaveRequest'], PHP_INT_MAX, 3);
        // Templates do not use rest_prepare_{type}. This runs for internal REST
        // dispatch/preloads as well as HTTP requests, after route permissions.
        add_filter('rest_request_after_callbacks', [self::class, 'prepareSiteEditorResponse'], 20, 3);
    }

    public static function enterRequest($response, $handler, $request)
    {
        self::$requests[] = $request;
        return $response;
    }

    public static function leaveRequest($response, $handler, $request)
    {
        self::removeRequest($request);
        return $response;
    }

    private static function removeRequest($request): void
    {
        foreach (self::$requests as $index => $active) {
            if ($active === $request) {
                // Also discard scopes whose callback threw before its REST
                // after-callback filter could run.
                self::$requests = array_slice(self::$requests, 0, $index);
                break;
            }
        }
    }

    /** Core applies block hooks inside its controllers, before response filters. */
    public static function prepareSiteEditorDispatch($result, $request, $route, $handler)
    {
        $controller = is_array($handler['callback'] ?? null) ? $handler['callback'][0] : null;
        $core_content_controller = $controller instanceof \WP_REST_Posts_Controller
            || $controller instanceof \WP_REST_Revisions_Controller
            || $controller instanceof \WP_REST_Templates_Controller
            || $controller instanceof \WP_REST_Widgets_Controller;
        if ($result !== null || !$core_content_controller
            || !in_array($request->get_method(), ['GET', 'HEAD'], true)
            || strpos($route, '/wp/v2/') !== 0 || !is_user_logged_in()) {
            return $result;
        }
        if ($request->get_param('context') !== 'edit') {
            if (!self::$activeScopes) {
                return $result;
            }
            $completed = false;
            try {
                $response = call_user_func($handler['callback'], $request);
                $completed = true;
                return $response;
            } finally {
                if (!$completed) {
                    self::removeRequest($request);
                }
            }
        }
        // REST has already run this route's permission callback. Scope the
        // parser adapter to this read, retaining any existing parser behavior.
        $previous_class = EditorBlockParser::$originalClass;
        $parser = static function ($class) use ($request) {
            // A nested view request must retain its ordinary parser behavior.
            if (end(self::$requests) !== $request) {
                return $class;
            }
            if ($class !== EditorBlockParser::class) {
                EditorBlockParser::$originalClass = $class;
            }
            return EditorBlockParser::class;
        };
        add_filter('block_parser_class', $parser, PHP_INT_MAX);
        self::$activeScopes++;
        $completed = false;
        try {
            $response = call_user_func($handler['callback'], $request);
            $completed = true;
            return $response;
        } finally {
            remove_filter('block_parser_class', $parser, PHP_INT_MAX);
            EditorBlockParser::$originalClass = $previous_class;
            self::$activeScopes--;
            if (!$completed) {
                self::removeRequest($request);
            }
        }
    }

    /** Change only authorized edit-context response data, never the stored post. */
    public static function prepareResponse($response, $post, $request)
    {
        if (!$response instanceof \WP_REST_Response || !$post instanceof \WP_Post
            || $request->get_param('context') !== 'edit') {
            return $response;
        }
        $capability_id = $post->post_type === 'revision' ? $post->post_parent : $post->ID;
        if (!current_user_can('edit_post', $capability_id)) {
            return $response;
        }
        $data = $response->get_data();
        if (!isset($data['content']['raw']) || !is_string($data['content']['raw'])) {
            return $response;
        }
        $data['content']['raw'] = self::normalizeContent($data['content']['raw']);
        $response->set_data($data);
        return $response;
    }

    /** Only the authenticated core template/widget edit routes use this fallback. */
    public static function prepareSiteEditorResponse($response, $handler, $request)
    {
        if (!$response instanceof \WP_REST_Response || $response->get_status() >= 400
            || $request->get_param('context') !== 'edit'
            || !preg_match('#^/wp/v2/(templates|template-parts|widgets)(?:/|$)#', $request->get_route())
            || !current_user_can('edit_theme_options')) {
            return $response;
        }
        $response->set_data(self::normalizeSiteEditorData($response->get_data()));
        return $response;
    }

    private static function normalizeSiteEditorData($data)
    {
        if (!is_array($data)) {
            return $data;
        }
        if (isset($data['content']['raw']) && is_string($data['content']['raw'])) {
            $data['content']['raw'] = self::normalizeContent($data['content']['raw']);
        }
        if (($data['id_base'] ?? '') === 'block' && isset($data['instance']['raw']['content'])
            && is_string($data['instance']['raw']['content'])) {
            $original = $data['instance']['raw']['content'];
            $content = self::normalizeContent($original);
            if ($content !== $original) {
                $data['instance']['raw']['content'] = $content;
                // Core accepts either raw or its signed serialized equivalent.
                // Keep both response representations consistent without saving.
                $serialized = serialize($data['instance']['raw']);
                $data['instance']['encoded'] = base64_encode($serialized);
                $data['instance']['hash'] = wp_hash($serialized);
            }
        }
        foreach ($data as $key => $item) {
            if (is_int($key) && is_array($item)) {
                $data[$key] = self::normalizeSiteEditorData($item);
            }
        }
        return $data;
    }

    /** Preserve inner HTML and nested block content while versioning old attributes. */
    public static function normalizeContent(string $content): string
    {
        if (strpos($content, 'wp:arraysubs/content-restricted') === false) {
            return $content;
        }
        $changed = false;
        $parser_class = apply_filters('block_parser_class', 'WP_Block_Parser');
        $parser = new $parser_class();
        // Inspect the untouched tree here so adapter changes cannot be hidden
        // from the decision to serialize the normalized response content.
        $parsed = $parser instanceof EditorBlockParser
            ? $parser->parseOriginal($content) : $parser->parse($content);
        $blocks = self::normalizeBlocks($parsed, $changed);
        return $changed ? serialize_blocks($blocks) : $content;
    }

    public static function normalizeBlocks(array $blocks, bool &$changed): array
    {
        foreach ($blocks as &$block) {
            if (($block['blockName'] ?? '') === Hooks::BLOCK_NAME) {
                $raw = is_array($block['attrs'] ?? null) ? $block['attrs'] : [];
                $original = LegacyAttributes::forEditor($raw);
                if ($original !== $raw) {
                    // PHP still distinguishes an imported 1.0 from integer 1.
                    // Resolve that original schema contract before JS parses it.
                    $block['attrs'] = $original;
                    $changed = true;
                }
            }
            if (!empty($block['innerBlocks'])) {
                $block['innerBlocks'] = self::normalizeBlocks($block['innerBlocks'], $changed);
            }
        }
        unset($block);
        return $blocks;
    }
}
