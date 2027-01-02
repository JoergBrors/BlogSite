<?php
declare(strict_types=1);

namespace BlogSite\Catalog;

use PDO;

/**
 * Zentrale Anreicherung als Master (ADR-CATALOG-026): Migration bestehender Catalog-Regeln in globale Profile, lesender Zugriff für MCP
 * (nur öffentliche Catalogs) und Änderungsvorschläge, die erst nach menschlicher Freigabe wirken (MCP verändert nie direkt).
 */
final class EnrichmentMaster
{
    public const MAX_PAYLOAD = 100000;
    public const MAX_PENDING = 20;

    private ProfileRepository $profiles;
    private CatalogRepository $repo;

    public function __construct(private readonly PDO $pdo, private readonly \Closure $now)
    {
        $this->profiles = new ProfileRepository($pdo, $now);
        $this->repo = new CatalogRepository($pdo, $now);
    }

    /** @return list<array<string,mixed>> */
    public function profileList(): array
    {
        return array_values(array_map(static fn($p) => ['id' => $p['id'], 'title' => $p['title'], 'subtitle' => $p['subtitle'], 'version' => $p['version'] ?? 1, 'source' => $p['source'], 'type' => $p['rule']['type'] ?? '', 'available' => (bool) $p['available']], $this->profiles->all()));
    }

    /** @return array<string,mixed> */
    public function profile(string $id): array
    {
        $p = $this->profiles->get($id);
        if (!$p) {
            throw new \InvalidArgumentException('Profil unbekannt.');
        }
        return ['id' => $p['id'], 'title' => $p['title'], 'subtitle' => $p['subtitle'], 'icon' => $p['icon'], 'note' => $p['note'], 'version' => $p['version'] ?? 1, 'source' => $p['source'], 'rule' => $p['rule'],
            'usedBy' => $this->publicUsers($id)];
    }

    /** @return list<string> öffentliche Catalogs, die auf das Profil verweisen */
    private function publicUsers(string $id): array
    {
        return array_values(array_filter($this->profiles->usedBy($id, $this->repo), fn($k) => ($this->repo->get($k)['definition']['visibility'] ?? 'private') === 'public'));
    }

    /** @return list<array<string,mixed>> nur öffentliche Catalogs */
    public function catalogList(): array
    {
        $out = [];
        foreach ($this->repo->all() as $c) {
            if ($c['is_template'] || $c['visibility'] !== 'public') {
                continue;
            }
            $d = $this->repo->get((string) $c['catalog_key'])['definition'] ?? [];
            $out[] = ['key' => (string) $c['catalog_key'], 'name' => (string) $c['name'], 'schemaVersion' => (int) ($d['schemaVersion'] ?? 1), 'enrichmentRules' => count((array) ($d['enrichment']['rules'] ?? []))];
        }
        return $out;
    }

    /** @return array<string,mixed> */
    public function catalog(string $key): array
    {
        $g = preg_match('/^[a-z0-9][a-z0-9.-]{2,59}$/', $key) === 1 ? $this->repo->get($key) : null;
        if (!$g || ($g['definition']['visibility'] ?? 'private') !== 'public') {
            throw new \InvalidArgumentException('Catalog nicht gefunden oder nicht öffentlich.'); // private Catalogs sind nie über MCP lesbar
        }
        return ['key' => $key, 'version' => $g['version_no'], 'definition' => $g['definition']];
    }

    /** Vorschlag speichern; geprüft wird wie bei der Übernahme, wirksam wird nichts. @param array<string,mixed> $payload @return array{id:int} */
    public function propose(string $kind, string $target, array $payload, string $note, string $proposer): array
    {
        $json = (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (strlen($json) > self::MAX_PAYLOAD) {
            throw new \InvalidArgumentException('Vorschlag zu groß.');
        }
        $st = $this->pdo->prepare("SELECT COUNT(*) FROM enrichment_proposals WHERE status = 'pending' AND proposer = ?");
        $st->execute([mb_substr($proposer, 0, 64)]);
        if ((int) $st->fetchColumn() >= self::MAX_PENDING) {
            throw new \InvalidArgumentException('Zu viele offene Vorschläge; sie müssen erst geprüft werden.');
        }
        $note = trim($note);
        if (mb_strlen($note) > 300 || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f<>]/', $note) === 1) {
            throw new \InvalidArgumentException('Hinweis: höchstens 300 Zeichen ohne Steuerzeichen und spitze Klammern.');
        }
        if ($kind === 'profile') {
            $n = ProfileRepository::normalize(['id' => $target] + $payload);
            if (($this->profiles->all()[$n['id']]['source'] ?? '') === 'builtin') {
                throw new \InvalidArgumentException('Eingebaute Profile lassen sich nur als Kopie unter neuer ID vorschlagen.');
            }
        } elseif ($kind === 'catalog') {
            $this->catalog($target); // existiert und ist öffentlich
            $d = CatalogSchema::validate($payload);
            if ($d['id'] !== $target) {
                throw new \InvalidArgumentException('Die ID der Definition muss dem Ziel-Catalog entsprechen.');
            }
        } elseif ($kind === 'run') {
            // Antrag auf Reenrichment-Lauf: Bindung und Scope wurden von EnrichmentRunProposals geprüft; hier nur Zielcatalog
            $this->catalog($target);
        } else {
            throw new \InvalidArgumentException('Art unbekannt.');
        }
        $this->pdo->prepare('INSERT INTO enrichment_proposals (kind, target, payload, note, proposer, created_at) VALUES (?,?,?,?,?,?)')
            ->execute([$kind, mb_substr($target, 0, 60), $json, $note, mb_substr($proposer, 0, 64), ($this->now)()->format('Y-m-d H:i:s')]);
        return ['id' => (int) $this->pdo->lastInsertId()];
    }

