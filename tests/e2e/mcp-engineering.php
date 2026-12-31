<?php
// Hilfswerkzeug für tests/e2e/mcp-engineering.mjs (nur synthetische Daten, eigener Besitzer tst-e2e-eng*): Benutzer, Token, Werkzeugfreigaben, Aufräumen.
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';
\BlogSite\Env::load(dirname(__DIR__, 2) . '/config');
$pdo = \BlogSite\Db::pdo();
$now = static fn() => new DateTimeImmutable('now', new DateTimeZone('UTC'));
$tools = ['engineering_start', 'engineering_status', 'engineering_list', 'engineering_overview', 'source_probe', 'source_probe_result', 'draft_save', 'draft_get', 'draft_list', 'draft_validate', 'draft_diff', 'draft_submit', 'engineering_resume', 'engineering_cancel', 'quality_report_get', 'engineering_adopt', 'engineering_dispatch'];
switch ($argv[1] ?? '') {
    case 'user': // user <oid> <role>
        $pdo->prepare('INSERT INTO known_users (oid, roles, first_seen, last_login) VALUES (?,?,NOW(),NOW()) ON DUPLICATE KEY UPDATE roles = VALUES(roles)')->execute([$argv[2], $argv[3]]);
        echo 'ok';
        break;
    case 'token': // token <oid> <scopes,...>
        echo (new \BlogSite\Mcp\Tokens($pdo, $now))->createPersonal($argv[2], explode(',', $argv[3]), 'E2E', 1)['token'];
        break;
    case 'grants': // grants on|off – nur Zeilen, die dieser Test selbst anlegt (Marker: Bestand wird nicht überschrieben)
        foreach ($tools as $t) {
            if ($argv[2] === 'on') {
                $pdo->prepare('INSERT IGNORE INTO mcp_tool_grants (tool, enabled) VALUES (?, 1)')->execute([$t]);
                $pdo->prepare('INSERT IGNORE INTO mcp_tool_grants (tool, enabled) VALUES (?, 1)')->execute([$t]);
            }
        }
        echo 'ok';
        break;
    case 'cleanup':
        foreach ($pdo->query("SELECT id FROM eng_runs WHERE owner LIKE 'tst-e2e-eng%'")->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $pdo->exec("DELETE r FROM eng_reports r JOIN eng_drafts d ON d.id = r.draft_id WHERE d.run_id = '$id'");
            $pdo->exec("DELETE FROM eng_drafts WHERE run_id = '$id'");
            $pdo->exec("DELETE FROM eng_steps WHERE run_id = '$id'");
        }
        $pdo->exec("DELETE FROM eng_runs WHERE owner LIKE 'tst-e2e-eng%'");
        $pdo->exec("DELETE FROM mcp_tokens WHERE owner_oid LIKE 'tst-e2e-eng%'");
        $pdo->exec("DELETE FROM known_users WHERE oid LIKE 'tst-e2e-eng%'");
        echo 'ok';
        break;
    case 'grants-cleanup': // nur Freigaben entfernen, die vor dem Test nicht existierten (Liste in $argv[2], kommagetrennt)
        foreach (array_filter(explode(',', (string) ($argv[2] ?? ''))) as $t) {
            $pdo->prepare('DELETE FROM mcp_tool_grants WHERE tool = ?')->execute([$t]);
        }
        echo 'ok';
        break;
    case 'grants-save': // Ausgangszustand der Engineering-Freigaben sichern und auf „Standard (aus)“ stellen; der echte Dev-Zustand (z. B. manuell eingeschaltet) wird am Ende wiederhergestellt
        $f = sys_get_temp_dir() . '/bs-e2e-eng-grants.json';
        if (!is_file($f)) {
            $in = implode(',', array_fill(0, count($tools), '?'));
            $st = $pdo->prepare("SELECT tool, enabled FROM mcp_tool_grants WHERE tool IN ($in)");
            $st->execute($tools);
            file_put_contents($f, json_encode($st->fetchAll()));
        }
        foreach ($tools as $t) {
            $pdo->prepare('DELETE FROM mcp_tool_grants WHERE tool = ?')->execute([$t]);
        }
        echo 'ok';
        break;
    case 'grants-restore':
        $f = sys_get_temp_dir() . '/bs-e2e-eng-grants.json';
        foreach ($tools as $t) {
            $pdo->prepare('DELETE FROM mcp_tool_grants WHERE tool = ?')->execute([$t]);
        }
        foreach (is_file($f) ? (json_decode((string) file_get_contents($f), true) ?: []) : [] as $r) {
            $pdo->prepare('INSERT INTO mcp_tool_grants (tool, enabled) VALUES (?,?)')->execute([$r['tool'], $r['enabled']]);
        }
        @unlink($f);
        echo 'ok';
        break;
    case 'grants-existing': // gibt die Werkzeuge aus, die bereits eine Freigabezeile haben (werden nie angefasst)
        $have = $pdo->query('SELECT tool FROM mcp_tool_grants')->fetchAll(PDO::FETCH_COLUMN);
        echo implode(',', array_values(array_diff($tools, $have)));
        break;
}
