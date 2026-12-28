<?php
declare(strict_types=1);

namespace BlogSite\Agents;

/**
 * Einheitliche, schlichte HTML-Mail (Tabellenlayout, Inline-Styles, kein Nachladen von Bildern oder Schriften, keine Tracking-Pixel)
 * mit Kerndaten, optionaler Detailtabelle und einem Button. Liefert immer auch die Textfassung.
 */
final class MailTemplate
{
    /**
     * @param list<array{0:string,1:string}> $details Bezeichnung/Wert
     * @param array{0:string,1:string}|null $button Beschriftung, https-Adresse
     * @param array{0:string,1:string}|null $small kleiner Button im Fuß (z. B. Abmelden), Beschriftung und https-Adresse
     * @return array{text:string,html:string}
     */
    public static function render(string $title, string $intro, array $details = [], ?array $button = null, string $footer = '', string $brand = 'BlogSite', ?array $small = null): array
    {
        $e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        if ($button !== null && !preg_match('#^https://[^\s<>"\']+$#', $button[1])) {
            $button = null;
        }
        if ($small !== null && !preg_match('#^https://[^\s<>"\']+$#', $small[1])) {
            $small = null;
        }
        $rows = '';
        foreach ($details as [$k, $v]) {
            $rows .= '<tr><td style="padding:6px 12px 6px 0;color:#5b6472;font-size:14px;vertical-align:top">' . $e($k) . '</td><td style="padding:6px 0;font-size:14px;color:#1b2430;font-weight:600">' . $e($v) . '</td></tr>';
        }
        $btn = $button ? '<p style="margin:24px 0 8px"><a href="' . $e($button[1]) . '" style="display:inline-block;background:#1d4ed8;color:#ffffff;text-decoration:none;font-weight:600;font-size:16px;padding:12px 22px;border-radius:8px">' . $e($button[0]) . '</a></p>'
            . '<p style="margin:0 0 8px;font-size:12px;color:#5b6472">Funktioniert der Button nicht? Adresse kopieren: ' . $e($button[1]) . '</p>' : '';
        $html = '<!DOCTYPE html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . $e($title) . '</title></head>'
            . '<body style="margin:0;padding:0;background:#f3f5f8;font-family:-apple-system,Segoe UI,Roboto,Helvetica,Arial,sans-serif">'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f3f5f8"><tr><td align="center" style="padding:24px 12px">'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;background:#ffffff;border-radius:12px;border:1px solid #e1e5ea">'
            . '<tr><td style="padding:14px 28px;border-bottom:1px solid #e1e5ea;font-size:13px;font-weight:700;letter-spacing:.04em;color:#1d4ed8">' . $e($brand) . '</td></tr>'
            . '<tr><td style="padding:24px 28px"><h1 style="margin:0 0 12px;font-size:20px;line-height:1.3;color:#1b2430">' . $e($title) . '</h1>'
            . '<p style="margin:0 0 16px;font-size:15px;line-height:1.5;color:#1b2430">' . nl2br($e($intro)) . '</p>'
            . ($rows !== '' ? '<table role="presentation" cellpadding="0" cellspacing="0" style="margin:0 0 8px;border-top:1px solid #e1e5ea;border-bottom:1px solid #e1e5ea;width:100%">' . $rows . '</table>' : '')
            . $btn . '</td></tr>'
            . ($footer !== '' || $small ? '<tr><td style="padding:14px 28px;border-top:1px solid #e1e5ea;font-size:12px;line-height:1.5;color:#5b6472">' . nl2br($e($footer)) . ($small ? '<p style="margin:10px 0 0"><a href="' . $e($small[1]) . '" style="display:inline-block;border:1px solid #9aa4b2;color:#1b2430;text-decoration:none;font-size:13px;padding:6px 12px;border-radius:6px">' . $e($small[0]) . '</a></p>' : '') . '</td></tr>' : '')
            . '</table></td></tr></table></body></html>';
        $text = $title . "\n\n" . $intro . "\n";
        foreach ($details as [$k, $v]) {
            $text .= "\n" . $k . ': ' . $v;
        }
        if ($button) {
            $text .= "\n\n" . $button[0] . ': ' . $button[1];
        }
        if ($footer !== '' || $small) {
            $text .= "\n\n-- \n" . $footer . ($small ? ($footer !== '' ? "\n" : '') . $small[0] . ': ' . $small[1] : '');
        }
        return ['text' => $text . "\n", 'html' => $html];
    }
}
