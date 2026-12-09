<?php
require_once __DIR__ . '/common.php';
require_once BASE_DIR . '/src/Profile.php';

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $action = $_GET['action'] ?? 'list';
    try {
        if ($action === 'list') {
            jsonResponse(['profiles' => Profile::listProfiles()]);
        }
        if ($action === 'presets') {
            jsonResponse(['presets' => ['regression', 'audit']]);
        }
        if ($action === 'manifest') {
            $rel = $_GET['profile'] ?? null;
            $config = Profile::loadConfig();
            if ($rel) {
                $config['profile'] = $rel;
            }
            $dir = Profile::resolveProfileDir($config);
            $manifest = Profile::loadManifest($dir);
            jsonResponse(['manifest' => $manifest, 'profile' => $config['profile'] ?? ('profiles/' . basename($dir))]);
        }
        jsonResponse(['error' => 'Unknown action'], 400);
    } catch (Throwable $e) {
        jsonResponse(['error' => $e->getMessage()], 400);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $body = json_decode(file_get_contents('php://input'), true) ?: [];
    bootstrapApiLocale($body);
    $action = $body['action'] ?? '';

    try {
        if ($action === 'apply') {
            $config = Profile::loadConfig();
            $profile = $body['profile'] ?? ($config['profile'] ?? null);
            $preset = $body['preset'] ?? 'regression';
            if (!$profile) {
                jsonResponse(['error' => 'profile required'], 400);
            }
            $config = Profile::applyToConfig($config, $profile, $preset);
            if (empty($config['projectId'])) {
                $config['projectId'] = basename(rtrim($profile, '/'));
            }
            if (!empty($body['locale'])) {
                $config['locale'] = $body['locale'];
            }
            Profile::saveConfig($config);
            jsonResponse(['success' => true, 'config' => $config]);
        }

        if ($action === 'save-manifest') {
            $profile = $body['profile'] ?? null;
            $manifest = $body['manifest'] ?? null;
            if (!$profile || !is_array($manifest)) {
                jsonResponse(['error' => 'profile and manifest required'], 400);
            }
            $rel = ltrim(str_replace('\\', '/', (string)$profile), '/');
            if (str_contains($rel, '..') || !str_starts_with($rel, 'profiles/')) {
                jsonResponse(['error' => 'Invalid profile path'], 400);
            }
            $dir = BASE_DIR . '/' . $rel;
            Profile::saveManifest($manifest, $dir);
            jsonResponse(['success' => true, 'count' => count($manifest['paths'] ?? [])]);
        }

        if ($action === 'to-crawled') {
            $profile = $body['profile'] ?? null;
            $reference = rtrim((string)($body['reference'] ?? ''), '/');
            if (!$profile || $reference === '') {
                jsonResponse(['error' => 'profile and reference required'], 400);
            }
            $rel = ltrim(str_replace('\\', '/', (string)$profile), '/');
            if (str_contains($rel, '..')) {
                jsonResponse(['error' => 'Invalid profile path'], 400);
            }
            $manifest = Profile::loadManifest(BASE_DIR . '/' . $rel);
            $urls = Profile::manifestToUrls($manifest, $reference);
            Profile::writeCrawledUrls($urls, BASE_DIR . '/crawled_urls.txt');
            jsonResponse(['success' => true, 'count' => count($urls), 'urls' => $urls]);
        }

        jsonResponse(['error' => 'Unknown action'], 400);
    } catch (Throwable $e) {
        jsonResponse(['error' => $e->getMessage()], 500);
    }
}

jsonResponse(['error' => apiT('api.error.method_not_allowed')], 405);
