<?php
declare(strict_types=1);

namespace BlogSite\Connect;

/** Die Runtime ist nicht (mehr) die aktive Zuweisung des Workloads; Meldungen werden abgewiesen (HTTP 409). */
final class StaleAssignment extends \RuntimeException
{
}
