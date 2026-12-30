<?php
declare(strict_types=1);

namespace BlogSite\Mcp;

/** Fehler mit maschinenlesbarem Code (ADR-CONNECT-019): invalid_argument, not_found, idempotency_conflict, forbidden, pending_publication. */
final class McpError extends \InvalidArgumentException
{
    public function __construct(string $message, public readonly string $errorCode = 'invalid_argument')
    {
        parent::__construct($message);
    }
}
