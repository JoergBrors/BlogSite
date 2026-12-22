<?php
declare(strict_types=1);

namespace BlogSite\Security;

use PDO;

/** Lesezugriff auf das Audit (nur Rolle Auditor). Reine Auswertung: schreibt nichts, ändert nichts, enthält keine Inhalte. */
final class AuditReader
{
    public const OUTCOMES = ['success', 'failure', 'denied'];
    public const PAGE = 50;

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @param array{type?:string,outcome?:string,actor?:string,from?:string,to?:string} $f
     * @return array{rows:list<array<string,mixed>>, next:?int}
     */
    public function search(array $f, ?int $beforeId = null): array
    {
        [$where, $args] = $this->conditions($f);
        if ($beforeId !== null) {
            $where[] = 'id < ?';
            $args[] = $beforeId;
        }
        $sql = 'SELECT id, at_utc, type, outcome, actor_oid, object_id, ip_hash, detail FROM audit_events' . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY id DESC LIMIT ' . (self::PAGE + 1);
        $st = $this->pdo->prepare($sql);
        $st->execute($args);
        $rows = $st->fetchAll();
        $next = null;
        if (count($rows) > self::PAGE) {
            array_pop($rows);
            $next = (int) end($rows)['id'];
        }
        return ['rows' => $rows, 'next' => $next];
    }

    public const EXPORT_MAX = 10000;

    /** Gefilterter Export (neueste zuerst, höchstens EXPORT_MAX Zeilen). @return \Generator<array<string,mixed>> */
    public function export(array $f): \Generator
    {
        [$where, $args] = $this->conditions($f);
        $st = $this->pdo->prepare('SELECT id, at_utc, type, outcome, actor_oid, object_id, ip_hash, detail FROM audit_events' . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY id DESC LIMIT ' . self::EXPORT_MAX);
        $st->execute($args);
        while ($row = $st->fetch()) {
            yield $row;
        }
    }

    /** Eine CSV-Zelle: Formelzeichen am Anfang werden entschärft (CSV-Injection in Tabellenkalkulationen). */
    public static function csvCell(mixed $v): string
    {
        $s = (string) ($v ?? '');
        return $s !== '' && strpbrk($s[0], "=+-@\t\r") !== false ? "'" . $s : $s;
    }

    /** @return array{0:list<string>,1:list<mixed>} */
    private function conditions(array $f): array
    {
        $where = [];
        $args = [];
        // Ungültige Filterwerte liefern bewusst nichts (statt stillschweigend alles).
        if (($f['type'] ?? '') !== '' && !preg_match('/^[a-z0-9._-]{1,60}$/', $f['type'])) {
            $where[] = '1 = 0';
        } elseif (($f['type'] ?? '') !== '') {
            $where[] = 'type LIKE ?';
            $args[] = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $f['type']) . '%';
        }
        if (in_array($f['outcome'] ?? '', self::OUTCOMES, true)) {
            $where[] = 'outcome = ?';
            $args[] = $f['outcome'];
        } elseif (($f['outcome'] ?? '') !== '') {
            $where[] = '1 = 0';
        }
        if (($f['actor'] ?? '') !== '' && !preg_match('/^[A-Za-z0-9._-]{1,64}$/', $f['actor'])) {
            $where[] = '1 = 0';
        } elseif (($f['actor'] ?? '') !== '') {
            $where[] = 'actor_oid = ?';
            $args[] = $f['actor'];
        }
        foreach (['from' => '>= ?', 'to' => '< ?'] as $k => $op) {
            $d = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) ($f[$k] ?? ''));
            if ($d && $d->format('Y-m-d') === $f[$k]) {
                $where[] = 'at_utc ' . $op;
                $args[] = ($k === 'to' ? $d->modify('+1 day') : $d)->format('Y-m-d H:i:s');
            } elseif (($f[$k] ?? '') !== '') {
                $where[] = '1 = 0';
            }
        }
        return [$where, $args];
    }

    /** @return list<array{type:string,outcome:string,n:int}> Häufigkeiten der letzten 24 Stunden für auffällige Ereignisse */
    public function summary(\DateTimeImmutable $now, int $limit = 15): array
    {
        $st = $this->pdo->prepare("SELECT type, outcome, COUNT(*) AS n FROM audit_events WHERE at_utc >= ? AND outcome <> 'success' GROUP BY type, outcome ORDER BY n DESC LIMIT " . max(1, min(500, $limit)));
        $st->execute([$now->setTimezone(new \DateTimeZone('UTC'))->modify('-24 hours')->format('Y-m-d H:i:s')]);
        return array_map(static fn($r) => ['type' => $r['type'], 'outcome' => $r['outcome'], 'n' => (int) $r['n']], $st->fetchAll());
    }
}
