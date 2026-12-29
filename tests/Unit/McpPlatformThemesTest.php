<?php
declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\Mcp\McpServer;
use PHPUnit\Framework\TestCase;

/** Jedes MCP-Werkzeug muss auf der Seite „MCP-Plattform“ in einer definierten Themengruppe stehen (sonst lässt es sich nicht freischalten). */
final class McpPlatformThemesTest extends TestCase
{
    public function testEveryToolHasAThemeThatIsRendered(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/templates/mcp-plattform.php');
        preg_match("/\\\$themeOf = \\[(.*?)\\];\\s*\\\$themes = \\[(.*?)\\];\\s*\\\$dlgHead/s", $src, $m);
        $this->assertNotEmpty($m, 'themeOf/themes nicht gefunden');
        preg_match_all("/'([a-z_]+)' => '([^']+)'/", $m[1], $map, PREG_SET_ORDER);
        $themeOf = array_column($map, 2, 1);
        preg_match_all("/'([^']+)' => '/", $m[2], $th);
        $themes = $th[1];
        $missing = [];
        foreach (array_keys(McpServer::catalog()) as $tool) {
            if (!isset($themeOf[$tool]) || !in_array($themeOf[$tool], $themes, true)) {
                $missing[] = $tool;
            }
        }
        $this->assertSame([], $missing, 'Werkzeuge ohne Themengruppe auf der MCP-Plattform-Seite');
    }
}
