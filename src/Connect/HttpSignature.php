<?php
declare(strict_types=1);

namespace BlogSite\Connect;

/**
 * HTTP Message Signatures (RFC 9421), Algorithmus ecdsa-p256-sha256, mit Content-Digest (RFC 9530, sha-256).
 * Die Kryptografie liefert OpenSSL; hier liegen nur Zerlegung und Signaturbasis. Unterstützte Komponenten:
 * @method, @target-uri, @authority, @path, @query sowie die Felder content-digest und content-type.
 */
final class HttpSignature
{
    public const ALG = 'ecdsa-p256-sha256';
    public const REQUIRED = ['@method', '@target-uri', 'content-digest'];
    private const COMPONENTS = ['@method', '@target-uri', '@authority', '@path', '@query', 'content-digest', 'content-type'];

    public static function contentDigest(string $body): string
    {
        return 'sha-256=:' . base64_encode(hash('sha256', $body, true)) . ':';
    }

    /**
     * Zerlegt Signature-Input und Signature (Label sig1).
     * @return array{components:list<string>,params:array<string,string|int>,paramLine:string,signature:string}|null
     */
    public static function parse(string $sigInput, string $signature): ?array
    {
        if (!preg_match('/^sig1=\(((?:"[@a-z-]+"(?: |(?=\))))*)\)((?:;[a-z]+=(?:"[^"\\\\]*"|\d+))*)$/', trim($sigInput), $m)) {
            return null;
        }
        if (!preg_match('/^sig1=:([A-Za-z0-9+\/]+={0,2}):$/', trim($signature), $s)) {
            return null;
        }
        $components = $m[1] === '' ? [] : array_map(static fn($c) => trim($c, '"'), explode(' ', $m[1]));
        foreach ($components as $c) {
            if (!in_array($c, self::COMPONENTS, true)) {
                return null;
            }
        }
        if (count($components) !== count(array_unique($components))) {
            return null;
        }
        $params = [];
        if ($m[2] !== '' && preg_match_all('/;([a-z]+)=("[^"\\\\]*"|\d+)/', $m[2], $pm, PREG_SET_ORDER)) {
            foreach ($pm as $p) {
                $params[$p[1]] = $p[2][0] === '"' ? trim($p[2], '"') : (int) $p[2];
            }
        }
        $raw = base64_decode($s[1], true);
        if ($raw === false || strlen($raw) !== 64) {
            return null;
        }
        return ['components' => $components, 'params' => $params, 'paramLine' => '(' . $m[1] . ')' . $m[2], 'signature' => $raw];
    }

    /**
     * @param list<string> $components
     * @param array{method:string,uri:string,headers:array<string,string>} $req
     */
    public static function base(array $components, string $paramLine, array $req): ?string
    {
        $u = parse_url($req['uri']);
        if (!is_array($u) || !isset($u['scheme'], $u['host'])) {
            return null;
        }
        $lines = [];
        foreach ($components as $c) {
            $v = match ($c) {
                '@method' => strtoupper($req['method']),
                '@target-uri' => $req['uri'],
                '@authority' => strtolower($u['host']) . (isset($u['port']) ? ':' . $u['port'] : ''),
                '@path' => ($u['path'] ?? '/') ?: '/',
                '@query' => '?' . ($u['query'] ?? ''),
                default => $req['headers'][$c] ?? null,
            };
            if ($v === null || preg_match('/[\r\n]/', $v)) {
                return null;
            }
            $lines[] = '"' . $c . '": ' . $v;
        }
        $lines[] = '"@signature-params": ' . $paramLine;
        return implode("\n", $lines);
    }

    /** Prüft die Signatur gegen ein öffentliches Zertifikat bzw. einen öffentlichen Schlüssel (PEM). */
    public static function verifyRaw(string $base, string $rawSignature, string $publicPem): bool
    {
        $key = openssl_pkey_get_public($publicPem);
        if ($key === false) {
            return false;
        }
        return openssl_verify($base, self::rawToDer($rawSignature), $key, OPENSSL_ALGO_SHA256) === 1;
    }

    /**
     * Client-Seite (Tests, Werkzeuge): erzeugt die drei Header. Der private Schlüssel verlässt diese Funktion nie.
     * @return array{Content-Digest:string,Signature-Input:string,Signature:string}
     */
    public static function sign(string $method, string $uri, string $body, string $contentType, string $privatePem, string $keyId, int $created, string $nonce, int $ttl = 120): array
    {
        $digest = self::contentDigest($body);
        $comps = ['@method', '@target-uri', 'content-digest', 'content-type'];
        $paramLine = '(' . implode(' ', array_map(static fn($c) => '"' . $c . '"', $comps)) . ');created=' . $created . ';expires=' . ($created + $ttl)
            . ';nonce="' . $nonce . '";keyid="' . $keyId . '";alg="' . self::ALG . '"';
        $base = self::base($comps, $paramLine, ['method' => $method, 'uri' => $uri, 'headers' => ['content-digest' => $digest, 'content-type' => $contentType]]);
        $key = openssl_pkey_get_private($privatePem);
        if ($base === null || $key === false || !openssl_sign($base, $der, $key, OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('Signatur nicht möglich');
        }
        return ['Content-Digest' => $digest, 'Signature-Input' => 'sig1=' . $paramLine, 'Signature' => 'sig1=:' . base64_encode(self::derToRaw($der)) . ':'];
    }

    public static function derToRaw(string $der): string
    {
        $o = 2 + (ord($der[1]) & 0x80 ? (ord($der[1]) & 0x7F) : 0);
        $rl = ord($der[$o + 1]);
        $r = substr($der, $o + 2, $rl);
        $sl = ord($der[$o + 3 + $rl]);
        $s = substr($der, $o + 4 + $rl, $sl);
        return str_pad(ltrim($r, "\0"), 32, "\0", STR_PAD_LEFT) . str_pad(ltrim($s, "\0"), 32, "\0", STR_PAD_LEFT);
    }

    public static function rawToDer(string $raw): string
    {
        $int = static function (string $x): string {
            $x = ltrim($x, "\0");
            if ($x === '' || (ord($x[0]) & 0x80)) {
                $x = "\0" . $x;
            }
            return "\x02" . chr(strlen($x)) . $x;
        };
        $body = $int(substr($raw, 0, 32)) . $int(substr($raw, 32, 32));
        return "\x30" . (strlen($body) > 127 ? "\x81" . chr(strlen($body)) : chr(strlen($body))) . $body;
    }
}
