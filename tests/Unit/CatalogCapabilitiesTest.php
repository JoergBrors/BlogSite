<?php

declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\Catalog\CatalogCapabilities;
use BlogSite\Catalog\CatalogSchema;
use BlogSite\Catalog\CatalogSchemaV2;
use PHPUnit\Framework\TestCase;

final class CatalogCapabilitiesTest extends TestCase
{
    public function testDirectoryIsDerivedFromSchemaConstants(): void
    {
        $c = CatalogCapabilities::build(['a', 'b'], 'full');
        self::assertSame(CatalogSchema::RUNTIME_SOURCE_TYPES, $c['sourceTypes']['supported']);
        self::assertSame(['html', 'opml'], $c['sourceTypes']['schemaOnly']);
        self::assertSame(CatalogSchemaV2::LOOKUP_STRATEGIES, $c['enrichment']['lookupStrategies']);
        self::assertContains('adv', $c['identifiers']['enrichmentTypes']);
        self::assertSame(['a', 'b'], $c['mcpTools']);
        self::assertNotEmpty($c['planned']);
        self::assertNotEmpty($c['knownGaps']);
    }

    public function testDetailLevelsAreCompactAndUnknownFallsBack(): void
    {
        $s = CatalogCapabilities::build(['a'], 'summary');
        self::assertArrayNotHasKey('mcpTools', $s);
        self::assertSame('standard', CatalogCapabilities::build([], 'bogus')['detail']);
        self::assertLessThan(strlen(json_encode(CatalogCapabilities::build(['a'], 'full'))), strlen(json_encode($s)));
    }

    public function testUnsupportedConfigurationIsNotAdvertised(): void
    {
        self::assertTrue(CatalogCapabilities::supportsSourceType('csv'));
        self::assertFalse(CatalogCapabilities::supportsSourceType('html'));
        // Jeder gelistete Quelltyp wird von der echten Validierung auch akzeptiert (keine Abweichung Verzeichnis ↔ Validator).
        foreach (CatalogCapabilities::build([], 'summary')['sourceTypes']['supported'] as $t) {
            self::assertContains($t, CatalogSchema::SOURCE_TYPES);
        }
    }

    public function testMcpToolReturnsDirectoryWithoutSecrets(): void
    {
        $json = json_encode(CatalogCapabilities::build(['catalog_capabilities'], 'full'));
        self::assertStringNotContainsString('config/.env', (string) $json);
        self::assertSame('admin_only', CatalogCapabilities::build([])['security']['activation']);
    }
}
