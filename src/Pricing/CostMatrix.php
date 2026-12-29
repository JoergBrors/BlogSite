<?php
declare(strict_types=1);

namespace BlogSite\Pricing;

use PDO;

/**
 * Kostenmatrix der KI-Anbieter (ADR-AI-007): öffentliche Listenpreise als reine Daten (JSON, keine Zugangsdaten, kein Code).
 * Zentral einspielen, versionieren und an Agents ausliefern. Die Matrix ändert keine Kostenerfassung; sie dient der Transparenz.
 */
final class CostMatrix
{
    public const MAX_BYTES = 1_048_576;
    public const KEEP = 20;
    private const CONF = ['page', 'summary', 'api', 'manual'];
    private const PRICE_KEYS = ['input', 'output', 'cachedInput', 'cacheWrite5m', 'cacheWrite1h', 'cacheRead', 'storagePerMTokPerHour', 'usd'];

    public function __construct(private readonly PDO $pdo, private readonly \Closure $now)
    {
    }

    /**
     * @return array{errors:list<string>,warnings:list<string>,doc:?array<string,mixed>,models:int}
     */
    public static function validate(string $json): array
    {
        $e = [];
        $w = [];
        if (strlen($json) > self::MAX_BYTES) {
            return ['errors' => ['Datei größer als 1 MB.'], 'warnings' => [], 'doc' => null, 'models' => 0];
        }
        $d = json_decode($json, true, 12);
        if (!is_array($d) || array_is_list($d)) {
            return ['errors' => ['Kein gültiges JSON-Objekt.'], 'warnings' => [], 'doc' => null, 'models' => 0];
        }
        if (($d['schemaVersion'] ?? null) !== 1) {
            $e[] = 'schemaVersion muss 1 sein.';
        }
        if (!is_string($d['currency'] ?? null) || preg_match('/^[A-Z]{3}$/', $d['currency']) !== 1) {
            $e[] = 'currency: dreistelliger Code wie USD.';
        }
        if (!is_string($d['retrievedAt'] ?? null) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $d['retrievedAt']) !== 1 || !checkdate((int) substr($d['retrievedAt'], 5, 2), (int) substr($d['retrievedAt'], 8, 2), (int) substr($d['retrievedAt'], 0, 4))) {
            $e[] = 'retrievedAt: Datum JJJJ-MM-TT.';
        }
        $src = [];
        foreach ((array) ($d['sources'] ?? []) as $i => $s) {
            if (!is_array($s) || !is_string($s['id'] ?? null) || preg_match('/^[a-z0-9][a-z0-9-]{1,39}$/', $s['id']) !== 1 || !is_string($s['url'] ?? null) || preg_match('#^https://[^\s]{4,300}$#', $s['url']) !== 1) {
                $e[] = "sources[$i]: id (a–z, 0–9, -) und https-Adresse nötig.";
                continue;
            }
            $src[$s['id']] = true;
        }
        if (!$src) {
            $e[] = 'sources: mindestens eine Quelle mit https-Adresse.';
        }
        $models = 0;
        $prov = $d['providers'] ?? null;
        if (!is_array($prov) || $prov === [] || array_is_list($prov) || count($prov) > 20) {
            $e[] = 'providers: Objekt mit 1–20 Anbietern.';
            $prov = [];
        }
        foreach ($prov as $pk => $p) {
            if (preg_match('/^[a-z0-9][a-z0-9_-]{1,29}$/', (string) $pk) !== 1 || !is_array($p) || !is_array($p['models'] ?? null) || !array_is_list($p['models']) || count($p['models']) > 500) {
                $e[] = "providers.$pk: Name a–z, 0–9, -, _ und models (Liste, höchstens 500).";
                continue;
            }
            $seen = [];
            foreach ($p['models'] as $i => $m) {
                $at = "providers.$pk.models[$i]";
                if (!is_array($m) || !is_string($m['id'] ?? null) || preg_match('/^[A-Za-z0-9][A-Za-z0-9._:\/ -]{0,119}$/', $m['id']) !== 1) {
                    $e[] = "$at: id fehlt oder ungültig.";
                    continue;
                }
                if (isset($seen[strtolower($m['id'])])) {
                    $e[] = "$at: id {$m['id']} doppelt.";
                }
                $seen[strtolower($m['id'])] = true;
                if (!is_string($m['source'] ?? null) || !isset($src[$m['source']])) {
                    $e[] = "$at: source verweist auf keine vorhandene Quelle.";
                }
                if (!in_array($m['confidence'] ?? null, self::CONF, true)) {
                    $e[] = "$at: confidence muss " . implode('|', self::CONF) . ' sein.';
                }
                if (!isset($m['prices']) && !isset($m['priceText'])) {
                    $e[] = "$at: prices oder priceText nötig.";
                }
                foreach (self::numbers($m['prices'] ?? []) as $path => $v) {
                    $max = str_ends_with((string) $path, 'Tokens') ? 100000000 : 100000; // Token-Schwellen sind Mengen, keine Preise
                    if (!is_int($v) && !is_float($v) || !is_finite((float) $v) || $v < 0 || $v > $max) {
                        $e[] = "$at.prices.$path: Zahl 0–$max nötig.";
                    }
                }
                $s = $m['prices']['standard'] ?? null;
                $b = $m['prices']['batch'] ?? null;
                if (is_array($s) && isset($s['input'], $s['output']) && is_numeric($s['input']) && is_numeric($s['output']) && $s['output'] < $s['input'] && ($m['modality'] ?? 'text') !== 'embedding') {
                    $w[] = "$at ({$m['id']}): Ausgabe günstiger als Eingabe – bitte prüfen.";
                }
                if (is_array($s) && is_array($b) && isset($b['input'], $s['input']) && is_numeric($b['input']) && is_numeric($s['input']) && $b['input'] > $s['input']) {
                    $w[] = "$at ({$m['id']}): Batch teurer als Standard – bitte prüfen.";
                }
                $models++;
            }
        }
        if ($models === 0 && !$e) {
            $e[] = 'Keine Modelle enthalten.';
        }
        return ['errors' => array_slice($e, 0, 30), 'warnings' => array_slice($w, 0, 30), 'doc' => $e ? null : $d, 'models' => $models];
    }

    /** @return array<string,mixed> flache Liste aller Werte unter Schlüsseln (nur Zahlen und Zeichenketten geprüft) */
    private static function numbers(mixed $v, string $path = ''): array
    {
        if (!is_array($v)) {
            return $path === '' ? [] : [$path => $v];
        }
        $o = [];
        foreach ($v as $k => $x) {
            $p = $path === '' ? (string) $k : $path . '.' . $k;
            if (is_array($x)) {
                $o += self::numbers($x, $p);
            } elseif (is_int($x) || is_float($x) || in_array((string) $k, self::PRICE_KEYS, true)) {
                $o[$p] = $x; // Zahlen und alle bekannten Preisfelder (auch Texte/null dort) prüfen; freie Texte (notes, rule, from) bleiben frei
            }
        }
        return $o;
    }

    /** @return array{version:int,checksum:string,duplicate:bool,warnings:list<string>,models:int} @throws \InvalidArgumentException */
    public function save(string $json, string $by): array
    {
        $json = trim($json);
        $v = self::validate($json);
        if ($v['errors']) {
            throw new \InvalidArgumentException(implode(' ', array_slice($v['errors'], 0, 5)) . (count($v['errors']) > 5 ? ' … (' . count($v['errors']) . ' Fehler)' : ''));
        }
        $sum = hash('sha256', $json);
        $act = $this->current();
        if ($act && $act['checksum'] === $sum) {
            return ['version' => $act['version'], 'checksum' => $sum, 'duplicate' => true, 'warnings' => $v['warnings'], 'models' => $v['models']];
        }
        $t = gmdate('Y-m-d H:i:s', ($this->now)()->getTimestamp());
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('INSERT INTO cost_matrix_versions (checksum, retrieved_at, size_bytes, models, doc, created_by, created_at) VALUES (?,?,?,?,?,?,?)')
                ->execute([$sum, $v['doc']['retrievedAt'], strlen($json), $v['models'], $json, mb_substr($by, 0, 64), $t]);
            $no = (int) $this->pdo->lastInsertId();
            $this->setActive($no, $by, $t);
            $keep = $this->pdo->query('SELECT version_no FROM cost_matrix_versions ORDER BY version_no DESC LIMIT ' . self::KEEP)->fetchAll(PDO::FETCH_COLUMN);
            if (count($keep) === self::KEEP) {
                $this->pdo->prepare('DELETE FROM cost_matrix_versions WHERE version_no < ? AND version_no <> ?')->execute([(int) min($keep), $no]);
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
        return ['version' => $no, 'checksum' => $sum, 'duplicate' => false, 'warnings' => $v['warnings'], 'models' => $v['models']];
    }

    private function setActive(int $no, string $by, string $t): void
    {
        $this->pdo->prepare('INSERT INTO cost_matrix_state (id, active_version, changed_by, changed_at) VALUES (1,?,?,?) ON DUPLICATE KEY UPDATE active_version = VALUES(active_version), changed_by = VALUES(changed_by), changed_at = VALUES(changed_at)')
            ->execute([$no, mb_substr($by, 0, 64), $t]);
    }

    /** @throws \InvalidArgumentException */
    public function activate(int $no, string $by): void
    {
        $st = $this->pdo->prepare('SELECT 1 FROM cost_matrix_versions WHERE version_no = ?');
        $st->execute([$no]);
        if ($st->fetchColumn() === false) {
            throw new \InvalidArgumentException('Version nicht gefunden.');
        }
        $this->setActive($no, $by, gmdate('Y-m-d H:i:s', ($this->now)()->getTimestamp()));
    }

    /** @return array{version:int,checksum:string,retrievedAt:string,models:int,size:int,createdAt:string,createdBy:string,json:string}|null aktive Version */
    public function current(): ?array
    {
        $r = $this->pdo->query('SELECT v.* FROM cost_matrix_state s JOIN cost_matrix_versions v ON v.version_no = s.active_version WHERE s.id = 1')->fetch();
        return $r ? $this->row($r, true) : null;
    }

    /** @param array<string,mixed> $r @return array<string,mixed> */
    private function row(array $r, bool $doc): array
    {
        return ['version' => (int) $r['version_no'], 'checksum' => (string) $r['checksum'], 'retrievedAt' => (string) $r['retrieved_at'], 'models' => (int) $r['models'], 'size' => (int) $r['size_bytes'], 'createdAt' => (string) $r['created_at'], 'createdBy' => (string) $r['created_by']] + ($doc ? ['json' => (string) $r['doc']] : []);
    }

    /** @return list<array<string,mixed>> Versionen ohne Dokument, neueste zuerst */
    public function versions(): array
    {
        $a = $this->pdo->query('SELECT active_version FROM cost_matrix_state WHERE id = 1')->fetchColumn();
        $out = [];
        foreach ($this->pdo->query('SELECT version_no, checksum, retrieved_at, size_bytes, models, created_by, created_at FROM cost_matrix_versions ORDER BY version_no DESC LIMIT ' . self::KEEP)->fetchAll() as $r) {
            $out[] = $this->row($r, false) + ['active' => (int) $r['version_no'] === (int) $a];
        }
        return $out;
    }

    /** Agent meldet seinen Stand (Prüfsumme der Datei, die er verwendet; leer = mitgelieferte). */
    public function seen(int $conn, string $have): void
    {
        $have = preg_match('/^[0-9a-f]{64}$/', $have) === 1 ? $have : '';
        $this->pdo->prepare('INSERT INTO cost_matrix_seen (connection_id, checksum, seen_at) VALUES (?,?,?) ON DUPLICATE KEY UPDATE checksum = VALUES(checksum), seen_at = VALUES(seen_at)')
            ->execute([$conn, $have, gmdate('Y-m-d H:i:s', ($this->now)()->getTimestamp())]);
    }

    /** @return list<array{name:string,status:string,checksum:string,version:?int,seenAt:string}> */
    public function runtimes(): array
    {
        $ver = [];
        foreach ($this->pdo->query('SELECT version_no, checksum FROM cost_matrix_versions')->fetchAll() as $r) {
            $ver[(string) $r['checksum']] = (int) $r['version_no'];
        }
        $out = [];
        foreach ($this->pdo->query("SELECT c.name, c.status, s.checksum, s.seen_at FROM cost_matrix_seen s JOIN connect_connections c ON c.id = s.connection_id WHERE c.status <> 'revoked' ORDER BY c.name")->fetchAll() as $r) {
            $out[] = ['name' => (string) $r['name'], 'status' => (string) $r['status'], 'checksum' => (string) $r['checksum'], 'version' => $ver[(string) $r['checksum']] ?? null, 'seenAt' => (string) $r['seen_at']];
        }
        return $out;
    }

    /** Antwort auf die Agent-Anfrage op=pricing. @return array<string,mixed> */
    public function forAgent(int $conn, string $have): array
    {
        $this->seen($conn, $have);
        $cur = $this->current();
        if (!$cur) {
            return ['pricing' => null];
        }
        if ($cur['checksum'] === $have) {
            return ['pricing' => ['unchanged' => true, 'checksum' => $cur['checksum'], 'version' => $cur['version']]];
        }
        return ['pricing' => ['checksum' => $cur['checksum'], 'version' => $cur['version'], 'retrievedAt' => $cur['retrievedAt'], 'json' => $cur['json']]];
    }
}
