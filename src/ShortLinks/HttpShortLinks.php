<?php

declare(strict_types=1);

namespace BlogSite\ShortLinks;

/** Spricht die Kurz-URL-API (docs/API-SHORTLINKS.md) eines anderen Dienstes: derselbe Vertrag wie die eigene API. Austausch per SHORTLINK_PROVIDER=http. */
final class HttpShortLinks implements ShortLinkProvider
{
    /** @param \Closure(string,string,array<string,string>,?string):array{0:int,1:string} $http (Methode, URL, Header, Body) → [Status, Antwort] */
    public function __construct(private readonly string $endpoint, private readonly string $apiKey, private readonly \Closure $http)
    {
        if (!str_starts_with($endpoint, 'https://')) {
            throw new \InvalidArgumentException('Endpunkt muss https sein.');
        }
    }

    public function create(string $url, array $opts = []): array
    {
        [$st, $body] = ($this->http)('POST', rtrim($this->endpoint, '/') . '/api/shortlinks', ['Authorization' => 'Bearer ' . $this->apiKey, 'Content-Type' => 'application/json', 'Accept' => 'application/json'], json_encode(['url' => $url] + $opts, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $j = json_decode($body, true);
        if (!in_array($st, [200, 201], true) || !is_array($j) || !isset($j['code'], $j['short'])) {
            throw new \RuntimeException('Kurz-URL-Dienst nicht erreichbar oder lehnt ab (HTTP ' . $st . ').');
        }
        return ['code' => (string) $j['code'], 'short' => (string) $j['short'], 'url' => $url, 'created' => $st === 201];
    }

    public function resolve(string $code): ?string
    {
        return null; // Die Auflösung übernimmt der entfernte Dienst selbst; dieser Server leitet nicht weiter.
    }
}
