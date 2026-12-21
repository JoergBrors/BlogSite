<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\Admin\CertManager;
use BlogSite\Setup\ConfigWriter;
use PHPUnit\Framework\TestCase;

/** Regression: jede Zertifikatsart der Verwaltung muss ihre Pfad-Schlüssel (auch *_NEXT) in config/.env schreiben dürfen ("Schlüssel nicht erlaubt: AZURE_CERT_PATH"). */
final class CertKeysAllowedTest extends TestCase
{
    public function testEveryCertKindMayWriteItsPathKeys(): void
    {
        foreach (CertManager::WHICH as $which) {
            foreach (['CERT_PATH', 'KEY_PATH'] as $part) {
                foreach (['', '_NEXT'] as $next) {
                    $key = strtoupper($which) . '_' . $part . $next;
                    self::assertContains($key, ConfigWriter::KEYS, $key);
                }
            }
        }
    }
}
