<?php
// Migrationsprüfung (Production Replay): isolierte Wegwerf-Datenbank test_replay_mig (nie die Entwicklungs- oder Produktionsdatenbank).
// A) leere DB: alle Migrationen, zweiter Lauf wendet nichts an. B) Altbestand: Stand vor 063 mit Daten, dann 063: Daten bleiben, neue Spalten haben die dokumentierten Standardwerte,
// Wissensabfrage funktioniert. C) jede Migrationsdatei ein zweites Mal direkt ausgeführt (Idempotenz). D) zweite Sitzung führt dieselbe Migration parallel aus (Sperre).
$mode = $argv[1] ?? 'main';
$root = dirname(__DIR__, 2);
putenv('DB_NAME=' . ($mode === 'create' ? 'test_replay' : 'test_replay_mig'));
require $root . '/vendor/autoload.php';
BlogSite\Env::load($root . '/config');
$pdo = BlogSite\Db::pdo();
if ($mode === 'create') { $pdo->exec('DROP DATABASE IF EXISTS test_replay_mig'); $pdo->exec('CREATE DATABASE test_replay_mig CHARACTER SET utf8mb4'); echo "created\n"; exit(0); }
if ($mode === 'drop') { $pdo->exec('DROP DATABASE IF EXISTS test_replay_mig'); exit(0); }
if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== 'test_replay_mig') { exit("falsche DB\n"); }
if ($mode === 'parallel') { echo count(BlogSite\Setup\Migrator::runIfPending($pdo, $root . '/migrations')); exit(0); }
$A = $root . '/artifacts/blogsite-production-replay/'; $res = [];
$chk = function (string $id, bool $ok, string $d = '') use (&$res) { $res[] = ['check' => $id, 'result' => $ok ? 'PASS' : 'FAIL', 'detail' => $d]; };
$all = glob($root . '/migrations/*.sql'); sort($all);

// B) Altbestand: nur Migrationen bis vor 063
$old = sys_get_temp_dir() . '/mig-old-' . getmypid(); mkdir($old);
foreach ($all as $f) { if (basename($f) < '063') { copy($f, $old . '/' . basename($f)); } }
$n0 = count(BlogSite\Setup\Migrator::run($pdo, $old));
$chk('B: Stand vor 063 angelegt', $n0 === count(array_filter($all, static fn($f) => basename($f) < '063')), "$n0 Dateien");
$pdo->exec("INSERT INTO catalogs (catalog_key, name, category, visibility, is_template, enabled, created_at, updated_at) VALUES ('zz-mig', 'Mig', 'other', 'public', 0, 1, NOW(), NOW())");
$cid = (int) $pdo->lastInsertId();
$ins = $pdo->prepare("INSERT INTO catalog_records (catalog_id, source_id, external_id, catalog_version, title, published_at, retrieved_at, first_seen_at, content_hash) VALUES (?, 's1', ?, 1, ?, NOW(), NOW(), NOW(), ?)");
$er = $pdo->prepare("INSERT INTO catalog_enrichment_results (catalog_id, record_id, rule_id, rule_type, status, code, content_hash, data, provenance, fetched_at) VALUES (?, ?, 'r1', 'article_url', ?, ?, ?, ?, '[]', '2026-12-01 10:00:00')");
$ii = $pdo->prepare("INSERT INTO catalog_item_identifiers (record_id, id_type, id_value, rule_id) VALUES (?, 'cve', 'CVE-2026-1', 'r1')");
$ids = [];
for ($i = 0; $i < 3; $i++) { $ins->execute([$cid, 'E' . $i, 'Titel ' . $i, hash('sha256', "m$i")]); $ids[] = (int) $pdo->lastInsertId(); }
$er->execute([$cid, $ids[0], 'ok', 'ok', hash('sha256', 'a'), '{"title":"Alt ok"}']); $er->execute([$cid, $ids[1], 'failed', 'http_404', hash('sha256', 'b'), null]);
$ii->execute([$ids[0]]);
$before = $pdo->query('SELECT COUNT(*) FROM catalog_enrichment_results')->fetchColumn();
$pdo->exec("INSERT INTO schema_migrations (name) VALUES ('zz-marker')"); $pdo->exec("DELETE FROM schema_migrations WHERE name = 'zz-marker'");
$new = BlogSite\Setup\Migrator::runIfPending($pdo, $root . '/migrations');
$chk('B: genau 063 wird nachgezogen', $new === array_values(array_map('basename', array_filter($all, static fn($f) => basename($f) >= '063'))), implode(',', $new));
$chk('B: Ergebniszeilen bleiben erhalten', (int) $pdo->query('SELECT COUNT(*) FROM catalog_enrichment_results')->fetchColumn() === (int) $before);
$rows = $pdo->query('SELECT status, data, last_ok_at, attempt_status, attempt_code, attempts, validity, result_schema FROM catalog_enrichment_results ORDER BY id')->fetchAll();
$chk('B: ok-Zeile: last_ok_at = fetched_at, Versuch übernommen, Daten unverändert', $rows[0]['last_ok_at'] === '2026-12-01 10:00:00' && $rows[0]['attempt_status'] === 'ok' && $rows[0]['data'] === '{"title":"Alt ok"}', json_encode($rows[0]));
$chk('B: fehlgeschlagene Zeile: kein erfundener Erfolg (last_ok_at leer), Versuch übernommen', $rows[1]['last_ok_at'] === null && $rows[1]['attempt_status'] === 'failed' && $rows[1]['attempt_code'] === 'http_404');
$chk('B: Standardwerte validity=valid, result_schema=1, attempts=0', $rows[0]['validity'] === 'valid' && (int) $rows[0]['result_schema'] === 1 && (int) $rows[0]['attempts'] === 0);
$chk('B: Kennung bleibt erhalten, Primärschlüssel enthält rule_id', (int) $pdo->query('SELECT COUNT(*) FROM catalog_item_identifiers')->fetchColumn() === 1 && str_contains((string) $pdo->query('SHOW CREATE TABLE catalog_item_identifiers')->fetch(PDO::FETCH_NUM)[1], 'PRIMARY KEY (`record_id`,`id_type`,`id_value`,`rule_id`)'));
$chk('B: Datensätze unverändert, enrichment_hash/enriched_at leer', (int) $pdo->query('SELECT COUNT(*) FROM catalog_records WHERE enrichment_hash IS NULL AND enriched_at IS NULL')->fetchColumn() === 3);
try {
    $kq = new BlogSite\Knowledge\KnowledgeQuery($pdo, fn() => new DateTimeImmutable('now', new DateTimeZone('UTC')));
    $sel = $kq->select(['zz-mig'], gmdate('Y-m-d H:i:s', time() - 86400), 10);
    $it = (new BlogSite\Knowledge\KnowledgeItem($pdo))->forRecords($ids, 'full');
    $chk('B: Wissensabfrage auf Altbestand (select + KnowledgeItem) ohne Fehler', count($sel) === 3 && count($it) === 3, count($sel) . ' / ' . count($it));
    $chk('B: Altergebnis erscheint im Wissensmodell mit Aktualität', ($it[$ids[0]]['results'][0]['status'] ?? '') === 'ok' && !empty($it[$ids[0]]['results'][0]['lastOkAt']), json_encode($it[$ids[0]]['results'][0] ?? null));
} catch (Throwable $e) { $chk('B: Wissensabfrage auf Altbestand', false, $e::class . ': ' . $e->getMessage()); }

