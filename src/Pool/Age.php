<?php
declare(strict_types=1);

namespace BlogSite\Pool;

/**
 * age-Verschlüsselung (X25519-Empfänger) nur zum VERSCHLÜSSELN. Entschlüsseln kann PHP bewusst nicht:
 * private age-Schlüssel gehören nie auf den Host (ADR-INFRA-006). Format: age-encryption.org/v1.
 */
final class Age
{
    private const CHARSET = 'qpzry9x8gf2tvdw0s3jn54khce6mua7l';

    /** @return string 32 Byte Public Key @throws \InvalidArgumentException */
    public static function decodeRecipient(string $recipient): string
    {
        $r = strtolower(trim($recipient));
        if (!str_starts_with($r, 'age1') || strlen($r) > 90 || $recipient !== trim($recipient) || strtolower($recipient) !== $recipient) {
            throw new \InvalidArgumentException('Kein gültiger age-Empfänger (age1…).');
        }
        $data = substr($r, 4);
        $vals = [];
        for ($i = 0, $n = strlen($data); $i < $n; $i++) {
            $p = strpos(self::CHARSET, $data[$i]);
            if ($p === false) {
                throw new \InvalidArgumentException('Kein gültiger age-Empfänger (Zeichensatz).');
            }
            $vals[] = $p;
        }
        if (count($vals) < 6) {
            throw new \InvalidArgumentException('Kein gültiger age-Empfänger.');
        }
        // Prüfsumme: hrp-expand + (Zeichen nach dem Trenner "1") inkl. 6 Prüfzeichen muss 1 ergeben.
        if (self::polymod(array_merge(self::hrpExpand('age'), $vals)) !== 1) {
            throw new \InvalidArgumentException('Kein gültiger age-Empfänger (Prüfsumme).');
        }
        $vals = array_slice($vals, 0, -6);
        $acc = 0;
        $bits = 0;
        $out = '';
        foreach ($vals as $v) {
            $acc = (($acc << 5) | $v) & 0xFFFFFFF;
            $bits += 5;
            while ($bits >= 8) {
                $bits -= 8;
                $out .= chr(($acc >> $bits) & 0xFF);
            }
        }
        if (strlen($out) !== 32 || $bits >= 5 || ($bits > 0 && ($acc & ((1 << $bits) - 1)) !== 0)) {
            throw new \InvalidArgumentException('Kein gültiger age-Empfänger (Länge).');
        }
        return $out;
    }

    /** Kurzer, stabiler Fingerabdruck zum Abgleich durch Menschen (erste 16 Hex-Zeichen von SHA-256 des Public Keys, gruppiert). */
    public static function fingerprint(string $recipient): string
    {
        return implode(' ', str_split(substr(hash('sha256', self::decodeRecipient($recipient)), 0, 16), 4));
    }

    /** @param list<string> $recipients age1…-Empfänger @return string age-Datei (binär) */
    public static function encrypt(string $plaintext, array $recipients): string
    {
        if ($recipients === [] || count($recipients) > 4) {
            throw new \InvalidArgumentException('1–4 Empfänger.');
        }
        $fileKey = random_bytes(16);
        $header = "age-encryption.org/v1\n";
        foreach ($recipients as $rcp) {
            $pk = self::decodeRecipient($rcp);
            $esk = random_bytes(32);
            $epk = sodium_crypto_scalarmult_base($esk);
            $shared = sodium_crypto_scalarmult($esk, $pk);
            $wrapKey = hash_hkdf('sha256', $shared, 32, 'age-encryption.org/v1/X25519', $epk . $pk);
            $wrapped = sodium_crypto_aead_chacha20poly1305_ietf_encrypt($fileKey, '', str_repeat("\0", 12), $wrapKey);
            $header .= '-> X25519 ' . self::b64($epk) . "\n" . self::b64($wrapped) . "\n";
            sodium_memzero($esk);
            sodium_memzero($shared);
        }
        $header .= '---';
        $mac = hash_hmac('sha256', $header, hash_hkdf('sha256', $fileKey, 32, 'header', ''), true);
        $out = $header . ' ' . self::b64($mac) . "\n";
        $nonce = random_bytes(16);
        $out .= $nonce;
        $key = hash_hkdf('sha256', $fileKey, 32, 'payload', $nonce);
        $chunks = $plaintext === '' ? [''] : str_split($plaintext, 65536);
        $last = count($chunks) - 1;
        foreach ($chunks as $i => $c) {
            // Nonce: 11 Byte Big-Endian-Zähler + 1 Byte Final-Flag
            $n = str_repeat("\0", 3) . pack('J', $i) . ($i === $last ? "\x01" : "\x00");
            $out .= sodium_crypto_aead_chacha20poly1305_ietf_encrypt($c, '', $n, $key);
        }
        sodium_memzero($fileKey);
        sodium_memzero($key);
        return $out;
    }

    private static function b64(string $b): string
    {
        return rtrim(base64_encode($b), '=');
    }

    /** @param list<int> $values */
    private static function polymod(array $values): int
    {
        $gen = [0x3b6a57b2, 0x26508e6d, 0x1ea119fa, 0x3d4233dd, 0x2a1462b3];
        $chk = 1;
        foreach ($values as $v) {
            $top = $chk >> 25;
            $chk = (($chk & 0x1ffffff) << 5) ^ $v;
            for ($i = 0; $i < 5; $i++) {
                if (($top >> $i) & 1) {
                    $chk ^= $gen[$i];
                }
            }
        }
        return $chk;
    }

    /** @return list<int> */
    private static function hrpExpand(string $hrp): array
    {
        $o = [];
        for ($i = 0, $n = strlen($hrp); $i < $n; $i++) {
            $o[] = ord($hrp[$i]) >> 5;
        }
        $o[] = 0;
        for ($i = 0, $n = strlen($hrp); $i < $n; $i++) {
            $o[] = ord($hrp[$i]) & 31;
        }
        return $o;
    }
}
