<?php
declare(strict_types=1);

namespace BlogSite\Catalog;

/**
 * Bewertung eines Entwurfs in drei getrennten Aussagen (ACE-08): Einreichbarkeit (darf der Agent/Nutzer einreichen?), Prüfvollständigkeit
 * (liegen alle Pflichtnachweise vollständig und belegt vor?) und Aktivierungsbereitschaft (wofür der Administrator sich entscheidet).
 * Fehlende oder nur simulierte Pflichtnachweise ergeben nie „ready“. Die Aktivierung selbst bleibt immer eine Entscheidung des Administrators.
 */
final class EngineeringReadiness
{
    public const REQUIRED = ['config', 'dryrun', 'quality'];

    public function __construct(private readonly \PDO $pdo)
    {
    }

    /** @return array<string,mixed> */
    public function assess(int $draftId, string $configHash): array
    {
        $st = $this->pdo->prepare('SELECT kind, verdict, metrics, findings, origin, simulated FROM eng_reports WHERE draft_id = ? AND config_hash = ? ORDER BY id DESC');
        $st->execute([$draftId, $configHash]);
        $latest = [];
        foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $latest[$r['kind']] ??= $r; // je Art der neueste Bericht zur aktuellen Konfiguration
        }
        $missing = array_values(array_diff(self::REQUIRED, array_keys($latest)));
        $failed = [];
        $critical = [];
        $gaps = [];
        $unknown = 0;
        $simulated = [];
        $truncated = false;
        foreach ($latest as $kind => $r) {
            if ($r['verdict'] === 'fail') {
                $failed[] = $kind;
            }
            $m = (array) json_decode((string) $r['metrics'], true);
            foreach ((array) json_decode((string) $r['findings'], true) as $f) {
                if (($f['verdict'] ?? '') === 'unknown') {
                    $unknown++;
                }
                if (!empty($f['critical']) && ($f['verdict'] ?? '') === 'fail') {
                    $critical[] = $kind . ':' . mb_substr((string) ($f['id'] ?? ''), 0, 60);
                }
            }
            if (!empty($m['findingsTruncated']) || !empty($m['findingsTruncatedServer'])) {
                $truncated = true;
            }
            if ($kind === 'dryrun') {
                $simulated = array_values(array_map('strval', (array) ($m['simulatedStages'] ?? [])));
            }
            if (in_array($kind, ['dryrun', 'quality'], true) && ($r['origin'] ?? '') !== 'agent') {
                $gaps[] = 'not_from_agent:' . $kind;
            }
        }
        foreach ($missing as $k) {
            $gaps[] = 'missing:' . $k;
        }
        foreach ($simulated as $s) {
            $gaps[] = 'simulated:' . $s;
        }
        if ($truncated) {
            $gaps[] = 'findings_truncated';
        }
        $blockers = [];
        if ($latest === []) {
            $blockers[] = 'missing_report';
        }
        foreach ($failed as $k) {
            $blockers[] = 'failed:' . $k;
        }
        $submittable = $blockers === [];
        $complete = $gaps === [];
        // Nichtkritische Warnungen (z. B. Aktualität): blockieren das Einreichen nicht, verlangen aber eine ausdrückliche, begründete Administratorentscheidung je Konfigurationshash.
        $store = new EngineeringStore($this->pdo, static fn() => new \DateTimeImmutable());
        $waivers = $store->waivers($draftId, $configHash);
        $open = array_values(array_filter($store->warnings($draftId, $configHash), static fn($w) => !isset($waivers[$w['id']])));
        $accepted = count($waivers);
        $readiness = !$submittable ? 'not_ready' : ($complete && $unknown === 0 && $open === [] ? 'ready' : 'conditional');
        return [
            'submittable' => $submittable, 'submitBlockers' => $blockers,
            'reviewComplete' => $complete, 'reviewGaps' => $gaps, 'unknownFindings' => $unknown,
            'activationReadiness' => $readiness,
            // Technische Qualität (aus den Berichten) ist getrennt vom Freigabestatus des Entwurfs; kritische Laufzeitbefunde machen sie rot, ohne den Freigabestatus zu ändern.
            'technicalQuality' => $failed !== [] ? 'fail' : ($missing !== [] || $unknown > 0 || $gaps !== [] ? 'unknown' : ($open !== [] ? 'warn' : 'pass')),
            'qualityWarnings' => array_slice($open, 0, 20), 'acceptedWarnings' => $accepted,
            'criticalFindings' => array_slice(array_values(array_unique($critical)), 0, 10),
            'activationNote' => match ($readiness) {
                'not_ready' => 'Nicht bereit: ' . implode(', ', $blockers) . '.',
                'conditional' => 'Bedingt: ' . ($gaps !== [] ? 'Pflichtnachweise unvollständig (' . implode(', ', $gaps) . ')' : '') . ($gaps !== [] && $unknown > 0 ? '; ' : '') . ($unknown > 0 ? $unknown . ' Prüfungen ohne Ergebnis (unknown)' : '') . '.',
                default => 'Alle Pflichtnachweise liegen vor und sind belegt.',
            },
            'requiresAdmin' => true,
        ];
    }
}
