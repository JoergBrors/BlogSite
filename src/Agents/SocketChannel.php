<?php
declare(strict_types=1);

namespace BlogSite\Agents;

/** Echte TCP-Verbindung mit festen Zeitlimits; TLS-Zertifikat und Hostname werden immer geprüft. */
final class SocketChannel implements SmtpChannel
{
    /** @var resource */
    private $fp;

    public function __construct(private readonly string $host, int $port, int $timeout = 10)
    {
        if (!preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$/i', $host) || $port < 1 || $port > 65535) {
            throw new \RuntimeException('SMTP-Ziel ungültig');
        }
        $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $host, 'SNI_enabled' => true, 'allow_self_signed' => false]]);
        $fp = @stream_socket_client("tcp://{$host}:{$port}", $e, $s, $timeout, STREAM_CLIENT_CONNECT, $ctx);
        if (!$fp) {
            throw new \RuntimeException('SMTP-Verbindung fehlgeschlagen');
        }
        stream_set_timeout($fp, $timeout);
        $this->fp = $fp;
    }

    public function readLine(): ?string
    {
        $l = fgets($this->fp, 1024);
        return $l === false ? null : rtrim($l, "\r\n");
    }

    public function write(string $data): void
    {
        if (@fwrite($this->fp, $data) === false) {
            throw new \RuntimeException('SMTP-Schreibfehler');
        }
    }

    public function startTls(): bool
    {
        return @stream_socket_enable_crypto($this->fp, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT) === true;
    }

    public function close(): void
    {
        @fclose($this->fp);
    }
}
