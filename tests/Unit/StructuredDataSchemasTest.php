<?php
declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\Catalog\{CatalogCapabilities, CatalogSchema, FactSchemas, StructuredDataSchemas};
use PHPUnit\Framework\TestCase;

/** Capability Discovery der strukturierten Datenerfassung (ADR-CATALOG-032): Schemas kommen aus den Validatoren, Beispiele gehen durch die Validatoren, Unbekanntes wird abgelehnt. */
final class StructuredDataSchemasTest extends TestCase
{
    /** @return array<string,mixed> */
    private function ex(): array
    {
        return StructuredDataSchemas::examples();
    }

    private function wrapFact(array $s): array
    {
        return FactSchemas::validate([$s]);
    }

    public function testEveryExampleIsAcceptedByTheRealValidators(): void
    {
        foreach (['minimal', 'full'] as $v) {
            $e = $this->ex();
            self::assertNotEmpty(FactSchemas::validate($e['factSchemas'][$v]), "factSchemas.$v");
            self::assertSame('pdf.table', FactSchemas::validate([$e['factSchema']['pdfTable']])[0]['extract']['kind']);
            $ex = $e['extractHtmlTable'][$v];
            $host = ['type' => 't', 'naturalKey' => ['rank'], 'fields' => [['name' => 'rank', 'type' => 'integer', 'required' => true], ['name' => 'season', 'type' => 'integer'], ['name' => 'class', 'type' => 'string'], ['name' => 'rider', 'type' => 'string'], ['name' => 'points', 'type' => 'decimal']]];
            self::assertSame('html.table', $this->wrapFact($host + ['extract' => $ex])[0]['extract']['kind'], "extractHtmlTable.$v");
            $pd = $e['extractPdfTable'][$v];
            $hostPdf = ['type' => 't', 'naturalKey' => ['rank'], 'fields' => [['name' => 'rank', 'type' => 'integer', 'required' => true], ['name' => 'race', 'type' => 'integer'], ['name' => 'rider', 'type' => 'string'], ['name' => 'time_ms', 'type' => 'duration']]];
            self::assertSame('pdf.table', $this->wrapFact($hostPdf + ['extract' => $pd])[0]['extract']['kind'], "extractPdfTable.$v");
            self::assertNotEmpty($this->wrapFact($host + ['extract' => ['kind' => 'html.table', 'select' => $e['selector'][$v], 'columns' => [$e['columnMapping'][$v] + ['from' => ['Platz']]]]]), "selector/column.$v");
            $lp = CatalogSchema::linkPolicy($e['linkPolicy'][$v]);
            self::assertTrue($lp['enabled']);
            self::assertArrayHasKey('classify', CatalogSchema::linkPolicy($e['linkPolicy']['full']));
            CatalogSchema::linkPolicy(['enabled' => true, 'hosts' => ['www.example.org'], 'classify' => $e['linkPolicyClassify'][$v]]);
            CatalogSchema::linkPolicy(['enabled' => true, 'hosts' => ['www.example.org'], 'prefer' => $e['linkPolicyPrefer'][$v]]);
            $cat = CatalogSchema::validate($e['catalog'][$v]);
            self::assertSame(1, $cat['schemaVersion']);
            self::assertNotEmpty($cat['factSchemas'], "catalog.$v");
        }
        $full = CatalogSchema::validate($this->ex()['catalog']['full']);
        self::assertSame(['championship_standing' => ['min' => 36, 'max' => 36]], $full['expectations']['facts']);
        self::assertSame(['min' => 1], $full['expectations']['documents']['byContentType']['pdf']);
        $min = CatalogSchema::validate($this->ex()['catalog']['minimal']);
        self::assertSame(['championship_standing' => ['min' => 1]], CatalogSchema::expectations($this->ex()['expectations']['minimal'], $min['factSchemas'])['facts']);
    }

