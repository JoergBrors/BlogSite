<?php
// Hilfswerkzeug für freigaben-page.mjs (nur synthetische Daten, Besitzer tst-e2e-fg): legt einen Lauf mit Entwurf und Berichten an bzw. räumt auf.
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';
\BlogSite\Env::load(dirname(__DIR__, 2) . '/config');
$pdo = \BlogSite\Db::pdo();
$now = static fn() => new DateTimeImmutable('now', new DateTimeZone('UTC'));
function wipe(PDO $pdo): void
{
    foreach ($pdo->query("SELECT id FROM eng_runs WHERE owner = 'tst-e2e-fg'")->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $pdo->exec("DELETE a FROM eng_approvals a JOIN eng_drafts d ON d.id = a.draft_id WHERE d.run_id = '$id'");
        $pdo->exec("DELETE r FROM eng_reports r JOIN eng_drafts d ON d.id = r.draft_id WHERE d.run_id = '$id'");
        $pdo->exec("DELETE FROM eng_drafts WHERE run_id = '$id'");
        $pdo->exec("DELETE FROM eng_steps WHERE run_id = '$id'");
    }
    $pdo->exec("DELETE FROM eng_runs WHERE owner = 'tst-e2e-fg'");
}
switch ($argv[1] ?? '') {
    case 'seed':
        wipe($pdo);
        $s = new \BlogSite\Catalog\EngineeringStore($pdo, $now);
        $run = $s->startRun('tst-e2e-fg', 'E2E Apple Security Releases prüfen', [], 'e2e-fg');
        $cat = ['schemaVersion' => 1, 'id' => 'tst-e2e-fg-cat', 'name' => 'E2E Freigabe', 'visibility' => 'public', 'sources' => [['id' => 's1', 'name' => 'S', 'type' => 'rss', 'url' => 'https://example.org/feed.xml', 'enabled' => false, 'trust' => 'official']]];
        $d = $s->saveDraft($run['id'], 'tst-e2e-fg', 'catalog', 'tst-e2e-fg-cat', $cat);
        $rep = $s->saveReport((int) $d['id'], 'dryrun', ['stages' => [['stage' => 'parsing', 'status' => 'ok'], ['stage' => 'mcp', 'status' => 'simulated']], 'probes' => ['s1' => ['code' => 'ok', 'verdict' => 'usable', 'runtimeType' => 'rss', 'itemsPath' => null]]], [['id' => 'stage:parsing', 'verdict' => 'pass'], ['id' => 'stage:mcp', 'verdict' => 'unknown']]);
        $pdo->prepare("UPDATE eng_reports SET origin = 'agent', simulated = 1 WHERE draft_id = ?")->execute([(int) $d['id']]);
        $s->saveReport((int) $d['id'], 'quality', ['verdict' => 'unknown'], [['id' => 'source:reachable', 'verdict' => 'pass']]);
        $s->saveReport((int) $d['id'], 'config', [], [['id' => 'schema', 'verdict' => 'pass']]);
        $s->submit((int) $d['id']);
        $pdo->prepare("UPDATE eng_runs SET input = ?, dispatch_conn = 1, attempts = 1, heartbeat_at = NOW(), progress = ?, state = 'done' WHERE id = ?")->execute([json_encode(['mode' => 'fixture', 'urls' => ['https://example.org/feed.xml']]), json_encode(['iteration' => 1, 'steps' => 9, 'fixes' => 0, 'verdict' => 'unknown']), $run['id']]);
        echo $d['id'];
        break;
    case 'status':
        echo $pdo->query("SELECT status FROM eng_drafts d JOIN eng_runs r ON r.id = d.run_id WHERE r.owner = 'tst-e2e-fg' LIMIT 1")->fetchColumn();
        break;
    case 'cleanup':
        wipe($pdo);
        echo 'ok';
        break;
}
