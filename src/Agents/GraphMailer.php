<?php
declare(strict_types=1);

namespace BlogSite\Agents;

use BlogSite\Auth\AppTokenProvider;

/**
 * Versand über Microsoft Graph (`/users/{Postfach}/sendMail`) mit Anwendungsberechtigung Mail.Send, d. h. die App sendet im Namen eines
 * Postfachs (Impersonation, z. B. eines freigegebenen Postfachs). WICHTIG: Mail.Send (Application) gilt tenantweit; sie MUSS per Exchange
 * Application Access Policy auf genau dieses Postfach beschränkt werden, sonst könnte die App als beliebiges Postfach senden.
 * Es wird nichts im Gesendet-Ordner gespeichert und nichts außer Betreff/Text/Empfängern übertragen.
 */
final class GraphMailer implements Mailer
{
    /** @param \Closure(string,string,string):int $post (url, bearer, json) → HTTP-Status */
    public function __construct(private readonly AppTokenProvider $tokens, private readonly \Closure $post, private readonly string $base = 'https://graph.microsoft.com/v1.0')
    {
    }

    public function send(array $to, string $from, string $subject, string $body): bool
    {
        $ok = static fn(string $v): bool => !preg_match('/[\r\n\x00,<>]/', $v) && filter_var($v, FILTER_VALIDATE_EMAIL) !== false;
        if (!$to || !$ok($from) || count(array_filter($to, $ok)) !== count($to) || preg_match('/[\r\n\x00]/', $subject)) {
            return false;
        }
        try {
            $json = json_encode([
                'message' => ['subject' => $subject, 'body' => ['contentType' => 'Text', 'content' => $body], 'toRecipients' => array_map(static fn($a) => ['emailAddress' => ['address' => $a]], $to)],
                'saveToSentItems' => false,
            ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $status = ($this->post)($this->base . '/users/' . rawurlencode($from) . '/sendMail', $this->tokens->token('https://graph.microsoft.com/.default'), $json);
            return $status === 202;
        } catch (\Throwable $e) {
            error_log('BlogSite graph mail failed: ' . $e::class);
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
        curl_exec($ch);
        return (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    }
}
