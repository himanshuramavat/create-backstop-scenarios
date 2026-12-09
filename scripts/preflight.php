<?php
/**
 * HTTP preflight matrix for reference vs test hosts.
 *
 *   ddev exec php scripts/preflight.php \
 *     --manifest=profiles/example-project/routes.manifest.json \
 *     --reference=https://www.example.com/ \
 *     --test=https://staging.example.com/ \
 *     [--out=backstop_data/preflight.json] [--strict]
 */
require_once dirname(__DIR__) . '/src/cli_bootstrap.php';
require_once dirname(__DIR__) . '/src/Profile.php';

cliBootstrap($argv);

$opts = [];
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--strict') {
        $opts['strict'] = true;
        continue;
    }
    if (str_starts_with($arg, '--') && str_contains($arg, '=')) {
        [$k, $v] = explode('=', substr($arg, 2), 2);
        $opts[$k] = $v;
    }
}

if (in_array('--help', $argv, true)) {
    echo "Usage: php scripts/preflight.php --manifest=PATH --reference=URL --test=URL [--out=PATH] [--strict]\n";
    exit(0);
}

try {
    $manifestRel = $opts['manifest'] ?? null;
    $config = Profile::loadConfig();
    if ($manifestRel === null) {
        $manifest = Profile::loadManifest();
        $manifestPath = Profile::resolveProfileDir($config) . '/routes.manifest.json';
    } else {
        $manifestRel = str_replace('\\', '/', $manifestRel);
        if (str_contains($manifestRel, '..')) {
            throw new InvalidArgumentException('Invalid manifest path');
        }
        $manifestPath = str_starts_with($manifestRel, '/')
            ? $manifestRel
            : (Profile::baseDir() . '/' . ltrim($manifestRel, '/'));
        $manifest = Profile::loadJson($manifestPath);
    }

    $reference = rtrim($opts['reference'] ?? '', '/');
    $test = rtrim($opts['test'] ?? '', '/');
    if ($reference === '' || $test === '') {
        throw new InvalidArgumentException('--reference= and --test= are required');
    }

    $rows = [];
    $strictFail = false;
    foreach ($manifest['paths'] ?? [] as $path) {
        $path = Profile::normalizePath((string)$path);
        $class = Profile::pathClass($manifest, $path);
        $refUrl = Profile::joinUrl($reference, $path);
        $testUrl = Profile::joinUrl($test, $path);
        $refHit = fetchHead($refUrl);
        $testHit = fetchHead($testUrl);
        $statusMatch = $refHit['status'] === $testHit['status'];
        $flags = [];
        if (!$statusMatch) {
            $flags[] = 'http_mismatch';
            if ($class !== 'ignore' && ($testHit['status'] >= 500 || ($testHit['status'] >= 400 && $refHit['status'] < 400))) {
                $strictFail = true;
            }
        }
        if ($refHit['status'] === 404 && $testHit['status'] === 404) {
            $flags[] = 'both_404';
        }
        $rows[] = [
            'path' => $path,
            'class' => $class,
            'reference' => $refHit,
            'test' => $testHit,
            'statusMatch' => $statusMatch,
            'flags' => $flags,
        ];
        echo sprintf(
            "%s  ref=%d test=%d %s\n",
            $path,
            $refHit['status'],
            $testHit['status'],
            $statusMatch ? 'OK' : 'MISMATCH'
        );
    }

    $out = [
        'generatedAt' => date('c'),
        'referenceBase' => $reference,
        'testBase' => $test,
        'manifest' => $manifestPath,
        'routes' => $rows,
    ];

    $outFile = $opts['out'] ?? (Profile::baseDir() . '/backstop_data/preflight.json');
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
    echo "Wrote $outFile (" . count($rows) . " routes)\n";

    if (!empty($opts['strict']) && $strictFail) {
        exit(2);
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'Error: ' . $e->getMessage() . "\n");
    exit(1);
}

function fetchHead(string $url): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_NOBODY => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 5,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_USERAGENT => 'create-backstop-scenarios-preflight/1.0',
        CURLOPT_SSL_VERIFYPEER => true,
    ]);
    curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $final = (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
    $err = curl_error($ch);
    curl_close($ch);

    // Some servers reject HEAD — retry GET
    if ($status === 0 || $status === 405) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_TIMEOUT => 25,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_USERAGENT => 'create-backstop-scenarios-preflight/1.0',
            CURLOPT_RANGE => '0-0',
        ]);
        curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $final = (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        $err = curl_error($ch);
        curl_close($ch);
    }

    return [
        'url' => $url,
        'status' => $status,
        'finalUrl' => $final !== '' ? $final : $url,
        'error' => $err !== '' ? $err : null,
    ];
}
