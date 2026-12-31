<?php
declare(strict_types=1);

// Überwachung aktiver Catalogs (ADR-CATALOG-030, AP9). Für den Cron-Betrieb auf STRATO (kein Dauerprozess): prüft, schlägt vor, ändert NIE eine aktive Konfiguration.
// Aufruf: php tools/engineering-monitor.php [--dry]   (--dry: nur anzeigen, nichts anlegen)
require dirname(__DIR__) . '/vendor/autoload.php';

use BlogSite\{Db, Env};
use BlogSite\Catalog\EngineeringMonitor;

Env::load(dirname(__DIR__) . '/config');
$m = new EngineeringMonitor(Db::pdo(), static fn() => new DateTimeImmutable('now', new DateTimeZone('UTC')));
$scan = $m->scan();
echo count($scan), " Catalog(s) mit Auffälligkeiten\n";
foreach ($scan as $x) {
    echo '- ', $x['catalog'], ': ', implode(', ', array_column($x['findings'], 'id')), "\n";
}
if (!in_array('--dry', $argv, true)) {
    foreach ($m->propose($scan) as $p) {
        echo 'Vorschlag ', $p['runId'], ' für ', $p['catalog'], $p['reused'] ? ' (bereits vorhanden)' : ' (neu)', "\n";
    }
}
