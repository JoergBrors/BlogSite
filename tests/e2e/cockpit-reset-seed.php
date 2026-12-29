<?php
// Legt eine Runtime mit gemeldeten fehlgeschlagenen Übertragungen an (test-cr-*), setzt sie hoch oder räumt auf. Aufruf: cockpit-reset-seed.php seed|more|clean
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';
BlogSite\Env::load(dirname(__DIR__, 2) . '/config');
$p = BlogSite\Db::pdo();
$mode = $argv[1] ?? '';
if ($mode === 'seed') {
    $p->prepare("INSERT INTO connect_connections (name, type, status, scopes, created_by, created_at) VALUES ('test-cr-runtime', 'docker', 'active', 'agent.sync,agent.result', 'e2e', NOW())")->execute();
    $id = (int) $p->lastInsertId();
    $p->prepare("INSERT INTO connect_runtime (connection_id, reported_at, agent_version, scheduler_state, outbox_pending, outbox_failed) VALUES (?, UTC_TIMESTAMP(), '0.2.0', 'running', 0, 2)")->execute([$id]);
    echo $id . "\n";
} elseif ($mode === 'more') {
    $p->exec("UPDATE connect_runtime SET outbox_failed = 5, reported_at = UTC_TIMESTAMP() WHERE connection_id = (SELECT id FROM connect_connections WHERE name = 'test-cr-runtime')");
    echo "more\n";
} else {
    $id = $p->query("SELECT id FROM connect_connections WHERE name = 'test-cr-runtime'")->fetchColumn();
    if ($id) {
        $p->prepare("DELETE FROM cockpit_acks WHERE ack_key = ?")->execute(['outbox_failed:' . $id]);
    }
    $p->exec("DELETE FROM connect_connections WHERE name = 'test-cr-runtime'");
    echo "cleaned\n";
}
