<?php
declare(strict_types=1);

namespace BlogSite\Auth;

/** HTTPS-only, feste Zeitlimits, keine Weiterleitungen (SSRF-Schutz, SEC-05). */
final class CurlHttp implements HttpClient
{
    public function __construct(private readonly string $allowedHost = 'login.microsoftonline.com')
    {
    }

    public function get(string $url): string
    {
        return $this->run($url, null);
    }

    public function postForm(string $url, array $form): string
    {
        return $this->run($url, http_build_query($form));
    }

    private function run(string $url, ?string $body): string
    {
        $p = parse_url($url);
        if (($p['scheme'] ?? '') !== 'https' || ($p['host'] ?? '') !== $this->allowedHost) {
            throw new OidcException('Ziel nicht erlaubt');
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $out = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if ($out === false || $code >= 400) {
            // Diagnose ohne Geheimnisse: HTTP-Status, Entra-Fehlername und AADSTS-Nummer (keine Beschreibung, keine Tokens)
            $j = is_string($out) ? json_decode($out, true) : null;
            $err = is_array($j) && is_string($j['error'] ?? null) && preg_match('/^[a-z_]{1,40}$/', $j['error']) ? $j['error'] : null;
            $aadsts = is_array($j) && is_string($j['error_description'] ?? null) && preg_match('/AADSTS\d{3,7}/', $j['error_description'], $m) ? $m[0] : null;
            throw new OidcException('Identity Provider nicht erreichbar oder lehnt ab (' . ($out === false ? 'keine Verbindung: ' . preg_replace('/[^\x20-\x7e]/', '?', mb_substr(curl_error($ch), 0, 80)) : 'HTTP ' . $code) . ($err ? ', ' . $err : '') . ($aadsts ? ', ' . $aadsts : '') . ')');
        }
        return (string) $out;
    }
}
