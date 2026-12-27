<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\View;
use PHPUnit\Framework\TestCase;

/** MCP-Quellen (templates/mcp-quellen.php): Status je Server, Freigabe direkt aus der Prüfung, Warten auf Anmeldung am Agent. Synthetische Daten. */
final class McpSourcesPageTest extends TestCase
{
    public function testStatesFromProbesReportsAndApprovals(): void
    {
        $row = static fn(string $name, string $code, array $data, bool $done = true) => ['runtime' => 'rt', 'type' => 'mcp', 'target' => "https://mcp.example.org/$name", 'name' => $name, 'conn' => 7, 'code' => $done ? $code : null, 'at' => '2026-12-27 10:00:00', 'done' => $done, 'data' => $data, 'hint' => 'Hinweis'];
        $vars = ['csrf' => 'x', 'message' => null, 'ok' => true, 'runtimes' => [['id' => 7, 'name' => 'rt']], 'reported' => ['zz-auth/lookup' => ['rt']],
            'mcp' => [['id' => 1, 'name' => 'zz-live', 'url' => 'https://mcp.example.org/zz-live', 'description' => '', 'tools' => ['search'], 'enabled' => 1]],
            'probeRows' => [$row('zz-open', 'ok', ['a' => 'none', 't' => ['zz-open/search', 'zz-open/fetch']]), $row('zz-wait', 'auth_required', [], false), $row('zz-oauth', 'auth_required', ['a' => 'oauth']), $row('zz-auth', 'auth_required', ['a' => 'oauth'])]];
        set_error_handler(static function (int $no, string $msg): bool {
            throw new \ErrorException($msg, 0, $no);
        });
        try {
            $html = View::render('mcp-quellen', $vars);
        } finally {
            restore_error_handler();
        }
        foreach (['Freigegeben und aktiv', 'Erreichbar – Werkzeuge gefunden', 'Wartet auf den Agent', 'Wartet auf Anmeldung am Agent', 'Angemeldet – Werkzeuge gefunden', 'value="zz-open/fetch"', 'value="zz-auth/lookup"', 'id="mcp-wait"', 'data-check-all'] as $t) {
            self::assertStringContainsString($t, $html, $t);
        }
        self::assertStringNotContainsString('value="zz-oauth/', $html, 'ohne gemeldete Werkzeuge keine Auswahl');
    }
}
