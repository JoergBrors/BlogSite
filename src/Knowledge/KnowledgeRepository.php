<?php
declare(strict_types=1);

namespace BlogSite\Knowledge;

use PDO;

/**
 * Knowledge Store (ADR-DATA-001..003): Entitäten, Fakten, Beziehungen und Belege aus öffentlichen Catalogs.
 * Herkunftsarten: extracted (direkt aus der Quelle, Beleg Pflicht), derived (regelbasiert, Beleg Pflicht), ai (nie bestätigt), confirmed (redaktionell, nur über confirm()).
 * Widersprüche bleiben als getrennte Fakten erhalten.
 */
final class KnowledgeRepository
{
    public const ORIGINS = ['extracted', 'derived', 'ai'];
    /** Prädikate, die je Entität nur einen Wert haben dürfen; mehrere Werte sind ein Widerspruch. */
    public const SINGLE_VALUED = ['retirement_date', 'fixed_in', 'cvss', 'release_date', 'general_availability'];
    public const ETYPES = ['cve', 'product', 'item', 'service', 'feature', 'api', 'version'];

    /** @param \Closure():\DateTimeImmutable $now */
    public function __construct(private readonly PDO $pdo, private readonly \Closure $now)
    {
    }

    private function ts(): string
    {
        return ($this->now)()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    public function evidence(?int $catalogId, ?int $recordId, string $url, string $hash, string $excerpt): int
    {
        if (preg_match('/^[0-9a-f]{64}$/', $hash) !== 1) {
            throw new \InvalidArgumentException('Beleg braucht einen Inhalts-Hash.');
        }
        $this->pdo->prepare('INSERT INTO evidence_records (catalog_id, record_id, source_url, content_hash, excerpt, retrieved_at) VALUES (?,?,?,?,?,?)')
            ->execute([$catalogId, $recordId, mb_substr($url, 0, 500), $hash, mb_substr($excerpt, 0, 500), $this->ts()]);
        return (int) $this->pdo->lastInsertId();
    }

    public function entity(string $type, string $name): int
    {
        $name = mb_substr(trim($name), 0, 190);
        if (!in_array($type, self::ETYPES, true) || $name === '') {
            throw new \InvalidArgumentException('Entität ungültig.');
        }
        $key = hash('sha256', $type . '|' . mb_strtolower($name));
        $this->pdo->prepare('INSERT INTO technical_entities (entity_key, etype, name, created_at) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE name = name')->execute([$key, $type, $name, $this->ts()]);
        $q = $this->pdo->prepare('SELECT id FROM technical_entities WHERE entity_key = ?');
        $q->execute([$key]);
        return (int) $q->fetchColumn();
    }

    /** @throws \InvalidArgumentException bei fehlendem Beleg oder unzulässiger Herkunftsart */
    public function addFact(int $entityId, string $predicate, string $value, string $origin, ?int $evidenceId): int
    {
        if (!in_array($origin, self::ORIGINS, true)) {
            throw new \InvalidArgumentException('Herkunftsart ungültig (bestätigt wird nur redaktionell über confirm()).');
        }
        if (in_array($origin, ['extracted', 'derived'], true) && $evidenceId === null) {
            throw new \InvalidArgumentException('Ein extrahierter oder abgeleiteter Fakt braucht einen Beleg.');
        }
        if (preg_match('/^[a-z][a-z0-9_]{1,39}$/', $predicate) !== 1 || $value === '') {
            throw new \InvalidArgumentException('Prädikat oder Wert ungültig.');
        }
        $value = mb_substr($value, 0, 300);
        $h = hash('sha256', $entityId . '|' . $predicate . '|' . $value . '|' . $origin);
        $this->pdo->prepare('INSERT INTO technical_facts (entity_id, predicate, value, origin, status, evidence_id, observed_at, fact_hash) VALUES (?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE observed_at = VALUES(observed_at)')
            ->execute([$entityId, $predicate, $value, $origin, 'unvalidated', $evidenceId, $this->ts(), $h]);
        $q = $this->pdo->prepare('SELECT id FROM technical_facts WHERE fact_hash = ?');
        $q->execute([$h]);
        $id = (int) $q->fetchColumn();
        if ($evidenceId !== null) {
            $this->pdo->prepare('INSERT IGNORE INTO fact_evidence (fact_id, evidence_id) VALUES (?,?)')->execute([$id, $evidenceId]); // derselbe Fakt, weiterer Beleg
        }
        return $id;
    }

    public function addRelationship(int $from, string $rel, int $to, string $origin, ?int $evidenceId): void
    {
        if (!in_array($origin, self::ORIGINS, true) || (in_array($origin, ['extracted', 'derived'], true) && $evidenceId === null) || preg_match('/^[a-z][a-z0-9_]{1,39}$/', $rel) !== 1) {
            throw new \InvalidArgumentException('Beziehung ungültig oder ohne Beleg.');
        }
        $this->pdo->prepare('INSERT IGNORE INTO technical_relationships (from_id, rel, to_id, origin, evidence_id, created_at) VALUES (?,?,?,?,?,?)')->execute([$from, $rel, $to, $origin, $evidenceId, $this->ts()]);
    }

    /** Redaktionelle Bestätigung (einziger Weg zu Status „confirmed“; KI-Fakten bleiben bis dahin unbestätigt). */
    public function confirm(int $factId): void
    {
        $this->pdo->prepare("UPDATE technical_facts SET status = 'confirmed' WHERE id = ? AND evidence_id IS NOT NULL")->execute([$factId]);
    }

    /** @return list<array{entity:string,etype:string,predicate:string,value:string,origin:string,status:string,source_url:?string,observed_at:string}> */
    public function facts(?string $predicate = null, ?string $entity = null, int $limit = 100): array
    {
        $st = $this->pdo->prepare('SELECT e.name AS entity, e.etype, f.predicate, f.value, f.origin, f.status, v.source_url, f.observed_at FROM technical_facts f JOIN technical_entities e ON e.id = f.entity_id LEFT JOIN evidence_records v ON v.id = f.evidence_id
            WHERE (? = \'\' OR f.predicate = ?) AND (? = \'\' OR e.name = ?) ORDER BY f.observed_at DESC, f.id DESC LIMIT 500');
        $st->execute([(string) $predicate, (string) $predicate, (string) $entity, (string) $entity]);
        return array_slice($st->fetchAll(), 0, max(1, min(500, $limit)));
    }

    /**
     * Widersprüche: Entitäten mit mehreren verschiedenen Werten für ein einwertiges Prädikat.
     * @return list<array{entity:string,predicate:string,values:list<string>}>
     */
    public function contradictions(): array
    {
        $st = $this->pdo->prepare('SELECT e.name AS entity, f.predicate, GROUP_CONCAT(DISTINCT f.value ORDER BY f.value SEPARATOR \'\n\') AS vals, COUNT(DISTINCT f.value) AS n FROM technical_facts f JOIN technical_entities e ON e.id = f.entity_id WHERE f.predicate IN (?,?,?,?,?) GROUP BY f.entity_id, f.predicate HAVING n > 1');
        $st->execute(self::SINGLE_VALUED);
        return array_map(static fn($r) => ['entity' => (string) $r['entity'], 'predicate' => (string) $r['predicate'], 'values' => explode("\n", (string) $r['vals'])], $st->fetchAll());
    }

    /** @return array{entities:int,facts:int,relationships:int,evidence:int,documents:int} */
    public function counts(): array
    {
        $q = fn(string $sql): int => (int) $this->pdo->query($sql)->fetchColumn();
        return ['entities' => $q('SELECT COUNT(*) FROM technical_entities'), 'facts' => $q('SELECT COUNT(*) FROM technical_facts'), 'relationships' => $q('SELECT COUNT(*) FROM technical_relationships'),
            'evidence' => $q('SELECT COUNT(*) FROM evidence_records'), 'documents' => $q('SELECT COUNT(*) FROM technical_documents')];
    }

    /**
     * Kennzahlen für das Cockpit (ADR-MONITOR-001): nur Gemessenes; fehlende Kosten bleiben "unbekannt", nie 0.
     * @return array{counts:array<string,int>,gaps:int,usage:array<string,int>,costCents:int,costUnknown:int,tokensEstimated:int}
     */
    public function intelligence(string $since): array
    {
        $usage = ['live' => 0, 'rules' => 0, 'reuse' => 0];
        $st = $this->pdo->prepare('SELECT ai_mode, COUNT(*) AS n FROM ai_usage WHERE created_at >= ? GROUP BY ai_mode');
        $st->execute([$since]);
        foreach ($st->fetchAll() as $r) {
            $usage[(string) $r['ai_mode']] = (int) $r['n'];
        }
        $c = $this->pdo->prepare("SELECT COALESCE(SUM(cost_cents), 0) AS cost, SUM(cost_cents IS NULL AND ai_mode = 'live') AS unk, COALESCE(SUM(tokens_estimated), 0) AS tok FROM ai_usage WHERE created_at >= ?");
        $c->execute([$since]);
        $r = $c->fetch() ?: [];
        $gaps = (int) $this->pdo->query("SELECT COUNT(*) FROM technical_documents WHERE status <> 'ok'")->fetchColumn();
        return ['counts' => $this->counts(), 'gaps' => $gaps, 'usage' => $usage, 'costCents' => (int) ($r['cost'] ?? 0), 'costUnknown' => (int) ($r['unk'] ?? 0), 'tokensEstimated' => (int) ($r['tok'] ?? 0)];
    }
}
