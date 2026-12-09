<?php
/**
 * Merge Backstop + preflight + triage into one reviewer report.
 *
 *   ddev exec php scripts/merge-report.php \
 *     [--backstop=…] [--preflight=…] [--triage=…] [--manifest=…] \
 *     [--reference=URL] [--test=URL] [--out=…] [--viewport=desktop] \
 *     [--skip-preflight] [--skip-triage]
 */
require_once dirname(__DIR__) . '/src/cli_bootstrap.php';
require_once dirname(__DIR__) . '/src/Profile.php';

cliBootstrap($argv);

$opts = [];
$skipPreflight = false;
$skipTriage = false;
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--skip-preflight') {
        $skipPreflight = true;
        continue;
    }
    if ($arg === '--skip-triage') {
        $skipTriage = true;
        continue;
    }
    if (str_starts_with($arg, '--') && str_contains($arg, '=')) {
        [$k, $v] = explode('=', substr($arg, 2), 2);
        $opts[$k] = $v;
    }
}

if (in_array('--help', $argv, true)) {
    echo "Usage: php scripts/merge-report.php [--backstop=PATH] [--preflight=PATH] [--triage=PATH] [--manifest=PATH]\n";
    echo "         [--reference=URL] [--test=URL] [--out=PATH] [--viewport=LABEL]\n";
    echo "         [--skip-preflight] [--skip-triage]\n";
    echo "  --viewport=desktop  Keep only that Backstop label (+ triage-<label> orphans)\n";
    exit(0);
}

