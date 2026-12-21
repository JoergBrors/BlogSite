<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\Azure\{AzureCheck, QueueClient};
use PHPUnit\Framework\TestCase;

final class AzureCheckTest extends TestCase
{
    private const AZ = ['sender_client_id' => '36821e4a-7289-4641-aa64-31693531be13', 'enabled' => 1];

    /** @param array<string,int> $status Antwortcodes je "METHODE" */
    private function client(array $status, array &$calls = []): QueueClient
    {
        return new QueueClient('stgeuwblogsite001', static fn() => 'tok', static function (string $m, string $u, array $h, string $b) use ($status, &$calls): array {
            $calls[] = $m . ' ' . $u;
            return [$status[$m] ?? 500, ['x-ms-approximate-messages-count' => '3'], ''];
        });
    }

    /** @param list<array{ok:?bool}> $steps @return list<?bool> */
    private function oks(array $steps): array
    {
        return array_column($steps, 'ok');
    }

    public function testAllStepsPassAndSendsOneShortLivedProbe(): void
    {
        $calls = [];
        $steps = AzureCheck::run(self::AZ, 'test', static fn() => 'tok', $this->client(['POST' => 201, 'GET' => 200], $calls));
        self::assertSame([true, true, true, true, true], $this->oks($steps));
        self::assertCount(2, $calls);
        self::assertStringContainsString('messagettl=60', $calls[0]);
        self::assertStringContainsString('ungefähr 3', $steps[4]['detail']);
    }

    public function testMissingCertificateStopsEarlyWithHint(): void
    {
        $steps = AzureCheck::run(self::AZ, 'test', null, null);
        self::assertSame(false, $steps[1]['ok']);
        self::assertContains(null, $this->oks($steps));
        self::assertStringContainsString('Zertifikate', $steps[1]['detail']);
    }

    public function testTokenFailureShowsAadCodeButNoSecrets(): void
    {
        $steps = AzureCheck::run(self::AZ, 'test', static function () { throw new \RuntimeException('AADSTS700027: Client assertion contains an invalid signature eyJhbGciOiJSUzI1NiJ9.secretsecretsecret'); }, $this->client([]));
        $json = json_encode($steps);
        self::assertStringContainsString('AADSTS700027', (string) $json);
        self::assertStringNotContainsString('eyJ', (string) $json);
        self::assertContains(false, $this->oks($steps));
    }

    public function testSendForbiddenGivesRoleHintAndSkipsCount(): void
    {
        $steps = AzureCheck::run(self::AZ, 'test', static fn() => 'tok', $this->client(['POST' => 403]));
        $send = array_values(array_filter($steps, static fn($s) => $s['key'] === 'send'))[0];
        self::assertFalse($send['ok']);
        self::assertStringContainsString('Message Sender', $send['detail']);
        self::assertCount(0, array_filter($steps, static fn($s) => $s['key'] === 'count'));
    }

    public function testNoQueueOrClientFailsConfigFirst(): void
    {
        $steps = AzureCheck::run(['sender_client_id' => '', 'enabled' => 1], '', static fn() => 'tok', null);
        self::assertFalse($steps[0]['ok']);
        self::assertStringContainsString('Client-ID', $steps[0]['detail']);
    }
}
