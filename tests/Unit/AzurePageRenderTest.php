<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\View;
use PHPUnit\Framework\TestCase;

/** Rendert templates/azure.php mit Beispieldaten: keine PHP-Meldungen, jedes Feld hat ein Label, Tabellen haben Überschriften. */
final class AzurePageRenderTest extends TestCase
{
    /** @param array<string,mixed> $over */
    private function render(array $over = []): string
    {
        $azure = ['id' => 1, 'name' => 'messageq', 'tenant_id' => 'db88f9b6-c89a-41a3-a21d-b61458e234ff', 'subscription_id' => null, 'resource_group' => null, 'storage_account' => 'stgeuwblogsite001',
            'sender_client_id' => '36821e4a-7289-4641-aa64-31693531be13', 'enabled' => 1, 'last_test_at' => '2026-12-22 00:10:00',
            'last_test_json' => json_encode([['key' => 'config', 'label' => 'Konfiguration vollständig', 'ok' => true, 'detail' => 'ok'], ['key' => 'cert', 'label' => 'Zertifikat', 'ok' => false, 'detail' => 'fehlt'], ['key' => 'token', 'label' => 'Token', 'ok' => null, 'detail' => '–']])];
        $vars = array_replace(['csrf' => 'x', 'message' => null, 'ok' => true, 'items' => [$azure], 'groups' => [['id' => 5, 'name' => 'test', 'description' => 'Beschreibung', 'azure_id' => 1, 'azure' => 'messageq', 'storage_account' => 'stgeuwblogsite001', 'queue_name' => 'test', 'runtimes' => 'Testdocker']],
            'runtimes' => [['id' => 7, 'name' => 'Testdocker', 'status' => 'active', 'reported_at' => '2026-12-22 00:00:00']], 'sel' => 1, 'selRow' => $azure,
            'identities' => [['connection_id' => 7, 'runtime' => 'Testdocker', 'client_id' => null, 'cert_thumbprint' => null, 'cert_not_after' => null, 'status' => 'planned', 'last_auth_at' => null]],
            'steps' => [['title' => 'Queue anlegen', 'why' => 'Warum', 'cli' => 'az storage queue create']], 'cert' => null, 'connEdit' => null, 'groupEdit' => null,
            'membership' => [7 => ['test']], 'lastProbe' => ['Testdocker' => ['code' => null, 'hint' => 'Wartet', 'at' => '2026-12-22 00:11:00']], 'test' => json_decode($azure['last_test_json'], true), 'groupQueue' => 'test'], $over);
        set_error_handler(static function (int $no, string $msg): bool {
            throw new \ErrorException($msg, 0, $no);
        });
        try {
            return View::render('azure', $vars);
        } finally {
            restore_error_handler();
        }
    }

    private function assertAccessible(string $html): void
    {
        preg_match_all('/<(input|select|textarea)\b([^>]*)>/', $html, $m, PREG_SET_ORDER);
        foreach ($m as $f) {
            if (str_contains($f[2], 'type="hidden"')) {
                continue;
            }
            self::assertSame(1, preg_match('/\bid="([^"]+)"/', $f[2], $id), 'Feld ohne id: ' . $f[0]);
            self::assertStringContainsString('for="' . $id[1] . '"', $html, 'Label fehlt für ' . $id[1]);
        }
        preg_match_all('/<table\b[^>]*>(.*?)<\/table>/s', $html, $t);
        foreach ($t[1] as $body) {
            self::assertStringContainsString('<caption', $body, 'Tabelle ohne caption');
            self::assertStringContainsString('scope="col"', $body, 'Tabelle ohne Spaltenüberschriften');
        }
    }

    public function testFullPageRendersWithoutWarningsAndIsAccessible(): void
    {
        $html = $this->render();
        $this->assertAccessible($html);
        self::assertStringContainsString('Verbindung messageq testen', $html);
        self::assertStringContainsString('Einrichtungsstatus', $html);
        self::assertStringContainsString('Runtime testen', $html);
        self::assertStringContainsString('Endgültig entfernen', $html);
        self::assertStringContainsString('nicht bestanden', $html);
    }

    public function testEmptyPageAndEditModes(): void
    {
        $empty = $this->render(['items' => [], 'groups' => [], 'runtimes' => [], 'sel' => 0, 'selRow' => null, 'identities' => [], 'steps' => [], 'membership' => [], 'lastProbe' => [], 'test' => [], 'groupQueue' => '']);
        $this->assertAccessible($empty);
        self::assertStringContainsString('Neue Verbindung anlegen', $empty);
        $edit = $this->render(['connEdit' => ['name' => 'messageq', 'tenant_id' => 'db88f9b6-c89a-41a3-a21d-b61458e234ff', 'storage_account' => 'stgeuwblogsite001', 'sender_client_id' => '', 'subscription_id' => null, 'resource_group' => null],
            'groupEdit' => ['name' => 'test', 'azure_id' => 1, 'queue_name' => 'test', 'description' => '']]);
        $this->assertAccessible($edit);
        self::assertStringContainsString('Verbindung ändern: messageq', $edit);
        self::assertStringContainsString('Gruppe ändern: test', $edit);
    }
}
