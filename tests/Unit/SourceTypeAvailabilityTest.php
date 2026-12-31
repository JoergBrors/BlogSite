<?php

declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\Catalog\CatalogSchema;
use PHPUnit\Framework\TestCase;

/** Quelltypen im Schema müssen zur Fähigkeit des Agents passen: nicht verarbeitbare Typen werden beim Speichern abgelehnt (statt still unbrauchbar zu sein). */
final class SourceTypeAvailabilityTest extends TestCase
{
    /** @return array<string,mixed> */
    private function def(string $type): array
    {
        return ['schemaVersion' => 1, 'id' => 'tst-types', 'name' => 'Typen', 'version' => '1.0.0', 'category' => 'other', 'visibility' => 'public', 'description' => 'Test',
            'sources' => [['id' => 'src-a', 'name' => 'A', 'type' => $type, 'url' => 'https://example.org/feed', 'trust' => 'official', 'enabled' => false, 'rules' => ['map' => ['title' => 'title']]]]];
    }

    public function testRuntimeTypesAreAccepted(): void
    {
        foreach (CatalogSchema::RUNTIME_SOURCE_TYPES as $t) {
            $r = CatalogSchema::validate($this->def($t));
            $this->assertSame($t, $r['sources'][0]['type']);
        }
    }

    public function testHtmlAndOpmlAreRejectedAsNotYetAvailable(): void
    {
        foreach (['html', 'opml'] as $t) {
            try {
                CatalogSchema::validate($this->def($t));
                $this->fail("$t wurde akzeptiert");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('noch nicht verfügbar', $e->getMessage());
            }
        }
        $this->assertSame(['rss', 'atom', 'json', 'csv'], CatalogSchema::RUNTIME_SOURCE_TYPES);
    }
}
