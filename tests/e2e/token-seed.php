<?php
// Legt für die Komponente tst-tok gemessene Token-Läufe an (agents/ai_usage, synthetisch) oder räumt auf. Aufruf: token-seed.php seed|clean
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';
BlogSite\Env::load(dirname(__DIR__, 2) . '/config');
$p = BlogSite\Db::pdo();
if (($argv[1] ?? '') === 'seed') {
    (new BlogSite\Connect\ConfigService($p, fn() => new DateTimeImmutable('now', new DateTimeZone('UTC'))))->saveWorkload('tst-tok', 'research', 'Tokentest', ['name' => 'Tokentest', 'provider' => 'mock', 'review' => true, 'task' => 'Pruefe', 'instructions' => 'Fasse zusammen.', 'delivery' => 'plain', 'schedule' => ['kind' => 'interval', 'minutes' => 30], 'research' => ['depth' => 'standard']], 'e2e');
    $p->exec("INSERT INTO agents (agent_key, enabled, current_version, created_at, local_key) VALUES ('test-tok-agent', 1, 1, NOW(), 'tst-tok')");
    $id = (int) $p->lastInsertId();
    foreach ([[6000, 3000], [6200, 3500], [7800, 4200], [9000, 7900], [9500, 7950]] as $i => [$in, $out]) {
        $p->prepare("INSERT INTO ai_usage (job_id, agent_id, ai_mode, tokens_estimated, tokens_in, tokens_out, out_limit, created_at) VALUES (?, ?, 'batch', 1300, ?, ?, 8000, DATE_ADD(NOW(), INTERVAL ? MINUTE))")->execute([990000 + $i, $id, $in, $out, $i]);
    }
    echo "seeded\n";
} else {
    $p->exec("DELETE u FROM ai_usage u JOIN agents a ON a.id = u.agent_id WHERE a.agent_key = 'test-tok-agent'");
    $p->exec("DELETE FROM agents WHERE agent_key = 'test-tok-agent'");
    echo "cleaned\n";
}
