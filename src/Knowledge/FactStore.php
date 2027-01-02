<?php

declare(strict_types=1);

namespace BlogSite\Knowledge;

/**
 * Generischer Faktenspeicher (ADR-CATALOG-031, M7). Fakten entstehen am Agent durch deterministische Adapter (html.table, pdf.table); der Server
 * prüft sie erneut gegen das Faktenschema des Catalogs (definition.factSchemas) und bildet den natürlichen Schlüssel selbst – dem Agent wird nicht vertraut.
 * Revisionen: gleicher Schlüssel + geänderter Inhalt derselben Quelle ⇒ neue Revision; anderer Inhalt einer ANDEREN Quelle ⇒ Konfliktkennzeichen
 * (der bestehende Fakt bleibt, der abweichende Wert wird als Revision vom Typ "conflict" festgehalten). Nichts wird still überschrieben.
 */
final class FactStore
{
    public const MAX_BATCH = 100;
    public const MAX_JSON = 8000;
    public const MAX_REVISIONS = 20;
    public const TYPES = ['string', 'integer', 'decimal', 'boolean', 'date', 'datetime', 'duration', 'url', 'enum'];

    /** @param callable():\DateTimeImmutable $now */
    public function __construct(private \PDO $pdo, private $now)
    {
    }

    /**
     * @param array<string,mixed> $definition Catalog-Definition (factSchemas) @param list<mixed> $facts @param array<string,mixed> $ctx source, url
     * @return array{inserted:int,updated:int,unchanged:int,conflicts:int,rejected:list<array{i:int,reason:string}>}
     */
    public function ingest(int $catalogId, array $definition, array $facts, array $ctx = []): array
    {
        $schemas = [];
        foreach ((array) ($definition['factSchemas'] ?? []) as $s) {
            $schemas[(string) $s['type']] = $s;
        }
        $out = ['inserted' => 0, 'updated' => 0, 'unchanged' => 0, 'conflicts' => 0, 'rejected' => []];
        $source = mb_substr((string) ($ctx['source'] ?? ''), 0, 40);
        $docHash = isset($ctx['url']) && is_string($ctx['url']) && $ctx['url'] !== '' ? hash('sha256', $ctx['url']) : null;
        $now = ($this->now)()->format('Y-m-d H:i:s');
        foreach (array_slice(array_values($facts), 0, self::MAX_BATCH) as $i => $f) {
            try {
                $r = $this->one($catalogId, $schemas, is_array($f) ? $f : [], $source, $docHash, $now);
                $out[$r]++;
            } catch (\InvalidArgumentException $e) {
                if (count($out['rejected']) < 20) {
                    $out['rejected'][] = ['i' => $i, 'reason' => $e->getMessage()];
                }
            }
        }
        return $out;
    }

