<?php
/* ==========================================================================
   PRINT LAB Trier: daily end-to-end test of the contact form.
   Run by a scheduled task (command line only), once a day:
     php inc/selftest-run.php
   Sends a test request through the live form, checks that the request mail
   (with attachment) and the confirmation arrive in the info@ mailbox and
   deletes the test mails. The result goes to printlab-data/selftest.json
   (shown by health.php). On failure the script ends with exit code 1 and
   prints the reason, and mails it to "alert_to" in mail-config.php if set.
   Options: --url=https://.../anfrage.php (default: the live site),
            --wait=150 (seconds to wait for the mails to arrive)
   ========================================================================== */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

const SHOP_EMAIL = 'info@printlab-trier.de';
require_once __DIR__ . '/monitor.php';

$url = 'https://printlab-trier.de/anfrage.php';
$wait = 150;
foreach (array_slice($argv, 1) as $arg) {
    if (strpos($arg, '--url=') === 0) $url = substr($arg, 6);
    if (strpos($arg, '--wait=') === 0) $wait = max(1, (int) substr($arg, 7));
}

$cfg = mail_config();
if ($cfg === null) {
    $result = ['time' => time(), 'ok' => false, 'error' => 'mail-config.php is missing or incomplete', 'steps' => []];
} else {
    $result = selftest_run($url, $cfg, $wait);
}
selftest_save($result);

if ($result['ok']) {
    echo 'Self-test OK (' . json_encode($result['steps']) . ")\n";
    exit(0);
}

// Error output: the scheduled task's "only errors" notification mails exactly this
fwrite(STDERR, "SELF-TEST FAILED: " . $result['error'] . "\n");
if ($cfg !== null) {
    monitor_alert($cfg, 'ALARM: contact form self-test failed', "The daily test of the PRINT LAB contact form failed.\n\nReason: " . $result['error'] . "\n\nPlease check the form and the mailbox settings. Real requests may be affected; unsent requests are saved in printlab-data/requests.\n");
}
exit(1);
