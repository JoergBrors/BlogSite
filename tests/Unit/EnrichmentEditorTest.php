<?php
declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\Catalog\EnrichmentEditor as E;
use PHPUnit\Framework\TestCase;

final class EnrichmentEditorTest extends TestCase
{
    /** @return array<string,mixed> */
    private function def(): array
    {
        return json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/catalogs/examples/heise-security-article.v2.catalog.json'), true);
    }

    /** @return array<string,mixed> */
    private function form(array $o = []): array
    {
        return $o + ['type' => 'article_url', 'rule_id' => 'neu', 'name' => 'Neu', 'field' => 'canonical_url', 'target' => 'neu', 'hosts' => "www.heise.de\nheise.de", 'extract' => ['title', 'references'], 'identifiers' => ['cve'], 'sourceIds' => ['heise-security']];
    }

    public function testAddedRuleStartsDisabledAndIsValidated(): void
    {
        $d = E::apply($this->def(), 'add', ['rule' => E::buildRule($this->form())]);
        $r = array_values(array_filter($d['enrichment']['rules'], fn($x) => $x['id'] === 'neu'))[0];
        $this->assertFalse($r['enabled']);
        $this->assertSame('enrichment.neu', $r['output']['target']);
        $this->assertFalse($r['output']['persistRawBody']);
    }

