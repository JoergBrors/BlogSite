<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\ProtectedRoutes;
use PHPUnit\Framework\TestCase;

/** Regression: der Abschluss (Schritt 13) sendet ein POST; fehlte der Pfad in der Liste, antwortete App mit 405. */
final class SetupPostRoutesTest extends TestCase
{
    public function testAllSetupStepsAcceptPostIncludingFinish(): void
    {
        foreach (range(1, 13) as $n) {
            self::assertTrue(ProtectedRoutes::allowsPost(sprintf('/setup/step/%02d', $n)), "Schritt $n");
        }
        self::assertFalse(ProtectedRoutes::allowsPost('/setup/step/14'));
        self::assertFalse(ProtectedRoutes::allowsPost('/setup/step/00'));
    }
}
