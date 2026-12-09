<?php
require_once dirname(__DIR__) . '/common.php';

startSSE();

$cmd = 'php ' . escapeshellarg(BASE_DIR . '/scripts/archive-run.php') . ' --zip';
if (!empty($_GET['run'])) {
    $cmd .= ' --run=' . escapeshellarg($_GET['run']);
}

runCommandSSE($cmd);
