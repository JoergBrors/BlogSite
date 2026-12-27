<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\Catalog\CatalogRepository;
use BlogSite\Connect\ComponentTemplate;
use BlogSite\Connect\ConfigService;
use BlogSite\Connect\TemplateSubmissions;
use BlogSite\Db;
use BlogSite\Env;
use PHPUnit\Framework\TestCase;

final class ComponentTemplateTest extends TestCase
{
    private \PDO $pdo;
    private \Closure $clock;

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        $this->clock = static fn() => new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        try {
            $this->pdo = Db::pdo();
            $this->pdo->query('SELECT 1 FROM component_submissions LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank mit Migration 043.');
        }
        $this->clean();
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $this->clean();
        }
    }

    private function clean(): void
    {
        $this->pdo->exec("DELETE FROM component_submissions WHERE template_id LIKE 'tst-tpl%'");
        $this->pdo->exec("DELETE FROM workloads WHERE workload_key LIKE 'tst-tpl%'");
        $this->pdo->exec("DELETE FROM catalogs WHERE catalog_key LIKE 'tst-tpl%'");
    }

    /** @return array<string,mixed> */
    private function tpl(string $suffix = 'a'): array
    {
        $t = ComponentTemplate::blank();
        $t['template']['id'] = 'tst-tpl-' . $suffix;
        $t['template']['name'] = 'Test ' . $suffix;
        $t['component']['name'] = 'Test ' . $suffix;
        $t['component']['catalogs'] = ['tst-tpl-cat-' . $suffix];
        $t['catalogs'][0]['id'] = 'tst-tpl-cat-' . $suffix;
        return $t;
    }

    private function parse(array $t): array
    {
        return ComponentTemplate::parse((string) json_encode($t));
    }

    public function testBlankTemplateIsValidAndDescribesAllFields(): void
    {
        $b = ComponentTemplate::blank();
        $p = $this->parse($b);
        $this->assertSame('research', $p['component']['type']);
        $this->assertFalse($p['catalogs'][0]['sources'][0]['enabled']);
        $h = $b['_hilfe'];
        foreach (['template.id', 'component.instructions', 'component.research.mode', 'catalogs[].sources[]', 'catalogs[].sources[].rules'] as $f) {
            $this->assertArrayHasKey($f, $h['felder'], $f);
        }
        $this->assertNotEmpty($h['regeln_fuer_llm']);
    }

    public function testRejectsProviderSecretsHttpAndUnknownFields(): void
    {
        foreach (range(0, 5) as $i) {
            $arr = $this->tpl('b');
            $this->applyMutation($arr, $i);
            try {
                $this->parse($arr);
                $this->fail('Mutation ' . $i . ' hätte abgelehnt werden müssen');
            } catch (\InvalidArgumentException) {
                $this->assertTrue(true);
            }
        }
    }

    private function applyMutation(array &$t, int $i): void
    {
        match ($i) {
            0 => $t['component']['provider'] = 'openai',
            1 => $t['component']['recipients'] = ['age1x'],
            2 => $t['catalogs'][0]['sources'][0]['url'] = 'http://example.org/feed',
            3 => $t['catalogs'][0]['sources'][0]['api_key'] = 'geheim',
            4 => $t['bonus'] = 1,
            5 => $t['component']['research']['mode'] = 'unbekannt',
        };
    }

    public function testSubmitApproveCreatesInactiveCatalogAndUnassignedComponent(): void
    {
        $subs = new TemplateSubmissions($this->pdo, $this->clock);
        $p = $this->parse($this->tpl('c'));
        $id = $subs->submit($p, 'tst-oid-1');
        try {
            $subs->submit($p, 'tst-oid-2');
            $this->fail('Doppelte offene Einreichung');
        } catch (\InvalidArgumentException) {
            $this->assertTrue(true);
        }
        $r = $subs->approve($id, ['key' => 'tst-tpl-c', 'importCatalogs' => true, 'profile' => 'mock', 'connection' => 0, 'delivery' => 'plain', 'recipientIds' => []], 'tst-admin', $this->clock);
        $this->assertSame('tst-tpl-c', $r['key']);
        $this->assertSame(['tst-tpl-cat-c'], $r['catalogsImported']);
        $this->assertFalse($r['assigned']);
        $cat = (new CatalogRepository($this->pdo, $this->clock))->get('tst-tpl-cat-c');
        $this->assertNotNull($cat);
        $this->assertFalse((bool) $cat['enabled'], 'Catalog startet deaktiviert');
        foreach ($cat['definition']['sources'] as $s) {
            $this->assertFalse($s['enabled']);
        }
        $w = (new ConfigService($this->pdo, $this->clock))->workload('tst-tpl-c');
        $this->assertSame('research', $w['def']['component']);
        $this->assertSame(['tst-tpl-cat-c'], $w['def']['catalogs']);
        $this->assertSame('approved', $subs->get($id)['status']);
        $this->expectException(\InvalidArgumentException::class);
        $subs->approve($id, ['key' => 'tst-tpl-c2', 'importCatalogs' => true, 'profile' => 'mock', 'connection' => 0, 'delivery' => 'plain', 'recipientIds' => []], 'tst-admin', $this->clock);
    }

    public function testApproveFailsWithoutCatalogsAndEncryptedWithoutRecipient(): void
    {
        $subs = new TemplateSubmissions($this->pdo, $this->clock);
        $id = $subs->submit($this->parse($this->tpl('d')), 'tst-oid-1');
        foreach ([['importCatalogs' => false, 'delivery' => 'plain'], ['importCatalogs' => true, 'delivery' => 'encrypted']] as $o) {
            try {
                $subs->approve($id, $o + ['key' => 'tst-tpl-d', 'profile' => 'mock', 'connection' => 0, 'recipientIds' => []], 'tst-admin', $this->clock);
                $this->fail('muss scheitern');
            } catch (\InvalidArgumentException) {
                $this->assertNull((new ConfigService($this->pdo, $this->clock))->workload('tst-tpl-d'), 'nichts angelegt');
                $this->assertNull((new CatalogRepository($this->pdo, $this->clock))->get('tst-tpl-cat-d'), 'kein Catalog angelegt');
            }
        }
        $subs->reject($id, 'tst-admin', 'nein');
        $this->assertSame('rejected', $subs->get($id)['status']);
    }
}
