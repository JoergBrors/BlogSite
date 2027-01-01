<?php
declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\Catalog\{CatalogRepository, EngineeringActivator, EngineeringStore};
use BlogSite\{Db, Env, View};
use PHPUnit\Framework\TestCase;

/** ADR-CATALOG-030, AP8: Freigabe, atomare Aktivierung, Rollback bei Fehlschlag, Wiederherstellung, Hash-Bindung, Blocker. Nur synthetische Daten (tst-eng-*). */
final class EngineeringActivatorTest extends TestCase
{
    private \PDO $pdo;
    private \DateTimeImmutable $t;
    private EngineeringStore $s;
    private EngineeringActivator $a;
    private CatalogRepository $repo;
    private const OWNER = 'tst-eng-a';

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $this->pdo = Db::pdo();
            $this->pdo->query('SELECT 1 FROM eng_runs LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank mit Migration 064.');
        }
        $this->t = new \DateTimeImmutable('2026-12-31 10:00:00', new \DateTimeZone('UTC'));
        $this->s = new EngineeringStore($this->pdo, fn() => $this->t);
        $this->a = new EngineeringActivator($this->pdo, fn() => $this->t);
        $this->repo = new CatalogRepository($this->pdo, fn() => $this->t);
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
        foreach ($this->pdo->query("SELECT id FROM eng_runs WHERE owner LIKE 'tst-eng-%'")->fetchAll(\PDO::FETCH_COLUMN) as $id) {
            $this->pdo->exec("DELETE a FROM eng_approvals a JOIN eng_drafts d ON d.id = a.draft_id WHERE d.run_id = '$id'");
            $this->pdo->exec("DELETE r FROM eng_reports r JOIN eng_drafts d ON d.id = r.draft_id WHERE d.run_id = '$id'");
            $this->pdo->exec("DELETE FROM eng_drafts WHERE run_id = '$id'");
            $this->pdo->exec("DELETE FROM eng_steps WHERE run_id = '$id'");
        }
        $this->pdo->exec("DELETE FROM eng_runs WHERE owner LIKE 'tst-eng-%'");
        $this->pdo->exec("DELETE a FROM catalog_activity a JOIN catalogs c ON c.id = a.catalog_id WHERE c.catalog_key LIKE 'tst-eng-%'");
        $this->pdo->exec("DELETE FROM catalogs WHERE catalog_key LIKE 'tst-eng-%'");
    }

    /** @return array<string,mixed> */
    private function cat(string $id, string $name = 'T'): array
    {
        return ['schemaVersion' => 1, 'id' => $id, 'name' => $name, 'visibility' => 'public', 'sources' => [['id' => 's1', 'name' => 'S', 'type' => 'rss', 'url' => 'https://example.org/feed.xml', 'enabled' => false, 'trust' => 'official']]];
    }

    /** Lauf mit eingereichtem Entwurf (Konfigurationsbericht vorhanden). @return array{run:string,draft:array<string,mixed>} */
    private function submitted(string $key, string $target, string $name = 'T', array $findings = [['id' => 'schema', 'verdict' => 'pass']]): array
    {
        $r = $this->s->startRun(self::OWNER, 'Ziel ' . $key, [], $key);
        $d = $this->s->saveDraft($r['id'], self::OWNER, 'catalog', $target, $this->cat($target, $name));
        $this->s->saveReport((int) $d['id'], 'config', [], $findings);
        $this->s->submit((int) $d['id']);
        return ['run' => $r['id'], 'draft' => $d];
    }

    /** @return array<string,mixed> */
    private function v2(string $id, array $states): array
    {
        $rule = static fn(string $rid, bool $on): array => ['id' => $rid, 'name' => 'R ' . $rid, 'type' => 'article_url', 'enabled' => $on, 'input' => ['field' => 'canonical_url'],
            'http' => ['method' => 'GET', 'allowedHosts' => ['example.org'], 'allowedContentTypes' => ['text/html'], 'maxBytes' => 500000, 'timeoutSeconds' => 20, 'maxRedirects' => 2],
            'limits' => ['maxPerRun' => 10, 'cacheDays' => 7, 'minIntervalMs' => 2000], 'extract' => ['title' => true, 'identifiers' => ['cve']],
            'output' => ['target' => 'enrichment.' . str_replace('-', '_', $rid), 'includeProvenance' => true, 'persistRawBody' => false]];
        return ['schemaVersion' => 2, 'id' => $id, 'name' => 'V2', 'category' => 'other', 'visibility' => 'public',
            'sources' => [['id' => 'feed', 'name' => 'F', 'type' => 'rss', 'url' => 'https://example.org/feed', 'enabled' => false]], 'processing' => [['type' => 'normalize']],
            'enrichment' => ['enabled' => true, 'rules' => array_map(static fn($k, $v) => $rule($k, $v), array_keys($states), array_values($states))]];
    }

    /** Die ausdrücklich freigegebenen Aktivierungszustände der Regeln werden mit der Freigabe atomar übernommen (nicht verworfen, nicht vertauscht). */
    public function testApprovalTakesOverExplicitRuleActivationStatesAtomically(): void
    {
        $r = $this->s->startRun(self::OWNER, 'Regeln', [], 'k-rules');
        $d = $this->s->saveDraft($r['id'], self::OWNER, 'catalog', 'tst-eng-rules', $this->v2('tst-eng-rules', ['art-a' => true, 'art-b' => false, 'art-c' => true]));
        $this->s->saveReport((int) $d['id'], 'config', [], [['id' => 'schema', 'verdict' => 'pass']]);
        $this->s->submit((int) $d['id']);
        $this->a->approve($r['id'], [(int) $d['id'] => $d['config_hash']], 'admin', null, true);
        $def = $this->repo->get('tst-eng-rules')['definition'];
        self::assertTrue($def['enrichment']['enabled']);
        self::assertSame(['art-a' => true, 'art-b' => false, 'art-c' => true], array_column($def['enrichment']['rules'], 'enabled', 'id'));
    }

    public function testDetailShowsEverythingTheAdminNeedsAndMarksMissingEvidence(): void
    {
        $x = $this->submitted('k1', 'tst-eng-c1');
        $d = $this->a->detail((int) $x['draft']['id']);
        self::assertSame('tst-eng-c1', $d['draft']['target']);
        self::assertNotEmpty($d['sources']);
        self::assertNotEmpty($d['changes']);
        self::assertNull($d['activeVersion']);
        self::assertSame(['dryrun', 'quality'], $d['missingReports']);
        self::assertNull($d['cost']['estimated'], 'unbekannte Kosten bleiben unbekannt');
        self::assertSame([], $d['blockers']);
        self::assertSame($d['draft']['configHash'], $d['siblingHashes'][(int) $x['draft']['id']]);
    }

    public function testApproveActivatesOnlyTheReviewedHashAndNeedsAcknowledgementForMissingEvidence(): void
    {
        $x = $this->submitted('k2', 'tst-eng-c2');
        $id = (int) $x['draft']['id'];
        try {
            $this->a->approve($x['run'], [$id => str_repeat('0', 64)], 'admin');
            self::fail('falscher Hash');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('hash_mismatch', $e->getMessage());
        }
        try {
            $this->a->approve($x['run'], [$id => $x['draft']['config_hash']], 'admin');
            self::fail('Nachweise fehlen');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('missing_evidence', $e->getMessage());
        }
        self::assertNull($this->repo->get('tst-eng-c2'), 'bisher nichts aktiviert');
        $r = $this->a->approve($x['run'], [$id => $x['draft']['config_hash']], 'admin', null, true);
        self::assertSame(1, $r['activated']);
        $c = $this->repo->get('tst-eng-c2');
        self::assertNotNull($c);
        self::assertTrue((bool) $c['enabled']);
        self::assertSame('approved', $this->a->detail($id)['draft']['status']);
    }

    public function testChangedDraftAfterReviewNeedsNewReview(): void
    {
        $x = $this->submitted('k3', 'tst-eng-c3');
        $seen = $x['draft']['config_hash'];
        $d2 = $this->s->saveDraft($x['run'], self::OWNER, 'catalog', 'tst-eng-c3', $this->cat('tst-eng-c3', 'Nachträglich geändert'));
        self::assertNotSame($seen, $d2['config_hash']);
        self::assertSame('superseded', $this->a->detail((int) $x['draft']['id'])['draft']['status']);
        $this->expectException(\InvalidArgumentException::class);
        $this->a->approve($x['run'], [(int) $x['draft']['id'] => $seen], 'admin', null, true); // Version 1 ist ersetzt, Version 2 noch nicht eingereicht
        self::assertNull($this->repo->get('tst-eng-c3'));
    }

    public function testFailedActivationRollsBackEverythingAtomically(): void
    {
        $r = $this->s->startRun(self::OWNER, 'Zwei Konfigurationen', [], 'k4');
        $ids = [];
        foreach (['tst-eng-c4a', 'tst-eng-c4b'] as $t) {
            $d = $this->s->saveDraft($r['id'], self::OWNER, 'catalog', $t, $this->cat($t));
            $this->s->saveReport((int) $d['id'], 'config', [], [['id' => 'schema', 'verdict' => 'pass']]);
            $this->s->submit((int) $d['id']);
            $ids[(int) $d['id']] = $d['config_hash'];
        }
        try {
            $this->a->approve($r['id'], $ids, 'admin', static function (): void {
                throw new \RuntimeException('simulierter Fehler nach der ersten Aktivierung');
            }, true);
            self::fail('Aktivierung muss fehlschlagen');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('activation_failed', $e->getMessage());
        }
        self::assertNull($this->repo->get('tst-eng-c4a'), 'Rollback: erster Catalog nicht angelegt');
        self::assertNull($this->repo->get('tst-eng-c4b'));
        foreach (array_keys($ids) as $id) {
            self::assertSame('submitted', $this->a->detail($id)['draft']['status'], 'Status unverändert');
        }
        self::assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM eng_approvals a JOIN eng_drafts d ON d.id = a.draft_id WHERE d.run_id = '{$r['id']}'")->fetchColumn());
        $ok = $this->a->approve($r['id'], $ids, 'admin', null, true); // danach erneut möglich
        self::assertSame(2, $ok['activated']);
    }

    public function testBlockersSecurityFindingAndFailedReportPreventApproval(): void
    {
        $x = $this->submitted('k5', 'tst-eng-c5');
        $this->s->saveReport((int) $x['draft']['id'], 'quality', [], [['id' => 'security:no_credentials_in_config', 'verdict' => 'fail']]); // nach dem Einreichen eingegangener Sicherheitsbefund
        $d = $this->a->detail((int) $x['draft']['id']);
        self::assertNotEmpty($d['blockers']);
        $this->expectException(\InvalidArgumentException::class);
        try {
            $this->a->approve($x['run'], [(int) $x['draft']['id'] => $x['draft']['config_hash']], 'admin', null, true);
        } finally {
            self::assertNull($this->repo->get('tst-eng-c5'));
        }
    }

    public function testRestoreReturnsToPreviousVersionOrDeactivatesNewCatalog(): void
    {
        $this->repo->save($this->cat('tst-eng-c6', 'Alt'), 'tst');
        $this->repo->setEnabled('tst-eng-c6', true);
        $x = $this->submitted('k6', 'tst-eng-c6', 'Neu');
        $this->a->approve($x['run'], [(int) $x['draft']['id'] => $x['draft']['config_hash']], 'admin', null, true);
        self::assertSame('Neu', $this->repo->get('tst-eng-c6')['definition']['name']);
        $this->a->restore((int) $x['draft']['id'], 'admin');
        self::assertSame('Alt', $this->repo->get('tst-eng-c6')['definition']['name']);
        self::assertSame('restored', $this->a->detail((int) $x['draft']['id'])['draft']['status']);
        $y = $this->submitted('k7', 'tst-eng-c7');
        $this->a->approve($y['run'], [(int) $y['draft']['id'] => $y['draft']['config_hash']], 'admin', null, true);
        $this->a->restore((int) $y['draft']['id'], 'admin');
        self::assertFalse((bool) $this->repo->get('tst-eng-c7')['enabled'], 'neuer Catalog wird bei Wiederherstellung deaktiviert');
        $this->expectException(\InvalidArgumentException::class);
        $this->a->restore((int) $y['draft']['id'], 'admin'); // nur freigegebene Entwürfe
    }

    public function testRejectAndReworkAreHashBoundAndPageRendersWithoutInlineStyles(): void
    {
        $x = $this->submitted('k8', 'tst-eng-c8');
        $id = (int) $x['draft']['id'];
        try {
            $this->a->decide($id, 'rejected', str_repeat('1', 64), 'admin');
            self::fail('Hash');
        } catch (\InvalidArgumentException) {
        }
        $this->a->decide($id, 'rework', $x['draft']['config_hash'], 'admin', 'Weitere Tests: Dry-Run');
        self::assertSame('rework', $this->a->detail($id)['draft']['status']);
        $html = View::render('freigaben', ['csrf' => 'tok', 'message' => null, 'ok' => true, 'canManage' => true, 'queue' => $this->a->queue(), 'detail' => $this->a->detail($id)]);
        self::assertStringContainsString('Freigaben', $html);
        self::assertStringNotContainsString('style="', $html);
        self::assertStringContainsString('tst-eng-c8', $html);
        $y = $this->submitted('k9', 'tst-eng-c9');
        $html2 = View::render('freigaben', ['csrf' => 'tok', 'message' => null, 'ok' => true, 'canManage' => true, 'queue' => [], 'detail' => $this->a->detail((int) $y['draft']['id']), 'monitorRuns' => []]);
        self::assertStringContainsString('Freigeben und aktivieren', $html2);
        self::assertStringContainsString('Jetzt prüfen', $html2);
        self::assertStringContainsString('name="csrf"', $html2);
        self::assertStringContainsString('nicht nachgewiesen', $html2);
        $html3 = View::render('freigaben', ['csrf' => 'tok', 'message' => null, 'ok' => true, 'canManage' => false, 'queue' => [], 'detail' => $this->a->detail((int) $y['draft']['id'])]);
        self::assertStringNotContainsString('Freigeben und aktivieren', $html3, 'ohne Rolle keine Entscheidungsschaltflächen');
    }

    /** Regression (E2E, AP16): Ohne Eintrag in der POST-Erlaubnisliste antwortete jede Entscheidung im Cockpit mit 405. */
    public function testCockpitPostRoutesAndAgentEndpointAreAllowListed(): void
    {
        foreach (['freigeben', 'ablehnen', 'nachbessern', 'wiederherstellen', 'ueberwachen'] as $verb) {
            self::assertTrue(\BlogSite\ProtectedRoutes::allowsPost('/admin/freigaben/' . $verb), $verb);
        }
        self::assertFalse(\BlogSite\ProtectedRoutes::allowsPost('/admin/freigaben/loeschen'));
        self::assertFalse(\BlogSite\ProtectedRoutes::allowsPost('/admin/freigaben'));
        self::assertTrue(\BlogSite\ProtectedRoutes::allowsPost('/api/connect/agent/engineering'));
    }
}