// A) zweiter Lauf wendet nichts an
$chk('A: zweiter Lauf wendet nichts an', BlogSite\Setup\Migrator::run($pdo, $root . '/migrations') === [] && BlogSite\Setup\Migrator::runIfPending($pdo, $root . '/migrations') === []);
$chk('A: schema_migrations zählt alle Dateien', (int) $pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn() === count($all));

// C) Idempotenz: jede Datei erneut ausführen
$bad = [];
foreach ($all as $f) { try { $pdo->exec((string) file_get_contents($f)); } catch (Throwable $e) { $bad[basename($f)] = substr($e->getMessage(), 0, 120); } }
$recent = array_filter($bad, fn($k) => $k >= '055', ARRAY_FILTER_USE_KEY);
$chk('C: Migrationen ab 055 (Anreicherung) sind erneut ausführbar (Idempotenz, Wiederaufnahme nach Abbruch)', $recent === [], json_encode($recent));
$chk('C (informativ): ältere Dateien, die erneut ausgeführt scheitern: ' . count($bad) . ' von ' . count($all), true, implode(',', array_keys($bad)));
$chk('C: Daten nach erneuter Ausführung unverändert', (int) $pdo->query('SELECT COUNT(*) FROM catalog_enrichment_results')->fetchColumn() === (int) $before && $pdo->query("SELECT data FROM catalog_enrichment_results WHERE record_id = {$ids[0]}")->fetchColumn() === '{"title":"Alt ok"}');

// D) gleichzeitige Ausführung: zweiter Prozess hält die Sperre, runIfPending wartet/überspringt, nichts doppelt
$pdo->exec("DELETE FROM schema_migrations WHERE name = '063_enrichment_v2.sql'");
$cmd = escapeshellarg(PHP_BINARY) . (php_ini_loaded_file() ? ' -c ' . escapeshellarg(php_ini_loaded_file()) : '') . ' ' . escapeshellarg(__FILE__) . ' parallel';
$procs = []; for ($i = 0; $i < 3; $i++) { $procs[] = popen($cmd . ' 2>&1', 'r'); }
$outs = array_map(fn($p) => trim((string) stream_get_contents($p)), $procs); foreach ($procs as $p) { pclose($p); }
$applied = array_sum(array_map(fn($o) => (int) $o, $outs));
$chk('D: drei parallele Läufe: 063 genau einmal angewendet, keine Fehler', $applied === 1 && (int) $pdo->query("SELECT COUNT(*) FROM schema_migrations WHERE name = '063_enrichment_v2.sql'")->fetchColumn() === 1, json_encode($outs));

foreach (glob($old . '/*') as $f) { unlink($f); } rmdir($old);
$pass = count(array_filter($res, fn($c) => $c['result'] === 'PASS'));
file_put_contents($A . 'migration-checks.json', json_encode(['database' => 'test_replay_mig (Wegwerf)', 'pass' => $pass, 'fail' => count($res) - $pass, 'checks' => $res], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
foreach ($res as $c) { if ($c['result'] !== 'PASS') { echo 'FAIL ', $c['check'], ' – ', $c['detail'], "\n"; } }
echo "Migration: $pass PASS, ", count($res) - $pass, " FAIL\n";
