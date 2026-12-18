<?php
declare(strict_types=1);

namespace BlogSite\Agents;

/** Versand über PHP mail() (auf STRATO verfügbar). Adressen und Betreff werden gegen Header-Injektion geprüft; Text ist reiner UTF-8-Text. */
final class PhpMailer implements Mailer
{
    public function send(array $to, string $from, string $subject, string $body): bool
    {
        $clean = static fn(string $v): bool => !preg_match('/[\r\n\x00,<>]/', $v) && filter_var($v, FILTER_VALIDATE_EMAIL) !== false;
        if (!$to || !$clean($from) || count(array_filter($to, $clean)) !== count($to) || preg_match('/[\r\n\x00]/', $subject)) {
            return false;
        }
        $headers = "From: {$from}\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\nX-Auto-Response-Suppress: All";
        return @mail(implode(', ', $to), '=?UTF-8?B?' . base64_encode($subject) . '?=', str_replace("\n", "\r\n", str_replace("\r\n", "\n", $body)), $headers);
    }
}