try {
    $config = Profile::loadConfig();
    if (empty($config['thresholdsByClass'])) {
        try {
            $preset = Profile::loadPreset($config['comparisonPreset'] ?? 'regression');
            $config['thresholdsByClass'] = $preset['thresholdsByClass'] ?? [];
        } catch (Throwable $e) {
            $config['thresholdsByClass'] = [
                'control' => 10,
                'hub' => 20,
                'content' => 40,
                'ignore' => null,
            ];
        }
    }
    $base = Profile::baseDir();

    $manifest = null;
    $manifestPath = null;
    if (!empty($opts['manifest'])) {
        $manifestPath = absolutePath($opts['manifest'], $base);
        $manifest = Profile::loadJson($manifestPath);
    } else {
        try {
            $manifest = Profile::loadManifest();
            $manifestPath = Profile::resolveProfileDir($config) . '/routes.manifest.json';
        } catch (Throwable $e) {
            $manifest = ['paths' => [], 'classes' => []];
        }
    }

    $backstopPath = $opts['backstop'] ?? findLatestBackstopReport($base);
    $backstopAbs = $backstopPath ? absolutePath($backstopPath, $base) : null;
    $backstop = $backstopAbs && is_file($backstopAbs)
        ? Profile::loadJson($backstopAbs)
        : null;

    $hosts = resolveHosts($opts, $backstop);

    $preflightPath = absolutePath($opts['preflight'] ?? ($base . '/backstop_data/preflight.json'), $base);
    $preflightRan = false;
    if (!$skipPreflight && !is_file($preflightPath) && $hosts['reference'] && $hosts['test'] && $manifestPath) {
        echo "Preflight missing — running automatically…\n";
        $cmd = sprintf(
            'php %s --manifest=%s --reference=%s --test=%s --out=%s',
            escapeshellarg($base . '/scripts/preflight.php'),
            escapeshellarg($manifestPath),
            escapeshellarg($hosts['reference']),
            escapeshellarg($hosts['test']),
            escapeshellarg($preflightPath)
        );
        passthru($cmd, $pfCode);
        $preflightRan = true;
        if ($pfCode !== 0) {
            fwrite(STDERR, "Warning: preflight exited $pfCode — merge continues\n");
        }
    }

    $preflight = is_file($preflightPath) ? Profile::loadJson($preflightPath) : null;
    if ($preflight && empty($hosts['reference'])) {
        $hosts['reference'] = $preflight['referenceBase'] ?? null;
        $hosts['test'] = $preflight['testBase'] ?? ($hosts['test'] ?? null);
    }

    $triagePath = absolutePath($opts['triage'] ?? ($base . '/backstop_data/triage.json'), $base);
    $triageRan = false;
    if (!$skipTriage && !is_file($triagePath) && $hosts['reference'] && $hosts['test'] && $manifestPath) {
        echo "Triage missing — running DOM content compare automatically…\n";
        $cmd = sprintf(
            'php %s run --manifest=%s --reference=%s --test=%s --out=%s',
            escapeshellarg($base . '/scripts/triage.php'),
            escapeshellarg($manifestPath),
            escapeshellarg($hosts['reference']),
            escapeshellarg($hosts['test']),
            escapeshellarg($triagePath)
        );
        try {
            $profDir = Profile::resolveProfileDir($config);
            $cookies = $profDir . '/cookies.json';
            if (is_file($cookies)) {
                $cmd .= ' --cookies=' . escapeshellarg($cookies);
            }
        } catch (Throwable $e) {
            // no profile cookies
        }
        passthru($cmd, $trCode);
        $triageRan = true;
        if ($trCode !== 0) {
            fwrite(STDERR, "Warning: triage exited $trCode — merge continues\n");
        }
    }
    $triage = is_file($triagePath) ? Profile::loadJson($triagePath) : null;

    if (is_array($triage) && array_is_list($triage)) {
        $triage = importManusResults($triage);
    }

    $preByPath = [];
    foreach ($preflight['routes'] ?? [] as $r) {
        $preByPath[$r['path']] = $r;
    }

    // Index triage by path + viewport for joining onto Backstop rows
    $triageByPathVp = [];
    $triageByPath = [];
    foreach ($triage['routes'] ?? [] as $r) {
        $tp = Profile::normalizePath($r['path'] ?? '/');
        $tv = strtolower((string)($r['viewport'] ?? ''));
        $triageByPathVp[$tp . '|' . $tv] = $r;
        if (!isset($triageByPath[$tp])) {
            $triageByPath[$tp] = $r;
        }
        // Prefer desktop snapshot as path-level fallback
        if ($tv === 'desktop') {
            $triageByPath[$tp] = $r;
        }
    }

    $rows = [];
    $backstopCovered = []; // path|triageViewport → true (content already joined onto Backstop row)
    foreach ($backstop['tests'] ?? [] as $t) {
        $pair = $t['pair'] ?? [];
        $label = $pair['label'] ?? '';
        $path = Profile::normalizePath($label !== '' ? $label : ($pair['referenceUrl'] ?? '/'));
        $viewport = $pair['viewportLabel'] ?? 'unknown';
        $class = Profile::pathClass($manifest, $path);
        $threshold = Profile::thresholdForClass($config, $class);
        $misMatch = isset($pair['diff']['misMatchPercentage'])
            ? (float)$pair['diff']['misMatchPercentage']
            : (isset($t['misMatchPercentage']) ? (float)$t['misMatchPercentage'] : null);
        $dim = $pair['diff']['dimensionDifference'] ?? ['width' => 0, 'height' => 0];
        $sameDim = $pair['diff']['isSameDimensions'] ?? true;
        $status = $t['status'] ?? 'fail';

        $flags = [];
        $pre = $preByPath[$path] ?? null;
        if ($pre && empty($pre['statusMatch'])) {
            $flags[] = 'http_mismatch';
        }
        if (!$sameDim && !isNoiseDimension($dim)) {
            $flags[] = 'dimension_mismatch';
        }

        $tri = findTriageForViewport($triageByPathVp, $triageByPath, $path, $viewport);
        $re = recomputeContentCompare(
            $tri['live']['data']['content'] ?? null,
            $tri['staging']['data']['content'] ?? null,
            $tri['contentDiff'] ?? null,
            $tri['flags'] ?? []
        );
        $contentDiff = $re['contentDiff'];
        foreach ($re['flags'] as $f) {
            $flags[] = $f;
        }
        $flags = array_values(array_unique($flags));

        foreach (triageViewportsForBackstop($viewport) as $tv) {
            $backstopCovered[$path . '|' . $tv] = true;
        }

        $refUrl = $pair['referenceUrl'] ?? ($hosts['reference'] ? Profile::joinUrl($hosts['reference'], $path) : null);
        $testUrl = $pair['url'] ?? ($hosts['test'] ? Profile::joinUrl($hosts['test'], $path) : null);

        $rows[] = [
            'path' => $path,
            'viewport' => $viewport,
            'source' => 'backstop',
            'class' => $class,
            'threshold' => $threshold,
            'misMatchPercentage' => $misMatch,
            'dimensionDifference' => $dim,
            'backstopStatus' => $status,
            'http' => $pre ? [
                'reference' => $pre['reference']['status'] ?? null,
                'test' => $pre['test']['status'] ?? null,
                'match' => $pre['statusMatch'] ?? null,
            ] : null,
            'result' => classifyResult($class, $threshold, $misMatch, $status, $flags, $dim),
            'flags' => $flags,
            'contentDiff' => $contentDiff,
            'causeKey' => ($ck = causeKey($flags, $contentDiff, $dim, $misMatch)),
            'causeHint' => causeLabel($ck),
            'fileName' => $pair['fileName'] ?? null,
            'referenceImage' => assetUrl($pair['reference'] ?? null),
            'testImage' => assetUrl($pair['test'] ?? null),
            'diffImage' => assetUrl($pair['diffImage'] ?? null),
            'referenceUrl' => $refUrl,
            'testUrl' => $testUrl,
        ];
    }

    // Triage orphans only — content for covered paths is already on the Backstop row
    foreach ($triage['routes'] ?? [] as $r) {
        $path = Profile::normalizePath($r['path'] ?? '/');
        $triVp = strtolower((string)($r['viewport'] ?? 'unknown'));
        if (!empty($backstopCovered[$path . '|' . $triVp])) {
            continue;
        }
        $viewport = 'triage-' . ($r['viewport'] ?? 'unknown');
        $class = Profile::pathClass($manifest, $path);
        $threshold = Profile::thresholdForClass($config, $class);
        $misMatch = isset($r['visual']['diff_percent']) ? (float)$r['visual']['diff_percent'] : null;
        $re = recomputeContentCompare(
            $r['live']['data']['content'] ?? null,
            $r['staging']['data']['content'] ?? null,
            $r['contentDiff'] ?? null,
            $r['flags'] ?? []
        );
        $flags = $re['flags'];
        $contentDiff = $re['contentDiff'];
        $pre = $preByPath[$path] ?? null;
        if ($pre && empty($pre['statusMatch'])) {
            $flags[] = 'http_mismatch';
        }
        $flags = array_values(array_unique($flags));
        $rows[] = [
            'path' => $path,
            'viewport' => $viewport,
            'source' => 'triage',
            'class' => $class,
            'threshold' => $threshold,
            'misMatchPercentage' => $misMatch,
            'dimensionDifference' => null,
            'backstopStatus' => null,
            'http' => [
                'reference' => $r['live']['status'] ?? ($pre['reference']['status'] ?? null),
                'test' => $r['staging']['status'] ?? ($pre['test']['status'] ?? null),
                'match' => null,
            ],
            'title' => [
                'reference' => $r['live']['data']['title'] ?? null,
                'test' => $r['staging']['data']['title'] ?? null,
            ],
            'result' => classifyResult($class, $threshold, $misMatch, null, $flags, null),
            'flags' => $flags,
            'contentDiff' => $contentDiff,
            'causeKey' => ($ck = causeKey($flags, $contentDiff, null, $misMatch)),
            'causeHint' => causeLabel($ck),
            'fileName' => null,
            'referenceImage' => assetUrl($r['screenshots']['live'] ?? null),
            'testImage' => assetUrl($r['screenshots']['staging'] ?? null),
            'diffImage' => assetUrl($r['diffImage'] ?? null),
            'referenceUrl' => $r['live']['url'] ?? ($hosts['reference'] ? Profile::joinUrl($hosts['reference'], $path) : null),
            'testUrl' => $r['staging']['url'] ?? ($hosts['test'] ? Profile::joinUrl($hosts['test'], $path) : null),
        ];
    }

    $viewportFilter = isset($opts['viewport']) ? strtolower(trim((string)$opts['viewport'])) : '';
    if ($viewportFilter !== '') {
        $rows = array_values(array_filter(
            $rows,
            static fn(array $r): bool => rowMatchesViewport($r['viewport'] ?? '', $viewportFilter)
        ));
    }

    usort($rows, 'sortMergeRows');

    $summary = ['pass' => 0, 'warn' => 0, 'fail' => 0, 'review_only' => 0];
    foreach ($rows as $r) {
        $summary[$r['result']] = ($summary[$r['result']] ?? 0) + 1;
    }

    $report = [
        'generatedAt' => date('c'),
        'projectId' => $config['projectId'] ?? null,
        'comparisonPreset' => $config['comparisonPreset'] ?? null,
        'referenceBase' => $hosts['reference'],
        'testBase' => $hosts['test'],
        'viewportFilter' => $viewportFilter !== '' ? $viewportFilter : null,
        'backstopReport' => $backstopPath,
        'backstopHtmlReport' => 'html_report/index.html',
        'preflight' => is_file($preflightPath) ? $preflightPath : null,
        'preflightMissing' => !is_file($preflightPath),
        'preflightAutoRan' => $preflightRan,
        'triage' => is_file($triagePath) ? $triagePath : null,
        'triageMissing' => !is_file($triagePath),
        'triageAutoRan' => $triageRan,
        'summary' => $summary,
        'legend' => 'Fail means an important difference (content, images, PDFs, or a large visual change). Warn is smaller. Accept/Reject stay in this browser only.',
        'rows' => $rows,
    ];

    $outFile = absolutePath($opts['out'] ?? ($base . '/backstop_data/merge-report.json'), $base);
    $outDir = dirname($outFile);
    if (!is_dir($outDir)) {
        mkdir($outDir, 0755, true);
    }
    file_put_contents(
        $outFile,
        json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n"
    );

    $htmlFile = $outDir . '/merge-report.html';
    writeMergeHtml($htmlFile, $report);
    echo "Wrote $outFile\n";
    echo "Wrote $htmlFile\n";
    echo 'Summary: ' . json_encode($summary) . "\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Error: ' . $e->getMessage() . "\n");
    exit(1);
}

