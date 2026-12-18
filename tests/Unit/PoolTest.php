<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\{Db, Env};
use BlogSite\Agents\McpServers;
use BlogSite\Pool\{Age, ConfigVault, PoolService};
use PHPUnit\Framework\TestCase;

final class PoolTest extends TestCase
{
    private ?\PDO $pdo = null;
    private const OID = '11111111-2222-3333-4444-555555555555';

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $this->pdo = Db::pdo();
            $this->pdo->query('SELECT 1 FROM pool_agents LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank mit Schema (Migration 011) verfügbar.');
        }
        $this->clean();
    }

    protected function tearDown(): void
    {
        $this->clean();
    }

    private function clean(): void
    {
        $this->pdo?->exec("DELETE FROM pool_agents WHERE name LIKE 'test-%'");
        $this->pdo?->exec("DELETE FROM mcp_servers WHERE name LIKE 'test-%'");
    }

    /** Erzeugt einen gültigen age-Empfänger (bech32) aus einem Zufallsschlüssel – nur zum Testen; der private Teil wird verworfen. */
    public static function recipient(): string
    {
        $pk = sodium_crypto_scalarmult_base(random_bytes(32));
        $charset = 'qpzry9x8gf2tvdw0s3jn54khce6mua7l';
        $vals = [];
        $acc = 0;
        $bits = 0;
        foreach (str_split($pk) as $c) {
            $acc = ($acc << 8) | ord($c);
            $bits += 8;
            while ($bits >= 5) {
                $bits -= 5;
                $vals[] = ($acc >> $bits) & 31;
            }
            $acc &= (1 << $bits) - 1;
        }
        if ($bits > 0) {
            $vals[] = ($acc << (5 - $bits)) & 31;
        }
        $gen = [0x3b6a57b2, 0x26508e6d, 0x1ea119fa, 0x3d4233dd, 0x2a1462b3];
        $poly = static function (array $v) use ($gen): int {
            $chk = 1;
            foreach ($v as $x) {
                $top = $chk >> 25;
                $chk = (($chk & 0x1ffffff) << 5) ^ $x;
                for ($i = 0; $i < 5; $i++) {
                    if (($top >> $i) & 1) {
                        $chk ^= $gen[$i];
                    }
                }
            }
            return $chk;
        };
        $hrp = [3, 3, 3, 0, 1, 7, 5]; // 'age' → >>5: 3,3,3 · 0 · &31: 1,7,5
        $mod = $poly(array_merge($hrp, $vals, [0, 0, 0, 0, 0, 0])) ^ 1;
        $chk = [];
        for ($i = 0; $i < 6; $i++) {
            $chk[] = ($mod >> (5 * (5 - $i))) & 31;
        }
        return 'age1' . implode('', array_map(static fn($v) => $charset[$v], array_merge($vals, $chk)));
    }

    private function svc(?ConfigVault $v = null): PoolService
    {
        return new PoolService($this->pdo, $v ?? new ConfigVault(ConfigVault::generateKeyEntry('k1')), fn() => new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
    }

    private function mk(PoolService $s, string $name, array $members = [], string $kind = 'research', ?string $rcp = null): int
    {
        return $s->save($name, $kind, 'https://' . $name . '.example.org/mcp', 'api://' . $name, self::OID, $rcp ?? self::recipient(),
            ['topic' => 'Thema', 'instructions' => 'Recherchiere.', 'sources_allowlist' => ['example.org'], 'refresh_minutes' => 60], $members, null);
    }

    public function testAgeRecipientValidationAndFingerprint(): void
    {
        $r = self::recipient();
        self::assertSame(32, strlen(Age::decodeRecipient($r)));
        self::assertMatchesRegularExpression('/^[0-9a-f]{4}( [0-9a-f]{4}){3}$/', Age::fingerprint($r));
        $bad = substr($r, 0, -1) . ($r[-1] === 'q' ? 'p' : 'q');
        $this->expectException(\InvalidArgumentException::class);
        Age::decodeRecipient($bad);
    }

    public function testAgeCiphertextHasAgeFormatAndNoPlaintext(): void
    {
        $ct = Age::encrypt('geheimer Text', [self::recipient()]);
        self::assertStringStartsWith("age-encryption.org/v1\n-> X25519 ", $ct);
        self::assertStringNotContainsString('geheimer', $ct);
    }

    public function testVaultSealOpenRotationAndBinding(): void
    {
        $old = ConfigVault::generateKeyEntry('k1');
        $v1 = new ConfigVault($old);
        $sealed = $v1->seal('{"a":1}', 'agent-a');
        self::assertStringNotContainsString('"a"', $sealed);
        self::assertSame('{"a":1}', $v1->open($sealed, 'agent-a'));
        $v2 = new ConfigVault(ConfigVault::generateKeyEntry('k2') . ',' . $old); // neuer Schlüssel zuerst, alter bleibt lesbar
        self::assertTrue($v2->needsRotation($sealed));
        $re = $v2->reencrypt($sealed, 'agent-a');
        self::assertStringStartsWith('k2.', $re);
        self::assertSame('{"a":1}', $v2->open($re, 'agent-a'));
        $this->expectException(\RuntimeException::class);
        $v2->open($re, 'agent-b'); // an den Agenten gebunden
    }

    public function testVaultRejectsBadRing(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ConfigVault('k1:zu-kurz');
    }

    public function testConfigValidationIsStrict(): void
    {
        foreach ([['topic' => 'x', 'instructions' => 'y', 'api_key' => 'sk-123'], ['topic' => 'x', 'instructions' => 'y', 'sources_allowlist' => ['localhost']],
            ['topic' => 'x', 'instructions' => 'y', 'refresh_minutes' => 1], ['topic' => 'x'], ['topic' => 'x', 'instructions' => 'y', 'provider' => 'evil']] as $bad) {
            try {
                PoolService::validateConfig($bad, 'research');
                self::fail('hätte abgelehnt werden müssen: ' . json_encode($bad));
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
        self::assertSame(['topic' => 'T', 'instructions' => 'I'], PoolService::validateConfig(['topic' => 'T', 'instructions' => 'I'], 'research'));
    }

    public function testStoredConfigIsEncryptedAndBundleIsAgeCiphertext(): void
    {
        $s = $this->svc();
        $this->mk($s, 'test-pool-a');
        $cipher = (string) $this->pdo->query("SELECT config_cipher FROM pool_agents WHERE name='test-pool-a'")->fetchColumn();
        self::assertStringNotContainsString('Recherchiere', $cipher);
        $b = $s->bundleFor(self::OID);
        self::assertNotNull($b);
        $raw = base64_decode($b['ciphertext'], true);
        self::assertStringStartsWith('age-encryption.org/v1', (string) $raw);
        self::assertStringNotContainsString('Recherchiere', (string) $raw);
        self::assertNull($s->bundleFor('99999999-2222-3333-4444-555555555555'));
    }

    public function testMembersMustBeRegisteredAndCyclesAreRejected(): void
    {
        $s = $this->svc();
        try {
            $this->mk($s, 'test-pool-a', [['kind' => 'mcp', 'name' => 'test-nicht-da']]);
            self::fail();
        } catch (\InvalidArgumentException) {
            self::assertTrue(true);
        }
        (new McpServers($this->pdo, fn() => new \DateTimeImmutable('now', new \DateTimeZone('UTC'))))->save('test-mcp', 'https://mcp.example.org/mcp', '', 'search', null);
        $this->mk($s, 'test-pool-a', [['kind' => 'mcp', 'name' => 'test-mcp']]);
        $s->save('test-pool-b', 'mcp', 'https://b.example.org/mcp', 'api://b', null, self::recipient(), [], [['kind' => 'agent', 'name' => 'test-pool-a']], null);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/Zyklus/');
        $s->save('test-pool-a', 'research', 'https://a.example.org/mcp', 'api://a', self::OID, self::recipient(), ['topic' => 'T', 'instructions' => 'I'], [['kind' => 'agent', 'name' => 'test-pool-b']], null);
    }

    public function testKeyExchangeNeedsHumanConfirmationAndPromotes(): void
    {
        $s = $this->svc();
        $id = $this->mk($s, 'test-pool-a');
        $new = self::recipient();
        $fp = $s->proposeKey(self::OID, $new);
        self::assertSame(1, $s->bundleFor(self::OID)['recipients']); // unbestätigt: nur alter Schlüssel
        self::assertFalse($s->promoteKey(self::OID, $fp));          // ohne Bestätigung keine Promotion
        try {
            $s->confirmNextKey($id, '0000 0000 0000 0000');
            self::fail();
        } catch (\InvalidArgumentException) {
            self::assertTrue(true);
        }
        $s->confirmNextKey($id, strtoupper($fp));
        self::assertSame(2, $s->bundleFor(self::OID)['recipients']); // Übergang: beide
        self::assertTrue($s->promoteKey(self::OID, $fp));
        self::assertSame(1, $s->bundleFor(self::OID)['recipients']);
        self::assertSame($new, $s->all()[0]['age_recipient'] ?? null);
    }

    public function testReencryptAllAfterRingRotation(): void
    {
        $old = ConfigVault::generateKeyEntry('k1');
        $this->mk($this->svc(new ConfigVault($old)), 'test-pool-a');
        $s2 = $this->svc(new ConfigVault(ConfigVault::generateKeyEntry('k2') . ',' . $old));
        self::assertSame(1, $s2->reencryptAll());
        self::assertSame(0, $s2->reencryptAll());
        self::assertNotNull($s2->bundleFor(self::OID));
    }
}
