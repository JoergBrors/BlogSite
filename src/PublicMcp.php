<?php

declare(strict_types=1);

namespace BlogSite;

use BlogSite\Content\ArticleContentService;

/**
 * Öffentlicher, read-only MCP-Dispatcher ohne Anmeldung (ADR-PUBLIC-003). Eigenständig und getrennt vom geschützten /mcp.
 * Stateless, nur Allowlist-Tools, nur veröffentlichte Inhalte. Standardmäßig aus (PUBLIC_MCP).
 */
final class PublicMcp
{
    public const VERSIONS = ['2025-06-18', '2025-03-26', '2024-11-05'];
    public const MAX_BODY = 8192;

    public const TOOL_NAMES = ['list_posts', 'search_posts', 'get_post', 'list_tags', 'get_site_info', 'list_catalogs', 'search_catalog_items', 'get_catalog_item', 'article_get_content', 'article_get_outline', 'article_get_section', 'article_get_sources', 'article_get_media', 'article_get_version'];

    /** @var list<string> */
    private array $allowTools;
    /** @var list<string> */
    private array $allowAreas;
    private int $maxLimit;

    /**
     * @param array{tools?:string,areas?:string,max_limit?:int|string} $opts Admin-Einschränkungen (leer = alles erlaubt):
     *        tools = erlaubte Werkzeuge, areas = erlaubte Bereiche, max_limit = höchste Trefferzahl je Aufruf
     */
    public function __construct(private readonly PublicApi $api, private readonly ?PublicCatalog $catalog = null, array $opts = [])
    {
        $list = static fn(string $v, array $valid): array => array_values(array_intersect($valid, array_map('trim', explode(',', $v))));
        $t = $list((string) ($opts['tools'] ?? ''), self::TOOL_NAMES);
        $this->allowTools = trim((string) ($opts['tools'] ?? '')) === '' ? self::TOOL_NAMES : $t;
        $a = $list((string) ($opts['areas'] ?? ''), array_keys(App::AREAS));
        $this->allowAreas = trim((string) ($opts['areas'] ?? '')) === '' ? array_keys(App::AREAS) : $a;
        $this->maxLimit = max(1, min((int) ($opts['max_limit'] ?? 0) ?: PublicApi::MAX_LIMIT, PublicApi::MAX_LIMIT));
    }

