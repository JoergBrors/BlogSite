<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\Agents\ReviewTasks;
use BlogSite\Auth\{Authorization as A, Identity};
use BlogSite\Azure\AzureConnections;
use BlogSite\Editorial\{DraftRejected, DraftRepository, PlainReview, Publishing, Workflow, WorkflowDenied};
use BlogSite\Mcp\Jobs;
use BlogSite\{Db, Env, View};
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/AgentSeed.php';

/** Review und Freigabe von KI-Texten (ADR-CONNECT-014): Vorschlagswerte, Rechte, Veröffentlichung, Überarbeitung, Rollback. */
final class PlainReviewTest extends TestCase
{
    private \PDO $pdo;
    private \Closure $now;
    private Jobs $jobs;
    private ReviewTasks $tasks;
    private PlainReview $review;
    private int $group;
    private Identity $editor;
    private Identity $publisher;

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $this->pdo = Db::pdo();
            $this->pdo->query('SELECT is_plain FROM agent_results LIMIT 1');
            $this->pdo->query('SELECT 1 FROM mcp_jobs LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank mit Migration 030.');
        }
        $this->now = fn() => new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $this->jobs = new Jobs($this->pdo, $this->now);
        $this->tasks = new ReviewTasks($this->pdo, new DraftRepository($this->pdo), $this->now);
        $this->review = new PlainReview($this->pdo, new Publishing($this->pdo, new Workflow()), $this->tasks);
        $this->editor = new Identity('t', 'test-pr-ed', 'E', [A::EDITOR]);
        $this->publisher = new Identity('t', 'test-pr-pub', 'P', [A::PUBLISHER]);
        $this->clean();
        $az = new AzureConnections($this->pdo, $this->now);
        $a = $az->save('tst-pr-az', 'd085818d-dc3f-4c0c-8b3d-970ad5477bf6', '', '', 'blogqueue01', '');
        $this->group = $az->saveGroup('tst-pr-grp', '', $a, 'pr-a');
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $this->clean();
        }
    }

    private function clean(): void
    {
        $this->pdo->exec("DELETE FROM articles WHERE slug LIKE 'test-pr-%' OR slug LIKE 'tst-pr-%'");
        $this->pdo->exec("DELETE FROM agents WHERE agent_key LIKE 'test-pr-%'");
        $this->pdo->exec("DELETE FROM workloads WHERE workload_key LIKE 'tst-pr-%'");
        $this->pdo->exec("DELETE FROM processing_groups WHERE name LIKE 'tst-pr-%'");
        $this->pdo->exec("DELETE FROM azure_connections WHERE name LIKE 'tst-pr-%'");
    }

    public function testResearchSlugFollowsComponentSettingsDespiteRuntimePrefix(): void
    {
        $cfg = new \BlogSite\Connect\ConfigService($this->pdo, $this->now);
        $def = ['name' => 'R', 'task' => 'Aufgabe', 'instructions' => 'Anweisung', 'provider' => 'mock', 'review' => true, 'component' => 'research', 'catalogs' => ['blogsite.security-radar'], 'schedule' => ['kind' => 'manual'], 'research' => ['articleMode' => 'update', 'asResearch' => true]];
        $cfg->saveWorkload('tst-pr-radar', 'custom', 'R', $def, 'admin');
        // Der Agent-Schlüssel trägt das Präfix der Verbindung (c<id>-<Komponente>).
        $d = $this->review->defaults(['plain_text' => "# Cyber Security Radar – 2026-12-27\n\nEin ausreichend langer Absatz für die Zusammenfassung des Berichts.\n", 'agent_key' => 'c3994-tst-pr-radar', 'job_op' => null, 'mcp_job_id' => null]);
        $this->assertSame('tst-pr-radar', $d['slug']);
        $this->assertSame('recherche', $d['area']);
    }

    /** @return int Aufgaben-ID eines offenen Klartext-Ergebnisses */
    private function task(string $op, array $payload, string $text): int
    {
        $job = $this->jobs->register($this->group, $op, $payload, 'komp', null, 'admin');
        $seed = AgentSeed::result($this->pdo, 'test-pr-agent', $text);
        $this->pdo->prepare('UPDATE agent_results SET is_plain = 1 WHERE id = ?')->execute([$seed['result']]);
        $this->pdo->prepare('UPDATE review_tasks SET mcp_job_id = ? WHERE id = ?')->execute([$job['id'], $seed['task']]);
        return $seed['task'];
    }

    private const TEXT = "# Ein Titel aus der KI\n\nDies ist der erste, ausreichend lange Absatz des Artikels über etwas Wichtiges.\n\n## Abschnitt\n\nMehr Text.\n";

    public function testJobLifecycleLinksPublishedArticleAndSurvivesWithdrawal(): void
    {
        $id = $this->task('article.draft.request', ['topic' => 'X'], self::TEXT);
        $jobId = (string) $this->pdo->query("SELECT mcp_job_id FROM review_tasks WHERE id = $id")->fetchColumn();
        $this->pdo->prepare("UPDATE mcp_jobs SET state = 'done' WHERE id = ?")->execute([$jobId]);
        $lc = $this->jobs->lifecycle($this->jobs->get($jobId), $jobId);
        self::assertSame(['done', 'draft_ready', 'not_published', 'pending', null], [$lc['processingStatus'], $lc['reviewStatus'], $lc['publicationStatus'], $lc['publicAvailability'], $lc['article']]);
        $this->review->publish($this->publisher, $id, ['title' => 'Verknüpft', 'slug' => 'test-pr-link', 'lang' => 'de', 'summary' => 'Kurz']);
        $lc = $this->jobs->lifecycle($this->jobs->get($jobId), $jobId);
        self::assertSame(['approved', 'published', 'verified'], [$lc['reviewStatus'], $lc['publicationStatus'], $lc['publicAvailability']]);
        self::assertSame(['test-pr-link', 1, false], [$lc['article']['slug'], $lc['article']['publishedVersion'], $lc['article']['superseded']]);
        self::assertStringEndsWith('/test-pr-link', $lc['article']['publicUrl']);
        $this->pdo->exec("UPDATE articles SET status = 'archived' WHERE slug = 'test-pr-link'");
        $lc = $this->jobs->lifecycle($this->jobs->get($jobId), $jobId);
        self::assertSame(['withdrawn', 'unavailable'], [$lc['publicationStatus'], $lc['publicAvailability']]);
        $this->pdo->exec("DELETE FROM mcp_jobs WHERE id = '$jobId'"); // Auftrag bereinigt: Verknüpfung bleibt
        self::assertSame('admin', $this->jobs->publicationOwner($jobId));
        self::assertSame('withdrawn', $this->jobs->lifecycle(null, $jobId)['publicationStatus']);
        $this->pdo->exec("DELETE FROM mcp_job_publications WHERE job_id = '$jobId'");
    }

    public function testRejectedResultIsNeverPublicAndNewerJobSupersedesOlder(): void
    {
        $id = $this->task('article.draft.request', ['topic' => 'X'], self::TEXT);
        $jobId = (string) $this->pdo->query("SELECT mcp_job_id FROM review_tasks WHERE id = $id")->fetchColumn();
        $this->pdo->exec("UPDATE review_tasks SET state = 'dismissed', dismiss_code = 'abgelehnt' WHERE id = $id");
        $lc = $this->jobs->lifecycle($this->jobs->get($jobId), $jobId);
        self::assertSame(['rejected', 'not_published', 'unavailable'], [$lc['reviewStatus'], $lc['publicationStatus'], $lc['publicAvailability']]);

        $a = $this->task('article.draft.request', ['topic' => 'A'], self::TEXT);
        $ja = (string) $this->pdo->query("SELECT mcp_job_id FROM review_tasks WHERE id = $a")->fetchColumn();
        $this->review->publish($this->publisher, $a, ['title' => 'Eins', 'slug' => 'test-pr-sup', 'lang' => 'de', 'summary' => 'k']);
        $b = $this->task('article.revise.request', ['slug' => 'test-pr-sup', 'kind' => 'article', 'language' => 'de', 'instruction' => 'kürzen'], self::TEXT);
        $jb = (string) $this->pdo->query("SELECT mcp_job_id FROM review_tasks WHERE id = $b")->fetchColumn();
        $this->review->publish($this->publisher, $b, ['title' => 'Eins', 'slug' => 'test-pr-sup', 'lang' => 'de', 'summary' => 'k']);
        self::assertTrue($this->jobs->lifecycle($this->jobs->get($ja), $ja)['article']['superseded']);
        self::assertFalse($this->jobs->lifecycle($this->jobs->get($jb), $jb)['article']['superseded']);
        $this->pdo->exec("DELETE FROM mcp_job_publications WHERE job_id IN ('$ja', '$jb')");
    }

    public function testIdempotencyConflictOnDifferentPayload(): void
    {
        $r1 = $this->jobs->register($this->group, 'article.draft.request', ['topic' => 'A'], 'komp', 'tst-pr-idem-key1', 'admin');
        $same = $this->jobs->register($this->group, 'article.draft.request', ['topic' => 'A'], 'komp', 'tst-pr-idem-key1', 'admin');
        self::assertSame([$r1['id'], false], [$same['id'], $same['created']]);
        try {
            $this->jobs->register($this->group, 'article.draft.request', ['topic' => 'B'], 'komp', 'tst-pr-idem-key1', 'admin');
            self::fail('Konflikt erwartet');
        } catch (\BlogSite\Mcp\McpError $e) {
            self::assertSame('idempotency_conflict', $e->errorCode);
        }
    }

    public function testDefaultsAreDerivedFromTextAndJob(): void
    {
        $t = $this->tasks->find($this->editor, $this->task('article.draft.request', ['topic' => 'X'], self::TEXT));
        $d = $this->review->defaults($t);
        self::assertSame('Ein Titel aus der KI', $d['title']);
        self::assertSame('ein-titel-aus-der-ki', $d['slug']);
        self::assertSame('de', $d['lang']);
        self::assertStringStartsWith('Dies ist der erste', $d['summary']);
        self::assertStringNotContainsString('# Ein Titel', $d['body']);
        self::assertFalse($d['revise']);
    }

    public function testResearchResultWithoutMcpJobIsReviewableAndPublishedAsAi(): void
    {
        $text = "---\ntitle: \"Security Radar Woche 52\"\narea: recherche\nai_generated: true\n---\n# Security Radar\n\nDies ist ein ausreichend langer Absatz über die Sicherheitslage der Woche mit Belegen.\n";
        $seed = AgentSeed::result($this->pdo, 'test-pr-research', $text);
        $this->pdo->prepare('UPDATE agent_results SET is_plain = 1 WHERE id = ?')->execute([$seed['result']]);
        $t = $this->tasks->find($this->editor, $seed['task']);
        self::assertTrue(PlainReview::isResearch($t));
        self::assertTrue(PlainReview::reviewable($t));
        $r = $this->review->publish($this->publisher, $seed['task'], ['title' => 'Security Radar Woche 52', 'slug' => 'test-pr-research', 'lang' => 'de', 'summary' => 'Wochenüberblick']);
        self::assertSame('test-pr-research', $r['slug']);
        self::assertSame(1, (int) $this->pdo->query("SELECT ai_assisted FROM articles WHERE slug = 'test-pr-research'")->fetchColumn());
    }

    public function testOnlyPublisherPublishesAndTaskStaysOpenOtherwise(): void
    {
        $id = $this->task('article.draft.request', ['topic' => 'X'], self::TEXT);
        try {
            $this->review->publish($this->editor, $id, ['title' => 'T', 'slug' => 'test-pr-a', 'lang' => 'de', 'summary' => 's']);
            self::fail('Editor darf nicht veröffentlichen');
        } catch (WorkflowDenied) {
            self::assertSame('open', $this->pdo->query("SELECT state FROM review_tasks WHERE id = $id")->fetchColumn());
        }
        $r = $this->review->publish($this->publisher, $id, ['title' => 'Mein Titel', 'slug' => 'test-pr-a', 'lang' => 'de', 'summary' => 'Kurz', 'new_topic' => 'KI-Test', 'sources' => 'Quelle | https://example.org/q']);
        self::assertSame(['test-pr-a', 1], [$r['slug'], $r['version']]);
        $a = $this->pdo->query("SELECT status, ai_assisted, title FROM articles WHERE slug = 'test-pr-a'")->fetch();
        self::assertSame(['published', 1, 'Mein Titel'], [$a['status'], (int) $a['ai_assisted'], $a['title']]);
        self::assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM article_sources s JOIN articles a ON a.id = s.article_id WHERE a.slug = 'test-pr-a'")->fetchColumn());
        $row = $this->pdo->query("SELECT state, dismiss_code FROM review_tasks WHERE id = $id")->fetch();
        self::assertSame(['dismissed', 'veroeffentlicht'], [$row['state'], $row['dismiss_code']]);
        $this->expectException(DraftRejected::class); // zweites Mal: nicht mehr offen
        $this->review->publish($this->publisher, $id, ['title' => 'T', 'slug' => 'test-pr-a2', 'lang' => 'de']);
    }

    public function testEditedBodyIsPublishedInsteadOfAiText(): void
    {
        $id = $this->task('article.draft.request', ['topic' => 'X'], self::TEXT);
        $this->review->publish($this->publisher, $id, ['title' => 'Bearbeitet', 'slug' => 'test-pr-edit', 'lang' => 'de', 'summary' => 'Kurz', 'body' => "## Neu\n\nVom Redakteur im Editor überarbeitet.\n"]);
        $body = (string) $this->pdo->query("SELECT body_md FROM articles WHERE slug = 'test-pr-edit'")->fetchColumn();
        self::assertStringContainsString('Vom Redakteur im Editor', $body);
    }

    public function testAiTextBecomesEditablePlainDraftOnlyWithPolicy(): void
    {
        $id = $this->task('article.draft.request', ['topic' => 'Tinte'], self::TEXT);
        $this->pdo->exec("DELETE FROM app_settings WHERE k LIKE 'enctest.%'");
        try {
            $this->review->toDraft($this->editor, $id);
            self::fail('Standard: Übernahme von Klartext-Ergebnissen gesperrt');
        } catch (DraftRejected) {
            $this->addToAssertionCount(1);
        }
        (new \BlogSite\Editorial\EncryptionPolicy($this->pdo))->save(['global' => 'on', 'm' => ['result_import' => 'plain']], 'test-pr-ed');
        try {
            $draft = $this->review->toDraft($this->editor, $id);
            $row = (new DraftRepository($this->pdo))->find($draft, 'test-pr-ed');
            self::assertSame(1, (int) $row['is_plain']);
            $f = \BlogSite\Editorial\ArticleForm::fromMarkdown((string) $row['body_plain']);
            self::assertTrue($f['ai']);
            self::assertNotSame('', $f['title']);
            self::assertSame('adopted', $this->pdo->query("SELECT state FROM review_tasks WHERE id = $id")->fetchColumn());
        } finally {
            $this->pdo->exec("DELETE FROM app_settings WHERE k LIKE 'enctest.%'");
            $this->pdo->exec("DELETE FROM drafts WHERE author_oid = 'test-pr-ed'");
        }
    }

    public function testSlugClashKeepsTaskOpenAndReviseCreatesNewVersion(): void
    {
        $first = $this->task('article.draft.request', ['topic' => 'X'], self::TEXT);
        $this->review->publish($this->publisher, $first, ['title' => 'Erster', 'slug' => 'test-pr-b', 'lang' => 'de', 'summary' => 's']);
        $dup = $this->task('article.draft.request', ['topic' => 'Y'], self::TEXT);
        try {
            $this->review->publish($this->publisher, $dup, ['title' => 'Zweiter', 'slug' => 'test-pr-b', 'lang' => 'de', 'summary' => 's']);
            self::fail('Slug-Kollision erwartet');
        } catch (DraftRejected) {
            self::assertSame('open', $this->pdo->query("SELECT state FROM review_tasks WHERE id = $dup")->fetchColumn(), 'bei Fehler wieder offen');
        }
        $rev = $this->task('article.revise.request', ['slug' => 'test-pr-b', 'language' => 'de', 'instruction' => 'kürzer'], "Dies ist die überarbeitete Fassung des Artikels, deutlich länger als vierzig Zeichen.\n");
        $d = $this->review->defaults($this->tasks->find($this->editor, $rev));
        self::assertTrue($d['revise']);
        self::assertNotNull($d['existing']);
        $r = $this->review->publish($this->publisher, $rev, ['title' => 'Erster (neu)', 'slug' => 'ignoriert', 'lang' => 'en', 'summary' => 'neu']);
        self::assertSame(['test-pr-b', 2], [$r['slug'], $r['version']], 'Slug und Sprache bleiben, neue Version');
        self::assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM article_versions v JOIN articles a ON a.id = v.article_id WHERE a.slug = 'test-pr-b' AND v.is_current = 1 AND v.version_no = 2")->fetchColumn());
        self::assertSame('Erster (neu)', $this->pdo->query("SELECT title FROM articles WHERE slug = 'test-pr-b'")->fetchColumn());
    }

    public function testSlugClashCanBeOverwrittenOnlyWithConfirmationAndKeepsHistory(): void
    {
        $first = $this->task('article.draft.request', ['topic' => 'X'], self::TEXT);
        $this->review->publish($this->publisher, $first, ['title' => 'Alt', 'slug' => 'test-pr-ow', 'lang' => 'de', 'summary' => 's']);
        $dup = $this->task('article.draft.request', ['topic' => 'Y'], self::TEXT);
        $in = ['title' => 'Neu', 'slug' => 'test-pr-ow', 'lang' => 'de', 'summary' => 's2'];
        self::assertSame('published', $this->review->clash('test-pr-ow', 'de')['status']);
        try {
            $this->review->publish($this->publisher, $dup, $in);
            self::fail('ohne Bestätigung abgelehnt');
        } catch (DraftRejected $e) {
            self::assertStringContainsString('Alt', $e->getMessage());
            self::assertSame('open', $this->pdo->query("SELECT state FROM review_tasks WHERE id = $dup")->fetchColumn());
        }
        $r = $this->review->publish($this->publisher, $dup, $in + ['overwrite' => '1']);
        self::assertSame(['test-pr-ow', 2, true], [$r['slug'], $r['version'], $r['overwrote']]);
        self::assertSame('Neu', $this->pdo->query("SELECT title FROM articles WHERE slug = 'test-pr-ow'")->fetchColumn());
        self::assertSame(2, (int) $this->pdo->query("SELECT COUNT(*) FROM article_versions v JOIN articles a ON a.id = v.article_id WHERE a.slug = 'test-pr-ow'")->fetchColumn(), 'frühere Version bleibt');
        self::assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM articles WHERE slug = 'test-pr-ow'")->fetchColumn());
    }

    public function testOverwriteAcrossAreasNeedsSecondConfirmation(): void
    {
        $first = $this->task('article.draft.request', ['topic' => 'X'], self::TEXT);
        $this->review->publish($this->publisher, $first, ['title' => 'Alt', 'slug' => 'test-pr-ak', 'lang' => 'de', 'summary' => 's', 'area' => 'blog']);
        $dup = $this->task('article.draft.request', ['topic' => 'Y'], self::TEXT);
        $in = ['title' => 'Neu', 'slug' => 'test-pr-ak', 'lang' => 'de', 'summary' => 's2', 'area' => 'outside', 'overwrite' => '1'];
        try {
            $this->review->publish($this->publisher, $dup, $in);
            self::fail('Bereichswechsel braucht zweite Bestätigung');
        } catch (DraftRejected $e) {
            self::assertStringContainsString('Bereich', $e->getMessage());
        }
        $r = $this->review->publish($this->publisher, $dup, $in + ['overwrite_kind' => '1']);
        self::assertSame(2, $r['version']);
        self::assertSame('outside', $this->pdo->query("SELECT kind FROM articles WHERE slug = 'test-pr-ak'")->fetchColumn());
    }

    public function testUpdateComponentReactivatesArchivedArticleWithSameSlug(): void
    {
        $cfg = new \BlogSite\Connect\ConfigService($this->pdo, $this->now);
        $def = ['name' => 'R', 'task' => 'Aufgabe', 'instructions' => 'Anweisung', 'provider' => 'mock', 'review' => true, 'component' => 'research', 'catalogs' => ['blogsite.security-radar'], 'schedule' => ['kind' => 'manual'], 'research' => ['articleMode' => 'update', 'slugTemplate' => '{komponente}']];
        try {
            $cfg->saveWorkload('tst-pr-upd', 'custom', 'R', $def, 'admin');
        } catch (\Throwable $e) {
            self::markTestSkipped('Komponentenprofil nicht speicherbar: ' . $e->getMessage());
        }
        $first = $this->task('article.draft.request', ['topic' => 'X'], self::TEXT);
        $this->review->publish($this->publisher, $first, ['title' => 'Alt', 'slug' => 'tst-pr-upd', 'lang' => 'de', 'summary' => 's']);
        $this->pdo->exec("UPDATE articles SET status = 'archived' WHERE slug = 'tst-pr-upd'");
        $seed = AgentSeed::result($this->pdo, 'test-pr-agent', "# Radar\n\nEin ausreichend langer Absatz für die Zusammenfassung des Berichts im Update.\n");
        $this->pdo->prepare('UPDATE agent_results SET is_plain = 1 WHERE id = ?')->execute([$seed['result']]);
        $this->pdo->exec("UPDATE agents SET local_key = 'tst-pr-upd' WHERE agent_key = 'test-pr-agent'");
        $job = $seed['task'];
        $t = $this->tasks->find($this->editor, $job);
        $d = $this->review->defaults($t);
        self::assertTrue($d['revise'] && $d['reactivate'], 'archivierter Artikel wird zur Aktualisierung vorgeschlagen');
        $r = $this->review->publish($this->publisher, $job, ['title' => 'Radar', 'summary' => 's', 'lang' => 'de']);
        self::assertSame(2, $r['version']);
        self::assertSame('published', $this->pdo->query("SELECT status FROM articles WHERE slug = 'tst-pr-upd'")->fetchColumn());
    }

    public function testReviewTaskIsNotPublishableAndPagesRender(): void
    {
        $id = $this->task('article.review.request', ['slug' => 'x', 'focus' => 'all'], "1. Stelle A: Problem.\n");
        try {
            $this->review->publish($this->publisher, $id, ['title' => 'T', 'slug' => 'test-pr-c', 'lang' => 'de']);
            self::fail('Review-Texte sind nie veröffentlichbar');
        } catch (DraftRejected) {
            self::assertTrue(true);
        }
        set_error_handler(static function (int $no, string $msg): bool {
            throw new \ErrorException($msg, 0, $no);
        });
        try {
            $draft = $this->task('article.draft.request', ['topic' => 'X'], self::TEXT);
            foreach ([$draft, $id] as $tid) {
                $t = $this->tasks->find($this->publisher, $tid);
                $html = View::render('freigabe-ansicht', ['identity' => $this->publisher, 'csrf' => 'x', 'message' => null, 'ok' => true, 'task' => $t, 'd' => $this->review->defaults($t), 'topics' => ['A'], 'canPublish' => true]);
                self::assertStringContainsString('KI-Text prüfen', $html);
            }
            self::assertStringContainsString('Veröffentlichen', View::render('freigabe-ansicht', ['identity' => $this->publisher, 'csrf' => 'x', 'message' => null, 'ok' => true, 'task' => $this->tasks->find($this->publisher, $draft), 'd' => $this->review->defaults($this->tasks->find($this->publisher, $draft)), 'topics' => [], 'canPublish' => true]));
            $list = View::render('freigabe-liste', ['identity' => $this->publisher, 'csrf' => 'x', 'message' => null, 'ok' => true, 'items' => $this->tasks->list($this->publisher, 60)]);
            self::assertStringContainsString('Zu prüfen', $list);
        } finally {
            restore_error_handler();
        }
        foreach (['veroeffentlichen', 'zurueckweisen', 'abgearbeitet'] as $v) {
            self::assertTrue(\BlogSite\ProtectedRoutes::allowsPost('/workspace/freigabe/12/' . $v), $v);
        }
    }

    public function testRightsAreEditorReviewerPublisherButNotAdminOrUser(): void
    {
        $id = $this->task('article.draft.request', ['topic' => 'X'], self::TEXT);
        foreach ([[A::PUBLISHER], [A::REVIEWER], [A::EDITOR], [A::ADMIN]] as $roles) { // Administrator: redaktionelle Aufsicht (ADR-IAM-015)
            $who = new Identity('t', 'test-pr-x', 'X', $roles);
            self::assertNotNull($this->tasks->find($who, $id), implode(',', $roles));
        }
        foreach ([[A::USER], [A::AGENT, A::PUBLISHER]] as $roles) {
            try {
                $this->tasks->find(new Identity('t', 'test-pr-x', 'X', $roles), $id);
                self::fail('Zugriff darf nicht möglich sein: ' . implode(',', $roles));
            } catch (WorkflowDenied) {
                self::assertTrue(true);
            }
        }
        $reviewer = new Identity('t', 'test-pr-rv', 'R', [A::REVIEWER]);
        $this->expectException(WorkflowDenied::class); // Reviewer sehen, veröffentlichen aber nicht
        $this->review->publish($reviewer, $id, ['title' => 'T', 'slug' => 'test-pr-r', 'lang' => 'de']);
    }

    public function testMockTextIsNeverPublished(): void
    {
        $mock = "---\ntitle: \"Entwurf: local md\"\narea: recherche\nai_generated: true\n---\n# local md\n\nSynthetischer Entwurf (Testadapter, Versuch 1). Er enthält keine echten Recherchen.\n";
        $id = $this->task('article.draft.request', ['topic' => 'local md'], $mock);
        self::assertTrue($this->review->defaults($this->tasks->find($this->publisher, $id))['mock']);
        try {
            $this->review->publish($this->publisher, $id, ['title' => 'T', 'slug' => 'test-pr-mock', 'lang' => 'de', 'summary' => 's']);
            self::fail('Testadapter-Text darf nicht veröffentlicht werden');
        } catch (DraftRejected $e) {
            self::assertStringContainsString('Testadapter', $e->getMessage());
        }
        self::assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM articles WHERE slug = 'test-pr-mock'")->fetchColumn());
        self::assertSame('open', $this->pdo->query("SELECT state FROM review_tasks WHERE id = $id")->fetchColumn());
        $t = $this->tasks->find($this->publisher, $id);
        $html = View::render('freigabe-ansicht', ['identity' => $this->publisher, 'csrf' => 'x', 'message' => null, 'ok' => true, 'task' => $t, 'd' => $this->review->defaults($t), 'topics' => [], 'canPublish' => true]);
        self::assertStringContainsString('Platzhaltertext vom Testadapter', $html);
        self::assertStringNotContainsString('>Veröffentlichen</button>', $html);
    }

    public function testMockTextCanBePutIntoReviewRejectedOrArchived(): void
    {
        $mock = "---\ntitle: \"Entwurf: local md\"\narea: blog\nai_generated: true\n---\n# local md\n\nSynthetischer Entwurf (Testadapter, Versuch 1). Er enthält keine echten Recherchen.\n";
        $id = $this->task('article.draft.request', ['topic' => 'local md'], $mock);
        (new \BlogSite\Editorial\EncryptionPolicy($this->pdo))->save(['global' => 'on', 'm' => ['result_import' => 'plain']], 'test-pr-ed');
        $draft = $this->review->toReview($this->editor, $id);
        self::assertSame('IN_REVIEW', $this->pdo->query("SELECT status FROM drafts WHERE id = '$draft'")->fetchColumn());
        $b = $this->task('article.draft.request', ['topic' => 'b'], self::TEXT);
        $this->tasks->dismiss($this->publisher, $b, 'archiviert');
        self::assertSame('archiviert', $this->pdo->query("SELECT dismiss_code FROM review_tasks WHERE id = $b")->fetchColumn());
        $c = $this->task('article.draft.request', ['topic' => 'c'], self::TEXT);
        $this->tasks->dismiss($this->publisher, $c, 'unbrauchbar');
        $t = $this->tasks->find($this->publisher, $this->task('article.draft.request', ['topic' => 'd'], $mock));
        $html = View::render('freigabe-ansicht', ['identity' => $this->publisher, 'csrf' => 'x', 'message' => null, 'ok' => true, 'task' => $t, 'd' => $this->review->defaults($t), 'topics' => [], 'canPublish' => true, 'draftOk' => true]);
        foreach (['In Prüfung geben', 'Ablehnen', 'Archivieren'] as $label) {
            self::assertStringContainsString($label, $html);
        }
    }

    public function testDocumentedMarkdownFormatIsAcceptedAndPublishable(): void
    {
        $md = "---\ntitle: \"Beispiel: Format\"\nslug: test-pr-format\nlang: en\nsummary: \"Kurzfassung des Beispiels.\"\ntopics:\n  - \"Format\"\n  - \"KI\"\nsources:\n  - \"Quelle eins | https://example.org/eins\"\n---\n# Beispiel: Format\n\nEin Absatz mit **Fett**, einem [Link](https://example.org) und mehr Text.\n\n## Abschnitt\n\n- Punkt\n- Punkt\n\n| A | B |\n|---|---|\n| 1 | 2 |\n";
        $t = $this->tasks->find($this->publisher, $this->task('article.draft.request', ['topic' => 'Format'], $md));
        $d = $this->review->defaults($t);
        self::assertSame(['Beispiel: Format', 'test-pr-format', 'en', 'Kurzfassung des Beispiels.', ['Format', 'KI'], ['Quelle eins | https://example.org/eins']], [$d['title'], $d['slug'], $d['lang'], $d['summary'], $d['topics'], $d['sources']]);
        $r = $this->review->publish($this->publisher, (int) $t['id'], ['title' => $d['title'], 'slug' => $d['slug'], 'lang' => $d['lang'], 'summary' => $d['summary'], 'topics' => $d['topics'], 'sources' => implode("\n", $d['sources'])]);
        self::assertSame('test-pr-format', $r['slug']);
        self::assertStringContainsString('GENAUES FORMAT', \BlogSite\Mcp\McpServer::MD_FORMAT);
        foreach (['article_create_draft', 'article_request_revision'] as $tool) {
            self::assertStringContainsString('GENAUES FORMAT', \BlogSite\Mcp\McpServer::catalog()[$tool][0], $tool);
        }
    }
}
