<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\{Db, Env};
use BlogSite\Auth\{Authorization as A, Identity};
use BlogSite\Editorial\{DraftRejected, DraftRepository, Frontmatter, Manifest, Publishing, Workflow, WorkflowDenied};
use PDO;
use PHPUnit\Framework\TestCase;

final class PublishingTest extends TestCase
{
    private ?PDO $pdo = null;
    private Publishing $pub;
    private DraftRepository $repo;
    private string $slug;
    private Identity $author;
    private Identity $reviewer;
    private Identity $publisher;

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $this->pdo = Db::pdo();
            $this->pdo->query('SELECT manifest_hash FROM drafts LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank mit Schema (Migration 003) verfügbar.');
        }
        $this->pub = new Publishing($this->pdo, new Workflow());
        $this->repo = new DraftRepository($this->pdo);
        $this->slug = 'test-pub-' . bin2hex(random_bytes(4));
        $this->author = new Identity('t', 'test-a-' . bin2hex(random_bytes(4)), 'A', [A::AUTHOR]);
        $this->reviewer = new Identity('t', 'test-r-' . bin2hex(random_bytes(4)), 'R', [A::REVIEWER]);
        $this->publisher = new Identity('t', 'test-p-' . bin2hex(random_bytes(4)), 'P', [A::PUBLISHER]);
    }

    protected function tearDown(): void
    {
        $this->pdo?->prepare("DELETE FROM articles WHERE slug LIKE 'test-pub-%'")->execute();
        $this->pdo?->prepare("DELETE FROM drafts WHERE author_oid LIKE 'test-%'")->execute();
    }

    private function package(string $body = "Text **fett**\n"): string
    {
        return "---\ntitle: \"Testartikel\"\nslug: {$this->slug}\narea: recherche\nsummary: \"Kurz\"\ntopics:\n  - \"Test\"\nsources:\n  - \"Quelle | https://example.com/a\"\nai_generated: true\n---\n" . $body;
    }

    private function draft(): string
    {
        return $this->repo->save($this->author->oid, null, "age-encryption.org/v1\n" . str_repeat('A', 50))['id'];
    }

    private function approved(?string $pkg = null): array
    {
        $pkg ??= $this->package();
        $id = $this->draft();
        $h = Manifest::hash($pkg);
        $this->pub->submit($this->author, $id, $h);
        $this->pub->approve($this->reviewer, $id, $h);
        return [$id, $pkg];
    }

    public function testHappyPathPublishesRenderedSafeArticle(): void
    {
        [$id, $pkg] = $this->approved($this->package("Hallo <script>alert(1)</script> [x](javascript:alert(1))\n"));
        $r = $this->pub->publish($this->publisher, $id, $pkg);
        $this->assertSame($this->slug, $r['slug']);
        $a = $this->pdo->query("SELECT * FROM articles WHERE slug = " . $this->pdo->quote($this->slug))->fetch();
        $this->assertSame('published', $a['status']);
        $this->assertSame('research', $a['kind']);
        $this->assertSame(1, (int) $a['ai_assisted']);
        $this->assertStringNotContainsString('<script', $a['body_html']);
        $this->assertStringNotContainsString('javascript:', $a['body_html']);
        $v = $this->pdo->query('SELECT * FROM article_versions WHERE article_id = ' . (int) $a['id'])->fetchAll();
        $this->assertCount(1, $v);
        $this->assertSame(Manifest::hash($pkg), $v[0]['approved_hash']);
        $this->assertSame($this->reviewer->oid, $v[0]['approved_by']);
        $this->assertSame($this->publisher->oid, $v[0]['published_by']);
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM article_sources WHERE article_id = ' . (int) $a['id'])->fetchColumn());
    }

    public function testSameSlugInOtherLanguageIsAllowedAndLanguageIsStored(): void
    {
        [$id1, $pkg1] = $this->approved(str_replace("area: recherche\n", "area: recherche\nlang: de\ntranslation: test-pub-grp\n", $this->package()));
        $this->pub->publish($this->publisher, $id1, $pkg1);
        [$id2, $pkg2] = $this->approved(str_replace("area: recherche\n", "area: recherche\nlang: en\ntranslation: test-pub-grp\n", $this->package()));
        $this->pub->publish($this->publisher, $id2, $pkg2);
        $rows = $this->pdo->query("SELECT lang, translation_group FROM articles WHERE slug = " . $this->pdo->quote($this->slug) . " ORDER BY lang")->fetchAll();
        $this->assertSame([['lang' => 'de', 'translation_group' => 'test-pub-grp'], ['lang' => 'en', 'translation_group' => 'test-pub-grp']], $rows);
        [$id3, $pkg3] = $this->approved($this->package());
        $this->expectException(DraftRejected::class); // dieselbe Sprache (de) und derselbe Slug von einem anderen Artikel
        $this->pub->publish($this->publisher, $id3, $pkg3);
    }

    public function testFourEyesAuthorCannotApproveOwnDraft(): void
    {
        $both = new Identity('t', $this->author->oid, 'A', [A::AUTHOR, A::REVIEWER]);
        $id = $this->draft();
        $h = Manifest::hash($this->package());
        $this->pub->submit($both, $id, $h);
        $this->expectException(WorkflowDenied::class);
        $this->pub->approve($both, $id, $h);
    }

    public function testApprovalWithWrongHashIsDenied(): void
    {
        $id = $this->draft();
        $this->pub->submit($this->author, $id, Manifest::hash($this->package()));
        $this->expectException(WorkflowDenied::class);
        $this->pub->approve($this->reviewer, $id, Manifest::hash($this->package('anderer Text')));
    }

    public function testPublishWithChangedPackageIsDenied(): void
    {
        [$id, $pkg] = $this->approved();
        try {
            $this->pub->publish($this->publisher, $id, $pkg . "\nNachträglich ergänzt\n");
            $this->fail('geänderte Fassung darf nicht veröffentlicht werden');
        } catch (WorkflowDenied) {
            $this->addToAssertionCount(1);
        }
        $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM articles WHERE slug = " . $this->pdo->quote($this->slug))->fetchColumn());
    }

    public function testPublishRequiresApprovalAndRole(): void
    {
        $id = $this->draft();
        try {
            $this->pub->publish($this->publisher, $id, $this->package());
            $this->fail('ungeprüft');
        } catch (WorkflowDenied) {
            $this->addToAssertionCount(1);
        }
        [$id2, $pkg] = $this->approved();
        foreach ([$this->reviewer, $this->author, new Identity('t', 'test-ag', 'Agent', [A::AGENT, A::PUBLISHER])] as $who) {
            try {
                $this->pub->publish($who, $id2, $pkg);
                $this->fail('ohne Publisher-Rolle bzw. als Agent');
            } catch (WorkflowDenied) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testWithdrawInvalidatesApproval(): void
    {
        [$id, $pkg] = $this->approved();
        $this->pub->withdraw($this->author, $id);
        $this->assertNull($this->pdo->query("SELECT approved_hash FROM drafts WHERE id = " . $this->pdo->quote($id))->fetchColumn());
        $this->expectException(WorkflowDenied::class);
        $this->pub->publish($this->publisher, $id, $pkg);
    }

    public function testRejectReturnsToDraftAndOnlyOwnerSubmitsAndWithdraws(): void
    {
        $id = $this->draft();
        $h = Manifest::hash($this->package());
        $other = new Identity('t', 'test-x-' . bin2hex(random_bytes(3)), 'X', [A::AUTHOR]);
        try {
            $this->pub->submit($other, $id, $h);
            $this->fail('fremder Autor');
        } catch (DraftRejected) {
            $this->addToAssertionCount(1);
        }
        $this->pub->submit($this->author, $id, $h);
        $this->pub->reject($this->reviewer, $id);
        $this->assertSame('DRAFT', $this->pdo->query("SELECT status FROM drafts WHERE id = " . $this->pdo->quote($id))->fetchColumn());
        $this->expectException(WorkflowDenied::class);
        $this->pub->approve($this->reviewer, $id, $h); // nicht mehr im Review
    }

    public function testReviewQueueAndCiphertextAccess(): void
    {
        $id = $this->draft();
        $this->assertNull($this->pub->reviewCiphertext($this->reviewer, $id), 'nicht eingereicht');
        $this->pub->submit($this->author, $id, Manifest::hash($this->package()));
        $this->assertNotNull($this->pub->reviewCiphertext($this->reviewer, $id));
        $this->assertNull($this->pub->reviewCiphertext($this->publisher, $id), 'ohne Reviewer-Rolle');
        $selfReviewer = new Identity('t', $this->author->oid, 'A', [A::AUTHOR, A::REVIEWER]);
        $this->assertNull($this->pub->reviewCiphertext($selfReviewer, $id), 'nicht der eigene Entwurf');
        $this->assertContains($id, array_column($this->pub->reviewQueue($this->reviewer), 'id'));
        $this->assertNotContains($id, array_column($this->pub->reviewQueue($selfReviewer), 'id'));
    }

    public function testSlugClashAndNewVersionRepublish(): void
    {
        [$id, $pkg] = $this->approved();
        $this->pub->publish($this->publisher, $id, $pkg);
        [$id2, $pkg2] = $this->approved();
        try {
            $this->pub->publish($this->publisher, $id2, $pkg2); // gleicher Slug, anderer Entwurf
            $this->fail('Slug-Konflikt');
        } catch (DraftRejected) {
            $this->addToAssertionCount(1);
        }
        // neue Fassung desselben Entwurfs
        $this->pub->newVersion($this->author, $id);
        $this->repo->save($this->author->oid, $id, "age-encryption.org/v1\n" . str_repeat('B', 50));
        $pkgV2 = $this->package("Zweite Fassung\n");
        $h = Manifest::hash($pkgV2);
        $this->pub->submit($this->author, $id, $h);
        $this->pub->approve($this->reviewer, $id, $h);
        $this->pub->publish($this->publisher, $id, $pkgV2);
        $a = $this->pdo->query("SELECT id, body_md FROM articles WHERE slug = " . $this->pdo->quote($this->slug))->fetch();
        $this->assertStringContainsString('Zweite Fassung', $a['body_md']);
        $cur = $this->pdo->query('SELECT COUNT(*) FROM article_versions WHERE is_current = 1 AND article_id = ' . (int) $a['id'])->fetchColumn();
        $this->assertSame(1, (int) $cur);
        $this->assertSame(2, (int) $this->pdo->query('SELECT COUNT(*) FROM article_versions WHERE article_id = ' . (int) $a['id'])->fetchColumn());
        $this->pub->archive($this->publisher, $id);
        $this->assertSame('archived', $this->pdo->query('SELECT status FROM articles WHERE id = ' . (int) $a['id'])->fetchColumn());
    }

    public function testOlderPublicVersionCanBeRestoredWithoutNewApproval(): void
    {
        [$id, $pkg] = $this->approved();
        $this->pub->publish($this->publisher, $id, $pkg);
        $this->pub->newVersion($this->author, $id);
        $this->repo->save($this->author->oid, $id, "age-encryption.org/v1\n" . str_repeat('B', 50));
        $pkgV2 = $this->package("Zweite Fassung\n");
        $h = Manifest::hash($pkgV2);
        $this->pub->submit($this->author, $id, $h);
        $this->pub->approve($this->reviewer, $id, $h);
        $this->pub->publish($this->publisher, $id, $pkgV2);
        $aid = (int) $this->pdo->query('SELECT id FROM articles WHERE slug = ' . $this->pdo->quote($this->slug))->fetchColumn();
        $this->assertStringContainsString('Zweite Fassung', $this->pdo->query("SELECT body_html FROM articles WHERE id = {$aid}")->fetchColumn());
        $vers = $this->pdo->query("SELECT version_no FROM article_versions WHERE article_id = {$aid} ORDER BY id")->fetchAll(\PDO::FETCH_COLUMN);
        $newNo = $this->pub->restoreVersion($this->publisher, $aid, (int) $vers[0]);
        $this->assertSame(3, $newNo, 'Wiederherstellung legt eine neue Version an');
        $this->assertSame(1, (int) $this->pdo->query("SELECT restored_from FROM article_versions WHERE article_id = {$aid} AND version_no = {$newNo}")->fetchColumn());
        $this->assertSame(3, (int) $this->pdo->query("SELECT COUNT(*) FROM article_versions WHERE article_id = {$aid}")->fetchColumn(), 'frühere Versionen bleiben unverändert erhalten');
        $body = $this->pdo->query("SELECT body_html FROM articles WHERE id = {$aid}")->fetchColumn();
        $this->assertStringContainsString('<strong>fett</strong>', $body);
        $this->assertStringNotContainsString('Zweite Fassung', $body);
        $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM article_versions WHERE article_id = {$aid} AND is_current = 1")->fetchColumn());
        $this->assertSame('published', $this->pdo->query("SELECT status FROM articles WHERE id = {$aid}")->fetchColumn());
        try { $this->pub->restoreVersion($this->publisher, $aid, (int) $vers[0]); $this->fail('bereits aktuell'); } catch (DraftRejected) { $this->addToAssertionCount(1); }
        try { $this->pub->restoreVersion($this->publisher, $aid, 999); $this->fail('unbekannt'); } catch (DraftRejected) { $this->addToAssertionCount(1); }
        foreach ([$this->author, $this->reviewer, new Identity('t', 'test-ag', 'Ag', [A::AGENT])] as $who) {
            try { $this->pub->restoreVersion($who, $aid, (int) $vers[1]); $this->fail('Rolle'); } catch (WorkflowDenied) { $this->addToAssertionCount(1); }
        }
        // Nach einer Wiederherstellung darf die nächste Veröffentlichung nicht an der Versionsnummer des Entwurfs kollidieren
        $this->pub->newVersion($this->author, $id);
        $this->repo->save($this->author->oid, $id, "age-encryption.org/v1\n" . str_repeat('C', 50));
        $pkgV4 = $this->package("Vierte Fassung\n");
        $h4 = Manifest::hash($pkgV4);
        $this->pub->submit($this->author, $id, $h4);
        $this->pub->approve($this->reviewer, $id, $h4);
        $this->pub->publish($this->publisher, $id, $pkgV4);
        $this->assertSame(4, (int) $this->pdo->query("SELECT MAX(version_no) FROM article_versions WHERE article_id = {$aid}")->fetchColumn());
        $this->pub->archive($this->publisher, $id);
        try { $this->pub->restoreVersion($this->publisher, $aid, (int) $vers[1]); $this->fail('archiviert'); } catch (DraftRejected) { $this->addToAssertionCount(1); }
    }

    public function testArticleCanBeArchivedAndReactivatedByPublisherOnly(): void
    {
        [$id, $pkg] = $this->approved();
        $this->pub->publish($this->publisher, $id, $pkg);
        $aid = (int) $this->pdo->query('SELECT id FROM articles WHERE slug = ' . $this->pdo->quote($this->slug))->fetchColumn();
        try { $this->pub->setArticleArchived($this->reviewer, $aid, true); $this->fail('Rolle'); } catch (WorkflowDenied) { $this->addToAssertionCount(1); }
        $this->pub->setArticleArchived($this->publisher, $aid, true);
        $this->assertSame('archived', $this->pdo->query("SELECT status FROM articles WHERE id = {$aid}")->fetchColumn());
        $row = $this->pdo->query("SELECT raw_bytes, gz_bytes FROM archive_items WHERE kind = 'article' AND ref = '{$aid}'")->fetch();
        $this->assertNotFalse($row, 'gzip-Archivpaket angelegt');
        $this->assertSame('', $this->pdo->query("SELECT body_md FROM article_versions WHERE article_id = {$aid} AND is_current = 1")->fetchColumn(), 'Text liegt nur noch im Archiv');
        $this->assertStringContainsString('fett', (string) (new \BlogSite\Editorial\Versions($this->pdo))->get($aid, 1)['body_md'], 'Versionsansicht liest aus dem Archiv');
        try { $this->pub->setArticleArchived($this->publisher, $aid, true); $this->fail('doppelt'); } catch (DraftRejected) { $this->addToAssertionCount(1); }
        $this->pub->setArticleArchived($this->publisher, $aid, false);
        $this->assertStringContainsString('fett', (string) $this->pdo->query("SELECT body_md FROM article_versions WHERE article_id = {$aid} AND is_current = 1")->fetchColumn(), 'Text wiederhergestellt');
        $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM archive_items WHERE ref = '{$aid}'")->fetchColumn());
        $this->assertSame('published', $this->pdo->query("SELECT status FROM articles WHERE id = {$aid}")->fetchColumn());
    }

    public function testManifestIsLineEndingStableAndMatchesAuthorAppVector(): void
    {
        $this->assertSame(Manifest::hash("a\r\nb\r\n\r\n"), Manifest::hash("a\nb"));
        $this->assertSame(Manifest::hash("\xEF\xBB\xBFa\n"), Manifest::hash("a\n"));
        $this->assertNotSame(Manifest::hash("a\n"), Manifest::hash("a \n"));
        // Gemeinsamer Vektor mit author-app/test/core.test.js
        $this->assertSame('f950375066d74787f31cbd8f9f91c71819357cad243fb9d4a0d9ef4fa76709e0', Manifest::hash("Hallo Welt\r\n"));
        $this->assertSame(hash('sha256', "Hallo Welt\n"), Manifest::hash("Hallo Welt"));
    }

    public function testFrontmatterValidation(): void
    {
        foreach (['', "---\ntitle: x\nkein ende", "---\ntitle: \"x\"\nslug: Bad Slug\n---\n", "---\ntitle: \"x\"\nslug: ok\nsources:\n  - \"Quelle | http://unsicher.example\"\n---\n"] as $bad) {
            try {
                Frontmatter::validatePublic(Frontmatter::parse($bad)['meta']);
                $this->fail('muss abgelehnt werden: ' . $bad);
            } catch (DraftRejected) {
                $this->addToAssertionCount(1);
            }
        }
    }

    private function bundleFor(string $png, string $bodyAfter = ''): array
    {
        $it = MediaTest::item($png);
        $md = $this->package("Text\n\n![Ein Testbild]({$it['path']})\n" . $bodyAfter);
        $bundle = MediaTest::bundle($md, [$it]);
        $hash = Manifest::hashWithMedia($md, [['path' => $it['path'], 'sha256' => $it['sha256'], 'alt' => $it['alt'], 'caption' => $it['caption'], 'creator' => $it['creator'], 'license' => $it['license'], 'source' => $it['source']]]);
        return [$bundle, $hash, $it];
    }

    public function testPublishWithMediaStoresServesAndBindsApproval(): void
    {
        $png = MediaTest::png();
        [$bundle, $hash, $it] = $this->bundleFor($png);
        $id = $this->draft();
        $this->pub->submit($this->author, $id, $hash);
        $this->pub->approve($this->reviewer, $id, $hash);
        // Austausch eines Bildes bei gleichem Text: Hash weicht ab
        [$other] = $this->bundleFor(MediaTest::png(9, 9, 3));
        try {
            $this->pub->publish($this->publisher, $id, $other);
            $this->fail('anderes Bild');
        } catch (WorkflowDenied) {
            $this->addToAssertionCount(1);
        }
        // Metadaten geändert (Lizenz) bei gleichem Bild und Text
        $tampered = json_decode($bundle, true);
        $tampered['media'][0]['license'] = 'Alle Rechte vorbehalten';
        try {
            $this->pub->publish($this->publisher, $id, json_encode($tampered));
            $this->fail('Lizenz geändert');
        } catch (WorkflowDenied) {
            $this->addToAssertionCount(1);
        }
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM media WHERE sha256 = ' . $this->pdo->quote($it['sha256']))->fetchColumn());
        $this->pub->publish($this->publisher, $id, $bundle);
        $row = $this->pdo->query('SELECT m.*, a.body_html FROM media m JOIN articles a ON a.id = m.article_id WHERE m.sha256 = ' . $this->pdo->quote($it['sha256']))->fetch();
        $this->assertSame('image/png', $row['mime']);
        $this->assertSame($png, $row['data']);
        $this->assertSame(1, (int) $row['is_current']);
        $this->assertStringContainsString('<img src="/media/' . $it['sha256'] . '.png"', $row['body_html']);
        $this->assertStringContainsString('Erika Muster', $row['body_html']);
        // neue Fassung ohne Bild: Bild ist nicht mehr aktuell
        $this->pub->newVersion($this->author, $id);
        $this->repo->save($this->author->oid, $id, "age-encryption.org/v1\n" . str_repeat('C', 50));
        $pkg2 = $this->package("Ohne Bild\n");
        $this->pub->submit($this->author, $id, Manifest::hash($pkg2));
        $this->pub->approve($this->reviewer, $id, Manifest::hash($pkg2));
        $this->pub->publish($this->publisher, $id, $pkg2);
        $this->assertSame(0, (int) $this->pdo->query('SELECT is_current FROM media WHERE sha256 = ' . $this->pdo->quote($it['sha256']))->fetchColumn());
    }

    public function testPlainPackageWithImageIsRejected(): void
    {
        $pkg = $this->package("![x](https://evil.example/t.png)\n");
        $id = $this->draft();
        $this->pub->submit($this->author, $id, Manifest::hash($pkg));
        $this->pub->approve($this->reviewer, $id, Manifest::hash($pkg));
        $this->expectException(DraftRejected::class);
        $this->pub->publish($this->publisher, $id, $pkg);
    }
}
