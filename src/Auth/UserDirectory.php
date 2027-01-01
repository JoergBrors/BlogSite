<?php
declare(strict_types=1);

namespace BlogSite\Auth;

use PDO;

/**
 * Benutzerübersicht aus tatsächlichen Anmeldungen. Maßgeblich bleibt Entra ID: Diese Tabelle ist ein Schnappschuss (oid + Rollen der letzten
 * Anmeldung), kein Verzeichnis. Keine Namen und keine E-Mail-Adressen. Änderungen an Rollen erfolgen ausschließlich in Entra.
 */
final class UserDirectory
{
    /** Rollenkombinationen, die das Vier-Augen-Prinzip untergraben können (Erstellen und Prüfen/Freigeben/Veröffentlichen in einer Person). */
    private const CREATE = [Authorization::AUTHOR, Authorization::EDITOR];
    private const CHECK = [Authorization::REVIEWER, Authorization::PUBLISHER];

    public function __construct(private readonly PDO $pdo, private readonly \Closure $now)
    {
    }

    private function ts(): string
    {
        return ($this->now)()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /** Wird nach erfolgreicher Anmeldung aufgerufen; Fehler dürfen die Anmeldung nie verhindern. */
    public function touch(Identity $id, bool $login = true): void
    {
        try {
            $roles = implode(',', Authorization::filterRoles($id->roles));
            $this->pdo->prepare('INSERT INTO known_users (oid, roles, first_seen, last_login) VALUES (?,?,?,?)
                ON DUPLICATE KEY UPDATE roles = VALUES(roles)' . ($login ? ', last_login = VALUES(last_login), logins = logins + 1' : '') . '')
                ->execute([substr($id->oid, 0, 64), $roles, $this->ts(), $this->ts()]);
            IamConfig::recordClaims($this->pdo, $id->unmapped, $this->ts());
        } catch (\Throwable $e) {
            error_log('BlogSite user directory failed: ' . $e::class);
        }
    }

    /**
     * @return list<array{oid:string, roles:list<string>, first_seen:string, last_login:string, logins:int, conflict:bool, stale:bool}>
     */
    public function list(?string $role = null, int $limit = 200, int $staleDays = 90): array
    {
        $rows = $this->pdo->query('SELECT oid, roles, first_seen, last_login, logins FROM known_users ORDER BY last_login DESC LIMIT ' . (int) $limit)->fetchAll();
        $stale = ($this->now)()->setTimezone(new \DateTimeZone('UTC'))->modify("-{$staleDays} days")->format('Y-m-d H:i:s');
        $out = [];
        foreach ($rows as $r) {
            $roles = $r['roles'] === '' ? [] : explode(',', $r['roles']);
            if ($role !== null && $role !== '' && !in_array($role, $roles, true)) {
                continue;
            }
            $out[] = ['oid' => $r['oid'], 'roles' => $roles, 'first_seen' => $r['first_seen'], 'last_login' => $r['last_login'], 'logins' => (int) $r['logins'],
                'conflict' => (bool) array_intersect($roles, self::CREATE) && (bool) array_intersect($roles, self::CHECK),
                'stale' => $r['last_login'] < $stale];
        }
        return $out;
    }
}
