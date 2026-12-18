<?php
declare(strict_types=1);

namespace BlogSite\Pool;

/**
 * Konfiguration at rest (ADR-INFRA-006): XChaCha20-Poly1305 mit Schlüsselring des Blog-Servers.
 * POOL_CONFIG_KEYS="id:base64key,id2:base64key" – der erste Eintrag verschlüsselt, alle entschlüsseln (Rotation mit reencrypt()).
 * Die Schlüssel stehen in config/.env außerhalb des Webroots, nie in der Datenbank und nie im Repository.
 */
final class ConfigVault
{
    /** @var array<string,string> */
    private array $keys = [];
    private string $active;

    public function __construct(string $ring)
    {
        foreach (array_filter(array_map('trim', explode(',', $ring))) as $entry) {
            if (preg_match('/^([a-z0-9]{1,16}):([A-Za-z0-9+\/]{43}=)$/', $entry, $m) !== 1 || strlen((string) base64_decode($m[2], true)) !== 32) {
                throw new \InvalidArgumentException('POOL_CONFIG_KEYS: Format id:base64(32 Byte).');
            }
            $this->keys[$m[1]] = base64_decode($m[2], true);
            $this->active ??= $m[1];
        }
        if ($this->keys === []) {
            throw new \InvalidArgumentException('POOL_CONFIG_KEYS fehlt.');
        }
    }

    public static function generateKeyEntry(string $id): string
    {
        return $id . ':' . base64_encode(random_bytes(32));
    }

    public function activeId(): string
    {
        return $this->active;
    }

    public function seal(string $plain, string $context): string
    {
        $nonce = random_bytes(24);
        $ct = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plain, $this->ad($this->active, $context), $nonce, $this->keys[$this->active]);
        return $this->active . '.' . base64_encode($nonce . $ct);
    }

    /** @throws \RuntimeException */
    public function open(string $sealed, string $context): string
    {
        $p = explode('.', $sealed, 2);
        $raw = count($p) === 2 && isset($this->keys[$p[0]]) ? base64_decode($p[1], true) : false;
        if ($raw === false || strlen($raw) < 24 + 16) {
            throw new \RuntimeException('Konfiguration nicht lesbar.');
        }
        $plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($raw, 24), $this->ad($p[0], $context), substr($raw, 0, 24), $this->keys[$p[0]]);
        if ($plain === false) {
            throw new \RuntimeException('Konfiguration nicht lesbar.');
        }
        return $plain;
    }

    public function needsRotation(string $sealed): bool
    {
        return !str_starts_with($sealed, $this->active . '.');
    }

    public function reencrypt(string $sealed, string $context): string
    {
        return $this->seal($this->open($sealed, $context), $context);
    }

    private function ad(string $keyId, string $context): string
    {
        return 'blogsite-pool-config|' . $keyId . '|' . $context; // bindet das Chiffrat an Kennung und Agent
    }
}
