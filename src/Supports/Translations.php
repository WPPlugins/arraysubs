<?php

namespace ArraySubs\Supports;

defined('ABSPATH') || exit;

/**
 * Preload one JavaScript catalog per plugin and locale before its first script.
 * WordPress language packs remain available as per-script fallbacks; bundled,
 * system and Loco custom combined catalogs override their translated messages.
 */
final class Translations
{
    private array $plugins;
    private array $manifests = [];
    private array $catalogs = [];
    private array $prepared = [];
    private array $combined = [];
    private array $preparedDomains = [];
    /** Avoid redirecting native per-script fallback lookups to the combined file. */
    private bool $loadingCatalog = false;
    /** True while a catalog is looked up under its real chunk path. */
    private bool $realPaths = false;

    public function __construct()
    {
        $this->plugins = apply_filters('arraysubs_translation_plugins', [
            'arraysubs' => Config::get('plugin.file'),
        ]);
        add_action('init', [$this, 'registerTextdomains'], 0);
        add_filter('print_scripts_array', [$this, 'prepareScripts']);
        add_filter('load_script_translations', [$this, 'validateCatalog'], PHP_INT_MAX, 4);
        add_filter('load_script_textdomain_relative_path', [$this, 'aliasRelativePath'], 10, 2);
        add_filter('loco_compile_script_reference', [$this, 'keepAliasReference'], 10, 3);
        add_filter('loco_compile_single_json', [$this, 'locoCombinedFile'], 10, 3);
        add_action('loco_file_written', [$this, 'locoPoSaved']);
        add_filter('load_script_translation_file', [$this, 'combinedFile'], 10, 3);
        add_filter('pre_load_script_translations', [$this, 'skipPreparedCatalog'], 10, 4);
    }

    public function registerTextdomains(): void
    {
        foreach ($this->plugins as $domain => $file) {
            load_plugin_textdomain($domain, false, dirname(plugin_basename($file)) . '/languages');
        }
    }

