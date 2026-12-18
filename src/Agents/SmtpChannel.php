<?php
declare(strict_types=1);

namespace BlogSite\Agents;

/** Zeilenorientierter Kanal zu einem SMTP-Server (austauschbar für Tests). */
interface SmtpChannel
{
    public function readLine(): ?string;

    public function write(string $data): void;

    public function startTls(): bool;

    public function close(): void;
}
