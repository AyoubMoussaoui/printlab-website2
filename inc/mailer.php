<?php
/* ==========================================================================
   PRINT LAB Trier: sends the shop's e-mails through the info@ mailbox
   (SMTP with login) and keeps a backup copy of every request on the server.
   Used by anfrage.php. Not reachable on its own (blocked in .htaccess).

   Why: PHP's built-in mail() only hands the message to the server, which
   can drop it without any error. Sending through the mailbox, like Outlook
   does, is confirmed by the mail server, so a failure is noticed and the
   visitor is offered e-mail/WhatsApp instead of a false "sent".

   The mailbox login is NOT in the repository. It lives in
   <data>/mail-config.php (the "printlab-data" folder next to the web folder,
   see inc/reviews.php), which a deployment never touches. Template:
   mail-config.example.php in this folder.

   Files in <data>:
     requests/<date>-<id>/   copy of a request (text + uploaded files), made
                             before sending and deleted again as soon as the
                             mail server has accepted the mail. Only requests
                             that could NOT be sent stay (BACKUP_KEEP_DAYS).
     mail-errors.log         one line per failed delivery (no passwords)
   ========================================================================== */

declare(strict_types=1);

require_once __DIR__ . '/reviews.php';

const BACKUP_KEEP_DAYS = 30;
const SMTP_TIMEOUT     = 20;

/** Mailbox settings from <data>/mail-config.php, or null if not set up. */
function mail_config(): ?array
{
    static $cfg = false;
    if ($cfg !== false) return $cfg;
    $cfg = null;
    try {
        $file = reviews_dir() . '/mail-config.php';
    } catch (Throwable $e) {
        return null;
    }
    if (!is_file($file)) return null;
    $c = include $file;
    if (!is_array($c)) return null;
    foreach (['host', 'port', 'secure', 'user', 'pass'] as $key) {
        if (!isset($c[$key]) || $c[$key] === '') return null;
    }
    if (!in_array($c['secure'], ['ssl', 'tls'], true)) return null;
    return $cfg = $c;
}

function mail_log_error(string $message): void
{
    try {
        // Server answers can contain the recipient's address: keep customer addresses out of the log
        $message = preg_replace_callback('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', function ($m) {
            return strcasecmp($m[0], SHOP_EMAIL) === 0 ? $m[0] : '[address]';
        }, $message);
        $line = date('Y-m-d H:i:s') . ' ' . preg_replace('/\s+/', ' ', $message) . "\n";
        @file_put_contents(reviews_dir() . '/mail-errors.log', $line, FILE_APPEND | LOCK_EX);
    } catch (Throwable $e) {
        // nothing more we can do
    }
}

/* ---- Minimal SMTP client (login, STARTTLS or SSL, DATA) ---- */

/** Reads one server reply (also multi-line); returns [code, text]. */
function smtp_read($fp): array
{
    $text = '';
    $code = 0;
    while (($line = fgets($fp, 1024)) !== false) {
        $text .= $line;
        $code = (int) substr($line, 0, 3);
        if (strlen($line) < 4 || $line[3] !== '-') break;
    }
    return [$code, trim($text)];
}

/** Sends a command and requires one of the expected reply codes. */
function smtp_cmd($fp, string $command, array $expect, string $logAs = ''): string
{
    if ($command !== '') fwrite($fp, $command . "\r\n");
    [$code, $text] = smtp_read($fp);
    if (!in_array($code, $expect, true)) {
        throw new RuntimeException('SMTP ' . ($logAs !== '' ? $logAs : $command) . ' -> ' . ($text !== '' ? $text : 'no answer'));
    }
    return $text;
}

/**
 * Hands one finished message to the mail server.
 * @param string $raw headers + blank line + body, CRLF line endings
 * @param array|null $timing if given, receives the seconds each step took
 * @throws RuntimeException with the server's answer if anything fails
 */