function absolutePath(string $path, string $base): string
{
    if (str_starts_with($path, '/')) {
        return $path;
    }
    return $base . '/' . ltrim(str_replace('\\', '/', $path), '/');
}

/** Match Backstop label or triage-<label> orphan rows. */
function rowMatchesViewport(string $viewport, string $filter): bool
{
    $vp = strtolower($viewport);
    $f = strtolower($filter);
    return $vp === $f || $vp === 'triage-' . $f;
}

/** Triage viewport labels covered when joining onto a Backstop viewport. */
function triageViewportsForBackstop(string $backstopViewport): array
{
    $vp = strtolower($backstopViewport);
    if ($vp === 'phone' || $vp === 'mobile') {
        return ['mobile', 'phone'];
    }
    if ($vp === 'tablet') {
        return ['desktop', 'mobile', 'tablet'];
    }
    if ($vp === 'desktop') {
        return ['desktop'];
    }
    return [$vp !== '' ? $vp : 'unknown'];
}

/** Make Backstop html_report-relative paths work from backstop_data/merge-report.html */
function assetUrl(?string $p): ?string
{
    if ($p === null || $p === '') {
        return null;
    }
    // Absolute paths inside container → strip to backstop_data-relative if possible
    if (str_contains($p, '/backstop_data/')) {
        $p = substr($p, strpos($p, '/backstop_data/') + strlen('/backstop_data/'));
    }
    return preg_replace('#^(\.\./)+#', '', str_replace('\\', '/', $p));
}

