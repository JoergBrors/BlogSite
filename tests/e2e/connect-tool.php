<?php
// Hilfswerkzeug für tests/e2e/agent-interop.mjs: legt Verbindungen an/bestätigt/widerruft/räumt auf (nur synthetische Testdaten).
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';
\BlogSite\Env::load(dirname(__DIR__, 2) . '/config');
$svc = new \BlogSite\Connect\ConnectService(\BlogSite\Db::pdo(), static fn() => new DateTimeImmutable('now', new DateTimeZone('UTC')));
switch ($argv[1] ?? '') {
    case 'begin':
        $r = $svc->begin('test-interop-' . bin2hex(random_bytes(2)), 'docker', ['agent.sync', 'agent.result'], 'interop');
        echo $r['id'] . ' ' . $r['code'];
        break;
    case 'confirm':
        echo $svc->confirm((int) $argv[2]) ? 'ok' : 'fail';
        break;
    case 'revoke':
        $svc->revoke((int) $argv[2]);
        echo 'ok';
        break;
    case 'research': // Rechercheauftrag (Testagent mit Mock-Provider, nur manuell) einreihen: Argument = age-Empfänger
        $now = static fn() => new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $pdo = \BlogSite\Db::pdo();
        $pdo->exec("DELETE FROM agents WHERE agent_key = 'test-interop-research'");
        $a = (new \BlogSite\Agents\Registry($pdo, $now))->save('test-interop-research', json_encode(['provider' => 'mock', 'model' => 'mock-1', 'instructions_ref' => 'interop-recherche.md',
            'sources_allowlist' => ['example.org'], 'recipients' => [$argv[2]], 'schedule' => ['kind' => 'manual']]), 'interop');
        $jid = (new \BlogSite\Agents\JobQueue($pdo, $now))->enqueue($a['id'], $a['version'], 'manual', null, 2);
        echo $jid;
        break;
    case 'jobstate': // Zustand, Ergebnis ist Chiffrat, es wurde nichts veröffentlicht
        $pdo = \BlogSite\Db::pdo();
        $st = $pdo->prepare('SELECT j.state, LEFT(r.ciphertext, 21) AS head, (SELECT COUNT(*) FROM review_tasks t WHERE t.result_id = r.id) AS tasks FROM agent_jobs j LEFT JOIN agent_results r ON r.job_id = j.id WHERE j.id = ?');
        $st->execute([(int) $argv[2]]);
        $row = $st->fetch();
        $pub = (int) $pdo->query("SELECT COUNT(*) FROM articles WHERE created_at >= NOW() - INTERVAL 10 MINUTE")->fetchColumn();
        echo json_encode(['state' => $row['state'] ?? null, 'age' => ($row['head'] ?? '') === 'age-encryption.org/v1', 'tasks' => (int) ($row['tasks'] ?? 0), 'newArticles' => $pub]);
        break;
    case 'research-cleanup':
        \BlogSite\Db::pdo()->exec("DELETE FROM agents WHERE agent_key = 'test-interop-research'");
        echo 'ok';
        break;
    case 'command': // Steuerbefehl einstellen: <Verbindung> <Agent|-> <Art>
        $push = new \BlogSite\Connect\AgentPush(\BlogSite\Db::pdo(), static fn() => new DateTimeImmutable('now', new DateTimeZone('UTC')));
        echo $push->enqueueCommand((int) $argv[2], $argv[3] === '-' ? null : $argv[3], $argv[4], 'interop');
        break;
    case 'state': // Serverzustand der Verbindung als JSON (nur Zahlen/Zustände)
        $pdo = \BlogSite\Db::pdo();
        $q = static function (string $sql, array $p) use ($pdo): array { $s = $pdo->prepare($sql); $s->execute($p); return $s->fetchAll(PDO::FETCH_ASSOC); };
        $c = (int) $argv[2];
        echo json_encode([
            'agents' => $q('SELECT a.local_key, a.enabled, s.paused, s.schedule_kind, s.next_run_at, s.reported_at FROM agents a LEFT JOIN connect_agent_status s ON s.agent_id = a.id WHERE a.connection_id = ?', [$c]),
            'jobs' => $q("SELECT j.state, j.trigger_kind, j.window_utc, (SELECT LEFT(r.ciphertext, 21) = 'age-encryption.org/v1' FROM agent_results r WHERE r.job_id = j.id) AS age FROM agent_jobs j JOIN agents a ON a.id = j.agent_id WHERE a.connection_id = ? ORDER BY j.id", [$c]),
            'tasks' => (int) $q('SELECT COUNT(*) AS n FROM review_tasks t JOIN agents a ON a.id = t.agent_id WHERE a.connection_id = ?', [$c])[0]['n'],
            'commands' => $q('SELECT status, result_code FROM connect_commands WHERE connection_id = ? ORDER BY created_at', [$c]),
            'runtime' => $q('SELECT scheduler_state, agent_version, grant_valid_until IS NOT NULL AS has_grant FROM connect_runtime WHERE connection_id = ?', [$c])[0] ?? null,
            'newArticles' => (int) $pdo->query('SELECT COUNT(*) FROM articles WHERE created_at >= NOW() - INTERVAL 20 MINUTE')->fetchColumn(),
        ]);
        break;
    case 'remove':
        $pdo = \BlogSite\Db::pdo();
        $pdo->prepare('DELETE FROM agents WHERE connection_id = ?')->execute([(int) $argv[2]]); // Spiegel samt Läufen, Ergebnissen, Prüfaufgaben
        $svc->remove((int) $argv[2]);
        echo 'ok';
        break;
}
