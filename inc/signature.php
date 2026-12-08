<?php
/* ==========================================================================
   PRINT LAB Trier: HTML version of the customer confirmation e-mail with the
   shop signature (logo, contact data, tagline). Used by anfrage.php. Not
   reachable on its own (blocked in .htaccess).

   The plain-text confirmation stays the text part of the same mail, so mail
   programs that show no HTML still get the full message.

   - inc/email/signature.html   the signature (same as in Outlook), with the
                                placeholder {{GREETING}}
   - inc/email/printlab-logo.png  the logo, sent inside the mail (cid), so it
                                shows without "load images" and without
                                depending on the website
   ========================================================================== */

declare(strict_types=1);

/**
 * Builds the HTML part (and inline logo) for a confirmation mail.
 * Returns [] (plain text only) if the signature files are missing.
 *
 * @param string $text the plain-text confirmation, ending with the closing
 *                     lines ("Viele Grüße / Best regards", name, shop, site)
 */
function confirmation_rich(string $text, string $lang): array
{
    $sigFile  = __DIR__ . '/email/signature.html';
    $logoFile = __DIR__ . '/email/printlab-logo.png';
    if (!is_file($sigFile) || !is_file($logoFile)) return [];
    $signature = (string) file_get_contents($sigFile);
    if ($signature === '') return [];

    // The signature has its own greeting: drop the plain-text closing lines
    $body = preg_replace('/\n(?:Viele Grüße|Best regards)\nAyoub\n.*\z/su', '', rtrim($text) . "\n");
    $body = rtrim((string) $body);

    $style = 'font-family:Arial,Helvetica,sans-serif;font-size:14px;line-height:21px;color:#111111;';
    $paragraphs = '';
    foreach (preg_split('/\n{2,}/', $body) as $para) {
        if (trim($para) === '') continue;
        $html = nl2br(htmlspecialchars($para, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), false);
        // Links in the text (for example the withdrawal notice)
        $html = preg_replace('~(https?://[^\s<]+)~', '<a href="$1" style="color:#C22570;">$1</a>', $html);
        $paragraphs .= '<p style="margin:0 0 14px 0;' . $style . '">' . $html . '</p>';
    }

    $greeting = $lang === 'en' ? 'Best regards' : 'Viele Gr&uuml;&szlig;e';
    $signature = str_replace('{{GREETING}}', $greeting, $signature);

    $html = '<!DOCTYPE html><html lang="' . ($lang === 'en' ? 'en' : 'de') . '"><head><meta charset="utf-8"></head><body>'
        . '<table cellpadding="0" cellspacing="0" border="0" width="520" role="presentation" style="width:520px;border-collapse:collapse;">'
        . '<tr><td style="padding:0 0 4px 0;">' . $paragraphs . '</td></tr>'
        . '<tr><td>' . $signature . '</td></tr></table></body></html>';

    return [
        'html'   => $html,
        'images' => [['cid' => 'printlab-logo', 'path' => $logoFile, 'type' => 'image/png', 'name' => 'printlab-logo.png']],
    ];
}
