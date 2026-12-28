<?php

declare(strict_types=1);

namespace BlogSite;

/**
 * Öffentlicher, read-only MCP-Dispatcher ohne Anmeldung (ADR-PUBLIC-003). Eigenständig und getrennt vom geschützten /mcp.
 * Stateless, nur Allowlist-Tools, nur veröffentlichte Inhalte. Standardmäßig aus (PUBLIC_MCP).
 */
final class PublicMcp
{
    public const VERSIONS = ['2025-06-18', '2025-03-26', '2024-11-05'];
    public const MAX_BODY = 8192;

    public function __construct(private readonly PublicApi $api)
    {
    }

    /** @return array{0:int,1:?array<string,mixed>} */
    public function handle(string $body): array
    {
        if (strlen($body) > self::MAX_BODY) {
            return [413, null];
        }
        $m = json_decode($body, true);
        if (!is_array($m) || array_is_list($m)) {
            return [400, $this->err(null, -32600, 'Ungültige Anfrage (Batches werden nicht unterstützt).')];
        }
        $id = $m['id'] ?? null;
        $method = $m['method'] ?? null;
        if (($m['jsonrpc'] ?? '') !== '2.0' || !is_string($method) || (isset($m['id']) && !is_int($id) && !is_string($id))) {
            return [400, $this->err(null, -32600, 'Ungültige Anfrage.')];
        }
        if (!array_key_exists('id', $m)) {
            return [202, null];
        }
        $p = is_array($m['params'] ?? null) ? $m['params'] : [];
        return [200, match ($method) {
            'initialize' => $this->ok($id, ['protocolVersion' => in_array($p['protocolVersion'] ?? '', self::VERSIONS, true) ? $p['protocolVersion'] : self::VERSIONS[0],
                'capabilities' => ['tools' => ['listChanged' => false]], 'serverInfo' => ['name' => 'blogsite-public', 'version' => '1.0'],
                'instructions' => 'Nur lesender Zugriff auf veröffentlichte Artikel. Quellen und Urheberrecht beachten.']),
            'ping' => $this->ok($id, new \stdClass()),
            'tools/list' => $this->ok($id, ['tools' => $this->tools()]),
            'tools/call' => $this->call($id, $p),
            default => $this->err($id, -32601, 'Methode unbekannt.'),
        }];
    }

    /** @return array<string,mixed> */
    private function ok(mixed $id, mixed $result): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    /** @return array<string,mixed> */
    private function err(mixed $id, int $code, string $msg): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $msg]];
    }

    /** @return list<array<string,mixed>> */
    private function tools(): array
    {
        $ro = ['readOnlyHint' => true, 'destructiveHint' => false, 'openWorldHint' => false];
        $area = ['type' => 'string', 'enum' => array_keys(App::AREAS)];
        $lang = ['type' => 'string', 'enum' => ['de', 'en']];
        $lim = ['type' => 'integer', 'minimum' => 1, 'maximum' => PublicApi::MAX_LIMIT];
        return [
            ['name' => 'list_posts', 'description' => 'Veröffentlichte Artikel auflisten.', 'annotations' => $ro,
                'inputSchema' => ['type' => 'object', 'properties' => ['area' => $area, 'lang' => $lang, 'limit' => $lim, 'offset' => ['type' => 'integer', 'minimum' => 0]], 'additionalProperties' => false]],
            ['name' => 'search_posts', 'description' => 'Veröffentlichte Artikel nach Titel/Zusammenfassung durchsuchen.', 'annotations' => $ro,
                'inputSchema' => ['type' => 'object', 'properties' => ['q' => ['type' => 'string', 'maxLength' => 100], 'area' => $area, 'lang' => $lang, 'limit' => $lim], 'required' => ['q'], 'additionalProperties' => false]],
            ['name' => 'get_post', 'description' => 'Einen veröffentlichten Artikel als Text lesen.', 'annotations' => $ro,
                'inputSchema' => ['type' => 'object', 'properties' => ['area' => $area, 'slug' => ['type' => 'string', 'maxLength' => 120], 'lang' => $lang], 'required' => ['area', 'slug'], 'additionalProperties' => false]],
            ['name' => 'list_tags', 'description' => 'Kategorien mit Anzahl.', 'annotations' => $ro, 'inputSchema' => ['type' => 'object', 'properties' => new \stdClass(), 'additionalProperties' => false]],
            ['name' => 'get_site_info', 'description' => 'Grunddaten, Bereiche und Feeds.', 'annotations' => $ro, 'inputSchema' => ['type' => 'object', 'properties' => new \stdClass(), 'additionalProperties' => false]],
        ];
    }

    private static function s(mixed $v): string
    {
        return is_string($v) ? $v : '';
    }

    /** @param array<string,mixed> $p @return array<string,mixed> */
    private function call(mixed $id, array $p): array
    {
        $name = self::s($p['name'] ?? '');
        $a = is_array($p['arguments'] ?? null) ? $p['arguments'] : [];
        $out = match ($name) {
            'list_posts' => $this->api->posts(self::s($a['area'] ?? ''), self::s($a['lang'] ?? ''), '', (int) ($a['limit'] ?? 20), (int) ($a['offset'] ?? 0)),
            'search_posts' => $this->api->posts(self::s($a['area'] ?? ''), self::s($a['lang'] ?? ''), self::s($a['q'] ?? ''), (int) ($a['limit'] ?? 20), 0),
            'get_post' => $this->api->post(self::s($a['area'] ?? ''), self::s($a['slug'] ?? ''), self::s($a['lang'] ?? '')),
            'list_tags' => ['tags' => $this->api->tags()],
            'get_site_info' => PublicApi::site(),
            default => false,
        };
        if ($out === false) {
            return $this->err($id, -32602, 'Unbekanntes Werkzeug.');
        }
        if ($out === null) {
            return $this->ok($id, ['isError' => true, 'content' => [['type' => 'text', 'text' => 'Nicht gefunden.']]]);
        }
        return $this->ok($id, ['content' => [['type' => 'text', 'text' => (string) json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]], 'structuredContent' => $out, 'isError' => false]);
    }
}
