<?php
declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\Connect\ResearchProfile;
use PHPUnit\Framework\TestCase;

/** ADR-AI-008/009: Einstellungen contextFormat und chapterMode (Standard = bisheriges Verhalten). */
final class ResearchProfileV3Test extends TestCase
{
    public function testDefaultsKeepOldBehaviour(): void
    {
        $d = ResearchProfile::validate([]);
        self::assertSame('legacy', $d['contextFormat']);
        self::assertSame('off', $d['chapterMode']);
        self::assertSame('legacy', ResearchProfile::defaults()['contextFormat']);
    }

    public function testValidValuesAreAccepted(): void
    {
        $d = ResearchProfile::validate(['contextFormat' => 'compact', 'chapterMode' => 'auto']);
        self::assertSame('compact', $d['contextFormat']);
        self::assertSame('auto', $d['chapterMode']);
        $f = ResearchProfile::validate(ResearchProfile::fromForm(['rs_ctx' => 'compact', 'rs_chapters' => 'auto']));
        self::assertSame(['compact', 'auto'], [$f['contextFormat'], $f['chapterMode']]);
    }

    public function testInvalidValuesAreRejected(): void
    {
        foreach ([['contextFormat' => 'json'], ['chapterMode' => 'ja'], ['chapterMode' => 1], ['contextFormat' => ['x']]] as $bad) {
            try {
                ResearchProfile::validate($bad);
                self::fail('muss abgelehnt werden: ' . json_encode($bad));
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }
}
