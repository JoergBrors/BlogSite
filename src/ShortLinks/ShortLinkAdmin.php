<?php

declare(strict_types=1);

namespace BlogSite\ShortLinks;

use PDO;

/**
 * Verwaltung der internen Kurzlinks (key_id = 0) für große Bestände (~2 Mio.):
 * Suche über Indizes (Code-Anfang, Adress-Anfang) bzw. begrenzt über "enthält", Blättern per Cursor statt OFFSET, keine COUNT(*)-Abfragen.
 */
final class ShortLinkAdmin
{
    public const PAGE = 25; // LIMIT 26 in den Abfragen = PAGE + 1 (erkennt die Folgeseite)
    public const BULK_MAX = 100;

    /** Code oder Kurzadresse aus der Eingabe herauslösen (z. B. "https://brors.org/au38we8f" → "au38we8f"). */
    public static function codeFrom(string $q): ?string
    {
        $q = strtolower(trim($q));
        if (preg_match('#^https://[^/\s]+/([a-z0-9]{4,16})/?$#', $q, $m) === 1) {
            return $m[1];
        }
        return preg_match('/^[a-z0-9]{4,16}$/', $q) === 1 ? $q : null;
    }

    private static function like(string $s): string
    {
        return addcslashes($s, '\\%_');
    }

    /**
     * @param 'all'|'active'|'off' $status
     * @return array{rows:list<array<string,mixed>>,next:?string,mode:string}
     */
    public static function search(PDO $pdo, string $q, string $status = 'all', ?string $cursor = null, bool $skipCode = false): array
    {
        [$ca, $cc] = self::decode($cursor);
        [$lo, $hi] = match ($status) {
            'active' => [1, 1],
            'off' => [0, 0],
            default => [0, 1],
        };
        $q = trim($q);
        $code = $q === '' ? null : self::codeFrom($q);
        if ($q === '') {
            $mode = 'neueste';
            $st = $pdo->prepare('SELECT code, target, hits, created_at, expires_at, active FROM short_links WHERE key_id = 0 AND active BETWEEN ? AND ? AND (created_at < ? OR (created_at = ? AND code < ?)) ORDER BY created_at DESC, code DESC LIMIT 26');
            $st->execute([$lo, $hi, $ca, $ca, $cc]);
        } elseif (!$skipCode && $code !== null && ($cursor === null || $cursor === '')) {
            // Code-Treffer zuerst und nur über den Primärschlüssel (Anfang des Codes)
            $mode = 'code';
            $st = $pdo->prepare('SELECT code, target, hits, created_at, expires_at, active FROM short_links WHERE key_id = 0 AND active BETWEEN ? AND ? AND code LIKE ? ORDER BY code LIMIT 26');
            $st->execute([$lo, $hi, self::like($code) . '%']);
        } elseif (!str_starts_with(strtolower($q), 'https://') && $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            // Textsuche in der Ziel-Adresse über den FULLTEXT-Index (Wörter, das letzte als Anfang); bei zu allgemeinen Begriffen bricht die Datenbank nach 3 s ab
            $mode = 'adresse-wort';
            $ft = self::fulltext($q);
            if ($ft === '') {
                throw new \InvalidArgumentException('Bitte mindestens ein Wort mit 3 Zeichen eingeben.');
            }
            $st = $pdo->prepare('SET STATEMENT max_statement_time=3 FOR SELECT code, target, hits, created_at, expires_at, active FROM short_links WHERE key_id = 0 AND active BETWEEN ? AND ? AND MATCH(target) AGAINST (? IN BOOLEAN MODE) LIMIT 26');
            try {
                $st->execute([$lo, $hi, $ft]);
            } catch (\PDOException) {
                throw new \InvalidArgumentException('Die Suche ist zu allgemein. Bitte genauer suchen (mehr oder spezifischere Wörter).');
            }
            return ['rows' => array_slice($st->fetchAll(), 0, self::PAGE), 'next' => null, 'mode' => $mode];
        } else {
            // Beginnt die Eingabe mit https://, wird der Index genutzt; ohne FULLTEXT (z. B. Tests) "enthält"
            $prefix = str_starts_with(strtolower($q), 'https://');
            $mode = $prefix ? 'adresse-anfang' : 'adresse-enthaelt';
            $pat = $prefix ? self::like($q) . '%' : '%' . self::like($q) . '%';
            $st = $pdo->prepare('SELECT code, target, hits, created_at, expires_at, active FROM short_links WHERE key_id = 0 AND active BETWEEN ? AND ? AND target LIKE ? AND (created_at < ? OR (created_at = ? AND code < ?)) ORDER BY created_at DESC, code DESC LIMIT 26');
            $st->execute([$lo, $hi, $pat, $ca, $ca, $cc]);
        }
        $rows = $st->fetchAll();
        if ($mode === 'code' && $rows === []) {
            return self::search($pdo, $q, $status, $cursor, true); // kein Code-Treffer: als Text in der Ziel-Adresse suchen
        }
        $next = null;
        if ($mode !== 'code' && count($rows) > self::PAGE) {
            array_pop($rows);
            $last = $rows[array_key_last($rows)];
            $next = self::encode((string) $last['created_at'], (string) $last['code']);
        } elseif (count($rows) > self::PAGE) {
            array_pop($rows);
        }
        return ['rows' => $rows, 'next' => $next, 'mode' => $mode];
    }

    /** "azure-news" → "+azure +news*" (Wörter ab 3 Zeichen, nur a–z/0–9; das letzte Wort als Wortanfang) */
    public static function fulltext(string $q): string
    {
        $w = array_values(array_filter(preg_split('/[^a-z0-9]+/', strtolower($q)) ?: [], static fn($t) => strlen($t) >= 3));
        $w = array_slice($w, 0, 6);
        $out = [];
        foreach ($w as $i => $t) {
            $out[] = '+' . $t . ($i === count($w) - 1 ? '*' : '');
        }
        return implode(' ', $out);
    }

    public static function encode(string $createdAt, string $code): string
    {
        return rtrim(strtr(base64_encode($createdAt . '|' . $code), '+/', '-_'), '=');
    }

    /** @return array{0:string,1:string} erste Seite = "Zukunft" */
    private static function decode(?string $c): array
    {
        $first = ['9999-12-31 23:59:59', '~'];
        if ($c === null || $c === '') {
            return $first;
        }
        $raw = base64_decode(strtr($c, '-_', '+/'), true);
        if ($raw !== false && preg_match('/^(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\|([a-z0-9]{4,16})$/', $raw, $m) === 1) {
            return [$m[1], $m[2]];
        }
        return $first;
    }

    /** @return int Anzahl geänderter Links (nur interne, key_id = 0) */
    public static function setActive(PDO $pdo, string $code, bool $active): int
    {
        if (!LocalShortLinks::validCode($code)) {
            return 0;
        }
        $u = $pdo->prepare('UPDATE short_links SET active = ? WHERE code = ? AND key_id = 0 AND active = ?');
        $u->execute([$active ? 1 : 0, $code, $active ? 0 : 1]);
        return $u->rowCount();
    }

    /** @param list<string> $codes höchstens BULK_MAX */
    public static function bulk(PDO $pdo, array $codes, bool $active): int
    {
        $n = 0;
        foreach (array_slice(array_values(array_unique($codes)), 0, self::BULK_MAX) as $c) {
            $n += self::setActive($pdo, (string) $c, $active);
        }
        return $n;
    }
}
