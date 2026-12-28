<?php
declare(strict_types=1);

namespace BlogSite\Agents;

use BlogSite\Auth\TokenSource;

/**
 * Versand über Microsoft Graph (`/users/{Postfach}/sendMail`) mit Anwendungsberechtigung Mail.Send, d. h. die App sendet im Namen eines
 * Postfachs (Impersonation, z. B. eines freigegebenen Postfachs). WICHTIG: Mail.Send (Application) gilt tenantweit; sie MUSS per Exchange
 * Application Access Policy auf genau dieses Postfach beschränkt werden, sonst könnte die App als beliebiges Postfach senden.
 * Es wird nichts im Gesendet-Ordner gespeichert und nichts außer Betreff/Text/Empfängern übertragen.
 */
final class GraphMailer implements HtmlMailer
{
    /** Letzter Fehler zur Diagnose (Stufe, HTTP-Status, Graph-/Entra-Fehlercode) – nie Token, Zertifikate oder Inhalte. */
    private ?string $lastError = null;
    private static ?string $lastGraphCode = null;

    /** @param \Closure(string,string,string):int $post (url, bearer, json) → HTTP-Status */
    public function __construct(private readonly TokenSource $tokens, private readonly \Closure $post, private readonly string $base = 'https://graph.microsoft.com/v1.0', private readonly bool $asSignedInUser = false)
    {
    }

    public function lastError(): ?string
    {
        return $this->lastError;
    }

    public function send(array $to, string $from, string $subject, string $body): bool
    {
        return $this->deliver($to, $from, $subject, $body, false);
    }

    /** Graph kennt keine Textalternative: gesendet wird die HTML-Fassung. */
    public function sendHtml(array $to, string $from, string $subject, string $text, string $html): bool
    {
        return $this->deliver($to, $from, $subject, $html, true);
    }

    private function deliver(array $to, string $from, string $subject, string $body, bool $html): bool
    {
        $this->lastError = null;
        $ok = static fn(string $v): bool => !preg_match('/[\r\n\x00,<>]/', $v) && filter_var($v, FILTER_VALIDATE_EMAIL) !== false;
        if (!$to || !$ok($from) || count(array_filter($to, $ok)) !== count($to) || preg_match('/[\r\n\x00]/', $subject)) {
            $this->lastError = 'Absender oder Empfänger ungültig';
            return false;
        }
        try {
            $json = json_encode([
                'message' => ['subject' => $subject, 'body' => ['contentType' => $html ? 'HTML' : 'Text', 'content' => $body], 'toRecipients' => array_map(static fn($a) => ['emailAddress' => ['address' => $a]], $to)],
                'saveToSentItems' => false,
            ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $token = $this->tokens->token($this->asSignedInUser ? 'https://graph.microsoft.com/Mail.Send' : 'https://graph.microsoft.com/.default');
            self::$lastGraphCode = null;
            $status = ($this->post)($this->base . ($this->asSignedInUser ? '/me' : '/users/' . rawurlencode($from)) . '/sendMail', $token, $json);
            if ($status !== 202) {
                $this->lastError = 'Graph sendMail: HTTP ' . $status . (self::$lastGraphCode ? ' (' . self::$lastGraphCode . ')' : '');
            }
            return $status === 202;
        } catch (\Throwable $e) {
            error_log('BlogSite graph mail failed: ' . $e::class);
            $this->lastError = ($e instanceof \BlogSite\Auth\OidcException ? 'Token von Entra: ' . $e->getMessage() : 'Interner Fehler: ' . $e::class)
                . ($e instanceof \Error || $e instanceof \ErrorException ? ' – ' . preg_replace('/[^\x20-\x7e]/', '?', mb_substr($e->getMessage(), 0, 100)) : '');
            return false;
        }
    }

    /** Echter HTTPS-Aufruf, nur zu graph.microsoft.com, ohne Weiterleitungen. */
    public static function curlPost(string $url, string $bearer, string $json): int
    {
        $p = parse_url($url);
        if (($p['scheme'] ?? '') !== 'https' || ($p['host'] ?? '') !== 'graph.microsoft.com') {
            throw new \RuntimeException('Ziel nicht erlaubt');
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $json, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 15, CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $bearer, 'Content-Type: application/json']]);
        $out = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if ($code >= 400 && is_string($out)) {
            $c = json_decode($out, true)['error']['code'] ?? null;
            self::$lastGraphCode = is_string($c) && preg_match('/^[A-Za-z0-9_.-]{1,60}$/', $c) ? $c : null;
        } elseif ($out === false) {
            self::$lastGraphCode = 'curl: ' . preg_replace('/[^\x20-\x7e]/', '?', mb_substr(curl_error($ch), 0, 80));
        }
        return $code;
    }
}
