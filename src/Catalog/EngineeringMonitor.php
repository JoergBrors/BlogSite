<?php

declare(strict_types=1);

namespace BlogSite\Catalog;

use PDO;

/**
 * Kontinuierliche Verbesserung (ADR-CATALOG-030, AP9): überwacht aktive Catalogs und erzeugt bei Auffälligkeiten einen Verbesserungsauftrag
 * (eng_runs, Besitzer system:monitor, Zustand queued). Die aktive Konfiguration bleibt IMMER unverändert; geprüft/freigegeben wird wie jeder Entwurf.
 * Alles deterministisch aus vorhandenen Messwerten; fehlende Messwerte bleiben unbekannt und lösen keinen Befund aus.
 */
final class EngineeringMonitor
{
    public const OWNER = 'system:monitor';
    public const DEFAULTS = ['staleHours' => 72, 'failureRate' => 0.3, 'minSamples' => 10, 'costGrowth' => 1.5, 'missingRate' => 0.3, 'maxProposals' => 5];

    /** @param \Closure():\DateTimeImmutable $now */
    public function __construct(private readonly PDO $pdo, private readonly \Closure $now)
    {
    }

    /** @param array<string,int|float> $o @return list<array{catalog:string,findings:list<array<string,mixed>>}> */
    public function scan(array $o = []): array
    {
        $t = $o + self::DEFAULTS;
        $repo = new CatalogRepository($this->pdo, $this->now);
        $mon = new EnrichmentMonitor($this->pdo, $this->now);
        $cov = [];
        try {
            $cov = $mon->coverage();
        } catch (\Throwable) {
        }
        $now = ($this->now)()->getTimestamp();
        $byCat = [];
        foreach ($repo->monitorOverview() as $r) {
            $f = &$byCat[$r['key']];
            $f ??= [];
            if (($r['failing'] ?? 0) > 0) {
                $f[] = ['id' => 'source_error', 'detail' => $r['failing'] . ' von ' . $r['sources'] . ' Quelle(n) fehlerhaft (Runtime ' . ($r['runtime'] ?? '–') . ')'];
            }
            if (!empty($r['drift'])) {
                $f[] = ['id' => 'schema_drift', 'detail' => 'Struktur der Quelle hat sich geändert'];
            }
            $ts = $r['last_at'] ? strtotime((string) $r['last_at'] . ' UTC') : false;
            if ($ts !== false && $now - $ts > (int) $t['staleHours'] * 3600) {
                $f[] = ['id' => 'stale', 'detail' => 'letzter Abruf vor mehr als ' . (int) $t['staleHours'] . ' Stunden'];
            }
            unset($f);
        }
        foreach ($byCat as $key => &$f) {
            try {
                $s = $mon->summary(7, (string) $key);
                $p = $mon->summary(14, (string) $key);
            } catch (\Throwable) {
                continue;
            }
            $den = $s['enriched'] + $s['failed'];
            if ($den >= (int) $t['minSamples'] && $s['failed'] / $den > (float) $t['failureRate']) {
                $f[] = ['id' => 'enrichment_failures', 'detail' => $s['failed'] . ' von ' . $den . ' Anreicherungen fehlgeschlagen (7 Tage)'];
            }
            $prevReq = $p['requests'] - $s['requests'];
            if ($prevReq >= (int) $t['minSamples'] && $s['requests'] / $prevReq > (float) $t['costGrowth']) {
                $f[] = ['id' => 'cost_growth', 'detail' => 'Requests: ' . $s['requests'] . ' statt ' . $prevReq . ' in der Vorwoche'];
            }
            $c = $cov[$key] ?? null;
            if ($c && $c['records'] >= (int) $t['minSamples'] && $c['missing'] / $c['records'] > (float) $t['missingRate']) {
                $f[] = ['id' => 'missing_enrichment', 'detail' => $c['missing'] . ' von ' . $c['records'] . ' Datensätzen ohne erfolgreiche Anreicherung'];
            }
        }
        unset($f);
        $out = [];
        foreach ($byCat as $key => $f) {
            if ($f) {
                $out[] = ['catalog' => (string) $key, 'findings' => $f];
            }
        }
        return $out;
    }

    /** Legt je auffälligem Catalog höchstens einen Auftrag pro Kalenderwoche und Befundmenge an (idempotent, begrenzt). @param list<array{catalog:string,findings:list<array<string,mixed>>}> $scan @param array<string,int|float> $o @return list<array<string,mixed>> */
    public function propose(array $scan, array $o = []): array
    {
        $t = $o + self::DEFAULTS;
        $store = new EngineeringStore($this->pdo, $this->now);
        $week = ($this->now)()->format('o-\WW');
        $made = [];
        foreach (array_slice($scan, 0, (int) $t['maxProposals']) as $x) {
            $ids = array_column($x['findings'], 'id');
            sort($ids);
            $goal = 'Verbesserungsvorschlag für Catalog ' . $x['catalog'] . ': ' . implode(', ', $ids) . '. ' . implode(' · ', array_map(static fn($f) => (string) $f['detail'], $x['findings']));
            $r = $store->startRun(self::OWNER, mb_substr($goal, 0, 1000), ['maxIterations' => 3, 'maxRequests' => 60, 'maxSeconds' => 300], 'monitor|' . $x['catalog'] . '|' . $week . '|' . implode(',', $ids));
            if (!($r['reused'] ?? false)) { // Eingabe für den späteren Lauf: Ausgangskonfiguration = aktive Definition (nur lesend); der Lauf startet erst nach Übernahme und ausdrücklicher Freigabe echter Abrufe
                $g = (new CatalogRepository($this->pdo, $this->now))->get($x['catalog']);
                $urls = array_slice(array_values(array_filter(array_map(static fn($s) => (string) ($s['url'] ?? ''), (array) ($g['definition']['sources'] ?? [])), static fn($u) => str_starts_with($u, 'https://') && !str_contains($u, '{'))), 0, 10);
                $in = ['catalogId' => $x['catalog'], 'seedCatalog' => $x['catalog'], 'urls' => $urls, 'mode' => 'fixture', 'allowLive' => false, 'monitorFindings' => $ids, 'needs' => 'live_approval'];
                $this->pdo->prepare('UPDATE eng_runs SET input = ? WHERE id = ? AND input IS NULL')->execute([(string) json_encode($in, JSON_UNESCAPED_SLASHES), $r['id']]);
            }
            $made[] = ['catalog' => $x['catalog'], 'runId' => $r['id'], 'reused' => (bool) ($r['reused'] ?? false), 'findings' => $ids];
        }
        return $made;
    }

    /** @return list<array<string,mixed>> Überwachungsaufträge (neueste zuerst) */
    public function runs(int $limit = 20): array
    {
        $st = $this->pdo->prepare('SELECT id, goal, state, created_at FROM eng_runs WHERE owner = ? ORDER BY created_at DESC LIMIT 50');
        $st->execute([self::OWNER]);
        return array_slice($st->fetchAll(PDO::FETCH_ASSOC), 0, max(1, min(50, $limit)));
    }
}
