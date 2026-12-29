<?php
declare(strict_types=1);

namespace BlogSite\Catalog;

use PDO;

/**
 * Globale Anreicherungsprofile (ADR-CATALOG-025). Eingebaute Profile liegen als Dateien unter catalogs/enrichment-templates (nur lesbar),
 * eigene in der Tabelle enrichment_profiles (versioniert, ohne Zugangsdaten/Code). Ein Catalog trägt die aufgelöste Regel samt Verweis
 * profile={id,version}; Export legt die verwiesenen Profile bei, Import legt fehlende an und importiert abweichende als Kopie.
 */
final class ProfileRepository
{
    public const ID = '/^[a-z0-9][a-z0-9-]{1,39}$/';

    public function __construct(private readonly PDO $pdo, private readonly \Closure $now)
    {
    }

    /** @return array<string,mixed> normalisiertes Profil @throws \InvalidArgumentException */
    public static function normalize(array $p): array
    {
        $id = (string) ($p['id'] ?? '');
        if (preg_match(self::ID, $id) !== 1) {
            throw new \InvalidArgumentException('Profil-ID: 2–40 Zeichen a–z, 0–9, Bindestrich.');
        }
        $s = static function (mixed $v, int $max): string {
            $v = trim((string) $v);
            if (mb_strlen($v) > $max || preg_match('/[\x00-\x1f\x7f<>]/', $v) === 1) {
                throw new \InvalidArgumentException('Profiltexte: höchstens ' . $max . ' Zeichen, keine Steuerzeichen oder spitzen Klammern.');
            }
            return $v;
        };
        $title = $s($p['title'] ?? '', 80);
        if ($title === '') {
            throw new \InvalidArgumentException('Profil: Titel fehlt.');
        }
        $rule = (array) ($p['rule'] ?? []);
        CatalogSchema::rejectForbidden($rule);
        $chk = $rule;
        unset($chk['sourceIds'], $chk['profile']);
        $chk['enabled'] = false;
        if (isset($chk['http']) && empty($chk['http']['allowedHosts'])) { // Vorlagen dürfen ohne Hosts gespeichert werden; geprüft wird mit Platzhalter
            $chk['http']['allowedHosts'] = [(string) (parse_url(str_replace('{key}', 'x', (string) ($chk['url'] ?? '')), PHP_URL_HOST) ?: 'example.org')];
        }
        $v = CatalogSchemaV2::enrichment(['rules' => [$chk]], ['id' => 'profil-pruefung', 'visibility' => 'public', 'sources' => []]);
        $rule['enabled'] = false;
        unset($rule['sourceIds'], $rule['profile']);
        return ['id' => $id, 'title' => $title, 'subtitle' => $s($p['subtitle'] ?? '', 120), 'icon' => $s($p['icon'] ?? '', 20), 'note' => $s($p['note'] ?? '', 200),
            'available' => true, 'rule' => $rule, 'checked' => $v['rules'][0]['type'] ?? ''];
    }

