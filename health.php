<?php
/* ==========================================================================
   PRINT LAB Trier: health page for the monitoring service.
   Called as health.php?token=... (the token is in printlab-data/health-token.txt).
   Answers 200 with "PRINTLAB_OK" when the contact form can work, 503 with
   "PRINTLAB_FAIL" and the reasons otherwise. Sends no mail itself.
   ========================================================================== */

declare(strict_types=1);

ini_set('display_errors', '0');
header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

const SHOP_EMAIL = 'info@printlab-trier.de';

try {
    require_once __DIR__ . '/inc/monitor.php';
    $token = health_token();
    if (!hash_equals($token, (string) ($_GET['token'] ?? ''))) {
        http_response_code(404);
        echo "Not found\n";
        exit;
    }
    $r = health_check();
} catch (Throwable $e) {
    $r = ['problems' => ['The health check itself crashed: ' . $e->getMessage()], 'notes' => []];
}

if ($r['problems']) {
    http_response_code(503);
    echo "PRINTLAB_FAIL\n";
    foreach ($r['problems'] as $p) echo 'PROBLEM: ' . $p . "\n";
} else {
    echo "PRINTLAB_OK\n";
}
foreach ($r['notes'] as $n) echo $n . "\n";
