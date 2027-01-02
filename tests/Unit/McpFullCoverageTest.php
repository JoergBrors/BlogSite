<?php
declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\Mcp\{Jobs, McpServer};
use BlogSite\{ArticleRepository, Db, Env};
use PHPUnit\Framework\TestCase;

/**
 * MCP-Vollabdeckung: ALLE Werkzeuge aus tools/list werden generisch gegen ihr eigenes Schema geprüft (Aufbau, Scope, Freigabe, Pflichtfelder, Typen,
 * Grenzen, Enum, Muster, Zusatzfelder) – diese Prüfungen laufen vor jeder Ausführung und haben keine Nebenwirkung. Zusätzlich werden die lesenden Werkzeuge
 * mit gültigen Eingaben tatsächlich ausgeführt. Schreibende Werkzeuge mit Nebenwirkung werden hier NICHT ausgeführt (siehe Liste `EXECUTED_ELSEWHERE`).
 * Ergebnis zusätzlich nach artifacts/capability-coverage/mcp-full-coverage.json (nicht im Git).
 */
final class McpFullCoverageTest extends TestCase
{
    private \PDO $pdo;
    private \DateTimeImmutable $t;
    private const ALL_SCOPES = ['articles:read', 'drafts:write', 'catalog:admin', 'engineering:propose', 'catalog:review', 'enrichment:propose', 'adapter:test'];

