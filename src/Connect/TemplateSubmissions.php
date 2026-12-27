<?php
declare(strict_types=1);

namespace BlogSite\Connect;

use BlogSite\Catalog\CatalogRepository;
use PDO;

/** Einreichung, Freigabe und Anlegen von Komponenten-Vorlagen (ADR-RESEARCH-004). Die Anwendung aktiviert nie etwas. */
final class TemplateSubmissions
{
    public const MAX_PENDING_PER_USER = 5;

    public function __construct(private readonly PDO $pdo, private readonly \Closure $now)
    {
    }

    private function ts(): string
    {
        return ($this->now)()->format('Y-m-d H:i:s');
    }

    /** @param array{template:array<string,mixed>,component:array<string,mixed>,catalogs:list<array<string,mixed>>,hosts:list<string>} $p @throws \InvalidArgumentException */
    public function submit(array $p, string $oid): int
    {
        $json = json_encode(['kind' => ComponentTemplate::KIND, 'schemaVersion' => ComponentTemplate::VERSION, 'template' => $p['template'], 'component' => $p['component'], 'catalogs' => $p['catalogs']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $sum = hash('sha256', $json);
        $n = $this->pdo->prepare("SELECT COUNT(*) FROM component_submissions WHERE submitted_by = ? AND status = 'pending'");
        $n->execute([$oid]);
        if ((int) $n->fetchColumn() >= self::MAX_PENDING_PER_USER) {
            throw new \InvalidArgumentException('Du hast schon ' . self::MAX_PENDING_PER_USER . ' offene Einreichungen. Warte auf die Entscheidung.');
        }
        $d = $this->pdo->prepare("SELECT id FROM component_submissions WHERE payload_sha256 = ? AND status = 'pending'");
        $d->execute([$sum]);
        if ($d->fetchColumn() !== false) {
            throw new \InvalidArgumentException('Diese Vorlage wurde bereits eingereicht und wartet auf Freigabe.');
        }
        $this->pdo->prepare('INSERT INTO component_submissions (template_id, name, version, payload, payload_sha256, submitted_by, submitted_at) VALUES (?,?,?,?,?,?,?)')
            ->execute([$p['template']['id'], mb_substr((string) $p['template']['name'], 0, 80), $p['template']['version'], $json, $sum, $oid, $this->ts()]);
        return (int) $this->pdo->lastInsertId();
    }

    /** @return list<array<string,mixed>> */
    public function list(?string $oid = null, int $limit = 60): array
    {
        $st = $this->pdo->prepare('SELECT id, template_id, name, version, status, submitted_by, submitted_at, decided_at, decision_note, result_key FROM component_submissions WHERE (? IS NULL OR submitted_by = ?) ORDER BY status = \'pending\' DESC, id DESC LIMIT 60');
        $st->execute([$oid, $oid]);
        return $st->fetchAll();
    }

    /** @return ?array<string,mixed> */
    public function get(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM component_submissions WHERE id = ?');
        $st->execute([$id]);
        $r = $st->fetch();
        return $r === false ? null : $r;
    }

    public function reject(int $id, string $oid, string $note): void
    {
        $u = $this->pdo->prepare("UPDATE component_submissions SET status = 'rejected', decided_by = ?, decided_at = ?, decision_note = ? WHERE id = ? AND status = 'pending'");
        $u->execute([$oid, $this->ts(), mb_substr(trim($note), 0, 500), $id]);
        if ($u->rowCount() !== 1) {
            throw new \InvalidArgumentException('Die Einreichung ist nicht mehr offen.');
        }
    }

    /**
     * Legt aus einer geprüften Vorlage lokal an: Catalogs (deaktiviert, nur wenn die ID noch nicht existiert) und die Komponente (nicht zugewiesen, außer $o['connection']).
     * @param array{template:array<string,mixed>,component:array<string,mixed>,catalogs:list<array<string,mixed>>} $p
     * @param array{key:string,importCatalogs:bool,profile:string,connection:int,delivery:string,recipientIds:list<int>} $o
     * @return array{key:string,catalogsImported:list<string>,catalogsSkipped:list<string>,assigned:bool}
     * @throws \InvalidArgumentException
     */
    public function materialize(array $p, array $o, string $oid, \Closure $clock): array
    {
        $cfg = new ConfigService($this->pdo, $clock);
        $cats = new CatalogRepository($this->pdo, $clock);
        $key = $o['key'] !== '' ? $o['key'] : ComponentPresets::keyFrom((string) $p['component']['name']);
        if ($cfg->workload($key) !== null) {
            throw new \InvalidArgumentException('Die Kennung „' . $key . '“ ist schon vergeben. Wähle eine andere.');
        }
        $def = $p['component'];
        unset($def['type']);
        $def['component'] = 'research';
        $def['review'] = true;
        $def['delivery'] = in_array($o['delivery'], ['plain', 'encrypted'], true) ? $o['delivery'] : $def['delivery'];
        $prof = $o['profile'];
        if ($prof === 'mock' || $prof === 'direct') {
            $def['provider'] = $prof;
        } else {
            $found = null;
            foreach ($cfg->providers() as $pr) {
                if ($pr['name'] === $prof) {
                    $found = $pr;
                }
            }
            if ($found === null) {
                throw new \InvalidArgumentException('Bitte ein Provider-Profil wählen (oder „mock“ zum Testen).');
            }
            $def['provider'] = (string) $found['provider'];
            $def['provider_profile'] = $prof;
        }
        $def['recipients'] = $cfg->recipientKeys($o['recipientIds']);
        $def = ConfigService::validateDefinition($def);
        $imported = [];
        $skipped = [];
        foreach ($p['catalogs'] as $c) {
            if (!$o['importCatalogs'] || $cats->get((string) $c['id']) !== null) {
                $skipped[] = (string) $c['id'];
                continue;
            }
            $imported[] = (string) $c['id'];
        }
        $missing = array_diff((array) $def['catalogs'], $imported, array_filter(array_map(static fn($i) => $cats->get((string) $i) !== null ? (string) $i : null, (array) $def['catalogs'])));
        if ($missing !== []) {
            throw new \InvalidArgumentException('Catalogs fehlen und werden nicht importiert: ' . implode(', ', $missing) . '. „Catalogs importieren“ wählen oder sie vorher anlegen.');
        }
        $problems = ComponentPresets::problems($def, $cfg->providers(), []);
        if ($problems) {
            throw new \InvalidArgumentException('So würde die Komponente nicht laufen: ' . implode(' ', $problems));
        }
        foreach ($p['catalogs'] as $c) { // erst nach allen Prüfungen schreiben
            if (in_array((string) $c['id'], $imported, true)) {
                $cats->save($c, $oid, true);
            }
        }
        $r = $cfg->saveWorkload($key, 'research', (string) $def['name'], $def, $oid);
        $assigned = false;
        if ($o['connection'] > 0) {
            $w = $cfg->workload($key);
            $cfg->assign((int) $w['w']['id'], $o['connection'], false);
            $assigned = true;
        }
        return ['key' => $key, 'catalogsImported' => $imported, 'catalogsSkipped' => $skipped, 'assigned' => $assigned];
    }

    /** Einreichung freigeben und anlegen. @param array<string,mixed> $o wie materialize @return array<string,mixed> */
    public function approve(int $id, array $o, string $oid, \Closure $clock): array
    {
        $s = $this->get($id);
        if ($s === null || $s['status'] !== 'pending') {
            throw new \InvalidArgumentException('Die Einreichung ist nicht mehr offen.');
        }
        $p = ComponentTemplate::parse((string) $s['payload']);
        $r = $this->materialize($p, $o, $oid, $clock);
        $info = 'Catalogs importiert: ' . ($r['catalogsImported'] ? implode(', ', $r['catalogsImported']) : 'keine') . '; übersprungen/vorhanden: ' . ($r['catalogsSkipped'] ? implode(', ', $r['catalogsSkipped']) : 'keine') . '; ' . ($r['assigned'] ? 'zugewiesen' : 'nicht zugewiesen');
        $this->pdo->prepare("UPDATE component_submissions SET status = 'approved', decided_by = ?, decided_at = ?, result_key = ?, result_info = ? WHERE id = ? AND status = 'pending'")
            ->execute([$oid, $this->ts(), $r['key'], mb_substr($info, 0, 500), $id]);
        return $r;
    }
}
