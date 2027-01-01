<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\Mcp\{ClientGuide, Diagnostics, Profiles};
use BlogSite\View;
use PHPUnit\Framework\TestCase;

/** Zustimmungsseite (angefordert/erteilt, Laufzeit, Widerruf) und geführter Client-Assistent. */
final class McpConsentWizardTest extends TestCase
{
    private function consent(array $o): string
    {
        return View::render('mcp-consent', $o + ['csrf' => 'x', 'step' => 'ask', 'client' => ['name' => 'ChatGPT', 'client_id' => 'mcpc_1'], 'scopes' => [], 'privileged' => [], 'offer' => [], 'asked' => [], 'query' => ['redirect_uri' => 'https://chatgpt.com/cb', 'state' => 's']]);
    }

    public function testConsentShowsRequestedAndGrantedRightsWithReasons(): void
    {
        $h = $this->consent(['scopes' => ['articles:read'], 'asked' => ['articles:read', 'catalog:admin', 'engineering:propose'], 'offer' => []]);
        foreach (['Angefordert und erteilt', 'wird erteilt', 'nicht erteilt', 'Nur mit persönlichem Token', 'Laufzeit und Widerruf', 'Research Reader', 'chatgpt.com', 'veröffentlicht nichts automatisch'] as $t) {
            self::assertStringContainsString($t, $h, $t);
        }
        self::assertStringNotContainsString('confirm_privileged', $h);
    }

    public function testConsentOfferNeedsOptInAndPrivilegedNeedsConfirmation(): void
    {
        $o = $this->consent(['scopes' => ['articles:read'], 'asked' => ['articles:read'], 'offer' => ['engineering:propose']]);
        self::assertStringContainsString('name="extra_engineering"', $o);
        self::assertStringContainsString('zusätzlich möglich', $o);
        self::assertStringContainsString('15 Minuten', $o);
        $p = $this->consent(['scopes' => ['articles:read', 'engineering:propose'], 'asked' => ['articles:read', 'engineering:propose'], 'privileged' => ['engineering:propose']]);
        self::assertMatchesRegularExpression('/name="confirm_privileged" value="1" required/', $p);
        self::assertStringContainsString('Erhöhte Rechte', $p);
        $none = $this->consent(['scopes' => [], 'asked' => ['articles:read']]);
        self::assertStringContainsString('disabled', $none);
    }

    public function testProfileMatching(): void
    {
        self::assertSame('Research Reader', Profiles::labelForScopes(['articles:read']));
        self::assertNull(Profiles::labelForScopes(['drafts:write']));
        self::assertNull(Profiles::labelForScopes([]));
    }

    public function testClientGuideNormalizesInputAndListsEndpoints(): void
    {
        self::assertSame('chatgpt', ClientGuide::kind('evil'));
        self::assertSame('claude', ClientGuide::kind('claude'));
        self::assertSame('research_reader', ClientGuide::profile('catalog_admin'));
        self::assertSame('https://b.example/mcp', ClientGuide::endpoints('https://b.example/')['MCP-Adresse']);
    }

    public function testWizardRendersAllFourSteps(): void
    {
        $base = ['identity' => null, 'kind' => 'claude', 'kinds' => ClientGuide::kinds(), 'profile' => 'research_reader', 'profiles' => array_intersect_key(Profiles::all(), array_flip(ClientGuide::PROFILES)), 'plan' => null, 'checks' => [], 'endpoints' => ClientGuide::endpoints('https://b.example'), 'canEngineering' => false];
        set_error_handler(static function (int $no, string $msg): bool {
            throw new \ErrorException($msg, 0, $no);
        });
        try {
            $h1 = View::render('mcp-client-einrichten', ['step' => 1] + $base);
            self::assertStringContainsString('Welchen Client', $h1);
            $h2 = View::render('mcp-client-einrichten', ['step' => 2] + $base);
            self::assertStringContainsString('Was soll Claude dürfen?', $h2);
            self::assertStringNotContainsString('value="catalog_engineer"', $h2); // ohne Rolle kein Engineering
            $plan = ['label' => 'Research Reader', 'scopes' => ['articles:read']];
            $h3 = View::render('mcp-client-einrichten', ['step' => 3, 'plan' => $plan] + $base);
            self::assertStringContainsString('https://b.example/mcp', $h3);
            self::assertStringContainsString('Connectors', $h3);
            $checks = [['id' => 'x', 'label' => 'HTTPS', 'state' => 'READY', 'detail' => 'ok', 'action' => '', 'optional' => false]];
            $h4 = View::render('mcp-client-einrichten', ['step' => 4, 'plan' => $plan, 'checks' => $checks] + $base);
            self::assertStringContainsString('Gesamt: ' . Diagnostics::LABELS['READY'], $h4);
        } finally {
            restore_error_handler();
        }
    }
}
