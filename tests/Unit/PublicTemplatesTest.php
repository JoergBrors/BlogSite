<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\Catalog\CatalogRepository;
use BlogSite\Catalog\CatalogSchema;
use BlogSite\Connect\ComponentTemplate;
use BlogSite\Connect\LlmKit;
use BlogSite\Connect\PublicTemplates;
use BlogSite\Connect\TemplateSubmissions;
use BlogSite\Db;
use BlogSite\Env;
use PHPUnit\Framework\TestCase;

/** ADR-RESEARCH-008: öffentliche Vorlagen, Hilfe-Paket, anonyme Einreichung. */
final class PublicTemplatesTest extends TestCase
{
    private \Closure $clock;

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        $this->clock = static fn() => new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    private function pdo(): \PDO
    {
        try {
            $p = Db::pdo();
            $p->query('SELECT is_public, kind FROM component_submissions LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank mit Migration 044.');
        }
        $p->exec("DELETE FROM component_submissions WHERE template_id LIKE 'tst-pub%'");
        $p->exec("DELETE FROM catalogs WHERE catalog_key LIKE 'tst-pub%'");
        return $p;
    }

    private function kit(): PublicTemplates
    {
        return new PublicTemplates(dirname(__DIR__, 2), str_repeat('k', 40));
    }

    /** @return array<string,mixed> */
    private function catalog(string $id): array
    {
        $c = LlmKit::exampleCatalog();
        $c['id'] = $id;
        return $c;
    }

    public function testKitFilesAreValidExamplesAndZipIsReadable(): void
    {
        $files = LlmKit::files();
        foreach (['README.md', '01-recherche-vorlage.md', '02-catalog-schema.md', '03-lookup-quellen.md', '04-prompt-fuer-llm.md', '05-pruefliste-und-fehler.md', 'vorlagen/recherche-vorlage-leer.json', 'beispiele/catalog-mit-lookup.json'] as $f) {
            $this->assertArrayHasKey($f, $files, $f);
        }
        $this->assertSame('', ComponentTemplate::parse($files['beispiele/recherche-vorlage-vollstaendig.json']) ? '' : 'x');
        $this->assertNotEmpty(CatalogSchema::validate(json_decode($files['beispiele/catalog-mit-lookup.json'], true)));
        $this->assertNotEmpty(CatalogSchema::validate(json_decode($files['vorlagen/catalog-leer.json'], true)));
        ComponentTemplate::parse($files['vorlagen/recherche-vorlage-leer.json']);
        json_decode($files['schema/component-template.schema.json'], true, 32, JSON_THROW_ON_ERROR);
        // docs/ gehört nicht ins Release-Paket (tools/build-release.sh): die Schema-Datei muss unter src/ liegen
        $this->assertFileExists(dirname(__DIR__, 2) . '/src/schemas/component-template.schema.json');
        $zip = LlmKit::zip($files);
        $this->assertSame('PK', substr($zip, 0, 2));
        if (class_exists(\ZipArchive::class)) {
            $tmp = tempnam(sys_get_temp_dir(), 'kit');
            file_put_contents($tmp, $zip);
            $z = new \ZipArchive();
            $this->assertTrue($z->open($tmp) === true);
            $this->assertSame(count($files), $z->numFiles);
            $this->assertSame($files['README.md'], $z->getFromName('README.md'));
            $z->close();
            unlink($tmp);
        }
    }

    public function testExportRoundtripKeepsLookupAttrReferencesAndLinkPolicy(): void
    {
        $cat = CatalogSchema::validate($this->catalog('tst-pub-rt'));
        $lookup = array_values(array_filter($cat['sources'], static fn($s) => isset($s['lookup'])));
        $this->assertNotEmpty($lookup);
        $out = ComponentTemplate::export('tst-pub-rt', ['name' => 'X', 'task' => 't', 'instructions' => 'i'], [$cat]);
        $back = ComponentTemplate::parse((string) json_encode($out));
        $cat2 = $back['catalogs'][0];
        $this->assertSame($lookup[0]['lookup'], array_values(array_filter($cat2['sources'], static fn($s) => isset($s['lookup'])))[0]['lookup']);
        $this->assertSame($cat['linkPolicy'] ?? null, $cat2['linkPolicy'] ?? null);
        $this->assertSame(json_encode(array_column($cat['sources'], 'rules')), json_encode(array_column($cat2['sources'], 'rules')));
        $this->assertStringContainsString('lookup', json_encode(ComponentTemplate::help()));
    }

