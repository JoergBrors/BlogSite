<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use PDO;

/**
 * Test-Helfer: legt einen Agenten mit Lauf, age-Ergebnis und Prüfaufgabe direkt an (Struktur wie nach AgentPush::result).
 * Nur für Tests und E2E-Hilfsskripte mit synthetischen Daten; gehört nicht in src/.
 */
final class AgentSeed
{
    /** @return array{agent:int,job:int,result:int,task:int} */
    public static function result(PDO $pdo, string $agentKey, string $cipher, ?string $recipient = null): array
    {
        $ts = gmdate('Y-m-d H:i:s');
        $def = json_encode(['provider' => 'mock', 'model' => 'm', 'recipients' => $recipient !== null ? [$recipient] : []]);
        $st = $pdo->prepare('SELECT id FROM agents WHERE agent_key = ?');
        $st->execute([$agentKey]);
        $agent = $st->fetchColumn();
        if ($agent === false) {
            $pdo->prepare('INSERT INTO agents (agent_key, enabled, current_version, created_at) VALUES (?,1,1,?)')->execute([$agentKey, $ts]);
            $agent = (int) $pdo->lastInsertId();
            $pdo->prepare('INSERT INTO agent_versions (agent_id, version_no, definition, created_by, created_at) VALUES (?,1,?,NULL,?)')->execute([$agent, $def, $ts]);
        }
        $pdo->prepare("INSERT INTO agent_jobs (agent_id, config_version, idempotency_key, trigger_kind, state, attempts, max_attempts, available_at, finished_at, created_at) VALUES (?,1,?, 'manual','succeeded',1,3,?,?,?)")
            ->execute([$agent, bin2hex(random_bytes(32)), $ts, $ts, $ts]);
        $job = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO agent_results (job_id, agent_id, ciphertext, cipher_sha256, created_at) VALUES (?,?,?,?,?)')->execute([$job, $agent, $cipher, hash('sha256', $cipher), $ts]);
        $result = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO review_tasks (result_id, agent_id, created_at) VALUES (?,?,?)')->execute([$result, $agent, $ts]);
        return ['agent' => (int) $agent, 'job' => $job, 'result' => $result, 'task' => (int) $pdo->lastInsertId()];
    }
}
