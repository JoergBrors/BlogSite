<?php
declare(strict_types=1);

namespace BlogSite\Identity;

use BlogSite\Agents\Mailer;
use PDO;

/**
 * Zentrale Agent-Benutzer (ADR-IAM-011..014): Einladung, Passwort (Argon2id), E-Mail-Code, runtime-gebundene Autorisierung (PKCE).
 * Es werden nur Hashes von Codes und Tokens gespeichert; Passwörter, Codes und Tokens erscheinen nie in Logs oder Audit.
 */
final class AgentUsers
{
    public const ROLES = ['runtime_admin', 'workload_admin', 'operator', 'provider_admin', 'mcp_admin', 'security_admin', 'auditor', 'viewer'];
    public const MIN_PASSWORD = 12;
    public const CODE_TTL = 300;
    public const CODE_ATTEMPTS = 5;
    public const RESEND_AFTER = 0;
    public const AUTH_TTL = 120;
    public const INVITE_TTL = 72 * 3600;
    public const RESET_TTL = 3600;
    private const REDIRECT = '#^http://(localhost|127\.0\.0\.1):\d{2,5}/auth/callback$#';

    /** @param \Closure():\DateTimeImmutable $now @param list<string> $allowedDomains */
    public function __construct(
        private readonly PDO $pdo,
        private readonly \Closure $now,
        private readonly ?Mailer $mailer,
        private readonly string $from,
        private readonly string $secret,
        private readonly string $baseUrl,
        private readonly array $allowedDomains = ['brors.net'],
    ) {
    }

    private function ts(int $offset = 0): string
    {
        return ($this->now)()->setTimezone(new \DateTimeZone('UTC'))->modify(($offset >= 0 ? '+' : '') . $offset . ' seconds')->format('Y-m-d H:i:s');
    }

    private function h(string $v): string
    {
        return hash_hmac('sha256', $v, $this->secret);
    }

    /** Absender muss zu einer autorisierten Domain gehören (ADR-INFRA-007). */
    public function senderAllowed(): bool
    {
        $at = strrpos($this->from, '@');
        return $at !== false && filter_var($this->from, FILTER_VALIDATE_EMAIL) !== false && in_array(strtolower(substr($this->from, $at + 1)), $this->allowedDomains, true);
    }

    /** @param array<string,string> $vars */
    /** Ergebnis des letzten Code-Versands dieser Instanz: null = kein Versand versucht, false = technisch fehlgeschlagen. Nur nach erfolgreicher Passwortprüfung auswertbar. */
    public ?bool $lastCodeMailOk = null;
    public bool $lastNotAssigned = false;

    /** Technischer Grund der letzten fehlgeschlagenen Codeprüfung (nur für Audit; nie Code oder Hash). */
    public ?string $lastCodeFailure = null;
    /** Grund, warum begin() abgelehnt hat (nur fürs Audit/Debugging): bad_params | connection_inactive */
    public ?string $lastBeginFailure = null;

    private function mail(array $user, string $type, array $vars): bool
    {
        if ($this->mailer === null || !$this->senderAllowed()) {
            return false;
        }
        $m = AgentMail::render($type, (string) $user['lang'], $vars + ['name' => (string) $user['display_name']]);
        try {
            return $this->mailer->send([(string) $user['email']], $this->from, $m['subject'], $m['body']);
        } catch (\Throwable) {
            return false;
        }
    }

    private function token(int $userId, string $purpose, int $ttl): string
    {
        $this->pdo->prepare('UPDATE agent_tokens SET used_at = ? WHERE user_id = ? AND purpose = ? AND used_at IS NULL')->execute([$this->ts(), $userId, $purpose]);
        $raw = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $this->pdo->prepare('INSERT INTO agent_tokens (user_id, purpose, token_hash, expires_at) VALUES (?,?,?,?)')->execute([$userId, $purpose, $this->h($raw), $this->ts($ttl)]);
        return $raw;
    }

    public static function passwordProblem(string $pw, string $email = ''): ?string
    {
        if (mb_strlen($pw) < self::MIN_PASSWORD) {
            return 'Das Passwort muss mindestens ' . self::MIN_PASSWORD . ' Zeichen lang sein.';
        }
        if (strlen($pw) > 200) {
            return 'Das Passwort ist zu lang (höchstens 200 Zeichen).';
        }
        if ($email !== '' && strtolower($pw) === strtolower($email)) {
            return 'Das Passwort darf nicht der E-Mail-Adresse entsprechen.';
        }
        return null;
    }

