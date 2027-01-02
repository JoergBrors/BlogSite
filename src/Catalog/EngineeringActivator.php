<?php

declare(strict_types=1);

namespace BlogSite\Catalog;

use PDO;

/**
 * Administrative Freigabe von Engineering-Entwürfen (ADR-CATALOG-030). Nur hier werden Entwürfe zu aktiven Konfigurationen.
 * Eine Freigabe gilt ausschließlich für den geprüften Konfigurations-Hash; alle zusammengehörenden Entwürfe eines Laufs werden in
 * EINER Transaktion übernommen (oder gar nicht). Jede Aktivierung speichert einen Snapshot der Vorversion für die Wiederherstellung.
 */
final class EngineeringActivator
{
    /** @param \Closure():\DateTimeImmutable $now */
    public function __construct(private readonly PDO $pdo, private readonly \Closure $now)
    {
    }

    /** @return list<array<string,mixed>> eingereichte Entwürfe (neueste zuerst), je Lauf der jüngste Stand */
    public function queue(int $limit = 50): array
    {
        $st = $this->pdo->query("SELECT d.id, d.run_id, d.version, d.target_kind, d.target_key, d.status, d.config_hash, d.created_at, r.goal, r.owner FROM eng_drafts d JOIN eng_runs r ON r.id = d.run_id WHERE d.status IN ('submitted','approved','rework','restored','rejected') ORDER BY d.id DESC LIMIT 200");
        return array_slice($st->fetchAll(PDO::FETCH_ASSOC), 0, max(1, min(200, $limit)));
    }

    /** Aufträge (Engineering-Läufe) mit Zustand und Fortschritt, neueste zuerst. @return list<array<string,mixed>> */
    public function runs(int $limit = 20): array
    {
        $st = $this->pdo->query('SELECT r.id, r.owner, r.goal, r.state, r.iteration, r.heartbeat_at, r.updated_at, r.progress, r.dispatch_conn, r.input, (SELECT COUNT(*) FROM eng_drafts d WHERE d.run_id = r.id) AS drafts, (SELECT MAX(d.id) FROM eng_drafts d WHERE d.run_id = r.id) AS last_draft FROM eng_runs r ORDER BY r.updated_at DESC LIMIT 50');
        $out = [];
        foreach (array_slice($st->fetchAll(PDO::FETCH_ASSOC), 0, max(1, min(50, $limit))) as $r) {
            $in = json_decode((string) ($r['input'] ?? '{}'), true) ?: [];
            $out[] = ['id' => $r['id'], 'owner' => $r['owner'], 'goal' => $r['goal'], 'state' => $r['state'], 'iteration' => (int) $r['iteration'], 'updatedAt' => $r['updated_at'], 'heartbeatAt' => $r['heartbeat_at'], 'progress' => EngineeringJobs::progressFor(json_decode((string) ($r['progress'] ?? 'null'), true), (string) $r['state']), 'dispatched' => $r['dispatch_conn'] !== null, 'mode' => $in['mode'] ?? null, 'needs' => $in['needs'] ?? null, 'drafts' => (int) $r['drafts'], 'lastDraft' => $r['last_draft'] !== null ? (int) $r['last_draft'] : null];
        }
        return $out;
    }

