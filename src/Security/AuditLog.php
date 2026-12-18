<?php
declare(strict_types=1);

namespace BlogSite\Security;

use PDO;

/** Audit ohne Tokens, Inhalte oder Titel (ADR-IAM-009, SEC-11). Fehler im Audit dürfen die Anfrage nie offenlegen. */
final class AuditLog
{
    public function __construct(private readonly PDO $pdo, private readonly string $ipHash = '')
    {
    }

    public function log(string $type, string $outcome, ?string $actorOid = null, ?string $objectId = null, ?string $detail = null): void
    {
        try {
            $this->pdo->prepare('INSERT INTO audit_events (type, outcome, actor_oid, object_id, ip_hash, detail) VALUES (?,?,?,?,?,?)')
                ->execute([substr($type, 0, 60), $outcome, $actorOid, $objectId, $this->ipHash ?: null, $detail !== null ? substr($detail, 0, 200) : null]);
        } catch (\Throwable $e) {
            error_log('BlogSite audit failed: ' . $e::class);
        }
    }
}
