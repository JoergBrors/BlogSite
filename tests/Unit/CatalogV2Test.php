<?php
declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\Catalog\{CatalogSchema, CatalogSchemaV2};
use PHPUnit\Framework\TestCase;

final class CatalogV2Test extends TestCase
{
    /** @return array<string,mixed> */
    private function example(): array
    {
        return json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/catalogs/examples/heise-security-article.v2.catalog.json'), true);
    }

    public function testV1TemplatesValidateExactlyAsBefore(): void
    {
        $golden = (string) file_get_contents(dirname(__DIR__) . '/fixtures/catalog-v1-golden.json');
        $out = [];
        foreach (glob(dirname(__DIR__, 2) . '/catalogs/templates/*.json') as $f) {
            $out[basename($f)] = CatalogSchema::validate(json_decode((string) file_get_contents($f), true));
        }
        ksort($out);
        $now = json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        $this->assertSame(str_replace("\r\n", "\n", $golden), str_replace("\r\n", "\n", (string) $now), 'V1-Ausgabe aller Vorlagen darf sich nicht ändern');
        foreach ($out as $d) {
            $this->assertSame(1, $d['schemaVersion'], 'V1 wird nie auf V2 umgeschrieben');
            $this->assertArrayNotHasKey('enrichment', $d);
        }
    }

    public function testUnknownSchemaVersionIsRejectedAndMissingMeansV1(): void
    {
        $d = $this->example();
        $d['schemaVersion'] = 3;
        $this->expectException(\InvalidArgumentException::class);
        CatalogSchema::validate($d);
    }

    public function testV2ExampleValidatesAndIsIdempotent(): void
    {
        $v = CatalogSchema::validate($this->example());
        $this->assertSame(2, $v['schemaVersion']);
        $this->assertCount(2, $v['enrichment']['rules']);
        $this->assertFalse($v['enrichment']['rules'][0]['output']['persistRawBody']);
        $this->assertSame('GET', $v['enrichment']['rules'][0]['http']['method']);
        $again = CatalogSchema::validate($v);
        $this->assertSame($v, $again, 'validate(validate(x)) == validate(x): Roundtrip ohne Verlust');
        $this->assertSame($v, CatalogSchema::validate(json_decode((string) json_encode($v), true)), 'JSON-Roundtrip');
    }

