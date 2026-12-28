<?php

declare(strict_types=1);

namespace BlogSite\ShortLinks;

use PDO;

/** Lokale Umsetzung auf der eigenen Datenbank (STRATO, kein Dauerprozess). */
final class LocalShortLinks implements ShortLinkProvider
{
    public const CODE_LEN = 8;
    public const MAX_URL = 2000;
    private const ALPHABET = 'abcdefghijklmnopqrstuvwxyz0123456789';

    /** @param \Closure():\DateTimeImmutable $now */
    public function __construct(private readonly PDO $pdo, private readonly string $baseUrl, private readonly int $keyId = 0, private readonly ?\Closure $now = null, private readonly ?string $allowedHost = null)
    {
    }

    public static function validCode(string $c): bool
    {
        return preg_match('/^[a-z0-9]{4,16}$/', $c) === 1;
    }

    /** Öffentliche Kurzadressen enthalten mindestens eine Ziffer, damit sie nie mit festen Seitennamen kollidieren. */
    public static function routable(string $c): bool
    {
        return preg_match('/^(?=[a-z]*\d)[a-z0-9]{8}$/', $c) === 1;
    }

    public static function validTarget(string $u): bool
    {
        $p = parse_url($u);
        return strlen($u) <= self::MAX_URL && $p !== false && ($p['scheme'] ?? '') === 'https' && !empty($p['host']) && !isset($p['user']) && !isset($p['pass'])
            && !preg_match('/[\x00-\x20\x7F<>"\\\\]/', $u) && !preg_match('/^(localhost|.*\.(local|internal|localhost))$/i', (string) $p['host']) && filter_var((string) $p['host'], FILTER_VALIDATE_IP) === false;
    }

    private function now(): \DateTimeImmutable
    {
        return $this->now ? ($this->now)() : new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    private function ts(\DateTimeImmutable $t): string
    {
        return $t->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private function newCode(): string
    {
        do {
            $c = '';
            for ($i = 0; $i < self::CODE_LEN; $i++) {
                $c .= self::ALPHABET[random_int(0, 35)];
            }
        } while (!self::routable($c));
        return $c;
    }

    public function create(string $url, array $opts = []): array
    {
        $url = trim($url);
        if (!self::validTarget($url)) {
            throw new \InvalidArgumentException('Ziel muss eine https-Adresse mit gültigem Host sein (höchstens ' . self::MAX_URL . ' Zeichen).');
        }
        if ($this->allowedHost !== null && strcasecmp((string) parse_url($url, PHP_URL_HOST), $this->allowedHost) !== 0) {
            throw new \InvalidArgumentException('Ziel nicht erlaubt (Host).');
        }
        $sha = hash('sha256', $url);
        $ex = $this->pdo->prepare('SELECT code FROM short_links WHERE key_id = ? AND target_sha = ?');
        $ex->execute([$this->keyId, $sha]);
        $old = $ex->fetchColumn();
        if (!isset($opts['code']) && $old !== false) {
            return $this->out((string) $old, $url, false); // gleiches Ziel desselben Schlüssels: derselbe Code
        }
        $expires = null;
        if (isset($opts['expiresAt'])) {
            try {
                $e = new \DateTimeImmutable((string) $opts['expiresAt']);
            } catch (\Throwable) {
                throw new \InvalidArgumentException('expiresAt ungültig (ISO 8601).');
            }
            if ($e <= $this->now() || $e > $this->now()->modify('+5 years')) {
                throw new \InvalidArgumentException('expiresAt muss in der Zukunft und innerhalb von 5 Jahren liegen.');
            }
            $expires = $this->ts($e);
        }
        $custom = isset($opts['code']) ? (string) $opts['code'] : null;
        if ($custom !== null && !self::routable($custom)) {
            throw new \InvalidArgumentException('code: genau 8 Zeichen aus a–z und 0–9 mit mindestens einer Ziffer.');
        }
        $ins = $this->pdo->prepare('INSERT INTO short_links (code, target, target_sha, key_id, created_at, expires_at) VALUES (?,?,?,?,?,?)');
        for ($try = 0; $try < 8; $try++) {
            $code = $custom ?? $this->newCode();
            try {
                $ins->execute([$code, $url, $custom !== null && $old !== false ? hash('sha256', $url . '#' . $code) : $sha, $this->keyId, $this->ts($this->now()), $expires]);
                return $this->out($code, $url, true);
            } catch (\PDOException $e) {
                if ($custom !== null) {
                    throw new \InvalidArgumentException('Dieser code ist bereits vergeben.');
                }
            }
        }
        throw new \RuntimeException('Kein freier Code gefunden.');
    }

    /** @return array{code:string,short:string,url:string,created:bool} */
    private function out(string $code, string $url, bool $created): array
    {
        return ['code' => $code, 'short' => rtrim($this->baseUrl, '/') . '/' . $code, 'url' => $url, 'created' => $created];
    }

    public function resolve(string $code): ?string
    {
        if (!self::validCode($code)) {
            return null;
        }
        $s = $this->pdo->prepare('SELECT target, expires_at, active FROM short_links WHERE code = ?');
        $s->execute([$code]);
        $r = $s->fetch();
        if (!$r || (int) $r['active'] !== 1 || ($r['expires_at'] !== null && (string) $r['expires_at'] <= $this->ts($this->now()))) {
            return null;
        }
        $this->pdo->prepare('UPDATE short_links SET hits = hits + 1 WHERE code = ?')->execute([$code]);
        return (string) $r['target'];
    }

    /** @return ?array{code:string,url:string,hits:int,createdAt:string,expiresAt:?string,active:bool} nur Eigentum des Schlüssels */
    public function info(string $code): ?array
    {
        $s = $this->pdo->prepare('SELECT code, target, hits, created_at, expires_at, active FROM short_links WHERE code = ? AND key_id = ?');
        $s->execute([$code, $this->keyId]);
        $r = $s->fetch();
        return $r ? ['code' => (string) $r['code'], 'url' => (string) $r['target'], 'hits' => (int) $r['hits'], 'createdAt' => (string) $r['created_at'], 'expiresAt' => $r['expires_at'] !== null ? (string) $r['expires_at'] : null, 'active' => (int) $r['active'] === 1] : null;
    }

    public function deactivate(string $code): bool
    {
        $u = $this->pdo->prepare('UPDATE short_links SET active = 0 WHERE code = ? AND key_id = ? AND active = 1');
        $u->execute([$code, $this->keyId]);
        return $u->rowCount() === 1;
    }

    public function createdToday(): int
    {
        $s = $this->pdo->prepare('SELECT COUNT(*) FROM short_links WHERE key_id = ? AND created_at >= ?');
        $s->execute([$this->keyId, $this->ts($this->now()->setTime(0, 0))]);
        return (int) $s->fetchColumn();
    }
}
