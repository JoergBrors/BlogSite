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
        $h = [A::USER, A::AUTHOR, A::EDITOR, A::REVIEWER, A::PUBLISHER, A::ADMIN, A::AUDITOR];
        foreach ([
            'personal.area' => $h,
            'draft.create' => [A::AUTHOR, A::EDITOR],
            'content.edit' => [A::AUTHOR, A::EDITOR],
            'review.perform' => [A::REVIEWER],
            'publish' => [A::PUBLISHER],
            'admin' => [A::ADMIN],
            'audit.read' => [A::AUDITOR],
            'agent.submit' => [A::AGENT],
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

    public function testAdminHasNoEditorialRights(): void
    {
        foreach (['draft.create', 'content.edit', 'review.perform', 'publish'] as $p) {
            $this->assertFalse(A::can([A::ADMIN], $p), $p);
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
}
