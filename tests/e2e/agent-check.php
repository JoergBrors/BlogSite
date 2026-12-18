<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';
BlogSite\Env::load(dirname(__DIR__, 2) . '/config');
$pdo = BlogSite\Db::pdo();
if (($argv[1] ?? '') === 'cleanup') {
    echo $pdo->exec("DELETE FROM agents WHERE agent_key LIKE 'test-%'") . $pdo->exec("DELETE FROM audit_events WHERE actor_oid LIKE 'test-%'");
    return;
}
$j = $pdo->query("SELECT j.state, j.attempts, j.cost_cents, r.ciphertext FROM agent_jobs j JOIN agents a ON a.id = j.agent_id LEFT JOIN agent_results r ON r.job_id = j.id WHERE a.agent_key = 'test-contract' ORDER BY j.id DESC LIMIT 1")->fetch();
$j['ciphertext'] = $j['ciphertext'] !== null ? base64_encode($j['ciphertext']) : null;
$dump = '';
foreach ($pdo->query("SELECT definition FROM agent_versions") as $v) { $dump .= $v['definition']; }
$j['plaintext_in_db'] = str_contains($dump . ($j['ciphertext'] ?? ''), 'Synthetischer Entwurf');
echo json_encode($j);
