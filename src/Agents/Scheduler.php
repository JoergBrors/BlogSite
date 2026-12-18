<?php
declare(strict_types=1);

namespace BlogSite\Agents;

use DateTimeZone;
use PDO;

/**
 * Erzeugt fällige Jobs. Kein Daemon: wird von GitHub Actions, optional STRATO-Cron oder manuell per authentifiziertem Aufruf angestoßen.
 * Catch-up-Regel: pro Agent höchstens das neueste fällige Fenster, und nur innerhalb von catchup_minutes; ältere verpasste Fenster verfallen.
 */
final class Scheduler
{
    public function __construct(private readonly PDO $pdo, private readonly \Closure $now, private readonly DateTimeZone $tz)
    {
    }

    /** @return int Anzahl neu erzeugter Jobs */
    public function tick(): int
    {
        $queue = new JobQueue($this->pdo, $this->now);
        $now = ($this->now)();
        $created = 0;
        foreach ((new Registry($this->pdo, $this->now))->all() as $a) {
            if (!$a['enabled']) {
                continue;
            }
            $d = $a['definition'];
            $w = Schedule::latest($d['schedule'], $now, $this->tz);
            if ($w === null || $now->getTimestamp() - $w->getTimestamp() > $d['catchup_minutes'] * 60) {
                continue;
            }
            $created += $queue->enqueue($a['id'], $a['current_version'], 'schedule', $w, $d['max_attempts']) !== null ? 1 : 0;
        }
        return $created;
    }

    /** Manueller Trigger (nur Admin). */
    public function trigger(int $agentId): ?int
    {
        $a = array_values(array_filter((new Registry($this->pdo, $this->now))->all(), static fn($x) => $x['id'] === $agentId));
        if (!$a || !$a[0]['enabled']) {
            return null;
        }
        return (new JobQueue($this->pdo, $this->now))->enqueue($agentId, $a[0]['current_version'], 'manual', null, $a[0]['definition']['max_attempts']);
    }
}
