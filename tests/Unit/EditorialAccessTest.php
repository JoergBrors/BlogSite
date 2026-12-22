<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\Auth\{Authorization as A, Identity};
use BlogSite\Editorial\{Access, DraftRejected, DraftRepository, Publishing, Workflow, WorkflowDenied};
use BlogSite\{Db, Env};
use PHPUnit\Framework\TestCase;

/** Redaktioneller Zugriff (ADR-IAM-015): Administrator/Reviewer überall, sonst nur Eigenes und Zugewiesenes. */
final class EditorialAccessTest extends TestCase
{
    private \PDO $pdo;
    private Access $acc;
    private DraftRepository $repo;
    private Publishing $pub;
    private Identity $owner;
    private Identity $other;
    private Identity $reviewerG;
    private Identity $adminG;

    private const MD = "---\ntitle: Zugriff Test\nslug: test-ac-zugriff\nlang: de\nkind: article\nsummary: Kurz\ntopics: [Test]\n---\n\nEin ausreichend langer Absatz fuer den Test.\n";

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $this->pdo = Db::pdo();
            $this->pdo->query('SELECT 1 FROM editorial_assignments LIMIT 1');
            $this->pdo->query('SELECT editor_oids FROM drafts LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank mit Migration 032.');
        }
        $this->acc = new Access($this->pdo);
        $this->repo = new DraftRepository($this->pdo);
        $this->pub = new Publishing($this->pdo, new Workflow());
        $this->owner = new Identity('t', 'test-ac-owner', 'O', [A::AUTHOR]);
        $this->other = new Identity('t', 'test-ac-other', 'X', [A::EDITOR]);
        $this->reviewerG = new Identity('t', 'test-ac-rev', 'R', [A::REVIEWER]);
        $this->adminG = new Identity('t', 'test-ac-adm', 'A', [A::ADMIN]);
        $this->clean();
        $st = $this->pdo->prepare('INSERT INTO known_users (oid, roles, first_seen, last_login) VALUES (?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP())');
        $st->execute(['test-ac-other', 'BlogSite.Editor']);
        $st->execute(['test-ac-user', 'BlogSite.User']);
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $this->clean();
        }
    }

    private function clean(): void
    {
        $this->pdo->exec("DELETE FROM editorial_assignments WHERE granted_by LIKE 'test-ac-%' OR user_oid LIKE 'test-ac-%'");
        $this->pdo->exec("DELETE FROM drafts WHERE author_oid LIKE 'test-ac-%'");
        $this->pdo->exec("DELETE FROM known_users WHERE oid LIKE 'test-ac-%'");
    }

    private function draft(): string
    {
        return $this->repo->savePlain($this->owner->oid, null, self::MD)['id'];
    }

    public function testOnlyOwnerOrOversightSeeAndEditForeignDrafts(): void
    {
        $id = $this->draft();
        $d = $this->repo->findAny($id);
        $this->assertTrue($this->acc->canEditDraft($this->owner, $d));
        $this->assertFalse($this->acc->canEditDraft($this->other, $d), 'Redakteur ohne Zuweisung: kein Zugriff');
        $this->assertTrue($this->acc->canEditDraft($this->reviewerG, $d));
        $this->assertTrue($this->acc->canEditDraft($this->adminG, $d));
        $this->assertFalse($this->acc->canEditDraft(new Identity('t', 'test-ac-agent', 'G', [A::AGENT, A::ADMIN]), $d), 'Agent nie');
    }

    public function testOwnerAssignsAndRulesApply(): void
    {
        $id = $this->draft();
        $this->acc->assign($this->owner, 'draft', $id, 'test-ac-other', 'edit');
        $this->assertTrue($this->acc->canEditDraft($this->other, $this->repo->findAny($id)));
        $this->assertCount(1, $this->acc->list('draft', $id));
        $this->assertCount(1, $this->acc->assignedDrafts('test-ac-other'));
        try {
            $this->acc->assign($this->other, 'draft', $id, 'test-ac-user', 'review');
            $this->fail('Nur Besitzer oder Aufsicht verwalten');
        } catch (WorkflowDenied) {
            $this->addToAssertionCount(1);
        }
        try {
            $this->acc->assign($this->owner, 'draft', $id, 'test-ac-user', 'edit');
            $this->fail('Rolle User passt nicht');
        } catch (DraftRejected) {
            $this->addToAssertionCount(1);
        }
        $this->acc->assign($this->adminG, 'draft', $id, 'test-ac-other', 'review'); // Aufsicht darf ebenfalls zuweisen
        $this->acc->unassign($this->owner, 'draft', $id, 'test-ac-other', 'edit');
        $this->assertFalse($this->acc->canEditDraft($this->other, $this->repo->findAny($id)));
    }

    public function testAssignedReviewerApprovesButFormerEditorNever(): void
    {
        $id = $this->draft();
        $this->pub->submit($this->owner, $id, '');
        $this->assertSame([], $this->pub->reviewQueue($this->other), 'ohne Zuweisung nichts in der Prüfliste');
        $this->assertNull($this->pub->reviewPlain($this->other, $id));
        $this->acc->assign($this->owner, 'draft', $id, 'test-ac-other', 'review');
        $this->assertSame([$id], array_column($this->pub->reviewQueue($this->other), 'id'));
        $view = $this->pub->reviewPlain($this->other, $id);
        $this->assertNotNull($view);
        $this->pub->approve($this->other, $id, $view['manifest_hash']); // Zuweisung ersetzt das globale Prüfrecht
        $this->assertSame('APPROVED', $this->pdo->query("SELECT status FROM drafts WHERE id = '$id'")->fetchColumn());
    }

    public function testReviewerWhoEditedCannotApproveThatVersion(): void
    {
        $id = $this->draft();
        $r = $this->repo->editPlainAs($id, $this->reviewerG->oid, str_replace('Ein ausreichend', 'Ein ueberarbeiteter, ausreichend', self::MD));
        $this->assertSame(2, $r['version']);
        $this->pub->submit($this->owner, $id, '');
        $view = $this->pub->reviewPlain($this->adminG, $id);
        $this->expectException(WorkflowDenied::class); // Reviewer hat mitbearbeitet
        $this->pub->approve($this->reviewerG, $id, $view['manifest_hash']);
    }

    public function testAdminReviewsEverythingAndPublisherStaysExclusive(): void
    {
        $id = $this->draft();
        $this->pub->submit($this->owner, $id, '');
        $this->assertContains($id, array_column($this->pub->reviewQueue($this->adminG), 'id'));
        $view = $this->pub->reviewPlain($this->adminG, $id);
        $this->pub->approve($this->adminG, $id, $view['manifest_hash']);
        try {
            $this->pub->publishStored($this->adminG, $id);
            $this->fail('Administrator veröffentlicht nie');
        } catch (WorkflowDenied) {
            $this->addToAssertionCount(1);
        }
    }

    public function testEditorCannotEditForeignDraftsViaRepositoryRulesAndArticleOwnership(): void
    {
        $this->pdo->exec("DELETE FROM articles WHERE slug = 'test-ac-art'");
        $this->pdo->exec("INSERT INTO articles (slug, lang, kind, title, summary, category, body_md, body_html, body_text, checked_at, published_at, status, is_test_data, owner_oid) VALUES ('test-ac-art','de','blog','T','S','x','b','<p>b</p>','b',UTC_DATE(),UTC_TIMESTAMP(),'published',1,'test-ac-owner')");
        $aid = (int) $this->pdo->lastInsertId();
        try {
            $this->assertTrue($this->acc->canEditArticle($this->owner, $aid));
            $this->assertFalse($this->acc->canEditArticle($this->other, $aid));
            $this->assertTrue($this->acc->canEditArticle($this->adminG, $aid));
            $this->acc->assign($this->owner, 'article', (string) $aid, 'test-ac-other', 'edit');
            $this->assertTrue($this->acc->canEditArticle($this->other, $aid));
        } finally {
            $this->pdo->exec("DELETE FROM articles WHERE slug = 'test-ac-art'");
        }
    }

    public function testSinglePersonSettingLetsAuthorReviewOwnDraftButNeverPublishWithoutRole(): void
    {
        $id = $this->draft();
        $solo = new Publishing($this->pdo, new Workflow(true));
        $author = new Identity('t', 'test-ac-owner', 'O', [A::AUTHOR, A::REVIEWER]);
        $solo->submit($author, $id, '');
        $this->assertContains($id, array_column($solo->reviewQueue($author), 'id'), 'eigener Entwurf erscheint bei ausgeschaltetem Vier-Augen-Prinzip');
        $view = $solo->reviewPlain($author, $id);
        $this->assertNotNull($view);
        $solo->approve($author, $id, $view['manifest_hash']);
        $this->assertSame('APPROVED', $this->pdo->query("SELECT status FROM drafts WHERE id = '$id'")->fetchColumn());
        $this->expectException(WorkflowDenied::class);
        $solo->publishStored($author, $id); // Veröffentlichen bleibt dem Publisher vorbehalten
    }
}
