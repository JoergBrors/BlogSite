<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\Connect\ComponentPresets;
use BlogSite\Connect\ConfigService;
use BlogSite\View;
use PHPUnit\Framework\TestCase;

/** Assistent/Expertenmodus für neue Komponenten: Vorschläge, Rendern ohne PHP-Meldungen, Bereitschaftsprüfung. */
final class ComponentWizardTest extends TestCase
{
    /** @return array<string,mixed> */
    private function vars(string $modus, string $typ): array
    {
        $pre = $typ !== '' ? ComponentPresets::all()[$typ] : null;
        return ['modus' => $modus, 'typ' => $typ, 'old' => [], 'csrf' => 'x', 'message' => null, 'ok' => true, 'providers' => [['name' => 'p1', 'provider' => 'openai', 'enabled' => 1]],
            'recipientList' => [['id' => 1, 'name' => 'Redaktion', 'status' => 'active', 'public_key' => 'age1x']], 'mcpChoices' => [['name' => 'blog', 'enabled' => true, 'tools' => ['article_search']]],
            'mcpReported' => ['rss/fetch' => ['rt1']], 'knownSources' => ['https://a.example/feed'], 'modelChecks' => ['p1' => ['models' => ['m1'], 'runtime' => 'rt1']], 'knownFeeds' => ['https://a.example/feed']] + ($pre ? [] : []);
    }

    public function testAllStepsRenderWithoutWarnings(): void
    {
        set_error_handler(static function (int $no, string $msg): bool {
            throw new \ErrorException($msg, 0, $no);
        });
        try {
            self::assertStringContainsString('Was soll die Komponente tun?', View::render('komponente-neu', $this->vars('assistent', '')));
            foreach (array_keys(ComponentPresets::all()) as $typ) {
                foreach (['assistent', 'experte'] as $modus) {
                    $html = View::render('komponente-neu', $this->vars($modus, $typ));
                    self::assertStringContainsString('Komponente anlegen', $html, "$modus/$typ");
                }
            }
            $html = View::render('komponente-neu', $this->vars('assistent', 'mcp-workflow'));
            self::assertStringContainsString('name="tools_pick[]" value="blog/article_search"', $html);
            self::assertStringContainsString('von Runtime rt1', $html);
        } finally {
            restore_error_handler();
        }
    }

    public function testEveryPresetWithItsNeedsIsAValidDefinitionAndKeyIsDerived(): void
    {
        foreach (ComponentPresets::all() as $typ => $p) {
            $sp = ComponentPresets::schedulePreset($p['schedule']);
            $post = ['dname' => 'X', 'task' => $p['task'], 'instructions' => $p['instructions'], 'provider' => 'mock', 'component' => $typ, 'recipient_keys' => ['age1' . str_repeat('q', 58)],
                'monitor_url' => 'https://a.example/feed', 'tools_pick' => ['blog/article_search'], 'catalogs_form' => '1', 'catalogs_pick' => ['blogsite.security-radar']] + $sp;
            $def = ConfigService::validateDefinition(ConfigService::definitionFromForm($post));
            self::assertSame([], ComponentPresets::problems($def, [], ['blog/article_search']), $typ);
        }
        self::assertSame('news-ueber-aerzte', ComponentPresets::keyFrom('News über Ärzte!'));
    }

    public function testNotReadyComponentsAreReported(): void
    {
        $def = ['recipients' => [], 'provider' => 'openai', 'provider_profile' => '', 'tools' => ['x/y'], 'task' => 't', 'instructions' => 'i'];
        $p = implode(' ', ComponentPresets::problems($def, [['name' => 'p1', 'provider' => 'openai', 'enabled' => 1]], []));
        foreach (['Empfängerschlüssel', 'Providerprofil', 'Werkzeug'] as $t) {
            self::assertStringContainsString($t, $p);
        }
    }

    public function testMcpWorkerNeedsNoRecipientButOthersDo(): void
    {
        $d = ['component' => 'mcp-worker', 'recipients' => [], 'provider' => 'mock', 'task' => 't', 'instructions' => 'i'];
        self::assertSame([], ComponentPresets::problems($d, [], []));
        self::assertSame([], \BlogSite\Connect\Hints::health($d));
        self::assertNotSame([], ComponentPresets::problems(['component' => 'research'] + $d, [], []));
        self::assertSame(['no_recipients'], \BlogSite\Connect\Hints::health(['component' => 'research'] + $d));
    }

    public function testAllComponentActionsAreAllowedPostRoutes(): void
    {
        foreach (['speichern', 'zuweisen', 'abziehen', 'aktiv', 'ausfuehren', 'duplizieren', 'archivieren', 'wiederherstellen', 'loeschen'] as $verb) {
            self::assertTrue(\BlogSite\ProtectedRoutes::allowsPost('/admin/komponenten/blor-review/' . $verb), $verb);
        }
        self::assertTrue(\BlogSite\ProtectedRoutes::allowsPost('/admin/komponenten'));
    }
}
