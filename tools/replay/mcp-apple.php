<?php
// MCP-Prüfung Security Community (test_replay): knowledge_get_item je erfolgreich angereichertem Artikel gegen die Fixture-Seite (unabhängig per Regex aus dem HTML gelesen).
putenv('DB_NAME=test_replay');
require dirname(__DIR__, 2) . '/vendor/autoload.php';
BlogSite\Env::load(dirname(__DIR__, 2) . '/config');
$pdo = BlogSite\Db::pdo();
if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== 'test_replay') { exit("falsche DB\n"); }
$A = dirname(__DIR__, 2) . '/artifacts/blogsite-production-replay/'; @mkdir($A . 'mcp-responses-apple', 0777, true);
$man = json_decode(file_get_contents($A . 'fixtures/fixture-manifest.json'), true)['fixtures'];
$byUrl = []; foreach ($man as $m) { if ($m['status'] === 200) { $byUrl[$m['url']] = $m; } }
$now = fn() => new DateTimeImmutable('now', new DateTimeZone('UTC'));
$srv = new BlogSite\Mcp\McpServer(new BlogSite\ArticleRepository($pdo), new BlogSite\Mcp\Jobs($pdo, $now), fn(string $t) => true, fn() => null, null, new BlogSite\Mcp\ResearchTools($pdo, $now));
$reader = ['oid' => 'replay-reader', 'scopes' => ['articles:read'], 'id' => 1];
$checks = []; $n = 0;
$chk = function (string $id, bool $ok, string $d = '') use (&$checks) { $checks[] = ['check' => $id, 'result' => $ok ? 'PASS' : 'FAIL', 'detail' => $d]; };
$call = function (string $name, array $args) use ($srv, $reader, &$n, $A) { $n++; [$s, $b] = $srv->handle(json_encode(['jsonrpc' => '2.0', 'id' => $n, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => $args]]), $reader); file_put_contents($A . "mcp-responses-apple/$n-$name.json", json_encode($b, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)); return json_decode($b['result']['content'][0]['text'] ?? 'null', true); };
$cl = $call('catalog_list', []);
$chk('catalog_list enthält apple-macos-v2', in_array('blogsite.apple-macos-v2', array_column($cl['catalogs'] ?? [], 'key'), true));
$cg = $call('catalog_get', ['key' => 'blogsite.apple-macos-v2']);
$chk('catalog_get: 3 Regeln', count($cg['definition']['enrichment']['rules'] ?? $cg['catalog']['definition']['enrichment']['rules'] ?? []) === 3, json_encode(array_keys((array) $cg)));
$pl = $call('enrichment_list_profiles', []); $ids = array_column($pl['profiles'] ?? [], 'id');
$chk('Master-Profil apple-updates in enrichment_list_profiles', in_array('apple-updates', $ids, true), implode(',', $ids));
$pg = $call('enrichment_get_profile', ['id' => 'apple-updates']); $pr = $pg['profile']['rule'] ?? $pg['rule'] ?? [];
$cr = array_column($cg['definition']['enrichment']['rules'] ?? $cg['catalog']['definition']['enrichment']['rules'] ?? [], null, 'id')['apple-updates'] ?? [];
$chk('Profil apple-updates: Typ und Eingabe wie Regel im Catalog', ($pr['type'] ?? 'x') === ($cr['type'] ?? 'y') && ($pr['input']['field'] ?? 'x') === ($cr['input']['field'] ?? 'y'), json_encode([$pr['type'] ?? null, $cr['type'] ?? null]));
$chk('Profil: erlaubte Hosts sind Teilmenge der Catalog-Regel (keine Ausweitung)', ($pr['http']['allowedHosts'] ?? []) !== [] && array_diff($pr['http']['allowedHosts'] ?? [], $cr['http']['allowedHosts'] ?? []) === [], json_encode([$pr['http']['allowedHosts'] ?? null, $cr['http']['allowedHosts'] ?? null]));
$rows = $pdo->query("SELECT r.id, r.source_id, r.canonical_url, r.title, e.rule_id FROM catalog_enrichment_results e JOIN catalog_records r ON r.id = e.record_id JOIN catalogs c ON c.id = r.catalog_id WHERE c.catalog_key = 'blogsite.apple-macos-v2' AND e.status = 'ok' AND e.rule_type = 'article_url'")->fetchAll();
$chk('mindestens ein Artikel angereichert', count($rows) > 0, (string) count($rows));
foreach ($rows as $r) {
    $tag = $r['source_id'] . '#' . $r['id'];
    $it = $call('knowledge_get_item', ['recordId' => (int) $r['id'], 'detail' => 'full']);
    $res = array_column($it['item']['knowledge']['results'] ?? [], null, 'rule'); $x = $res[$r['rule_id']] ?? [];
    $d = $x['data'] ?? []; $blob = json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $chk("$tag: Regel ok, gültig, Aktualität", ($x['status'] ?? '') === 'ok' && ($x['validity'] ?? '') === 'valid' && !empty($x['lastOkAt']));
    $fx = $byUrl[$r['canonical_url']] ?? null; $html = $fx ? (string) @file_get_contents($A . 'fixtures/' . $fx['file']) : '';
    $exp = preg_match('/<meta[^>]+property=["\']og:title["\'][^>]+content=["\']([^"\']+)["\']/i', $html, $mm) ? html_entity_decode($mm[1], ENT_QUOTES | ENT_HTML5) : (preg_match('/<title[^>]*>([^<]+)</i', $html, $mm) ? html_entity_decode(trim($mm[1]), ENT_QUOTES | ENT_HTML5) : '');
    $got = (string) ($d['title'] ?? ($d[0]['title'] ?? ''));
    $chk("$tag: Titel stammt nachweislich aus der Fixture-Seite", $got !== '' && (str_contains(html_entity_decode($html, ENT_QUOTES | ENT_HTML5), trim($got)) || str_contains($html, trim($got))), "Titel '$got' kommt in der Fixture-Seite vor (title/og:title: '$exp')");
    $chk("$tag: Herkunfts-URL (Provenance) = Datensatz-URL", str_contains($blob, (string) $r['canonical_url']));
    $chk("$tag: kein Rohinhalt der Seite gespeichert (persistRawBody=false)", strlen($blob) < 60000 && !str_contains($blob, '<html'));
}
$kq = new BlogSite\Knowledge\KnowledgeQuery($pdo, $now); $sel = $kq->select(['blogsite.apple-macos-v2'], gmdate('Y-m-d H:i:s', time() - 400 * 86400), 60);
$chk('Auswahl liefert Einträge aus mehreren Quellen', count(array_unique(array_column($sel, 'source'))) >= 5, (string) count(array_unique(array_column($sel, 'source'))));
$chk('Auswahl ohne Lookup-Datensätze', count(array_filter($sel, fn($s) => ($s['classification'] ?? '') === 'lookup')) === 0);
$pass = count(array_filter($checks, fn($c) => $c['result'] === 'PASS'));
file_put_contents($A . 'mcp-apple-checks.json', json_encode(['pass' => $pass, 'fail' => count($checks) - $pass, 'checks' => $checks], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
foreach ($checks as $c) { if ($c['result'] !== 'PASS') { echo 'FAIL ', $c['check'], ' – ', $c['detail'], "\n"; } }
echo "MCP apple: $pass PASS, ", count($checks) - $pass, " FAIL\n";
