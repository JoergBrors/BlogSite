<?php
// Hilfswerkzeug für tests/e2e/mcp-endpoint.mjs (nur synthetische Daten): legt ein Token an bzw. räumt auf.
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';
\BlogSite\Env::load(dirname(__DIR__, 2) . '/config');
$pdo = \BlogSite\Db::pdo();
$now = static fn() => new DateTimeImmutable('now', new DateTimeZone('UTC'));
switch ($argv[1] ?? '') {
    case 'token':
        echo (new \BlogSite\Mcp\Tokens($pdo, $now))->createPersonal('tst-e2e', explode(',', $argv[2]), 'E2E', 1)['token'];
        break;
    case 'cleanup':
        $pdo->exec("DELETE FROM mcp_tokens WHERE owner_oid = 'tst-e2e'");
        $pdo->exec("DELETE FROM mcp_clients WHERE name LIKE 'E2E%' OR name = 'MCP-Client'");
        $pdo->exec("DELETE FROM mcp_tool_grants WHERE tool = 'zz'");
        echo 'ok';
        break;
}
