<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\Connect\{Capabilities, RuntimeAssessment};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Zentrale Runtime-Bewertung (ADR-CONNECT-021): reine Logik, synthetische Zeilen, feste Uhr. */
final class RuntimeAssessmentTest extends TestCase
{
    private const NOW = 1798819200; // feste Uhr (UTC)

    private function ra(): RuntimeAssessment
    {
        return new RuntimeAssessment(fn() => (new \DateTimeImmutable('@' . self::NOW))->setTimezone(new \DateTimeZone('UTC')));
    }

    /** @param array<string,mixed> $o @return array<string,mixed> */
    private function row(array $o = []): array
    {
        return $o + ['id' => 1, 'name' => 'tst-rt', 'status' => 'active', 'health' => 'online', 'reported_at' => gmdate('Y-m-d H:i:s', self::NOW - 10), 'agent_version' => '0.2.7',
            'commands_supported' => 'run_now,engineering.run,catalog.probe,catalog.fetch', 'scheduler_state' => 'running', 'outbox_failed' => 0, 'outbox_pending' => 0];
    }

    public function testFullWorkerIsReady(): void
    {
        $a = $this->ra()->assess($this->row());
        self::assertTrue($a['ready']);
        self::assertTrue($a['reachable']);
        self::assertSame(['READY'], $a['reasonCodes']);
        self::assertSame([], $a['missingCapabilities']);
        self::assertSame(10, $a['heartbeatAgeSeconds']);
    }

    public function testWorkerWithoutEngineeringCapabilityIsReachableButNotEligible(): void
    {
        $a = $this->ra()->assess($this->row(['commands_supported' => 'run_now,pause,catalog.fetch']));
        self::assertTrue($a['reachable']);
        self::assertFalse($a['eligible']);
        self::assertFalse($a['ready']);
        self::assertContains('MISSING_CAPABILITY', $a['reasonCodes']);
        self::assertSame(['engineering.run'], $a['missingCapabilities']);
    }

    public function testStaleHeartbeatIsStaleNotOffline(): void
    {
        $a = $this->ra()->assess($this->row(['health' => 'offline', 'reported_at' => gmdate('Y-m-d H:i:s', self::NOW - 400)]));
        self::assertFalse($a['ready']);
        self::assertFalse($a['reachable']);
        self::assertContains('HEARTBEAT_STALE', $a['reasonCodes']);
        self::assertNotContains('RUNTIME_OFFLINE', $a['reasonCodes']);
        $b = $this->ra()->assess($this->row(['health' => 'offline', 'reported_at' => gmdate('Y-m-d H:i:s', self::NOW - 7200)]));
        self::assertContains('RUNTIME_OFFLINE', $b['reasonCodes']);
    }

    public function testClockSkewDegradesAndBlocksWhenLarge(): void
    {
        $warn = $this->ra()->assess($this->row(['clock_skew_s' => 150]));
        self::assertContains('CLOCK_SKEW', $warn['reasonCodes']);
        self::assertSame('degraded', $warn['dimensions']['health']);
        self::assertTrue($warn['ready'], 'Leichte Abweichung sperrt nicht.');
        $block = $this->ra()->assess($this->row(['clock_skew_s' => -900]));
        self::assertFalse($block['ready']);
        self::assertSame('unavailable', $block['dimensions']['health']);
        self::assertSame(-900, $block['clockSkewSeconds']);
    }

    public function testActiveConnectionWithFailedOutboxIsNotReadyAndSaysWhy(): void
    {
        // Der beobachtete Fall: Verbindung aktiv, Heartbeat frisch – aber health = error ⇒ früher nur „keine erreichbar“.
        $a = $this->ra()->assess($this->row(['health' => 'error', 'outbox_failed' => 3]));
        self::assertFalse($a['ready']);
        self::assertTrue($a['reachable']);
        self::assertContains('OUTBOX_FAILED', $a['reasonCodes']);
        self::assertStringContainsString('3 fehlgeschlagene', $a['recommendation']);
    }

    #[DataProvider('schedulerStates')]
    public function testSchedulerStatesMapToConcreteCodes(string $state, string $code): void
    {
        $a = $this->ra()->assess($this->row(['health' => 'error', 'scheduler_state' => $state]));
        self::assertFalse($a['ready']);
        self::assertContains($code, $a['reasonCodes']);
    }

    /** @return array<string,array{string,string}> */
    public static function schedulerStates(): array
    {
        return ['grant' => ['grant_expired', 'PERMISSION_DENIED'], 'outbox voll' => ['outbox_full', 'QUEUE_FULL'], 'gestoppt' => ['stopped', 'SCHEDULER_STOPPED']];
    }