    public function testSchemaPropertiesMatchTheValidatorsKeyListsExactly(): void
    {
        $s = StructuredDataSchemas::build()['schemas'];
        $keys = static fn(array $schema): array => array_keys($schema['properties']);
        $same = function (array $a, array $b, string $what): void {
            sort($a);
            sort($b);
            self::assertSame($b, $a, $what);
        };
        $same($keys($s['factSchema']), FactSchemas::SCHEMA_KEYS, 'factSchema');
        $same($keys($s['field']), FactSchemas::FIELD_KEYS, 'field');
        $same($keys($s['selector']), FactSchemas::SELECT_KEYS, 'selector');
        $same($keys($s['columnMapping']), FactSchemas::COLUMN_KEYS, 'column');
        $same($keys($s['extractHtmlTable']), array_values(array_diff(FactSchemas::EXTRACT_KEYS, ['page'])), 'html.table');
        $same($keys($s['extractPdfTable']), array_values(array_diff(FactSchemas::EXTRACT_KEYS, ['select'])), 'pdf.table');
        $same($keys($s['factFreshness']), FactSchemas::FRESHNESS_KEYS, 'factFreshness');
        $same($keys($s['linkPolicy']), CatalogSchema::LINK_POLICY_KEYS, 'linkPolicy');
        $same($keys($s['linkPolicyClassify']), CatalogSchema::CLASSIFY_KEYS, 'classify');
        $same($keys($s['expectations']), CatalogSchema::EXPECT_KEYS, 'expectations');
        $same($keys($s['expectations']['properties']['documents']), CatalogSchema::EXPECT_DOC_KEYS, 'expectations.documents');
        $same($keys($s['factSchema']['properties']['validity']), FactSchemas::VALIDITY_KEYS, 'validity');
        self::assertSame(FactSchemas::TYPES, $s['field']['properties']['type']['enum']);
        self::assertSame(FactSchemas::KINDS, $s['extractHtmlTable']['properties']['kind']['enum'] ?? FactSchemas::KINDS);
        self::assertSame(CatalogSchema::LINK_TYPES, $s['linkPolicy']['properties']['types']['items']['enum']);
        foreach (['factSchema', 'field', 'selector', 'columnMapping', 'extractHtmlTable', 'extractPdfTable', 'linkPolicy', 'linkPolicyClassify', 'expectations'] as $k) {
            self::assertFalse($s[$k]['additionalProperties'], $k . ' ist geschlossen');
        }
    }