    private function areasRestricted(): bool
    {
        return count($this->allowAreas) < count(App::AREAS);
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

    /** Veröffentlichte Werkzeuge nach Admin-Einschränkung (Werkzeuge, Bereiche, Höchstmenge). @return list<array<string,mixed>> */
    private function tools(): array
    {
        $out = [];
        foreach ($this->allTools() as $t) {
            if (!in_array($t['name'], $this->allowTools, true)) {
                continue;
            }
            $props = (array) ($t['inputSchema']['properties'] ?? []);
            if (isset($props['limit']) && !str_starts_with((string) $t['name'], 'article_get_')) { // Trefferlimit gilt für Listen, nicht für die Seitengröße (Zeichen) des Artikelabrufs
                $props['limit']['maximum'] = $this->maxLimit;
            }
            if ($this->areasRestricted()) {
                if ($t['name'] === 'list_tags') {
                    continue; // Kategorie-Zähler gelten über alle Bereiche
                }
                if (isset($props['area'])) {
                    $props['area']['enum'] = $this->allowAreas;
                    if ($t['name'] !== 'get_post') {
                        $t['inputSchema']['required'] = array_values(array_unique([...(array) ($t['inputSchema']['required'] ?? []), 'area']));
                    }
                }
            }
            $t['inputSchema']['properties'] = $props ?: new \stdClass();
            $out[] = $t;
        }
        return $out;
    }

    /** @return list<array<string,mixed>> */
    private function allTools(): array
    {
        $ro = ['readOnlyHint' => true, 'destructiveHint' => false, 'openWorldHint' => false];
        $area = ['type' => 'string', 'enum' => array_keys(App::AREAS)];
        $lang = ['type' => 'string', 'enum' => ['de', 'en']];
        $lim = ['type' => 'integer', 'minimum' => 1, 'maximum' => PublicApi::MAX_LIMIT];
        return [
            ['name' => 'list_posts', 'description' => 'Veröffentlichte Artikel auflisten. Mit updated_since (ISO-8601, UTC) und cursor werden nur neue oder geänderte Artikel geliefert; next_cursor setzt fort, withdrawn nennt zurückgenommene Artikel.', 'annotations' => $ro,
                'inputSchema' => ['type' => 'object', 'properties' => ['area' => $area, 'lang' => $lang, 'limit' => $lim, 'offset' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 10000], 'updated_since' => ['type' => 'string', 'maxLength' => 30], 'cursor' => ['type' => 'string', 'maxLength' => 80]], 'additionalProperties' => false]],
            ['name' => 'search_posts', 'description' => 'Veröffentlichte Artikel nach Titel/Zusammenfassung durchsuchen.', 'annotations' => $ro,
                'inputSchema' => ['type' => 'object', 'properties' => ['q' => ['type' => 'string', 'maxLength' => 100], 'area' => $area, 'lang' => $lang, 'limit' => $lim], 'required' => ['q'], 'additionalProperties' => false]],
            ['name' => 'get_post', 'description' => 'Einen veröffentlichten Artikel als Text lesen, mit Quellenliste, Themen, Autor, Version und Änderungszeitpunkt.', 'annotations' => $ro,
                'inputSchema' => ['type' => 'object', 'properties' => ['area' => $area, 'slug' => ['type' => 'string', 'maxLength' => 120], 'lang' => $lang], 'required' => ['area', 'slug'], 'additionalProperties' => false]],
            ['name' => 'list_tags', 'description' => 'Kategorien mit Anzahl.', 'annotations' => $ro, 'inputSchema' => ['type' => 'object', 'properties' => new \stdClass(), 'additionalProperties' => false]],
            ['name' => 'get_site_info', 'description' => 'Grunddaten, Bereiche und Feeds.', 'annotations' => $ro, 'inputSchema' => ['type' => 'object', 'properties' => new \stdClass(), 'additionalProperties' => false]],
            ...$this->contentTools($ro, $area, $lang),
            ...($this->catalog === null ? [] : $this->catalogTools($ro, $lim)),
        ];
    }

    /** Verlustfreier, seitenweiser Artikelabruf (ADR-PUBLIC-013); nur lesend. @param array<string,bool> $ro @param array<string,mixed> $area @param array<string,mixed> $lang @return list<array<string,mixed>> */
    private function contentTools(array $ro, array $area, array $lang): array
    {
        $slug = ['type' => 'string', 'maxLength' => 120];
        $base = ['area' => $area, 'slug' => $slug, 'lang' => $lang];
        $page = ['cursor' => ['type' => 'string', 'maxLength' => 600], 'limit' => ['type' => 'integer', 'minimum' => ArticleContentService::MIN_LIMIT, 'maximum' => ArticleContentService::MAX_LIMIT]];
        $mk = static fn(string $n, string $d, array $p, array $req = ['area', 'slug']): array => ['name' => $n, 'description' => $d, 'annotations' => $ro, 'inputSchema' => ['type' => 'object', 'properties' => $p, 'required' => $req, 'additionalProperties' => false]];
        return [
            $mk('article_get_content', 'Vollständiger Artikelinhalt seitenweise (format markdown|text|html, Standard markdown). Maß sind Unicode-Codepoints; contentHash (SHA-256 der vollständigen UTF-8-Darstellung) und nextCursor erlauben verlustfreie Rekonstruktion. Cursor sind an Artikel, Version und Format gebunden.', $base + ['format' => ['type' => 'string', 'enum' => ArticleContentService::FORMATS]] + $page),
            $mk('article_get_outline', 'Inhaltsverzeichnis mit stabilen Abschnittskennungen, Codepoint-Bereichen, Längen und Abschnitts-Hashes (spart Token: danach gezielt article_get_section).', $base),
            $mk('article_get_section', 'Einen Markdown-Abschnitt samt Unterabschnitten abrufen (id aus article_get_outline); liefert sectionHash, bei langen Abschnitten mit nextCursor.', $base + ['id' => ['type' => 'string', 'maxLength' => 80]] + $page, ['area', 'slug', 'id']),
            $mk('article_get_sources', 'Strukturierte öffentliche Quellen (Titel, Adresse) eines Artikels.', $base),
            $mk('article_get_media', 'Öffentliche Medien der aktuellen Fassung mit Alternativtext, Urheber und Lizenz (ohne Binärdaten).', $base),
            $mk('article_get_version', 'Aktuelle veröffentlichte Version, Änderungsdatum, formatspezifische Hashes und Größen ohne Inhalt: damit prüfen Agenten, ob sich ein Artikel geändert hat, bevor sie ihn erneut laden.', $base),
        ];
    }

