<?php
declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\Auth\{Authorization as A, IamConfig};
use BlogSite\{Db, Env};
use PHPUnit\Framework\TestCase;

/** Zentrales IAM (ADR-IAM-016): Mapping, Matrix-Overlay, Mindestregeln, Selbstprivilegierung, Rollback, Erklärung. Datenbanktests laufen in einer zurückgerollten Transaktion. */
final class IamConfigTest extends TestCase
{
    private ?\PDO $pdo = null;
    private \DateTimeImmutable $t;

    protected function setUp(): void
    {
        $this->t = new \DateTimeImmutable('2027-01-01 10:00:00', new \DateTimeZone('UTC'));
        A::reload(IamConfig::empty());
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $this->pdo = Db::pdo();
            $this->pdo->query('SELECT 1 FROM iam_revision LIMIT 1');
            $this->pdo->beginTransaction();
            $this->pdo->exec('UPDATE iam_revision SET active = 0');
        } catch (\Throwable) {
            $this->pdo = null;
        }
    }

    protected function tearDown(): void
    {
        if ($this->pdo && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
        A::reload(); // wieder aus der Datenbank (Standard)
    }

    private function svc(): IamConfig
    {
        return new IamConfig($this->pdo ?? self::markTestSkipped('Keine Datenbank mit Migration 072.'), fn() => $this->t);
    }

    // ---- ohne Datenbank ----

    public function testDefaultsApplyWithoutConfiguration(): void
    {
        self::assertSame(A::defaultRolesFor('mcp.manage'), A::rolesFor('mcp.manage'));
        self::assertTrue(A::can([A::ADMIN], 'iam.manage'));
        self::assertFalse(A::can([A::SECURITY_ADMIN, A::MCP_ADMIN, A::WORKLOAD_ADMIN], 'iam.manage'));
        self::assertFalse(A::can([A::ADMIN], 'gibt.es.nicht'), 'Deny by Default');
        self::assertSame([A::AUTHOR, 'BlogSite.Reviewer'], A::filterRoles([A::AUTHOR, 'BlogSite.Reviewer', 'Fremd', 5]));
    }

    public function testOverlayGrantsAndRemovesButAdminKeepsControlRights(): void
    {
        A::reload(['grants' => ['mcp.manage' => ['add' => [A::SECURITY_ADMIN], 'remove' => [A::MCP_ADMIN, A::ADMIN]]]]);
        self::assertTrue(A::can([A::SECURITY_ADMIN], 'mcp.manage'));
        self::assertFalse(A::can([A::MCP_ADMIN], 'mcp.manage'));
        self::assertTrue(A::can([A::ADMIN], 'mcp.manage'), 'Administrator bleibt (Schutz vor Aussperrung)');
    }

    public function testLockedPermissionsCannotBeOverlaidEvenIfTheDatabaseIsTampered(): void
    {
        A::reload(['grants' => [
            'publish' => ['add' => [A::ADMIN, A::AUTHOR], 'remove' => [A::PUBLISHER]],
            'admin' => ['add' => [A::AUDITOR], 'remove' => [A::ADMIN]],
            'iam.manage' => ['add' => [A::MCP_ADMIN], 'remove' => []],
            'agent.submit' => ['add' => [A::ADMIN], 'remove' => []],
        ], 'map' => ['Hacker' => A::ADMIN, A::ADMIN => A::USER]]);
        self::assertSame([A::PUBLISHER], A::rolesFor('publish'));
        self::assertSame([A::ADMIN], A::rolesFor('admin'));
        self::assertSame([A::ADMIN], A::rolesFor('iam.manage'));
        self::assertSame([A::AGENT], A::rolesFor('agent.submit'));
        self::assertSame([A::ADMIN], A::filterRoles([A::ADMIN, 'Hacker']), 'Admin nur über BlogSite.Admin, Standardrollen nie umgelenkt');
    }

    public function testMappingAddsOnlyExplicitlyMappedValuesAndNeverAgentOrAdmin(): void
    {
        A::reload(['map' => ['Contoso.Reader' => A::VIEWER, 'Contoso.Robot' => A::AGENT, 'x' => A::VIEWER, 'Bad Value!' => A::VIEWER]]);
        self::assertSame([A::VIEWER, A::AUTHOR], A::filterRoles(['Contoso.Reader', A::AUTHOR, 'Contoso.Robot', 'Unbekannt']));
        self::assertSame(['Contoso.Reader' => A::VIEWER], A::config()['map']);
    }

    public function testExplainNamesSourceAndReason(): void
    {
        $cfg = IamConfig::sanitize(['grants' => ['audit.read' => ['add' => [A::MCP_ADMIN], 'remove' => []], 'workload.operate' => ['add' => [], 'remove' => [A::WORKLOAD_OPERATOR]]]]);
        $a = IamConfig::explain([A::MCP_ADMIN], 'audit.read', $cfg);
        self::assertTrue($a['allowed']);
        self::assertStringContainsString('zusätzlich', $a['via'][0]['source']);
        $b = IamConfig::explain([A::WORKLOAD_OPERATOR], 'workload.operate', $cfg);
        self::assertFalse($b['allowed']);
        self::assertStringContainsString('entzogen', $b['reason']);
        $c = IamConfig::explain([A::AUTHOR], 'publish', $cfg);
        self::assertFalse($c['allowed']);
        self::assertTrue($c['locked']);
        self::assertFalse(IamConfig::explain([A::ADMIN], 'gibt.es.nicht', $cfg)['allowed']);
    }

    public function testValidationRejectsEveryUnsafeChange(): void
    {
        $cur = IamConfig::empty();
        $bad = [
            ['map' => ['Contoso.X' => A::ADMIN]], ['map' => ['Contoso.X' => A::AGENT]], ['map' => [A::AUTHOR => A::VIEWER]], ['map' => ['Contoso.X' => 'Quatsch']], ['map' => ['a b' => A::VIEWER]],
            ['grants' => ['publish' => ['add' => [A::AUTHOR]]]], ['grants' => ['admin' => ['remove' => [A::ADMIN]]]],
            ['grants' => ['mcp.manage' => ['remove' => [A::ADMIN]]]], ['grants' => ['mcp.manage' => ['add' => ['Quatsch']]]], ['grants' => ['mcp.manage' => ['add' => [A::AGENT]]]],
        ];
        foreach ($bad as $i => $c) {
            try {
                IamConfig::validate($c, [A::ADMIN], $cur);
                self::fail("Fall $i muss abgelehnt werden");
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
        $tooMany = ['map' => array_fill_keys(array_map(static fn($i) => 'Contoso.R' . $i, range(1, IamConfig::MAX_MAP + 1)), A::VIEWER)];
        $this->expectException(\InvalidArgumentException::class);
        IamConfig::validate($tooMany, [A::ADMIN], $cur);
    }

    public function testSelfPrivilegeEscalationIsRejected(): void
    {
        // Der handelnde Administrator darf sich selbst kein neues Recht geben (audit.read ist für Admin nicht vorgesehen).
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Selbstprivilegierung');
        IamConfig::validate(['grants' => ['audit.read' => ['add' => [A::ADMIN]]]], [A::ADMIN], IamConfig::empty());
    }

    public function testUnmappedClaimsAreDiscoveredValidatedAndRecordedWithoutAnyPersonData(): void
    {
        A::reload(['map' => ['Contoso.Reader' => A::VIEWER]]);
        self::assertSame(['Contoso.New', 'Other-2'], A::unmappedClaims([A::AUTHOR, 'Contoso.Reader', 'Contoso.New', 'Bad Value!', 5, 'x', 'Other-2', 'Contoso.New']));
        self::assertSame(20, count(A::unmappedClaims(array_map(static fn($i) => 'Role.N' . $i, range(1, 50)))));
        $pdo = $this->pdo ?? self::markTestSkipped('Keine Datenbank mit Migration 073.');
        try {
            $pdo->query('SELECT 1 FROM iam_seen_claim LIMIT 1');
        } catch (\Throwable) {
            self::markTestSkipped('Keine Datenbank mit Migration 073.');
        }
        $pdo->exec('DELETE FROM iam_seen_claim');
        IamConfig::recordClaims($pdo, ['Contoso.New', 'Bad Value!', 'Contoso.New'], '2027-01-01 10:00:00');
        IamConfig::recordClaims($pdo, ['Contoso.New'], '2027-01-01 11:00:00');
        $seen = IamConfig::seenClaims($pdo);
        self::assertCount(1, $seen);
        self::assertSame('Contoso.New', $seen[0]['claim']);
        self::assertGreaterThanOrEqual(3, $seen[0]['logins']);
        self::assertSame(['claim', 'last_seen', 'logins'], array_keys($seen[0]), 'nur der Wert, keine Person');
    }

    public function testMappingFormOffersOnlyDiscoveredValuesNoFreeText(): void
    {
        $tpl = (string) file_get_contents(dirname(__DIR__, 2) . '/templates/iam.php');
        self::assertDoesNotMatchRegularExpression('/<input(?![^>]*type="hidden")[^>]*name="claim\[\]"/', $tpl);
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Auth/IamRoutes.php');
        self::assertStringContainsString('noch nicht bei einer Anmeldung ermittelt', $src);
    }

    // ---- mit Datenbank ----

    public function testSaveActivatesVersionedRevisionAndAffectsAuthorizationImmediately(): void
    {
        $s = $this->svc();
        self::assertNull($s->active());
        $id = $s->save(['grants' => ['audit.read' => ['add' => [A::MCP_ADMIN]]], 'map' => ['Contoso.Reader' => A::VIEWER]], 'tst-iam-admin', [A::ADMIN], 'MCP-Admin darf Audit lesen');
        self::assertSame($id, $s->active()['id']);
        self::assertTrue(A::can([A::MCP_ADMIN], 'audit.read'));
        self::assertSame([A::VIEWER], A::filterRoles(['Contoso.Reader']));
        $id2 = $s->save(['grants' => [], 'map' => []], 'tst-iam-admin', [A::ADMIN], 'Zurück auf Standard');
        self::assertGreaterThan($id, $id2);
        self::assertFalse(A::can([A::MCP_ADMIN], 'audit.read'));
        $active = array_filter($s->history(), static fn($h) => (int) $h['active'] === 1);
        self::assertCount(1, $active, 'genau eine aktive Revision');
    }

    public function testRollbackRestoresEarlierRevisionAsNewRevisionWithAllChecks(): void
    {
        $s = $this->svc();
        $r1 = $s->save(['grants' => ['audit.read' => ['add' => [A::MCP_ADMIN]]]], 'tst-iam-admin', [A::ADMIN], 'Erste Revision');
        $s->save(['grants' => []], 'tst-iam-admin', [A::ADMIN], 'Zweite Revision');
        self::assertFalse(A::can([A::MCP_ADMIN], 'audit.read'));
        $r3 = $s->rollback($r1, 'tst-iam-admin', [A::ADMIN]);
        self::assertTrue(A::can([A::MCP_ADMIN], 'audit.read'));
        self::assertSame($r3, $s->active()['id']);
        $hist = $s->history();
        self::assertSame($r1, (int) $hist[0]['restored_from']);
        $this->expectException(\InvalidArgumentException::class);
        $s->rollback(999999999, 'tst-iam-admin', [A::ADMIN]);
    }

    public function testSaveNeedsReasonAndRejectsEscalationWithoutChangingState(): void
    {
        $s = $this->svc();
        try {
            $s->save(['grants' => []], 'tst-iam-admin', [A::ADMIN], 'kurz');
            self::fail('Begründung');
        } catch (\InvalidArgumentException) {
        }
        try {
            $s->save(['grants' => ['audit.read' => ['add' => [A::ADMIN]]]], 'tst-iam-admin', [A::ADMIN], 'Selbst erhöhen');
            self::fail('Selbstprivilegierung');
        } catch (\InvalidArgumentException) {
        }
        self::assertNull($s->active());
        self::assertFalse(A::can([A::ADMIN], 'audit.read'));
    }

    public function testCorruptStoredConfigurationFallsBackToSafeDefaults(): void
    {
        $this->svc();
        $this->pdo->prepare("INSERT INTO iam_revision (created_at, created_by, note, config, config_hash, active) VALUES ('2027-01-01 00:00:00','tst-iam','x',?,?,1)")
            ->execute(['{kaputt', str_repeat('0', 64)]);
        A::reload();
        self::assertSame(A::defaultRolesFor('mcp.manage'), A::rolesFor('mcp.manage'));
        $this->pdo->exec("UPDATE iam_revision SET config = '{\"grants\":{\"publish\":{\"add\":[\"BlogSite.Admin\"]},\"mcp.manage\":{\"remove\":[\"BlogSite.Admin\"]}}}' WHERE created_by = 'tst-iam'");
        A::reload();
        self::assertSame([A::PUBLISHER], A::rolesFor('publish'));
        self::assertTrue(A::can([A::ADMIN], 'mcp.manage'));
    }

    // ---- Anbindung ----

    public function testRoutesAreAdminGuardedCsrfProtectedAndAuditedAndOnlyIamManageMayChange(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Auth/IamRoutes.php');
        self::assertStringContainsString("can('admin')", $src);
        self::assertStringContainsString("can('iam.manage')", $src);
        self::assertStringContainsString('csrfValid', $src);
        self::assertStringContainsString("log('iam.change', 'denied'", $src);
        self::assertTrue(\BlogSite\ProtectedRoutes::allowsPost('/admin/identity-access/matrix'));
        self::assertFalse(\BlogSite\ProtectedRoutes::allowsPost('/admin/identity-access/alles'));
        $tpl = (string) file_get_contents(dirname(__DIR__, 2) . '/templates/iam.php');
        self::assertDoesNotMatchRegularExpression('/style\s*=/i', $tpl, 'keine Inline-Styles');
        self::assertFalse(A::can([A::SECURITY_ADMIN, A::MCP_ADMIN, A::WORKLOAD_ADMIN, A::RUNTIME_ADMIN], 'iam.manage'));
    }

    public function testPublicMcpAndPersonalTokenScopesStayCompatible(): void
    {
        foreach (\BlogSite\Mcp\Profiles::SCOPE_PERMISSION as $scope => $perm) {
            self::assertNotSame([], A::defaultRolesFor($perm), "$scope → $perm existiert");
        }
        self::assertNotContains('iam.manage', \BlogSite\Mcp\Profiles::SCOPE_PERMISSION);
        self::assertSame([], array_filter(\BlogSite\PublicMcp::TOOL_NAMES, static fn($t) => str_contains($t, 'iam')));
    }
}
