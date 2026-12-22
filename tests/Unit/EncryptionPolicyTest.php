<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\Auth\{Authorization as A, Identity};
use BlogSite\Editorial\{DraftRejected, DraftRepository, EncryptionPolicy, Publishing, Workflow, WorkflowDenied};
use BlogSite\{Db, Env};
use PHPUnit\Framework\TestCase;

/** Globale Verschlüsselungsrichtlinie und Klartext-Entwürfe (ADR-CONNECT-015). */
final class EncryptionPolicyTest extends TestCase
{
    private \PDO $pdo;
    private EncryptionPolicy $policy;
    private array $backup = [];

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $this->pdo = Db::pdo();
            $this->pdo->query('SELECT body_plain FROM drafts LIMIT 1');
            $this->pdo->query('SELECT 1 FROM app_settings LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank mit Migration 031.');
        }
        $this->backup = $this->pdo->query("SELECT k, v FROM app_settings WHERE k LIKE 'encryption.%'")->fetchAll(\PDO::FETCH_KEY_PAIR);
        $this->pdo->exec("DELETE FROM app_settings WHERE k LIKE 'encryption.%'");
        $this->policy = new EncryptionPolicy($this->pdo);
        $this->pdo->exec("DELETE FROM drafts WHERE author_oid LIKE 'test-ep-%'");
        $this->pdo->exec("DELETE FROM articles WHERE slug LIKE 'test-ep-%'");
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $this->pdo->exec("DELETE FROM drafts WHERE author_oid LIKE 'test-ep-%'");
            $this->pdo->exec("DELETE FROM articles WHERE slug LIKE 'test-ep-%'");
            $this->pdo->exec("DELETE FROM app_settings WHERE k LIKE 'encryption.%'");
            $st = $this->pdo->prepare('INSERT INTO app_settings (k, v) VALUES (?,?)');
            foreach ($this->backup as $k => $v) {
                $st->execute([$k, $v]);
            }
        }
    }

    private const MD = "---\ntitle: Test Klartext\nslug: test-ep-klartext\nlang: de\nkind: article\nsummary: Kurz\ntopics: [Test]\n---\n\nHallo Welt, ein ausreichend langer Absatz.\n";

    public function testDefaultsAreEncrypted(): void
    {
        $this->assertFalse($this->policy->globalOff());
        foreach (array_keys(EncryptionPolicy::METHODS) as $m) {
            $this->assertSame('encrypted', $this->policy->mode($m));
        }
        $this->assertFalse($this->policy->mcpPlain(false));
        $this->assertTrue($this->policy->mcpPlain(true), 'Gruppeneinstellung bleibt der Standard für MCP');
    }

    public function testGlobalSwitchAndPerMethodOverride(): void
    {
        $this->policy->save(['global' => 'off', 'm' => ['review' => 'encrypted', 'publish' => 'off']], 'test-ep-admin');
        $this->assertTrue($this->policy->globalOff());
        $this->assertSame('plain', $this->policy->mode('draft_upload'));
        $this->assertSame('encrypted', $this->policy->mode('review'));
        $this->assertTrue($this->policy->isOff('publish'));
        $this->assertTrue($this->policy->mcpPlain(false), 'globaler Schalter macht MCP-Ergebnisse zu Klartext');
        $this->policy->save(['global' => 'off', 'm' => ['mcp_results' => 'encrypted']], 'test-ep-admin');
        $this->assertFalse($this->policy->mcpPlain(true), 'ausdrücklich verschlüsselt schlägt Gruppe und globalen Schalter');
        $this->policy->save(['global' => 'on', 'm' => ['draft_upload' => 'bogus']], 'test-ep-admin');
        $this->assertSame('inherit', $this->policy->setting('draft_upload'), 'unbekannte Werte werden verworfen');
        $this->assertFalse($this->policy->globalOff());
    }

    public function testPlainDraftFullWorkflow(): void
    {
        $repo = new DraftRepository($this->pdo);
        $pub = new Publishing($this->pdo, new Workflow());
        $author = new Identity('t', 'test-ep-author', 'A', [A::EDITOR]);
        $reviewer = new Identity('t', 'test-ep-rev', 'R', [A::REVIEWER]);
        $publisher = new Identity('t', 'test-ep-pub', 'P', [A::PUBLISHER]);

        $r = $repo->savePlain($author->oid, null, self::MD);
        $this->assertTrue($r['created']);
        $hash = Publishing::packageHash(self::MD);
        $pub->submit($author, $r['id'], ''); // Klartext: Server berechnet die Prüfsumme
        $q = $pub->reviewQueue($reviewer);
        $this->assertSame(1, (int) $q[0]['is_plain']);
        $this->assertNull($pub->reviewCiphertext($reviewer, $r['id']), 'kein Chiffrat für Klartext-Entwürfe');
        $view = $pub->reviewPlain($reviewer, $r['id']);
        $this->assertStringContainsString('Hallo Welt', $view['text']);
        $this->assertSame($hash, $view['manifest_hash']);
        $this->assertNull($pub->reviewPlain($author, $r['id']), 'eigene Entwürfe nicht prüfbar');
        $pub->approve($reviewer, $r['id'], $view['manifest_hash']);
        $res = $pub->publishStored($publisher, $r['id']);
        $this->assertSame('test-ep-klartext', $res['slug']);
        $this->assertSame('published', $this->pdo->query("SELECT status FROM articles WHERE slug = 'test-ep-klartext'")->fetchColumn());
    }

    public function testApprovalWithWrongHashAndEncryptedDraftRules(): void
    {
        $repo = new DraftRepository($this->pdo);
        $pub = new Publishing($this->pdo, new Workflow());
        $author = new Identity('t', 'test-ep-author', 'A', [A::EDITOR]);
        $reviewer = new Identity('t', 'test-ep-rev', 'R', [A::REVIEWER]);
        $r = $repo->savePlain($author->oid, null, self::MD);
        $pub->submit($author, $r['id'], '');
        $this->expectException(WorkflowDenied::class);
        $pub->approve($reviewer, $r['id'], str_repeat('a', 64));
    }

    public function testPlainSaveRejectsBadInputAndEncryptedSaveResetsPlain(): void
    {
        $repo = new DraftRepository($this->pdo);
        try {
            $repo->savePlain('test-ep-author', null, "kein frontmatter\n");
            $this->fail('Frontmatter fehlt');
        } catch (DraftRejected) {
            $this->addToAssertionCount(1);
        }
        $r = $repo->savePlain('test-ep-author', null, self::MD);
        $age = "age-encryption.org/v1\n" . str_repeat('x', 80);
        $repo->save('test-ep-author', $r['id'], $age);
        $row = $repo->find($r['id'], 'test-ep-author');
        $this->assertSame(0, (int) $row['is_plain']);
        $this->assertNull($row['body_plain']);
    }
}
