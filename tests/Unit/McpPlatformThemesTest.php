<?php
declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\Mcp\{McpServer, Profiles};
use PHPUnit\Framework\TestCase;

/** Jedes MCP-Werkzeug muss auf der Seite „MCP-Plattform“ in einer definierten Themengruppe stehen (sonst lässt es sich nicht freischalten). */
final class McpPlatformThemesTest extends TestCase
{
    public function testEveryToolHasAThemeThatIsRendered(): void
    {
        $themeOf = Profiles::THEME_OF;
        $themes = Profiles::groups();
        $missing = [];
        foreach (array_keys(McpServer::catalog()) as $tool) {
            if (!isset($themeOf[$tool]) || !in_array($themeOf[$tool], $themes, true)) {
                $missing[] = $tool;
            }
        }
        $this->assertSame([], $missing, 'Werkzeuge ohne Themengruppe in der Profil-Registry (Profiles::THEME_OF)');
    }
}
