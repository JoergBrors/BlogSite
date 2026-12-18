<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use PHPUnit\Framework\TestCase;

/** Regression: ProtectedRoutes::clock() liefert einen Closure (kein DateTime). Aufrufe wie $this->clock()->format() sind ein Laufzeitfehler. */
final class SourcePolicyTest extends TestCase
{
    public function testClockIsAlwaysInvokedBeforeUse(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/src/ProtectedRoutes.php');
        self::assertSame(0, preg_match_all('/\$this->clock\(\)->/', $src));
    }
}
