<?php
declare(strict_types=1);

namespace BlogSite\Setup;

/** Einmaliger, zeitlich begrenzter Bootstrap-Token; serverseitig nur der Hash (Setup-ADR, Abschnitt 8). */
final class BootstrapToken
{
    public function __construct(private readonly string $file)
    {
    }

    /** Erzeugt einen Token, gibt ihn ein einziges Mal im Klartext zurück. */
    public function issue(int $ttlSeconds = 3600, ?int $now = null): string
    {
        $token = bin2hex(random_bytes(32));
        $data = json_encode(['hash' => hash('sha256', $token), 'expires' => ($now ?? time()) + $ttlSeconds]);
        $tmp = $this->file . '.tmp';
        file_put_contents($tmp, $data, LOCK_EX);
        @chmod($tmp, 0600);
        rename($tmp, $this->file);
        return $token;
    }

    public function verify(string $given, ?int $now = null): bool
    {
        $data = is_file($this->file) ? json_decode((string) file_get_contents($this->file), true) : null;
        if (!is_array($data) || !isset($data['hash'], $data['expires']) || ($now ?? time()) > (int) $data['expires']) {
            return false;
        }
        return hash_equals((string) $data['hash'], hash('sha256', $given));
    }

    public function invalidate(): void
    {
        if (is_file($this->file)) {
            unlink($this->file);
        }
    }
}
