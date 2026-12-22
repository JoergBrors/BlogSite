<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\Editorial\LineDiff;
use PHPUnit\Framework\TestCase;

final class LineDiffTest extends TestCase
{
    public function testMarksAddedAndRemovedLines(): void
    {
        $rows = LineDiff::diff(['a', 'b', 'c'], ['a', 'x', 'c', 'd']);
        $ops = array_map(static fn(array $r): string => $r['op'] . $r['text'], $rows);
        $this->assertSame(['=a', '-b', '+x', '=c', '+d'], $ops);
    }

    public function testIdenticalTextHasNoChanges(): void
    {
        $rows = LineDiff::diff(['a', 'b'], ['a', 'b']);
        $this->assertSame([], array_filter($rows, static fn(array $r): bool => $r['op'] !== '='));
    }

    public function testContextCollapsesFarAwayUnchangedLines(): void
    {
        $a = range(1, 30);
        $b = $a;
        $b[15] = 'neu';
        $rows = LineDiff::withContext(LineDiff::diff(array_map('strval', $a), array_map('strval', $b)), 2);
        $this->assertContains('~', array_column($rows, 'op'));
        $this->assertLessThan(15, count($rows));
    }

    public function testEmptySidesAreHandled(): void
    {
        $this->assertSame(['+x'], array_map(static fn(array $r): string => $r['op'] . $r['text'], LineDiff::diff([], ['x'])));
    }
}
