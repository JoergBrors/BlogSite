<?php
declare(strict_types=1);

use BlogSite\Connect\Hints;
use PHPUnit\Framework\TestCase;

final class HintsTest extends TestCase
{
    public function testMissingRecipientsNeedsSetup(): void
    {
        $this->assertSame(['no_recipients'], Hints::health(['name' => 'x']));
        $this->assertSame(['no_recipients'], Hints::health(['recipients' => []]));
        $this->assertSame([], Hints::health(['recipients' => ['age1' . str_repeat('q', 58)]]));
    }

    public function testFriendlyLabelsKeepUnknownCodes(): void
    {
        $this->assertSame('Kein Verschlüsselungsempfänger eingerichtet', Hints::label('no_recipients'));
        $this->assertSame('irgendein_code', Hints::label('irgendein_code'));
        $this->assertSame('', Hints::label(null));
        $this->assertNotNull(Hints::describe('secret_missing'));
        $this->assertNull(Hints::describe('unbekannt'));
    }
}
