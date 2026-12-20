<?php
// Hilfswerkzeug für tests/e2e/control-plane-docker.mjs: legt Verbindungen, Komponenten, Profile und Zuweisungen an und liest Serverzustand (nur synthetische Daten).
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';
\BlogSite\Env::load(dirname(__DIR__, 2) . '/config');
$pdo = \BlogSite\Db::pdo();
$now = static fn() => new DateTimeImmutable('now', new DateTimeZone('UTC'));
$svc = new \BlogSite\Connect\ConnectService($pdo, $now);
$cfg = new \BlogSite\Connect\ConfigService($pdo, $now);
$push = new \BlogSite\Connect\AgentPush($pdo, $now);
$q = static function (string $sql, array $p = []) use ($pdo): array { $s = $pdo->prepare($sql); $s->execute($p); return $s->fetchAll(PDO::FETCH_ASSOC); };
$wid = static fn(string $k): int => (int) $q('SELECT id FROM workloads WHERE workload_key = ?', [$k])[0]['id'];
switch ($argv[1] ?? '') {
    case 'begin':
        $r = $svc->begin($argv[2], 'docker', ['agent.sync', 'agent.result'], 'cp-int');
        echo $r['id'] . ' ' . $r['code'];
        break;
    case 'confirm':
        echo $svc->confirm((int) $argv[2]) ? 'ok' : 'fail';
        break;
    case 'profile': // Name Anbieter Secret-Referenz
        $cfg->saveProvider($argv[2], $argv[3], null, [], $argv[4], null);
        echo 'ok';
        break;
    case 'workload': // Schlüssel Definition (JSON, base64)
        $r = $cfg->saveWorkload($argv[2], 'research', $argv[2], json_decode((string) base64_decode($argv[3]), true, 512, JSON_THROW_ON_ERROR), 'cp-int');
        echo $r['version'];
        break;
    case 'assign': // Schlüssel Verbindung [force]
        echo $cfg->assign($wid($argv[2]), (int) $argv[3], ($argv[4] ?? '') === 'force');
        break;
    case 'invite': // Verbindung E-Mail Rolle: lädt einen Agent-Benutzer ein (Mail geht in den lokalen Fänger MAIL_CAPTURE_FILE)
        $users = new \BlogSite\Identity\AgentUsers($pdo, $now, \BlogSite\Agents\MailerFactory::fromEnv(), 'security@brors.net', (string) \BlogSite\Env::get('APP_SECRET'), rtrim((string) \BlogSite\Env::get('APP_URL'), '/'));
        echo $users->invite($argv[3], 'Integration Person', 'de', [(int) $argv[2] => $argv[4]], 'cp-int')['id'];
        break;
    case 'revoke': // Benutzer-ID: beendet alle Sitzungen
        (new \BlogSite\Identity\AgentUsers($pdo, $now, null, '', (string) \BlogSite\Env::get('APP_SECRET'), ''))->revokeSessions((int) $argv[2]);
        echo 'ok';
        break;
    case 'command': // Verbindung Schlüssel Art
        echo $push->enqueueCommand((int) $argv[2], $argv[3], $argv[4], 'cp-int');
        break;
    case 'state':
        $c = (int) $argv[2];
        $cur = $cfg->current($c);
        echo json_encode([
            'desired' => $cur['version'],
            'runtime' => $q('SELECT applied_version, config_state, config_error, capabilities FROM connect_runtime WHERE connection_id = ?', [$c])[0] ?? null,
            'mirror' => $q('SELECT a.local_key, a.enabled, s.schedule_kind FROM agents a LEFT JOIN connect_agent_status s ON s.agent_id = a.id WHERE a.connection_id = ? ORDER BY a.local_key', [$c]),
            'jobs' => $q('SELECT a.local_key, j.state, j.error_code, j.trigger_kind FROM agent_jobs j JOIN agents a ON a.id = j.agent_id WHERE a.connection_id = ? ORDER BY j.id', [$c]),
            'tasks' => (int) $q('SELECT COUNT(*) AS n FROM review_tasks t JOIN agents a ON a.id = t.agent_id WHERE a.connection_id = ?', [$c])[0]['n'],
            'assign' => $q('SELECT w.workload_key AS k, a.state, a.epoch FROM workload_assignments a JOIN workloads w ON w.id = a.workload_id WHERE a.connection_id = ? ORDER BY a.id', [$c]),
            'metrics' => $q('SELECT cpu_pct, mem_pct, disk_pct, running_jobs, uptime_s FROM runtime_metrics WHERE connection_id = ? ORDER BY ts DESC LIMIT 3', [$c]),
            'commands' => $q('SELECT kind, status, result_code FROM connect_commands WHERE connection_id = ? ORDER BY created_at', [$c]),
        ]);
        break;
    case 'leak': // Kommt der Wert irgendwo in einer Tabelle vor? (Anzahl Fundstellen)
        $n = 0;
        foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $t) {
            foreach ($pdo->query("SHOW COLUMNS FROM `{$t}`")->fetchAll(PDO::FETCH_ASSOC) as $col) {
                if (preg_match('/char|text|blob/i', $col['Type'])) {
                    $s = $pdo->prepare("SELECT COUNT(*) FROM `{$t}` WHERE `{$col['Field']}` LIKE ?");
                    $s->execute(['%' . $argv[2] . '%']);
                    $n += (int) $s->fetchColumn();
                }
            }
        }
        echo $n;
        break;
    case 'cleanup':
        foreach ($q("SELECT id FROM connect_connections WHERE name LIKE 'test-cp-int-%'") as $r) {
            $pdo->prepare('DELETE FROM agents WHERE connection_id = ?')->execute([$r['id']]);
            $pdo->prepare('DELETE FROM connect_connections WHERE id = ?')->execute([$r['id']]);
        }
        $pdo->exec("DELETE FROM agent_users WHERE email LIKE '%@agent-int.invalid'");
        $pdo->exec("DELETE FROM workloads WHERE workload_key LIKE 'tst-int-%'");
        $pdo->exec("DELETE FROM provider_profiles WHERE name LIKE 'tst-int-%'");
        echo 'ok';
        break;
}