    /** Validate the final filtered catalog before WordPress embeds its JSON. */
    public function validateCatalog($json, $file, $handle, $domain)
    {
        if (!isset($this->plugins[$domain])) {
            return $json;
        }
        $decoded = is_string($json) ? json_decode($json, true) : null;
        if (!$this->loadingCatalog && is_string($file)
            && basename($file) === $domain . '-' . determine_locale() . '.json') {
            $merged = $this->combinedCatalog($domain, $handle);
            if ($merged) {
                $decoded = is_array($decoded) ? $decoded : [];
                $decoded['locale_data'] = ['messages' => $merged];
            }
        }
        $data = $decoded['locale_data'][$domain] ?? $decoded['locale_data']['messages'] ?? null;
        if (!is_array($data) || !isset($data['']) || !is_array($data[''])) {
            return false;
        }
        return wp_json_encode($decoded, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    }

    /** Let Loco's native compiler write the same readable catalog as our CLI. */
    public function locoCombinedFile($file, $po, $domain = '')
    {
        if (!is_string($po) || !str_ends_with($po, '.po')) {
            return $file;
        }
        $name = basename($po, '.po');
        if ($domain === '') {
            foreach (array_keys($this->plugins) as $candidate) {
                if (str_starts_with($name, $candidate . '-')) {
                    $domain = $candidate;
                    break;
                }
            }
        }
        if (!isset($this->plugins[$domain])) {
            return $file;
        }
        if (!str_starts_with($name, $domain . '-')) {
            $name = $domain . '-' . $name;
        }
        return dirname($po) . '/' . $name . '.json';
    }

    /** Remove stale output when Loco saves a PO with no translated JavaScript. */
    public function locoPoSaved($po): void
    {
        $file = $this->locoCombinedFile('', $po);
        if ($file === '' || !is_readable($file) || !class_exists('Loco_gettext_Data')) {
            return;
        }
        $data = \Loco_gettext_Data::load(new \Loco_fs_File($po));
        $extensions = array_merge(['js', 'jsx'], (array) \Loco_data_Settings::get()->jsx_alias);
        $map = [];
        foreach ($extensions as $extension) {
            $map[preg_quote($extension, '/')] = 'js';
        }
        $refs = $data->splitRefs($map);
        if (!isset($refs['js']) || $refs['js']->msgjed() === '') {
            // Loco skips empty exports and leaves old JSON when jed_clean is
            // disabled (its default). Use its authorized filesystem context.
            (new \Loco_fs_File($file))->unlink();
        }
    }

    /** Our prepared inline data already includes native language-pack fallbacks. */
    public function skipPreparedCatalog($json, $file, $handle, $domain)
    {
        if (!$this->loadingCatalog && isset($this->plugins[$domain])
            && isset($this->prepared[$handle . ':' . determine_locale()])) {
            return false;
        }
        return $json;
    }

    /** Keep ordinary WordPress script-translation lookups compatible with one JSON. */
    public function combinedFile($file, $handle, $domain)
    {
        if ($this->loadingCatalog || !isset($this->plugins[$domain])
            || isset($this->prepared[$handle . ':' . determine_locale()])) {
            return $file;
        }
        foreach (array_reverse($this->combinedFiles($domain)) as $candidate) {
            if (is_readable($candidate)) {
                return $candidate;
            }
        }
        return $file;
    }

    /**
     * Hash the stable alias instead of a contenthash chunk path when WordPress
     * (or Loco Translate, which applies the same filter) resolves a catalog.
     */
    public function aliasRelativePath($relative, $src)
    {
        if ($this->realPaths || !is_string($relative) || !is_string($src)) {
            return $relative;
        }
        $entry = $this->findEntry($src);
        if ($entry === null) {
            return $relative;
        }
        [$domain, $file] = $entry;
        $alias = $this->alias($domain, $file);
        if ($alias === $file || !str_ends_with($relative, $file)) {
            return $relative;
        }
        return substr($relative, 0, -strlen($file)) . $alias;
    }

    /** Tell Loco Translate that an alias reference in the template names a shipped script. */
    public function keepAliasReference($keep, $path, $domain)
    {
        if ($keep || !is_string($path) || !isset($this->plugins[$domain])) {
            return $keep;
        }
        return $this->aliasExists($domain, $path) ? true : $keep;
    }

    /**
     * Load catalogs before any module (including module-level constants) runs.
     * Chunks remain loaded by webpack; only their translations are preloaded.
     */
    public function prepareScripts(array $handles): array
    {
        $scripts = wp_scripts();
        $needsI18n = false;
        $i18nGroup = 1;
        // WordPress can sort a footer entry ahead of a later head entry. Seed
        // each domain on its earliest actual print group, preserving queue order.
        $preparation = $handles;
        usort($preparation, static fn($left, $right) => ($scripts->groups[$left] ?? 0) <=> ($scripts->groups[$right] ?? 0));
        foreach ($preparation as $handle) {
            if (!isset($scripts->registered[$handle])) {
                continue;
            }
            $script = $scripts->registered[$handle];
            $entry = $this->findEntry((string) $script->src);
            if ($entry === null) {
                continue;
            }
            [$owner, $file] = $entry;
            $manifest = $this->manifest($owner);
            $files = $manifest['entries'][$file] ?? [$file];
            if (isset($manifest['entries'][$file]) && !array_filter($files, static fn($asset) => !empty($manifest['assets'][$asset]))) {
                continue;
            }
            $key = $handle . ':' . determine_locale();
            $needsI18n = true;
            $i18nGroup = min($i18nGroup, $scripts->groups[$handle] ?? 0);
            if (!in_array('wp-i18n', $script->deps, true)) {
                $script->deps[] = 'wp-i18n';
            }
            if (empty($script->textdomain)) {
                wp_set_script_translations($handle, $owner, $this->directory($owner) . 'languages');
            }
            if (isset($this->prepared[$key])) {
                continue;
            }
            $localeData = [];
            foreach ($files as $asset) {
                foreach ($manifest['assets'][$asset] ?? [$owner => []] as $domain => $sources) {
                    if (!isset($this->plugins[$domain])) {
                        continue;
                    }
                    $data = $this->catalog($owner, $asset, $domain, $asset === $file ? $handle : null);
                    // A shared core module can be compiled into a Pro entrypoint.
                    // Its catalog is owned by core, with a relative Pro reference.
                    if (!$data && $domain !== $owner) {
                        $data = $this->sharedCatalogs($domain, $sources);
                    }
                    // Record the domain even without a per-script fallback.
                    $localeData[$domain] = array_replace($localeData[$domain] ?? [], $data);
                }
            }
            $this->prepared[$key] = true;
            foreach ($localeData as $domain => $data) {
                $combined = $this->combinedCatalog($domain, $handle);
                $domainKey = determine_locale() . ':' . $domain;
                if (isset($this->preparedDomains[$domainKey])) {
                    // The complete catalog was already emitted. New per-script
                    // language-pack messages may still supplement missing keys.
                    $data = array_diff_key($data, $combined);
                    if (!$data) {
                        continue;
                    }
                    $data[''] = $combined[''] ?? $data[''] ?? [];
                } else {
                    $data = array_replace($data, $combined);
                    $this->preparedDomains[$domainKey] = true;
                }
                if (count($data) <= 1) {
                    continue;
                }
                $data['']['domain'] = $domain;
                wp_add_inline_script(
                    $handle,
                    'wp.i18n.setLocaleData(' . wp_json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)
                        . ', ' . wp_json_encode($domain) . ');',
                    'before'
                );
            }
        }
        if (!$needsI18n) {
            return $handles;
        }
        // Some older enqueues did not declare wp-i18n. Resolve its dependency
        // chain here too, since WordPress has already sorted the original queue.
        $scripts->all_deps(['wp-i18n'], true, $i18nGroup);
        $dependencies = [];
        $this->dependencies('wp-i18n', $dependencies);
        return array_values(array_unique(array_merge(array_keys($dependencies), $handles)));
    }