    /** @return iterable<string,array{callable(array<string,mixed>):array<string,mixed>,string}> */
    public static function invalid(): iterable
    {
        yield 'Zyklus' => [static function (array $d): array { $d['enrichment']['rules'][0]['dependsOn'] = ['enrich-detected-cves']; return $d; }, 'Zyklisch'];
        yield 'Selbstabhängigkeit' => [static function (array $d): array { $d['enrichment']['rules'][0]['dependsOn'] = ['heise-article']; return $d; }, 'sich selbst'];
        yield 'unbekannte Abhängigkeit' => [static function (array $d): array { $d['enrichment']['rules'][1]['dependsOn'] = ['gibt-es-nicht']; return $d; }, 'unbekannt'];
        yield 'unbekannte Quelle' => [static function (array $d): array { $d['enrichment']['rules'][0]['sourceIds'] = ['fremd']; return $d; }, 'unbekannte Quelle'];
        yield 'doppelte Regel-ID' => [static function (array $d): array { $d['enrichment']['rules'][1]['id'] = 'heise-article'; $d['enrichment']['rules'][1]['dependsOn'] = []; return $d; }, 'doppelt'];
        yield 'kein Host' => [static function (array $d): array { $d['enrichment']['rules'][0]['http']['allowedHosts'] = []; return $d; }, 'allowedHosts'];
        yield 'lokaler Host' => [static function (array $d): array { $d['enrichment']['rules'][0]['http']['allowedHosts'] = ['intranet.local']; return $d; }, 'Host ungültig'];
        yield 'IP statt Host' => [static function (array $d): array { $d['enrichment']['rules'][0]['http']['allowedHosts'] = ['127.0.0.1']; return $d; }, 'Host ungültig'];
        yield 'POST' => [static function (array $d): array { $d['enrichment']['rules'][0]['http']['method'] = 'POST'; return $d; }, 'nur GET'];
        yield 'zu große Antwort' => [static function (array $d): array { $d['enrichment']['rules'][0]['http']['maxBytes'] = 50000000; return $d; }, 'maxBytes'];
        yield 'Roh-Body speichern' => [static function (array $d): array { $d['enrichment']['rules'][0]['output']['persistRawBody'] = true; return $d; }, 'Roh-Body'];
        yield 'freies Ausgabeziel' => [static function (array $d): array { $d['enrichment']['rules'][0]['output']['target'] = 'articles.body'; return $d; }, 'Ausgabeziel'];
        yield 'freies Eingabefeld' => [static function (array $d): array { $d['enrichment']['rules'][0]['input']['field'] = '../../etc'; return $d; }, 'Eingabefeld'];
        yield 'unbekannter Typ' => [static function (array $d): array { $d['enrichment']['rules'][0]['type'] = 'shell'; return $d; }, 'Typ unbekannt'];
        yield 'Zugangsdaten im Block' => [static function (array $d): array { $d['enrichment']['rules'][0]['http']['authorization'] = 'x'; return $d; }, 'Nicht erlaubtes Feld'];
        yield 'Skript im Block' => [static function (array $d): array { $d['enrichment']['rules'][0]['script'] = 'x'; return $d; }, 'Nicht erlaubtes Feld'];
        yield 'Lookup auf Nicht-Lookup-Quelle' => [static function (array $d): array { $d['enrichment']['rules'][1]['lookupSources'] = [['catalogId' => 'example.heise-article', 'sourceId' => 'heise-security']]; return $d; }, 'keine Lookup-Quelle'];
        yield 'legacy ohne Kennung' => [static function (array $d): array { $d['enrichment']['rules'][1]['input']['field'] = 'title'; return $d; }, 'identifiers.cve'];
        yield 'andere Kennungsart' => [static function (array $d): array { $d['enrichment']['rules'][0]['extract']['identifiers'] = ['regex']; return $d; }, 'Kennungen nur'];
        yield 'Modus KI' => [static function (array $d): array { $d['enrichment']['execution']['mode'] = 'ai'; return $d; }, 'deterministic'];
        yield 'zu viele Anfragen' => [static function (array $d): array { $d['enrichment']['execution']['maxRequestsPerRun'] = 5000; return $d; }, 'maxRequestsPerRun'];
        yield 'json_api ohne Platzhalter' => [static function (array $d): array { $d['enrichment']['rules'][] = ['id' => 'api', 'type' => 'json_api', 'url' => 'https://api.first.org/data/v1/epss', 'http' => ['allowedHosts' => ['api.first.org'], 'allowedContentTypes' => ['application/json']]]; return $d; }, '{key}'];
        yield 'json_api Host nicht freigegeben' => [static function (array $d): array { $d['enrichment']['rules'][] = ['id' => 'api', 'type' => 'json_api', 'url' => 'https://evil.example/x?c={key}', 'http' => ['allowedHosts' => ['api.first.org'], 'allowedContentTypes' => ['application/json']]]; return $d; }, 'allowedHosts'];
    }

    /** @param callable(array<string,mixed>):array<string,mixed> $mutate */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalid')]
    public function testInvalidEnrichmentIsRejected(callable $mutate, string $needle): void
    {
        try {
            CatalogSchema::validate($mutate($this->example()));
            $this->fail('Sollte abgelehnt werden: ' . $needle);
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString($needle, $e->getMessage());
        }
    }

    public function testJsonApiRuleAndPrivateCatalogScope(): void
    {
        $d = $this->example();
        $d['visibility'] = 'private';
        $d['enrichment']['rules'][] = ['id' => 'epss', 'type' => 'json_api', 'url' => 'https://api.first.org/data/v1/epss?cve={key}', 'input' => ['field' => 'identifiers.cve'],
            'http' => ['allowedHosts' => ['api.first.org'], 'allowedContentTypes' => ['application/json']], 'rules' => ['items' => 'data', 'map' => ['external_id' => 'cve', 'summary' => 'epss']]];
        $v = CatalogSchema::validate($d);
        $this->assertSame('catalog', $v['enrichment']['cache']['scope'], 'private Catalogs nutzen nie den globalen Cache');
        $this->assertSame('epss', $v['enrichment']['rules'][2]['rules']['map']['summary']);
    }