    /** @param array<string,bool> $ro @param array<string,mixed> $lim @return list<array<string,mixed>> */
    private function catalogTools(array $ro, array $lim): array
    {
        $key = ['type' => 'string', 'maxLength' => 60];
        return [
            ['name' => 'list_catalogs', 'description' => 'Öffentliche Catalogs mit Anzahl und Stand auflisten (nur Ergebnisse, keine Quellen oder Verfahren).', 'annotations' => $ro, 'inputSchema' => ['type' => 'object', 'properties' => new \stdClass(), 'additionalProperties' => false]],
            ['name' => 'search_catalog_items', 'description' => 'Einträge eines öffentlichen Catalogs lesen/durchsuchen (Titel, Zusammenfassung, Link zur Meldung, Hersteller, Produkte, Kennungen). Mit updated_since und cursor inkrementell abrufbar.', 'annotations' => $ro,
                'inputSchema' => ['type' => 'object', 'properties' => ['catalog' => $key, 'q' => ['type' => 'string', 'maxLength' => 100], 'classification' => ['type' => 'string', 'maxLength' => 40], 'updated_since' => ['type' => 'string', 'maxLength' => 30], 'cursor' => ['type' => 'string', 'maxLength' => 80], 'limit' => $lim], 'required' => ['catalog'], 'additionalProperties' => false]],
            ['name' => 'get_catalog_item', 'description' => 'Einen Eintrag eines öffentlichen Catalogs lesen.', 'annotations' => $ro,
                'inputSchema' => ['type' => 'object', 'properties' => ['catalog' => $key, 'id' => ['type' => 'integer', 'minimum' => 1]], 'required' => ['catalog', 'id'], 'additionalProperties' => false]],
        ];
    }

    /**
     * Prüft Argumente streng gegen das veröffentlichte inputSchema (Typen, enum, Längen, Grenzen, Pflichtfelder, keine unbekannten Felder).
     * @param array<string,mixed> $args @param array<string,mixed> $schema @return ?string Fehlermeldung oder null
     */
    private static function violation(array $args, array $schema): ?string
    {
        $props = (array) ($schema['properties'] ?? []);
        foreach ($args as $k => $v) {
            if (!is_string($k) || !array_key_exists($k, $props)) {
                return 'Unbekanntes Argument.';
            }
            $d = $props[$k];
            $type = $d['type'] ?? '';
            if ($type === 'string' && !is_string($v) || $type === 'integer' && !is_int($v)) {
                return 'Argument „' . $k . '“ hat den falschen Typ.';
            }
            if (isset($d['enum']) && !in_array($v, $d['enum'], true)) {
                return 'Argument „' . $k . '“ hat keinen erlaubten Wert.';
            }
            if ($type === 'string' && isset($d['maxLength']) && mb_strlen($v) > (int) $d['maxLength']) {
                return 'Argument „' . $k . '“ ist zu lang.';
            }
            if ($type === 'integer' && (isset($d['minimum']) && $v < $d['minimum'] || isset($d['maximum']) && $v > $d['maximum'])) {
                return 'Argument „' . $k . '“ liegt außerhalb des erlaubten Bereichs.';
            }
        }
        foreach ((array) ($schema['required'] ?? []) as $r) {
            if (!array_key_exists($r, $args)) {
                return 'Pflichtargument „' . $r . '“ fehlt.';
            }
        }
        return null;
    }

    private static function s(mixed $v): string
    {
        return is_string($v) ? $v : '';
    }

