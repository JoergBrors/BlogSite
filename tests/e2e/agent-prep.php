<?php
// Legt einen aktiven Agenten mit wartendem Job an (synthetisch), damit die Sperre nach dem Restore echt geprüft wird.
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';
BlogSite\Env::load(dirname(__DIR__, 2) . '/config');
$pdo = BlogSite\Db::pdo();
$ts = gmdate('Y-m-d H:i:s');
$pdo->exec("DELETE FROM agents WHERE agent_key = 'test-contract'");
$pdo->prepare("INSERT INTO agents (agent_key, enabled, current_version, created_at) VALUES ('test-contract', 1, 1, ?)")->execute([$ts]);
$id = (int) $pdo->lastInsertId();
$pdo->prepare("INSERT INTO agent_versions (agent_id, version_no, definition, created_by, created_at) VALUES (?,1,'{\"provider\":\"mock\"}',NULL,?)")->execute([$id, $ts]);
$pdo->prepare("INSERT INTO agent_jobs (agent_id, config_version, idempotency_key, trigger_kind, state, max_attempts, available_at, created_at) VALUES (?,1,?,'manual','queued',3,?,?)")->execute([$id, bin2hex(random_bytes(32)), $ts, $ts]);
echo $id;
