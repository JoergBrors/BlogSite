<?php
// Ergänzt die Restore-Übung um Daten der später hinzugekommenen Tabellen: Agenten-Ergebnis mit Prüfaufgabe (zugewiesen), bekannter Benutzer,
// Benachrichtigungsprotokoll, MCP-Server. Nur synthetische Werte (Dev). Argument: age-Empfänger.
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';
BlogSite\Env::load(dirname(__DIR__, 2) . '/config');
use BlogSite\Agents\{JobQueue, McpServers, Registry, ReviewTasks};
use BlogSite\Auth\{Authorization as A, Identity, UserDirectory};
use BlogSite\Editorial\DraftRepository;

$pdo = BlogSite\Db::pdo();
$now = static fn() => new DateTimeImmutable('now', new DateTimeZone('UTC'));
$def = json_encode(['provider' => 'mock', 'model' => 'm', 'instructions_ref' => 'a.md', 'recipients' => [$argv[1]], 'schedule' => ['kind' => 'manual']]);
$r = (new Registry($pdo, $now))->save('test-restore-agent', $def, null);
$q = new JobQueue($pdo, $now);
$job = $q->enqueue($r['id'], $r['version'], 'manual', null, 3);
$c = $q->claim('test-restore-worker');
$q->complete($job, $c['fence'], "age-encryption.org/v1\n" . str_repeat('R', 40) . 'restore', null, 3);
$tid = (int) $pdo->query("SELECT t.id FROM review_tasks t JOIN agent_results r ON r.id = t.result_id WHERE r.job_id = {$job}")->fetchColumn();
(new ReviewTasks($pdo, new DraftRepository($pdo), $now))->assign(new Identity('t', 'test-restore-editor', 'E', [A::EDITOR]), $tid);
(new UserDirectory($pdo, $now))->touch(new Identity('t', 'test-restore-editor', 'E', [A::EDITOR]));
$pdo->prepare("INSERT IGNORE INTO notification_log (kind, ref, sent_at) VALUES ('task_new', ?, UTC_TIMESTAMP())")->execute([$tid]);
(new McpServers($pdo, $now))->save('test-restore-mcp', 'https://mcp.example.org/rpc', 'Restore-Test', 'web_search', 'test-restore-admin');
echo $tid;
