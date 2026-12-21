<?php
declare(strict_types=1);

namespace BlogSite\Mcp;

final class OAuthException extends \RuntimeException
{
    public function __construct(public readonly string $error, string $description = '', public readonly bool $redirectable = true)
    {
        parent::__construct($description !== '' ? $description : $error);
    }
}