function smtp_deliver(array $cfg, string $from, string $to, string $raw, ?array &$timing = null): void
{
    $timing = [];
    $mark = microtime(true);
    $lap = function (string $step) use (&$timing, &$mark): void {
        $now = microtime(true);
        $timing[$step] = round($now - $mark, 1);
        $mark = $now;
    };
    $verify = $cfg['verify_cert'] ?? true;
    $ctx = stream_context_create(['ssl' => [
        'verify_peer'      => (bool) $verify,
        'verify_peer_name' => (bool) $verify,
        'SNI_enabled'      => true,
    ]]);
    $scheme = $cfg['secure'] === 'ssl' ? 'ssl' : 'tcp';
    $fp = @stream_socket_client($scheme . '://' . $cfg['host'] . ':' . (int) $cfg['port'], $errno, $errstr, SMTP_TIMEOUT, STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) {
        $detail = $errstr !== '' ? $errstr : (string) (error_get_last()['message'] ?? 'unknown');
        throw new RuntimeException('SMTP connect ' . $cfg['host'] . ':' . $cfg['port'] . ' -> ' . $detail . ' (' . $errno . ')');
    }
    stream_set_timeout($fp, SMTP_TIMEOUT);
    $lap('connect');

    try {
        smtp_cmd($fp, '', [220], 'greeting');
        $lap('greeting');
        $helo = preg_replace('/[^a-z0-9.\-]/i', '', (string) ($_SERVER['SERVER_NAME'] ?? '')) ?: 'printlab-trier.de';
        smtp_cmd($fp, 'EHLO ' . $helo, [250]);
        $lap('ehlo');
        if ($cfg['secure'] === 'tls') {
            smtp_cmd($fp, 'STARTTLS', [220]);
            if (!@stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                throw new RuntimeException('SMTP STARTTLS -> TLS handshake failed');
            }
            smtp_cmd($fp, 'EHLO ' . $helo, [250]);
            $lap('starttls');
        }
        smtp_cmd($fp, 'AUTH LOGIN', [334]);
        smtp_cmd($fp, base64_encode((string) $cfg['user']), [334], 'AUTH user');
        smtp_cmd($fp, base64_encode((string) $cfg['pass']), [235], 'AUTH password');
        $lap('login');
        smtp_cmd($fp, 'MAIL FROM:<' . $from . '>', [250]);
        smtp_cmd($fp, 'RCPT TO:<' . $to . '>', [250, 251]);
        smtp_cmd($fp, 'DATA', [354]);
        $lap('envelope');

        // Dot-stuffing: a line starting with "." must be doubled
        $data = preg_replace('/^\./m', '..', $raw);
        foreach (str_split($data, 65536) as $chunk) {
            if (@fwrite($fp, $chunk) === false) throw new RuntimeException('SMTP DATA -> connection lost while sending');
        }
        $lap('upload');
        smtp_cmd($fp, "\r\n.", [250], 'DATA end');
        $lap('server_accept');
        @fwrite($fp, "QUIT\r\n");
    } finally {
        @fclose($fp);
    }
}

/* ---- Message building ---- */

/** Wraps a header value in an encoded word when it is not plain ASCII. */
function mime_header_value(string $text): string
{
    return preg_match('/[^\x20-\x7E]/', $text) ? '=?UTF-8?B?' . base64_encode($text) . '?=' : $text;
}

/**
 * Builds a complete UTF-8 message (text, or multipart/mixed with files).
 * $headers are extra "Name: value" lines (From, Reply-To, ...).
 * $rich (optional, see inc/signature.php) adds an HTML version with inline
 * images next to the plain text: the mail then is multipart/related
 * (multipart/alternative(text, html) + images). Only used without
 * attachments (customer confirmation).
 */
