<?php
declare(strict_types=1);

namespace BlogSite\Agents;

/** Versandweg, der zusätzlich eine HTML-Fassung (mit Textalternative) verschicken kann. Wer ihn nicht umsetzt, bekommt nur den Text. */
interface HtmlMailer extends Mailer
{
    /** @param list<string> $to */
    public function sendHtml(array $to, string $from, string $subject, string $text, string $html): bool;
}
