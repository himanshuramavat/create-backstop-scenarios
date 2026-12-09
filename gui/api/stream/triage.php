<?php
require_once dirname(__DIR__) . '/common.php';

$action = $_GET['action'] ?? 'run';

startSSE();

if ($action === 'import') {
    $from = $_GET['from'] ?? '';
    if ($from === '') {
        sendSSEEvent(['line' => 'from required']);
        sendSSEEvent(['done' => true, 'exit' => 1]);
        exit;
    }
    $cmd = 'php ' . escapeshellarg(BASE_DIR . '/scripts/triage.php')
        . ' import --from=' . escapeshellarg($from)
        . ' --out=' . escapeshellarg(BASE_DIR . '/backstop_data/triage.json');
    runCommandSSE($cmd);
    exit;
}

$manifest = $_GET['manifest'] ?? '';
$reference = $_GET['reference'] ?? '';
$test = $_GET['test'] ?? '';
$limit = $_GET['limit'] ?? '';

if ($manifest === '' || $reference === '' || $test === '') {
    sendSSEEvent(['line' => 'manifest, reference, test required']);
    sendSSEEvent(['done' => true, 'exit' => 1]);
    exit;
}

$cmd = 'php ' . escapeshellarg(BASE_DIR . '/scripts/triage.php')
    . ' run --manifest=' . escapeshellarg($manifest)
    . ' --reference=' . escapeshellarg($reference)
    . ' --test=' . escapeshellarg($test)
    . ' --out=' . escapeshellarg(BASE_DIR . '/backstop_data/triage.json');
if ($limit !== '') {
    $cmd .= ' --limit=' . escapeshellarg($limit);
}

runCommandSSE($cmd);
