<?php
/**
 * Site-agnostic staging-vs-live profiles: manifest, site profile, comparison presets.
 */
class Profile
{
    public const CLASSES = ['control', 'hub', 'content', 'ignore'];

    public static function baseDir(): string
    {
        return defined('BASE_DIR') ? BASE_DIR : dirname(__DIR__);
    }

    public static function resolveProfileDir(?array $config = null): string
    {
        $config = $config ?? self::loadConfig();
        if (!empty($config['profile'])) {
            $rel = (string)$config['profile'];
        } else {
            $id = $config['projectId'] ?? 'example-project';
            $rel = 'profiles/' . preg_replace('/[^a-zA-Z0-9._-]/', '-', (string)$id);
        }
        $rel = ltrim(str_replace('\\', '/', $rel), '/');
        if (str_contains($rel, '..')) {
            throw new InvalidArgumentException('Invalid profile path');
        }
        return self::baseDir() . '/' . $rel;
    }

    public static function loadConfig(): array
    {
        $path = self::baseDir() . '/config.json';
        if (!is_file($path)) {
            return [];
        }
        $data = json_decode((string)file_get_contents($path), true);
        return is_array($data) ? $data : [];
    }

    public static function saveConfig(array $config): void
    {
        $path = self::baseDir() . '/config.json';
        file_put_contents(
            $path,
            json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n"
        );
    }

    public static function loadJson(string $path): array
    {
        if (!is_file($path)) {
            throw new RuntimeException('File not found: ' . $path);
        }
        $data = json_decode((string)file_get_contents($path), true);
        if (!is_array($data)) {
            throw new RuntimeException('Invalid JSON: ' . $path);
        }
        return $data;
    }

    public static function loadManifest(?string $profileDir = null): array
    {
        $dir = $profileDir ?? self::resolveProfileDir();
        $path = $dir . '/routes.manifest.json';
        $m = self::loadJson($path);
        if (!isset($m['paths']) || !is_array($m['paths'])) {
            throw new RuntimeException('Manifest missing paths[]: ' . $path);
        }
        $m['classes'] = isset($m['classes']) && is_array($m['classes']) ? $m['classes'] : [];
        $m['notes'] = isset($m['notes']) && is_array($m['notes']) ? $m['notes'] : [];
        return $m;
    }

    public static function saveManifest(array $manifest, ?string $profileDir = null): void
    {
        $dir = $profileDir ?? self::resolveProfileDir();
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        $path = $dir . '/routes.manifest.json';
        file_put_contents(
            $path,
            json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n"
        );
    }

    public static function loadSiteProfile(?string $profileDir = null): array
    {
        $dir = $profileDir ?? self::resolveProfileDir();
        $path = $dir . '/site.profile.json';
        if (!is_file($path)) {
            return [
                'removeSelectors' => [],
                'hideSelectors' => [],
                'cmpSelectorPresets' => [],
                'knownDifferences' => [],
            ];
        }
        return self::loadJson($path);
    }

    public static function loadPreset(string $presetId = 'regression'): array
    {
        $id = preg_replace('/[^a-zA-Z0-9._-]/', '', $presetId) ?: 'regression';
        $path = self::baseDir() . '/profiles/_presets/comparison.' . $id . '.json';
        return self::loadJson($path);
    }

    public static function loadSelectorBundles(): array
    {
        $path = self::baseDir() . '/profiles/_presets/selector-bundles.json';
        if (!is_file($path)) {
            return [];
        }
        return self::loadJson($path);
    }

    /** Normalize path to leading slash form ("" → "/"). */
    public static function normalizePath(string $pathOrUrl): string
    {
        $path = $pathOrUrl;
        if (preg_match('#^https?://#i', $pathOrUrl)) {
            $parsed = parse_url($pathOrUrl, PHP_URL_PATH);
            $path = $parsed === null || $parsed === '' ? '/' : $parsed;
        }
        $path = '/' . ltrim($path, '/');
        if ($path !== '/' && str_ends_with($path, '/')) {
            $path = rtrim($path, '/');
        }
        return $path === '' ? '/' : $path;
    }

    public static function pathClass(array $manifest, string $path): string
    {
        $path = self::normalizePath($path);
        $classes = $manifest['classes'] ?? [];
        if (isset($classes[$path]) && in_array($classes[$path], self::CLASSES, true)) {
            return $classes[$path];
        }
        foreach ($classes as $pattern => $class) {
            if (!in_array($class, self::CLASSES, true)) {
                continue;
            }
            if (str_contains((string)$pattern, '*') && self::pathMatchesGlob($path, (string)$pattern)) {
                return $class;
            }
        }
        return 'content';
    }

    public static function pathMatchesGlob(string $path, string $glob): bool
    {
        $regex = '#^' . str_replace(['\\*', '\\?'], ['.*', '.'], preg_quote($glob, '#')) . '$#';
        return (bool)preg_match($regex, $path);
    }

