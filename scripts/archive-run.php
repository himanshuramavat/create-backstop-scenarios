<?php
/**
 * Archive a complete comparison run (reference + test + merge + profiles).
 *
 *   ddev exec php scripts/archive-run.php [--run=20261208-160239] [--zip]
 */
require_once dirname(__DIR__) . '/src/cli_bootstrap.php';
require_once dirname(__DIR__) . '/src/Profile.php';

cliBootstrap($argv);

$opts = [];
$doZip = false;
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--zip') {
        $doZip = true;
        continue;
    }
    if (str_starts_with($arg, '--') && str_contains($arg, '=')) {
        [$k, $v] = explode('=', substr($arg, 2), 2);
        $opts[$k] = $v;
    }
}

if (in_array('--help', $argv, true)) {
    echo "Usage: php scripts/archive-run.php [--run=ID] [--zip]\n";
    exit(0);
}

try {
    $base = Profile::baseDir();
    $config = Profile::loadConfig();
    $projectId = preg_replace('/[^a-zA-Z0-9._-]/', '-', (string)($config['projectId'] ?? 'project'));
    $stamp = date('Ymd-His');
    $archiveRoot = $base . '/backstop_archive';
    if (!is_dir($archiveRoot)) {
        mkdir($archiveRoot, 0755, true);
    }
    $dest = $archiveRoot . '/' . $projectId . '-' . $stamp;
    mkdir($dest, 0755, true);

    $runId = $opts['run'] ?? null;
    $testRoot = $base . '/backstop_data/bitmaps_test';
    if ($runId === null && is_dir($testRoot)) {
        $runs = array_values(array_filter(scandir($testRoot) ?: [], fn($n) => $n !== '.' && $n !== '..' && is_dir($testRoot . '/' . $n)));
        rsort($runs);
        $runId = $runs[0] ?? null;
    }

    $copyTree = function (string $src, string $dst) use (&$copyTree): void {
        if (!file_exists($src)) {
            return;
        }
        if (is_file($src)) {
            $dir = dirname($dst);
            if (!is_dir($dir)) {
                mkdir($dir, 0755, true);
            }
            copy($src, $dst);
            return;
        }
        if (!is_dir($dst)) {
            mkdir($dst, 0755, true);
        }
        foreach (scandir($src) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $copyTree($src . '/' . $item, $dst . '/' . $item);
        }
    };

    // Config + profile snapshots
    if (is_file($base . '/config.json')) {
        copy($base . '/config.json', $dest . '/config.json');
    }
    try {
        $profileDir = Profile::resolveProfileDir($config);
        if (is_dir($profileDir)) {
            $copyTree($profileDir, $dest . '/profile');
        }
    } catch (Throwable $e) {
        // optional
    }

    $copyTree($base . '/backstop_data/bitmaps_reference', $dest . '/bitmaps_reference');
    if ($runId) {
        $copyTree($testRoot . '/' . $runId, $dest . '/bitmaps_test/' . $runId);
    }
    $copyTree($base . '/backstop_data/html_report', $dest . '/html_report');

    foreach (['preflight.json', 'triage.json', 'merge-report.json', 'merge-report.html'] as $f) {
        $src = $base . '/backstop_data/' . $f;
        if (is_file($src)) {
            copy($src, $dest . '/' . $f);
        }
    }
    if (is_dir($base . '/backstop_data/triage_shots')) {
        $copyTree($base . '/backstop_data/triage_shots', $dest . '/triage_shots');
    }
    if (is_file($base . '/crawled_urls.txt')) {
        copy($base . '/crawled_urls.txt', $dest . '/crawled_urls.txt');
    }
    foreach (glob($base . '/scenarios/active/scenarioUrls_*.js') ?: [] as $sc) {
        $copyTree($sc, $dest . '/scenarios/' . basename($sc));
    }

    $meta = [
        'projectId' => $projectId,
        'archivedAt' => date('c'),
        'runId' => $runId,
        'includesReference' => is_dir($dest . '/bitmaps_reference'),
        'includesTest' => $runId !== null,
    ];
    file_put_contents(
        $dest . '/archive-meta.json',
        json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n"
    );

    echo "Archived → $dest\n";

    if ($doZip) {
        $zipPath = $dest . '.zip';
        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Cannot create zip');
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dest, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            /** @var SplFileInfo $file */
            if (!$file->isFile()) {
                continue;
            }
            $local = substr($file->getPathname(), strlen($dest) + 1);
            $zip->addFile($file->getPathname(), $projectId . '-' . $stamp . '/' . $local);
        }
        $zip->close();
        echo "Zip → $zipPath\n";
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'Error: ' . $e->getMessage() . "\n");
    exit(1);
}
