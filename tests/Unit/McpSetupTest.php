<?php
declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\Mcp\{McpServer, ProfileSetup, Profiles};
use BlogSite\Setup\{SetupState, Wizard};
use BlogSite\{Db, Env, View};
use PHPUnit\Framework\TestCase;

/** Einrichtung der MCP-Profile (Setup-Schritt 13, Cockpit, Upgrade): additiv, bestätigungspflichtig, idempotent, rückbaubar. Sichert und stellt Freigaben und Einstellungen wieder her. */
final class McpSetupTest extends TestCase
{
    private \PDO $pdo;
    private ProfileSetup $ps;
    /** @var list<array<string,mixed>> */
    private array $grantsBackup = [];
    /** @var list<array<string,mixed>> */
    private array $settingsBackup = [];
    private string $dir = '';

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $this->pdo = Db::pdo();
            $this->pdo->query('SELECT 1 FROM mcp_settings LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank mit Migration 066/067.');
        }
        $this->grantsBackup = $this->pdo->query('SELECT tool, enabled FROM mcp_tool_grants')->fetchAll();
        $this->settingsBackup = $this->pdo->query('SELECT k, v, updated_by, updated_at FROM mcp_settings')->fetchAll();
        $this->pdo->exec('DELETE FROM mcp_settings');
        $this->pdo->exec('DELETE FROM mcp_tool_grants'); // deterministischer Ausgangszustand (Standardfreigaben); tearDown stellt wieder her
        $this->ps = new ProfileSetup($this->pdo, fn() => new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
    }

    protected function tearDown(): void
    {
        if (!isset($this->pdo)) {
            return;
        }
        $this->pdo->exec('DELETE FROM mcp_tool_grants');
        foreach ($this->grantsBackup as $r) {
            $this->pdo->prepare('INSERT INTO mcp_tool_grants (tool, enabled) VALUES (?,?)')->execute([$r['tool'], $r['enabled']]);
        }
        $this->pdo->exec('DELETE FROM mcp_settings');
        foreach ($this->settingsBackup as $r) {
            $this->pdo->prepare('INSERT INTO mcp_settings (k, v, updated_by, updated_at) VALUES (?,?,?,?)')->execute([$r['k'], $r['v'], $r['updated_by'], $r['updated_at']]);
        }
        if ($this->dir !== '') {
            array_map('unlink', glob($this->dir . '/*') ?: []);
            @rmdir($this->dir);
        }
    }

    private function grantMap(): array
    {
        return array_column($this->pdo->query('SELECT tool, enabled FROM mcp_tool_grants')->fetchAll(), 'enabled', 'tool');
    }

    public function testPlanChangesNothing(): void
    {
        $before = $this->grantMap();
        $plan = $this->ps->plan('catalog_engineer', 'https://blog.example');
        $this->assertTrue($plan['needsConfirm']);
        $this->assertNotEmpty($plan['external'], 'Aufgaben außerhalb von BlogSite (Entra, Client)');
        $this->assertSame($before, $this->grantMap());
        $this->assertSame([], $this->pdo->query('SELECT 1 FROM mcp_settings')->fetchAll());
    }

    public function testPrivilegedProfileNeedsExplicitConfirmation(): void
    {
        foreach (['catalog_engineer', 'catalog_admin', 'research_engineer', 'off'] as $id) {
            try {
                $this->ps->apply($id, false, 'tst-admin');
                $this->fail("$id ohne Bestätigung");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('Bestätigung', $e->getMessage());
            }
        }
        $this->assertSame([], $this->pdo->query('SELECT 1 FROM mcp_settings')->fetchAll(), 'nichts gespeichert');
    }

    public function testApplyEnablesOnlyProfileToolsIsIdempotentAndAdditive(): void
    {
        $this->pdo->prepare("INSERT INTO mcp_tool_grants (tool, enabled) VALUES ('catalog_update', 1) ON DUPLICATE KEY UPDATE enabled = 1")->execute(); // bestehende Freigabe anderer Art
        $r = $this->ps->apply('catalog_engineer', true, 'tst-admin');
        $this->assertGreaterThan(0, $r['changed']);
        $g = $this->ps->granted();
        foreach (Profiles::toolsOf('catalog_engineer') as $t) {
            $this->assertTrue($g($t), "$t an");
        }
        $this->assertTrue($g('catalog_update'), 'bestehende Freigabe bleibt');
        $this->assertFalse($g('article_create_draft'), 'keine Schreibwerkzeuge des Authors');
        $this->assertSame(0, $this->ps->apply('catalog_engineer', true, 'tst-admin')['changed'], 'zweiter Lauf ändert nichts');
        $this->assertSame('catalog_engineer', $this->ps->current()['profile']);
        $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM mcp_settings WHERE k = 'profile'")->fetchColumn(), 'keine doppelten Einträge');
    }

    public function testApplyNeverCreatesTokensClientsOrApprovals(): void
    {
        $tok = (int) $this->pdo->query('SELECT COUNT(*) FROM mcp_tokens')->fetchColumn();
        $cl = (int) $this->pdo->query('SELECT COUNT(*) FROM mcp_clients')->fetchColumn();
        $ap = (int) $this->pdo->query('SELECT COUNT(*) FROM mcp_clients WHERE engineering_approved = 1')->fetchColumn();
        $this->ps->apply('research_engineer', true, 'tst-admin');
        $this->assertSame($tok, (int) $this->pdo->query('SELECT COUNT(*) FROM mcp_tokens')->fetchColumn());
        $this->assertSame($cl, (int) $this->pdo->query('SELECT COUNT(*) FROM mcp_clients')->fetchColumn());
        $this->assertSame($ap, (int) $this->pdo->query('SELECT COUNT(*) FROM mcp_clients WHERE engineering_approved = 1')->fetchColumn());
    }

    public function testRollbackRestoresPreviousGrants(): void
    {
        $before = $this->grantMap();
        $this->ps->apply('catalog_engineer', true, 'tst-admin');
        $this->assertNotSame($before, $this->grantMap());
        $this->assertGreaterThan(0, $this->ps->rollback('tst-admin'));
        $after = $this->grantMap();
        foreach (Profiles::toolsOf('catalog_engineer') as $t) {
            $this->assertSame((int) ($before[$t] ?? (McpServer::catalog()[$t][3] ? 1 : 0)) === 1, (int) ($after[$t] ?? (McpServer::catalog()[$t][3] ? 1 : 0)) === 1, "$t zurückgesetzt");
        }
        $this->assertNull($this->ps->current()['profile']);
        $this->assertSame(0, $this->ps->rollback('tst-admin'), 'zweites Zurücknehmen ist wirkungslos');
    }

    public function testOffProfileDisablesAll(): void
    {
        $this->ps->apply('research_reader', false, 'tst-admin');
        $this->ps->apply('off', true, 'tst-admin');
        $g = $this->ps->granted();
        foreach (array_keys(McpServer::catalog()) as $t) {
            $this->assertFalse($g($t), "$t aus");
        }
    }

    public function testUpgradeReviewFlagAndDismissWithoutChanges(): void
    {
        $this->assertTrue($this->ps->needsReview(), 'bestehende Installation ohne Stand: Dialog anbieten');
        $before = $this->grantMap();
        $this->ps->dismiss('tst-admin');
        $this->assertFalse($this->ps->needsReview());
        $this->assertSame($before, $this->grantMap(), 'Ausblenden ändert nichts');
    }

    public function testSetupStepIsOptionalResumableAndSkippable(): void
    {
        $this->dir = sys_get_temp_dir() . '/bs-setup-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0700, true);
        $state = new SetupState($this->dir . '/setup-state.json');
        $w = new Wizard(dirname(__DIR__, 2), $this->dir, $state);
        $this->assertTrue(Wizard::STEPS['13'][1], 'optional');
        $this->assertFalse($w->unlocked('13'), 'erst nach Migrationen (Schritt 11)');
        foreach (['02', '03', '04', '05', '06', '07', '08', '11'] as $s) {
            $state->done($s);
        }
        $this->assertTrue($w->unlocked('13'));
        $this->assertSame('todo', $state->status('13'));
        $bad = $w->submit('13', ['action' => 'apply', 'profile' => 'catalog_engineer'], $this->pdo);
        $this->assertFalse($bad['ok'], 'ohne Bestätigung nichts');
        $this->assertSame('todo', $state->status('13'), 'unterbrechbar: Schritt bleibt offen');
        $ok = $w->submit('13', ['action' => 'apply', 'profile' => 'research_reader'], $this->pdo);
        $this->assertTrue($ok['ok'], $ok['message']);
        $this->assertSame('done', $state->status('13'));
        $again = $w->submit('13', ['action' => 'apply', 'profile' => 'research_reader'], $this->pdo);
        $this->assertTrue($again['ok'], 'wiederholbar');
        $v = $w->view('13', $this->pdo);
        $this->assertTrue($v['available']);
        $this->assertSame('research_reader', $v['selected']);
        $skip = $w->submit('13', ['action' => 'skip'], null);
        $this->assertTrue($skip['ok']);
        $this->assertSame('skipped', $state->status('13'));
        $this->assertFalse($w->view('13', null)['available'], 'ohne Datenbank: Hinweis statt Fehler');
        $this->assertArrayHasKey('14', Wizard::STEPS);
        $this->assertSame('Abschluss', Wizard::STEPS['14'][0]);
    }

    public function testPagesRenderWithoutInlineStylesAndWithChecks(): void
    {
        $sel = 'catalog_engineer';
        $vars = ['identity' => null, 'csrf' => 'x', 'message' => null, 'ok' => true, 'profiles' => array_filter(Profiles::all(), static fn($p) => !empty($p['setup'])), 'selected' => $sel,
            'plan' => $this->ps->plan($sel, 'https://blog.example'), 'checks' => (new \BlogSite\Mcp\Diagnostics($this->pdo, fn() => new \DateTimeImmutable('now', new \DateTimeZone('UTC')), 'https://blog.example'))->system($sel, $this->ps->granted()), 'current' => $this->ps->current(), 'base' => 'https://blog.example'];
        $html = View::render('mcp-einrichtung', $vars);
        $this->assertStringContainsString('Autonomous Catalog Engineering', $html);
        $this->assertStringContainsString('Aufgaben außerhalb von BlogSite', $html);
        $this->assertStringContainsString('Entra Admin Center', $html);
        $this->assertStringContainsString('name="confirm"', $html);
        $this->assertStringNotContainsString('style=', $html);
        $this->assertStringNotContainsString('bereit.</strong> Alle', 'x' . $html, 'nie "bereit" ohne Nachweis');
    }
}
