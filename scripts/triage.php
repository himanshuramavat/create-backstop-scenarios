<?php
/**
 * Wrapper for triage-compare.mjs and Manus JSON import.
 *
 *   ddev exec php scripts/triage.php run --manifest=… --reference=… --test=… [--limit=5]
 *   ddev exec php scripts/triage.php import --from=/path/to/results.json [--out=backstop_data/triage.json]
 */
require_once dirname(__DIR__) . '/src/cli_bootstrap.php';
require_once dirname(__DIR__) . '/src/Profile.php';

cliBootstrap($argv);

$cmd = $argv[1] ?? '';
$opts = [];
foreach (array_slice($argv, 2) as $arg) {
    if (str_starts_with($arg, '--') && str_contains($arg, '=')) {
        [$k, $v] = explode('=', substr($arg, 2), 2);
        $opts[$k] = $v;
    }
}

if ($cmd === '' || $cmd === 'help' || in_array('--help', $argv, true)) {
    echo "Usage:\n";
    echo "  php scripts/triage.php run --manifest=PATH --reference=URL --test=URL [--out=PATH] [--viewport=desktop|mobile] [--limit=N]\n";
    echo "  php scripts/triage.php import --from=results.json [--out=backstop_data/triage.json]\n";
    exit(0);
}

try {
    if ($cmd === 'run') {
        $manifest = $opts['manifest'] ?? null;
        $reference = $opts['reference'] ?? null;
        $test = $opts['test'] ?? null;
        if (!$manifest || !$reference || !$test) {
            throw new InvalidArgumentException('--manifest= --reference= --test= required');
        }
        $out = $opts['out'] ?? 'backstop_data/triage.json';
        $node = 'node';
        $script = escapeshellarg(Profile::baseDir() . '/scripts/triage-compare.mjs');
        $cmdLine = sprintf(
            'PUPPETEER_EXECUTABLE_PATH=/usr/bin/chromium %s %s --manifest=%s --reference=%s --test=%s --out=%s',
            $node,
            $script,
            escapeshellarg($manifest),
            escapeshellarg($reference),
            escapeshellarg($test),
            escapeshellarg($out)
        );
        if (!empty($opts['cookies'])) {
            $cmdLine .= ' --cookies=' . escapeshellarg($opts['cookies']);
        }
        if (!empty($opts['limit'])) {
            $cmdLine .= ' --limit=' . escapeshellarg($opts['limit']);
        }
        if (!empty($opts['viewport'])) {
            $cmdLine .= ' --viewport=' . escapeshellarg($opts['viewport']);
        }
        passthru($cmdLine, $code);
        exit($code);
    }

    if ($cmd === 'import') {
        $from = $opts['from'] ?? '';
        if ($from === '') {
            throw new InvalidArgumentException('--from= required');
        }
        $fromPath = str_starts_with($from, '/') ? $from : (Profile::baseDir() . '/' . ltrim($from, '/'));
        if (!is_file($fromPath)) {
            throw new RuntimeException('File not found: ' . $fromPath);
        }
        $raw = json_decode((string)file_get_contents($fromPath), true);
        if (!is_array($raw)) {
            throw new RuntimeException('Invalid JSON');
        }
        // Bare list (Manus) or already wrapped
        if (array_is_list($raw)) {
            $routes = [];
            foreach ($raw as $item) {
                $routes[] = [
                    'path' => Profile::normalizePath($item['path'] ?? '/'),
                    'viewport' => $item['viewport'] ?? 'desktop',
                    'staging' => $item['staging'] ?? [],
                    'live' => $item['live'] ?? [],
                    'visual' => $item['visual'] ?? [],
                    'flags' => [],
                ];
            }
            $out = [
                'generatedAt' => date('c'),
                'source' => 'manus-import',
                'routes' => $routes,
            ];
        } else {
            $out = $raw;
            $out['source'] = $out['source'] ?? 'import';
        }
        $outFile = $opts['out'] ?? (Profile::baseDir() . '/backstop_data/triage.json');
        if (!str_starts_with($outFile, '/')) {
            $outFile = Profile::baseDir() . '/' . ltrim($outFile, '/');
        }
        $dir = dirname($outFile);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        file_put_contents(
            $outFile,
            json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n"
        );
        echo 'Wrote ' . $outFile . ' (' . count($out['routes'] ?? []) . " routes)\n";
        exit(0);
    }

    throw new InvalidArgumentException('Unknown command: ' . $cmd);
} catch (Throwable $e) {
    fwrite(STDERR, 'Error: ' . $e->getMessage() . "\n");
    exit(1);
}
