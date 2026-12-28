<?php

declare(strict_types=1);

namespace BlogSite\ShortLinks;

use BlogSite\Env;
use PDO;

/** Fabrik und Komfortzugriff: wählt den Anbieter (SHORTLINK_PROVIDER=local|http|off) und kürzt Adressen der eigenen Seite. */
final class ShortLinks
{
    public static function provider(PDO $pdo): ?ShortLinkProvider
    {
        $mode = strtolower((string) Env::get('SHORTLINK_PROVIDER', 'local'));
        $base = rtrim((string) Env::get('SHORTLINK_BASE_URL', '') ?: (string) Env::get('APP_URL', ''), '/');
        if ($mode === 'off' || !str_starts_with($base, 'https://')) {
            return null;
        }
        if ($mode === 'http') {
            $key = (string) Env::get('SHORTLINK_API_KEY', '');
            $ep = (string) Env::get('SHORTLINK_ENDPOINT', '');
            return $key !== '' && str_starts_with($ep, 'https://') ? new HttpShortLinks($ep, $key, self::curl(...)) : null;
        }
        return new LocalShortLinks($pdo, $base);
    }

    /** Kurzadresse zu einer Adresse der eigenen Seite; bei jedem Problem die lange Adresse (Kürzen ist nie notwendig). */
    public static function shorten(PDO $pdo, string $url): string
    {
        try {
            $p = self::provider($pdo);
            return $p ? $p->create($url)['short'] : $url;
        } catch (\Throwable) {
            return $url;
        }
    }

    /** @param array<string,string> $headers @return array{0:int,1:string} */
    public static function curl(string $method, string $url, array $headers, ?string $body): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_HTTPHEADER => array_map(static fn($k, $v) => "$k: $v", array_keys($headers), $headers)] + ($body !== null ? [CURLOPT_POSTFIELDS => $body] : []));
        $r = curl_exec($ch);
        $st = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return [$st, is_string($r) ? $r : ''];
    }
}
