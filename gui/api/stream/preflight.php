<?php
require_once dirname(__DIR__) . '/common.php';

$manifest = $_GET['manifest'] ?? '';
$reference = $_GET['reference'] ?? '';
$test = $_GET['test'] ?? '';

if ($manifest === '' || $reference === '' || $test === '') {
    http_response_code(400);
    echo 'data: ' . json_encode(['error' => 'manifest, reference, test required']) . "\n\n";
    exit;
}

startSSE();

$cmd = 'php ' . escapeshellarg(BASE_DIR . '/scripts/preflight.php')
    . ' --manifest=' . escapeshellarg($manifest)
    . ' --reference=' . escapeshellarg($reference)
    . ' --test=' . escapeshellarg($test)
    . ' --out=' . escapeshellarg(BASE_DIR . '/backstop_data/preflight.json');

runCommandSSE($cmd);
