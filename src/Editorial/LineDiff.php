<?php
declare(strict_types=1);

namespace BlogSite\Editorial;

/** Zeilenweiser Vergleich (LCS) ohne Abhängigkeiten, für die Versionsansicht. */
final class LineDiff
{
    private const MAX_CELLS = 4_000_000;

    /**
     * @param list<string> $a @param list<string> $b
     * @return list<array{op:string,text:string,a:?int,b:?int}> op: '=' gleich, '-' entfernt, '+' neu
     */
    public static function diff(array $a, array $b): array
    {
        $n = count($a);
        $m = count($b);
        $pre = 0;
        while ($pre < $n && $pre < $m && $a[$pre] === $b[$pre]) {
            $pre++;
        }
        $suf = 0;
        while ($suf < $n - $pre && $suf < $m - $pre && $a[$n - 1 - $suf] === $b[$m - 1 - $suf]) {
            $suf++;
        }
        $out = [];
        for ($i = 0; $i < $pre; $i++) {
            $out[] = ['op' => '=', 'text' => $a[$i], 'a' => $i + 1, 'b' => $i + 1];
        }
        $ma = array_slice($a, $pre, $n - $pre - $suf);
        $mb = array_slice($b, $pre, $m - $pre - $suf);
        foreach (self::middle($ma, $mb, $pre) as $row) {
            $out[] = $row;
        }
        for ($k = 0; $k < $suf; $k++) {
            $out[] = ['op' => '=', 'text' => $a[$n - $suf + $k], 'a' => $n - $suf + $k + 1, 'b' => $m - $suf + $k + 1];
        }
        return $out;
    }

    /** @param list<string> $a @param list<string> $b @return list<array{op:string,text:string,a:?int,b:?int}> */
    private static function middle(array $a, array $b, int $off): array
    {
        $n = count($a);
        $m = count($b);
        $rows = [];
        if ($n === 0 || $m === 0 || ($n + 1) * ($m + 1) > self::MAX_CELLS) { // sehr große Änderung: als Ersetzung zeigen
            foreach ($a as $i => $t) {
                $rows[] = ['op' => '-', 'text' => $t, 'a' => $off + $i + 1, 'b' => null];
            }
            foreach ($b as $j => $t) {
                $rows[] = ['op' => '+', 'text' => $t, 'a' => null, 'b' => $off + $j + 1];
            }
            return $rows;
        }
        $l = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
        for ($i = $n - 1; $i >= 0; $i--) {
            for ($j = $m - 1; $j >= 0; $j--) {
                $l[$i][$j] = $a[$i] === $b[$j] ? $l[$i + 1][$j + 1] + 1 : max($l[$i + 1][$j], $l[$i][$j + 1]);
            }
        }
        $i = $j = 0;
        while ($i < $n || $j < $m) {
            if ($i < $n && $j < $m && $a[$i] === $b[$j]) {
                $rows[] = ['op' => '=', 'text' => $a[$i], 'a' => $off + $i + 1, 'b' => $off + $j + 1];
                $i++;
                $j++;
            } elseif ($j < $m && ($i === $n || $l[$i][$j + 1] > $l[$i + 1][$j])) {
                $rows[] = ['op' => '+', 'text' => $b[$j], 'a' => null, 'b' => $off + $j + 1];
                $j++;
            } else {
                $rows[] = ['op' => '-', 'text' => $a[$i], 'a' => $off + $i + 1, 'b' => null];
                $i++;
            }
        }
        return $rows;
    }

    /**
     * Nur Änderungen mit Kontextzeilen; „…“-Zeilen (op '~') markieren ausgelassene Abschnitte.
     * @param list<array{op:string,text:string,a:?int,b:?int}> $rows @return list<array{op:string,text:string,a:?int,b:?int}>
     */
    public static function withContext(array $rows, int $context = 3): array
    {
        $keep = [];
        foreach ($rows as $i => $r) {
            if ($r['op'] !== '=') {
                for ($k = max(0, $i - $context); $k <= min(count($rows) - 1, $i + $context); $k++) {
                    $keep[$k] = true;
                }
            }
        }
        $out = [];
        $skipped = false;
        foreach ($rows as $i => $r) {
            if (isset($keep[$i])) {
                $out[] = $r;
                $skipped = false;
            } elseif (!$skipped) {
                $out[] = ['op' => '~', 'text' => '…', 'a' => null, 'b' => null];
                $skipped = true;
            }
        }
        return $out;
    }
}
