<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Kompensierende Maßnahmen für die genehmigte Ausnahme „Datenbankbenutzer mit erweiterten Rechten“ (DB_ADMIN_EXCEPTION):
 * Der Code darf SQL nur über die zentrale Db-Schicht und nur mit festen oder parametrisierten Anweisungen ausführen.
 */
final class DbPolicyTest extends TestCase
{
    /** @return list<string> */
    private function phpFiles(string $dir): array
    {
        $out = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $f) {
            if ($f->getExtension() === 'php') {
                $out[] = str_replace('\\', '/', $f->getPathname());
            }
        }
        return $out;
    }

    public function testNoDynamicSqlInApplicationCode(): void
    {
        $root = dirname(__DIR__, 2);
        $allowed = ['src/Setup/Migrator.php']; // führt geprüfte Migrationsdateien aus, keine Eingaben
        $bad = [];
        foreach (array_merge($this->phpFiles($root . '/src'), $this->phpFiles($root . '/public'), $this->phpFiles($root . '/templates')) as $file) {
            $rel = substr($file, strlen(str_replace('\\', '/', $root)) + 1);
            if (in_array($rel, $allowed, true)) {
                continue;
            }
            foreach (file($file) as $n => $line) {
                if (preg_match('/->(query|exec|prepare)\((?:(?:"([^"]*)")|(?:\'([^\']*)\'))(.*)$/', $line, $m) !== 1) {
                    continue;
                }
                $literal = ($m[2] ?? '') . ($m[3] ?? '');
                $rest = $m[4] ?? '';
                // Interpolation nur für im Code gebaute Fragmente mit Platzhaltern ($cond, $cols); Verkettung nur mit (int)-Cast
                $interp = preg_replace('/\{?\$(cond|cols)\}?/', '', $literal) ?? $literal;
                $concat = preg_replace('/\.\s*\(int\)\s*[^.)]+/', '', explode(')->', $rest)[0]) ?? $rest;
                if (str_contains($interp, '$') || preg_match('/^\s*\.\s*\$/', $concat) === 1) {
                    $bad[] = $rel . ':' . ($n + 1);
                }
            }
        }
        self::assertSame([], $bad, 'Dynamisches SQL gefunden: ' . implode(', ', $bad));
    }

    public function testPdoIsCreatedOnlyInCentralLayerWithSafeOptions(): void
    {
        $root = dirname(__DIR__, 2);
        $hits = [];
        foreach (array_merge($this->phpFiles($root . '/src'), $this->phpFiles($root . '/public'), $this->phpFiles($root . '/templates')) as $f) {
            if (str_contains((string) file_get_contents($f), 'new PDO(')) {
                $hits[] = basename($f);
            }
        }
        sort($hits);
        // Wizard.php prüft nur die im Setup eingegebenen Zugangsdaten (Verbindungstest), nie Anwendungsabfragen.
        self::assertSame(['Db.php', 'Wizard.php'], $hits); // Db.php: Verbindung + Verbindungstest
        $db = (string) file_get_contents($root . '/src/Db.php');
        self::assertStringContainsString('ATTR_EMULATE_PREPARES => false', $db);
        self::assertStringContainsString('ERRMODE_EXCEPTION', $db);
    }
}