    /** @param array<string,mixed> $p @return array<string,mixed> */
    /** @param array<string,mixed> $a @return array<string,mixed>|null */
    private function contentCall(string $name, array $a): ?array
    {
        $kind = App::AREAS[self::s($a['area'] ?? '')] ?? '';
        $svc = $this->api->content();
        $r = $kind === '' ? null : $svc->resolve($kind, self::s($a['slug'] ?? ''), self::s($a['lang'] ?? ''));
        if ($r === null) {
            return null; // nicht vorhanden, nicht veröffentlicht oder zurückgezogen – auch bei Cursor-Fortsetzung
        }
        try {
            return match ($name) {
                'article_get_content' => $svc->content($r, self::s($a['format'] ?? 'markdown'), self::s($a['cursor'] ?? ''), (int) ($a['limit'] ?? ArticleContentService::DEFAULT_LIMIT)),
                'article_get_section' => $svc->content($r, 'markdown', self::s($a['cursor'] ?? ''), (int) ($a['limit'] ?? ArticleContentService::DEFAULT_LIMIT), self::s($a['id'] ?? '')),
                'article_get_outline' => $svc->outline($r),
                'article_get_sources' => ['slug' => $r['slug'], 'sources' => $svc->sources($r)],
                'article_get_media' => ['slug' => $r['slug'], 'media' => $svc->media($r)],
                default => $svc->version($r),
            };
        } catch (\InvalidArgumentException $e) {
            return ['error' => $e->getMessage(), 'hint' => $e->getMessage() === 'cursor_stale' ? 'Der Artikel hat sich geändert; ohne Cursor neu beginnen.' : 'Ungültige Angabe.'];
        }
    }

    private function call(mixed $id, array $p): array
    {
        $name = self::s($p['name'] ?? '');
        $a = is_array($p['arguments'] ?? null) ? $p['arguments'] : [];
        foreach ($this->tools() as $t) {
            if ($t['name'] === $name) {
                $bad = self::violation($a, (array) $t['inputSchema']);
                if ($bad !== null) {
                    return $this->err($id, -32602, 'invalid_argument: ' . $bad);
                }
            }
        }
        if (!in_array($name, array_column($this->tools(), 'name'), true)) {
            return $this->err($id, -32602, 'Unbekanntes Werkzeug.');
        }
        $out = match ($name) {
            'list_posts' => $this->api->posts(self::s($a['area'] ?? ''), self::s($a['lang'] ?? ''), '', (int) ($a['limit'] ?? 20), (int) ($a['offset'] ?? 0), self::s($a['updated_since'] ?? ''), self::s($a['cursor'] ?? '')),
            'search_posts' => $this->api->posts(self::s($a['area'] ?? ''), self::s($a['lang'] ?? ''), self::s($a['q'] ?? ''), (int) ($a['limit'] ?? 20), 0),
            'get_post' => $this->api->post(self::s($a['area'] ?? ''), self::s($a['slug'] ?? ''), self::s($a['lang'] ?? '')),
            'list_tags' => ['tags' => $this->api->tags()],
            'list_catalogs' => $this->catalog === null ? false : ['catalogs' => $this->catalog->catalogs()],
            'search_catalog_items' => $this->catalog === null ? false : $this->catalog->items(self::s($a['catalog'] ?? ''), self::s($a['q'] ?? ''), self::s($a['classification'] ?? ''), self::s($a['updated_since'] ?? ''), self::s($a['cursor'] ?? ''), (int) ($a['limit'] ?? 20)),
            'get_catalog_item' => $this->catalog === null ? false : $this->catalog->get(self::s($a['catalog'] ?? ''), (int) ($a['id'] ?? 0)),
            'get_site_info' => PublicApi::site(),
            'article_get_content', 'article_get_outline', 'article_get_section', 'article_get_sources', 'article_get_media', 'article_get_version' => $this->contentCall($name, $a),
            default => false,
        };
        if ($out === false) {
            return $this->err($id, -32602, 'Unbekanntes Werkzeug.');
        }
        if ($out === null) {
            return $this->ok($id, ['isError' => true, 'content' => [['type' => 'text', 'text' => 'Nicht gefunden.']]]);
        }
        return $this->ok($id, ['content' => [['type' => 'text', 'text' => (string) json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]], 'structuredContent' => $out, 'isError' => isset($out['error']) && is_string($out['error']) && in_array($out['error'], ['cursor_invalid', 'cursor_stale', 'bad_format', 'section_not_found'], true)]);
    }
}