    /** Schreibende Werkzeuge: gültige Ausführung in eigenen, benannten Tests (Testdatenbank) bzw. nicht lokal ausführbar. */
    private const EXECUTED_ELSEWHERE = [
        'article_create_draft' => 'McpPlatformTest/McpTest (Entwurfs-Workflow, Aufträge)', 'article_request_revision' => 'McpPlatformTest', 'article_request_review' => 'McpPlatformTest', 'job_cancel' => 'McpPlatformTest',
        'media_upload' => 'McpMediaTest', 'media_upload_file' => 'McpMediaTest', 'media_select' => 'McpMediaTest', 'media_probe_widget' => 'McpMediaTest', 'media_upload_widget' => 'McpMediaTest',
        'media_list' => 'McpMediaTest', 
        'enrichment_propose_profile' => 'MasterProfileWorkflowTest', 'catalog_propose_change' => 'EnrichmentMasterTest', 'catalog_update' => 'CatalogAdminToolsTest', 'catalog_rollback' => 'CatalogAdminToolsTest',
        'catalog_get_enrichments' => 'KnowledgeReadToolsTest', 'catalog_list_documents' => 'KnowledgeReadToolsTest', 'catalog_get_document' => 'KnowledgeReadToolsTest', 'catalog_search_documents' => 'KnowledgeReadToolsTest', 'catalog_get_facts' => 'KnowledgeReadToolsTest', 'catalog_search_facts' => 'KnowledgeReadToolsTest', 'catalog_get_delta' => 'KnowledgeReadToolsTest', 'catalog_get_statistics' => 'KnowledgeReadToolsTest',
        'engineering_evidence' => 'EvidenceTest', 'enrichment_update_profile' => 'CatalogAdminToolsTest', 'enrichment_plan' => 'EnrichmentRunsTest', 'enrichment_request_run' => 'EnrichmentRunsTest', 'enrichment_plan_read' => 'EnrichmentPostActivationTest', 'enrichment_run_propose' => 'EnrichmentPostActivationTest', 'enrichment_run_status' => 'EnrichmentRunsTest', 'enrichment_run_report' => 'EnrichmentRunsTest', 'enrichment_cancel' => 'EnrichmentRunsTest', 'adapter_test' => 'AdapterExecToolsTest', 'adapter_test_suite' => 'AdapterExecToolsTest', 'adapter_test_status' => 'AdapterExecToolsTest', 'adapter_test_report' => 'AdapterExecToolsTest', 'adapter_compare' => 'AdapterExecToolsTest', 'adapter_regression_list' => 'AdapterExecToolsTest', 'engineering_start' => 'EngineeringToolsTest', 'engineering_status' => 'EngineeringToolsTest', 'engineering_list' => 'EngineeringWorkflowTest', 'engineering_adopt' => 'EngineeringWorkflowTest', 'engineering_dispatch' => 'EngineeringWorkflowTest', 'engineering_overview' => 'EngineeringWorkflowTest', 'source_probe' => 'EngineeringToolsTest', 'source_probe_result' => 'EngineeringToolsTest', 'draft_save' => 'EngineeringToolsTest', 'draft_get' => 'EngineeringToolsTest', 'draft_list' => 'EngineeringToolsTest', 'draft_validate' => 'EngineeringToolsTest', 'draft_diff' => 'EngineeringToolsTest', 'draft_submit' => 'EngineeringToolsTest', 'engineering_resume' => 'EngineeringToolsTest', 'engineering_cancel' => 'EngineeringToolsTest', 'quality_report_get' => 'EngineeringToolsTest', 'enrichment_test' => 'CatalogAdminToolsTest (löst Agent-Lauf aus)', 'research_admin_update_component' => 'ResearchAdminToolsTest',
    ];

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $this->pdo = Db::pdo();
            $this->pdo->query('SELECT 1 FROM enrichment_profiles LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank mit Schema.');
        }
        $this->t = new \DateTimeImmutable('2026-12-29 10:00:00', new \DateTimeZone('UTC'));
    }

    private function server(?\Closure $granted = null): McpServer
    {
        return new McpServer(new ArticleRepository($this->pdo), new Jobs($this->pdo, fn() => $this->t), $granted ?? fn() => true, fn() => null, new \BlogSite\Mcp\McpMedia($this->pdo, static fn() => throw new \RuntimeException('kein Netzzugriff im Test')), new \BlogSite\Mcp\ResearchTools($this->pdo, fn() => $this->t));
    }

    /** @param list<string> $scopes @return array<string,mixed> */
    private function rpc(McpServer $s, string $method, array $params, array $scopes = self::ALL_SCOPES): array
    {
        [, $out] = $s->handle(json_encode(['jsonrpc' => '2.0', 'id' => 7, 'method' => $method, 'params' => $params]), ['scopes' => $scopes, 'oid' => 'tst-cov']);
        return $out ?? [];
    }

    /** @return array<string,mixed> */
    private function call(McpServer $s, string $tool, array $args, array $scopes = self::ALL_SCOPES): array
    {
        return $this->rpc($s, 'tools/call', ['name' => $tool, 'arguments' => $args], $scopes);
    }

    private function rejected(array $r): bool
    {
        return isset($r['error']) && (int) $r['error']['code'] === -32602;
    }

    /** Erzeugt für ein Schema-Feld einen Wert des falschen Typs oder außerhalb der Grenzen (null = nicht prüfbar). */
    private function badValue(array $d): mixed
    {
        return match ($d['type']) {
            'string' => 12345,
            'integer' => 'abc',
            'object' => 'kein-objekt',
            default => null,
        };
    }

    public function testListShowsEveryToolWithAWellFormedDefinition(): void
    {
        $cat = McpServer::catalog();
        $this->assertGreaterThanOrEqual(43, count($cat));
        $list = $this->rpc($this->server(), 'tools/list', [])['result']['tools'];
        $this->assertSame(array_keys($cat), array_column($list, 'name'), 'tools/list = Katalog (alle Scopes)');
        foreach ($list as $t) {
            $n = $t['name'];
            $this->assertMatchesRegularExpression('/^[a-z][a-z0-9_]{2,50}$/', $n);
            $this->assertGreaterThan(20, mb_strlen($t['description']), "$n: Beschreibung");
            $this->assertSame('object', $t['inputSchema']['type'], $n);
            $this->assertFalse($t['inputSchema']['additionalProperties'] ?? true, "$n: additionalProperties=false");
            foreach ($t['inputSchema']['required'] ?? [] as $r) {
                $this->assertArrayHasKey($r, $t['inputSchema']['properties'], "$n: Pflichtfeld $r ist beschrieben");
            }
            foreach ($t['inputSchema']['properties'] ?? [] as $p => $d) {
                $this->assertArrayHasKey('type', $d, "$n.$p");
            }
            $this->assertArrayHasKey('readOnlyHint', $t['annotations'], $n);
        }
    }

    public function testListIsFilteredByScopeAndGrant(): void
    {
        $cat = McpServer::catalog();
        $by = static fn(array $names): array => array_values($names);
        foreach (self::ALL_SCOPES as $sc) {
            $want = array_keys(array_filter($cat, static fn($t, $n) => $t[2] === $sc || $t[2] === '*' || in_array($t[2], \BlogSite\Mcp\Profiles::SCOPE_IMPLIES[$sc] ?? [], true) || in_array($sc, \BlogSite\Mcp\Profiles::TOOL_ALT_SCOPES[$n] ?? [], true), ARRAY_FILTER_USE_BOTH)); // Alternativ-Scopes: lesende Adapter-Werkzeuge auch mit engineering:propose // '*': Eigendiagnose für jeden Zugang mit Scope
            $got = array_column($this->rpc($this->server(), 'tools/list', [], [$sc])['result']['tools'], 'name');
            $this->assertSame($by($want), $by($got), "nur Scope $sc");
        }
        $this->assertSame([], $this->rpc($this->server(), 'tools/list', [], [])['result']['tools'], 'ohne Scope nichts');
        $none = $this->rpc($this->server(fn() => false), 'tools/list', [])['result']['tools'];
        $this->assertSame([], $none, 'nicht freigegebene Werkzeuge fehlen in der Liste');
    }

    public function testEveryToolIsDeniedWithoutScopeOrGrantAndUnknownToolFails(): void
    {
        foreach (McpServer::catalog() as $name => $t) {
            $grantors = array_keys(array_filter(\BlogSite\Mcp\Profiles::SCOPE_IMPLIES, static fn($i) => in_array($t[2], $i, true)));
            $others = array_values(array_diff(self::ALL_SCOPES, [$t[2]], $grantors, \BlogSite\Mcp\Profiles::TOOL_ALT_SCOPES[$name] ?? []));
            if ($t[2] !== '*') {
                $this->assertTrue($this->rejected($this->call($this->server(), $name, [], $others)), "$name: fremder Scope");
            }
            $this->assertTrue($this->rejected($this->call($this->server(), $name, [], [])), "$name: kein Scope");
            $this->assertTrue($this->rejected($this->call($this->server(fn() => false), $name, [])), "$name: nicht freigegeben");
        }
        $this->assertTrue($this->rejected($this->call($this->server(), 'gibt_es_nicht', [])));
        $this->assertTrue($this->rejected($this->call($this->server(), '', [])));
    }

    public function testSchemaIsEnforcedForEveryToolBeforeExecution(): void
    {
        $s = $this->server();
        $untyped = [];
        $checks = 0;
        foreach (McpServer::catalog() as $name => $t) {
            $schema = $t[1];
            $this->assertTrue($this->rejected($this->call($s, $name, ['__unbekannt' => 1])), "$name: Zusatzfeld"); $checks++;
            foreach ($schema['required'] ?? [] as $req) {
                $args = $this->minimalArgs($schema, $req);
                $this->assertTrue($this->rejected($this->call($s, $name, $args)), "$name: Pflichtfeld $req fehlt"); $checks++;
            }
            foreach ($schema['properties'] ?? [] as $p => $d) {
                $bad = $this->badValue($d);
                if ($bad === null) {
                    $untyped[] = "$name.$p ({$d['type']})";
                    continue;
                }
                $this->assertTrue($this->rejected($this->call($s, $name, [$p => $bad] + $this->minimalArgs($schema, $p))), "$name.$p: falscher Typ"); $checks++;
                if ($d['type'] === 'string') {
                    if (isset($d['maxLength'])) {
                        $this->assertTrue($this->rejected($this->call($s, $name, [$p => str_repeat('a', $d['maxLength'] + 1)] + $this->minimalArgs($schema, $p))), "$name.$p: zu lang"); $checks++;
                    }
                    if (isset($d['enum'])) {
                        $this->assertTrue($this->rejected($this->call($s, $name, [$p => 'kein-enum-wert'] + $this->minimalArgs($schema, $p))), "$name.$p: Enum"); $checks++;
                    }
                    if (isset($d['pattern'])) {
                        $this->assertTrue($this->rejected($this->call($s, $name, [$p => "\n!!"] + $this->minimalArgs($schema, $p))), "$name.$p: Muster"); $checks++;
                    }
                }
                if ($d['type'] === 'integer') {
                    foreach (['minimum' => -1, 'maximum' => 1] as $k => $delta) {
                        if (isset($d[$k])) {
                            $this->assertTrue($this->rejected($this->call($s, $name, [$p => $d[$k] + $delta] + $this->minimalArgs($schema, $p))), "$name.$p: $k"); $checks++;
                        }
                    }
                }
            }
        }
        $this->assertGreaterThan(300, $checks);
        // Bekannte Grenze: Felder vom Typ boolean/array prüft die schlanke Schema-Validierung nicht; die Werkzeuge müssen sie selbst absichern.
        file_put_contents($this->out('mcp-untyped-properties.txt'), implode("\n", $untyped) . "\n");
        $this->assertLessThanOrEqual(12, count($untyped), 'unvalidierte Felder: ' . implode(', ', $untyped));
    }

    /** @return array<string,mixed> gültig aussehende Pflichtfelder außer $skip (für isolierte Negativtests) */
    private function minimalArgs(array $schema, string $skip): array
    {
        $o = [];
        foreach ($schema['required'] ?? [] as $r) {
            if ($r === $skip) {
                continue;
            }
            $d = $schema['properties'][$r];
            $o[$r] = match ($d['type']) {
                'string' => isset($d['enum']) ? $d['enum'][0] : (isset($d['pattern']) ? $this->sample($d['pattern']) : str_repeat('a', max(3, $d['minLength'] ?? 3))),
                'integer' => max(1, (int) ($d['minimum'] ?? 1)),
                'object' => ['x' => 1],
                default => [],
            };
        }
        return $o;
    }

    private function sample(string $pattern): string
    {
        foreach (['abc-def', 'a.b-c', 'ABCDEFGHJKMNPQRSTVWXYZ0123', 'CVE-2026-1234', '1', 'de'] as $c) {
            if (@preg_match('/' . $pattern . '/', $c) === 1) {
                return $c;
            }
        }
        return 'a';
    }

    public function testReadToolsExecuteWithValidInputAndNeverCrash(): void
    {
        $s = $this->server();
        $valid = [
            'article_search' => ['query' => 'Sicherheit'], 'article_get_public' => ['slug' => 'gibt-es-nicht-xyz'], 'article_get_content' => ['slug' => 'gibt-es-nicht-xyz'], 'article_get_outline' => ['slug' => 'gibt-es-nicht-xyz'], 'article_get_section' => ['slug' => 'gibt-es-nicht-xyz', 'id' => 'x'], 'article_get_sources' => ['slug' => 'gibt-es-nicht-xyz'], 'article_get_media' => ['slug' => 'gibt-es-nicht-xyz'], 'article_get_version' => ['slug' => 'gibt-es-nicht-xyz'], 'article_list_topics' => [], 'article_list_categories' => [],
            'job_get_status' => ['jobId' => '01ARZ3NDEKTSV4RRFFQ69G5FAV'], 'job_get_result' => ['jobId' => '01ARZ3NDEKTSV4RRFFQ69G5FAV'],
            'research_list_components' => [], 'research_get_knowledge' => ['component' => 'gibt-es-nicht'], 'knowledge_get_item' => ['recordId' => 999999999], 'knowledge_search_documents' => ['query' => 'keycloak'], 'catalog_capabilities' => ['detail' => 'summary'], 'adapter_list' => [], 'adapter_get' => ['adapterId' => 'http.transport'], 'adapter_health' => [], 'adapter_runtime_info' => [], 'mcp_diagnose' => [], 'knowledge_get_document' => ['url' => 'https://example.invalid/gibt-es-nicht'],
            'enrichment_list_profiles' => [], 'enrichment_get_profile' => ['id' => 'article-reader'], 'catalog_list' => [], 'catalog_get' => ['key' => 'gibt-es-nicht-xyz'],
            'catalog_validate' => ['json' => '{"schemaVersion":2}'], 'catalog_diff' => ['key' => 'gibt-es-nicht-xyz'], 'catalog_lookup' => ['id' => 'CVE-2026-1234'], 'catalog_search' => ['query' => 'keycloak'],
            'enrichment_rule_propose' => ['key' => 'gibt-es-nicht-xyz', 'baseVersion' => 1, 'ruleId' => 'r', 'action' => 'deactivate', 'reason' => 'Abdeckungstest'], 'enrichment_validate' => ['json' => '{"id":"x"}'], 'enrichment_status' => [], 'research_admin_list_articles' => [], 'research_admin_get_article' => ['slug' => 'gibt-es-nicht-xyz'], 'research_admin_get_component' => ['component' => 'gibt-es-nicht'],
            // Ausführung mit unbekanntem Ziel/ohne Datei: erreicht den Werkzeugcode (fachlicher Fehler), ohne Nebenwirkung und ohne Netz
            'media_probe_file' => ['file' => ['download_url' => 'https://127.0.0.1/x.png', 'file_name' => 'x.png']], 'article_set_cover_image' => ['mediaId' => 999999999, 'slug' => 'gibt-es-nicht-xyz'], 'article_attach_media' => ['mediaId' => 999999999, 'slug' => 'gibt-es-nicht-xyz'],
            'research_request_run' => ['component' => 'gibt-es-nicht'],
        ];
        $exec = [];
        foreach ($valid as $name => $args) {
            $r = $this->call($s, $name, $args, self::ALL_SCOPES + ['oid' => 'x']);
            $this->assertArrayNotHasKey('error', $r, "$name: gültige Eingabe darf nicht als ungültig gelten: " . json_encode($r));
            $this->assertArrayHasKey('structuredContent', $r['result'], $name);
            $exec[$name] = ($r['result']['isError'] ?? false) ? 'fachlicher Fehler (erwartet bei unbekanntem Ziel)' : 'ok';
        }
        foreach (['article_list_topics', 'article_list_categories', 'research_list_components', 'enrichment_list_profiles', 'catalog_list'] as $n) {
            $this->assertSame('ok', $exec[$n], $n);
        }
        // Zusammenfassung der Abdeckung
        $cat = array_keys(McpServer::catalog());
        $uncovered = array_values(array_diff($cat, array_keys($valid), array_keys(self::EXECUTED_ELSEWHERE)));
        $this->assertSame([], $uncovered, 'jedes Werkzeug ist entweder hier ausgeführt oder einem Ausführungstest zugeordnet');
        file_put_contents($this->out('mcp-full-coverage.json'), json_encode(['tools' => count($cat), 'schemaScopeChecked' => count($cat), 'executedHere' => $exec, 'executedElsewhere' => self::EXECUTED_ELSEWHERE], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    }

    public function testElsewhereReferencesPointToExistingTests(): void
    {
        foreach (self::EXECUTED_ELSEWHERE as $tool => $where) {
            $this->assertArrayHasKey($tool, McpServer::catalog(), "$tool existiert");
            $found = false;
            preg_match_all('/([A-Za-z]+Test)/', $where, $m);
            foreach ($m[1] as $test) {
                $f = dirname(__DIR__) . '/Unit/' . $test . '.php';
                $this->assertFileExists($f, "$tool → $test");
                $found = $found || str_contains((string) file_get_contents($f), $tool);
            }
            $this->assertTrue($found, "$tool kommt im genannten Test wirklich vor");
        }
    }

    public function testProtocolEdgeCases(): void
    {
        $s = $this->server();
        $h = fn(string $body) => $s->handle($body, ['scopes' => self::ALL_SCOPES, 'oid' => 'tst-cov']);
        $this->assertSame(400, $h('kein json')[0]);
        $this->assertSame(400, $h('[]')[0], 'Batch/Liste abgelehnt');
        $this->assertSame(400, $h(json_encode(['jsonrpc' => '1.0', 'id' => 1, 'method' => 'ping']))[0]);
        $this->assertSame(400, $h(json_encode(['jsonrpc' => '2.0', 'id' => [1], 'method' => 'ping']))[0]);
        $this->assertSame(202, $h(json_encode(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']))[0], 'Benachrichtigung ohne Antwort');
        $this->assertSame(413, $h(str_repeat('x', McpServer::MAX_BODY + 1))[0]);
        $this->assertSame(-32601, $this->rpc($s, 'gibt/es/nicht', [])['error']['code']);
        $init = $this->rpc($s, 'initialize', ['protocolVersion' => 'unbekannt'])['result'];
        $this->assertNotSame('unbekannt', $init['protocolVersion'], 'unbekannte Version → unterstützte Version');
        $this->assertSame('blogsite', $init['serverInfo']['name']);
        $this->assertArrayHasKey('tools', $init['capabilities']);
        $this->assertSame([], (array) $this->rpc($s, 'ping', [])['result']);
    }

    private function out(string $f): string
    {
        $d = dirname(__DIR__, 2) . '/artifacts/capability-coverage';
        if (!is_dir($d)) {
            mkdir($d, 0775, true);
        }
        return $d . '/' . $f;
    }
}
