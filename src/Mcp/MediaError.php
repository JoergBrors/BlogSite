<?php
declare(strict_types=1);

namespace BlogSite\Mcp;

/** Medienfehler mit maschinenlesbarem Code (ADR-CONNECT-016). Die Meldung enthält nie Adressen, Tokens oder Stacktraces. */
final class MediaError extends \InvalidArgumentException
{
    public function __construct(public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }
}
