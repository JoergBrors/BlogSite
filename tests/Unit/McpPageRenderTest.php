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
            'clients' => [['client_id' => 'mcpc_1', 'name' => 'ChatGPT', 'redirect_uris' => '["https://chatgpt.com/cb"]', 'source' => 'dcr', 'enabled' => 1, 'created_at' => '2026-12-22 00:00:00', 'engineering_approved' => 0, 'connected' => true, 'grantedScopes' => ['articles:read'], 'missingScopes' => ['engineering:propose'], 'toolsGranted' => 5, 'toolsPossible' => 8, 'toolsEffective' => 5, 'lastUsed' => null, 'expires' => null, 'reauth' => false]],
            'groups' => [['id' => 1, 'name' => 'test', 'mcp_enabled' => 1, 'mcp_component' => 'redaktion', 'queue_name' => 'test']],
            'jobs' => [], 'counts' => [], 'canWrite' => true, 'base' => 'https://blog.example'];
        set_error_handler(static function (int $no, string $msg): bool {
            throw new \ErrorException($msg, 0, $no);
        });
        $expect = ['uebersicht' => ['Verbindung für KI-Clients', 'Handlungsbedarf', 'Verbundene Clients'], 'clients' => ['ChatGPT', 'Technische Details', 'Weitere Aktionen'], 'berechtigungen' => ['Review (Prüfhinweise)', 'Entwürfe und Überarbeitung', 'article_request_review', 'Gruppe einschalten'],
            'diagnose' => ['Verbindungsdiagnose', 'Soll-Ist'], 'sicherheit' => ['Aufträge und Verarbeitungsgruppe', 'Verarbeitungsgruppe festlegen'], 'tokens' => ['Tokens und Zugangshistorie', 'Keine Zugänge']];
        try {
            foreach ($expect as $tab => $texts) {
                $html = View::render('mcp-plattform', ['tab' => $tab] + $vars);
                foreach ($texts as $t) {
                    self::assertStringContainsString($t, $html, $tab . ': ' . $t);
                }
                self::assertSame(3, substr_count($html, '<dialog '), 'Token, Client und Gruppe als Dialog');
                self::assertSame(1, substr_count($html, 'aria-current="page"'), 'genau ein aktiver Bereich');
                self::assertStringNotContainsString('Keine Komponente eingetragen', $html);
                preg_match_all('/<(input|select|textarea)\b([^>]*)>/', $html, $m, PREG_SET_ORDER);
                foreach ($m as $fl) {
                    if (!str_contains($fl[2], 'type="hidden"') && !str_contains($fl[2], 'type="checkbox"')) { // Checkboxen stehen im umschließenden Label
                        self::assertSame(1, preg_match('/\bid="([^"]+)"/', $fl[2], $id), 'Feld ohne id: ' . $fl[0]);
                        self::assertStringContainsString('for="' . $id[1] . '"', $html);
                    }
                }
            }
        } finally {
            restore_error_handler();
        }
        foreach ([[['id' => 1, 'name' => 'test', 'mcp_enabled' => 1, 'mcp_component' => null, 'queue_name' => 'test'], 'Keine Komponente eingetragen'], [['id' => 1, 'name' => 'test', 'mcp_enabled' => 0, 'mcp_component' => null, 'queue_name' => 'test'], 'Aufträge sind ausgeschaltet']] as [$grp, $msg]) {
            self::assertStringContainsString($msg, View::render('mcp-plattform', ['tab' => 'sicherheit', 'groups' => [$grp]] + $vars), 'Hinweis bei Fehlkonfiguration');
        }
        self::assertStringContainsString('class="help"', View::render('mcp-plattform', ['tab' => 'uebersicht'] + $vars));
    }

    public function testGroupComponentIsASelectAndWarnsWhenItNoLongerExists(): void
    {
        $vars = ['csrf' => 'x', 'message' => null, 'ok' => true, 'newToken' => null, 'manage' => true, 'tokens' => [], 'tools' => [], 'clients' => [], 'jobs' => [], 'counts' => [], 'canWrite' => true, 'base' => 'https://blog.example',
            'groups' => [['id' => 1, 'name' => 'test', 'mcp_enabled' => 1, 'mcp_component' => 'blor-review', 'queue_name' => 'test']], 'components' => [['workload_key' => 'schufter', 'name' => 'Schufter']]];
        $html = View::render('mcp-plattform', ['tab' => 'sicherheit'] + $vars);
        self::assertStringContainsString('gibt es nicht mehr', $html);
        self::assertStringContainsString('<select class="field" id="dlg-gruppe-c"', $html);
        self::assertStringContainsString('Schufter (schufter)', $html);
        self::assertStringContainsString('blor-review (existiert nicht mehr)', $html);
        $ok = View::render('mcp-plattform', ['tab' => 'sicherheit', 'groups' => [['mcp_component' => 'schufter'] + $vars['groups'][0]]] + $vars);
        self::assertStringNotContainsString('gibt es nicht mehr', $ok);
    }
}
