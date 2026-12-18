<?php
declare(strict_types=1);

namespace BlogSite\Editorial;

/** Fachlich abgelehnter Upload; die Meldung ist für Nutzer bestimmt und enthält keine Inhalte. */
final class DraftRejected extends \RuntimeException
{
}
