<?php
declare(strict_types=1);

namespace BlogSite\Auth;

use PDO;

/**
 * Versionierte IAM-Konfiguration (ADR-IAM-016): zusätzliche Entra-Rollenwerte → interne Rolle ("map") und Abweichungen der
 * Berechtigungsmatrix vom Code-Standard ("grants": Berechtigung → add/remove Rollen). Die Prüfung bleibt in {@see Authorization}
 * (eine Permission Engine). Unveränderliche Mindestregeln gelten immer, auch bei beschädigter Konfiguration; ohne Revision gelten die Standardwerte.
 */
final class IamConfig
{
    /** Berechtigungen, die konfigurierbar sind. Redaktionelle Rechte (Vier-Augen-Prinzip) und admin/iam.manage sind fest im Code. */
    public const EDITABLE = ['control.view', 'runtime.manage', 'workload.manage', 'workload.operate', 'mcp.manage', 'security.manage', 'agentusers.manage', 'audit.read', 'freigabe.view', 'agent.results.read'];
    public const MAX_MAP = 40;

    /** @param \Closure():\DateTimeImmutable|null $now */
    public function __construct(private readonly PDO $pdo, private readonly ?\Closure $now = null)
    {
    }

    /** @return array{map:array<string,string>,grants:array<string,array{add:list<string>,remove:list<string>}>} */
    public static function empty(): array
    {
        return ['map' => [], 'grants' => []];
    }

    /** Rollen, die ein Zusatz-Grant erhalten darf (menschliche Rollen, nie der Agent). @return list<string> */
    public static function grantable(): array
    {
        return array_values(array_diff(Authorization::ROLES, [Authorization::AGENT]));
    }

    /** Lädt die aktive Konfiguration ungeprüft-tolerant: ungültige Teile werden verworfen und Mindestregeln angewendet. */
    public static function loadActive(PDO $pdo): array
    {
        $raw = $pdo->query('SELECT config FROM iam_revision WHERE active = 1 ORDER BY id DESC LIMIT 1')->fetchColumn();
        if (!is_string($raw) || $raw === '') {
            return self::empty();
        }
        $j = json_decode($raw, true);
        return is_array($j) ? self::sanitize($j) : self::empty();
    }

    /** Wirft nie; entfernt alles Unzulässige (Defense in Depth gegen manipulierte Datenbankinhalte). @return array{map:array<string,string>,grants:array<string,array{add:list<string>,remove:list<string>}>} */
    public static function sanitize(array $c): array
    {
        $out = self::empty();
        foreach ((array) ($c['map'] ?? []) as $k => $v) {
            if (is_string($k) && is_string($v) && self::mapError($k, $v) === null && count($out['map']) < self::MAX_MAP) {
                $out['map'][$k] = $v;
            }
        }
        $ok = self::grantable();
        foreach ((array) ($c['grants'] ?? []) as $perm => $g) {
            if (!is_string($perm) || !in_array($perm, self::EDITABLE, true) || !is_array($g)) {
                continue;
            }
            $base = Authorization::defaultRolesFor($perm);
            $add = array_values(array_unique(array_filter((array) ($g['add'] ?? []), static fn($r) => is_string($r) && in_array($r, $ok, true) && !in_array($r, $base, true))));
            $rem = array_values(array_unique(array_filter((array) ($g['remove'] ?? []), static fn($r) => is_string($r) && in_array($r, $base, true) && $r !== Authorization::ADMIN)));
            if ($add !== [] || $rem !== []) {
                $out['grants'][$perm] = ['add' => $add, 'remove' => $rem];
            }
        }
        ksort($out['map']);
        ksort($out['grants']);
        return $out;
    }

    /** Effektive Rollen einer Berechtigung: Standard + add − remove; Administrator bleibt immer erhalten, wo er Standard ist. @return list<string> */
    public static function effectiveRoles(string $perm, array $cfg): array
    {
        $base = Authorization::defaultRolesFor($perm);
        $g = $cfg['grants'][$perm] ?? null;
        if ($g === null || !in_array($perm, self::EDITABLE, true)) {
            return $base;
        }
        $roles = array_values(array_diff(array_merge($base, (array) $g['add']), (array) $g['remove']));
        if (in_array(Authorization::ADMIN, $base, true) && !in_array(Authorization::ADMIN, $roles, true)) {
            $roles[] = Authorization::ADMIN;
        }
        return array_values(array_unique($roles));
    }

