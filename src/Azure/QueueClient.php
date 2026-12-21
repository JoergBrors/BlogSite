<?php
declare(strict_types=1);

namespace BlogSite\Azure;

/**
 * Azure Queue Storage über REST (ADR-INFRA-008): nur Nachricht senden (Rolle „Message Sender“) und Länge lesen (Reader).
 * Token per Entra client_credentials (kein Shared Key). Nachrichten enthalten nur neutrale Metadaten und die Job-ID.
 */
final class QueueClient
{
    public const VERSION = '2023-11-03';
    public const MAX_TEXT = 48000; // 64 KiB nach Base64

    /** @var \Closure(string,string,array<string,string>,string):array{0:int,1:array<string,string>,2:string} */
    private readonly \Closure $transport;

    /**
     * @param \Closure():string $token liefert ein Bearer-Token für https://storage.azure.com/.default
     * @param ?\Closure $transport (method, url, headers, body) → [status, headers(lowercase), body]; Standard: curl
     * @param string $endpoint Vorlage mit %s für das Speicherkonto (Tests: lokaler Mock)
     */
    public function __construct(private readonly string $account, private readonly \Closure $token, ?\Closure $transport = null, private readonly string $endpoint = 'https://%s.queue.core.windows.net')
    {
        if (preg_match('/^[a-z0-9]{3,24}$/', $account) !== 1) {
            throw new \InvalidArgumentException('Speicherkonto ungültig.');
        }
        $this->transport = $transport ?? self::curl(...);
    }

    public static function validQueueName(string $n): bool
    {
        return preg_match('/^[a-z0-9](?:[a-z0-9]|-(?=[a-z0-9])){1,61}[a-z0-9]$/', $n) === 1;
    }

    /** Sendet eine Textnachricht (wird Base64-kodiert). @throws \RuntimeException ohne Token-/Inhaltsdetails */
    public function put(string $queue, string $text, int $ttlSeconds = 86400): void
    {
        if (!self::validQueueName($queue) || strlen($text) > self::MAX_TEXT) {
            throw new \InvalidArgumentException('Queue oder Nachricht ungültig.');
        }
        $xml = '<?xml version="1.0" encoding="utf-8"?><QueueMessage><MessageText>' . base64_encode($text) . '</MessageText></QueueMessage>';
        [$status] = $this->call('POST', "/{$queue}/messages?messagettl=" . max(60, min(604800, $ttlSeconds)), $xml);
        if ($status !== 201) {
            throw new \RuntimeException('Queue-Senden abgelehnt (HTTP ' . $status . ').');
        }
    }

    /** Ungefähre Nachrichtenzahl (Metadaten, Reader-Recht). */
    public function approximateCount(string $queue): int
    {
        if (!self::validQueueName($queue)) {
            throw new \InvalidArgumentException('Queue ungültig.');
        }
        [$status, $h] = $this->call('GET', "/{$queue}?comp=metadata", '');
        if ($status !== 200) {
            throw new \RuntimeException('Queue-Metadaten nicht lesbar (HTTP ' . $status . ').');
        }
        return (int) ($h['x-ms-approximate-messages-count'] ?? 0);
    }

    /** @return array{0:int,1:array<string,string>,2:string} */
    private function call(string $method, string $path, string $body): array
    {
        $headers = ['authorization' => 'Bearer ' . ($this->token)(), 'x-ms-version' => self::VERSION, 'x-ms-date' => gmdate('D, d M Y H:i:s') . ' GMT'];
        if ($body !== '') {
            $headers['content-type'] = 'application/xml';
        }
        return ($this->transport)($method, sprintf($this->endpoint, $this->account) . $path, $headers, $body);
    }

    /** @return array{0:int,1:array<string,string>,2:string} */
    private static function curl(string $method, string $url, array $headers, string $body): array
    {
        $ch = curl_init($url);
        $h = [];
        foreach ($headers as $k => $v) {
            $h[] = "$k: $v";
        }
        $out = [];
        curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $h, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            CURLOPT_HEADERFUNCTION => static function ($c, $line) use (&$out) {
                if (str_contains($line, ':')) {
                    [$k, $v] = explode(':', $line, 2);
                    $out[strtolower(trim($k))] = trim($v);
                }
                return strlen($line);
            }] + ($body !== '' ? [CURLOPT_POSTFIELDS => $body] : []));
        $res = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($res === false) {
            throw new \RuntimeException('Azure nicht erreichbar.');
        }
        return [$status, $out, (string) $res];
    }
}
