<?php
/* ==========================================================================
   PRINT LAB Trier: monitoring of the contact form.
   - health_check(): quick checks without sending any mail (used by health.php,
     which an outside monitoring service calls every few minutes).
   - selftest_run(): the daily end-to-end test (inc/selftest-run.php): sends a
     real test request through the live form and checks in the info@ mailbox
     (IMAP) that the request mail with attachment and the confirmation mail
     arrived, then deletes the test mails again.
   Compatible with PHP 7.4+. Nothing here is used by the visitors' requests.
   ========================================================================== */

declare(strict_types=1);

if (!defined('SHOP_EMAIL')) define('SHOP_EMAIL', 'info@printlab-trier.de');
require_once __DIR__ . '/mailer.php';

const HEALTH_SMTP_TTL_OK   = 600;  // seconds the result of the mailbox login check is reused
const HEALTH_SMTP_TTL_FAIL = 120;
const HEALTH_UNSENT_AFTER  = 600;  // a request copy older than this was not delivered
const HEALTH_SELFTEST_MAX  = 30 * 3600;
const HEALTH_NEVER_RAN_AFTER = 3 * 86400;

/* ---- Secret for the health page ---- */

function health_token_file(): string
{
    return reviews_dir() . '/health-token.txt';
}

/** The secret part of the health URL. Created on first use, kept in the data folder. */
function health_token(): string
{
    $file = health_token_file();
    $token = is_file($file) ? trim((string) @file_get_contents($file)) : '';
    if (strlen($token) < 20) {
        $token = bin2hex(random_bytes(16));
        @file_put_contents($file, $token . "\n", LOCK_EX);
        @chmod($file, 0600);
    }
    return $token;
}

/* ---- Mailbox login check (no mail is sent) ---- */

function smtp_login_check(array $cfg): void
{
    $verify = $cfg['verify_cert'] ?? true;
    $ctx = stream_context_create(['ssl' => ['verify_peer' => (bool) $verify, 'verify_peer_name' => (bool) $verify, 'SNI_enabled' => true]]);
    $scheme = $cfg['secure'] === 'ssl' ? 'ssl' : 'tcp';
    $fp = @stream_socket_client($scheme . '://' . $cfg['host'] . ':' . (int) $cfg['port'], $errno, $errstr, 10, STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) {
        $detail = $errstr !== '' ? $errstr : (string) (error_get_last()['message'] ?? 'unknown');
        throw new RuntimeException('SMTP connect ' . $cfg['host'] . ':' . $cfg['port'] . ' -> ' . $detail . ' (' . $errno . ')');
    }
    stream_set_timeout($fp, 15);
    try {
        smtp_cmd($fp, '', [220], 'greeting');
        smtp_cmd($fp, 'EHLO printlab-trier.de', [250]);
        if ($cfg['secure'] === 'tls') {
            smtp_cmd($fp, 'STARTTLS', [220]);
            if (!@stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                throw new RuntimeException('SMTP STARTTLS -> TLS handshake failed');
            }
            smtp_cmd($fp, 'EHLO printlab-trier.de', [250]);
        }
        smtp_cmd($fp, 'AUTH LOGIN', [334]);
        smtp_cmd($fp, base64_encode((string) $cfg['user']), [334], 'AUTH user');
        smtp_cmd($fp, base64_encode((string) $cfg['pass']), [235], 'AUTH password');
        @fwrite($fp, "QUIT\r\n");
    } finally {
        @fclose($fp);
    }
}

/** Mailbox login check with a short memory, so frequent calls do not hammer the mail server. Returns '' if fine, else the problem. */
function health_smtp_result(array $cfg): string
{
    $file = reviews_dir() . '/health-smtp.json';
    $cached = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;
    if (is_array($cached) && isset($cached['t'], $cached['err'])) {
        $ttl = $cached['err'] === '' ? HEALTH_SMTP_TTL_OK : HEALTH_SMTP_TTL_FAIL;
        if (time() - (int) $cached['t'] < $ttl) return (string) $cached['err'];
    }
    try {
        smtp_login_check($cfg);
        $err = '';
    } catch (Throwable $e) {
        $err = $e->getMessage();
    }
    @file_put_contents($file, json_encode(['t' => time(), 'err' => $err]), LOCK_EX);
    return $err;
}

