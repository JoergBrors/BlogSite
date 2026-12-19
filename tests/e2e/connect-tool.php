<?php
// Hilfswerkzeug für tests/e2e/agent-interop.mjs: legt Verbindungen an/bestätigt/widerruft/räumt auf (nur synthetische Testdaten).
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';
\BlogSite\Env::load(dirname(__DIR__, 2) . '/config');
$svc = new \BlogSite\Connect\ConnectService(\BlogSite\Db::pdo(), static fn() => new DateTimeImmutable('now', new DateTimeZone('UTC')));
switch ($argv[1] ?? '') {
    case 'begin':
        $r = $svc->begin('test-interop-' . bin2hex(random_bytes(2)), 'docker', ['agent.claim', 'agent.result'], 'interop');
        echo $r['id'] . ' ' . $r['code'];
        break;
    case 'confirm':
        echo $svc->confirm((int) $argv[2]) ? 'ok' : 'fail';
        break;
    case 'revoke':
        $svc->revoke((int) $argv[2]);
        echo 'ok';
        break;
    case 'remove':
        $svc->remove((int) $argv[2]);
        echo 'ok';
        break;
}
