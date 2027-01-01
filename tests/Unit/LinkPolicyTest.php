<?php

declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\Catalog\{CatalogSchema, LinkPolicy};
use PHPUnit\Framework\TestCase;

/** Eine Richtlinienregel für Server-Annahme und Replay; am Agent spiegelt sie deeplink.mjs (policyCheck). */
final class LinkPolicyTest extends TestCase
{
    private const LP = ['enabled' => true, 'hosts' => ['docs.example.org'], 'paths' => ['/docs']];

    public function testHostExactPathPrefixAndSchemeRules(): void
    {
        self::assertNull(LinkPolicy::check(self::LP, 'https://docs.example.org/docs/a'));
        self::assertSame('path_not_allowed', LinkPolicy::check(self::LP, 'https://docs.example.org/blog/a'));
        self::assertSame('host_not_allowed', LinkPolicy::check(self::LP, 'https://sub.docs.example.org/docs/a'));
        self::assertSame('invalid', LinkPolicy::check(self::LP, 'http://docs.example.org/docs/a'));
        self::assertSame('invalid', LinkPolicy::check(self::LP, 'https://u:p@docs.example.org/docs/a'));
        self::assertNull(LinkPolicy::check(['paths' => []] + self::LP, 'https://docs.example.org/anything'));
        self::assertSame('host_not_allowed', LinkPolicy::check(['enabled' => false] + self::LP, 'https://docs.example.org/docs/a'));
        self::assertSame('host_not_allowed', LinkPolicy::check(null, 'https://docs.example.org/docs/a'));
    }

    /** ADR-CATALOG-031 (M3): spiegelt deeplink.mjs (D02) – Ausschluss gewinnt, exakter Pfad ohne Präfixwirkung, Schrägstrich am Ende egal. */
    public function testExactPathsAndExcludeMirrorTheAgentRule(): void
    {
        $p = ['hosts' => ['www.gmm.example'], 'paths' => [], 'exactPaths' => ['/ergebnisse/2026'], 'exclude' => ['/ergebnisse/2026/intern'], 'enabled' => true];
        self::assertNull(LinkPolicy::check($p, 'https://www.gmm.example/ergebnisse/2026/'));
        self::assertSame('path_not_allowed', LinkPolicy::check($p, 'https://www.gmm.example/ergebnisse/2026/lauf-01'));
        $q = ['paths' => ['/ergebnisse/']] + $p;
        self::assertSame('excluded', LinkPolicy::check($q, 'https://www.gmm.example/ergebnisse/2026/intern/x'));
        self::assertNull(LinkPolicy::check($q, 'https://www.gmm.example/ergebnisse/2026/lauf-01'));
    }

    public function testSchemaAcceptsNewFieldsOnlyWhenValidAndKeepsOldPoliciesIdentical(): void
    {
        $old = CatalogSchema::linkPolicy(['enabled' => true, 'hosts' => ['www.gmm.example'], 'paths' => ['/x']]);
        self::assertSame(['enabled', 'hosts', 'paths', 'types', 'maxLinks', 'maxBytes'], array_keys($old), 'alte Richtlinien: keine neuen Schlüssel');
        $new = CatalogSchema::linkPolicy(['enabled' => true, 'hosts' => ['www.gmm.example'], 'types' => ['html', 'pdf'], 'exactPaths' => ['/a'], 'exclude' => ['/a/b'], 'maxDepth' => 2, 'maxRequests' => 30, 'maxTotalBytes' => 5_000_000, 'maxRunSeconds' => 60]);
        self::assertSame(['/a'], $new['exactPaths']);
        self::assertSame(2, $new['maxDepth']);
        self::assertSame(['html', 'pdf'], $new['types']);
        foreach ([['maxDepth' => 3], ['maxRequests' => 0], ['maxTotalBytes' => 10], ['maxRunSeconds' => 1000], ['exclude' => ['kein-slash']], ['exactPaths' => ['/a b']], ['types' => ['exe']]] as $bad) {
            try {
                CatalogSchema::linkPolicy(['enabled' => true, 'hosts' => ['www.gmm.example']] + $bad);
                self::fail('muss abgelehnt werden: ' . json_encode($bad));
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
