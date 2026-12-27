<?php
declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\Connect\ResearchProfile;
use PHPUnit\Framework\TestCase;

final class ResearchProfileTest extends TestCase
{
    public function testDefaultsAndValidation(): void
    {
        $d = ResearchProfile::defaults();
        $this->assertSame('adaptive', $d['mode']);
        $v = ResearchProfile::validate(['depth' => 'deep', 'mode' => 'no_ai', 'period' => '7d', 'budgetEur' => 2.5]);
        $this->assertSame('deep', $v['depth']);
        $this->assertSame('no_ai', $v['mode']);
    }

    public function testArticleFlagsAndTaskTextHasRealNewlines(): void
    {
        $r = ResearchProfile::validate(ResearchProfile::fromForm(['rs_article' => '1', 'rs_article_mode' => 'update']));
        $this->assertTrue($r['asResearch']);
        $this->assertTrue($r['update']);
        $this->assertFalse(ResearchProfile::validate([])['update']);
        $this->assertStringNotContainsString('\\n', ResearchProfile::taskFor('security')['instructions']);
        $this->assertStringContainsString("\n", ResearchProfile::taskFor('security')['instructions']);
    }

    public function testSlugTemplateRendersAndStaysStableForUpdateAndReplace(): void
    {
        $now = new \DateTimeImmutable('2026-12-27 10:00:00', new \DateTimeZone('UTC'));
        $new = ResearchProfile::validate(['slugTemplate' => 'radar-{datum}-{titel}', 'type' => 'security']);
        $this->assertSame('radar-2026-12-27-cyber-security-radar', ResearchProfile::slug($new, 'security-check', 'Cyber Security Radar', $now));
        $upd = ResearchProfile::validate(['articleMode' => 'update', 'type' => 'security']);
        $this->assertSame('security-check', ResearchProfile::slug($upd, 'security-check', 'Egal', $now));
        $rep = ResearchProfile::validate(['articleMode' => 'replace', 'slugTemplate' => '{typ}-radar-{jahr}', 'type' => 'security']);
        $this->assertSame('security-radar-2026', ResearchProfile::slug($rep, 'security-check', '', $now));
        $this->assertSame('security-radar-2026-w52', ResearchProfile::slug(ResearchProfile::validate(['slugTemplate' => '{typ}-radar-{kw}', 'type' => 'security']), 'x1', '', $now));
        foreach ([['articleMode' => 'update', 'slugTemplate' => 'a-{datum}'], ['articleMode' => 'replace', 'slugTemplate' => '{titel}'], ['slugTemplate' => '{unbekannt}'], ['slugTemplate' => 'Gross Schreibung'], ['slugTemplate' => str_repeat('a', 81)]] as $bad) {
            try {
                ResearchProfile::validate($bad);
                $this->fail('akzeptiert: ' . json_encode($bad));
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testLowDataWarning(): void
    {
        $deep24 = ['period' => '24h', 'depth' => 'deep'];
        $this->assertStringContainsString('nur 1 Eintrag', (string) ResearchProfile::lowWarning(1, $deep24));
        $this->assertStringContainsString('keine Einträge', (string) ResearchProfile::lowWarning(0, $deep24));
        $this->assertNull(ResearchProfile::lowWarning(10, $deep24));
        $this->assertNull(ResearchProfile::lowWarning(1, ['period' => 'since_last', 'depth' => 'deep']));
        $this->assertNull(ResearchProfile::lowWarning(3, ['period' => '7d', 'depth' => 'quick']));
    }

    public function testWebSearchFlagDefaultsOffAndIsBoolean(): void
    {
        $this->assertFalse(ResearchProfile::validate([])['webSearch']);
        $this->assertTrue(ResearchProfile::validate(ResearchProfile::fromForm(['rs_web' => '1']))['webSearch']);
        $this->expectException(\InvalidArgumentException::class);
        ResearchProfile::validate(['webSearch' => 'ja']);
    }

    public function testRejectsUnknownValues(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ResearchProfile::validate(['depth' => 'unbegrenzt']);
    }

    public function testEveryTypeExceptCustomHasItsOwnTask(): void
    {
        $t = ResearchProfile::tasks();
        foreach (array_keys(ResearchProfile::TYPES) as $k) {
            if ($k === 'custom') {
                $this->assertNull(ResearchProfile::taskFor($k));
                continue;
            }
            $this->assertArrayHasKey($k, $t, $k);
            $this->assertNotSame(ResearchProfile::GENERIC_TASK, $t[$k]['task']);
            $this->assertLessThanOrEqual(200, mb_strlen($t[$k]['task']));
            $this->assertStringContainsStringIgnoringCase('erfinde', $t[$k]['instructions']);
            $this->assertLessThanOrEqual(8000, mb_strlen($t[$k]['instructions']), $k);
            $this->assertStringContainsString('Recherchequalität', $t[$k]['instructions']);
        }
    }
}