    public static function hash(array $rule): string
    {
        unset($rule['enabled'], $rule['profile'], $rule['sourceIds']);
        $sort = static function (mixed $x) use (&$sort): mixed {
            if (!is_array($x)) {
                return $x;
            }
            $x = array_map($sort, $x);
            if (!array_is_list($x)) {
                ksort($x);
            }
            return $x;
        };
        return hash('sha256', (string) json_encode($sort($rule), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** @return array<string,array<string,mixed>> aktuelle Fassung je ID (eingebaut + eigene) */
    public function all(): array
    {
        $out = [];
        foreach (EnrichmentEditor::library() as $t) {
            $out[$t['id']] = $t + ['source' => 'builtin', 'version' => 1];
        }
        try {
            $q = $this->pdo->query('SELECT p.* FROM enrichment_profiles p JOIN (SELECT profile_key, MAX(version_no) v FROM enrichment_profiles WHERE deleted_at IS NULL GROUP BY profile_key) m ON m.profile_key = p.profile_key AND m.v = p.version_no WHERE p.deleted_at IS NULL ORDER BY p.title');
            foreach ($q ? $q->fetchAll() : [] as $r) {
                $out[(string) $r['profile_key']] = $this->row($r) + ['source' => 'custom'];
            }
        } catch (\PDOException) { // Migration 056 noch nicht angewendet: nur eingebaute Profile
        }
        return $out;
    }

    /** @return array<string,mixed>|null */
    public function get(string $id, ?int $version = null): ?array
    {
        if ($version === null) {
            return $this->all()[$id] ?? null;
        }
        try {
            $st = $this->pdo->prepare('SELECT * FROM enrichment_profiles WHERE profile_key = ? AND version_no = ? AND deleted_at IS NULL');
            $st->execute([$id, $version]);
            $r = $st->fetch();
        } catch (\PDOException) {
            $r = false;
        }
        if ($r) {
            return $this->row($r) + ['source' => 'custom'];
        }
        $b = $this->all()[$id] ?? null;
        return $b && $b['source'] === 'builtin' && $version === 1 ? $b : null;
    }

    /** @param array<string,mixed> $r @return array<string,mixed> */
    private function row(array $r): array
    {
        return ['id' => (string) $r['profile_key'], 'version' => (int) $r['version_no'], 'title' => (string) $r['title'], 'subtitle' => (string) $r['subtitle'], 'icon' => (string) $r['icon'],
            'note' => (string) $r['note'], 'available' => true, 'rule' => json_decode((string) $r['rule_json'], true) ?: []];
    }

    /** Neue Version eines eigenen Profils (oder erstes Anlegen). Eingebaute IDs sind gesperrt. @return array<string,mixed> */
    public function save(array $p, string $oid): array
    {
        $n = self::normalize($p);
        $cur = $this->all()[$n['id']] ?? null;
        if ($cur && $cur['source'] === 'builtin') {
            throw new \InvalidArgumentException('Eingebaute Profile sind schreibgeschützt; speichere unter einer neuen ID (Kopie).');
        }
        $ver = ($cur['version'] ?? 0) + 1;
        $this->pdo->prepare('INSERT INTO enrichment_profiles (profile_key, version_no, title, subtitle, icon, note, rule_json, content_hash, created_by, created_at) VALUES (?,?,?,?,?,?,?,?,?,?)')
            ->execute([$n['id'], $ver, $n['title'], $n['subtitle'], $n['icon'], $n['note'], json_encode($n['rule'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), self::hash($n['rule']), mb_substr($oid, 0, 64), ($this->now)()->format('Y-m-d H:i:s')]);
        return $n + ['version' => $ver];
    }

    public function delete(string $id): void
    {
        $cur = $this->all()[$id] ?? null;
        if (!$cur || $cur['source'] === 'builtin') {
            throw new \InvalidArgumentException('Nur eigene Profile lassen sich löschen.');
        }
        $this->pdo->prepare('UPDATE enrichment_profiles SET deleted_at = ? WHERE profile_key = ?')->execute([($this->now)()->format('Y-m-d H:i:s'), $id]);
    }

    /**
     * Profile eines Catalog-Exports: nur die verwiesenen, in der verwiesenen Version. @param array<string,mixed> $def
     * @return list<array<string,mixed>>
     */
    public function forExport(array $def): array
    {
        $out = [];
        foreach ((array) ($def['enrichment']['rules'] ?? []) as $r) {
            $ref = $r['profile'] ?? null;
            if (!is_array($ref) || isset($out[$ref['id'] . '@' . $ref['version']])) {
                continue;
            }
            $p = $this->get((string) $ref['id'], (int) $ref['version']);
            if ($p) {
                $out[$ref['id'] . '@' . $ref['version']] = ['id' => $p['id'], 'version' => $p['version'], 'title' => $p['title'], 'subtitle' => $p['subtitle'], 'icon' => $p['icon'], 'note' => $p['note'], 'rule' => $p['rule']];
            }
        }
        return array_values($out);
    }

    /**
     * Import: fehlende Profile werden angelegt, gleiche wiederverwendet, abweichende als Kopie unter neuer ID importiert; die Regeln des Catalogs
     * verweisen danach auf das passende Profil. @param array<string,mixed> $def bereits geprüft @param list<mixed> $profiles
     * @return array{definition:array<string,mixed>,notes:list<string>}
     */
    public function importFor(array $def, array $profiles, string $oid): array
    {
        $notes = [];
        $map = [];
        foreach (array_slice($profiles, 0, 40) as $p) {
            if (!is_array($p)) {
                continue;
            }
            try {
                $n = self::normalize($p);
            } catch (\InvalidArgumentException $e) {
                $notes[] = 'Profil ' . mb_substr((string) ($p['id'] ?? '?'), 0, 40) . ' übersprungen: ' . $e->getMessage();
                continue;
            }
            $key = $n['id'] . '@' . (int) ($p['version'] ?? 1);
            $cur = $this->all()[$n['id']] ?? null;
            if (!$cur) {
                $s = $this->save($n, $oid);
                $map[$key] = [$s['id'], $s['version']];
                $notes[] = 'Profil „' . $n['id'] . '“ neu angelegt.';
            } elseif (self::hash($cur['rule']) === self::hash($n['rule'])) {
                $map[$key] = [$cur['id'], $cur['version']];
                $notes[] = 'Profil „' . $n['id'] . '“ vorhanden (identisch).';
            } else {
                $new = $n['id'];
                for ($i = 2; isset($this->all()[$new]) && $i < 50; $i++) {
                    $new = substr($n['id'], 0, 36) . '-k' . $i;
                }
                $s = $this->save(['id' => $new] + $n, $oid);
                $map[$key] = [$s['id'], $s['version']];
                $notes[] = 'Profil „' . $n['id'] . '“ weicht ab und wurde als Kopie „' . $new . '“ importiert; der Catalog verweist darauf.';
            }
        }
        foreach ($def['enrichment']['rules'] ?? [] as $i => $r) {
            $ref = $r['profile'] ?? null;
            if (is_array($ref)) {
                $k = $ref['id'] . '@' . $ref['version'];
                if (isset($map[$k])) {
                    $def['enrichment']['rules'][$i]['profile'] = ['id' => $map[$k][0], 'version' => $map[$k][1]];
                } else {
                    unset($def['enrichment']['rules'][$i]['profile']); // Profil nicht mitgeliefert: Regel bleibt eigenständig
                    $notes[] = 'Regel „' . $r['id'] . '“: Profil „' . $ref['id'] . '“ nicht enthalten, Regel steht jetzt ohne Verweis.';
                }
            }
        }
        return ['definition' => $def, 'notes' => $notes];
    }

    /** Catalogs (Schlüssel), deren Regeln auf das Profil verweisen. @return list<string> */
    public function usedBy(string $id, CatalogRepository $repo): array
    {
        $out = [];
        foreach ($repo->all() as $c) {
            $g = $repo->get((string) $c['catalog_key']);
            foreach ((array) ($g['definition']['enrichment']['rules'] ?? []) as $r) {
                if (($r['profile']['id'] ?? null) === $id) {
                    $out[] = (string) $c['catalog_key'];
                    break;
                }
            }
        }
        return $out;
    }
}
