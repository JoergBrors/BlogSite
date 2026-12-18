<?php
declare(strict_types=1);
// Prüft den Zustand der Geheimnisse (Ablauf, Zusammenpassen, Dateirechte), ohne Werte auszugeben. Exitcode 1 bei warn/critical/error/missing.
// Gedacht für Cron (monatlich) und vor jedem Release. Siehe docs/SECRET-ROTATION.md.
require __DIR__ . '/../vendor/autoload.php';
BlogSite\Env::load(__DIR__ . '/../config');
$inv = new BlogSite\Security\SecretInventory(static fn(string $k) => BlogSite\Env::get($k), dirname(__DIR__) . '/public', static fn() => new DateTimeImmutable('now', new DateTimeZone('UTC')));
$bad = 0;
foreach ($inv->check() as $r) {
    echo str_pad(strtoupper($r['status']), 9) . str_pad($r['name'], 28) . $r['detail'] . "\n";
    $bad += $r['status'] === 'ok' ? 0 : 1;
}
exit($bad ? 1 : 0);
