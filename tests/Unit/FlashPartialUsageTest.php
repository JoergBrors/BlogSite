<?php

declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\View;
use PHPUnit\Framework\TestCase;

/** Statusmeldungen laufen in allen Admin-Bereichen über die zentrale Toast-Komponente (templates/_flash.php), nicht über eigene Textblöcke. */
final class FlashPartialUsageTest extends TestCase
{
    public function testNoTemplateRendersItsOwnMessageBlock(): void
    {
        $bad = [];
        foreach (glob(dirname(__DIR__, 2) . '/templates/*.php') ?: [] as $f) {
            if (preg_match('#<p class="notice" role="<\?= [^?]*\?>"[^>]*><\?= V::e\(\$message\) \?></p>#', (string) file_get_contents($f)) === 1) {
                $bad[] = basename($f);
            }
        }
        self::assertSame([], $bad, 'Eigene Meldungsblöcke: zentrale Komponente verwenden (V::render(\'_flash\', …)).');
    }

    public function testAdminAreasUseThePartial(): void
    {
        foreach (['cockpit', 'catalogs', 'catalog', 'komponenten', 'freigaben', 'verbindungen', 'einstellungen', 'azure', 'provider', 'kostenmatrix', 'pruefungen', 'zugriff', 'agenten-admin'] as $t) {
            self::assertStringContainsString("V::render('_flash'", (string) file_get_contents(dirname(__DIR__, 2) . "/templates/$t.php"), $t);
        }
    }

    public function testPartialMapsOkToRoleAndStaysEmptyWithoutMessage(): void
    {
        $ok = View::render('_flash', ['message' => 'Gespeichert.', 'ok' => true]);
        self::assertStringContainsString('data-toast="ok"', $ok);
        self::assertStringContainsString('role="status"', $ok);
        $err = View::render('_flash', ['message' => 'Fehler <b>x</b>', 'ok' => false]);
        self::assertStringContainsString('data-toast="error"', $err);
        self::assertStringContainsString('role="alert"', $err);
        self::assertStringNotContainsString('<b>', $err, 'Meldungstext wird maskiert');
        self::assertSame('', trim(View::render('_flash', ['message' => null, 'ok' => true])));
        $act = View::render('_flash', ['message' => 'x', 'ok' => true, 'action' => ['label' => 'Öffnen', 'href' => '//evil.example']]);
        self::assertStringNotContainsString('data-toast-href', $act, 'keine externen Ziele in Aktionen');
    }
}