    public function testTokenNeedsDelayIsSignedAndExpires(): void
    {
        $k = $this->kit();
        $now = 1_800_000_000;
        $t = $k->token($now);
        $this->assertFalse($k->tokenOk($t, $now + 1), 'zu schnell');
        $this->assertTrue($k->tokenOk($t, $now + 10));
        $this->assertFalse($k->tokenOk($t, $now + 9000), 'abgelaufen');
        $this->assertFalse($k->tokenOk(str_replace('.', '.0', $t), $now + 10));
        $this->assertFalse((new PublicTemplates('/', str_repeat('x', 40)))->tokenOk($t, $now + 10), 'fremdes Geheimnis');
    }

    public function testValidateRejectsBadInput(): void
    {
        foreach (['', 'kein json', '{"id":"x"}', (string) json_encode(['kind' => ComponentTemplate::KIND, 'schemaVersion' => 1])] as $raw) {
            try {
                PublicTemplates::validate($raw);
                $this->fail('muss abgelehnt werden: ' . $raw);
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $bad = $this->catalog('tst-pub-bad');
        $bad['sources'][0]['url'] = 'http://example.org/feed';
        $this->expectException(\InvalidArgumentException::class);
        PublicTemplates::validate((string) json_encode($bad));
    }

    public function testAnonymousCatalogSubmissionGoesToQueueAndNeverActivates(): void
    {
        $pdo = $this->pdo();
        $subs = new TemplateSubmissions($pdo, $this->clock);
        $k = $this->kit();
        $t = $k->token(time() - 10);
        $id = $k->submit($subs, (string) json_encode($this->catalog('tst-pub-a')), $t, '', 'visitor1');
        try {
            $row = $subs->get($id);
            $this->assertSame('pending', $row['status']);
            $this->assertSame('catalog', $row['kind']);
            $this->assertStringStartsWith('anon-', $row['submitted_by']);
            $this->assertNull((new CatalogRepository($pdo, $this->clock))->get('tst-pub-a'), 'nichts wird angelegt');
            $this->assertSame([], array_filter($subs->publicList(), static fn($r) => $r['template_id'] === 'tst-pub-a'), 'nicht öffentlich');
            $this->assertNull($subs->publicGet($id));
            // Honeypot und schlechtes Token
            foreach ([[$t, 'bot'], ['0.abc', '']] as [$tok, $hp]) {
                try {
                    $k->submit($subs, (string) json_encode($this->catalog('tst-pub-b')), $tok, $hp, 'visitor1');
                    $this->fail('abgelehnt');
                } catch (\InvalidArgumentException) {
                    $this->addToAssertionCount(1);
                }
            }
            // Freigabe legt Catalog an (deaktiviert), Veröffentlichung nur per Opt-in
            $subs->approve($id, ['key' => '', 'importCatalogs' => true, 'profile' => '', 'connection' => 0, 'delivery' => 'plain', 'recipientIds' => []], 'tst-admin', $this->clock);
            $cat = (new CatalogRepository($pdo, $this->clock))->get('tst-pub-a');
            $this->assertNotNull($cat);
            $this->assertFalse((bool) $cat['enabled']);
            foreach ($cat['definition']['sources'] as $s) {
                $this->assertFalse($s['enabled']);
            }
            $this->assertNull($subs->publicGet($id), 'freigegeben ist noch nicht öffentlich');
            $subs->setPublic($id, true);
            $this->assertNotNull($subs->publicGet($id));
            $subs->setPublic($id, false);
            $this->assertNull($subs->publicGet($id));
        } finally {
            $pdo->exec("DELETE FROM component_submissions WHERE template_id LIKE 'tst-pub%'");
            $pdo->exec("DELETE FROM catalogs WHERE catalog_key LIKE 'tst-pub%'");
        }
    }

    public function testPerVisitorLimit(): void
    {
        $pdo = $this->pdo();
        $subs = new TemplateSubmissions($pdo, $this->clock);
        $k = $this->kit();
        try {
            for ($i = 0; $i < TemplateSubmissions::MAX_PENDING_PER_VISITOR; $i++) {
                $k->submit($subs, (string) json_encode($this->catalog('tst-pub-l' . $i)), $k->token(time() - 10), '', 'visitor2');
            }
            $this->expectException(\InvalidArgumentException::class);
            $k->submit($subs, (string) json_encode($this->catalog('tst-pub-l9')), $k->token(time() - 10), '', 'visitor2');
        } finally {
            $pdo->exec("DELETE FROM component_submissions WHERE template_id LIKE 'tst-pub%'");
        }
    }

    public function testBundledCatalogsListedAndLookupByIdIsSafe(): void
    {
        $k = $this->kit();
        $this->assertNotEmpty($k->bundled());
        $this->assertNotNull($k->bundledJson('blogsite.security-radar'));
        $this->assertNull($k->bundledJson('../config/.env'));
        $this->assertNull($k->bundledJson('nicht-vorhanden'));
    }
}
