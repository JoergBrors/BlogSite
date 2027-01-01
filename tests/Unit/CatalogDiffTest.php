<?php

declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\Catalog\CatalogDiff;
use PHPUnit\Framework\TestCase;

/** ACE-02: semantischer Catalog-Diff (Feldpfade, Vorher/Nachher, Bereiche, Sicherheitsbezug, keine Geheimnisse). */
final class CatalogDiffTest extends TestCase
{
    /** @return array<string,mixed> */
    private static function def(): array
    {
        return ['schemaVersion' => 2, 'id' => 'tst-apple', 'name' => 'Apple', 'visibility' => 'public', 'retention_days' => 90,
            'sources' => [['id' => 'news', 'name' => 'News', 'type' => 'rss', 'url' => 'https://developer.apple.com/news/rss/news.rss', 'enabled' => false, 'trust' => 'official', 'rules' => ['titleContains' => 'Security']],
                ['id' => 'sec', 'name' => 'Security', 'type' => 'html', 'url' => 'https://support.apple.com/en-us/100100', 'enabled' => false, 'trust' => 'official']],
            'linkPolicy' => ['enabled' => false, 'hosts' => ['support.apple.com'], 'paths' => ['/'], 'types' => ['text/html'], 'maxLinks' => 3, 'maxBytes' => 500000],
            'enrichment' => ['enabled' => false, 'execution' => ['mode' => 'deterministic', 'maxRequestsPerRun' => 60, 'maxDepth' => 2, 'maxConcurrency' => 2, 'maxRunSeconds' => 120], 'cache' => ['enabled' => true, 'scope' => 'public-global', 'negativeCacheHours' => 6],
                'rules' => [['id' => 'r1', 'type' => 'article_url', 'enabled' => false, 'cacheDays' => 7, 'hosts' => ['support.apple.com']]]]];
    }

    public function testEnrichmentEnabledChangeIsVisibleWithPathAndValues(): void
    {
        $a = self::def();
        $b = self::def();
        $b['enrichment']['enabled'] = true; // die bisher unsichtbare Änderung aus dem Live-Fall
        $d = CatalogDiff::compare($a, $b);
        self::assertCount(1, $d['entries']);
        $e = $d['entries'][0];
        self::assertSame('enrichment.enabled', $e['path']);
        self::assertSame('Anreicherungsstatus', $e['area']);
        self::assertSame(['aus', 'an', 'changed', true], [$e['before'], $e['after'], $e['kind'], $e['security']]);
        self::assertStringContainsString('aus → an', $d['lines'][0]);
        self::assertNotSame(['Anreicherungsregeln: 1 → 1'], $d['lines']);
    }

    public function testChangesAreClassifiedByArea(): void
    {
        $b = self::def();
        $b['name'] = 'Apple V2';
        $b['sources'][0]['enabled'] = true;
        $b['sources'][0]['url'] = 'https://evil.example/news.rss';
        $b['sources'][0]['rules']['titleContains'] = 'Update';
        $b['sources'][1]['trust'] = 'community';
        $b['enrichment']['execution']['maxRequestsPerRun'] = 120;
        $b['enrichment']['rules'][0]['cacheDays'] = 1;
        $b['enrichment']['rules'][0]['enabled'] = true;
        $b['enrichment']['rules'][] = ['id' => 'r2', 'type' => 'json_api', 'enabled' => false];
        $b['linkPolicy']['hosts'][] = 'example.org';
        $b['retention_days'] = 30;
        $b['schemaVersion'] = 2;
        $by = [];
        foreach (CatalogDiff::compare(self::def(), $b)['entries'] as $e) {
            $by[$e['path']] = $e;
        }
        self::assertSame('Allgemein', $by['name']['area']);
        self::assertSame('Quellenstatus', $by['sources[news].enabled']['area']);
        self::assertSame('Quellen', $by['sources[news].url']['area']);
        self::assertTrue($by['sources[news].url']['security'], 'anderer Host ist sicherheitsrelevant');
        self::assertSame('Mapping und Filter', $by['sources[news].rules.titleContains']['area']);
        self::assertSame('Quellen', $by['sources[sec].trust']['area']);
        self::assertTrue($by['sources[sec].trust']['security']);
        self::assertSame('Cache und Budgets', $by['enrichment.execution.maxRequestsPerRun']['area']);
        self::assertSame('Cache und Budgets', $by['enrichment.rules[r1].cacheDays']['area']);
        self::assertSame('Anreicherungsstatus', $by['enrichment.rules[r1].enabled']['area']);
        self::assertSame('Deep-Link-Richtlinie', $by['linkPolicy.hosts']['area']);
        self::assertTrue($by['linkPolicy.hosts']['security']);
        self::assertSame('support.apple.com', $by['linkPolicy.hosts']['before']);
        self::assertSame('example.org, support.apple.com', $by['linkPolicy.hosts']['after']);
        self::assertSame('Aufbewahrung', $by['retention_days']['area']);
        $reordered = self::def();
        $reordered['linkPolicy']['hosts'] = array_reverse(['support.apple.com', 'a.example']);
        $same = self::def();
        $same['linkPolicy']['hosts'] = ['a.example', 'support.apple.com'];
        self::assertSame([], CatalogDiff::compare($same, $reordered)['entries'], 'reine Umsortierung von Host-Listen ist keine Änderung');
        self::assertSame('added', $by['enrichment.rules[r2].type']['kind']);
    }

    public function testIdenticalDefinitionsAndSecretsAreHandledSafely(): void
    {
        $d = CatalogDiff::compare(self::def(), self::def());
        self::assertSame([], $d['entries']);
        self::assertSame(['Keine inhaltlichen Änderungen.'], $d['lines']);
        $x = CatalogDiff::compare(['sources' => [['id' => 's', 'apiToken' => 'geheim-a']]], ['sources' => [['id' => 's', 'apiToken' => 'geheim-b']]]);
        self::assertSame('[verborgen]', $x['entries'][0]['before']);
        self::assertStringNotContainsString('geheim', json_encode($x));
        $new = CatalogDiff::compare([], self::def());
        self::assertGreaterThan(10, $new['summary']['total']);
        self::assertSame(count($new['entries']), array_sum($new['summary']['byArea']));
    }
}