function resolveHosts(array $opts, ?array $backstop): array
{
    $ref = isset($opts['reference']) ? rtrim($opts['reference'], '/') : null;
    $test = isset($opts['test']) ? rtrim($opts['test'], '/') : null;
    if ((!$ref || !$test) && !empty($backstop['tests'][0]['pair'])) {
        $pair = $backstop['tests'][0]['pair'];
        if (!$ref && !empty($pair['referenceUrl'])) {
            $parts = parse_url($pair['referenceUrl']);
            if (!empty($parts['scheme']) && !empty($parts['host'])) {
                $ref = $parts['scheme'] . '://' . $parts['host'];
            }
        }
        if (!$test && !empty($pair['url'])) {
            $parts = parse_url($pair['url']);
            if (!empty($parts['scheme']) && !empty($parts['host'])) {
                $test = $parts['scheme'] . '://' . $parts['host'];
            }
        }
    }
    return ['reference' => $ref, 'test' => $test];
}

function contentFlagList(): array
{
    return [
        'text_mismatch',
        'asset_count_mismatch',
        'asset_missing',
        'asset_extra',
        'image_size_mismatch',
        'structure_mismatch',
    ];
}

function looksLikeA11ySnippet(?string $s): bool
{
    if ($s === null || $s === '') {
        return false;
    }
    return (bool)preg_match('/Zum Hauptinhalt|Skip to main|Skip to page footer|Skip to main navigation/i', $s);
}

/** Host-agnostic asset key (PageSpeed + csm_ processed names). */
function assetKey(?string $url): string
{
    if ($url === null || $url === '') {
        return '';
    }
    $path = parse_url($url, PHP_URL_PATH);
    if (!is_string($path) || $path === '') {
        $path = explode('?', $url, 2)[0];
    }
    $base = basename($path);
    $base = preg_replace('/\.(jpe?g|png|gif|svg|webp|pdf)\.pagespeed\.[a-z0-9]+\.[a-zA-Z0-9]+\.\1$/i', '.$1', $base) ?? $base;
    $base = preg_replace('/\.pagespeed\.[a-z0-9.]+$/i', '', $base) ?? $base;
    $base = preg_replace('/^csm_/i', '', $base) ?? $base;
    $base = preg_replace('/_[a-f0-9]{8,}(?=\.[a-z0-9]+$)/i', '', $base) ?? $base;
    return strtolower($base);
}

