<?php
declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\Catalog\{CatalogImport, CatalogSchema, CatalogSchemaV2};
use PHPUnit\Framework\TestCase;

final class CatalogImportTest extends TestCase
{
    /** @return array<string,mixed> */
    private function def(string $id = 'imp-one', ?array $sources = null): array
    {
        return ['id' => $id, 'name' => 'Import', 'sources' => $sources ?? [['id' => 'feed-a', 'name' => 'A', 'type' => 'rss', 'url' => 'https://example.org/a.xml', 'trust' => 'official', 'enabled' => true]]];
    }

    public function testJsonSingleAndBundleAndLimits(): void
    {
        $this->assertCount(1, CatalogImport::parse(json_encode($this->def()), 'json'));
        $this->assertCount(2, CatalogImport::parse(json_encode(['schemaVersion' => 1, 'catalogs' => [$this->def('imp-a'), $this->def('imp-b')]]), 'json'));
        foreach (['kein json', str_repeat('x', 300001)] as $bad) {
            try {
                CatalogImport::parse($bad, 'json');
                $this->fail('akzeptiert');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testImportNeverActivatesAndRejectsCredentials(): void
    {
        $p = CatalogImport::plan($this->def(), 'new', null);
        $this->assertFalse($p['definition']['sources'][0]['enabled'], 'Import aktiviert nie');
        $this->expectException(\InvalidArgumentException::class);
        CatalogImport::plan($this->def() + ['apiKey' => 'x'], 'new', null);
    }

    public function testModes(): void
    {
        $existing = CatalogSchema::validate($this->def('imp-one', [
            ['id' => 'feed-a', 'name' => 'A', 'type' => 'rss', 'url' => 'https://example.org/a.xml', 'trust' => 'official', 'enabled' => true],
            ['id' => 'feed-old', 'name' => 'Alt', 'type' => 'rss', 'url' => 'https://example.org/old.xml', 'enabled' => true],
        ]));
        $incoming = $this->def('imp-one', [
            ['id' => 'feed-a', 'name' => 'A', 'type' => 'atom', 'url' => 'https://example.org/a.xml', 'trust' => 'official'],
            ['id' => 'feed-neu', 'name' => 'Neu', 'type' => 'rss', 'url' => 'https://example.org/neu.xml'],
        ]);
        // new auf Vorhandenes lehnt ab, update auf Fehlendes ebenso
        foreach ([['new', $existing], ['update', null], ['merge', null]] as [$mode, $ex]) {
            try {
                CatalogImport::plan($incoming, $mode, $ex);
                $this->fail($mode);
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $u = CatalogImport::plan($incoming, 'update', $existing);
        $byId = array_column($u['definition']['sources'], null, 'id');
        $this->assertTrue($byId['feed-a']['enabled'], 'bestehende Quelle behält ihren Status');
        $this->assertFalse($byId['feed-neu']['enabled'], 'neue Quelle startet deaktiviert');
        $this->assertArrayNotHasKey('feed-old', $byId);
        $this->assertContains('Quelle entfällt: Alt', $u['diff']);
        $this->assertContains('Quelle neu: Neu (https://example.org/neu.xml)', $u['diff']);
        $this->assertContains('Quelle A – Typ: rss → atom', $u['diff']);

        $m = CatalogImport::plan($incoming, 'merge', $existing);
        $ids = array_column($m['definition']['sources'], 'id');
        $this->assertSame(['feed-a', 'feed-old', 'feed-neu'], $ids, 'Merge behält Bestehendes, ergänzt nur neue Adressen');
        $this->assertSame('rss', array_column($m['definition']['sources'], null, 'id')['feed-a']['type'], 'Bestehende Quelle bleibt unverändert');
        $this->assertFalse(array_column($m['definition']['sources'], null, 'id')['feed-neu']['enabled']);

        $d = CatalogImport::plan($incoming, 'duplicate', $existing, ['newId' => 'imp-kopie', 'existingForNewId' => null]);
        $this->assertSame('imp-kopie', $d['definition']['id']);
        $this->assertStringContainsString('(Kopie)', $d['definition']['name']);
        $this->assertSame('imp-one', $existing['id'], 'Original unberührt');
    }

    public function testOpmlAndCsv(): void
    {
        $opml = '<?xml version="1.0"?><opml version="2.0"><body><outline text="Gruppe"><outline text="Feed A" xmlUrl="https://example.org/a.xml"/><outline text="HTTP" xmlUrl="http://example.org/b.xml"/></outline></body></opml>';
        $d = CatalogImport::parse($opml, 'opml', ['id' => 'imp-opml', 'name' => 'OPML'])[0];
        $this->assertCount(1, $d['sources'], 'nur https');
        $this->assertSame('Feed A', $d['sources'][0]['name']);
        CatalogSchema::validate($d);
        foreach ([['<!DOCTYPE x [<!ENTITY a "b">]><opml><body/></opml>', 'opml'], ['<opml/>', 'opml'], ['http://x.org/a', 'csv']] as [$raw, $fmt]) {
            try {
                CatalogImport::parse($raw, $fmt, ['id' => 'imp-x', 'name' => 'X']);
                $this->fail($fmt);
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $csv = CatalogImport::parse("url,name,typ,vertrauen\nhttps://example.org/a.json,\"A, B\",json,community\nhttps://example.org/b.xml,,,\n", 'csv', ['id' => 'imp-csv', 'name' => 'CSV'])[0];
        $this->assertSame('json', $csv['sources'][0]['type']);
        $this->assertSame('A, B', $csv['sources'][0]['name']);
        $this->assertSame('rss', $csv['sources'][1]['type']);
        $this->assertCount(2, CatalogSchema::validate($csv)['sources']);
        $this->expectException(\InvalidArgumentException::class);
        CatalogImport::parse('https://example.org/a', 'csv', []);
    }

    public function testExportFormatsAndCsvInjectionGuard(): void
    {
        $def = CatalogSchema::validate($this->def('imp-exp', [
            ['id' => 'feed-a', 'name' => '=HYPERLINK("x")', 'type' => 'rss', 'url' => 'https://example.org/a.xml'],
            ['id' => 'feed-j', 'name' => 'JSON', 'type' => 'json', 'url' => 'https://example.org/j.json', 'rules' => ['items' => 'v']],
        ]));
        $opml = CatalogImport::toOpml($def);
        $this->assertStringContainsString('xmlUrl="https://example.org/a.xml"', $opml);
        $this->assertStringNotContainsString('j.json', $opml, 'OPML enthält nur Feeds');
        $this->assertNotFalse(simplexml_load_string($opml));
        $csv = CatalogImport::toCsv($def);
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $round = CatalogImport::parse($csv, 'csv', ['id' => 'imp-rt', 'name' => 'RT']);
        $this->assertCount(2, $round[0]['sources']);
    }

    public function testSourceSpecificFreshnessIsValidatedAndKept(): void
    {
        $src = static fn(array $f) => [['id' => 'feed-a', 'name' => 'A', 'type' => 'rss', 'url' => 'https://example.org/a.xml', 'trust' => 'official', 'enabled' => true, 'freshness' => $f]];
        $out = CatalogSchema::validate($this->def('imp-fr', $src(['kind' => 'reglements', 'maxAgeDays' => 900])));
        $this->assertSame(['kind' => 'reglements', 'maxAgeDays' => 900], $out['sources'][0]['freshness']);
        foreach ([['kind' => 'wetter'], ['kind' => 'news', 'maxAgeDays' => 0], ['kind' => 'news', 'maxAgeDays' => 9999]] as $bad) {
            try {
                CatalogSchema::validate($this->def('imp-fr', $src($bad)));
                $this->fail('ungültige Aktualitätsgrenze akzeptiert');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testFreshnessStrategiesAndSeveritiesAreValidated(): void
    {
        $src = static fn(array $f) => [['id' => 'feed-a', 'name' => 'A', 'type' => 'rss', 'url' => 'https://example.org/a.xml', 'trust' => 'official', 'enabled' => true, 'freshness' => $f]];
        $ok = ['kind' => 'events', 'basis' => 'season', 'severity' => 'warning', 'season' => ['from' => '03-01'], 'validityDays' => 400, 'maxAgeDays' => 200];
        $got = CatalogSchema::validate($this->def('imp-fr2', $src($ok)))['sources'][0]['freshness'];
        ksort($got);
        ksort($ok);
        $this->assertSame($ok, $got);
        foreach ([['basis' => 'fetched'], ['severity' => 'fatal'], ['basis' => 'season', 'season' => ['from' => '13-40']], ['validityDays' => 0]] as $bad) {
            try {
                CatalogSchema::validate($this->def('imp-fr2', $src($bad)));
                $this->fail('ungültige Freshness-Konfiguration akzeptiert');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testCapabilitiesPublishFreshnessSchemaAndV2DraftKeepsItLossless(): void
    {
        $cap = \BlogSite\Catalog\CatalogCapabilities::build(['catalog_capabilities'], 'standard');
        $props = $cap['freshness']['schema']['properties'];
        $this->assertSame(CatalogSchema::FRESHNESS_BASES, $props['basis']['enum']);
        $this->assertSame(CatalogSchema::FRESHNESS_SEVERITIES, $props['severity']['enum']);
        $this->assertSame(CatalogSchema::FRESHNESS_KINDS, $props['kind']['enum']);
        $this->assertSame('published', $props['basis']['default']);
        $this->assertSame('error', $props['severity']['default']);
        $src = static fn(string $id, array $f) => ['id' => $id, 'name' => $id, 'type' => 'json', 'url' => 'https://example.org/' . $id, 'trust' => 'official', 'enabled' => false, 'rules' => ['map' => ['external_id' => 'id', 'title' => 'title']], 'freshness' => $f];
        $in = ['schemaVersion' => 2, 'id' => 'imp-gmm', 'name' => 'GMM', 'sources' => [
            $src('gmm-news', ['kind' => 'news', 'basis' => 'published', 'maxAgeDays' => 365, 'severity' => 'warning']),
            $src('gmm-results', ['kind' => 'historical', 'basis' => 'none', 'severity' => 'warning']),
        ]];
        $out = CatalogSchemaV2::validate($in);
        $this->assertSame(['kind' => 'news', 'maxAgeDays' => 365, 'basis' => 'published', 'severity' => 'warning'], $out['sources'][0]['freshness']);
        $this->assertSame('historical', $out['sources'][1]['freshness']['kind']);
        $again = CatalogSchemaV2::validate($out);
        $this->assertSame($out['sources'][0]['freshness'], $again['sources'][0]['freshness'], 'verlustfrei und stabil bei erneuter Validierung');
        $this->expectException(\InvalidArgumentException::class);
        CatalogSchema::validate(['id' => 'imp-x', 'name' => 'X', 'sources' => [['id' => 'a', 'name' => 'a', 'type' => 'rss', 'url' => 'https://example.org/a.xml', 'enabled' => false, 'freshness' => ['basis' => 'season']]]]);
    }
}
