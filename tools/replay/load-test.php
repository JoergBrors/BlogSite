<?php
// Lasttest (SYNTHETISCH – ausdrücklich keine echten Inhalte): 100 / 1.000 / 10.000 Datensätze in test_replay, Catalog zz.load-synthetic.
// Misst Speichern von Anreicherungsergebnissen über den echten AgentPush-Pfad, Auswahl (KnowledgeQuery::select), Wissensmodell (KnowledgeItem::forRecords),
// Bestandsübersicht (EnrichmentMonitor::coverage). Schwellen sind großzügige Regressionsgrenzen, keine Leistungsversprechen (Entwicklungsrechner, nicht STRATO).
putenv('DB_NAME=test_replay');
$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
BlogSite\Env::load($root . '/config');
$pdo = BlogSite\Db::pdo();
if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== 'test_replay') { exit("falsche DB\n"); }
$clock = static fn() => new DateTimeImmutable('now', new DateTimeZone('UTC'));
$repo = new BlogSite\Catalog\CatalogRepository($pdo, $clock);
$push = new BlogSite\Connect\AgentPush($pdo, $clock);
$snap = json_decode(file_get_contents($root . '/tests/BlogSite_Produktiv_Catalog_Snapshot_2026-12-30.json'), true);
$def = null; foreach ($snap['catalogs'] as $c) { if ($c['key'] === 'blogsite.security-community') { $def = $c['definition']; } }
$def['id'] = 'zz.load-synthetic'; $def['name'] = 'SYNTHETISCH Lasttest';
$KEY = 'zz.load-synthetic';
$srcs = ['bleepingcomputer' => 'www.bleepingcomputer.com', 'krebs' => 'krebsonsecurity.com', 'securityweek' => 'www.securityweek.com'];
$A = $root . '/artifacts/blogsite-production-replay/'; $out = ['synthetic' => true, 'note' => 'Alle Datensätze sind synthetisch (SYN-…); keine Messung der Produktionsleistung.', 'runs' => []];
$ms = fn(float $t) => (int) round((microtime(true) - $t) * 1000);
foreach ([100, 1000, 10000] as $N) {
    $repo->delete($KEY); $repo->save($def, 'replay-load'); $repo->setEnabled($KEY, true);
    $cid = (int) $pdo->query("SELECT id FROM catalogs WHERE catalog_key = '$KEY'")->fetchColumn();
    $r = ['records' => $N, 'ms' => []]; $t = microtime(true);
    $ins = $pdo->prepare("INSERT INTO catalog_records (catalog_id, source_id, external_id, catalog_version, title, summary, canonical_url, published_at, retrieved_at, first_seen_at, content_hash) VALUES (?, ?, ?, 1, ?, 'synthetische Zusammenfassung', ?, ?, NOW(), NOW(), ?)");
    $pdo->beginTransaction(); $names = array_keys($srcs); $rows = [];
    for ($i = 0; $i < $N; $i++) {
        $s = $names[$i % 3]; $url = 'https://' . $srcs[$s] . '/syn/' . $i;
        $ins->execute([$cid, $s, 'SYN-' . $i, 'Synthetischer Eintrag ' . $i, $url, gmdate('Y-m-d H:i:s', time() - $i * 30), hash('sha256', "syn$i")]);
        $rows[] = [$s, 'SYN-' . $i, $url, $i];
    }
    $pdo->commit(); $r['ms']['insertRecords'] = $ms($t);
    $t = microtime(true); $stored = 0; $rejected = 0;
    foreach (array_chunk($rows, 100) as $chunk) {
        $items = array_map(fn($x) => ['source' => $x[0], 'external_id' => $x[1], 'rule' => 'security-community-press', 'status' => 'ok', 'code' => 'ok', 'configHash' => 'abcdef0123456789',
            'data' => ['url' => $x[2], 'title' => 'Synthetisch ' . $x[3]], 'identifiers' => ['cve' => ['CVE-2099-' . intdiv($x[3], 3)]], 'references' => [], 'provenance' => [['field' => 'title', 'at' => gmdate('c')]]], $chunk);
        $res = $push->catalogs(1, ['op' => 'enrich', 'catalog' => $KEY, 'results' => $items])['result']; $stored += $res['stored']; $rejected += $res['rejected'];
    }
    $r['ms']['storeResults'] = $ms($t); $r['stored'] = $stored; $r['rejected'] = $rejected; $r['storePerSecond'] = (int) round($stored / max(0.001, $r['ms']['storeResults'] / 1000));
    $kq = new BlogSite\Knowledge\KnowledgeQuery($pdo, $clock); $since = gmdate('Y-m-d H:i:s', time() - 400 * 86400);
    $t = microtime(true); $sel = $kq->select([$KEY], $since, 100); $r['ms']['select100'] = $ms($t); $r['selected'] = count($sel);
    $ids = array_map(fn($x) => (int) $x['id'], $sel);
    $t = microtime(true); $it = (new BlogSite\Knowledge\KnowledgeItem($pdo))->forRecords($ids, 'standard'); $r['ms']['knowledgeItem100'] = $ms($t); $r['items'] = count($it);
    $t = microtime(true); $cov = (new BlogSite\Catalog\EnrichmentMonitor($pdo, $clock))->coverage(); $r['ms']['coverage'] = $ms($t);
    $r['coverage'] = $cov[$KEY]['records'] ?? ($cov[$KEY] ?? null);
    $r['peakMemoryMB'] = (int) round(memory_get_peak_usage(true) / 1048576);
    $r['checks'] = [
        'alleGespeichert' => $stored === $N && $rejected === 0,
        'auswahlLimitHart' => count($sel) === min(100, 30 * count($srcs)), // 30 je Quelle × 3 Quellen
        'dbZeilen' => (int) $pdo->query("SELECT COUNT(*) FROM catalog_enrichment_results WHERE catalog_id = $cid")->fetchColumn() === $N,
        'keineDoppelten' => (int) $pdo->query("SELECT COUNT(*) - COUNT(DISTINCT record_id, rule_id) FROM catalog_enrichment_results WHERE catalog_id = $cid")->fetchColumn() === 0,
        'selectUnter5s' => $r['ms']['select100'] < 5000, 'itemUnter5s' => $r['ms']['knowledgeItem100'] < 5000, 'coverageUnter10s' => $r['ms']['coverage'] < 10000,
    ];
    $out['runs'][] = $r; echo json_encode(['N' => $N] + array_diff_key($r, ['coverage' => 1])), "\n";
    $repo->delete($KEY);
}
file_put_contents($A . 'load-test.json', json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
$fail = 0; foreach ($out['runs'] as $r) { foreach ($r['checks'] as $k => $ok) { if (!$ok) { $fail++; echo "FAIL N={$r['records']} $k\n"; } } }
echo $fail ? "Last: $fail FAIL\n" : "Last: alle Prüfungen PASS\n";