    public function testInvalidInputsAreRejectedWithMessage(): void
    {
        foreach ([$this->form(['hosts' => '']), $this->form(['hosts' => 'http://x']), $this->form(['target' => 'Bad Target']), $this->form(['dependsOn' => ['neu']]), $this->form(['rule_id' => 'heise-article']), $this->form(['maxPerRun' => 9999])] as $f) {
            try {
                E::apply($this->def(), 'add', ['rule' => E::buildRule($f)]);
                $this->fail('muss abgelehnt werden: ' . json_encode($f));
            } catch (\InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }

    public function testToggleDuplicateReorderDeleteAndSwitch(): void
    {
        $d = E::apply($this->def(), 'toggle', ['id' => 'heise-article']);
        $this->assertTrue($d['enrichment']['rules'][0]['enabled']);
        $d = E::apply($d, 'duplicate', ['id' => 'heise-article']);
        $this->assertSame('heise-article-2', $d['enrichment']['rules'][2]['id']);
        $this->assertFalse($d['enrichment']['rules'][2]['enabled']);
        $d = E::apply($d, 'up', ['id' => 'heise-article-2']);
        $this->assertSame('heise-article-2', $d['enrichment']['rules'][1]['id']);
        $d = E::apply($d, 'switch', ['on' => false]);
        $this->assertFalse($d['enrichment']['enabled']);
        $d = E::apply($d, 'delete', ['id' => 'heise-article-2']);
        $this->assertCount(2, $d['enrichment']['rules']);
        $this->expectException(\InvalidArgumentException::class); // abhängige Regel verhindert Löschen
        E::apply($d, 'delete', ['id' => 'heise-article']);
    }

    public function testV1CatalogIsRefused(): void
    {
        $d = $this->def();
        $d['schemaVersion'] = 1;
        $this->expectException(\InvalidArgumentException::class);
        E::apply($d, 'switch', ['on' => true]);
    }

    public function testBuildsJsonApiAndLookupRules(): void
    {
        $api = E::buildRule(['type' => 'json_api', 'rule_id' => 'epss', 'name' => 'EPSS', 'field' => 'identifiers.cve', 'target' => 'epss', 'hosts' => 'api.first.org', 'url' => 'https://api.first.org/data/v1/epss?cve={key}', 'items' => 'data', 'map' => "external_id=cve\ntitle=cve"]);
        $lk = E::buildRule(['type' => 'legacy_lookup', 'rule_id' => 'nvd', 'name' => 'NVD', 'field' => 'identifiers.cve', 'target' => 'vulns', 'lookups' => 'example.heise-article/nvd-detail']);
        $d = E::apply(E::apply($this->def(), 'add', ['rule' => $api]), 'add', ['rule' => $lk]);
        $this->assertSame(['external_id' => 'cve', 'title' => 'cve'], $d['enrichment']['rules'][2]['rules']['map']);
        $this->assertSame('nvd-detail', $d['enrichment']['rules'][3]['lookupSources'][0]['sourceId']);
    }

    public function testTabRendersRulesWizardAndDraft(): void
    {
        $c = ['definition' => $this->def(), 'version_no' => 1, 'enabled' => true];
        $vars = ['c' => $c, 'key' => 'example.heise-article', 'base' => '/admin/catalogs/example.heise-article', 'hidden' => '<input type="hidden" name="csrf" value="t">', 'canManage' => true, 'draft' => null, 'csrf' => 't', 'warnings' => ['Quelle fehlt']];
        $html = \BlogSite\View::render('_catalog-enrich', $vars);
        $this->assertStringContainsString('heise-article', $html);
        $this->assertStringContainsString('Neue Regel (Assistent)', $html);
        $this->assertStringContainsString('Hinweis: Quelle fehlt', $html);
        $this->assertStringNotContainsString('<script', $html);
        $_GET['wizard'] = '1';
        $draft = ['rule' => E::buildRule($this->form(['<b>' => 1])), 'edit' => '', 'error' => 'Host <b>x</b> ungültig'];
        $html = \BlogSite\View::render('_catalog-enrich', ['draft' => $draft] + $vars);
        unset($_GET['wizard']);
        $this->assertStringContainsString('Host &lt;b&gt;x&lt;/b&gt; ungültig', $html);
        $this->assertStringNotContainsString('<b>x</b>', $html);
        $v1 = $this->def();
        $v1['schemaVersion'] = 1;
        $this->assertStringContainsString('SchemaVersion 1', \BlogSite\View::render('_catalog-enrich', ['c' => ['definition' => $v1]] + $vars));
        $this->assertStringNotContainsString('anr-umschalten', \BlogSite\View::render('_catalog-enrich', ['canManage' => false] + $vars));
    }

    public function testLibraryTemplatesAreValidOrNeedHostsAndUnavailableOnesAreMarked(): void
    {
        $lib = E::library();
        $this->assertCount(8, $lib);
        $this->assertSame(['legal-research', 'research-papers'], array_values(array_map(fn($t) => $t['id'], array_filter($lib, fn($t) => !$t['available']))), 'nicht umgesetzte Provider sind als geplant markiert');
        foreach (array_filter($lib, fn($t) => $t['available']) as $t) {
            $rule = $t['rule'];
            $rule['id'] = 'tpl-' . $t['id'];
            $rule['enabled'] = false;
            try {
                $d = E::apply($this->def(), 'add', ['rule' => $rule]);
                $this->assertFalse($d['enrichment']['rules'][2]['enabled'], $t['id']);
            } catch (\InvalidArgumentException $e) {
                $this->assertContains($t['id'], ['article-reader', 'threat-research'], $t['id'] . ': ' . $e->getMessage()); // Hosts müssen eingetragen werden
                $rule['http']['allowedHosts'] = ['www.heise.de'];
                $this->assertCount(3, E::apply($this->def(), 'add', ['rule' => $rule])['enrichment']['rules']);
            }
        }
    }

    public function testBuildRuleMapsLookupRadiosToIdentifierFields(): void
    {
        $this->assertSame('identifiers.ghsa', E::buildRule(['type' => 'legacy_lookup_ghsa', 'rule_id' => 'g', 'name' => 'G', 'target' => 'g', 'lookups' => 'a/b'])['input']['field']);
        $this->assertSame('identifiers.cve', E::buildRule(['type' => 'legacy_lookup', 'rule_id' => 'g', 'name' => 'G', 'target' => 'g', 'lookups' => 'a/b'])['input']['field']);
        $this->assertSame('legacy_lookup', E::buildRule(['type' => 'legacy_lookup_ghsa', 'rule_id' => 'g', 'name' => 'G', 'target' => 'g'])['type']);
    }

    public function testHostAndUrlTricksAreRejected(): void
    {
        foreach (['evil.example/path', '*.example.com', 'user@evil.example', 'evil.example:8443', 'localhost.', 'internal', '169.254.169.254', '[::1]', '0x7f000001', '2130706433', 'exa mple.com', 'example..com', 'ex\u{e4}mple.com', 'https://evil.example'] as $h) {
            try {
                E::apply($this->def(), 'add', ['rule' => E::buildRule($this->form(['hosts' => $h]))]);
                $this->fail('Host akzeptiert: ' . json_encode($h));
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(['evil.example'], E::buildRule($this->form(['hosts' => "evil.example\0"]))['http']['allowedHosts'], 'Steuerzeichen werden abgeschnitten, nie gespeichert');
        $api = ['type' => 'json_api', 'rule_id' => 'a', 'name' => 'A', 'field' => 'identifiers.cve', 'target' => 'a', 'hosts' => 'api.first.org', 'items' => 'data', 'map' => 'external_id=cve'];
        foreach (['https://{key}.api.first.org/x', 'https://user:pw@api.first.org/x?c={key}', 'https://api.first.org/x?c={key}&d={key}', 'http://api.first.org/x?c={key}', 'https://evil.example/x?c={key}', 'https://api.first.org:8443/x?c={key}'] as $u) {
            try {
                E::apply($this->def(), 'add', ['rule' => E::buildRule($api + ['url' => $u])]);
                $this->fail('URL akzeptiert: ' . $u);
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
