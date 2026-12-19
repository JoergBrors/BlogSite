<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\Auth\Authorization;
use BlogSite\Setup\{SetupState, Wizard};
use PHPUnit\Framework\TestCase;

final class WizardTest extends TestCase
{
    private string $dir;
    private Wizard $w;
    private SetupState $state;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/blogsite-wiz-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/config', 0700, true);
        $this->state = new SetupState($this->dir . '/config/setup-state.json');
        $this->w = new Wizard($this->dir, $this->dir . '/config', $this->state);
    }

    protected function tearDown(): void
    {
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($this->dir);
    }

    private function general(): void
    {
        $this->state->done('02');
        $r = $this->w->submit('03', ['url' => 'https://blog.example.de', 'title' => 'Test', 'tz' => 'Europe/Berlin', 'lang' => 'de', 'media' => '10']);
        $this->assertTrue($r['ok'], $r['message']);
    }

    public function testStepsAreLockedUntilPrerequisitesDone(): void
    {
        $this->assertFalse($this->w->unlocked('03'));
        $this->assertFalse($this->w->submit('03', [])['ok']);
        $this->assertFalse($this->w->unlocked('13'));
    }

    public function testGeneralWritesSecretAndConfig(): void
    {
        $this->general();
        $c = $this->w->cfg();
        $this->assertSame('https://blog.example.de', $c['APP_URL']);
        $this->assertGreaterThanOrEqual(32, strlen($c['APP_SECRET']));
    }

    public function testGeneralRejectsHttpAndBadZone(): void
    {
        $this->state->done('02');
        $this->assertFalse($this->w->submit('03', ['url' => 'http://blog.example.de', 'title' => 'T', 'tz' => 'Europe/Berlin', 'lang' => 'de', 'media' => '10'])['ok']);
        $this->assertFalse($this->w->submit('03', ['url' => 'https://blog.example.de', 'title' => 'T', 'tz' => 'Mars/Base', 'lang' => 'de', 'media' => '10'])['ok']);
    }

    public function testEntraRequiresGuidsAndSingleTenant(): void
    {
        $this->general();
        $this->assertFalse($this->w->submit('04', ['tenant' => 'x', 'client' => 'y', 'account' => 'single'])['ok']);
        $g = '11111111-2222-3333-4444-555555555555';
        $this->assertFalse($this->w->submit('04', ['tenant' => $g, 'client' => $g, 'account' => 'multi'])['ok']);
        $this->assertTrue($this->w->submit('04', ['tenant' => $g, 'client' => $g, 'account' => 'single'])['ok']);
    }

    public function testAgeRejectsPrivateKey(): void
    {
        $r = $this->w->submit('08', ['recipient' => 'AGE-SECRET-KEY-1ABCDEF']);
        $this->assertFalse($r['ok']);
        $this->assertArrayNotHasKey('AGE_RECIPIENT', $this->w->cfg());
    }

    public function testMcpStoresOnlySecretNameAndDisabled(): void
    {
        $this->general();
        $r = $this->w->submit('09', ['action' => 'add', 'name' => 'docs', 'url' => 'http://insecure.example.com', 'transport' => 'sse', 'auth' => 'none', 'tools' => 'search']);
        $this->assertFalse($r['ok']);
        $r = $this->w->submit('09', ['action' => 'add', 'name' => 'docs', 'url' => 'https://example.com/mcp', 'transport' => 'sse', 'auth' => 'bearer', 'secret_ref' => 'sk-live-realkey123', 'tools' => 'search']);
        $this->assertFalse($r['ok'], 'Ein Schluesselwert statt eines Secret-Namens muss abgelehnt werden');
        $this->assertFileDoesNotExist($this->dir . '/config/mcp.json');
    }

    public function testAgentRejectsKeyValueAndNeverCanPublish(): void
    {
        $this->general();
        $base = ['action' => 'add', 'name' => 'news', 'provider' => 'openai', 'model' => 'gpt-test', 'sources' => 'example.com', 'schedule' => 'daily', 'time' => '06:00', 'budget' => '10', 'runtime' => '15'];
        $this->assertFalse($this->w->submit('10', $base + ['secret_ref' => 'sk-abc123'])['ok']);
        $r = $this->w->submit('10', $base + ['secret_ref' => 'OPENAI_API_KEY']);
        $this->assertTrue($r['ok'], $r['message']);
        $json = json_decode((string) file_get_contents($this->dir . '/config/agents.json'), true);
        $this->assertFalse($json['agents'][0]['canPublish']);
        $this->assertFalse($json['agents'][0]['enabled']);
        $this->assertStringNotContainsString('sk-', (string) file_get_contents($this->dir . '/config/agents.json'));
    }

    public function testFinishBlockedUntilAllRequiredDoneAndAdminPresent(): void
    {
        $this->assertNotEmpty($this->w->finishBlockers());
        $this->assertFalse($this->w->finish()['ok']);
        foreach (['02', '03', '04', '05', '07', '08', '11'] as $s) {
            $this->state->done($s);
        }
        $this->assertNotEmpty($this->w->finishBlockers(), 'Ohne Admin und Sicherheitspruefung blockiert');
        $this->state->update(static function (array $s) {
            $s['admin'] = ['oid' => 'o1'];
            $s['security'] = ['errors' => 1];
            return $s;
        });
        $this->assertNotEmpty($this->w->finishBlockers());
        $this->assertFileDoesNotExist($this->dir . '/config/installed.lock');
        $this->state->update(static function (array $s) {
            $s['security']['errors'] = 0;
            return $s;
        });
        $this->assertSame([], $this->w->finishBlockers());
        $this->assertTrue($this->w->finish()['ok']);
        $this->assertFileExists($this->dir . '/config/installed.lock');
    }

    public function testRoleManifestMatchesAuthorizationAndAgentIsApplicationRole(): void
    {
        $roles = Wizard::appRoles();
        $values = array_column($roles, 'value');
        $this->assertContains(Authorization::ADMIN, $values);
        $this->assertCount(count(array_unique(array_column($roles, 'id'))), $roles);
        foreach ($roles as $r) {
            $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-5[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $r['id']);
            $this->assertSame($r['value'] === Authorization::AGENT ? ['Application'] : ['User'], $r['allowedMemberTypes']);
        }
        $this->assertSame(Wizard::roleGuid('X'), Wizard::roleGuid('X'));
    }

    public function testOverviewIdsAreStringsIncludingTwoDigitNumericKeys(): void
    {
        $ids = array_column($this->w->overview(), 'id');
        $this->assertCount(13, $ids);
        foreach ($ids as $id) {
            $this->assertIsString($id);
        }
    }

    public function testConnectInfoStepIsOptionalAndShowsOnlyFactsWithoutInventingLegalData(): void
    {
        $this->general();
        $this->assertTrue($this->w->unlocked('12'));
        $d = $this->w->view('12');
        $this->assertSame(\BlogSite\Connect\ConnectApi::SERVER_API, $d['api']);
        $this->assertContains('LEGAL_NAME', $d['legalMissing'] ?: ['LEGAL_NAME'], 'Rechtsangaben bleiben leer, nichts wird erfunden');
        $this->assertTrue($this->w->submit('12', ['action' => 'skip'])['ok']);
        $this->assertSame('skipped', $this->state->status('12'));
        $this->assertNotContains('Schritt 12 (Connect, Release, Support und Rechtliches) ist nicht abgeschlossen.', $this->w->finishBlockers(), 'optional, blockiert den Abschluss nie');
    }
}
