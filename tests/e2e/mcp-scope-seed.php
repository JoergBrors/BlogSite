<?php
// Hilfswerkzeug für mcp-scope-ui.mjs (nur synthetische Daten: Besitzer tst-e2e-scope-*, Client „Tst E2E …“). Sichert und stellt die Werkzeugfreigaben und MCP-Einstellungen wieder her.
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';
\BlogSite\Env::load(dirname(__DIR__, 2) . '/config');
$pdo = \BlogSite\Db::pdo();
$bak = sys_get_temp_dir() . '/bs-e2e-scope-backup.json';
$now = static fn() => new DateTimeImmutable('now', new DateTimeZone('UTC'));
function wipe(PDO $pdo): void
{
    foreach ($pdo->query("SELECT id FROM eng_runs WHERE owner LIKE 'tst-e2e-scope%'")->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $pdo->exec("DELETE r FROM eng_reports r JOIN eng_drafts d ON d.id = r.draft_id WHERE d.run_id = '$id'");
        $pdo->exec("DELETE FROM eng_drafts WHERE run_id = '$id'");
        $pdo->exec("DELETE FROM eng_steps WHERE run_id = '$id'");
    }
    $pdo->exec("DELETE FROM eng_runs WHERE owner LIKE 'tst-e2e-scope%'");
    $pdo->exec("DELETE FROM mcp_tokens WHERE owner_oid LIKE 'tst-e2e-scope%'");
    $pdo->exec("DELETE FROM mcp_oauth_codes WHERE owner_oid LIKE 'tst-e2e-scope%'");
    $pdo->exec("DELETE FROM mcp_clients WHERE name LIKE 'Tst E2E%'");
    $pdo->exec("DELETE FROM known_users WHERE oid LIKE 'tst-e2e-scope%'");
}
switch ($argv[1] ?? '') {
    case 'seed':
        wipe($pdo);
        if (!is_file($bak)) {
            file_put_contents($bak, json_encode(['grants' => $pdo->query('SELECT tool, enabled FROM mcp_tool_grants')->fetchAll(), 'settings' => $pdo->query('SELECT k, v, updated_by, updated_at FROM mcp_settings')->fetchAll()]));
        }
        foreach (array_keys(array_filter(\BlogSite\Mcp\McpServer::catalog(), static fn($d) => $d[2] === 'engineering:propose')) as $tool) { // definierter Ausgangszustand: Engineering-Werkzeuge aus (wird am Ende wiederhergestellt)
            $pdo->prepare('INSERT INTO mcp_tool_grants (tool, enabled) VALUES (?,0) ON DUPLICATE KEY UPDATE enabled = 0')->execute([$tool]);
        }
        foreach (['tst-e2e-scope-admin' => 'BlogSite.Admin', 'tst-e2e-scope-author' => 'BlogSite.Author'] as $oid => $role) {
            $pdo->prepare('INSERT INTO known_users (oid, roles, first_seen, last_login) VALUES (?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE roles = VALUES(roles)')->execute([$oid, $role]);
        }
        $o = new \BlogSite\Mcp\OAuthServer($pdo, $now, new \BlogSite\Mcp\Tokens($pdo, $now), $argv[2] ?? 'http://127.0.0.1:8770');
        echo $o->addClient('Tst E2E Client', ['https://claude.ai/cb']);
        break;
    case 'bulk': // viele synthetische Zugänge (Besitzer tst-e2e-scope-admin) für Pagination und Filter
        $tk = new \BlogSite\Mcp\Tokens($pdo, $now);
        for ($i = 1; $i <= (int) ($argv[2] ?? 60); $i++) {
            $tk->create($i % 3 === 0 ? 'access' : 'personal', 'tst-e2e-scope-admin', ['articles:read'], null, 'Tst Bulk ' . $i, 3600);
        }
        echo (int) $pdo->query("SELECT COUNT(*) FROM mcp_tokens WHERE owner_oid = 'tst-e2e-scope-admin'")->fetchColumn();
        break;
    case 'clienttokens': // Zugänge eines OAuth-Clients: 2 aktiv, 2 alt widerrufen, 1 alt abgelaufen (für Sammelwiderruf und Bereinigung)
        $cid = (string) $pdo->query("SELECT client_id FROM mcp_clients WHERE name = 'Tst E2E Client'")->fetchColumn();
        $tk = new \BlogSite\Mcp\Tokens($pdo, $now);
        for ($i = 1; $i <= 5; $i++) {
            $tk->create('access', 'tst-e2e-scope-admin', ['articles:read'], $cid, 'Tst CT ' . $i, 3600);
        }
        $ids = $pdo->query("SELECT id FROM mcp_tokens WHERE label LIKE 'Tst CT %' ORDER BY id")->fetchAll(\PDO::FETCH_COLUMN);
        $pdo->exec('UPDATE mcp_tokens SET revoked_at = DATE_SUB(NOW(), INTERVAL 60 DAY), created_at = DATE_SUB(NOW(), INTERVAL 70 DAY) WHERE id IN (' . (int) $ids[0] . ',' . (int) $ids[1] . ')');
        $pdo->exec('UPDATE mcp_tokens SET expires_at = DATE_SUB(NOW(), INTERVAL 60 DAY), created_at = DATE_SUB(NOW(), INTERVAL 70 DAY) WHERE id = ' . (int) $ids[2]);
        echo $cid;
        break;
    case 'clientenabled':
        echo (int) $pdo->query("SELECT enabled FROM mcp_clients WHERE name = 'Tst E2E Client'")->fetchColumn();
        break;
    case 'ctcounts':
        $cid = (string) $pdo->query("SELECT client_id FROM mcp_clients WHERE name = 'Tst E2E Client'")->fetchColumn();
        echo json_encode((new \BlogSite\Mcp\Tokens($pdo, $now))->clientCounts($cid));
        break;
    case 'approved':
        echo (int) $pdo->query("SELECT engineering_approved FROM mcp_clients WHERE name = 'Tst E2E Client'")->fetchColumn();
        break;
    case 'grant':
        echo (int) $pdo->query("SELECT enabled FROM mcp_tool_grants WHERE tool = '" . preg_replace('/[^a-z_]/', '', (string) ($argv[2] ?? '')) . "'")->fetchColumn();
        break;
    case 'cleanup':
        wipe($pdo);
        if (is_file($bak)) {
            $b = json_decode((string) file_get_contents($bak), true);
            $pdo->exec('DELETE FROM mcp_tool_grants');
            foreach ($b['grants'] as $r) {
                $pdo->prepare('INSERT INTO mcp_tool_grants (tool, enabled) VALUES (?,?)')->execute([$r['tool'], $r['enabled']]);
            }
            $pdo->exec('DELETE FROM mcp_settings');
            foreach ($b['settings'] as $r) {
                $pdo->prepare('INSERT INTO mcp_settings (k, v, updated_by, updated_at) VALUES (?,?,?,?)')->execute([$r['k'], $r['v'], $r['updated_by'], $r['updated_at']]);
            }
            unlink($bak);
        }
        echo 'ok';
        break;
}
