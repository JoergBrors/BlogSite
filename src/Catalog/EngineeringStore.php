<?php

declare(strict_types=1);

namespace BlogSite\Catalog;

/**
 * Persistenz des Engineering-Workflows (ADR-CATALOG-030): Läufe, Schritte, Entwürfe, Berichte, Freigaben.
 * Schreibt ausschließlich in eng_*; aktive Konfigurationen werden hier nie angefasst (Aktivierung: eigener, administrativer Pfad).
 */
final class EngineeringStore
{
    public const STATES = ['queued', 'running', 'paused', 'done', 'failed', 'cancelled', 'exhausted'];
    public const STEPS = ['analyze', 'discover', 'probe', 'draft', 'validate', 'dryrun', 'score', 'diagnose', 'revise', 'compare', 'propose'];
    public const LIMITS = ['maxIterations' => 10, 'maxRequests' => 500, 'maxSeconds' => 1800];
    private const VERDICTS = ['pass', 'fail', 'warn', 'unknown', 'not_applicable']; // not_applicable: Prüfung wird nicht benötigt (mit Begründung), weder bestanden noch unbekannt

    /** @param callable():\DateTimeImmutable $now */
    public function __construct(private \PDO $pdo, private $now)
    {
    }

    /** Idempotent: gleicher Besitzer + gleicher Schlüssel liefert denselben Lauf. @param array<string,int> $budget @return array<string,mixed> */
    public function startRun(string $owner, string $goal, array $budget, string $idemKey): array
    {
        $goal = trim($goal);
        if ($goal === '' || mb_strlen($goal) > 1000 || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $goal) === 1) {
            throw new \InvalidArgumentException('Rechercheauftrag: 1 bis 1000 Zeichen ohne Steuerzeichen.');
        }
        $b = [];
        foreach (self::LIMITS as $k => $max) {
            $v = (int) ($budget[$k] ?? $max);
            $b[$k] = max(1, min($max, $v)); // serverseitig verbindlich gedeckelt
        }
        $key = hash('sha256', $idemKey !== '' ? $idemKey : $goal);
        $st = $this->pdo->prepare('SELECT * FROM eng_runs WHERE owner = ? AND idem_key = ?');
        $st->execute([$owner, $key]);
        if ($row = $st->fetch(\PDO::FETCH_ASSOC)) {
            return $this->shape($row) + ['reused' => true];
        }
        $id = self::ulid();
        $t = ($this->now)()->format('Y-m-d H:i:s');
        $this->pdo->prepare('INSERT INTO eng_runs (id, owner, idem_key, goal, budget, used, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?)')
            ->execute([$id, mb_substr($owner, 0, 64), $key, $goal, json_encode($b), json_encode(['iterations' => 0, 'requests' => 0, 'seconds' => 0]), $t, $t]);
        return $this->run($id, $owner) + ['reused' => false];
    }

    /** @return array<string,mixed> */
    public function run(string $id, string $owner): array
    {
        $st = $this->pdo->prepare('SELECT * FROM eng_runs WHERE id = ? AND owner = ?'); // nur eigene Läufe
        $st->execute([$id, $owner]);
        $row = $st->fetch(\PDO::FETCH_ASSOC);
        if (!$row) {
            throw new \InvalidArgumentException('Lauf nicht gefunden.');
        }
        return $this->shape($row);
    }

    /** @return array<string,mixed> */
    public function setState(string $id, string $owner, string $state, ?string $finding = null): array
    {
        $r = $this->run($id, $owner);
        $legal = ['queued' => ['running', 'cancelled'], 'running' => ['paused', 'done', 'failed', 'cancelled', 'exhausted'], 'paused' => ['running', 'cancelled'], 'failed' => ['running'], 'exhausted' => [], 'done' => [], 'cancelled' => []];
        if (!in_array($state, $legal[$r['state']] ?? [], true)) {
            throw new \InvalidArgumentException("Übergang {$r['state']} → {$state} nicht erlaubt.");
        }
        $this->pdo->prepare('UPDATE eng_runs SET state = ?, finding = ?, updated_at = ? WHERE id = ?')
            ->execute([$state, $finding !== null ? mb_substr($finding, 0, 500) : null, ($this->now)()->format('Y-m-d H:i:s'), $id]);
        return $this->run($id, $owner);
    }

    /** Verbraucht Budget; bei Überschreitung endet der Lauf als exhausted mit Befund. @return array<string,mixed> */
    public function consume(string $id, string $owner, int $requests, int $seconds, bool $iteration = false): array
    {
        $r = $this->run($id, $owner);
        $u = $r['used'];
        $u['requests'] += max(0, $requests);
        $u['seconds'] += max(0, $seconds);
        $u['iterations'] += $iteration ? 1 : 0;
        $over = null;
        foreach (['requests' => 'maxRequests', 'seconds' => 'maxSeconds', 'iterations' => 'maxIterations'] as $uk => $bk) {
            if ($u[$uk] > $r['budget'][$bk]) {
                $over = "{$bk} überschritten ({$u[$uk]} > {$r['budget'][$bk]})";
            }
        }
        $this->pdo->prepare('UPDATE eng_runs SET used = ?, iteration = ?, updated_at = ? WHERE id = ?')
            ->execute([json_encode($u), $u['iterations'], ($this->now)()->format('Y-m-d H:i:s'), $id]);
        if ($over !== null) {
            $this->pdo->prepare("UPDATE eng_runs SET state = 'exhausted', finding = ? WHERE id = ?")->execute(['budget_exhausted: ' . $over . '. Empfehlung: Quellen/Mapping manuell prüfen oder Budget bewusst erhöhen.', $id]);
        }
        return $this->run($id, $owner);
    }

    /** @param array<string,mixed> $in */
    public function addStep(string $runId, string $step, int $iteration, string $state, array $in, ?string $error = null, int $ms = 0, int $requests = 0): void
    {
        if (!in_array($step, self::STEPS, true)) {
            throw new \InvalidArgumentException('Schritt unbekannt.');
        }
        $this->pdo->prepare('INSERT INTO eng_steps (run_id, step, iteration, state, input_hash, error_code, ms, requests, created_at) VALUES (?,?,?,?,?,?,?,?,?)')
            ->execute([$runId, $step, $iteration, $state, self::hash($in), $error, $ms, $requests, ($this->now)()->format('Y-m-d H:i:s')]);
    }

    /**
     * Schrittprotokoll des Agenten übernehmen: ersetzt den Stand des Laufs (idempotent), höchstens 200 Schritte, nur bekannte Schrittnamen.
     * @param list<array<string,mixed>> $steps @return int Anzahl gespeicherter Schritte
     */
    public function syncSteps(string $runId, array $steps): int
    {
        $rows = [];
        foreach (array_slice(array_values($steps), -200) as $i => $s) {
            if (!is_array($s) || !in_array($s['step'] ?? null, self::STEPS, true)) {
                continue;
            }
            $state = in_array($s['state'] ?? '', ['ok', 'cached', 'failed', 'skipped'], true) ? (string) $s['state'] : 'ok';
            $err = isset($s['error']) && is_string($s['error']) && preg_match('/^[a-z0-9_:.-]{1,40}$/', $s['error']) === 1 ? $s['error'] : null;
            $rows[] = [$runId, (string) $s['step'], max(0, min(99, (int) ($s['iteration'] ?? 0))), $state, self::hash([$runId, $i, $s['step']]), $err, max(0, min(86400000, (int) ($s['ms'] ?? 0))), max(0, min(1000000, (int) ($s['requests'] ?? 0)))];
        }
        $own = !$this->pdo->inTransaction();
        $own && $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('DELETE FROM eng_steps WHERE run_id = ?')->execute([$runId]);
            $ins = $this->pdo->prepare('INSERT INTO eng_steps (run_id, step, iteration, state, input_hash, error_code, ms, requests, created_at) VALUES (?,?,?,?,?,?,?,?,?)');
            $at = ($this->now)()->format('Y-m-d H:i:s');
            foreach ($rows as $r) {
                $ins->execute([...$r, $at]);
            }
            $own && $this->pdo->commit();
        } catch (\Throwable $e) {
            $own && $this->pdo->rollBack();
            throw $e;
        }
        return count($rows);
    }

    /**
     * Bei jedem terminalen Lauf liegen Dry-Run- und Qualitätsbericht zum neuesten Entwurf vor. Hat der Agent sie nicht geliefert, entstehen
     * Platzhalter mit dem Urteil „unknown“ (nie „pass“), die als „nicht vom Agent“ und simuliert gelten und die Bereitschaft nicht erhöhen.
     * @return list<string> Arten, die ergänzt wurden
     */
    public function ensureTerminalReports(string $runId, string $state): array
    {
        $st = $this->pdo->prepare('SELECT id, config_hash FROM eng_drafts WHERE run_id = ? ORDER BY version DESC LIMIT 1');
        $st->execute([$runId]);
        $d = $st->fetch(\PDO::FETCH_ASSOC);
        if (!$d) {
            return [];
        }
        $added = [];
        foreach (['dryrun', 'quality'] as $kind) {
            $has = $this->pdo->prepare('SELECT 1 FROM eng_reports WHERE draft_id = ? AND config_hash = ? AND kind = ? LIMIT 1');
            $has->execute([(int) $d['id'], $d['config_hash'], $kind]);
            if ($has->fetchColumn() !== false) {
                continue;
            }
            $this->saveReport((int) $d['id'], $kind, ['missingFromAgent' => true, 'finalState' => $state, 'simulated' => true],
                [['id' => 'report:' . $kind, 'verdict' => 'unknown', 'scope' => 'component', 'detail' => 'Der Agent hat diesen Bericht nicht geliefert (Lauf endete mit ' . $state . '). Nicht geprüft, nicht bestanden.']]);
            $this->pdo->prepare("UPDATE eng_reports SET origin = 'server', simulated = 1 WHERE draft_id = ? AND kind = ? AND config_hash = ? ORDER BY id DESC LIMIT 1")->execute([(int) $d['id'], $kind, $d['config_hash']]);
            $added[] = $kind;
        }
        return $added;
    }

    /** Schritt mit gleichem Eingabe-Hash und Erfolg: nicht erneut ausführen (nur Betroffenes wiederholen, Fortsetzen). */
    public function stepDone(string $runId, string $step, array $in): bool
    {
        $st = $this->pdo->prepare("SELECT 1 FROM eng_steps WHERE run_id = ? AND step = ? AND input_hash = ? AND state = 'ok' LIMIT 1");
        $st->execute([$runId, $step, self::hash($in)]);
        return (bool) $st->fetchColumn();
    }

    /** Neue Entwurfsversion; Kanon-Hash über die validierte Konfiguration. @param array<string,mixed> $config @return array<string,mixed> */
    public function saveDraft(string $runId, string $owner, string $kind, string $target, array $config, ?int $baseVersion = null, ?array $proposal = null): array
    {
        $this->run($runId, $owner);
        if ($kind === 'catalog') {
            $config = CatalogSchema::validate($config); // ungültig/ nicht unterstützt ⇒ Ausnahme, nichts gespeichert
            if (($config['id'] ?? '') !== $target) {
                throw new \InvalidArgumentException('Die ID der Definition muss dem Ziel entsprechen.');
            }
        } elseif ($kind === 'profile') {
            $config = ProfileRepository::normalize(['id' => $target] + $config);
        } else {
            throw new \InvalidArgumentException('Art unbekannt.');
        }
        $json = (string) json_encode($config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (strlen($json) > 500000) {
            throw new \InvalidArgumentException('Entwurf zu groß.');
        }
        $hash = self::hash($config);
        $st = $this->pdo->prepare('SELECT config_hash, version FROM eng_drafts WHERE run_id = ? ORDER BY version DESC LIMIT 1');
        $st->execute([$runId]);
        $last = $st->fetch(\PDO::FETCH_ASSOC);
        if ($last && $last['config_hash'] === $hash) {
            return $this->draftBy($runId, (int) $last['version']); // unverändert: keine neue Version
        }
        $v = $last ? (int) $last['version'] + 1 : 1;
        $this->pdo->prepare("UPDATE eng_drafts SET status = 'superseded' WHERE run_id = ? AND target_kind = ? AND target_key = ? AND status IN ('draft','tested','submitted')")->execute([$runId, $kind, mb_substr($target, 0, 60)]); // eine neue Version ersetzt frühere, auch bereits eingereichte
        $this->pdo->prepare('INSERT INTO eng_drafts (run_id, version, target_kind, target_key, config, config_hash, parent_hash, created_at, base_version, proposal) VALUES (?,?,?,?,?,?,?,?,?,?)') // base_version/proposal: Bindung eines Regelantrags an die Catalog-Revision (ADR-CONNECT-022)
            ->execute([$runId, $v, $kind, mb_substr($target, 0, 60), $json, $hash, $last['config_hash'] ?? null, ($this->now)()->format('Y-m-d H:i:s'), $baseVersion, $proposal === null ? null : (string) json_encode($proposal, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
        return $this->draftBy($runId, $v);
    }

    /** @return array<string,mixed> */
    public function draftBy(string $runId, int $version): array
    {
        $st = $this->pdo->prepare('SELECT * FROM eng_drafts WHERE run_id = ? AND version = ?');
        $st->execute([$runId, $version]);
        $d = $st->fetch(\PDO::FETCH_ASSOC);
        if (!$d) {
            throw new \InvalidArgumentException('Entwurf nicht gefunden.');
        }
        $d['config'] = json_decode((string) $d['config'], true);
        return $d;
    }

    /** Unveränderlicher Bericht; Gesamturteil = schlechtester Befund (kein Durchschnitt). @param array<string,mixed> $metrics @param list<array{id:string,verdict:string,critical?:bool}> $findings */
    public function saveReport(int $draftId, string $kind, array $metrics, array $findings): array
    {
        $st = $this->pdo->prepare('SELECT config_hash FROM eng_drafts WHERE id = ?');
        $st->execute([$draftId]);
        $ch = $st->fetchColumn();
        if (!is_string($ch)) {
            throw new \InvalidArgumentException('Entwurf nicht gefunden.');
        }
        $verdict = 'pass';
        foreach ($findings as $f) {
            if (!in_array($f['verdict'] ?? '', self::VERDICTS, true)) {
                throw new \InvalidArgumentException('Urteil unbekannt.');
            }
            if ($f['verdict'] === 'fail' || !empty($f['critical'])) {
                $verdict = 'fail';
            } elseif ($f['verdict'] === 'warn' && in_array($verdict, ['pass', 'unknown'], true)) {
                $verdict = 'warn'; // nichtkritische Warnung: blockiert nicht, braucht aber eine ausdrückliche Administratorentscheidung
            } elseif ($f['verdict'] === 'unknown' && $verdict === 'pass') {
                $verdict = 'unknown';
            }
        }
        $m = (string) json_encode($metrics);
        $f = (string) json_encode($findings);
        $rh = hash('sha256', $ch . $kind . $verdict . $m . $f);
        $this->pdo->prepare('INSERT INTO eng_reports (draft_id, config_hash, kind, verdict, metrics, findings, report_hash, created_at) VALUES (?,?,?,?,?,?,?,?)')
            ->execute([$draftId, $ch, $kind, $verdict, $m, $f, $rh, ($this->now)()->format('Y-m-d H:i:s')]);
        return ['verdict' => $verdict, 'reportHash' => $rh, 'configHash' => $ch];
    }

    /** Offene nichtkritische Warnungen (Urteil „warn“) der neuesten Berichte zur aktuellen Konfiguration. @return list<array{report:string,id:string,detail:string}> */
    public function warnings(int $draftId, string $configHash): array
    {
        $st = $this->pdo->prepare('SELECT kind, findings FROM eng_reports WHERE draft_id = ? AND config_hash = ? ORDER BY id DESC');
        $st->execute([$draftId, $configHash]);
        $seen = [];
        $out = [];
        foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            if (isset($seen[$r['kind']])) {
                continue;
            }
            $seen[$r['kind']] = true;
            foreach ((array) json_decode((string) $r['findings'], true) as $f) {
                if (($f['verdict'] ?? '') === 'warn' && empty($f['critical'])) {
                    $out[] = ['report' => (string) $r['kind'], 'id' => (string) ($f['id'] ?? ''), 'detail' => (string) ($f['detail'] ?? '')];
                }
            }
        }
        return $out;
    }

    /** @return array<string,array<string,mixed>> Entscheidungen zur aktuellen Konfiguration, je Befund-ID */
    public function waivers(int $draftId, string $configHash): array
    {
        $st = $this->pdo->prepare('SELECT finding_id, reason, decided_by, created_at FROM eng_waivers WHERE draft_id = ? AND config_hash = ?');
        $st->execute([$draftId, $configHash]);
        $out = [];
        foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $out[(string) $r['finding_id']] = $r;
        }
        return $out;
    }

    /** Auswahl der Begründungen für das Akzeptieren nichtkritischer Warnungen (Code → protokollierter Text); kein Freitext. */
    public const WAIVER_REASONS = [
        'source_rarely_updated' => 'Quelle wird laut Betreiber nur selten aktualisiert; die Aktualitätsgrenze passt nicht zur Quelle.',
        'historical_source' => 'Historische Quelle: ein Alter über der Grenze ist fachlich erwartet.',
        'regulation_cross_season' => 'Regelwerk gilt saisonübergreifend bis zur nächsten Änderung.',
        'fixed_in_next_version' => 'Wird in einer Folgeversion der Konfiguration nachgebessert.',
        'dev_test_only' => 'Nur Testkonfiguration in der Entwicklungsumgebung, keine produktive Wirkung.',
    ];

    /** Nichtkritische Warnung ausdrücklich akzeptieren: nur Urteil „warn“ (nie fail/critical/Sicherheit/Runtime), Begründung Pflicht, gebunden an den Hash. */
    public function waive(int $draftId, string $configHash, string $findingId, string $reason, string $admin): void
    {
        $d = $this->draftById($draftId);
        if ((string) $d['config_hash'] !== $configHash) {
            throw new \InvalidArgumentException('stale_hash: Die Konfiguration hat sich geändert; bitte neu laden.');
        }
        $reason = trim($reason);
        if (mb_strlen($reason) < 10) {
            throw new \InvalidArgumentException('Begründung erforderlich (mindestens 10 Zeichen).');
        }
        $match = array_values(array_filter($this->warnings($draftId, $configHash), static fn($w) => $w['id'] === $findingId));
        if ($match === []) {
            throw new \InvalidArgumentException('not_waivable: Nur offene nichtkritische Warnungen lassen sich akzeptieren; Fehler, Sicherheits- und Laufzeitbefunde bleiben blockierend.');
        }
        $this->pdo->prepare('INSERT IGNORE INTO eng_waivers (draft_id, config_hash, finding_id, reason, decided_by, created_at) VALUES (?,?,?,?,?,?)')
            ->execute([$draftId, $configHash, mb_substr($findingId, 0, 120), mb_substr($reason, 0, 400), mb_substr($admin, 0, 64), ($this->now)()->format('Y-m-d H:i:s')]);
    }

    /** Einreichen nur mit Bericht zur aktuellen Konfiguration und ohne fail. @return array<string,mixed> */
    public function submit(int $draftId): array
    {
        $d = $this->draftById($draftId);
        $a = (new EngineeringReadiness($this->pdo))->assess($draftId, (string) $d['config_hash']);
        if (in_array('missing_report', $a['submitBlockers'], true)) {
            throw new \InvalidArgumentException('missing_report: Ohne Qualitätsbericht zur aktuellen Konfiguration kein Freigabeantrag.');
        }
        if ($a['submitBlockers'] !== []) { // ein fehlgeschlagener Bericht JEDER Art blockiert, nicht nur der zuletzt gespeicherte
            throw new \InvalidArgumentException('quality_gate_failed: Kritische Befunde blockieren den Freigabeantrag (' . implode(', ', $a['submitBlockers']) . ').');
        }
        $st = $this->pdo->prepare('SELECT verdict FROM eng_reports WHERE draft_id = ? AND config_hash = ? ORDER BY id DESC LIMIT 1');
        $st->execute([$draftId, $d['config_hash']]);
        $v = (string) $st->fetchColumn();
        $this->pdo->prepare("UPDATE eng_drafts SET status = 'submitted' WHERE id = ?")->execute([$draftId]);
        return ['draftId' => $draftId, 'status' => 'submitted', 'verdict' => $v, 'configHash' => $d['config_hash'], 'assessment' => $a];
    }

    /** Entscheidung des Administrators, gebunden an den geprüften Hash. */
    public function decide(int $draftId, string $decision, string $admin, string $configHash, string $note = ''): array
    {
        if (!in_array($decision, ['approved', 'rejected', 'rework'], true)) {
            throw new \InvalidArgumentException('Entscheidung unbekannt.');
        }
        $d = $this->draftById($draftId);
        if ($d['status'] !== 'submitted') {
            throw new \InvalidArgumentException('Nur eingereichte Entwürfe können entschieden werden.');
        }
        if (!hash_equals($d['config_hash'], $configHash)) {
            throw new \InvalidArgumentException('hash_mismatch: Die Konfiguration hat sich seit der Prüfung geändert; erneute Prüfung nötig.');
        }
        $this->pdo->prepare('INSERT INTO eng_approvals (draft_id, config_hash, decision, decided_by, note, decided_at) VALUES (?,?,?,?,?,?)')
            ->execute([$draftId, $configHash, $decision, mb_substr($admin, 0, 64), mb_substr($note, 0, 300), ($this->now)()->format('Y-m-d H:i:s')]);
        $this->pdo->prepare('UPDATE eng_drafts SET status = ? WHERE id = ?')->execute([$decision, $draftId]);
        return ['draftId' => $draftId, 'status' => $decision];
    }

    /** @return array<string,mixed> */
    public function draftById(int $id): array
    {
        $st = $this->pdo->prepare('SELECT * FROM eng_drafts WHERE id = ?');
        $st->execute([$id]);
        $d = $st->fetch(\PDO::FETCH_ASSOC);
        if (!$d) {
            throw new \InvalidArgumentException('Entwurf nicht gefunden.');
        }
        return $d;
    }

    public static function hash(mixed $v): string
    {
        return hash('sha256', (string) json_encode(self::canon($v), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private static function canon(mixed $v): mixed
    {
        if (!is_array($v)) {
            return $v;
        }
        $v = array_map(self::canon(...), $v);
        if (!array_is_list($v)) {
            ksort($v);
        }
        return $v;
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private function shape(array $row): array
    {
        return ['id' => $row['id'], 'goal' => $row['goal'], 'state' => $row['state'], 'iteration' => (int) $row['iteration'], 'budget' => json_decode((string) $row['budget'], true), 'used' => json_decode((string) $row['used'], true), 'finding' => $row['finding'], 'updatedAt' => $row['updated_at']];
    }

    private static function ulid(): string
    {
        $c = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
        $s = '';
        for ($i = 0; $i < 26; $i++) {
            $s .= $c[random_int(0, 31)];
        }
        return $s;
    }
}