/* ---- Self-test state ---- */

function selftest_state_file(): string
{
    return reviews_dir() . '/selftest.json';
}

function selftest_state(): ?array
{
    $file = selftest_state_file();
    $data = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;
    return is_array($data) && isset($data['time'], $data['ok']) ? $data : null;
}

/* ---- Health check ---- */

/**
 * Quick checks. Returns ['problems' => [...], 'notes' => [...]].
 * Any problem means a request could be lost or is already stuck.
 */
function health_check(): array
{
    $problems = [];
    $notes = [];
    $now = time();

    try {
        $dir = reviews_dir();
    } catch (Throwable $e) {
        return ['problems' => ['No writable data folder (printlab-data): requests cannot be saved'], 'notes' => []];
    }
    $notes[] = 'data folder: writable';

    $free = @disk_free_space($dir);
    if ($free !== false && $free < 100 * 1024 * 1024) {
        $problems[] = 'Disk space is almost full (' . round($free / 1048576) . ' MB free)';
    }

    if (!extension_loaded('openssl')) $problems[] = 'PHP extension openssl is missing: mail login impossible';

    // Mailbox settings and login
    $cfg = mail_config();
    if ($cfg === null) {
        $problems[] = 'mail-config.php is missing or incomplete: no request can be sent';
    } else {
        $err = health_smtp_result($cfg);
        if ($err !== '') $problems[] = 'Mailbox login does not work: ' . $err;
        else $notes[] = 'mailbox login (' . $cfg['host'] . '): ok';
    }

    // Requests that were saved but not delivered
    $stuck = [];
    foreach ((array) @glob($dir . '/requests/*', GLOB_ONLYDIR) as $d) {
        if (is_string($d) && @filemtime($d) < $now - HEALTH_UNSENT_AFTER) $stuck[] = basename($d);
    }
    if ($stuck) {
        sort($stuck);
        $problems[] = count($stuck) . ' request(s) NOT delivered, saved in printlab-data/requests: ' . implode(', ', array_slice($stuck, 0, 5)) . (count($stuck) > 5 ? ' ...' : '');
    } else {
        $notes[] = 'undelivered requests: none';
    }

    // Recent errors in the mail log: shown for information only. What they
    // mean for the form is covered by the checks above (login, undelivered
    // requests), so an old line does not keep the alarm on after a repair.
    $log = $dir . '/mail-errors.log';
    $recentErrors = 0;
    $lastError = '';
    if (is_file($log)) {
        $size = (int) @filesize($log);
        $fp = @fopen($log, 'rb');
        if ($fp) {
            if ($size > 65536) fseek($fp, -65536, SEEK_END);
            $tail = (string) stream_get_contents($fp);
            fclose($fp);
            foreach (preg_split('/\R/', $tail) ?: [] as $line) {
                if (!preg_match('/^(\d{4}-\d\d-\d\d \d\d:\d\d:\d\d) (.*)$/', $line, $m)) continue;
                $ts = strtotime($m[1]);
                if ($ts === false || $ts < $now - 86400 || strpos($m[2], 'SLOW:') === 0) continue;
                $recentErrors++;
                $lastError = $m[1] . ' ' . $m[2];
            }
        }
    }
    $notes[] = 'mail errors in the last 24 h: ' . $recentErrors . ($lastError !== '' ? ' (last: ' . mb_substr($lastError, 0, 160) . ')' : '');

    // Daily self-test
    $state = selftest_state();
    if ($state === null) {
        $since = @filemtime(health_token_file());
        if ($since !== false && $now - $since > HEALTH_NEVER_RAN_AFTER) {
            $problems[] = 'The daily self-test has never run (scheduled task missing?)';
        } else {
            $notes[] = 'daily self-test: not run yet';
        }
    } else {
        $age = $now - (int) $state['time'];
        $when = date('Y-m-d H:i', (int) $state['time']);
        if (!$state['ok']) {
            $problems[] = 'Last daily self-test FAILED (' . $when . '): ' . mb_substr((string) ($state['error'] ?? 'unknown'), 0, 300);
        } elseif ($age > HEALTH_SELFTEST_MAX) {
            $problems[] = 'The daily self-test did not run for ' . round($age / 3600) . ' hours (last: ' . $when . ')';
        } else {
            $notes[] = 'daily self-test: ok (' . $when . ')';
        }
    }

    return ['problems' => $problems, 'notes' => $notes];
}

