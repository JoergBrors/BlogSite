<?php
declare(strict_types=1);

namespace BlogSite\Auth;

/** Meldungen sind neutral und enthalten keine Tokens oder Claims (SEC-11). */
final class OidcException extends \RuntimeException
{
}
