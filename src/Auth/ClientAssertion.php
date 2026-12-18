<?php
declare(strict_types=1);

namespace BlogSite\Auth;

use Firebase\JWT\JWT;

/** Zertifikatsbasierte Client Assertion (RFC 7523) für Entra: kein Client Secret. */
final class ClientAssertion
{
    public static function build(string $clientId, string $tokenEndpoint, string $certPem, string $keyPem): string
    {
        $der = base64_decode(preg_replace('/-----[^-]+-----|\s+/', '', $certPem) ?? '', true);
        if ($der === false || $der === '') {
            throw new OidcException('Zertifikat ungültig');
        }
        $now = time();
        return JWT::encode([
            'iss' => $clientId, 'sub' => $clientId, 'aud' => $tokenEndpoint,
            'jti' => bin2hex(random_bytes(16)), 'nbf' => $now, 'exp' => $now + 600,
        ], $keyPem, 'RS256', null, ['x5t#S256' => rtrim(strtr(base64_encode(hash('sha256', $der, true)), '+/', '-_'), '=')]);
    }
}
