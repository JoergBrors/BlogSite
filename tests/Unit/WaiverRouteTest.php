<?php
declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\Catalog\EngineeringStore;
use BlogSite\ProtectedRoutes;
use PHPUnit\Framework\TestCase;

/** Regression: POST /admin/freigaben/warnung lieferte HTTP 405, weil der Pfad nicht in der POST-Positivliste stand; Begründung jetzt als Auswahl. */
final class WaiverRouteTest extends TestCase
{
    public function testEveryCockpitApprovalVerbIsAllowedForPost(): void
    {
        foreach (['freigeben', 'ablehnen', 'nachbessern', 'wiederherstellen', 'ueberwachen', 'warnung'] as $verb) {
            self::assertTrue(ProtectedRoutes::allowsPost('/admin/freigaben/' . $verb), $verb);
        }
        self::assertFalse(ProtectedRoutes::allowsPost('/admin/freigaben/unbekannt'));
    }

    public function testRouteTableAndPostListStayInSync(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/src/ProtectedRoutes.php');
        preg_match_all('#admin/freigaben/\(([a-z|]+)\)#', $src, $all);
        self::assertCount(2, $all[1], 'POST-Liste und Routentabelle');
        self::assertSame($all[1][0], $all[1][1], 'beide Listen enthalten dieselben Verben');
    }

    public function testReasonsAreAFixedSelectionWithReadableTexts(): void
    {
        self::assertGreaterThanOrEqual(3, count(EngineeringStore::WAIVER_REASONS));
        foreach (EngineeringStore::WAIVER_REASONS as $code => $text) {
            self::assertMatchesRegularExpression('/^[a-z_]{5,30}$/', $code);
            self::assertGreaterThanOrEqual(10, mb_strlen($text), 'erfüllt die Mindestlänge des Speichers');
        }
        $tpl = (string) file_get_contents(dirname(__DIR__, 2) . '/templates/freigaben.php');
        self::assertStringContainsString('name="reason_code"', $tpl);
        self::assertStringNotContainsString('name="reason"', $tpl, 'kein Freitextfeld mehr');
    }
}