    private function directory(string $domain): string
    {
        return plugin_dir_path($this->plugins[$domain]);
    }

    private function manifest(string $domain): array
    {
        if (!isset($this->manifests[$domain])) {
            $file = $this->directory($domain) . 'public/build/i18n-manifest.json';
            $data = is_readable($file) ? json_decode(file_get_contents($file), true) : null;
            $this->manifests[$domain] = is_array($data) ? $data : [];
        }
        return $this->manifests[$domain];
    }

    /** Stable catalog alias of a built asset (plugin-relative); entries alias themselves. */
    private function alias(string $domain, string $asset): string
    {
        $alias = $this->manifest($domain)['aliases'][$asset] ?? null;
        return is_string($alias) && $alias !== '' ? $alias : $asset;
    }

    /** Whether an alias, relative to $domain's plugin directory, names an existing built asset. */
    private function aliasExists(string $domain, string $alias): bool
    {
        $owner = $domain;
        if (preg_match('#^\.\./([^/]+)/(.+)$#', $alias, $sibling)) {
            $owner = null;
            foreach (array_keys($this->plugins) as $candidate) {
                if (basename($this->directory($candidate)) === $sibling[1]) {
                    $owner = $candidate;
                    break;
                }
            }
            if ($owner === null) {
                return false;
            }
            $alias = $sibling[2];
        }
        $asset = array_search($alias, $this->manifest($owner)['aliases'] ?? [], true);
        return is_string($asset) && file_exists($this->directory($owner) . $asset);
    }

    private function findEntry(string $src): ?array
    {
        $path = wp_parse_url($src, PHP_URL_PATH);
        if (!is_string($path)) {
            return null;
        }
        foreach ($this->plugins as $domain => $file) {
            $base = wp_parse_url(plugin_dir_url($file), PHP_URL_PATH);
            if (is_string($base) && str_starts_with($path, $base . 'public/build/')) {
                $relative = substr($path, strlen($base));
                if (str_ends_with($relative, '.js')) {
                    return [$domain, $relative];
                }
            }
        }
        return null;
    }

