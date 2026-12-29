<?php
declare(strict_types=1);

namespace BlogSite\Connect;

use PDO;

/**
 * Cockpit zurücksetzen: Der aktuelle Stand gemeldeter Fehler (fehlgeschlagene Übertragungen je Runtime, offene Prüfungen) wird als Basislinie
 * quittiert. Angezeigt wird nur, was darüber hinausgeht; neue Fehler erscheinen also wieder. Es wird nichts gelöscht und am Agent nichts verändert.
 * Sinkt der gemeldete Wert unter die Basislinie, wird sie mitgesenkt, damit spätere Fehler nicht verdeckt bleiben.
 */
final class CockpitAck
{
    public function __construct(private readonly PDO $pdo, private readonly \Closure $now)
    {
    }

    /** @return array<string,array{baseline:int,at:string,by:string}> */
    public function all(): array
    {
        try {
            $out = [];
            foreach ($this->pdo->query('SELECT ack_key, baseline, acked_at, acked_by FROM cockpit_acks')->fetchAll() as $r) {
                $out[(string) $r['ack_key']] = ['baseline' => (int) $r['baseline'], 'at' => (string) $r['acked_at'], 'by' => (string) $r['acked_by']];
            }
            return $out;
        } catch (\PDOException) { // Migration 058 noch nicht angewendet: nichts quittiert
            return [];
        }
    }

    /** Wirksamer Wert: gemeldeter Wert abzüglich Basislinie; senkt die Basislinie, wenn der Wert darunter fällt. */
    public function effective(string $key, int $raw, array $acks): int
    {
        $b = $acks[$key]['baseline'] ?? 0;
        if ($b > $raw) {
            try {
                $this->pdo->prepare('UPDATE cockpit_acks SET baseline = ? WHERE ack_key = ?')->execute([$raw, $key]);
            } catch (\PDOException) {
            }
            $b = $raw;
        }
        return max(0, $raw - $b);
    }

    /** Aktuellen Stand quittieren. @param array<string,int> $current Schlüssel => gemeldeter Wert */
    public function reset(array $current, string $oid): int
    {
        $n = 0;
        $st = $this->pdo->prepare('INSERT INTO cockpit_acks (ack_key, baseline, acked_by, acked_at) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE baseline = VALUES(baseline), acked_by = VALUES(acked_by), acked_at = VALUES(acked_at)');
        foreach ($current as $k => $v) {
            if (preg_match('/^[a-z_]+(:\d{1,9})?$/', $k) === 1 && $v >= 0) {
                $st->execute([$k, min($v, 1000000), mb_substr($oid, 0, 64), ($this->now)()->format('Y-m-d H:i:s')]);
                $n++;
            }
        }
        return $n;
    }

    /** Gemeldete Rohwerte, die sich quittieren lassen. @return array<string,int> */
    public function currentRaw(): array
    {
        $out = [];
        foreach ($this->pdo->query('SELECT connection_id, outbox_failed FROM connect_runtime')->fetchAll() as $r) {
            $out['outbox_failed:' . (int) $r['connection_id']] = (int) $r['outbox_failed'];
        }
        $rv = (new \BlogSite\Agents\Monitor($this->pdo, $this->now, new \DateTimeZone('UTC')))->reviewSummary();
        $out['review_open'] = (int) $rv['open'];
        return $out;
    }
}