    /** Alles, was der Administrator für die Entscheidung sieht. @return array<string,mixed> */
    public function detail(int $draftId): array
    {
        $d = $this->draft($draftId);
        $run = $this->pdo->prepare('SELECT id, goal, owner, state, budget, used, finding, created_at FROM eng_runs WHERE id = ?');
        $run->execute([$d['run_id']]);
        $r = $run->fetch(PDO::FETCH_ASSOC) ?: [];
        $cfg = json_decode((string) $d['config'], true) ?: [];
        $repo = new CatalogRepository($this->pdo, $this->now);
        $active = $d['target_kind'] === 'catalog' ? $repo->get((string) $d['target_key']) : null;
        $diff = $d['target_kind'] === 'catalog' ? CatalogDiff::compare($active ? (array) $active['definition'] : [], $cfg) : null; // dieselbe semantische Darstellung wie in MCP draft_diff
        $changes = $d['target_kind'] === 'catalog' ? ($active ? $diff['lines'] : array_merge(['Neuer Catalog: ' . $d['target_key']], $diff['lines'])) : ['Profil: ' . $d['target_key']];
        $rep = $this->pdo->prepare('SELECT kind, verdict, config_hash, report_hash, metrics, findings, created_at, origin, simulated FROM eng_reports WHERE draft_id = ? ORDER BY id DESC LIMIT 30');
        $rep->execute([$draftId]);
        $reports = [];
        foreach ($rep->fetchAll(PDO::FETCH_ASSOC) as $x) {
            $mx = (array) json_decode((string) $x['metrics'], true);
            $reports[$x['kind']] ??= ['origin' => $x['origin'], 'simulated' => (bool) $x['simulated'], 'probes' => is_array($mx['probes'] ?? null) ? array_slice($mx['probes'], 0, 20, true) : null, 'stages' => is_array($mx['stages'] ?? null) ? array_slice($mx['stages'], 0, 20) : null, 'verdict' => $x['verdict'], 'current' => hash_equals((string) $d['config_hash'], (string) $x['config_hash']), 'createdAt' => $x['created_at'], 'findings' => array_slice((array) json_decode((string) $x['findings'], true), 0, 200), 'findingsTotal' => count((array) json_decode((string) $x['findings'], true)), 'truncated' => !empty($mx['findingsTruncated']) || !empty($mx['findingsTruncatedServer']), 'dataSource' => is_array($mx['dataSource'] ?? null) ? $mx['dataSource'] : null, 'simulatedStages' => array_values(array_map('strval', (array) ($mx['simulatedStages'] ?? []))), 'reportHash' => $x['report_hash']];
        }
        $steps = $this->pdo->prepare('SELECT step, iteration, state, error_code, ms, requests FROM eng_steps WHERE run_id = ? ORDER BY id DESC LIMIT 100');
        $steps->execute([$d['run_id']]);
        $stepRows = $steps->fetchAll(PDO::FETCH_ASSOC);
        $sib = $this->pdo->prepare('SELECT id, version, target_kind, target_key, status, config_hash FROM eng_drafts WHERE run_id = ? ORDER BY version');
        $sib->execute([$d['run_id']]);
        $sibRows = $sib->fetchAll(PDO::FETCH_ASSOC);
        $ap = $this->pdo->prepare('SELECT decision, decided_by, note, decided_at, config_hash FROM eng_approvals WHERE draft_id = ? ORDER BY id');
        $ap->execute([$draftId]);
        $job = $this->pdo->prepare('SELECT state, progress, heartbeat_at, attempts, dispatch_conn, input FROM eng_runs WHERE id = ?');
        $job->execute([$d['run_id']]);
        $jr = $job->fetch(PDO::FETCH_ASSOC) ?: [];
        $jin = json_decode((string) ($jr['input'] ?? '{}'), true) ?: [];
        $ver = $this->pdo->prepare('SELECT d2.version, d2.status, d2.config_hash, d2.created_at, (SELECT GROUP_CONCAT(CONCAT(e.kind, \':\', e.verdict) ORDER BY e.id SEPARATOR \', \') FROM eng_reports e WHERE e.draft_id = d2.id AND e.config_hash = d2.config_hash) AS verdicts FROM eng_drafts d2 WHERE d2.run_id = ? ORDER BY d2.version');
        $ver->execute([$d['run_id']]);
        $cfgText = (string) json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $missing = array_values(array_diff(['config', 'dryrun', 'quality'], array_keys(array_filter($reports, static fn($x) => $x['current']))));
        return [
            'draft' => ['id' => (int) $d['id'], 'runId' => $d['run_id'], 'version' => (int) $d['version'], 'kind' => $d['target_kind'], 'target' => $d['target_key'], 'status' => $d['status'], 'configHash' => $d['config_hash']],
            'run' => ['goal' => $r['goal'] ?? '', 'owner' => $r['owner'] ?? '', 'state' => $r['state'] ?? '', 'finding' => $r['finding'] ?? null, 'budget' => json_decode((string) ($r['budget'] ?? '[]'), true), 'used' => json_decode((string) ($r['used'] ?? '[]'), true)],
            'proposal' => json_decode((string) ($d['proposal'] ?? ''), true) ?: null, 'baseVersion' => $d['base_version'] ?? null,
            'ruleStates' => $d['target_kind'] === 'catalog' ? self::ruleStates($cfg, $active ? (array) $active['definition'] : []) : [],
            'config' => $cfg, 'configSize' => strlen($cfgText), 'activeVersion' => $active['version_no'] ?? null, 'changes' => $changes, 'diff' => $diff,
            'sources' => array_map(static fn($s) => ['id' => $s['id'] ?? '', 'type' => $s['type'] ?? '', 'url' => $s['url'] ?? '', 'enabled' => (bool) ($s['enabled'] ?? false)], (array) ($cfg['sources'] ?? [])),
            'job' => ['used' => json_decode((string) ($r['used'] ?? '[]'), true), 'state' => $jr['state'] ?? '', 'progress' => EngineeringJobs::progressFor(json_decode((string) ($jr['progress'] ?? 'null'), true), (string) ($jr['state'] ?? '')), 'heartbeatAt' => $jr['heartbeat_at'] ?? null, 'attempts' => (int) ($jr['attempts'] ?? 0), 'dispatched' => ($jr['dispatch_conn'] ?? null) !== null, 'mode' => $jin['mode'] ?? null, 'urls' => array_slice((array) ($jin['urls'] ?? []), 0, 10)],
            'versions' => $ver->fetchAll(PDO::FETCH_ASSOC),
            'reports' => $reports, 'missingReports' => $missing,
            'findingsOpen' => $this->openFindings($reports), 'findingsOpenTotal' => $this->openTotal($reports), 'waivers' => (new EngineeringStore($this->pdo, $this->now))->waivers((int) $d['id'], (string) $d['config_hash']), 'readiness' => (new EngineeringReadiness($this->pdo))->assess($draftId, (string) $d['config_hash']),
            'cost' => ['estimated' => null, 'measured' => ['requests' => array_sum(array_column($stepRows, 'requests')), 'ms' => array_sum(array_column($stepRows, 'ms'))], 'note' => 'Geldkosten unbekannt (nicht als 0 gewertet); gemessen sind Requests und Laufzeit der Schritte.'],
            'steps' => $stepRows, 'siblings' => $sibRows, 'siblingHashes' => array_column($sibRows, 'config_hash', 'id'), 'approvals' => $ap->fetchAll(PDO::FETCH_ASSOC),
            'affected' => ['catalogs' => $d['target_kind'] === 'catalog' ? [$d['target_key']] : [], 'profiles' => $d['target_kind'] === 'profile' ? [$d['target_key']] : [], 'components' => []],
            'blockers' => $this->blockers($reports, $missing, $d),
        ];
    }