    /** @param array<string,array<string,mixed>> $schemas @param array<string,mixed> $f */
    private function one(int $catalogId, array $schemas, array $f, string $source, ?string $docHash, string $now): string
    {
        $type = (string) ($f['type'] ?? '');
        $schema = $schemas[$type] ?? null;
        if ($schema === null) {
            throw new \InvalidArgumentException('schema_unknown');
        }
        if ((int) ($f['schemaVersion'] ?? 0) !== (int) $schema['schemaVersion']) {
            throw new \InvalidArgumentException('schema_version_mismatch');
        }
        $norm = self::normalize($schema, (array) ($f['normalized'] ?? []));
        $key = self::naturalKey($schema, $norm);
        $json = (string) json_encode($norm, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (strlen($json) > self::MAX_JSON) {
            throw new \InvalidArgumentException('too_large');
        }
        $hash = hash('sha256', $json);
        $v = (array) ($schema['validity'] ?? []);
        $from = isset($v['fromField'], $norm[$v['fromField']]) && is_string($norm[$v['fromField']]) ? substr($norm[$v['fromField']], 0, 10) : null;
        $until = isset($v['untilField'], $norm[$v['untilField']]) && is_string($norm[$v['untilField']]) ? substr($norm[$v['untilField']], 0, 10) : null;
        $eff = isset($schema['effectiveField'], $norm[$schema['effectiveField']]) && is_string($norm[$schema['effectiveField']]) ? str_replace('T', ' ', substr($norm[$schema['effectiveField']], 0, 19)) : null;
        $prov = json_encode(array_slice((array) ($f['provenance'] ?? []), 0, 20, true), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $prov = $prov === false || strlen($prov) > 2000 ? null : $prov;
        $st = $this->pdo->prepare('SELECT id, content_hash, source_id, revision, conflict FROM catalog_facts WHERE catalog_id = ? AND fact_type = ? AND natural_key = ?');
        $st->execute([$catalogId, $type, $key]);
        $old = $st->fetch();
        if ($old === false) {
            $this->pdo->prepare('INSERT INTO catalog_facts (fact_id, catalog_id, fact_type, schema_version, natural_key, normalized, content_hash, source_id, document_url_hash, provenance, observed_at, effective_at, valid_from, valid_until, revision, is_current, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,1,1,?)')
                ->execute([self::ulid(), $catalogId, $type, (int) $schema['schemaVersion'], $key, $json, $hash, $source, $docHash, $prov, $now, $eff, $from, $until, $now]);
            $pk = (int) $this->pdo->lastInsertId();
            $this->revision($pk, 1, $hash, $json, $source, 'revision', $now);
            return 'inserted';
        }
        $pk = (int) $old['id'];
        if ((string) $old['content_hash'] === $hash) {
            $this->pdo->prepare('UPDATE catalog_facts SET observed_at = ?, is_current = 1 WHERE id = ?')->execute([$now, $pk]);
            return 'unchanged';
        }
        if ((string) $old['source_id'] !== $source && $source !== '') { // abweichender Wert einer anderen Quelle: Konflikt, nicht überschreiben
            $this->pdo->prepare('UPDATE catalog_facts SET conflict = 1, updated_at = ? WHERE id = ?')->execute([$now, $pk]);
            $this->revision($pk, (int) $old['revision'], $hash, $json, $source, 'conflict', $now);
            return 'conflicts';
        }
        $rev = (int) $old['revision'] + 1;
        $this->pdo->prepare('UPDATE catalog_facts SET normalized = ?, content_hash = ?, document_url_hash = ?, provenance = ?, observed_at = ?, effective_at = ?, valid_from = ?, valid_until = ?, revision = ?, is_current = 1, conflict = 0, updated_at = ? WHERE id = ?')
            ->execute([$json, $hash, $docHash, $prov, $now, $eff, $from, $until, $rev, $now, $pk]);
        $this->revision($pk, $rev, $hash, $json, $source, 'revision', $now);
        return 'updated';
    }

    private function revision(int $pk, int $rev, string $hash, string $json, string $source, string $kind, string $now): void
    {
        $this->pdo->prepare('INSERT INTO catalog_fact_revisions (fact_pk, revision, content_hash, normalized, source_id, kind, observed_at) VALUES (?,?,?,?,?,?,?)')->execute([$pk, $rev, $hash, $json, $source, $kind, $now]);
        $this->pdo->prepare('DELETE FROM catalog_fact_revisions WHERE fact_pk = ? AND id NOT IN (SELECT id FROM (SELECT id FROM catalog_fact_revisions WHERE fact_pk = ? ORDER BY id DESC LIMIT ' . self::MAX_REVISIONS . ') x)')->execute([$pk, $pk]);
    }

    /**
     * Felder gemäß Schema prüfen; unbekannte Felder werden verworfen. @param array<string,mixed> $schema @param array<string,mixed> $in @return array<string,mixed>
     */
    public static function normalize(array $schema, array $in): array
    {
        $out = [];
        foreach ((array) $schema['fields'] as $fd) {
            $n = (string) $fd['name'];
            $v = $in[$n] ?? null;
            if ($v === null || $v === '') {
                if (!empty($fd['required'])) {
                    throw new \InvalidArgumentException('missing:' . $n);
                }
                $out[$n] = null;
                continue;
            }
            $out[$n] = self::coerce($fd, $v);
        }
        return $out;
    }

    /** @param array<string,mixed> $fd */
    private static function coerce(array $fd, mixed $v): mixed
    {
        $bad = static fn() => new \InvalidArgumentException('type:' . $fd['name']);
        switch ((string) $fd['type']) {
            case 'string':
                return is_string($v) && mb_strlen($v) <= 500 ? \BlogSite\Catalog\FactSchemas::normalizeText($v, (array) ($fd['normalize'] ?? [])) : throw $bad();
            case 'integer':
                return is_int($v) ? $v : throw $bad();
            case 'decimal':
                return (is_int($v) || is_float($v)) && is_finite((float) $v) ? $v : throw $bad();
            case 'boolean':
                return is_bool($v) ? $v : throw $bad();
            case 'duration':
                return is_int($v) && $v >= 0 ? $v : throw $bad();
            case 'date':
                return is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) === 1 && checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4)) ? $v : throw $bad();
            case 'datetime':
                return is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}$/', $v) === 1 ? $v : throw $bad();
            case 'url':
                return is_string($v) && preg_match('#^https://[^\s<>"]{4,400}$#', $v) === 1 ? $v : throw $bad();
            case 'enum':
                return is_string($v) && in_array($v, (array) ($fd['values'] ?? []), true) ? $v : throw $bad();
        }
        throw $bad();
    }

    /** @param array<string,mixed> $schema @param array<string,mixed> $norm */
    public static function naturalKey(array $schema, array $norm): string
    {
        $parts = [];
        foreach ((array) $schema['naturalKey'] as $k) {
            $v = $norm[$k] ?? null;
            if ($v === null) {
                throw new \InvalidArgumentException('key_missing:' . $k);
            }
            $parts[] = mb_strtolower(trim(is_bool($v) ? ($v ? '1' : '0') : (string) $v));
        }
        $key = implode('|', $parts);
        if ($key === '' || mb_strlen($key) > 190) {
            throw new \InvalidArgumentException('key_invalid');
        }
        return $key;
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