/* ---- Minimal IMAP client (only what the self-test needs) ---- */

function imap_open_connection(array $cfg)
{
    $host = (string) ($cfg['imap_host'] ?? $cfg['host']);
    $port = (int) ($cfg['imap_port'] ?? 993);
    $verify = $cfg['verify_cert'] ?? true;
    $ctx = stream_context_create(['ssl' => ['verify_peer' => (bool) $verify, 'verify_peer_name' => (bool) $verify, 'SNI_enabled' => true]]);
    $fp = @stream_socket_client('ssl://' . $host . ':' . $port, $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) {
        $detail = $errstr !== '' ? $errstr : (string) (error_get_last()['message'] ?? 'unknown');
        throw new RuntimeException('IMAP connect ' . $host . ':' . $port . ' -> ' . $detail . ' (' . $errno . ')');
    }
    stream_set_timeout($fp, 30);
    $greeting = (string) fgets($fp);
    if (stripos($greeting, '* OK') !== 0 && stripos($greeting, '* PREAUTH') !== 0) {
        fclose($fp);
        throw new RuntimeException('IMAP greeting -> ' . trim($greeting));
    }
    return $fp;
}

/** Sends one IMAP command; returns the untagged answer text. Throws when the server does not answer OK. */
function imap_cmd($fp, string $command, string $logAs = ''): string
{
    static $n = 0;
    $tag = 'a' . (++$n);
    fwrite($fp, $tag . ' ' . $command . "\r\n");
    $text = '';
    while (true) {
        $line = fgets($fp);
        if ($line === false) throw new RuntimeException('IMAP ' . ($logAs ?: strtok($command, ' ')) . ' -> connection lost');
        if (strpos($line, $tag . ' ') === 0) {
            if (stripos(substr($line, strlen($tag) + 1), 'OK') !== 0) {
                throw new RuntimeException('IMAP ' . ($logAs ?: strtok($command, ' ')) . ' -> ' . trim($line));
            }
            return $text;
        }
        $text .= $line;
        // A literal ({123} at the end of the line) follows: read exactly that many bytes
        while (preg_match('/\{(\d+)\}\r?\n$/', $line, $m)) {
            $need = (int) $m[1];
            $chunk = '';
            while (strlen($chunk) < $need) {
                $part = fread($fp, $need - strlen($chunk));
                if ($part === false || $part === '') throw new RuntimeException('IMAP -> connection lost while reading');
                $chunk .= $part;
            }
            $text .= $chunk;
            $line = (string) fgets($fp);
            $text .= $line;
        }
    }
}

function imap_quote(string $s): string
{
    return '"' . addcslashes($s, "\"\\") . '"';
}

/** Decodes an encoded mail header value. */
function mail_header_decode(string $v): string
{
    $v = trim((string) preg_replace('/\r?\n\s+/', ' ', $v));
    return function_exists('iconv_mime_decode') ? (string) @iconv_mime_decode($v, 0, 'UTF-8') : $v;
}

/**
 * Looks in the INBOX for mails that contain $marker. Returns a list of
 * ['uid' => int, 'subject' => string, 'attachments' => bool].
 */
function imap_find($fp, string $marker, string $attachmentName): array
{
    $res = imap_cmd($fp, 'UID SEARCH TEXT ' . imap_quote($marker), 'SEARCH');
    $found = [];
    if (preg_match('/\* SEARCH([\d ]*)/', $res, $m)) {
        foreach (preg_split('/\s+/', trim($m[1])) ?: [] as $uid) {
            if ($uid === '') continue;
            $r = imap_cmd($fp, 'UID FETCH ' . (int) $uid . ' (BODY.PEEK[HEADER.FIELDS (SUBJECT)] BODYSTRUCTURE)', 'FETCH');
            $subject = preg_match('/Subject:\s*(.*?)\r?\n(?=\S|\r?\n)/si', $r, $sm) ? mail_header_decode($sm[1]) : '';
            $found[] = ['uid' => (int) $uid, 'subject' => $subject, 'attachments' => stripos($r, $attachmentName) !== false];
        }
    }
    return $found;
}

