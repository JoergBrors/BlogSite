<?php
// MCP-Protokolltest gegen den echten McpServer in test_replay (Keycloak-Szenario): initialize, tools/list, tools/call; Antworten werden validiert und gespeichert.
// Nicht abgedeckt: HTTP-Transport und OAuth (die Authentifizierung wird als $auth-Array eingespeist, wie in den PHPUnit-Protokolltests).
putenv('DB_NAME=test_replay');
require dirname(__DIR__, 2) . '/vendor/autoload.php';
BlogSite\Env::load(dirname(__DIR__, 2) . '/config');
$pdo = BlogSite\Db::pdo();
if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== 'test_replay') { exit("falsche DB\n"); }
$A = dirname(__DIR__, 2) . '/artifacts/blogsite-production-replay/';
@mkdir($A . 'mcp-responses', 0777, true);
$exp = json_decode(file_get_contents($A . 'fixtures/expected-values.json'), true)['keycloak'];
$now = fn() => new DateTimeImmutable('now', new DateTimeZone('UTC'));
$cfg = new BlogSite\Connect\ConfigService($pdo, $now);
$pdo->exec("DELETE FROM workloads WHERE workload_key = 'replay-security-check'");
$pdo->exec("DELETE FROM connect_connections WHERE name = 'replay-rt'");
$pdo->exec("INSERT INTO connect_connections (name, type, status, scopes, created_by, created_at) VALUES ('replay-rt', 'docker', 'active', 'agent.sync,agent.result', 'replay', NOW())");
$conn = (int) $pdo->lastInsertId();
$def = ['name' => 'Security Check (Replay)', 'task' => 'Replay', 'instructions' => 'Replay', 'provider' => 'mock', 'review' => true, 'component' => 'research', 'catalogs' => ['blogsite.security-radar'], 'schedule' => ['kind' => 'manual'], 'research' => ['articleMode' => 'update', 'depth' => 'standard', 'period' => 'since_last', 'mode' => 'adaptive']];
$w = $cfg->saveWorkload('replay-security-check', 'custom', 'Replay', $def, 'replay');
$cfg->assign((int) $w['id'], $conn);
$srv = new BlogSite\Mcp\McpServer(new BlogSite\ArticleRepository($pdo), new BlogSite\Mcp\Jobs($pdo, $now), fn(string $t) => BlogSite\Mcp\McpServer::catalog()[$t][3] || true, fn() => null, null, new BlogSite\Mcp\ResearchTools($pdo, $now));
$reader = ['oid' => 'replay-reader', 'scopes' => ['articles:read'], 'id' => 1];
$noscope = ['oid' => 'replay-none', 'scopes' => [], 'id' => 2];
$n = 0; $checks = [];
$call = function (string $label, array $m, array $auth) use ($srv, $A, &$n) {
    $n++; [$st, $body] = $srv->handle(json_encode(['jsonrpc' => '2.0', 'id' => $n] + $m), $auth);
    file_put_contents($A . 'mcp-responses/' . sprintf('%02d-', $n) . preg_replace('/[^a-z0-9]+/i', '-', $label) . '.json', json_encode(['request' => $m, 'httpStatus' => $st, 'response' => $body], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    return [$st, $body];
};
$tool = function (string $label, string $name, array $args, array $auth = null) use ($call, $reader) {
    [$st, $b] = $call($label, ['method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => $args]], $auth ?? $reader);
    $txt = $b['result']['content'][0]['text'] ?? null;
    return [$st, $b, $txt !== null ? json_decode($txt, true) : null];
};
$chk = function (string $id, bool $ok, string $detail = '') use (&$checks) { $checks[] = ['check' => $id, 'result' => $ok ? 'PASS' : 'FAIL', 'detail' => $detail]; };

[$st, $init] = $call('initialize', ['method' => 'initialize', 'params' => ['protocolVersion' => '2025-03-26']], $reader);
$chk('initialize', $st === 200 && ($init['result']['protocolVersion'] ?? '') === '2025-03-26', "status $st");
[, $tl] = $call('tools-list', ['method' => 'tools/list'], $reader);
$names = array_column($tl['result']['tools'] ?? [], 'name');
foreach (['catalog_list', 'catalog_get', 'enrichment_list_profiles', 'enrichment_get_profile', 'research_list_components', 'research_get_knowledge', 'knowledge_get_item'] as $t) {
    $chk("tools/list enthält $t", in_array($t, $names, true));
}
$chk('tools/list ohne Scope leer', ($call('tools-list-noscope', ['method' => 'tools/list'], $noscope)[1]['result']['tools'] ?? ['x']) === []);
[, , $cl] = $tool('catalog-list', 'catalog_list', []);
$chk('catalog_list enthält security-radar', in_array('blogsite.security-radar', array_column($cl['catalogs'] ?? [], 'key'), true));
[, , $cg] = $tool('catalog-get', 'catalog_get', ['key' => 'blogsite.security-radar']);
$chk('catalog_get liefert 3 Regeln', count($cg['definition']['enrichment']['rules'] ?? $cg['catalog']['definition']['enrichment']['rules'] ?? []) === 3, json_encode(array_keys((array) $cg)));
[, , $pl] = $tool('profiles-list', 'enrichment_list_profiles', []);
$chk('enrichment_list_profiles liefert Profile', count($pl['profiles'] ?? []) > 0, (string) count($pl['profiles'] ?? []));
[, , $rc] = $tool('components', 'research_list_components', []);
$chk('research_list_components enthält Replay-Komponente', in_array('replay-security-check', array_column($rc['components'] ?? [], 'component'), true));

// Wissen für 1/7/30/90 Tage und mehrere Limits; Struktur- und Kürzungsfelder
$found = [];
foreach ([1, 7, 30, 90] as $days) {
    foreach ([1, 15, 30] as $limit) {
        [, , $k] = $tool("knowledge-d$days-l$limit", 'research_get_knowledge', ['component' => 'replay-security-check', 'days' => $days, 'limit' => $limit]);
        $items = $k['items'] ?? [];
        $chk("knowledge d=$days l=$limit: Struktur", isset($k['schemaVersion'], $k['returned'], $k['truncated']) && count($items) <= $limit && $k['returned'] === count($items), 'returned=' . ($k['returned'] ?? '?') . ' truncated=' . json_encode($k['truncated'] ?? null));
        foreach ($items as $it) { foreach (array_keys($exp) as $cve) { if (str_contains(json_encode($it), $cve)) { $found[$cve][] = "d$days/l$limit"; } } }
    }
}
foreach (array_keys($exp) as $cve) { $chk("Keycloak $cve ist über research_get_knowledge auffindbar (max. limit 30)", isset($found[$cve]), isset($found[$cve]) ? implode(',', array_slice($found[$cve], 0, 3)) : 'in keiner Abfrage enthalten'); }

// Detailabruf je Keycloak-CVE über die Record-ID aus der Datenbank
foreach ($exp as $cve => $e) {
    $id = (int) $pdo->query("SELECT id FROM catalog_records WHERE source_id = 'github-keycloak-reviewed' AND (title LIKE '%$cve%' OR attributes LIKE '%$cve%') LIMIT 1")->fetchColumn();
    foreach (['standard', 'full'] as $detail) {
        [, , $it] = $tool("item-$cve-$detail", 'knowledge_get_item', ['recordId' => $id, 'detail' => $detail]);
        $res = array_column($it['item']['knowledge']['results'] ?? [], null, 'rule');
        $r = $res['security-cve-intelligence'] ?? null;
        $chk("knowledge_get_item $cve/$detail: Regel ok mit Aktualität", ($r['status'] ?? '') === 'ok' && !empty($r['lastOkAt']) && ($r['validity'] ?? '') === 'valid');
        $blob = $detail === 'full' ? json_encode($r['data'] ?? []) : json_encode($r['values'] ?? []);
        $cvss = (string) $e['cvss'][0]['score'];
        $chk("$cve/$detail: CVSS $cvss aus NVD", str_contains($blob, '"cvss":"' . $cvss . '"') || str_contains($blob, '"cvss":"' . rtrim($cvss, '.0') . '"'), '');
        $chk("$cve/$detail: EPSS " . $e['epss']['value'], str_contains($blob, '"epss":"' . $e['epss']['value'] . '"'));
        $chk("$cve/$detail: Red-Hat-Schweregrad " . $e['redhatSeverity'], str_contains($blob, '"severity":"' . $e['redhatSeverity'] . '"'));
        $idv = array_map(fn($x) => $x['type'] . ':' . $x['value'], $it['item']['knowledge']['identifiers'] ?? []);
        $chk("$cve/$detail: strukturierte Kennungen (CVE und CWE) mit Herkunftsregel", in_array("cve:$cve", $idv, true) && count(array_filter($idv, fn($x) => str_starts_with($x, 'cwe:'))) === 1 && ($it['item']['knowledge']['identifiers'][0]['rules'][0] ?? '') === 'security-cve-intelligence', implode(',', $idv));
        $chk("$cve/$detail: Referenzen strukturiert vorhanden", count($it['item']['knowledge']['references'] ?? []) > 0, (string) count($it['item']['knowledge']['references'] ?? []));
        $chk("$cve/$detail: Provenance (Quellennamen)", str_contains($blob, 'nvd-detail') && str_contains($blob, 'redhat-cve') && str_contains($blob, 'epss-lookup'));
        $chk("$cve/$detail: fehlgeschlagene Regel sichtbar statt verschwiegen", ($res['security-authority-detail']['status'] ?? '') === 'failed' && !empty($res['security-authority-detail']['lastAttempt']['code']));
    }
}
// Fehlerfälle und Berechtigungen
$chk('unbekannte Komponente -> Fehler', ($tool('err-component', 'research_get_knowledge', ['component' => 'gibt-es-nicht'])[1]['result']['isError'] ?? false) === true);
$chk('knowledge_get_item unbekannte ID -> Fehler', ($tool('err-item', 'knowledge_get_item', ['recordId' => 99999999])[1]['result']['isError'] ?? false) === true);
$chk('ungültiges Argument (limit 999) abgelehnt', ($tool('err-limit', 'research_get_knowledge', ['component' => 'replay-security-check', 'limit' => 999])[1]['result']['isError'] ?? ($tool('err-limit2', 'research_get_knowledge', ['component' => 'replay-security-check', 'limit' => 999])[1]['error'] ?? false)) !== false);
$chk('ohne Scope kein Werkzeugaufruf', ($call('noscope-call', ['method' => 'tools/call', 'params' => ['name' => 'research_get_knowledge', 'arguments' => ['component' => 'replay-security-check']]], $noscope)[1]['error'] ?? null) !== null || (($call('noscope-call2', ['method' => 'tools/call', 'params' => ['name' => 'research_get_knowledge', 'arguments' => ['component' => 'replay-security-check']]], $noscope)[1]['result']['isError'] ?? false) === true));
$pass = count(array_filter($checks, fn($c) => $c['result'] === 'PASS'));
file_put_contents($A . 'mcp-keycloak-checks.json', json_encode(['pass' => $pass, 'fail' => count($checks) - $pass, 'checks' => $checks], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
foreach ($checks as $c) { if ($c['result'] !== 'PASS') { echo 'FAIL ', $c['check'], ' – ', $c['detail'], "\n"; } }
echo "MCP-Checks: $pass PASS, ", count($checks) - $pass, " FAIL\n";
$pdo->exec("DELETE FROM workloads WHERE workload_key = 'replay-security-check'");
$pdo->exec("DELETE FROM connect_connections WHERE name = 'replay-rt'");