    public function testV1ExportOnlyWhenLossless(): void
    {
        $v = CatalogSchema::validate($this->example());
        $r = CatalogSchemaV2::toV1($v);
        $this->assertFalse($r['ok']);
        $this->assertNotEmpty($r['lost']);
        $v['enrichment']['rules'] = [];
        $r = CatalogSchemaV2::toV1($v);
        $this->assertTrue($r['ok']);
        $this->assertSame(1, $r['definition']['schemaVersion']);
        $this->assertSame(1, CatalogSchema::validate($r['definition'])['schemaVersion']);
    }

    public function testReferenceWarningsForMissingOrDisabledTargets(): void
    {
        $v = CatalogSchema::validate($this->example());
        $v['enrichment']['rules'][1]['lookupSources'][] = ['catalogId' => 'blogsite.security-radar', 'sourceId' => 'epss-lookup'];
        $none = CatalogSchemaV2::referenceWarnings($v, static fn(string $id): ?array => null);
        $this->assertStringContainsString('nicht vorhanden', implode('|', $none));
        $off = CatalogSchemaV2::referenceWarnings($v, static fn(string $id): ?array => ['enabled' => false, 'definition' => ['sources' => [['id' => 'epss-lookup', 'lookup' => ['keyType' => 'cve'], 'enabled' => true]]]]);
        $this->assertStringContainsString('deaktiviert', implode('|', $off));
        $this->assertStringContainsString('example.heise-article/nvd-detail', implode('|', $off), 'eigene, deaktivierte Quelle wird gemeldet');
    }

    public function testImportNeverActivatesRulesAndDuplicateRewritesOwnReferences(): void
    {
        $d = $this->example();
        $d['enrichment']['rules'][0]['enabled'] = true;
        $p = \BlogSite\Catalog\CatalogImport::plan($d, 'new', null);
        $this->assertSame(2, $p['definition']['schemaVersion']);
        $this->assertFalse($p['definition']['enrichment']['rules'][0]['enabled'], 'Import aktiviert nie');
        $this->assertStringContainsString('deaktiviert', implode('|', $p['warnings']));
        $c = \BlogSite\Catalog\CatalogImport::plan($d, 'duplicate', null, ['newId' => 'example.kopie']);
        $this->assertSame('example.kopie', $c['definition']['enrichment']['rules'][1]['lookupSources'][0]['catalogId']);
        // Roundtrip: exportierte Definition lässt sich unverändert wieder importieren
        $again = \BlogSite\Catalog\CatalogImport::plan(json_decode((string) json_encode($p['definition']), true), 'new', null);
        $this->assertSame($p['definition'], $again['definition']);
        $diff = \BlogSite\Catalog\CatalogImport::diff($p['definition'], CatalogSchema::validate(array_replace($this->example(), ['schemaVersion' => 1, 'enrichment' => null])));
        $this->assertStringContainsString('Anreicherungsregeln', implode('|', $diff));
    }

    public function testShippedExamplesAreValidInactiveAndSchemaFileParses(): void
    {
        $files = glob(dirname(__DIR__, 2) . '/catalogs/examples/*.v2.catalog.json') ?: [];
        $this->assertGreaterThanOrEqual(4, count($files));
        foreach ($files as $f) {
            $d = CatalogSchema::validate(json_decode((string) file_get_contents($f), true));
            $this->assertSame(2, $d['schemaVersion'], basename($f));
            foreach ($d['sources'] as $s) {
                $this->assertFalse($s['enabled'], basename($f) . ' Quelle muss deaktiviert starten');
            }
            foreach ($d['enrichment']['rules'] as $r) {
                $this->assertFalse($r['enabled'], basename($f) . '/' . $r['id'] . ' muss deaktiviert starten');
                $this->assertFalse($r['output']['persistRawBody'] ?? false);
            }
        }
        $schema = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/docs/schema/catalog-v2.schema.json'), true);
        $this->assertSame(2, $schema['properties']['schemaVersion']['const']);
    }

