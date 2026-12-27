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
