<?php
declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\Connect\ComponentTemplate;
use PHPUnit\Framework\TestCase;

/** Die mitgelieferte DEV-Testdefinition „GMM 600 Saisonradar 2027“ ist gültig, synthetisch und ohne Aktivierung/Veröffentlichung. */
final class GmmComponentTemplateTest extends TestCase
{
    public function testTemplateParsesAndActivatesNothing(): void
    {
        $json = (string) file_get_contents(dirname(__DIR__, 2) . '/catalogs/examples/gmm-600-saisonradar-2027.component.json');
        $r = ComponentTemplate::parse($json);
        self::assertSame('gmm-600-saisonradar-2027', $r['template']['id']);
        self::assertSame('update', $r['component']['research']['articleMode']);
        self::assertSame(['www.gmm.example'], $r['hosts'], 'nur synthetischer Host');
        foreach ($r['catalogs'] as $c) {
            foreach ($c['sources'] as $s) {
                self::assertFalse($s['enabled']);
            }
        }
        self::assertStringNotContainsString('"autoPublish":true', preg_replace('/\s+/', '', $json) ?? '');
        self::assertArrayNotHasKey('provider', $r['component'], 'kein Provider, keine KI-Aufrufe aus der Vorlage');
    }

    public function testMonthlyOutlineComponentIsPreparedForDevOnly(): void
    {
        $json = (string) file_get_contents(dirname(__DIR__, 2) . '/catalogs/examples/gmm-600-monatsreport.component.json');
        $r = ComponentTemplate::parse($json);
        self::assertSame('gmm-600-monatsreport', $r['template']['id']);
        self::assertSame(['cron', '0 6 2 * *'], [$r['component']['schedule']['kind'], $r['component']['schedule']['cron']]);
        self::assertSame(['new', '30d'], [$r['component']['research']['articleMode'], $r['component']['research']['period']]);
        self::assertStringContainsString('Verbindliche Gliederung', $r['component']['instructions']);
        self::assertSame(['blogsite.german-moto-masters-600-v2'], $r['component']['catalogs']);
        foreach ($r['catalogs'][0]['sources'] as $s) {
            self::assertFalse($s['enabled'], 'Import aktiviert nie');
        }
        self::assertStringNotContainsString('"autoPublish":true', preg_replace('/\s+/', '', $json) ?? '');
        self::assertArrayNotHasKey('provider', $r['component']);
    }
}
