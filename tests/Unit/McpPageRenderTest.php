<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\Mcp\McpServer;
use BlogSite\View;
use PHPUnit\Framework\TestCase;

/** Rendert templates/mcp-plattform.php: keine PHP-Meldungen, Gliederung 1–4, Werkzeuge nach Themen, Eingaben nur in Dialogen. */
final class McpPageRenderTest extends TestCase
{
    public function testPageIsStructuredByTopicWithDialogs(): void
    {
        $tools = array_map(static fn($n) => ['name' => $n, 'desc' => McpServer::catalog()[$n][0], 'scope' => McpServer::catalog()[$n][2], 'on' => true], array_keys(McpServer::catalog()));
        $vars = ['csrf' => 'x', 'message' => null, 'ok' => true, 'newToken' => null, 'manage' => true, 'tokens' => [], 'tools' => $tools,
            'clients' => [['client_id' => 'mcpc_1', 'name' => 'ChatGPT', 'redirect_uris' => '["https://chatgpt.com/cb"]', 'source' => 'dcr', 'enabled' => 1, 'created_at' => '2026-12-22 00:00:00']],
            'groups' => [['id' => 1, 'name' => 'test', 'mcp_enabled' => 1, 'mcp_component' => 'redaktion', 'queue_name' => 'test']],
            'jobs' => [], 'counts' => [], 'canWrite' => true, 'base' => 'https://blog.example'];
        set_error_handler(static function (int $no, string $msg): bool {
            throw new \ErrorException($msg, 0, $no);
        });
        try {
            $html = View::render('mcp-plattform', $vars);
        } finally {
            restore_error_handler();
        }
        foreach (['1. Verbindung für KI-Clients', '2. Zugang: Clients und Tokens', '3. Werkzeuge nach Themen', '4. Aufträge und Verarbeitungsgruppe', 'Review (Prüfhinweise)', 'Entwürfe und Überarbeitung', 'article_request_review', 'article_list_categories'] as $t) {
            self::assertStringContainsString($t, $html);
        }
        self::assertSame(3, substr_count($html, '<dialog '), 'Token, Client und Gruppe als Dialog');
        self::assertStringNotContainsString('Keine Komponente eingetragen', $html);
        foreach ([[['id' => 1, 'name' => 'test', 'mcp_enabled' => 1, 'mcp_component' => null, 'queue_name' => 'test'], 'Keine Komponente eingetragen'], [['id' => 1, 'name' => 'test', 'mcp_enabled' => 0, 'mcp_component' => null, 'queue_name' => 'test'], 'Aufträge sind ausgeschaltet']] as [$grp, $msg]) {
            self::assertStringContainsString($msg, View::render('mcp-plattform', ['groups' => [$grp]] + $vars), 'Hinweis bei Fehlkonfiguration');
        }
        self::assertStringContainsString('class="help"', $html);
        preg_match_all('/<(input|select|textarea)\b([^>]*)>/', $html, $m, PREG_SET_ORDER);
        foreach ($m as $f) {
            if (!str_contains($f[2], 'type="hidden"') && !str_contains($f[2], 'type="checkbox"')) { // Checkboxen stehen im umschließenden Label
                self::assertSame(1, preg_match('/\bid="([^"]+)"/', $f[2], $id), 'Feld ohne id: ' . $f[0]);
                self::assertStringContainsString('for="' . $id[1] . '"', $html);
            }
        }
    }
}
