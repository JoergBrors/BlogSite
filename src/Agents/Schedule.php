<?php
declare(strict_types=1);

namespace BlogSite\Agents;

use DateTimeImmutable as D;
use DateTimeZone;

/**
 * Zeitfenster für Agentenläufe. Alle Instanten in UTC; "daily" wird in der konfigurierten Zeitzone (Standard Europe/Berlin) interpretiert.
 * Sommerzeit: eine nicht existierende Ortszeit (Vorstellen der Uhr) läuft zur nächsten gültigen Zeit; eine doppelte (Zurückstellen) läuft nur einmal, beim ersten Auftreten.
 */
final class Schedule
{
    /** @return array{kind:string,time?:string,days?:list<int>,minutes?:int} */
    public static function validate(mixed $s): array
    {
        if (!is_array($s) || !isset($s['kind'])) {
            throw new \InvalidArgumentException('Zeitplan fehlt.');
        }
        if ($s['kind'] === 'manual') {
            return ['kind' => 'manual'];
        }
        if ($s['kind'] === 'interval') {
            $m = $s['minutes'] ?? null;
            if (!is_int($m) || $m < 15 || $m > 1440 || 1440 % $m !== 0) {
                throw new \InvalidArgumentException('Intervall: 15–1440 Minuten, muss 24 Stunden teilen.');
            }
            return ['kind' => 'interval', 'minutes' => $m];
        }
        if ($s['kind'] === 'daily') {
            $t = $s['time'] ?? null;
            $days = $s['days'] ?? [1, 2, 3, 4, 5, 6, 7];
            if (!is_string($t) || preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t) !== 1) {
                throw new \InvalidArgumentException('Uhrzeit im Format HH:MM nötig.');
            }
            if (!is_array($days) || !array_is_list($days) || $days === [] || array_filter($days, static fn($x) => !is_int($x) || $x < 1 || $x > 7)) {
                throw new \InvalidArgumentException('Wochentage 1 (Mo) bis 7 (So).');
            }
            $days = array_values(array_unique($days));
            sort($days);
            return ['kind' => 'daily', 'time' => $t, 'days' => $days];
        }
        throw new \InvalidArgumentException('Zeitplan-Art unbekannt.');
    }

    /** Neuestes Fenster ≤ $now (UTC) oder null. */
    public static function latest(array $s, D $now, DateTimeZone $tz): ?D
    {
        return match ($s['kind']) {
            'interval' => self::intervalWindow($now, $s['minutes'], false),
            'daily' => self::dailyWindow($s, $now, $tz, -1),
            default => null,
        };
    }

    /** Nächstes Fenster > $now (UTC) oder null. */
    public static function next(array $s, D $now, DateTimeZone $tz): ?D
    {
        return match ($s['kind']) {
            'interval' => self::intervalWindow($now, $s['minutes'], true),
            'daily' => self::dailyWindow($s, $now, $tz, 1),
            default => null,
        };
    }

    private static function intervalWindow(D $now, int $minutes, bool $next): D
    {
        $step = $minutes * 60;
        $t = intdiv($now->getTimestamp(), $step) * $step + ($next ? $step : 0);
        return (new D('@' . $t))->setTimezone(new DateTimeZone('UTC'));
    }

    private static function dailyWindow(array $s, D $now, DateTimeZone $tz, int $dir): ?D
    {
        [$h, $m] = array_map('intval', explode(':', $s['time']));
        $local = $now->setTimezone($tz)->setTime(0, 0);
        for ($i = 0; $i <= 9; $i++) {
            $day = $local->modify(($dir * $i) . ' days');
            if (!in_array((int) $day->format('N'), $s['days'], true)) {
                continue;
            }
            $wall = $day->format('Y-m-d') . sprintf(' %02d:%02d:00', $h, $m);
            $c = (new D($wall, $tz))->setTimezone(new DateTimeZone('UTC'));
            $early = $c->modify('-1 hour'); // doppelte Ortszeit beim Zurückstellen: PHP wählt die spätere, wir das erste Auftreten
            if ($early->setTimezone($tz)->format('Y-m-d H:i:s') === $wall) {
                $c = $early;
            }
            if ($dir < 0 ? $c <= $now : $c > $now) {
                return $c;
            }
        }
        return null;
    }
}
