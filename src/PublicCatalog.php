<?php

declare(strict_types=1);

namespace BlogSite;

use PDO;

/**
 * Öffentliche, rein lesende Projektion gespeicherter Catalog-Ergebnisse (ADR-PUBLIC-007).
 * Nur Catalogs mit visibility=public und enabled=1; nur Ergebnisfelder und gefundene Kennungen.
 * Nie sichtbar: Quellen (Quell-ID, Feed-/Host-Konfiguration, externe ID), Anreicherungsregeln und -ergebnisse,
 * Herkunft/Provenienz, Belege, interne Attribute, Läufe, Definitionen und Versionen.
 */
final class PublicCatalog
{
    public const MAX_LIMIT = 50;

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return list<array<string,mixed>> */
    public function catalogs(): array
    {
        $rows = $this->pdo->query("SELECT c.id, c.catalog_key, c.name, c.category FROM catalogs c WHERE c.visibility = 'public' AND c.enabled = 1 AND c.is_template = 0 ORDER BY c.name LIMIT 200")->fetchAll();
        $n = $this->pdo->prepare('SELECT COUNT(*), MAX(COALESCE(updated_at, retrieved_at)) FROM catalog_records WHERE catalog_id = ?');
        $out = [];
        foreach ($rows as $r) {
            $n->execute([(int) $r['id']]);
            [$count, $last] = $n->fetch(PDO::FETCH_NUM);
            $out[] = ['key' => (string) $r['catalog_key'], 'name' => (string) $r['name'], 'category' => (string) $r['category'], 'items' => (int) $count, 'updated_at' => PublicApi::iso($last)];
        }
        return $out;
    }

    /** @return ?int interne Catalog-ID, wenn öffentlich und aktiv */
    private function open(string $key): ?int
    {
        if (preg_match('/^[a-z0-9][a-z0-9._-]{0,59}$/', $key) !== 1) {
            return null;
        }
        $st = $this->pdo->prepare("SELECT id FROM catalogs WHERE catalog_key = ? AND visibility = 'public' AND enabled = 1 AND is_template = 0");
        $st->execute([$key]);
        $id = $st->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    /** @param array<string,mixed> $r @param list<array{type:string,value:string}> $ids @return array<string,mixed> */
    private function item(array $r, array $ids): array
    {
        $prod = $r['products'] !== null && $r['products'] !== '' ? json_decode((string) $r['products'], true) : [];
        if (!is_array($prod)) {
            $prod = $r['products'] !== '' ? [(string) $r['products']] : [];
        }
        return ['id' => (int) $r['id'], 'title' => (string) $r['title'], 'summary' => (string) ($r['summary'] ?? ''), 'url' => (string) $r['canonical_url'],
            'published_at' => PublicApi::iso($r['published_at'] ?? null), 'updated_at' => PublicApi::iso($r['updated_at'] ?? null), 'effective_at' => PublicApi::iso($r['effective_at'] ?? null),
            'vendor' => (string) $r['vendor'], 'products' => array_values(array_map('strval', array_filter($prod, 'is_scalar'))), 'classification' => (string) $r['classification'],
            'trust_level' => (string) $r['trust_level'], 'relevance_score' => (int) $r['relevance_score'], 'identifiers' => $ids, 'revisions' => (int) $r['revisions']];
    }

    /** @param list<int> $recordIds @return array<int,list<array{type:string,value:string}>> */
    private function identifiers(array $recordIds): array
    {
        if ($recordIds === []) {
            return [];
        }
        $cond = 'record_id IN (' . implode(',', array_fill(0, count($recordIds), '?')) . ')';
        $st = $this->pdo->prepare("SELECT record_id, id_type, id_value FROM catalog_item_identifiers WHERE $cond ORDER BY id_type, id_value");
        $st->execute($recordIds);
        $out = [];
        foreach ($st->fetchAll() as $x) {
            $out[(int) $x['record_id']][] = ['type' => (string) $x['id_type'], 'value' => (string) $x['id_value']];
        }
        return $out;
    }

    private const COLS = 'r.id, r.title, r.summary, r.canonical_url, r.published_at, r.updated_at, r.effective_at, r.vendor, r.products, r.classification, r.trust_level, r.relevance_score, r.revisions, r.retrieved_at';

    /** @return ?array{total:int,items:list<array<string,mixed>>,next_cursor:?string} null = Catalog unbekannt/nicht öffentlich */
    public function items(string $key, string $q, string $classification, string $updatedSince, string $cursor, int $limit): ?array
    {
        $cid = $this->open($key);
        if ($cid === null) {
            return null;
        }
        $limit = max(1, min($limit, self::MAX_LIMIT));
        $q = mb_substr(trim($q), 0, 100);
        $like = $q === '' ? '' : '%' . addcslashes($q, '%_\\') . '%';
        $cl = preg_match('/^[A-Za-z0-9 _.\/-]{1,40}$/', $classification) === 1 ? $classification : '';
        $since = PublicApi::parseSince($updatedSince);
        $cond = "r.catalog_id = ? AND (? = '' OR r.title LIKE ? OR r.summary LIKE ?) AND (? = '' OR r.classification = ?)";
        $args = [$cid, $like, $like, $like, $cl, $cl];
        $ts = 'COALESCE(r.updated_at, r.retrieved_at)';
        if ($since !== '') {
            $cond .= " AND $ts >= ?";
            $args[] = $since;
        }
        $c = $this->pdo->prepare("SELECT COUNT(*) FROM catalog_records r WHERE $cond");
        $c->execute($args);
        $total = (int) $c->fetchColumn();
        $keyset = '';
        $kargs = [];
        if ($cursor !== '') {
            $raw = base64_decode(strtr($cursor, '-_', '+/'), true);
            if (is_string($raw) && preg_match('/^(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\|(\d{1,19})$/', $raw, $m) === 1) {
                $keyset = " AND ($ts > ? OR ($ts = ? AND r.id > ?))";
                $kargs = [$m[1], $m[1], (int) $m[2]];
            }
        }
        $st = $this->pdo->prepare('SELECT ' . self::COLS . ", $ts AS ts FROM catalog_records r WHERE $cond$keyset ORDER BY $ts ASC, r.id ASC LIMIT " . ($limit + 1));
        $st->execute([...$args, ...$kargs]);
        $rows = $st->fetchAll();
        $more = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $ids = $this->identifiers(array_map(static fn($r) => (int) $r['id'], $rows));
        $last = $rows ? end($rows) : null;
        return ['total' => $total, 'items' => array_map(fn($r) => $this->item($r, $ids[(int) $r['id']] ?? []), $rows),
            'next_cursor' => $more && $last ? rtrim(strtr(base64_encode((string) $last['ts'] . '|' . (int) $last['id']), '+/', '-_'), '=') : null];
    }

    /** @return ?array<string,mixed> */
    public function get(string $key, int $id): ?array
    {
        $cid = $this->open($key);
        if ($cid === null || $id < 1) {
            return null;
        }
        $st = $this->pdo->prepare('SELECT ' . self::COLS . ' FROM catalog_records r WHERE r.catalog_id = ? AND r.id = ?');
        $st->execute([$cid, $id]);
        $r = $st->fetch();
        return $r ? $this->item($r, $this->identifiers([(int) $r['id']])[(int) $r['id']] ?? []) : null;
    }
}