/* ---- Daily end-to-end test ---- */

/** Posts a form request to $url (multipart). Returns [httpStatus, body]. */
function selftest_post(string $url, array $fields, array $files, bool $verify): array
{
    $boundary = '----pl' . bin2hex(random_bytes(8));
    $body = '';
    foreach ($fields as $k => $v) {
        $body .= '--' . $boundary . "\r\nContent-Disposition: form-data; name=\"" . $k . "\"\r\n\r\n" . $v . "\r\n";
    }
    foreach ($files as $f) {
        $body .= '--' . $boundary . "\r\nContent-Disposition: form-data; name=\"files[]\"; filename=\"" . $f['name'] . "\"\r\nContent-Type: " . $f['type'] . "\r\n\r\n" . $f['data'] . "\r\n";
    }
    $body .= '--' . $boundary . "--\r\n";

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Content-Type: multipart/form-data; boundary=' . $boundary],
            CURLOPT_TIMEOUT => 90, CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_SSL_VERIFYPEER => $verify, CURLOPT_SSL_VERIFYHOST => $verify ? 2 : 0,
            CURLOPT_USERAGENT => 'PrintLab-Selftest',
        ]);
        $out = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($out === false) throw new RuntimeException('Form request failed: ' . $err);
        return [$status, (string) $out];
    }
    $ctx = stream_context_create([
        'http' => ['method' => 'POST', 'header' => 'Content-Type: multipart/form-data; boundary=' . $boundary . "\r\nUser-Agent: PrintLab-Selftest", 'content' => $body, 'timeout' => 90, 'ignore_errors' => true],
        'ssl' => ['verify_peer' => $verify, 'verify_peer_name' => $verify],
    ]);
    $out = @file_get_contents($url, false, $ctx);
    if ($out === false) throw new RuntimeException('Form request failed: ' . (error_get_last()['message'] ?? 'unknown'));
    $status = preg_match('~HTTP/\S+ (\d+)~', (string) ($http_response_header[0] ?? ''), $m) ? (int) $m[1] : 0;
    return [$status, (string) $out];
}

/**
 * Sends a test request through the live form and checks that the request
 * mail (with attachment) and the confirmation mail arrive in the shop
 * mailbox. Test mails are deleted afterwards.
 * Returns ['time', 'ok', 'error', 'steps' => [name => seconds]].
 */