    public function testUnsupportedConfigurationIsRejectedAtEveryLevelNeverIgnored(): void
    {
        $e = $this->ex();
        $mut = static function (array $a, callable $f): array {
            $f($a);
            return $a;
        };
        $bad = [
            'Schema' => [$mut($e['factSchema']['full'], static function (&$s) { $s['rowLimit'] = 5; })],
            'Feld' => [$mut($e['factSchema']['full'], static function (&$s) { $s['fields'][0]['default'] = 1; })],
            'values ohne enum' => [$mut($e['factSchema']['full'], static function (&$s) { $s['fields'][0]['values'] = ['a']; })],
            'normalize bei integer' => [$mut($e['factSchema']['full'], static function (&$s) { $s['fields'][0]['normalize'] = ['trim']; })],
            'normalize unbekannt' => [$mut($e['factSchema']['full'], static function (&$s) { $s['fields'][3]['normalize'] = ['reverse']; })],
            'validity' => [$mut($e['factSchema']['full'], static function (&$s) { $s['validity']['until'] = 'valid_until'; })],
            'extract' => [$mut($e['factSchema']['full'], static function (&$s) { $s['extract']['maxRows'] = 5; })],
            'select' => [$mut($e['factSchema']['full'], static function (&$s) { $s['extract']['select']['xpath'] = '//table'; })],
            'Spalte' => [$mut($e['factSchema']['full'], static function (&$s) { $s['extract']['columns'][0]['regex'] = 'x'; })],
            'freshness' => [$mut($e['factSchema']['full'], static function (&$s) { $s['freshness']['warnAfter'] = 1; })],
            'page bei html' => [$mut($e['factSchema']['full'], static function (&$s) { $s['extract']['page'] = 1; })],
            'select bei pdf' => [$mut($e['factSchema']['pdfTable'], static function (&$s) { $s['extract']['select'] = ['index' => 0]; })],
            'kind' => [$mut($e['factSchema']['full'], static function (&$s) { $s['extract']['kind'] = 'pdf.ocr'; })],
        ];
        foreach ($bad as $name => $list) {
            try {
                FactSchemas::validate($list);
                self::fail($name . ' muss abgelehnt werden');
            } catch (\InvalidArgumentException $ex) {
                self::assertNotSame('', $ex->getMessage());
            }
        }
        foreach ([['exclude_patterns' => ['x']], ['prefer' => [['match' => '600', 'weight' => 1, 'extra' => 1]]], ['classify' => ['year' => true]], ['maxPdfPages' => 5]] as $lp) {
            try {
                CatalogSchema::linkPolicy(['enabled' => true, 'hosts' => ['www.example.org']] + $lp);
                self::fail('linkPolicy: ' . json_encode($lp));
            } catch (\InvalidArgumentException $ex) {
                self::assertStringContainsString('nicht unterstützt', $ex->getMessage());
            }
        }
        $cat = $e['catalog']['minimal'];
        foreach ([['factSchema' => []], ['expect' => ['facts' => []]], ['linkPolicies' => []]] as $extra) {
            try {
                CatalogSchema::validate($cat + $extra);
                self::fail('Catalog-Feld: ' . json_encode($extra));
            } catch (\InvalidArgumentException $ex) {
                self::assertStringContainsString('nicht unterstützt', $ex->getMessage());
            }
        }
        foreach ([['facts' => ['unbekannt' => ['min' => 1]]], ['facts' => ['championship_standing' => ['min' => 5, 'max' => 2]]], ['facts' => ['championship_standing' => ['minimum' => 5]]], ['documents' => ['byContentType' => ['exe' => ['min' => 1]]]], ['documents' => ['byClass' => ['600' => ['max' => 1]]]], ['documents' => []], []] as $x) {
            try {
                CatalogSchema::expectations($x, CatalogSchema::validate($cat)['factSchemas']);
                self::fail('Erwartungen: ' . json_encode($x));
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testPdfContentTypeAndAdapterCapabilitiesAreReportedConsistently(): void
    {
        $b = StructuredDataSchemas::build();
        self::assertSame(['application/pdf'], $b['contentTypes']['perLinkType']['pdf']);
        self::assertContains('application/pdf', $b['contentTypes']['accepted']);
        self::assertSame(FactSchemas::KINDS, array_column($b['adapters']['factExtraction'], 'kind'));
        self::assertContains('pdf.text', array_column($b['adapters']['documentExtraction'], 'adapterId'));
        foreach (CatalogSchema::LINK_TYPES as $t) {
            self::assertArrayHasKey($t, CatalogSchema::LINK_CONTENT_TYPES, $t);
        }
        $caps = CatalogCapabilities::build(['catalog_capabilities'], 'full');
        self::assertContains('application/pdf', $caps['deepLinks']['contentTypes']);
        self::assertArrayHasKey('structuredData', $caps);
        self::assertSame(json_encode($b), json_encode($caps['structuredData']), 'volle Ausgabe enthält dasselbe Verzeichnis');
        self::assertArrayNotHasKey('structuredData', CatalogCapabilities::build(['x'], 'standard'));
        self::assertSame(['capabilityVersion', 'detail', 'structuredData'], array_keys(CatalogCapabilities::build(['x'], 'standard', 'structured_data')));
    }

    public function testShippedAgentSchemaFileIsUpToDate(): void
    {
        $file = dirname(__DIR__, 2) . '/agent/src/catalog/structured-schemas.json';
        self::assertFileExists($file, 'erzeugen mit: php tools/export-structured-schemas.php');
        self::assertSame(json_decode((string) json_encode(StructuredDataSchemas::build()), true), json_decode((string) file_get_contents($file), true), 'agent/src/catalog/structured-schemas.json veraltet: php tools/export-structured-schemas.php');
    }
}
