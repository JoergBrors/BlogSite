<?php
declare(strict_types=1);
// Schlüsselring für die Pool-Konfiguration (ADR-INFRA-006). Aufruf:
//   php tools/pool-key.php generate [id]   → gibt einen neuen Eintrag "id:base64" aus (in config/.env als POOL_CONFIG_KEYS eintragen; neuer Eintrag VOR den alten)
//   php tools/pool-key.php reencrypt       → verschlüsselt alle Konfigurationen mit dem aktiven (ersten) Schlüssel neu
require __DIR__ . '/../vendor/autoload.php';
BlogSite\Env::load(__DIR__ . '/../config');
$cmd = $argv[1] ?? '';
if ($cmd === 'generate') {
    $id = $argv[2] ?? 'k' . gmdate('ymd');
    fwrite(STDOUT, BlogSite\Pool\ConfigVault::generateKeyEntry($id) . PHP_EOL);
    fwrite(STDERR, "In config/.env: POOL_CONFIG_KEYS=<neu>,<alt>  (Schlüssel nie ins Repository, nie ausgeben/loggen).\n");
    exit(0);
}
if ($cmd === 'reencrypt') {
    $ring = BlogSite\Env::get('POOL_CONFIG_KEYS');
    if (!$ring) { fwrite(STDERR, "POOL_CONFIG_KEYS fehlt.\n"); exit(2); }
    $svc = new BlogSite\Pool\PoolService(BlogSite\Db::pdo(), new BlogSite\Pool\ConfigVault($ring), static fn() => new DateTimeImmutable('now', new DateTimeZone('UTC')));
    fwrite(STDOUT, $svc->reencryptAll() . " Konfiguration(en) neu verschlüsselt.\n");
    exit(0);
}
fwrite(STDERR, "Aufruf: pool-key.php generate [id] | reencrypt\n");
exit(2);
