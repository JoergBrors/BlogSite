<?php
// Legt für die Abnahme zwei synthetische Verbindungen an: Runtime (docker) und frühere Anbieterverbindung (openai). Ausgabe: "<runtimeId> <legacyId>".
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';
BlogSite\Env::load(dirname(__DIR__, 2) . '/config');
$p = BlogSite\Db::pdo();
$ins = $p->prepare("INSERT INTO connect_connections (name, type, status, scopes, created_by, created_at) VALUES (?,?, 'active', 'agent.sync,agent.result', 'e2e', NOW())");
$ins->execute(['test-cp-runtime', 'docker']);
$a = (int) $p->lastInsertId();
$ins->execute(['test-cp-Testme', 'openai']);
echo $a . ' ' . (int) $p->lastInsertId() . "\n";