    public function testPausedAndRevokedAndCertificate(): void
    {
        self::assertContains('PAUSED', $this->ra()->assess($this->row(['health' => 'paused']))['reasonCodes']);
        $rev = $this->ra()->assess($this->row(['status' => 'disabled']));
        self::assertContains('PERMISSION_DENIED', $rev['reasonCodes']);
        self::assertFalse($rev['ready']);
        self::assertContains('CERT_EXPIRED', $this->ra()->assess($this->row(['health' => 'cert_expired']))['reasonCodes']);
        self::assertContains('NOT_ASSIGNED', $this->ra()->assess($this->row(['status' => 'pending']))['reasonCodes']);
    }

    public function testOldAgentWithoutCapabilityReportIsJudgedByVersionAndNeverOffline(): void
    {
        $ok = $this->ra()->assess($this->row(['commands_supported' => null, 'agent_version' => '0.2.7']));
        self::assertTrue($ok['reachable'], 'Fehlende Fähigkeitsmeldung macht nicht offline.');
        self::assertContains('CAPABILITY_UNKNOWN', $ok['reasonCodes']);
        self::assertTrue($ok['capabilitiesDerived']);
        self::assertSame('unknown', $ok['dimensions']['capabilities']);
        $old = $this->ra()->assess($this->row(['commands_supported' => '', 'agent_version' => '0.2.6']));
        self::assertTrue($old['reachable']);
        self::assertFalse($old['eligible'], 'Nicht nachweisbare Engineering-Fähigkeit wird nicht freigegeben.');
        self::assertContains('VERSION_INCOMPATIBLE', $old['reasonCodes']);
        self::assertFalse($old['ready']);
    }

    public function testNewerProtocolIsIncompatible(): void
    {
        $a = $this->ra()->assess($this->row(['protocol_version' => 9]));
        self::assertContains('PROTOCOL_INCOMPATIBLE', $a['reasonCodes']);
        self::assertFalse($a['compatible']);
        self::assertFalse($a['ready']);
    }

    public function testComponentHealthFromAgentIsUsedButForgedValuesAreIgnored(): void
    {
        $j = json_encode(['components' => ['storage' => 'unavailable', 'provider' => 'unavailable', 'evil' => 'root', 'X!' => 'ready', 'scheduler' => 'ready']]);
        $a = $this->ra()->assess($this->row(['health_json' => $j]));
        self::assertContains('STORAGE_UNAVAILABLE', $a['reasonCodes']);
        self::assertContains('PROVIDER_UNAVAILABLE', $a['reasonCodes']);
        self::assertFalse($a['ready']);
        self::assertArrayNotHasKey('evil', $a['components']);
        self::assertArrayNotHasKey('X!', $a['components']);
        // Defektes JSON: keine Komponenten, aber keine Ausnahme und nie „bereit durch Unwissen“ erzwungen.
        self::assertSame([], RuntimeAssessment::components(['health_json' => '{kaputt']));
    }

    public function testPickPrefersReadyAndFreshestAndCountsAreConsistent(): void
    {
        $rows = [
            $this->row(['id' => 1, 'name' => 'a', 'reported_at' => gmdate('Y-m-d H:i:s', self::NOW - 60)]),
            $this->row(['id' => 2, 'name' => 'b', 'reported_at' => gmdate('Y-m-d H:i:s', self::NOW - 5)]),
            $this->row(['id' => 3, 'name' => 'c', 'health' => 'offline', 'reported_at' => gmdate('Y-m-d H:i:s', self::NOW - 900)]),
            $this->row(['id' => 4, 'name' => 'd', 'commands_supported' => 'run_now']),
        ];
        self::assertSame(2, $this->ra()->pick($rows)['connectionId']);
        $n = RuntimeAssessment::counts($this->ra()->assessAll($rows));
        self::assertSame(['coupled' => 4, 'reachable' => 3, 'compatible' => 4, 'eligible' => 3, 'ready' => 2], $n);
        self::assertNull($this->ra()->pick([$rows[2], $rows[3]]));
    }

    public function testProbeNeedUsesItsOwnCapability(): void
    {
        $r = $this->row(['commands_supported' => 'catalog.probe']);
        self::assertTrue($this->ra()->assess($r, 'probe')['ready']);
        self::assertFalse($this->ra()->assess($r, 'engineering')['ready']);
    }

    public function testCapabilityRegisterNormalizesAndMapsAliases(): void
    {
        self::assertSame(['run_now', 'engineering.run'], Capabilities::normalize('run_now,engineering.run,BAD CAP,../x'));
        self::assertSame([], Capabilities::normalize(['x' => 1, 5]));
        self::assertContains('engineering.execute', Capabilities::expand(['engineering.run']));
        self::assertLessThanOrEqual(40, count(Capabilities::normalize(array_map(static fn($i) => 'cap.x' . chr(97 + $i % 26), range(0, 99)))));
    }
}
