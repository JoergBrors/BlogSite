<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\Auth\Authorization as A;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AuthorizationTest extends TestCase
{
    /** Zeilen der Matrix aus ADR-IAM-003 */
    public static function matrix(): iterable
    {
        $h = [A::USER, A::AUTHOR, A::EDITOR, A::REVIEWER, A::PUBLISHER, A::ADMIN, A::AUDITOR, A::RUNTIME_ADMIN, A::WORKLOAD_ADMIN, A::WORKLOAD_OPERATOR, A::MCP_ADMIN, A::SECURITY_ADMIN, A::VIEWER];
        foreach ([
            'personal.area' => $h,
            'draft.create' => [A::AUTHOR, A::EDITOR, A::REVIEWER, A::ADMIN],
            'content.edit' => [A::AUTHOR, A::EDITOR, A::REVIEWER, A::ADMIN],
            'review.perform' => [A::REVIEWER, A::ADMIN],
            'editorial.all' => [A::REVIEWER, A::ADMIN],
            'publish' => [A::PUBLISHER],
            'admin' => [A::ADMIN],
            'audit.read' => [A::AUDITOR, A::SECURITY_ADMIN],
            'agent.submit' => [A::AGENT],
            'control.view' => [A::ADMIN, A::RUNTIME_ADMIN, A::WORKLOAD_ADMIN, A::WORKLOAD_OPERATOR, A::MCP_ADMIN, A::SECURITY_ADMIN, A::AUDITOR, A::VIEWER],
            'runtime.manage' => [A::ADMIN, A::RUNTIME_ADMIN],
            'workload.manage' => [A::ADMIN, A::WORKLOAD_ADMIN],
            'workload.operate' => [A::ADMIN, A::WORKLOAD_ADMIN, A::WORKLOAD_OPERATOR],
            'mcp.manage' => [A::ADMIN, A::MCP_ADMIN],
            'security.manage' => [A::ADMIN, A::SECURITY_ADMIN],
            'agentusers.manage' => [A::ADMIN, A::SECURITY_ADMIN, A::RUNTIME_ADMIN],
        ] as $perm => $allowed) {
            foreach (A::ROLES as $role) {
                yield "$perm/$role" => [$role, $perm, in_array($role, $allowed, true)];
            }
        }
    }

    #[DataProvider('matrix')]
    public function testMatrix(string $role, string $perm, bool $expected): void
    {
        $this->assertSame($expected, A::can([$role], $perm));
    }

    public function testDenyByDefault(): void
    {
        $this->assertFalse(A::can([], 'personal.area'));
        $this->assertFalse(A::can([A::ADMIN], 'unbekannt'));
        $this->assertFalse(A::can(['Irgendwas'], 'admin'));
    }

    public function testAdminAndReviewerHaveEditorialOversightButOnlyPublisherPublishes(): void
    {
        foreach ([A::ADMIN, A::REVIEWER] as $r) {
            foreach (['draft.create', 'content.edit', 'review.perform', 'editorial.all'] as $p) {
                $this->assertTrue(A::can([$r], $p), "$r $p");
            }
            $this->assertFalse(A::can([$r], 'publish'), "$r publish");
        }
        foreach ([A::AUTHOR, A::EDITOR, A::PUBLISHER, A::USER] as $r) {
            $this->assertFalse(A::can([$r], 'editorial.all'), $r);
        }
    }

    public function testRolesAreAdditive(): void
    {
        $this->assertTrue(A::can([A::AUTHOR, A::PUBLISHER], 'publish'));
        $this->assertTrue(A::can([A::AUTHOR, A::PUBLISHER], 'draft.create'));
    }

    public function testFilterRolesDropsUnknown(): void
    {
        $this->assertSame([A::ADMIN], A::filterRoles(['BlogSite.Admin', 'Evil', 5, 'BlogSite.Admin']));
    }

    public function testNoCentralSchedulerPermissionsExistAnymore(): void
    {
        foreach (['agent.tick', 'agent.claim', 'agent.result'] as $perm) {
            foreach (A::ROLES as $role) {
                $this->assertFalse(A::can([$role], $perm), "$perm darf keiner Rolle zugeordnet sein");
            }
        }
    }

    public function testControlRolesNeverGetEditorialOrPlatformAdminRights(): void
    {
        foreach ([A::RUNTIME_ADMIN, A::WORKLOAD_ADMIN, A::WORKLOAD_OPERATOR, A::MCP_ADMIN, A::SECURITY_ADMIN, A::VIEWER, A::AUDITOR] as $role) {
            foreach (['draft.create', 'content.edit', 'review.perform', 'publish', 'admin'] as $p) {
                $this->assertFalse(A::can([$role], $p), "$role / $p");
            }
        }
        $this->assertFalse(A::can([A::VIEWER], 'workload.operate'));
        $this->assertFalse(A::can([A::WORKLOAD_OPERATOR], 'workload.manage'), 'Operator darf nicht konfigurieren');
        $this->assertFalse(A::can([A::WORKLOAD_ADMIN], 'runtime.manage'), 'Rollen sind getrennt');
        $this->assertFalse(A::can([A::AGENT], 'control.view'), 'Die Anwendungsidentität bleibt ohne Control-Plane-Rechte');
        $this->assertTrue(A::can([A::ADMIN], 'runtime.manage') && A::can([A::ADMIN], 'mcp.manage'), 'Platform Administrator = ADMIN');
    }
}
