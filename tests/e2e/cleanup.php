<?php
// Räumt Testdaten der Abnahme-Skripte auf (nur synthetische Kennungen "test-…").
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';
BlogSite\Env::load(dirname(__DIR__, 2) . '/config');
$p = BlogSite\Db::pdo();
$p->exec('SET FOREIGN_KEY_CHECKS = 0');
foreach ($p->query("SHOW TABLES LIKE 'rt\\_%'")->fetchAll(PDO::FETCH_COLUMN) as $t) { $p->exec("DROP TABLE `{$t}`"); } // Restore-Übung
$p->exec('SET FOREIGN_KEY_CHECKS = 1');
try { $p->exec("DELETE FROM workloads WHERE workload_key LIKE 'tst-%' OR workload_key LIKE 'test-%'"); $p->exec("DELETE FROM connect_connections WHERE name LIKE 'test-cp-%'"); $p->exec("DELETE FROM provider_profiles WHERE name LIKE 'tst-%'"); $p->exec("DELETE FROM age_recipients WHERE name LIKE 'tst-%'"); } catch (Throwable $e) { }
$p->exec("DELETE FROM mcp_servers WHERE name LIKE 'test-%'");
try { $p->exec("DELETE FROM cost_matrix_versions WHERE created_by LIKE 'test-%'"); $p->exec('DELETE FROM cost_matrix_state WHERE active_version NOT IN (SELECT version_no FROM cost_matrix_versions)'); $p->exec('DELETE FROM cost_matrix_seen WHERE connection_id >= 900000'); } catch (Throwable $e) { }
try { $p->exec("DELETE FROM known_users WHERE oid LIKE 'test-%'"); } catch (Throwable $e) { }
try { $p->exec('DELETE FROM notification_log WHERE ref NOT IN (SELECT id FROM review_tasks)'); } catch (Throwable $e) { }
echo $p->exec("DELETE FROM drafts WHERE author_oid LIKE 'test-%'") . ' drafts, ' . $p->exec("DELETE FROM audit_events WHERE actor_oid LIKE 'test-%'") . ' audit, ' . $p->exec("DELETE FROM agents WHERE agent_key LIKE 'test-%'") . " agents\n";