/**
 * Host-stable structure token for #c* content elements only.
 * Nested wrappers without uid are ignored; type set (not counts) compared.
 */
function structureType(?string $fp): ?string
{
    if ($fp === null || $fp === '') {
        return null;
    }
    // Only real content elements (TYPO3 uid) — wrappers inflate counts
    if (!preg_match('/#c\d+/i', $fp) && !preg_match('/carousel/i', $fp) && !preg_match('/gallery/i', $fp)) {
        return null;
    }
    if (preg_match('/\b(ce-[\w-]+)/i', $fp, $m)) {
        return strtolower($m[1]);
    }
    if (preg_match('/gallery/i', $fp)) {
        return 'gallery';
    }
    if (preg_match('/carousel/i', $fp)) {
        return 'carousel';
    }
    if (preg_match('/frame-layout-([\w-]+)/i', $fp, $m)) {
        return 'layout-' . strtolower($m[1]);
    }
    if (preg_match('/\bframe-default\b/i', $fp) || preg_match('/#c\d+/i', $fp)) {
        return 'frame';
    }
    return null;
}

/** @return list<string> sorted unique types */
function structureTypeSet(array $fps): array
{
    $set = [];
    foreach ($fps as $fp) {
        $t = structureType($fp);
        if ($t !== null) {
            $set[$t] = true;
        }
    }
    $keys = array_keys($set);
    sort($keys);
    return $keys;
}

/**
 * Re-diff stored triage content with host-normalized rules.
 * Drops chrome-polluted body text_mismatch unless textScope=main.
 *
 * @return array{flags: list<string>, contentDiff: array}
 */
