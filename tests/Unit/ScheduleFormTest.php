<?php
declare(strict_types=1);

use BlogSite\Connect\ConfigService as CS;
use PHPUnit\Framework\TestCase;

/** Grafischer Zeitplaneditor (ADR-UX-004): Formularwerte → Zeitplan, verständliche Zusammenfassung. */
final class ScheduleFormTest extends TestCase
{
    private function form(array $o): array
    {
        return CS::definitionFromForm($o + ['dname' => 'x', 'task' => 't', 'instructions' => 'i', 'provider' => 'mock'])['schedule'];
    }

    public function testMultipleWeekdaysBecomeCronWithSundayAsZero(): void
    {
        $s = $this->form(['skind' => 'weekly', 'stime' => '08:30', 'sday' => ['5', '1', '3'], 'stz' => 'Europe/Berlin']);
        $this->assertSame(['kind' => 'cron', 'cron' => '30 8 * * 1,3,5', 'timezone' => 'Europe/Berlin'], $s);
        $this->assertSame('30 8 * * 0,1', $this->form(['skind' => 'weekly', 'stime' => '08:30', 'sday' => ['7', '1']])['cron']);
        $this->assertSame(['kind' => 'weekly', 'time' => '09:00', 'weekday' => 2], $this->form(['skind' => 'weekly', 'stime' => '09:00', 'sday' => ['2']]));
        $this->assertSame(3, $this->form(['skind' => 'weekly', 'stime' => '09:00', 'sweekday' => '3'])['weekday'], 'ohne Auswahl bleibt das alte Feld gültig');
    }

    public function testSummaryIsHumanReadable(): void
    {
        $this->assertSame('Jeden Mo, Mi, Fr um 08:00 Uhr, Zeitzone Europe/Berlin', CS::scheduleText(['kind' => 'cron', 'cron' => '0 8 * * 1,3,5', 'timezone' => 'Europe/Berlin']));
        $this->assertSame('Stündlich', CS::scheduleText(['kind' => 'interval', 'minutes' => 60]));
        $this->assertSame('Alle 6 Stunden', CS::scheduleText(['kind' => 'interval', 'minutes' => 360]));
        $this->assertSame('Alle 5 Minuten', CS::scheduleText(['kind' => 'interval', 'minutes' => 5]));
        $this->assertSame('Täglich um 07:15 Uhr, Zeitzone Europe/Berlin', CS::scheduleText(['kind' => 'daily', 'time' => '07:15']));
        $this->assertSame('Jeden Montag um 06:00 Uhr, Zeitzone UTC', CS::scheduleText(['kind' => 'weekly', 'weekday' => 1, 'time' => '06:00', 'timezone' => 'UTC']));
        $this->assertSame('Nur manuell', CS::scheduleText(['kind' => 'manual']));
        $this->assertStringStartsWith('Cron: */7 * * * *', CS::scheduleText(['kind' => 'cron', 'cron' => '*/7 * * * *']));
    }

    public function testSelectedRecipientKeysAreMerged(): void
    {
        $k = 'age1' . str_repeat('q', 58);
        $d = CS::definitionFromForm(['dname' => 'x', 'task' => 't', 'instructions' => 'i', 'provider' => 'mock', 'recipient_keys' => [$k], 'recipients' => $k . "\n" . 'age1' . str_repeat('p', 58)]);
        $this->assertSame([$k, 'age1' . str_repeat('p', 58)], $d['recipients']);
    }
}
