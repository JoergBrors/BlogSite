<?php
// MCP-Prüfung Mehrfach-CVE-Szenario (test_replay): knowledge_get_item je Originaldatensatz (full) gegen expected-values.json['multi'].
putenv('DB_NAME=test_replay');
require dirname(__DIR__, 2) . '/vendor/autoload.php';
BlogSite\Env::load(dirname(__DIR__, 2) . '/config');
$pdo = BlogSite\Db::pdo();
if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== 'test_replay') { exit("falsche DB\n"); }
$A = dirname(__DIR__, 2) . '/artifacts/blogsite-production-replay/';
@mkdir($A . 'mcp-responses-multi', 0777, true);
$exp = json_decode(file_get_contents($A . 'fixtures/expected-values.json'), true)['multi'];
$now = fn() => new DateTimeImmutable('now', new DateTimeZone('UTC'));
$srv = new BlogSite\Mcp\McpServer(new BlogSite\ArticleRepository($pdo), new BlogSite\Mcp\Jobs($pdo, $now), fn(string $t) => true, fn() => null, null, new BlogSite\Mcp\ResearchTools($pdo, $now));
$reader = ['oid' => 'replay-reader', 'scopes' => ['articles:read'], 'id' => 1];
$checks = []; $n = 0;
$chk = function (string $id, bool $ok, string $d = '') use (&$checks) { $checks[] = ['check' => $id, 'result' => $ok ? 'PASS' : 'FAIL', 'detail' => $d]; };
foreach ($exp as $cve => $e) {
    if (!$e['expectedSources']) { $chk("$cve: exakte Nachstellung", false, 'BLOCKED – nicht in den aufgezeichneten Backfill-Fenstern'); $checks[array_key_last($checks)]['result'] = 'BLOCKED'; continue; }
    $st = $pdo->prepare("SELECT id, source_id FROM catalog_records WHERE classification <> 'lookup' AND source_id IN ('" . implode("','", array_map('addslashes', $e['expectedSources'])) . "') AND (external_id = ? OR title LIKE ? OR attributes LIKE ?)");
    $st->execute([$cve, "%$cve%", "%$cve%"]); $rows = $st->fetchAll();
    $chk("$cve: Datensätze aller erwarteten Quellen vorhanden", count(array_unique(array_column($rows, 'source_id'))) === count($e['expectedSources']), implode(',', array_column($rows, 'source_id')));
    $chk("$cve: getrennte Datensatz-IDs (kein Überschreiben)", count(array_unique(array_column($rows, 'id'))) === count($rows));
    foreach ($rows as $r) {
        $n++; $req = ['jsonrpc' => '2.0', 'id' => $n, 'method' => 'tools/call', 'params' => ['name' => 'knowledge_get_item', 'arguments' => ['recordId' => (int) $r['id'], 'detail' => 'full']]];
        [$s, $b] = $srv->handle(json_encode($req), $reader);
        file_put_contents($A . "mcp-responses-multi/$cve-{$r['source_id']}.json", json_encode(['request' => $req, 'httpStatus' => $s, 'response' => $b], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $it = json_decode($b['result']['content'][0]['text'] ?? 'null', true);
        $k = $it['item']['knowledge'] ?? [];
        $res = array_column($k['results'] ?? [], null, 'rule'); $rr = $res['security-cve-intelligence'] ?? [];
        $blob = json_encode($rr['data'] ?? []); $tag = "$cve/{$r['source_id']}";
        $chk("$tag: Regel ok, gültig, mit Aktualität", ($rr['status'] ?? '') === 'ok' && ($rr['validity'] ?? '') === 'valid' && !empty($rr['lastOkAt']));
        foreach ($e['cvss'] as $c) { $sc = (string) $c['score']; $chk("$tag: CVSS {$c['version']} = $sc", str_contains($blob, $sc), ''); }
        $chk("$tag: EPSS {$e['epss']['value']}", str_contains($blob, '"epss":"' . $e['epss']['value'] . '"'));
        $chk("$tag: EPSS-Datum {$e['epss']['date']} (F-05)", str_contains($blob, $e['epss']['date']), 'bekannte Lücke F-05, falls FAIL');
        if ($e['redhatSeverity']) { $chk("$tag: Red Hat {$e['redhatSeverity']}", str_contains($blob, '"severity":"' . $e['redhatSeverity'] . '"')); }
        else { $chk("$tag: Red Hat unbekannt bleibt unbekannt (kein erfundener Wert)", !preg_match('/"severity":"(Critical|Important|Moderate|Low)"/', $blob)); }
        $idv = array_map(fn($x) => $x['type'] . ':' . $x['value'], $k['identifiers'] ?? []);
        $chk("$tag: Kennung cve:$cve", in_array("cve:$cve", $idv, true), implode(',', $idv));
        $chk("$tag: Provenance nvd-detail/epss-lookup", str_contains($blob, 'nvd-detail') && str_contains($blob, 'epss-lookup'));
    }
}
$pass = count(array_filter($checks, fn($c) => $c['result'] === 'PASS')); $blocked = count(array_filter($checks, fn($c) => $c['result'] === 'BLOCKED'));
file_put_contents($A . 'mcp-multi-checks.json', json_encode(['pass' => $pass, 'fail' => count($checks) - $pass - $blocked, 'blocked' => $blocked, 'checks' => $checks], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
foreach ($checks as $c) { if ($c['result'] !== 'PASS') { echo $c['result'], ' ', $c['check'], ' – ', $c['detail'], "\n"; } }
echo "MCP multi: $pass PASS, $blocked BLOCKED, ", count($checks) - $pass - $blocked, " FAIL\n";
