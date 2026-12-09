<?php
/**
 * Route manifest CLI: from-sitemap | to-crawled | set-class | list
 *
 * Usage:
 *   ddev exec php scripts/manifest.php from-sitemap --url=https://staging.example.com/sitemap.xml --out=profiles/my/routes.manifest.json
 *   ddev exec php scripts/manifest.php to-crawled --manifest=profiles/my/routes.manifest.json --reference=https://www.example.com/
 *   ddev exec php scripts/manifest.php set-class --manifest=profiles/my/routes.manifest.json --path=/ --class=hub
 */
require_once dirname(__DIR__) . '/src/cli_bootstrap.php';
require_once dirname(__DIR__) . '/src/Profile.php';

cliBootstrap($argv);

$cmd = $argv[1] ?? '';
if ($cmd === '' || $cmd === '--help' || $cmd === 'help') {
    showHelp();
    exit(0);
}

$opts = parseOpts($argv);

try {
    match ($cmd) {
        'from-sitemap' => cmdFromSitemap($opts),
        'to-crawled' => cmdToCrawled($opts),
        'set-class' => cmdSetClass($opts),
        'list' => cmdList(),
        default => throw new InvalidArgumentException('Unknown command: ' . $cmd),
    };
} catch (Throwable $e) {
    fwrite(STDERR, 'Error: ' . $e->getMessage() . "\n");
    exit(1);
}

function showHelp(): void
{
    echo "Route manifest tooling\n\n";
    echo "Commands:\n";
    echo "  from-sitemap --url=SITEMAP [--out=PATH] [--source=sitemap]\n";
    echo "  to-crawled --manifest=PATH --reference=URL [--output=crawled_urls.txt]\n";
    echo "  set-class --manifest=PATH --path=/foo --class=control|hub|content|ignore\n";
    echo "  list\n";
}

function parseOpts(array $argv): array
{
    $opts = [];
    foreach (array_slice($argv, 2) as $arg) {
        if (str_starts_with($arg, '--') && str_contains($arg, '=')) {
            [$k, $v] = explode('=', substr($arg, 2), 2);
            $opts[$k] = $v;
        }
    }
    return $opts;
}

function cmdFromSitemap(array $opts): void
{
    $url = $opts['url'] ?? '';
    if ($url === '' || !filter_var($url, FILTER_VALIDATE_URL)) {
        throw new InvalidArgumentException('--url= must be a valid sitemap URL');
    }
    $out = $opts['out'] ?? null;
    if ($out === null) {
        $config = Profile::loadConfig();
        $dir = Profile::resolveProfileDir($config);
        $out = $dir . '/routes.manifest.json';
    } else {
        $out = Profile::baseDir() . '/' . ltrim(str_replace('\\', '/', $out), '/');
        if (str_contains($out, '..')) {
            throw new InvalidArgumentException('Invalid --out path');
        }
    }

    // Reuse crawler sitemap fetch into a temp file, then convert to paths
    $tmp = sys_get_temp_dir() . '/backstop_sitemap_urls_' . getmypid() . '.txt';
    $php = escapeshellarg(PHP_BINARY);
    $crawler = escapeshellarg(Profile::baseDir() . '/crawler.php');
    $cmd = $php . ' ' . $crawler . ' --sitemap=' . escapeshellarg($url)
        . ' --output=' . escapeshellarg($tmp) . ' --max-urls=10000';
    passthru($cmd, $code);
    if ($code !== 0 || !is_file($tmp)) {
        throw new RuntimeException('Sitemap crawl failed (exit ' . $code . ')');
    }
    $lines = file($tmp, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    @unlink($tmp);

    $paths = [];
    foreach ($lines as $line) {
        $paths[] = Profile::normalizePath($line);
    }
    $paths = array_values(array_unique($paths));
    sort($paths);

    $classes = [];
    foreach ($paths as $p) {
        $classes[$p] = defaultClassForPath($p);
    }

    $manifest = [
        'version' => date('Y-m-d'),
        'source' => $opts['source'] ?? 'sitemap',
        'paths' => $paths,
        'classes' => $classes,
        'notes' => [],
    ];

    $dir = dirname($out);
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    file_put_contents(
        $out,
        json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n"
    );
    echo "Wrote " . count($paths) . " paths → $out\n";
}

function defaultClassForPath(string $path): string
{
    $control = ['/impressum', '/datenschutz', '/privacy', '/imprint', '/404', '/suche', '/search'];
    if (in_array($path, $control, true)) {
        return 'control';
    }
    if ($path === '/' || preg_match('#^/(kontakt|contact|business-events|private-events)$#', $path)) {
        return 'hub';
    }
    return 'content';
}

function cmdToCrawled(array $opts): void
{
    $manifestRel = $opts['manifest'] ?? '';
    $reference = $opts['reference'] ?? '';
    if ($manifestRel === '' || $reference === '') {
        throw new InvalidArgumentException('--manifest= and --reference= are required');
    }
    if (!filter_var(rtrim($reference, '/') . '/', FILTER_VALIDATE_URL) && !filter_var($reference, FILTER_VALIDATE_URL)) {
        throw new InvalidArgumentException('Invalid --reference URL');
    }
    $path = Profile::baseDir() . '/' . ltrim(str_replace('\\', '/', $manifestRel), '/');
    if (str_contains($path, '..') || !is_file($path)) {
        throw new InvalidArgumentException('Manifest not found');
    }
    $manifest = Profile::loadJson($path);
    $urls = Profile::manifestToUrls($manifest, rtrim($reference, '/'));
    $out = $opts['output'] ?? (Profile::baseDir() . '/crawled_urls.txt');
    if (!str_starts_with($out, '/')) {
        $out = Profile::baseDir() . '/' . ltrim($out, '/');
    }
    Profile::writeCrawledUrls($urls, $out);
    echo 'Wrote ' . count($urls) . " URLs → $out\n";
}

function cmdSetClass(array $opts): void
{
    $manifestRel = $opts['manifest'] ?? '';
    $path = Profile::normalizePath($opts['path'] ?? '');
    $class = $opts['class'] ?? '';
    if ($manifestRel === '' || $path === '' || $class === '') {
        throw new InvalidArgumentException('--manifest=, --path=, --class= required');
    }
    if (!in_array($class, Profile::CLASSES, true)) {
        throw new InvalidArgumentException('class must be one of: ' . implode(', ', Profile::CLASSES));
    }
    $file = Profile::baseDir() . '/' . ltrim(str_replace('\\', '/', $manifestRel), '/');
    if (str_contains($file, '..') || !is_file($file)) {
        throw new InvalidArgumentException('Manifest not found');
    }
    $manifest = Profile::loadJson($file);
    if (!in_array($path, $manifest['paths'] ?? [], true)) {
        $manifest['paths'][] = $path;
        sort($manifest['paths']);
    }
    $manifest['classes'][$path] = $class;
    file_put_contents(
        $file,
        json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n"
    );
    echo "Set $path → $class\n";
}

function cmdList(): void
{
    foreach (Profile::listProfiles() as $p) {
        echo $p . "\n";
    }
}
