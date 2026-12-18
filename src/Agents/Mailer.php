<?php
declare(strict_types=1);

namespace BlogSite\Agents;

/** Versandweg für Benachrichtigungen. Austauschbar (Tests, später SMTP). */
interface Mailer
{
    /** @param list<string> $to */
    public function send(array $to, string $from, string $subject, string $body): bool;
}
