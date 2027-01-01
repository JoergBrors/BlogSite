<?php
// Hilfswerkzeug für tests/e2e/ace-apple.mjs (ACE-03): Testverbindung, Agent-Protokollbrücke, Zustandszähler, Aufräumen. Nur synthetische Daten (tst-e2e-eng*, tst-ace-*).
// Die Brücke ruft den echten Server-Code (AgentPush::engineering) auf; die Transport-Authentifizierung (mTLS/Signatur) ist nicht Teil dieses Tests.
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';
\BlogSite\Env::load(dirname(__DIR__, 2) . '/config');
$pdo = \BlogSite\Db::pdo();
$now = static fn() => new DateTimeImmutable('now', new DateTimeZone('UTC'));
switch ($argv[1] ?? '') {
    case 'setup': // Verbindung, die vor echten Runtimes sortiert („0…“): Befehle dieses Tests gehen nie an eine echte Runtime
        $pdo->exec("DELETE FROM connect_connections WHERE name LIKE '0test-ace-%'");
        $pdo->prepare("INSERT INTO connect_connections (name, type, status, scopes, created_by, created_at) VALUES (?, 'docker', 'active', 'agent.sync', 'tst-e2e-eng', NOW())")->execute(['0test-ace-' . bin2hex(random_bytes(3))]);
        $conn = (int) $pdo->lastInsertId();
        echo $conn;
        break;
    case 'bridge': // bridge <conn>: JSON-Anfrage auf stdin → Antwort {status, body}
        $in = json_decode((string) stream_get_contents(STDIN), true) ?: [];
        try {
            echo json_encode(['status' => 200, 'body' => (new \BlogSite\Connect\AgentPush($pdo, $now))->engineering((int) $argv[2], $in)], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (\Throwable $e) {
            echo json_encode(['status' => 400, 'body' => ['error' => substr($e->getMessage(), 0, 200)]], JSON_UNESCAPED_UNICODE);
        }
        break;
    case 'counts': // Zeilenzahlen aller Catalog-/Knowledge-Tabellen (Isolationsnachweis) plus Anzahl aktiver Catalogs mit dem Testschlüssel
        $out = [];
        foreach ($pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND (table_name LIKE 'catalog%' OR table_name LIKE 'technical%' OR table_name LIKE 'evidence%' OR table_name LIKE 'knowledge%') ORDER BY table_name")->fetchAll(PDO::FETCH_COLUMN) as $t) {
            $out[$t] = (int) $pdo->query('SELECT COUNT(*) FROM `' . preg_replace('/[^a-z0-9_]/', '', (string) $t) . '`')->fetchColumn();
        }
        $st = $pdo->prepare('SELECT COUNT(*) FROM catalogs WHERE catalog_key = ?');
        $st->execute([$argv[2] ?? 'tst-ace-apple']);
        echo json_encode(['tables' => $out, 'testCatalogs' => (int) $st->fetchColumn()]);
        break;
    case 'metrics': // metrics <runId> <kind>: gespeicherte Kennzahlen des neuesten Berichts dieser Art (nur für den eigenen synthetischen Lauf)
        $st = $pdo->prepare('SELECT r.metrics, r.verdict, r.origin, r.simulated, r.config_hash, d.config_hash AS draft_hash, d.version FROM eng_reports r JOIN eng_drafts d ON d.id = r.draft_id WHERE d.run_id = ? AND r.kind = ? ORDER BY r.id DESC LIMIT 1');
        $st->execute([(string) ($argv[2] ?? ''), (string) ($argv[3] ?? '')]);
        echo json_encode($st->fetch(PDO::FETCH_ASSOC) ?: null);
        break;
    case 'cleanup':
        $pdo->exec("DELETE FROM connect_commands WHERE created_by LIKE 'tst-e2e-eng%'");
        $pdo->exec("DELETE FROM connect_connections WHERE name LIKE '0test-ace-%'");
        echo 'ok';
        break;
}