    /** Freigabe und Aktivierung ALLER eingereichten Entwürfe des Laufs atomar; `$hashes` = vom Administrator gesehene Hashes (draftId ⇒ Hash). @param array<int,string> $hashes @param (\Closure():void)|null $beforeCommit Testhaken für Fehlschläge @return array<string,mixed> */
    public function approve(string $runId, array $hashes, string $admin, ?\Closure $beforeCommit = null, bool $ackMissing = false): array
    {
        $st = $this->pdo->prepare("SELECT * FROM eng_drafts WHERE run_id = ? AND status = 'submitted' ORDER BY id");
        $st->execute([$runId]);
        $drafts = $st->fetchAll(PDO::FETCH_ASSOC);
        if (!$drafts) {
            throw new \InvalidArgumentException('Keine eingereichten Entwürfe zu diesem Lauf.');
        }
        foreach ($drafts as $d) {
            $seen = $hashes[(int) $d['id']] ?? '';
            if (!hash_equals((string) $d['config_hash'], (string) $seen)) {
                throw new \InvalidArgumentException('hash_mismatch: Die Konfiguration hat sich seit deiner Ansicht geändert; bitte erneut prüfen.');
            }
            if ($d['target_kind'] === 'catalog' && ($d['base_version'] ?? null) !== null) { // Regelantrag: gebunden an die Revision, auf der er beruht
                $now = (new CatalogRepository($this->pdo, $this->now))->get((string) $d['target_key']);
                if (!$now || (int) $now['version_no'] !== (int) $d['base_version']) {
                    throw new \InvalidArgumentException('version_conflict: Der Catalog ist inzwischen auf Version ' . ($now['version_no'] ?? '?') . ' (der Antrag beruht auf Version ' . (int) $d['base_version'] . '). Bitte einen neuen Antrag stellen.');
                }
            }
            $reps = $this->reportsOf((int) $d['id'], (string) $d['config_hash']);
            $b = $this->blockers($reps, [], $d);
            $lack = array_values(array_diff(['dryrun', 'quality'], array_keys(array_filter($reps, static fn($x) => $x['current']))));
            if (!$b && $lack && !$ackMissing) {
                throw new \InvalidArgumentException('missing_evidence: Es fehlen Nachweise (' . implode(', ', $lack) . '). Bestätige ausdrücklich, dass du ohne sie freigeben willst, oder fordere weitere Tests an.');
            }
            if ($b) {
                throw new \InvalidArgumentException('blocked: ' . implode('; ', $b));
            }
        }
        $repo = new CatalogRepository($this->pdo, $this->now);
        $applied = [];
        $this->pdo->beginTransaction();
        try {
            foreach ($drafts as $d) {
                $cfg = json_decode((string) $d['config'], true) ?: [];
                $snap = ['kind' => $d['target_kind'], 'key' => $d['target_key'], 'prev' => null, 'new' => null, 'wasEnabled' => null];
                if ($d['target_kind'] === 'catalog') {
                    $cur = $repo->get((string) $d['target_key']);
                    $snap['prev'] = $cur ? (int) $cur['version_no'] : null;
                    $snap['wasEnabled'] = $cur ? (bool) $cur['enabled'] : null;
                    $res = $repo->save($cfg, 'eng:' . substr($admin, 0, 30));
                    $snap['new'] = (int) $res['version'];
                    $snap['rules'] = array_column((array) ($cfg['enrichment']['rules'] ?? []), 'enabled', 'id'); // freigegebene Aktivierungszustände (revisionssicher im Freigabeprotokoll)
                    if (empty($d['proposal'])) { // ein Regelantrag ändert den Betriebszustand des Catalogs nicht
                        $repo->setEnabled((string) $d['target_key'], true);
                    }
                } else {
                    (new ProfileRepository($this->pdo, $this->now))->save($cfg + ['rule' => $cfg['rule'] ?? []], $admin);
                    $snap['new'] = 0;
                }
                $this->pdo->prepare('INSERT INTO eng_approvals (draft_id, config_hash, decision, decided_by, note, decided_at) VALUES (?,?,?,?,?,?)')
                    ->execute([(int) $d['id'], $d['config_hash'], 'approved', mb_substr($admin, 0, 64), (string) json_encode($snap), ($this->now)()->format('Y-m-d H:i:s')]);
                $this->pdo->prepare("UPDATE eng_drafts SET status = 'approved' WHERE id = ?")->execute([(int) $d['id']]);
                $applied[] = $snap;
            }
            if ($beforeCommit) {
                $beforeCommit();
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack(); // vollständiger Rollback: weder Versionen noch Status bleiben zurück
            }
            throw new \RuntimeException('activation_failed: ' . $e->getMessage(), 0, $e);
        }
        // Nach der Aktivierung: nachvollziehbarer Reenrichment-Plan (nur lesend; gestartet wird nichts, Antrag und Freigabe bleiben getrennt)
        $re = [];
        foreach ($applied as $s) {
            if (!empty($s['key']) && is_string($s['key'])) {
                try {
                    $p = (new EnrichmentPlanner($this->pdo, $this->now))->plan($s['key']);
                    $re[$s['key']] = ['verdict' => $p['verdict'], 'planHash' => $p['planHash'], 'version' => $p['version'], 'staleReasons' => $p['staleReasons']];
                } catch (\Throwable) {
                    // Plan ist ergänzend; die Aktivierung ist bereits abgeschlossen
                }
            }
        }
        return ['activated' => count($applied), 'items' => $applied, 'reenrichment' => $re];
    }

