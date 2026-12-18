<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\Auth\{Authorization as A, Identity, Session, SessionPolicy, SessionRevalidation};
use PHPUnit\Framework\TestCase;

final class SessionRevalidationTest extends TestCase
{
    public function testPolicyClampsConfiguredInterval(): void
    {
        $this->assertSame(600, SessionPolicy::fromEnv(null)->revalidate);
        $this->assertSame(600, SessionPolicy::fromEnv('abc')->revalidate);
        $this->assertSame(300, SessionPolicy::fromEnv('5')->revalidate, 'nie kürzer als 5 Minuten (Last und Anmeldeschleifen)');
        $this->assertSame(1800, SessionPolicy::fromEnv('99999')->revalidate, 'nie länger als 30 Minuten');
        $this->assertSame(900, SessionPolicy::fromEnv('900')->revalidate);
        $p = new SessionPolicy();
        $this->assertFalse($p->revalidationDue(1000, 1600));
        $this->assertTrue($p->revalidationDue(1000, 1601));
    }

    public function testDecisionDependsOnAuthenticationDueAndMethod(): void
    {
        $p = new SessionPolicy();
        $now = 10000;
        $this->assertSame('none', SessionRevalidation::decide(false, 0, $p, $now, 'GET'), 'ohne Sitzung gibt es nichts zu bestätigen');
        $this->assertSame('none', SessionRevalidation::decide(true, $now - 100, $p, $now, 'POST'));
        $this->assertSame('redirect', SessionRevalidation::decide(true, $now - 700, $p, $now, 'GET'));
        $this->assertSame('redirect', SessionRevalidation::decide(true, $now - 700, $p, $now, 'HEAD'));
        foreach (['POST', 'PUT', 'DELETE'] as $m) {
            $this->assertSame('deny', SessionRevalidation::decide(true, $now - 700, $p, $now, $m), 'schreibende Anfragen werden nicht ausgeführt, nicht umgeleitet');
        }
    }

    public function testReturnTargetIsLocalAndProtectedOnly(): void
    {
        $this->assertSame('/workspace/agenten', SessionRevalidation::safeReturn('/workspace/agenten'));
        $this->assertSame('/audit?type=audit.view&outcome=denied', SessionRevalidation::safeReturn('/audit?type=audit.view&outcome=denied'));
        foreach ([null, '', 'https://evil.example/', '//evil.example', '/\\evil', '/workspace/../setup', '/workspace//x', '/auth/logout', '/public', "/workspace\r\nSet-Cookie: x=1", '/workspace?x=<script>', str_repeat('/workspace', 40), 'javascript:alert(1)'] as $bad) {
            $this->assertSame('/workspace', SessionRevalidation::safeReturn($bad), (string) json_encode($bad));
        }
    }

    public function testRefreshUpdatesRolesForSamePersonOnly(): void
    {
        ini_set('session.use_cookies', '0');
        session_save_path(sys_get_temp_dir());
        @session_start();
        try {
            @Session::login(new Identity('t1', 'oid-1', 'Alt', [A::EDITOR, A::AUTHOR]));
            $csrf = $_SESSION['csrf'];
            $loginAt = $_SESSION['login_at'];
            $_SESSION['revalidated_at'] = 1;
            $this->assertNull(@Session::refresh(new Identity('t1', 'oid-ANDERE', 'X', [A::ADMIN])), 'andere Person: abgelehnt');
            $this->assertNull(@Session::refresh(new Identity('t-ANDERER', 'oid-1', 'X', [A::ADMIN])), 'anderer Tenant: abgelehnt');
            $this->assertSame([A::EDITOR, A::AUTHOR], $_SESSION['roles'], 'abgelehnte Neubestätigung ändert nichts');
            $this->assertSame(1, $_SESSION['revalidated_at']);
            $this->assertFalse(@Session::refresh(new Identity('t1', 'oid-1', 'Alt', [A::AUTHOR, A::EDITOR])), 'gleiche Rollen (andere Reihenfolge) = unverändert');
            $this->assertTrue(@Session::refresh(new Identity('t1', 'oid-1', 'Neu', [A::AUTHOR])), 'Rollenentzug wird übernommen');
            $this->assertSame([A::AUTHOR], $_SESSION['roles']);
            $this->assertSame('Neu', $_SESSION['name']);
            $this->assertGreaterThan(1, $_SESSION['revalidated_at']);
            $this->assertSame([$csrf, $loginAt], [$_SESSION['csrf'], $_SESSION['login_at']], 'CSRF und absolute Obergrenze bleiben');
            $this->assertTrue(@Session::refresh(new Identity('t1', 'oid-1', 'Neu', [])), 'alle Rollen entzogen');
            $this->assertFalse(Session::identity()->can('draft.create'));
        } finally {
            @session_destroy();
        }
    }
}
