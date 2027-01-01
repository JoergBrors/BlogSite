<?php

declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\Catalog\LinkPolicy;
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
}
