<?php
declare(strict_types=1);

namespace BlogSite\Azure;

use BlogSite\Auth\{AppTokenProvider, CurlHttp};
use BlogSite\Env;

/** Baut den Queue-Sender aus einer Azure-Verbindung und dem Sender-Zertifikat (AZURE_CERT_PATH/AZURE_KEY_PATH). Tokens nur im Speicher. */
final class QueueFactory
{
    /** Token-Beschaffung des Senders (nur mit Zertifikat, Schlüssel, Client-ID und aktiver Verbindung). @param array<string,mixed> $azure @return ?\Closure fn():string */
    public static function tokenFn(array $azure): ?\Closure
    {
        $root = dirname(__DIR__, 2);
        $c = Env::get('AZURE_CERT_PATH') ? \BlogSite\Admin\CertFiles::absolute((string) Env::get('AZURE_CERT_PATH'), $root) : '';
        $k = Env::get('AZURE_KEY_PATH') ? \BlogSite\Admin\CertFiles::absolute((string) Env::get('AZURE_KEY_PATH'), $root) : '';
        $client = (string) ($azure['sender_client_id'] ?? '');
        if ($c === '' || $k === '' || $client === '' || !is_file($c) || !is_file($k)) {
            return null;
        }
        $tokens = new AppTokenProvider((string) $azure['tenant_id'], $client, (string) file_get_contents($c), (string) file_get_contents($k), new CurlHttp());
        return static fn() => $tokens->token('https://storage.azure.com/.default');
    }

    /** @param array<string,mixed> $azure Zeile aus azure_connections */
    public static function sender(array $azure): ?QueueClient
    {
        $root = dirname(__DIR__, 2);
        $c = Env::get('AZURE_CERT_PATH') ? \BlogSite\Admin\CertFiles::absolute((string) Env::get('AZURE_CERT_PATH'), $root) : '';
        $k = Env::get('AZURE_KEY_PATH') ? \BlogSite\Admin\CertFiles::absolute((string) Env::get('AZURE_KEY_PATH'), $root) : '';
        $client = (string) ($azure['sender_client_id'] ?? '');
        if ($c === '' || $k === '' || $client === '' || !is_file($c) || !is_file($k) || !(int) ($azure['enabled'] ?? 0)) {
            return null;
        }
        $tokens = new AppTokenProvider((string) $azure['tenant_id'], $client, (string) file_get_contents($c), (string) file_get_contents($k), new CurlHttp());
        return new QueueClient((string) $azure['storage_account'], static fn() => $tokens->token('https://storage.azure.com/.default'));
    }
}