function build_message(string $to, string $subject, string $text, array $headers, array $attachments, array $rich = []): string
{
    $domain = 'printlab-trier.de';
    $headers[] = 'To: ' . $to;
    $headers[] = 'Subject: ' . mime_header_value($subject);
    $headers[] = 'Date: ' . date('r');
    $headers[] = 'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . $domain . '>';
    $headers[] = 'MIME-Version: 1.0';
    $headers[] = 'Auto-Submitted: auto-generated';
    $headers[] = 'X-Auto-Response-Suppress: All';

    if (!$attachments && !empty($rich['html'])) {
        $rel = 'pl-r-' . bin2hex(random_bytes(10));
        $alt = 'pl-a-' . bin2hex(random_bytes(10));
        $headers[] = 'Content-Type: multipart/related; boundary="' . $rel . '"';
        $body = '--' . $rel . "\r\n"
            . 'Content-Type: multipart/alternative; boundary="' . $alt . '"' . "\r\n\r\n"
            . '--' . $alt . "\r\n"
            . "Content-Type: text/plain; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($text))
            . '--' . $alt . "\r\n"
            . "Content-Type: text/html; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode((string) $rich['html']))
            . '--' . $alt . "--\r\n";
        foreach ((array) ($rich['images'] ?? []) as $img) {
            $data = is_file($img['path']) ? file_get_contents($img['path']) : false;
            if ($data === false) continue;
            $body .= '--' . $rel . "\r\n"
                . 'Content-Type: ' . $img['type'] . '; name="' . $img['name'] . '"' . "\r\n"
                . "Content-Transfer-Encoding: base64\r\n"
                . 'Content-ID: <' . $img['cid'] . ">\r\n"
                . 'Content-Disposition: inline; filename="' . $img['name'] . '"' . "\r\n\r\n"
                . chunk_split(base64_encode($data));
        }
        $body .= '--' . $rel . "--\r\n";
    } elseif (!$attachments) {
        $headers[] = 'Content-Type: text/plain; charset=UTF-8';
        $headers[] = 'Content-Transfer-Encoding: base64';
        $body = chunk_split(base64_encode($text));
    } else {
        $boundary = 'pl-' . bin2hex(random_bytes(12));
        $headers[] = 'Content-Type: multipart/mixed; boundary="' . $boundary . '"';
        $body = '--' . $boundary . "\r\n"
            . "Content-Type: text/plain; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($text));
        foreach ($attachments as $file) {
            $mime = function_exists('mime_content_type') ? (mime_content_type($file['path']) ?: 'application/octet-stream') : 'application/octet-stream';
            $ascii = preg_replace('/[^\x20-\x7E]/', '_', $file['name']);
            $body .= '--' . $boundary . "\r\n"
                . 'Content-Type: ' . $mime . '; name="' . $ascii . '"' . "\r\n"
                . "Content-Transfer-Encoding: base64\r\n"
                . 'Content-Disposition: attachment; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($file['name']) . "\r\n\r\n"
                . chunk_split(base64_encode((string) file_get_contents($file['path'])));
        }
        $body .= '--' . $boundary . "--\r\n";
    }
    return implode("\r\n", $headers) . "\r\n\r\n" . $body;
}

/* ---- Backup of requests ---- */

/**
 * Saves the request (text and uploaded files) before anything is sent, so it
 * cannot get lost. Returns the folder name, or '' if it could not be saved.
 */
function backup_request(string $subject, string $text, array $attachments): string
{
    try {
        $root = reviews_dir() . '/requests';
        if (!is_dir($root)) @mkdir($root, 0700, true);

        // Remove backups older than BACKUP_KEEP_DAYS
        $limit = time() - BACKUP_KEEP_DAYS * 86400;
        foreach ((array) @glob($root . '/*', GLOB_ONLYDIR) as $old) {
            if (is_string($old) && @filemtime($old) < $limit) {
                foreach ((array) @glob($old . '/*') as $f) if (is_string($f)) @unlink($f);
                @rmdir($old);
            }
        }

        $name = date('Y-m-d_H-i-s') . '_' . bin2hex(random_bytes(3));
        $dir = $root . '/' . $name;
        if (!@mkdir($dir, 0700)) return '';
        @file_put_contents($dir . '/anfrage.txt', $subject . "\n\n" . $text . "\n");
        foreach ($attachments as $i => $file) {
            @copy($file['path'], $dir . '/' . ($i + 1) . '_' . $file['name']);
        }
        return $name;
    } catch (Throwable $e) {
        return '';
    }
}

/** Deletes a backup after the mail server accepted the request. */
function remove_backup(string $name): void
{
    if ($name === '') return;
    try {
        $dir = reviews_dir() . '/requests/' . $name;
        foreach ((array) @glob($dir . '/*') as $f) if (is_string($f)) @unlink($f);
        @rmdir($dir);
    } catch (Throwable $e) {
        // stays until the cleanup removes it
    }
}