function recomputeContentCompare(?array $live, ?array $staging, ?array $prevDiff, array $prevFlags): array
{
    if ($live === null || $staging === null) {
        return [
            'flags' => array_values(array_intersect($prevFlags, contentFlagList())),
            'contentDiff' => $prevDiff,
        ];
    }

    $flags = [];
    $contentDiff = [
        'text' => $prevDiff['text'] ?? null,
        'a11y' => null,
        'assets' => ['missing' => [], 'extra' => [], 'liveCount' => 0, 'stagingCount' => 0],
        'images' => ['sizeMismatches' => []],
        'structure' => ['missing' => [], 'extra' => [], 'liveCount' => 0, 'stagingCount' => 0],
    ];

    $liveScope = $live['textScope'] ?? null;
    $stageScope = $staging['textScope'] ?? null;
    if ($liveScope === 'main' && $stageScope === 'main') {
        $lh = $live['textHash'] ?? '';
        $sh = $staging['textHash'] ?? '';
        $lw = isset($live['textWords']) ? (int)$live['textWords'] : null;
        $sw = isset($staging['textWords']) ? (int)$staging['textWords'] : null;
        $contentDiff['text'] = [
            'liveHash' => $lh,
            'stagingHash' => $sh,
            'liveLength' => $live['textLength'] ?? null,
            'stagingLength' => $staging['textLength'] ?? null,
            'liveWords' => $lw,
            'stagingWords' => $sw,
            'scope' => 'main',
        ];
        if ($lh !== '' && $sh !== '' && $lh !== $sh) {
            $flags[] = 'text_mismatch';
            if (!empty($prevDiff['text']['snippetLive'])) {
                $contentDiff['text']['snippetLive'] = $prevDiff['text']['snippetLive'];
                $contentDiff['text']['snippetStaging'] = $prevDiff['text']['snippetStaging'] ?? '';
            }
        }
    } else {
        // Old body-scoped hashes include DE/EN skip-links — not a Word mismatch
        $contentDiff['text'] = null;
        $sl = $prevDiff['text']['snippetLive'] ?? '';
        $ss = $prevDiff['text']['snippetStaging'] ?? '';
        $lh = $live['textHash'] ?? '';
        $sh = $staging['textHash'] ?? '';
        if ($lh !== '' && $sh !== '' && $lh !== $sh && (looksLikeA11ySnippet($sl) || looksLikeA11ySnippet($ss))) {
            $flags[] = 'a11y_mismatch';
            $contentDiff['a11y'] = [
                'live' => $sl !== '' ? [$sl] : [],
                'staging' => $ss !== '' ? [$ss] : [],
                'note' => 'Skip-link / accessibility labels differ',
            ];
        }
    }

    $liveA11y = $live['a11ySkipLabels'] ?? null;
    $stageA11y = $staging['a11ySkipLabels'] ?? null;
    if (is_array($liveA11y) && is_array($stageA11y)) {
        $liveJoined = implode(' | ', $liveA11y);
        $stageJoined = implode(' | ', $stageA11y);
        $contentDiff['a11y'] = [
            'live' => $liveA11y,
            'staging' => $stageA11y,
        ];
        if ($liveJoined !== $stageJoined) {
            $flags[] = 'a11y_mismatch';
        }
    }

    $liveAssets = [];
    foreach ($live['assets'] ?? [] as $a) {
        $k = assetKey($a);
        if ($k !== '') {
            $liveAssets[$k] = true;
        }
    }
    $stageAssets = [];
    foreach ($staging['assets'] ?? [] as $a) {
        $k = assetKey($a);
        if ($k !== '') {
            $stageAssets[$k] = true;
        }
    }
    $liveKeys = array_keys($liveAssets);
    $stageKeys = array_keys($stageAssets);
    $contentDiff['assets']['liveCount'] = count($liveKeys);
    $contentDiff['assets']['stagingCount'] = count($stageKeys);
    $missing = array_values(array_diff($liveKeys, $stageKeys));
    $extra = array_values(array_diff($stageKeys, $liveKeys));
    $contentDiff['assets']['missing'] = array_slice($missing, 0, 5);
    $contentDiff['assets']['extra'] = array_slice($extra, 0, 5);
    if (count($liveKeys) !== count($stageKeys)) {
        $flags[] = 'asset_count_mismatch';
    }
    if ($missing) {
        $flags[] = 'asset_missing';
    }
    if ($extra) {
        $flags[] = 'asset_extra';
    }

    $isContentImage = static function (array $im): bool {
        $src = (string)($im['src'] ?? '');
        if ($src === '' || preg_match('/\.svg(\?|$)/i', $src)) {
            return false; // SVG box size flips with CSS — ignore
        }
        // Prefer CMS uploads; skip theme/chrome icons
        return (bool)preg_match('#/fileadmin/|/user_upload/|/media/#i', $src);
    };
    $stageByKey = [];
    foreach ($staging['images'] ?? [] as $im) {
        if (!$isContentImage($im)) {
            continue;
        }
        $k = assetKey($im['src'] ?? '');
        if ($k === '') {
            continue;
        }
        $stageByKey[$k][] = $im;
    }
    foreach ($live['images'] ?? [] as $im) {
        if (!$isContentImage($im)) {
            continue;
        }
        $k = assetKey($im['src'] ?? '');
        if ($k === '' || empty($stageByKey[$k])) {
            continue;
        }
        $other = array_shift($stageByKey[$k]);
        $dw = abs((int)($im['w'] ?? 0) - (int)($other['w'] ?? 0));
        $dh = abs((int)($im['h'] ?? 0) - (int)($other['h'] ?? 0));
        if ($dw > 10 || $dh > 10) {
            $flags[] = 'image_size_mismatch';
            if (count($contentDiff['images']['sizeMismatches']) < 5) {
                $contentDiff['images']['sizeMismatches'][] = [
                    'src' => $k,
                    'live' => ['w' => $im['w'] ?? 0, 'h' => $im['h'] ?? 0],
                    'staging' => ['w' => $other['w'] ?? 0, 'h' => $other['h'] ?? 0],
                    'delta' => [
                        'w' => (int)($other['w'] ?? 0) - (int)($im['w'] ?? 0),
                        'h' => (int)($other['h'] ?? 0) - (int)($im['h'] ?? 0),
                    ],
                ];
            }
        }
    }

    $liveTypes = structureTypeSet($live['structure'] ?? []);
    $stageTypes = structureTypeSet($staging['structure'] ?? []);
    $contentDiff['structure']['liveCount'] = count($liveTypes);
    $contentDiff['structure']['stagingCount'] = count($stageTypes);
    $contentDiff['structure']['liveTypes'] = $liveTypes;
    $contentDiff['structure']['stagingTypes'] = $stageTypes;
    $structMissing = array_values(array_diff($liveTypes, $stageTypes));
    $structExtra = array_values(array_diff($stageTypes, $liveTypes));
    $contentDiff['structure']['missing'] = array_slice($structMissing, 0, 5);
    $contentDiff['structure']['extra'] = array_slice($structExtra, 0, 5);
    if ($structMissing || $structExtra) {
        $flags[] = 'structure_mismatch';
    }

    return ['flags' => array_values(array_unique($flags)), 'contentDiff' => $contentDiff];
}