    // ---- Verwaltung ---------------------------------------------------------------------------------------------------------------

    /**
     * Legt ein Konto an und verschickt die Einladung. Kein Passwort wird erzeugt oder verschickt.
     * @param array<int,string> $runtimes connection_id => Rolle
     * @return array{id:int,sent:bool}
     */
    public function invite(string $email, string $name, string $lang, array $runtimes, ?string $by): array
    {
        $email = strtolower(trim($email));
        $name = trim($name);
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || strlen($email) > 190 || $name === '' || mb_strlen($name) > 80) {
            throw new \InvalidArgumentException('Name oder E-Mail-Adresse ungültig.');
        }
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('INSERT INTO agent_users (email, display_name, lang, status, created_by, created_at) VALUES (?,?,?,?,?,?)')
                ->execute([$email, $name, $lang === 'en' ? 'en' : 'de', 'invited', $by, $this->ts()]);
            $id = (int) $this->pdo->lastInsertId();
            foreach ($runtimes as $conn => $role) {
                $this->assign($id, (int) $conn, (string) $role);
            }
            $raw = $this->token($id, 'invite', self::INVITE_TTL);
            $this->pdo->commit();
        } catch (\PDOException $e) {
            $this->pdo->rollBack();
            throw new \InvalidArgumentException('Diese E-Mail-Adresse ist bereits eingeladen.');
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
        return ['id' => $id, 'sent' => $this->mail($this->user($id) ?? [], 'invite', ['link' => $this->baseUrl . '/auth/agent/einladung?t=' . $raw])];
    }

    public function assign(int $userId, int $conn, string $role): void
    {
        if (!in_array($role, self::ROLES, true)) {
            throw new \InvalidArgumentException('Rolle ungültig.');
        }
        $c = $this->pdo->prepare('SELECT 1 FROM connect_connections WHERE id = ?');
        $c->execute([$conn]);
        if (!$c->fetchColumn()) {
            throw new \InvalidArgumentException('Runtime unbekannt.');
        }
        $this->pdo->prepare('INSERT INTO agent_user_runtimes (user_id, connection_id, role, created_at) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE role = VALUES(role)')->execute([$userId, $conn, $role, $this->ts()]);
    }

    public function unassign(int $userId, int $conn): void
    {
        $this->pdo->prepare('DELETE FROM agent_user_runtimes WHERE user_id = ? AND connection_id = ?')->execute([$userId, $conn]);
    }

    /** @return array<string,mixed>|null */
    public function user(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM agent_users WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch() ?: null;
    }

    /** @return list<array<string,mixed>> */
    public function users(): array
    {
        $rows = $this->pdo->query('SELECT id, email, display_name, lang, status, last_login_at, created_at FROM agent_users ORDER BY display_name')->fetchAll();
        $as = $this->pdo->query('SELECT r.user_id, r.connection_id, r.role, c.name FROM agent_user_runtimes r JOIN connect_connections c ON c.id = r.connection_id ORDER BY c.name')->fetchAll();
        foreach ($rows as &$r) {
            $r['runtimes'] = array_values(array_filter($as, static fn($a) => (int) $a['user_id'] === (int) $r['id']));
        }
        return $rows;
    }

    /** Sperrt (widerruft Sitzungen) oder entsperrt ein Konto. */
    public function setLocked(int $id, bool $lock): void
    {
        $u = $this->user($id);
        if (!$u) {
            return;
        }
        if ($lock) {
            $this->pdo->prepare("UPDATE agent_users SET status = 'locked', session_version = session_version + 1 WHERE id = ?")->execute([$id]);
            $this->mail($u, 'locked', []);
        } else {
            $this->pdo->prepare("UPDATE agent_users SET status = IF(password_hash IS NULL, 'invited', 'active'), failed_count = 0, locked_until = NULL WHERE id = ?")->execute([$id]);
        }
    }

    public function revokeSessions(int $id): void
    {
        $this->pdo->prepare('UPDATE agent_users SET session_version = session_version + 1 WHERE id = ?')->execute([$id]);
    }

    public function remove(int $id): void
    {
        $this->pdo->prepare('DELETE FROM agent_users WHERE id = ?')->execute([$id]);
    }

    /** Neue Einladung bzw. Rücksetz-Link (nur für Administratoren). */
    public function resend(int $id): bool
    {
        $u = $this->user($id);
        if (!$u) {
            return false;
        }
        if ($u['password_hash'] === null) {
            return $this->mail($u, 'invite', ['link' => $this->baseUrl . '/auth/agent/einladung?t=' . $this->token($id, 'invite', self::INVITE_TTL)]);
        }
        return $this->mail($u, 'reset', ['link' => $this->baseUrl . '/auth/agent/passwort-neu?t=' . $this->token($id, 'reset', self::RESET_TTL)]);
    }

    /** Passwort vergessen: antwortet nach außen immer gleich (keine Kontoerkennung). */
    public function requestReset(string $email): void
    {
        $st = $this->pdo->prepare("SELECT * FROM agent_users WHERE email = ? AND status = 'active'");
        $st->execute([strtolower(trim($email))]);
        if ($u = $st->fetch()) {
            $this->mail($u, 'reset', ['link' => $this->baseUrl . '/auth/agent/passwort-neu?t=' . $this->token((int) $u['id'], 'reset', self::RESET_TTL)]);
        }
    }

    /** Prüft einen Einmal-Token, ohne ihn zu verbrauchen. @return array<string,mixed>|null Konto */
    public function tokenUser(string $raw, string $purpose): ?array
    {
        $st = $this->pdo->prepare('SELECT u.* FROM agent_tokens t JOIN agent_users u ON u.id = t.user_id WHERE t.token_hash = ? AND t.purpose = ? AND t.used_at IS NULL AND t.expires_at > ?');
        $st->execute([$this->h($raw), $purpose, $this->ts()]);
        return $st->fetch() ?: null;
    }

    /** Vergibt ein Passwort per Einmal-Token (Einladung oder Zurücksetzen); verbraucht den Token atomar und beendet alle Sitzungen. */
    public function setPassword(string $raw, string $purpose, string $password): bool
    {
        $u = $this->tokenUser($raw, $purpose);
        if (!$u || self::passwordProblem($password, (string) $u['email']) !== null) {
            return false;
        }
        $use = $this->pdo->prepare('UPDATE agent_tokens SET used_at = ? WHERE token_hash = ? AND purpose = ? AND used_at IS NULL AND expires_at > ?');
        $use->execute([$this->ts(), $this->h($raw), $purpose, $this->ts()]);
        if ($use->rowCount() !== 1) {
            return false;
        }
        $this->pdo->prepare("UPDATE agent_users SET password_hash = ?, status = IF(status = 'locked', 'locked', 'active'), session_version = session_version + 1, failed_count = 0, locked_until = NULL, password_changed_at = ? WHERE id = ?")
            ->execute([password_hash($password, PASSWORD_ARGON2ID), $this->ts(), $u['id']]);
        if ($purpose === 'reset') {
            $this->mail($u, 'password_changed', []);
        }
        return true;
    }

    // ---- Anmeldung einer Runtime --------------------------------------------------------------------------------------------------

    /**
     * Beginnt einen Anmeldevorgang (Parameter kommen von der lokalen Oberfläche der Runtime).
     * @return string|null Vorgangs-ID oder null bei ungültigen Parametern
     */
    public function begin(int $conn, string $state, string $challenge, string $redirect): ?string
    {
        $this->lastBeginFailure = null;
        if (preg_match('/^[A-Za-z0-9_-]{16,128}$/', $state) !== 1 || preg_match('/^[A-Za-z0-9_-]{43}$/', $challenge) !== 1 || preg_match(self::REDIRECT, $redirect) !== 1) {
            $this->lastBeginFailure = 'bad_params';
            return null;
        }
        $c = $this->pdo->prepare("SELECT 1 FROM connect_connections WHERE id = ? AND status = 'active'");
        $c->execute([$conn]);
        if (!$c->fetchColumn()) {
            $this->lastBeginFailure = 'connection_inactive';
            return null;
        }
        $id = bin2hex(random_bytes(16));
        $this->pdo->prepare('INSERT INTO agent_auth_requests (id, connection_id, redirect_uri, state_value, challenge, expires_at, created_at) VALUES (?,?,?,?,?,?,?)')
            ->execute([$id, $conn, $redirect, $state, $challenge, $this->ts(900), $this->ts()]);
        $this->pdo->prepare('DELETE FROM agent_auth_requests WHERE expires_at < ?')->execute([$this->ts(-3600)]);
        return $id;
    }

    /** @return array{connection_id:int,stage:string}|null */
    public function request(string $rid): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM agent_auth_requests WHERE id = ? AND expires_at > ?');
        $st->execute([$rid, $this->ts()]);
        return $st->fetch() ?: null;
    }

    /**
     * Stufe 1: Passwort prüfen. Antwort nach außen gleichförmig: true = Code-Eingabe anzeigen (auch wenn kein Code verschickt wurde),
     * false = Anmeldedaten falsch. Ein Konto ohne Zuordnung zur Runtime erhält keinen Code.
     */
    public function password(string $rid, string $email, string $password): bool
    {
        $req = $this->request($rid);
        if (!$req || $req['stage'] !== 'started') {
            return false;
        }
        $st = $this->pdo->prepare('SELECT * FROM agent_users WHERE email = ?');
        $st->execute([strtolower(trim($email))]);
        $u = $st->fetch() ?: null;
        $now = $this->ts();
        $locked = $u && ($u['status'] === 'locked' || ($u['locked_until'] !== null && $u['locked_until'] > $now));
        $dummy = '$argon2id$v=19$m=65536,t=4,p=1$ZHVtbXlkdW1teWR1bW15$0000000000000000000000000000000000000000000';
        $okPw = password_verify($password, $u && $u['password_hash'] !== null ? (string) $u['password_hash'] : $dummy);
        if (!$u || !$okPw || $locked || $u['status'] !== 'active') {
            if ($u && !$locked && $u['status'] === 'active') {
                $this->pdo->prepare('UPDATE agent_users SET failed_count = failed_count + 1, locked_until = IF(failed_count + 1 >= 10, ?, locked_until) WHERE id = ?')->execute([$this->ts(900), $u['id']]);
            }
            return false;
        }
        $this->pdo->prepare('UPDATE agent_users SET failed_count = 0 WHERE id = ?')->execute([$u['id']]);
        $a = $this->pdo->prepare('SELECT 1 FROM agent_user_runtimes WHERE user_id = ? AND connection_id = ?');
        $a->execute([$u['id'], $req['connection_id']]);
        $assigned = (bool) $a->fetchColumn();
        $this->lastNotAssigned = !$assigned;
        $this->pdo->prepare("UPDATE agent_auth_requests SET user_id = ?, stage = 'code_sent' WHERE id = ? AND stage = 'started'")->execute([$assigned ? $u['id'] : null, $rid]);
        if ($assigned) {
            $this->sendCode($rid, $u);
        }
        return true;
    }

    /** Erzeugt und versendet einen neuen Code; ohne Wartezeit (Begrenzung nur über den Ratenbegrenzer). @param array<string,mixed> $u */
    private function sendCode(string $rid, array $u): bool
    {
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $up = $this->pdo->prepare("UPDATE agent_auth_requests SET code_hash = ?, code_sent_at = ?, code_expires_at = ?, code_attempts = 0 WHERE id = ? AND stage = 'code_sent' AND (code_sent_at IS NULL OR code_sent_at <= ?)");
        $up->execute([$this->h('code|' . $rid . '|' . $code), $this->ts(), $this->ts(self::CODE_TTL), $rid, $this->ts(-self::RESEND_AFTER)]);
        if ($up->rowCount() !== 1) {
            return false;
        }
        $this->lastCodeMailOk = $this->mail($u, 'login_code', ['code' => $code, 'minutes' => (string) (self::CODE_TTL / 60)]);
        return $this->lastCodeMailOk;
    }

    /** Neuen Code anfordern (Wartezeit 60 s). */
    public function resendCode(string $rid): bool
    {
        $req = $this->request($rid);
        if (!$req || $req['stage'] !== 'code_sent' || $req['user_id'] === null) {
            return false;
        }
        $u = $this->user((int) $req['user_id']);
        return $u !== null && $this->sendCode($rid, $u);
    }

    /**
     * Stufe 2: E-Mail-Code prüfen. Bei Erfolg wird der Code atomar verbraucht und der Weiterleitungs-URI mit Autorisierungscode geliefert.
     * @return string|null Ziel-URI bei Erfolg
     */
    public function verifyCode(string $rid, string $code): ?string
    {
        $this->lastCodeFailure = 'no_request';
        $req = $this->request($rid);
        if (!$req) {
            return null;
        }
        if ($req['stage'] !== 'code_sent') {
            $this->lastCodeFailure = 'stage_' . $req['stage']; // z. B. issued: der Code wurde bereits eingelöst
            return null;
        }
        // Fehlversuch zählen, bevor geprüft wird (kein Raten durch parallele Anfragen)
        $cnt = $this->pdo->prepare("UPDATE agent_auth_requests SET code_attempts = code_attempts + 1 WHERE id = ? AND stage = 'code_sent' AND code_attempts < ?");
        $cnt->execute([$rid, self::CODE_ATTEMPTS]);
        if ($cnt->rowCount() !== 1) {
            $this->lastCodeFailure = 'attempts';
            return null;
        }
        if ($req['user_id'] === null || $req['code_hash'] === null) {
            $this->lastCodeFailure = 'no_code';
            return null;
        }
        if ($req['code_expires_at'] === null || (string) $req['code_expires_at'] <= $this->ts()) {
            $this->lastCodeFailure = 'expired';
            return null;
        }
        $code = preg_replace('/\s+/', '', $code) ?? '';
        if (preg_match('/^\d{6}$/', $code) !== 1) {
            $this->lastCodeFailure = 'format';
            return null;
        }
        if (!hash_equals((string) $req['code_hash'], $this->h('code|' . $rid . '|' . $code))) {
            $this->lastCodeFailure = 'mismatch';
            return null;
        }
        $auth = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $up = $this->pdo->prepare("UPDATE agent_auth_requests SET stage = 'issued', code_hash = NULL, auth_code_hash = ?, auth_expires_at = ? WHERE id = ? AND stage = 'code_sent' AND code_expires_at > ?");
        $up->execute([$this->h('auth|' . $auth), $this->ts(self::AUTH_TTL), $rid, $this->ts()]);
        if ($up->rowCount() !== 1) {
            $this->lastCodeFailure = 'race';
            return null;
        }
        $this->lastCodeFailure = null;
        $this->pdo->prepare('UPDATE agent_users SET last_login_at = ? WHERE id = ?')->execute([$this->ts(), $req['user_id']]);
        return $req['redirect_uri'] . '?' . http_build_query(['code' => $auth, 'state' => $req['state_value']]);
    }

    /**
     * Die Runtime löst den Autorisierungscode über ihren zertifikatsgebundenen Kanal ein (PKCE, einmalig, an die Runtime gebunden).
     * @return array{oid:string,name:string,role:string,sv:int}|null
     */
    public function exchange(int $conn, string $code, string $verifier): ?array
    {
        if (preg_match('/^[A-Za-z0-9_-]{43,128}$/', $verifier) !== 1 || preg_match('/^[A-Za-z0-9_-]{20,100}$/', $code) !== 1) {
            return null;
        }
        $st = $this->pdo->prepare("SELECT * FROM agent_auth_requests WHERE auth_code_hash = ? AND connection_id = ? AND stage = 'issued' AND auth_expires_at > ?");
        $st->execute([$this->h('auth|' . $code), $conn, $this->ts()]);
        $req = $st->fetch();
        if (!$req) {
            return null;
        }
        $expect = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        $use = $this->pdo->prepare("UPDATE agent_auth_requests SET stage = 'used', auth_code_hash = NULL WHERE id = ? AND stage = 'issued'");
        $use->execute([$req['id']]);
        if ($use->rowCount() !== 1 || !hash_equals((string) $req['challenge'], $expect)) {
            return null;
        }
        $q = $this->pdo->prepare("SELECT u.id, u.display_name, u.session_version, r.role FROM agent_users u JOIN agent_user_runtimes r ON r.user_id = u.id AND r.connection_id = ? WHERE u.id = ? AND u.status = 'active'");
        $q->execute([$conn, $req['user_id']]);
        $r = $q->fetch();
        return $r ? ['oid' => 'au-' . $r['id'], 'name' => (string) $r['display_name'], 'role' => (string) $r['role'], 'sv' => (int) $r['session_version']] : null;
    }

    /** Benutzerliste einer Runtime für das Desired-Paket: nur ID, Anzeigename, Rolle, Sitzungsversion. @return list<array<string,mixed>> */
    public function packageUsers(int $conn): array
    {
        $st = $this->pdo->prepare("SELECT u.id, u.display_name, u.session_version, r.role FROM agent_user_runtimes r JOIN agent_users u ON u.id = r.user_id WHERE r.connection_id = ? AND u.status = 'active' ORDER BY u.id");
        $st->execute([$conn]);
        return array_map(static fn($x) => ['oid' => 'au-' . $x['id'], 'role' => $x['role'], 'name' => $x['display_name'], 'sv' => (int) $x['session_version']], $st->fetchAll());
    }
}