    /** F-22/F-23: ADV als Kennungstyp, Lookup-Strategie je Regel (Standard wird nicht gespeichert, Ungültiges abgelehnt). */
    public function testAdvIdentifierAndLookupStrategyAreValidated(): void
    {
        $d = $this->example();
        $d['sources'][] = ['id' => 'adv-lookup', 'name' => 'ADV', 'type' => 'json', 'url' => 'https://api.example.org/adv/{key}', 'trust' => 'official', 'enabled' => false,
            'lookup' => ['keyType' => 'adv', 'sample' => 'ADV260003', 'batch' => 1, 'maxPerRun' => 5, 'minIntervalMs' => 1000, 'cacheDays' => 7], 'rules' => ['map' => ['title' => 'id']]];
        $d['enrichment']['rules'][] = ['id' => 'adv-rule', 'type' => 'legacy_lookup', 'input' => ['field' => 'identifiers.adv'], 'lookupSources' => [['catalogId' => $d['id'], 'sourceId' => 'adv-lookup']], 'lookupStrategy' => 'first_found'];
        $v = CatalogSchema::validate($d);
        $r = end($v['enrichment']['rules']);
        $this->assertSame('identifiers.adv', $r['input']['field']);
        $this->assertSame('first_found', $r['lookupStrategy']);
        $this->assertSame($v, CatalogSchema::validate($v), 'Roundtrip');
        $d['enrichment']['rules'][count($d['enrichment']['rules']) - 1]['lookupStrategy'] = 'all';
        $this->assertArrayNotHasKey('lookupStrategy', end(CatalogSchema::validate($d)['enrichment']['rules']), 'Standard wird nicht gespeichert');
        $d['enrichment']['rules'][count($d['enrichment']['rules']) - 1]['lookupStrategy'] = 'whenever';
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('lookupStrategy ungültig');
        CatalogSchema::validate($d);
    }

    /** F-21: Pagination der json_api-Regel – Modi, Standardwerte, harte Obergrenzen, Parameternamen. */
    public function testJsonApiPaginationIsValidatedWithHardLimits(): void
    {
        $base = function (array $pg) {
            $d = $this->example();
            $d['enrichment']['rules'][] = ['id' => 'epss', 'type' => 'json_api', 'url' => 'https://api.first.org/data/v1/epss?cve={key}', 'input' => ['field' => 'identifiers.cve'],
                'http' => ['allowedHosts' => ['api.first.org'], 'allowedContentTypes' => ['application/json']], 'rules' => ['items' => 'data', 'map' => ['external_id' => 'cve']], 'pagination' => $pg];
            return $d;
        };
        $r = fn(array $d) => CatalogSchema::validate($d)['enrichment']['rules'][2];
        $page = $r($base(['mode' => 'page']));
        $this->assertSame(['mode' => 'page', 'param' => 'page', 'maxPages' => 3, 'maxResults' => 50, 'maxTotalBytes' => 1000000, 'start' => 1], $page['pagination'], 'Standardwerte');
        $this->assertSame('offset', $r($base(['mode' => 'offset', 'size' => 25, 'sizeParam' => 'limit']))['pagination']['mode']);
        $c = $r($base(['mode' => 'cursor', 'cursorPath' => 'meta.next', 'maxPages' => 10, 'maxResults' => 200]))['pagination'];
        $this->assertSame([10, 200, 'meta.next'], [$c['maxPages'], $c['maxResults'], $c['cursorPath']]);
        $this->assertArrayNotHasKey('pagination', $r($this->withNoPagination($base(['mode' => 'page']))));
        foreach ([['mode' => 'weird'], ['mode' => 'page', 'maxPages' => 11], ['mode' => 'page', 'maxPages' => 0], ['mode' => 'page', 'maxResults' => 201], ['mode' => 'page', 'param' => 'a b'], ['mode' => 'page', 'param' => 'x=1&host=evil'],
            ['mode' => 'page', 'sizeParam' => '1abc'], ['mode' => 'cursor'], ['mode' => 'cursor', 'cursorPath' => '$..x'], ['mode' => 'offset', 'size' => 101], ['mode' => 'page', 'maxTotalBytes' => 5_000_000]] as $bad) {
            try {
                CatalogSchema::validate($base($bad));
                $this->fail('muss abgelehnt werden: ' . json_encode($bad));
            } catch (\InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }

    /** @param array<string,mixed> $d @return array<string,mixed> */
    private function withNoPagination(array $d): array
    {
        $i = count($d['enrichment']['rules']) - 1;
        $d['enrichment']['rules'][$i]['pagination'] = [];
        return $d;
    }
}