function hasContentFlag(array $flags): bool
{
    foreach (contentFlagList() as $f) {
        if (in_array($f, $flags, true)) {
            return true;
        }
    }
    return false;
}

function dimAbs(array $dim): array
{
    return [
        'w' => abs((int)($dim['width'] ?? 0)),
        'h' => abs((int)($dim['height'] ?? 0)),
    ];
}

/** Tiny screenshot size gaps are layout noise — ignore up to 10px width / 15px height. */
function isNoiseDimension(?array $dim): bool
{
    if ($dim === null) {
        return true;
    }
    $a = dimAbs($dim);
    return $a['w'] <= 10 && $a['h'] <= 15;
}

function findTriageForViewport(array $byVp, array $byPath, string $path, string $viewport): ?array
{
    $vp = strtolower($viewport);
    $aliases = [$vp];
    if ($vp === 'phone') {
        $aliases[] = 'mobile';
    }
    if ($vp === 'mobile') {
        $aliases[] = 'phone';
    }
    if ($vp === 'tablet') {
        $aliases[] = 'desktop';
        $aliases[] = 'mobile';
    }
    foreach ($aliases as $a) {
        $k = $path . '|' . $a;
        if (isset($byVp[$k])) {
            return $byVp[$k];
        }
    }
    return $byPath[$path] ?? null;
}

/** Classify asset URL as image|pdf|other. */
function assetKind(?string $url): string
{
    if ($url === null || $url === '') {
        return 'other';
    }
    $path = parse_url($url, PHP_URL_PATH);
    $path = is_string($path) ? strtolower($path) : strtolower($url);
    // PageSpeed / processed names: file.jpg.pagespeed...
    if (preg_match('/\.(jpe?g|png|gif|webp|avif|svg|bmp|ico)(?:\.|$)/i', $path)) {
        return 'image';
    }
    if (preg_match('/\.pdf(?:\.|$)/i', $path)) {
        return 'pdf';
    }
    return 'other';
}

/**
 * One primary cause bucket for hint column + fail filters.
 * Priority: word → pdf → image → count → extra staging → other assets → structure/http/size → height → visual → a11y.
 */
function causeKey(array $flags, ?array $contentDiff = null, ?array $dim = null, ?float $misMatch = null): string
{
    if (in_array('text_mismatch', $flags, true)) {
        return 'word_mismatch';
    }

    $missing = $contentDiff['assets']['missing'] ?? [];
    $hasPdf = false;
    $hasImage = false;
    foreach ($missing as $u) {
        $kind = assetKind(is_string($u) ? $u : null);
        if ($kind === 'pdf') {
            $hasPdf = true;
        } elseif ($kind === 'image') {
            $hasImage = true;
        }
    }

    $structMissing = !empty($contentDiff['structure']['missing']);
    $structExtra = !empty($contentDiff['structure']['extra']);
    $assetExtraOnly = in_array('asset_extra', $flags, true) && !in_array('asset_missing', $flags, true);

    if (in_array('asset_missing', $flags, true) && $hasPdf) {
        return 'pdf_missing';
    }
    if (in_array('asset_missing', $flags, true) && $hasImage) {
        return 'image_missing';
    }
    if (in_array('asset_count_mismatch', $flags, true) && !$assetExtraOnly) {
        return 'image_count';
    }
    // Staging has extras live does not — not the same as missing on staging
    if ($assetExtraOnly || (in_array('structure_mismatch', $flags, true) && $structExtra && !$structMissing)) {
        return 'extra_staging';
    }
    if (in_array('asset_missing', $flags, true) || in_array('asset_extra', $flags, true)) {
        return 'image_pdf_page';
    }
    // Image box size (above 10px tolerance) — not "content missing"
    if (in_array('image_size_mismatch', $flags, true)) {
        return 'image_size';
    }
    if (
        in_array('structure_mismatch', $flags, true)
        || in_array('http_mismatch', $flags, true)
    ) {
        return 'content_missing';
    }
    if (in_array('dimension_mismatch', $flags, true) && !isNoiseDimension($dim ?? [])) {
        return 'page_height';
    }
    if ($misMatch !== null && $misMatch > 0) {
        return 'visual';
    }
    // A11y is useful on its own; keep it below layout/content so height/visual stay primary
    if (in_array('a11y_mismatch', $flags, true)) {
        return 'a11y';
    }

    return 'content_missing';
}