    private function catalog(string $owner, string $asset, string $domain, ?string $handle = null): array
    {
        $alias = $this->alias($owner, $asset);
        $reference = $owner === $domain ? $alias : '../' . basename($this->directory($owner)) . '/' . $alias;
        $key = determine_locale() . ':' . $domain . ':' . $reference . ':' . ($handle ?? '');
        if (array_key_exists($key, $this->catalogs)) {
            return $this->catalogs[$key];
        }
        $virtual = $handle === null || $owner !== $domain;
        if ($virtual) {
            // The alias URL need not exist: WordPress only hashes its plugin-relative path.
            $handle = 'arraysubs-i18n-' . md5($domain . ':' . $reference);
            wp_register_script($handle, plugin_dir_url($this->plugins[$domain]) . $reference, ['wp-i18n'], false, true);
        }
        $wasLoading = $this->loadingCatalog;
        $this->loadingCatalog = true;
        try {
            $data = $this->decodeCatalog(load_script_textdomain($handle, $domain, $this->directory($domain) . 'languages'), $domain);
        } finally {
            $this->loadingCatalog = $wasLoading;
        }
        if ($virtual) {
            wp_deregister_script($handle);
        }
        if ($alias !== $asset) {
            // Language packs built from the shipped files (translate.wordpress.org)
            // are named after the hashed chunk path; the alias catalog still wins.
            $real = $owner === $domain ? $asset : '../' . basename($this->directory($owner)) . '/' . $asset;
            $realHandle = 'arraysubs-i18n-' . md5($domain . ':' . $real);
            wp_register_script($realHandle, plugin_dir_url($this->plugins[$domain]) . $real, ['wp-i18n'], false, true);
            $this->realPaths = true;
            $this->loadingCatalog = true;
            try {
                $fallback = $this->decodeCatalog(load_script_textdomain($realHandle, $domain, $this->directory($domain) . 'languages'), $domain);
            } finally {
                $this->realPaths = false;
                $this->loadingCatalog = $wasLoading;
                wp_deregister_script($realHandle);
            }
            $data = $data === [] ? $fallback : array_replace($fallback, $data);
        }
        return $this->catalogs[$key] = $data;
    }

    /** Combined catalogs in increasing priority, matching PHP translation overrides. */
    private function combinedFiles(string $domain): array
    {
        $name = $domain . '-' . determine_locale() . '.json';
        $files = [
            $this->directory($domain) . 'languages/' . $name,
            WP_LANG_DIR . '/plugins/' . $name,
        ];
        if (defined('LOCO_LANG_DIR') && LOCO_LANG_DIR) {
            $files[] = rtrim(LOCO_LANG_DIR, '/') . '/plugins/' . $name;
        }
        return array_values(array_unique($files));
    }

    /** Read each locale/domain catalog once and merge sparse custom translations. */
    private function combinedCatalog(string $domain, string $handle): array
    {
        $key = determine_locale() . ':' . $domain;
        if (array_key_exists($key, $this->combined)) {
            return $this->combined[$key];
        }
        $data = [];
        $wasLoading = $this->loadingCatalog;
        $this->loadingCatalog = true;
        try {
            foreach ($this->combinedFiles($domain) as $file) {
                $data = array_replace($data, $this->decodeCatalog(load_script_translations($file, $handle, $domain), $domain));
            }
        } finally {
            $this->loadingCatalog = $wasLoading;
        }
        return $this->combined[$key] = $data;
    }

    /** Translated locale data of one JSON catalog, or [] when it is missing or malformed. */
    private function decodeCatalog($json, string $domain): array
    {
        $decoded = is_string($json) ? json_decode($json, true) : null;
        $data = $decoded['locale_data'][$domain] ?? $decoded['locale_data']['messages'] ?? [];
        if (!is_array($data) || !isset($data['']) || !is_array($data[''])) {
            return [];
        }
        // `make-json` lists untranslated messages as [""]. Drop them before any
        // merge so they never erase another file's translated message; retain
        // plural forms and contextual message keys.
        foreach ($data as $message => $forms) {
            if ($message !== '' && (!is_array($forms) || !array_filter($forms, static fn($form) => is_string($form) && $form !== ''))) {
                unset($data[$message]);
            }
        }
        return $data;
    }

    private function sharedCatalogs(string $domain, array $sources): array
    {
        $result = [];
        foreach ($this->manifest($domain)['assets'] ?? [] as $asset => $domains) {
            if (array_intersect($sources, $domains[$domain] ?? [])) {
                $result = array_replace($result, $this->catalog($domain, $asset, $domain));
            }
        }
        return $result;
    }

    private function dependencies(string $handle, array &$ordered): void
    {
        if (isset($ordered[$handle])) {
            return;
        }
        $script = wp_scripts()->registered[$handle] ?? null;
        if ($script === null) {
            return;
        }
        // Mark before recursing, then move the handle after its dependencies.
        $ordered[$handle] = true;
        foreach ($script->deps as $dependency) {
            $this->dependencies($dependency, $ordered);
        }
        unset($ordered[$handle]);
        $ordered[$handle] = true;
    }
}
