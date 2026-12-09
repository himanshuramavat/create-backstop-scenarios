<?php
/**
 * Serve merge-report.html if present, else redirect to generate hint.
 */
$base = dirname(__DIR__);
$file = $base . '/backstop_data/merge-report.html';
if (is_file($file)) {
    header('Content-Type: text/html; charset=utf-8');
    readfile($file);
    exit;
}
http_response_code(404);
header('Content-Type: text/plain; charset=utf-8');
echo "No merge report yet. Run: ddev exec php scripts/merge-report.php\n";