function causeLabel(string $key): string
{
    return match ($key) {
        'word_mismatch' => 'Word mismatch',
        'a11y' => 'Accessibility labels',
        'pdf_missing' => 'PDF Missing',
        'image_missing' => 'Image Missing',
        'image_size' => 'Image size',
        'image_count' => 'Per page missing Image count',
        'image_pdf_page' => 'Per page missing Image/PDF',
        'extra_staging' => 'Extra on staging',
        'page_height' => 'Page height',
        'visual' => 'Visual difference',
        default => 'Content Missing',
    };
}

/** @deprecated use causeLabel(causeKey(...)) — kept for callers/tests */
function causeHint(array $flags, ?float $misMatch, ?array $dim, ?array $contentDiff = null): string
{
    return causeLabel(causeKey($flags, $contentDiff, $dim, $misMatch));
}

function findLatestBackstopReport(string $base): ?string
{
    $dir = $base . '/backstop_data/bitmaps_test';
    if (!is_dir($dir)) {
        return null;
    }
    $runs = array_values(array_filter(scandir($dir) ?: [], fn($n) => $n !== '.' && $n !== '..' && is_dir($dir . '/' . $n)));
    rsort($runs);
    foreach ($runs as $run) {
        $p = $dir . '/' . $run . '/report.json';
        if (is_file($p)) {
            return $p;
        }
    }
    return null;
}

function importManusResults(array $list): array
{
    $routes = [];
    foreach ($list as $item) {
        if (!is_array($item)) {
            continue;
        }
        $routes[] = [
            'path' => Profile::normalizePath($item['path'] ?? '/'),
            'viewport' => $item['viewport'] ?? 'desktop',
            'staging' => $item['staging'] ?? [],
            'live' => $item['live'] ?? [],
            'visual' => $item['visual'] ?? [],
            'flags' => [],
        ];
    }
    return [
        'generatedAt' => date('c'),
        'source' => 'manus-import',
        'routes' => $routes,
    ];
}

function classifyResult(
    string $class,
    ?float $threshold,
    ?float $misMatch,
    ?string $backstopStatus,
    array $flags,
    ?array $dim = null
): string {
    if ($class === 'ignore' || $threshold === null) {
        return 'review_only';
    }
    // Content gates always win
    if (hasContentFlag($flags)) {
        return 'fail';
    }
    if (in_array('http_mismatch', $flags, true) && $class !== 'content') {
        return 'fail';
    }
    $a11yWarn = in_array('a11y_mismatch', $flags, true);
    if ($misMatch === null) {
        $base = $backstopStatus === 'pass' ? 'pass' : 'warn';
        return ($base === 'pass' && $a11yWarn) ? 'warn' : $base;
    }
    if ($misMatch <= $threshold) {
        // |Δ|≤10px alone may pass; larger dimension delta with Backstop fail → warn (not silent pass)
        if (
            in_array('dimension_mismatch', $flags, true)
            && !isNoiseDimension($dim)
            && $backstopStatus === 'fail'
        ) {
            return 'warn';
        }
        // A11y label diffs are useful — warn, do not hard-fail content gates
        return $a11yWarn ? 'warn' : 'pass';
    }
    if ($class === 'content' && $misMatch <= ($threshold * 1.5)) {
        return 'warn';
    }
    if ($class === 'content') {
        return 'review_only';
    }
    return 'fail';
}

function sortMergeRows(array $a, array $b): int
{
    $rank = ['fail' => 0, 'warn' => 1, 'review_only' => 2, 'pass' => 3];
    $classRank = ['control' => 0, 'hub' => 1, 'content' => 2, 'ignore' => 3];
    $ra = $rank[$a['result']] ?? 9;
    $rb = $rank[$b['result']] ?? 9;
    if ($ra !== $rb) {
        return $ra <=> $rb;
    }
    $ca = $classRank[$a['class']] ?? 9;
    $cb = $classRank[$b['class']] ?? 9;
    if ($ca !== $cb) {
        return $ca <=> $cb;
    }
    return ($b['misMatchPercentage'] ?? -1) <=> ($a['misMatchPercentage'] ?? -1);
}

function writeMergeHtml(string $file, array $report): void
{
    $json = json_encode($report, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
    $template = __DIR__ . '/templates/merge-report.html';
    if (!is_file($template)) {
        throw new RuntimeException('Missing merge report template: ' . $template);
    }
    $html = str_replace('__REPORT_JSON__', $json, (string)file_get_contents($template));
    file_put_contents($file, $html);
}

