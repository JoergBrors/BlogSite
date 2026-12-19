<?php
// Hilfswerkzeug für tests/e2e/agent-interop.mjs: legt Verbindungen an/bestätigt/widerruft/räumt auf (nur synthetische Testdaten).
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';
\BlogSite\Env::load(dirname(__DIR__, 2) . '/config');
$svc = new \BlogSite\Connect\ConnectService(\BlogSite\Db::pdo(), static fn() => new DateTimeImmutable('now', new DateTimeZone('UTC')));
switch ($argv[1] ?? '') {
    case 'begin':
        $r = $svc->begin('test-interop-' . bin2hex(random_bytes(2)), 'docker', ['agent.claim', 'agent.result'], 'interop');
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
    case 'remove':
        $svc->remove((int) $argv[2]);
        echo 'ok';
        break;
}