    /** Aktivierungszustände der Anreicherungsregeln: gewünscht (Entwurf) gegen aktuell aktiv. @param array<string,mixed> $cfg @param array<string,mixed> $active @return list<array{id:string,before:?bool,after:bool}> */
    public static function ruleStates(array $cfg, array $active): array
    {
        $before = array_column((array) ($active['enrichment']['rules'] ?? []), 'enabled', 'id');
        $out = [];
        foreach ((array) ($cfg['enrichment']['rules'] ?? []) as $r) {
            $out[] = ['id' => (string) $r['id'], 'before' => array_key_exists($r['id'], $before) ? (bool) $before[$r['id']] : null, 'after' => (bool) ($r['enabled'] ?? false)];
        }
        return $out;
    }

    /** Ablehnen / Nachbearbeitung / weitere Tests: ändert nur den Entwurfsstatus (hash-gebunden). */
    public function decide(int $draftId, string $decision, string $configHash, string $admin, string $note = ''): array
    {
        if (!in_array($decision, ['rejected', 'rework'], true)) {
            throw new \InvalidArgumentException('Entscheidung unbekannt.');
        }
        return (new EngineeringStore($this->pdo, $this->now))->decide($draftId, $decision, $admin, $configHash, $note);
    }

    /** Frühere Version wiederherstellen (neue Version mit altem Inhalt; war der Catalog neu, wird er deaktiviert). @return array<string,mixed> */
    public function restore(int $draftId, string $admin): array
    {
        $st = $this->pdo->prepare("SELECT note FROM eng_approvals WHERE draft_id = ? AND decision = 'approved' ORDER BY id DESC LIMIT 1");
        $st->execute([$draftId]);
        $snap = json_decode((string) $st->fetchColumn(), true);
        $d = $this->draft($draftId);
        if (!is_array($snap) || $d['status'] !== 'approved') {
            throw new \InvalidArgumentException('Nur freigegebene Entwürfe mit gespeichertem Snapshot lassen sich wiederherstellen.');
        }
        $repo = new CatalogRepository($this->pdo, $this->now);
        $this->pdo->beginTransaction();
        try {
            if (($snap['kind'] ?? '') === 'catalog') {
                if ($snap['prev'] !== null) {
                    $repo->rollback((string) $snap['key'], (int) $snap['prev'], 'eng-restore:' . substr($admin, 0, 20));
                    $repo->setEnabled((string) $snap['key'], (bool) ($snap['wasEnabled'] ?? false));
                } else {
                    $repo->setEnabled((string) $snap['key'], false);
                }
            }
            $this->pdo->prepare('INSERT INTO eng_approvals (draft_id, config_hash, decision, decided_by, note, decided_at) VALUES (?,?,?,?,?,?)')
                ->execute([$draftId, $d['config_hash'], 'restored', mb_substr($admin, 0, 64), (string) json_encode($snap), ($this->now)()->format('Y-m-d H:i:s')]);
            $this->pdo->prepare("UPDATE eng_drafts SET status = 'restored' WHERE id = ?")->execute([$draftId]);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
        return ['restored' => $snap['key'] ?? '', 'toVersion' => $snap['prev'] ?? null];
    }

    /** @return array<string,mixed> */
    private function draft(int $id): array
    {
        $st = $this->pdo->prepare('SELECT * FROM eng_drafts WHERE id = ?');
        $st->execute([$id]);
        $d = $st->fetch(PDO::FETCH_ASSOC);
        if (!$d) {
            throw new \InvalidArgumentException('Entwurf nicht gefunden.');
        }
        return $d;
    }

    /** @return array<string,array<string,mixed>> */
    private function reportsOf(int $draftId, string $hash): array
    {
        $st = $this->pdo->prepare('SELECT kind, verdict, config_hash, findings FROM eng_reports WHERE draft_id = ? ORDER BY id DESC LIMIT 30');
        $st->execute([$draftId]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $x) {
            $out[$x['kind']] ??= ['verdict' => $x['verdict'], 'current' => hash_equals($hash, (string) $x['config_hash']), 'findings' => (array) json_decode((string) $x['findings'], true)];
        }
        return $out;
    }

    /** Gründe, die eine Freigabe verhindern (Sicherheitsbefunde und Fehler blockieren immer). @param array<string,array<string,mixed>> $reports @param list<string> $missing @param array<string,mixed> $d @return list<string> */
    private function blockers(array $reports, array $missing, array $d): array
    {
        $b = [];
        if (!isset($reports['config']) || !$reports['config']['current']) {
            $b[] = 'Kein Konfigurationsbericht zur aktuellen Version';
        }
        foreach ($reports as $kind => $r) {
            if ($r['current'] && $r['verdict'] === 'fail') {
                $b[] = "Bericht {$kind}: fail";
            }
            foreach ($r['findings'] as $f) {
                if (($f['verdict'] ?? '') === 'fail' && str_starts_with((string) ($f['id'] ?? ''), 'security:')) {
                    $b[] = 'Sicherheitsbefund ' . $f['id'];
                }
            }
        }
        if (($d['status'] ?? '') !== 'submitted' && ($d['status'] ?? '') !== null) {
            $b[] = 'Entwurf ist nicht eingereicht';
        }
        if (isset($d['id'], $d['config_hash'])) { // offene nichtkritische Warnungen brauchen eine begründete Administratorentscheidung (nie ein stilles Durchwinken)
            $store = new EngineeringStore($this->pdo, $this->now);
            $acc = $store->waivers((int) $d['id'], (string) $d['config_hash']);
            foreach ($store->warnings((int) $d['id'], (string) $d['config_hash']) as $w) {
                if (!isset($acc[$w['id']])) {
                    $b[] = 'Qualitätswarnung ohne Administratorentscheidung: ' . $w['id'];
                }
            }
        }
        return array_values(array_unique($b));
    }

    /** @param array<string,array<string,mixed>> $reports @return list<array<string,mixed>> */
    /** Gesamtzahl der offenen (fail/unknown) Befunde, damit die gekürzte Anzeige nie wie eine vollständige Liste wirkt. @param array<string,array<string,mixed>> $reports */
    private function openTotal(array $reports): int
    {
        $n = 0;
        foreach ($reports as $r) {
            foreach ($r['findings'] as $f) {
                $n += in_array($f['verdict'] ?? '', ['fail', 'warn', 'unknown'], true) ? 1 : 0;
            }
        }
        return $n;
    }

    private function openFindings(array $reports): array
    {
        $o = [];
        foreach ($reports as $kind => $r) {
            foreach ($r['findings'] as $f) {
                if (in_array($f['verdict'] ?? '', ['fail', 'warn', 'unknown'], true)) {
                    $o[] = ['report' => $kind, 'id' => (string) ($f['id'] ?? ''), 'verdict' => $f['verdict'], 'msg' => (string) (($f['msg'] ?? '') !== '' ? $f['msg'] : ($f['detail'] ?? '')), 'value' => $f['value'] ?? null, 'threshold' => $f['threshold'] ?? null, 'op' => $f['op'] ?? null];
                }
            }
        }
        return array_slice($o, 0, 40);
    }
}
