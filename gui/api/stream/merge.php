<?php
require_once dirname(__DIR__) . '/common.php';

startSSE();

$cmd = 'php ' . escapeshellarg(BASE_DIR . '/scripts/merge-report.php');
if (!empty($_GET['manifest'])) {
    $cmd .= ' --manifest=' . escapeshellarg($_GET['manifest']);
}
if (!empty($_GET['triage'])) {
    $cmd .= ' --triage=' . escapeshellarg($_GET['triage']);
}
if (!empty($_GET['reference'])) {
    $cmd .= ' --reference=' . escapeshellarg($_GET['reference']);
}
if (!empty($_GET['test'])) {
    $cmd .= ' --test=' . escapeshellarg($_GET['test']);
}
if (!empty($_GET['skipPreflight'])) {
    $cmd .= ' --skip-preflight';
}

runCommandSSE($cmd);
