<?php
/**
 * Assert-based merge classification self-check (no network).
 *   ddev exec php scripts/fixtures/merge-selfcheck.php
 *   php scripts/fixtures/merge-selfcheck.php
 */
require_once dirname(__DIR__, 2) . '/src/Profile.php';

$base = dirname(__DIR__, 2);
$fixtureDir = __DIR__;
$out = sys_get_temp_dir() . '/merge-selfcheck-' . getmypid() . '.json';

$cmd = sprintf(
    'php %s --skip-preflight --skip-triage --backstop=%s --preflight=%s --triage=%s --manifest=%s --out=%s',
    escapeshellarg($base . '/scripts/merge-report.php'),
    escapeshellarg($fixtureDir . '/backstop-report.json'),
    escapeshellarg($fixtureDir . '/preflight.json'),
    escapeshellarg($fixtureDir . '/triage.json'),
    escapeshellarg($fixtureDir . '/routes.manifest.json'),
    escapeshellarg($out)
);
passthru($cmd, $code);
if ($code !== 0 || !is_file($out)) {
    fwrite(STDERR, "merge-report failed\n");
    exit(1);
}
$report = json_decode((string)file_get_contents($out), true);
@unlink($out);
$outHtml = dirname($out) . '/merge-report.html';
if (is_file($outHtml)) {
    @unlink($outHtml);
}

$failed = 0;
$by = [];
$triageDupes = 0;
foreach ($report['rows'] as $r) {
    if (($r['source'] ?? '') === 'triage') {
        $triageDupes++;
        continue;
    }
    $by[$r['path'] . '|' . $r['viewport']] = $r;
}
if ($triageDupes !== 0) {
    echo "FAIL expected 0 triage orphan rows when Backstop covers paths, got=$triageDupes\n";
    $failed++;
} else {
    echo "OK   no duplicate triage rows (content joined onto Backstop)\n";
}

$checks = [
    // existing
    ['/impressum|desktop', 'pass'],
    ['/|desktop', 'fail'],
    ['/blog/x|desktop', 'review_only'],
    // content text flag forces fail even under thr40 / low mismatch
    ['/text-diff|desktop', 'fail'],
    // |Δh|=8 noise + low mismatch → pass
    ['/noise-dim|desktop', 'pass'],
    // |Δh|=100 + backstop fail + mismatch under thr → warn (not silent pass)
    ['/big-dim|desktop', 'warn'],
];

foreach ($checks as [$key, $expect]) {
    $got = $by[$key]['result'] ?? 'MISSING';
    $flags = isset($by[$key]) ? implode(',', $by[$key]['flags'] ?? []) : '';
    if ($got !== $expect) {
        echo "FAIL $key expected=$expect got=$got flags=[$flags]\n";
        $failed++;
    } else {
        echo "OK   $key → $got\n";
    }
}

// text-diff must carry text_mismatch + simple cause
if (!in_array('text_mismatch', $by['/text-diff|desktop']['flags'] ?? [], true)) {
    echo "FAIL /text-diff missing text_mismatch flag\n";
    $failed++;
} else {
    echo "OK   /text-diff flags include text_mismatch\n";
}
$hint = $by['/text-diff|desktop']['causeHint'] ?? '';
$key = $by['/text-diff|desktop']['causeKey'] ?? '';
if ($key !== 'word_mismatch' || $hint !== 'Word mismatch') {
    echo "FAIL /text-diff cause expected word_mismatch/Word mismatch got=$key/$hint\n";
    $failed++;
} else {
    echo "OK   /text-diff cause → Word mismatch\n";
}
$homeHint = $by['/|desktop']['causeHint'] ?? '';
$homeKey = $by['/|desktop']['causeKey'] ?? '';
if ($homeKey !== 'visual' || $homeHint !== 'Visual difference') {
    echo "FAIL / cause expected visual/Visual difference got=$homeKey/$homeHint\n";
    $failed++;
} else {
    echo "OK   / cause → Visual difference\n";
}
$bigKey = $by['/big-dim|desktop']['causeKey'] ?? '';
if ($bigKey !== 'page_height') {
    echo "FAIL /big-dim cause expected page_height got=$bigKey\n";
    $failed++;
} else {
    echo "OK   /big-dim cause → Page height\n";
}
// |Δh|≤15 is noise — noise-dim (h=8) must not carry dimension_mismatch
if (in_array('dimension_mismatch', $by['/noise-dim|desktop']['flags'] ?? [], true)) {
    echo "FAIL /noise-dim should ignore small height gap\n";
    $failed++;
} else {
    echo "OK   /noise-dim small height ignored\n";
}

// --viewport=phone should drop all desktop fixture rows
$outVp = sys_get_temp_dir() . '/merge-selfcheck-vp-' . getmypid() . '.json';
$cmdVp = sprintf(
    'php %s --skip-preflight --skip-triage --viewport=phone --backstop=%s --preflight=%s --triage=%s --manifest=%s --out=%s',
    escapeshellarg($base . '/scripts/merge-report.php'),
    escapeshellarg($fixtureDir . '/backstop-report.json'),
    escapeshellarg($fixtureDir . '/preflight.json'),
    escapeshellarg($fixtureDir . '/triage.json'),
    escapeshellarg($fixtureDir . '/routes.manifest.json'),
    escapeshellarg($outVp)
);
passthru($cmdVp, $codeVp);
$vpReport = ($codeVp === 0 && is_file($outVp)) ? json_decode((string)file_get_contents($outVp), true) : null;
@unlink($outVp);
@unlink(dirname($outVp) . '/merge-report.html');
$vpRows = $vpReport['rows'] ?? null;
if (!is_array($vpRows) || count($vpRows) !== 0) {
    echo 'FAIL --viewport=phone expected 0 rows got=' . (is_array($vpRows) ? count($vpRows) : 'ERR') . "\n";
    $failed++;
} else {
    echo "OK   --viewport=phone → 0 rows\n";
}

exit($failed > 0 ? 1 : 0);
