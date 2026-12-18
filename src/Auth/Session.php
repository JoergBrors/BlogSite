<?php
declare(strict_types=1);

namespace BlogSite\Auth;

/** Serverseitige Sitzung: Secure/HttpOnly/SameSite=Lax (nötig für den OIDC-Redirect), ID-Wechsel nach Login, Speicher außerhalb des Webroots. */
final class Session
{
    private static bool $started = false;

    public static function start(string $savePath, bool $secure, SessionPolicy $policy = new SessionPolicy()): void
    {
        if (self::$started) {
            return;
        }
        if (!is_dir($savePath)) {
            mkdir($savePath, 0700, true);
        }
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_trans_sid', '0');
        session_save_path($savePath);
        session_name($secure ? '__Host-blogsite' : 'blogsite_dev');
        session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $secure, 'httponly' => true, 'samesite' => 'Lax']);
        session_start();
        self::$started = true;
        $now = time();
        if (isset($_SESSION['login_at']) && $policy->expired((int) $_SESSION['login_at'], (int) ($_SESSION['last_seen'] ?? 0), $now)) {
            self::destroy();
            session_start();
        }
        if (isset($_SESSION['login_at'])) {
            $_SESSION['last_seen'] = $now;
        }
    }

    public static function login(Identity $id): void
    {
        session_regenerate_id(true); // Session-Fixation verhindern
        $_SESSION = ['tid' => $id->tid, 'oid' => $id->oid, 'name' => $id->name, 'roles' => $id->roles, 'login_at' => time(), 'last_seen' => time(), 'csrf' => bin2hex(random_bytes(32))];
    }

    public static function identity(): ?Identity
    {
        if (!isset($_SESSION['oid'], $_SESSION['tid'])) {
            return null;
        }
        return new Identity((string) $_SESSION['tid'], (string) $_SESSION['oid'], (string) ($_SESSION['name'] ?? ''), (array) ($_SESSION['roles'] ?? []));
    }

    public static function destroy(): void
    {
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', ['expires' => time() - 3600, 'path' => $p['path'], 'secure' => $p['secure'], 'httponly' => true, 'samesite' => 'Lax']);
            session_destroy();
        }
    }

    public static function csrfToken(): string
    {
        return $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
    }

    public static function csrfValid(?string $given): bool
    {
        return is_string($given) && isset($_SESSION['csrf']) && hash_equals($_SESSION['csrf'], $given);
    }
}