    public static function expandRemoveSelectors(array $siteProfile): array
    {
        $selectors = [];
        foreach (($siteProfile['removeSelectors'] ?? []) as $s) {
            $s = trim((string)$s);
            if ($s !== '') {
                $selectors[] = $s;
            }
        }
        $bundles = self::loadSelectorBundles();
        foreach (($siteProfile['cmpSelectorPresets'] ?? []) as $name) {
            foreach ($bundles[$name] ?? [] as $s) {
                $s = trim((string)$s);
                if ($s !== '') {
                    $selectors[] = $s;
                }
            }
        }
        return array_values(array_unique($selectors));
    }

    /**
     * Merge site profile + comparison preset into config.json fields.
     */
    public static function applyToConfig(
        array $config,
        ?string $profileRel = null,
        string $presetId = 'regression'
    ): array {
        if ($profileRel !== null) {
            $config['profile'] = $profileRel;
        }
        $config['comparisonPreset'] = $presetId;
        $profileDir = self::resolveProfileDir($config);
        $site = self::loadSiteProfile($profileDir);
        $preset = self::loadPreset($presetId);

        if (!isset($config['scenarios']) || !is_array($config['scenarios'])) {
            $config['scenarios'] = [];
        }
        $config['scenarios']['removeSelectors'] = self::expandRemoveSelectors($site);
        if (!empty($site['hideSelectors']) && is_array($site['hideSelectors'])) {
            $config['scenarios']['hideSelectors'] = array_values($site['hideSelectors']);
        }
        if (isset($preset['delay'])) {
            $config['scenarios']['delay'] = (int)$preset['delay'];
        }
        if (array_key_exists('requireSameDimensions', $preset)) {
            $config['scenarios']['requireSameDimensions'] = (bool)$preset['requireSameDimensions'];
        }
        if (isset($preset['misMatchThreshold'])) {
            $config['scenarios']['misMatchThreshold'] = (float)$preset['misMatchThreshold'];
        }
        if (!empty($preset['viewports'])) {
            $config['viewports'] = $preset['viewports'];
        }
        if (!empty($preset['report'])) {
            $config['report'] = $preset['report'];
        }
        if (isset($preset['thresholdsByClass'])) {
            $config['thresholdsByClass'] = $preset['thresholdsByClass'];
        }

        $manifestPath = $profileDir . '/routes.manifest.json';
        if (is_file($manifestPath)) {
            $manifest = self::loadManifest($profileDir);
            $config['routeClasses'] = $manifest['classes'] ?? [];
        }

        // Copy profile cookies into engine_scripts if present
        $cookiesRel = $site['cookiesFile'] ?? null;
        if ($cookiesRel) {
            $src = $profileDir . '/' . ltrim(str_replace('\\', '/', (string)$cookiesRel), '/');
            if (is_file($src) && !str_contains($src, '..')) {
                $dest = self::baseDir() . '/backstop_data/engine_scripts/cookies.json';
                $destDir = dirname($dest);
                if (!is_dir($destDir)) {
                    mkdir($destDir, 0755, true);
                }
                copy($src, $dest);
            }
        }

        return $config;
    }

    /** Build absolute reference URLs from manifest paths. */
    public static function manifestToUrls(array $manifest, string $referenceBase): array
    {
        $base = rtrim($referenceBase, '/');
        $urls = [];
        foreach ($manifest['paths'] as $path) {
            $p = self::normalizePath((string)$path);
            $urls[] = $p === '/' ? $base . '/' : $base . $p;
        }
        return $urls;
    }

    public static function writeCrawledUrls(array $urls, ?string $outFile = null): string
    {
        $out = $outFile ?? (self::baseDir() . '/crawled_urls.txt');
        $content = implode("\n", $urls) . (count($urls) ? "\n" : '');
        file_put_contents($out, $content);
        return $out;
    }

    public static function joinUrl(string $base, string $path): string
    {
        $base = rtrim($base, '/');
        $path = self::normalizePath($path);
        return $path === '/' ? $base . '/' : $base . $path;
    }

    public static function listProfiles(): array
    {
        $root = self::baseDir() . '/profiles';
        if (!is_dir($root)) {
            return [];
        }
        $out = [];
        foreach (scandir($root) ?: [] as $name) {
            if ($name === '.' || $name === '..' || $name === '_presets' || str_starts_with($name, '.')) {
                continue;
            }
            $dir = $root . '/' . $name;
            if (is_dir($dir) && is_file($dir . '/routes.manifest.json')) {
                $out[] = 'profiles/' . $name;
            }
        }
        sort($out);
        return $out;
    }

    public static function thresholdForClass(array $config, string $class): ?float
    {
        $map = $config['thresholdsByClass'] ?? null;
        if (!is_array($map) || !array_key_exists($class, $map)) {
            $default = $config['scenarios']['misMatchThreshold'] ?? 10;
            return $class === 'ignore' ? null : (float)$default;
        }
        $v = $map[$class];
        return $v === null ? null : (float)$v;
    }
}
