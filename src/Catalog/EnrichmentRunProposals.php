<?php

declare(strict_types=1);

namespace BlogSite\Catalog;

/**
 * Antrag auf einen Reenrichment-Lauf (P0 Post-Activation): schmaler Weg für OAuth-Clients mit Scope enrichment:propose, ohne Admin-Rechte.
 * Der Antrag bindet Catalog, aktive Version, Plan-Fingerabdruck, Modus, Scope und Limit und startet NICHTS. Erst die ausdrückliche Freigabe
 * eines Administrators (Cockpit, Recht workload.manage) prüft Version und Fingerabdruck erneut und beauftragt den Lauf (EnrichmentRuns).
 * Idempotent: derselbe Antrag (gleiche Bindung + idempotencyKey) liefert den offenen Antrag zurück statt eines zweiten.
 */
final class EnrichmentRunProposals
{
    public const MODES = ['stale_only', 'from_cache', 'force_fetch', 'retry_failed', 'full'];

    /** @param callable():\DateTimeImmutable $now */
    public function __construct(private \PDO $pdo, private $now)
    {
    }

    /**
     * @param array<string,mixed> $a key, baseVersion, planHash, mode, scope, limit, reason, idempotencyKey
     * @return array<string,mixed>
     */
    public function propose(array $a, string $proposer): array
    {
        $key = (string) ($a['key'] ?? '');
        $mode = (string) ($a['mode'] ?? 'stale_only');
        $reason = trim((string) ($a['reason'] ?? ''));
        if (!in_array($mode, self::MODES, true)) {
            throw new \InvalidArgumentException('Modus unbekannt (erlaubt: ' . implode(', ', self::MODES) . '; einen Plan liefert enrichment_plan_read).');
        }
        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 200 || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f<>]/', $reason) === 1) {
            throw new \InvalidArgumentException('reason: 5 bis 200 Zeichen ohne Steuerzeichen und spitze Klammern.');
        }
        $plan = (new EnrichmentPlanner($this->pdo, $this->now))->plan($key);
        if (!$plan['eligible']) {
            throw new \InvalidArgumentException('Reenrichment nur für aktive öffentliche Catalogs mit aktiver Anreicherung.');
        }
        if ((int) ($a['baseVersion'] ?? 0) !== $plan['version']) {
            throw new \InvalidArgumentException('Versionskonflikt: aktive Version ist ' . $plan['version'] . '. Plan neu lesen (enrichment_plan_read).');
        }
        if ((string) ($a['planHash'] ?? '') !== $plan['planHash']) {
            throw new \InvalidArgumentException('planHash passt nicht zur aktiven Konfiguration (aktuell ' . $plan['planHash'] . '). Plan neu lesen (enrichment_plan_read).');
        }
        $scope = is_array($a['scope'] ?? null) ? $a['scope'] : [];
        $limit = max(1, min(EnrichmentRuns::MAX_LIMIT, (int) ($a['limit'] ?? 100)));
        $payload = ['catalog' => $key, 'version' => $plan['version'], 'planHash' => $plan['planHash'], 'mode' => $mode, 'scope' => $scope, 'limit' => $limit, 'reason' => $reason];
        $payload['idem'] = hash('sha256', (string) json_encode([$payload, (string) ($a['idempotencyKey'] ?? '')]));
        $ex = $this->pdo->prepare("SELECT id, payload, status FROM enrichment_proposals WHERE kind = 'run' AND target = ? AND proposer = ? AND status = 'pending'");
        $ex->execute([$key, mb_substr($proposer, 0, 64)]);
        foreach ($ex->fetchAll() as $p) {
            if ((json_decode((string) $p['payload'], true)['idem'] ?? null) === $payload['idem']) {
                return ['proposalId' => (int) $p['id'], 'status' => 'pending', 'reused' => true, 'note' => 'Derselbe Antrag liegt bereits offen vor; es wurde nichts Neues angelegt.'];
            }
        }
        // Scope und Modus schon hier strikt prüfen (gleiche Regeln wie beim Beauftragen), damit nichts Ungültiges in die Freigabe kommt
        EnrichmentRuns::cleanScope($scope);
        $id = (new EnrichmentMaster($this->pdo, \Closure::fromCallable($this->now)))->propose('run', $key, $payload, 'Lauf ' . $mode . ' v' . $plan['version'] . ': ' . $reason, $proposer)['id'];
        return ['proposalId' => $id, 'status' => 'pending', 'reused' => false, 'catalog' => $key, 'version' => $plan['version'], 'planHash' => $plan['planHash'], 'mode' => $mode, 'limit' => $limit,
            'note' => 'Antrag eingereicht. Es läuft nichts, bis ein Administrator im Cockpit (Anreicherung, Vorschläge) ausdrücklich zustimmt; die Freigabe gilt nur für Catalog ' . $key . ', Version ' . $plan['version'] . ' und diese Konfiguration.'];
    }

    /**
     * Freigabe: Version und Fingerabdruck müssen unverändert sein, sonst wird nichts gestartet. @param array<string,mixed> $p Antragszeile
     * @return array{message:string,runId:string}
     */
    public function approve(array $p, string $oid): array
    {
        $x = (array) json_decode((string) $p['payload'], true);
        $plan = (new EnrichmentPlanner($this->pdo, $this->now))->plan((string) $p['target']);
        if (!$plan['eligible'] || $plan['version'] !== (int) ($x['version'] ?? -1) || $plan['planHash'] !== (string) ($x['planHash'] ?? '')) {
            throw new \InvalidArgumentException('Der Catalog hat sich seit dem Antrag geändert (Version oder Konfiguration). Bitte ablehnen und den Plan neu lesen; gestartet wurde nichts.');
        }
        $run = (new EnrichmentRuns($this->pdo, $this->now))->request((string) $p['target'], (string) $x['mode'], (array) $x['scope'], (int) $x['limit'], $oid, (string) ($x['idem'] ?? ''), (int) $p['id'], $plan['version'], $plan['planHash']);
        return ['message' => 'Lauf ' . $run['runId'] . ' (' . $x['mode'] . ', höchstens ' . $x['limit'] . ' Datensätze) beauftragt. Ergebnis im Cockpit und mit enrichment_run_status.', 'runId' => (string) $run['runId']];
    }
}