    private static function mapError(string $claim, string $role): ?string
    {
        if (preg_match('/^[A-Za-z0-9._-]{2,64}$/', $claim) !== 1) {
            return 'Entra-Rollenwert "' . mb_substr($claim, 0, 30) . '": erlaubt sind 2 bis 64 Zeichen aus Buchstaben, Ziffern, Punkt, Unterstrich und Bindestrich.';
        }
        if (in_array($claim, Authorization::ROLES, true)) {
            return 'Die Standardrolle ' . $claim . ' bleibt fest zugeordnet und kann nicht umgelenkt werden.';
        }
        if (!in_array($role, Authorization::ROLES, true) || $role === Authorization::AGENT) {
            return 'Zielrolle für ' . $claim . ' ist keine zulässige interne Rolle.';
        }
        if ($role === Authorization::ADMIN) {
            return 'Die Administratorrolle kann nur über BlogSite.Admin in Entra vergeben werden, nie über ein Mapping.';
        }
        return null;
    }

    /**
     * Prüft eine neue Konfiguration strikt (Fehler mit Klartext) gegen die Mindestregeln und die Selbstprivilegierung.
     * @param list<string> $actorRoles Rollen der handelnden Person @return array{map:array<string,string>,grants:array<string,array{add:list<string>,remove:list<string>}>}
     */
    public static function validate(array $c, array $actorRoles, array $current): array
    {
        $map = (array) ($c['map'] ?? []);
        if (count($map) > self::MAX_MAP) {
            throw new \InvalidArgumentException('Höchstens ' . self::MAX_MAP . ' Zuordnungen.');
        }
        foreach ($map as $k => $v) {
            if (!is_string($k) || !is_string($v) || ($e = self::mapError($k, $v)) !== null) {
                throw new \InvalidArgumentException($e ?? 'Ungültige Zuordnung.');
            }
        }
        $grantable = self::grantable();
        foreach ((array) ($c['grants'] ?? []) as $perm => $g) {
            if (!is_string($perm) || !in_array($perm, self::EDITABLE, true)) {
                throw new \InvalidArgumentException('Die Berechtigung "' . (is_string($perm) ? mb_substr($perm, 0, 40) : '?') . '" ist fest im Code verankert und nicht änderbar.');
            }
            $base = Authorization::defaultRolesFor($perm);
            foreach ((array) ($g['add'] ?? []) as $r) {
                if (!is_string($r) || !in_array($r, $grantable, true)) {
                    throw new \InvalidArgumentException('Unbekannte Rolle bei ' . $perm . '.');
                }
            }
            foreach ((array) ($g['remove'] ?? []) as $r) {
                if ($r === Authorization::ADMIN && in_array(Authorization::ADMIN, $base, true)) {
                    throw new \InvalidArgumentException('Dem Administrator kann ' . $perm . ' nicht entzogen werden (Schutz vor Aussperrung).');
                }
            }
        }
        $new = self::sanitize($c);
        foreach (self::EDITABLE as $perm) { // Selbstprivilegierung: keine Rolle der handelnden Person erhält durch die eigene Änderung ein neues Recht
            $gain = array_diff(self::effectiveRoles($perm, $new), self::effectiveRoles($perm, $current));
            if (array_intersect($gain, $actorRoles) !== []) {
                throw new \InvalidArgumentException('Selbstprivilegierung nicht erlaubt: Eine eigene Rolle würde bei ' . $perm . ' ein neues Recht erhalten. Eine andere berechtigte Person muss das ändern.');
            }
        }
        return $new;
    }

    /** Merkt sich nicht zugeordnete Entra-Rollenwerte (nur den Wert, höchstens 100 verschiedene), damit sie im IAM auswählbar sind. Fehler verhindern nie eine Anmeldung. @param list<string> $claims */
    public static function recordClaims(PDO $pdo, array $claims, string $at): void
    {
        try {
            foreach (array_slice($claims, 0, 20) as $c) {
                if (!is_string($c) || preg_match('/^[A-Za-z0-9._-]{2,64}$/', $c) !== 1) {
                    continue;
                }
                $n = (int) $pdo->query('SELECT COUNT(*) FROM iam_seen_claim')->fetchColumn();
                $st = $pdo->prepare('UPDATE iam_seen_claim SET last_seen = ?, logins = logins + 1 WHERE claim = ?');
                $st->execute([$at, $c]);
                if ($st->rowCount() === 0 && $n < 100) {
                    $pdo->prepare('INSERT IGNORE INTO iam_seen_claim (claim, first_seen, last_seen) VALUES (?,?,?)')->execute([$c, $at, $at]);
                }
            }
        } catch (\Throwable $e) {
            error_log('BlogSite iam claims failed: ' . $e::class);
        }
    }

    /** @return list<array{claim:string,last_seen:string,logins:int}> */
    public static function seenClaims(PDO $pdo): array
    {
        try {
            return array_map(static fn($r) => ['claim' => (string) $r['claim'], 'last_seen' => (string) $r['last_seen'], 'logins' => (int) $r['logins']], $pdo->query('SELECT claim, last_seen, logins FROM iam_seen_claim ORDER BY last_seen DESC LIMIT 100')->fetchAll(PDO::FETCH_ASSOC));
        } catch (\Throwable) {
            return [];
        }
    }