    /** @return list<array<string,mixed>> */
    public function pending(): array
    {
        try {
            $q = $this->pdo->query("SELECT id, kind, target, note, proposer, created_at, LENGTH(payload) AS size FROM enrichment_proposals WHERE status = 'pending' ORDER BY id");
            return $q ? $q->fetchAll() : [];
        } catch (\PDOException) {
            return [];
        }
    }

    /** @throws \InvalidArgumentException */
    public function decide(int $id, bool $apply, string $oid): string
    {
        $st = $this->pdo->prepare("SELECT * FROM enrichment_proposals WHERE id = ? AND status = 'pending'");
        $st->execute([$id]);
        $p = $st->fetch();
        if (!$p) {
            throw new \InvalidArgumentException('Vorschlag nicht (mehr) offen.');
        }
        $msg = 'Vorschlag abgelehnt.';
        if ($apply) {
            $payload = (array) json_decode((string) $p['payload'], true);
            if ($p['kind'] === 'run') {
                $msg = (new EnrichmentRunProposals($this->pdo, $this->now))->approve($p, $oid)['message'];
            } elseif ($p['kind'] === 'profile') {
                $s = $this->profiles->save(['id' => (string) $p['target']] + $payload, $oid);
                $msg = 'Profil „' . $s['id'] . '“ als Version ' . $s['version'] . ' übernommen.';
            } else {
                $existing = $this->repo->get((string) $p['target'])['definition'] ?? null;
                $plan = CatalogImport::plan($payload, 'update', $existing);
                $this->repo->save($plan['definition'], $oid);
                $msg = 'Catalog „' . $p['target'] . '“ aktualisiert (neue Version; neue Quellen und Regeln starten deaktiviert).';
            }
        }
        $this->pdo->prepare('UPDATE enrichment_proposals SET status = ?, decided_at = ?, decided_by = ? WHERE id = ?')
            ->execute([$apply ? 'applied' : 'rejected', ($this->now)()->format('Y-m-d H:i:s'), mb_substr($oid, 0, 64), $id]);
        return $msg;
    }

    /**
     * Plan: Regeln der V2-Catalogs ohne Profilverweis werden zu globalen Profilen (Master); gleiche Regeln teilen ein Profil.
     * @return list<array{catalog:string,rule:string,profile:string,isNew:bool}>
     */
    public function migrationPlan(): array
    {
        $known = [];
        foreach ($this->profiles->all() as $p) {
            $known[ProfileRepository::hash($p['rule'])] = $p['id'];
        }
        $plan = [];
        foreach ($this->repo->all() as $c) {
            $d = $this->repo->get((string) $c['catalog_key'])['definition'] ?? [];
            foreach ((array) ($d['enrichment']['rules'] ?? []) as $r) {
                if (!empty($r['profile'])) {
                    continue;
                }
                $h = ProfileRepository::hash($r);
                $new = !isset($known[$h]);
                if ($new) {
                    $id = substr(preg_replace('/[^a-z0-9-]+/', '-', strtolower((string) $c['catalog_key'] . '-' . $r['id'])) ?? 'profil', 0, 40);
                    $id = trim($id, '-');
                    for ($i = 2; in_array($id, $known, true); $i++) {
                        $id = substr($id, 0, 36) . '-' . $i;
                    }
                    $known[$h] = $id;
                }
                $plan[] = ['catalog' => (string) $c['catalog_key'], 'rule' => (string) $r['id'], 'profile' => $known[$h], 'isNew' => $new && !in_array($known[$h], array_column($plan, 'profile'), true), 'hash' => $h];
            }
        }
        return array_map(static function ($x) {
            unset($x['hash']);
            return $x;
        }, $plan);
    }

    /** @return array{profiles:int,rules:int} */
    public function migrate(string $oid): array
    {
        $plan = $this->migrationPlan();
        $made = [];
        $byCat = [];
        foreach ($plan as $x) {
            $byCat[$x['catalog']][$x['rule']] = $x['profile'];
        }
        foreach ($byCat as $key => $rules) {
            $d = $this->repo->get($key)['definition'];
            foreach ($d['enrichment']['rules'] as $i => $r) {
                $pid = $rules[$r['id']] ?? null;
                if ($pid === null) {
                    continue;
                }
                if (!isset($made[$pid]) && !isset($this->profiles->all()[$pid])) {
                    $s = $this->profiles->save(['id' => $pid, 'title' => (string) $r['name'], 'subtitle' => 'Master · migriert aus ' . $key, 'icon' => 'article', 'note' => 'Aus Catalog „' . $key . '“ übernommen; Hosts und Limits dort anpassen.', 'rule' => $r], $oid);
                    $made[$pid] = $s['version'];
                }
                $ver = $made[$pid] ?? ($this->profiles->all()[$pid]['version'] ?? 1);
                $d['enrichment']['rules'][$i]['profile'] = ['id' => $pid, 'version' => (int) $ver];
            }
            $this->repo->save($d, $oid);
        }
        return ['profiles' => count($made), 'rules' => count($plan)];
    }
}
