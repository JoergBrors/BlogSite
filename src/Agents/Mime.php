<?php
declare(strict_types=1);

namespace BlogSite\Agents;

/** Baut den Rumpf einer multipart/alternative-Nachricht (Text und HTML, beides UTF-8, base64). */
final class Mime
{
    /** @return array{0:string,1:string} Content-Type-Wert (mit Grenze) und Nachrichtenrumpf */
    public static function alternative(string $text, string $html): array
    {
        $b = '=_bs_' . bin2hex(random_bytes(12));
        $part = static fn(string $type, string $body): string => "--{$b}\r\nContent-Type: {$type}; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($body), 76, "\r\n");
        return ["multipart/alternative; boundary=\"{$b}\"", $part('text/plain', $text) . $part('text/html', $html) . "--{$b}--\r\n"];
    }
}