    /** @return array{id:int,config:array<string,mixed>,created_at:string,created_by:string,note:string,hash:string}|null */
    public function active(): ?array
    {
        $r = $this->pdo->query('SELECT id, config, created_at, created_by, note, config_hash FROM iam_revision WHERE active = 1 ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
        return $r ? ['id' => (int) $r['id'], 'config' => self::sanitize((array) json_decode((string) $r['config'], true)), 'created_at' => (string) $r['created_at'], 'created_by' => (string) $r['created_by'], 'note' => (string) $r['note'], 'hash' => (string) $r['config_hash']] : null;
    }

    /** @return list<array<string,mixed>> */
    public function history(int $limit = 30): array
    {
        return $this->pdo->query('SELECT id, created_at, created_by, note, config_hash, restored_from, active FROM iam_revision ORDER BY id DESC LIMIT ' . max(1, min(100, $limit)))->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Speichert eine neue, aktive Revision (alle früheren werden inaktiv). Gibt die Revisions-ID zurück. @param list<string> $actorRoles */
    public function save(array $config, string $by, array $actorRoles, string $note, ?int $restoredFrom = null): int
    {
        $note = trim($note);
        if (mb_strlen($note) < 5 || mb_strlen($note) > 200 || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $note) === 1) {
            throw new \InvalidArgumentException('Begründung (5 bis 200 Zeichen ohne Steuerzeichen) ist Pflicht.');
        }
        $cur = ($a = $this->active()) ? $a['config'] : self::empty();
        $new = self::validate($config, $actorRoles, $cur);
        $json = (string) json_encode($new, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $at = (($this->now ?? static fn() => new \DateTimeImmutable('now', new \DateTimeZone('UTC')))())->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $own = !$this->pdo->inTransaction();
        $own && $this->pdo->beginTransaction();
        try {
            $this->pdo->exec('UPDATE iam_revision SET active = 0 WHERE active = 1');
            $this->pdo->prepare('INSERT INTO iam_revision (created_at, created_by, note, config, config_hash, restored_from, active) VALUES (?,?,?,?,?,?,1)')
                ->execute([$at, substr($by, 0, 64), $note, $json, hash('sha256', $json), $restoredFrom]);
            $id = (int) $this->pdo->lastInsertId();
            $own && $this->pdo->commit();
        } catch (\Throwable $e) {
            $own && $this->pdo->rollBack();
            throw $e;
        }
        Authorization::reload();
        return $id;
    }

    /** Stellt den Inhalt einer früheren Revision als neue Revision wieder her (mit allen Prüfungen). @param list<string> $actorRoles */
    public function rollback(int $id, string $by, array $actorRoles): int
    {
        $st = $this->pdo->prepare('SELECT config FROM iam_revision WHERE id = ?');
        $st->execute([$id]);
        $raw = $st->fetchColumn();
        if (!is_string($raw)) {
            throw new \InvalidArgumentException('Revision unbekannt.');
        }
        return $this->save((array) json_decode($raw, true), $by, $actorRoles, 'Wiederherstellung von Revision ' . $id, $id);
    }

    /**
     * Erklärt, warum Rollen eine Berechtigung haben oder nicht (Herkunft und Ausschlussgrund). Reine Lesefunktion, Grundlage des Simulators.
     * @param list<string> $roles @return array{allowed:bool,via:list<array{role:string,source:string}>,reason:string,locked:bool}
     */
    public static function explain(array $roles, string $perm, array $cfg): array
    {
        $base = Authorization::defaultRolesFor($perm);
        $eff = self::effectiveRoles($perm, $cfg);
        if ($base === [] && !in_array($perm, self::EDITABLE, true)) {
            return ['allowed' => false, 'via' => [], 'reason' => 'Unbekannte Berechtigung: verweigert (Deny by Default).', 'locked' => true];
        }
        $via = [];
        foreach (array_values(array_intersect($roles, $eff)) as $r) {
            $via[] = ['role' => $r, 'source' => in_array($r, $base, true) ? 'Standard' : 'Konfiguration (zusätzlich gewährt)'];
        }
        $locked = !in_array($perm, self::EDITABLE, true);
        if ($via !== []) {
            return ['allowed' => true, 'via' => $via, 'reason' => 'Gewährt durch ' . implode(', ', array_map(static fn($v) => preg_replace('/^BlogSite\./', '', $v['role']), $via)) . '.', 'locked' => $locked];
        }
        $removed = array_values(array_intersect($roles, array_diff($base, $eff)));
        $need = implode(', ', array_map(static fn($r) => preg_replace('/^BlogSite\./', '', $r), $eff));
        return ['allowed' => false, 'via' => [], 'locked' => $locked, 'reason' => $removed !== [] ? 'Durch die Konfiguration entzogen. Erforderlich ist eine der Rollen: ' . $need . '.' : 'Keine der Rollen genügt. Erforderlich ist eine von: ' . ($need !== '' ? $need : '–') . '.'];
    }
}