function selftest_run(string $url, array $cfg, int $waitSeconds = 150): array
{
    $t0 = microtime(true);
    $steps = [];
    $lap = function (string $name) use (&$steps, &$t0): void {
        $steps[$name] = round(microtime(true) - $t0, 1);
        $t0 = microtime(true);
    };
    $result = ['time' => time(), 'ok' => false, 'error' => '', 'steps' => &$steps];
    $fp = null;
    $marker = '';
    try {
        // Letters only, so the name also appears in the greeting of the confirmation mail
        for ($i = 0; $i < 8; $i++) $marker .= chr(97 + random_int(0, 25));
        $name = 'Selftest ' . ucfirst($marker);
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
        [$status, $reply] = selftest_post($url, [
            'name' => $name, 'email' => SHOP_EMAIL, 'product' => 'T-Shirts', 'quantity' => '1',
            'delivery' => 'Noch offen', 'has_design' => 'Ja', 'lang' => 'de', 'elapsed' => '30', 'website' => '',
            'message' => 'Automatischer Test der Website (Selftest ' . $marker . '). Bitte ignorieren, wird automatisch gelöscht.',
        ], [['name' => 'selftest.png', 'type' => 'image/png', 'data' => $png]], (bool) ($cfg['verify_cert'] ?? true));
        $lap('form');
        $json = json_decode($reply, true);
        if ($status !== 200 || !is_array($json) || empty($json['ok'])) {
            throw new RuntimeException('The form did not accept the test request (HTTP ' . $status . ', ' . mb_substr(trim((string) preg_replace('/\\s+/', ' ', strip_tags($reply))), 0, 120) . ')');
        }

        $fp = imap_open_connection($cfg);
        imap_cmd($fp, 'LOGIN ' . imap_quote((string) $cfg['user']) . ' ' . imap_quote((string) $cfg['pass']), 'LOGIN');
        imap_cmd($fp, 'SELECT INBOX');
        $lap('imap');

        $deadline = time() + $waitSeconds;
        $shop = $confirm = null;
        $all = [];
        do {
            $all = imap_find($fp, $marker, 'selftest.png');
            foreach ($all as $msg) {
                if (stripos($msg['subject'], 'Neue Anfrage') === 0) $shop = $msg;
                elseif (stripos($msg['subject'], 'Anfrage bei PRINT LAB') !== false) $confirm = $msg;
            }
            if ($shop && $confirm) break;
            sleep(5);
        } while (time() < $deadline);
        $lap('arrival');

        $missing = [];
        if (!$shop) $missing[] = 'the request mail (to ' . SHOP_EMAIL . ')';
        elseif (!$shop['attachments']) $missing[] = 'the attachment in the request mail';
        if (!$confirm) $missing[] = 'the confirmation mail';
        if ($missing) throw new RuntimeException('Not found in the mailbox after ' . $waitSeconds . ' s: ' . implode(', ', $missing));

        $result['ok'] = true;
    } catch (Throwable $e) {
        $result['error'] = $e->getMessage();
    }

    // Remove the test mails (found by the random name only)
    if ($fp && $marker !== '') {
        try {
            $uids = array_map(function ($m) { return $m['uid']; }, imap_find($fp, $marker, 'selftest.png'));
            if ($uids) {
                $set = implode(',', $uids);
                imap_cmd($fp, 'UID STORE ' . $set . ' +FLAGS (\\Deleted)', 'STORE');
                if (stripos(imap_cmd($fp, 'CAPABILITY'), 'UIDPLUS') !== false) imap_cmd($fp, 'UID EXPUNGE ' . $set, 'EXPUNGE');
            }
            @imap_cmd($fp, 'LOGOUT');
        } catch (Throwable $e) {
            // leftover test mails are harmless
        }
    }
    if (is_resource($fp)) @fclose($fp);
    $result['steps'] = $steps;
    return $result;
}

/** Writes the result for health.php and appends a line to selftest.log (kept short). */
function selftest_save(array $result): void
{
    $dir = reviews_dir();
    $state = ['time' => $result['time'], 'ok' => $result['ok'], 'error' => $result['error'], 'steps' => $result['steps']];
    @file_put_contents(selftest_state_file(), json_encode($state, JSON_UNESCAPED_UNICODE), LOCK_EX);
    $steps = [];
    foreach ($result['steps'] as $k => $v) $steps[] = $k . ' ' . $v;
    $line = date('Y-m-d H:i:s', $result['time']) . ' ' . ($result['ok'] ? 'OK' : 'FAILED') . ' ' . implode(', ', $steps) . ($result['error'] !== '' ? ' | ' . $result['error'] : '');
    $log = $dir . '/selftest.log';
    $lines = is_file($log) ? (preg_split('/\R/', trim((string) @file_get_contents($log))) ?: []) : [];
    $lines[] = preg_replace('/\s+/', ' ', $line);
    @file_put_contents($log, implode("\n", array_slice($lines, -60)) . "\n", LOCK_EX);
}

/** Alert mail to cfg['alert_to'] (optional). Returns true if one was sent. */
function monitor_alert(array $cfg, string $subject, string $text): bool
{
    $to = (string) ($cfg['alert_to'] ?? '');
    if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) return false;
    try {
        $raw = build_message($to, $subject, $text, ['From: PRINT LAB Monitor <' . SHOP_EMAIL . '>'], []);
        smtp_deliver($cfg, SHOP_EMAIL, $to, $raw);
        return true;
    } catch (Throwable $e) {
        return false;
    }
}
