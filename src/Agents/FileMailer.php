<?php
declare(strict_types=1);

namespace BlogSite\Agents;

/** Lokaler Mail-Fänger für Entwicklung und Tests (ADR-INFRA-007): schreibt Nachrichten als JSON-Zeilen in eine Datei, versendet nichts. */
final class FileMailer implements HtmlMailer
{
    public function __construct(private readonly string $file)
    {
    }

    public function send(array $to, string $from, string $subject, string $body): bool
    {
        return file_put_contents($this->file, json_encode(['to' => $to, 'from' => $from, 'subject' => $subject, 'body' => $body], JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX) !== false;
    }

    public function sendHtml(array $to, string $from, string $subject, string $text, string $html): bool
    {
        return file_put_contents($this->file, json_encode(['to' => $to, 'from' => $from, 'subject' => $subject, 'body' => $text, 'html' => $html], JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX) !== false;
    }
}
