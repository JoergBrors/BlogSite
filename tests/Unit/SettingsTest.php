<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\Admin\Settings;
use BlogSite\Setup\ConfigWriter;
use PHPUnit\Framework\TestCase;

final class SettingsTest extends TestCase
{
    public function testEveryFieldIsWritable(): void
    {
        foreach (array_keys(Settings::FIELDS) as $k) {
            self::assertContains($k, ConfigWriter::KEYS, $k);
        }
        self::assertSame('secret', Settings::FIELDS['SMTP_PASS'][2]); // schreibgeschütztes Geheimnis, nie angezeigt
        self::assertNotContains('ENTRA_KEY_PATH', array_keys(Settings::FIELDS));
    }

    public function testValidValuesAreAcceptedAndOnlyChangesReturned(): void
    {
        $r = Settings::validate(['DB_HOST' => 'rdbms.strato.de', 'DB_PORT' => '3306', 'APP_URL' => 'https://brors.org', 'DB_ADMIN_EXCEPTION' => '1', 'AUDIT_RETENTION_DAYS' => '180', 'NOTIFY_MAIL_TO' => 'a@example.org, b@example.org'],
            ['DB_HOST' => 'rdbms.strato.de', 'DB_PORT' => '3306']);
        self::assertSame([], $r['errors']);
        self::assertSame(['APP_URL', 'AUDIT_RETENTION_DAYS', 'NOTIFY_MAIL_TO', 'DB_ADMIN_EXCEPTION'], array_values(array_intersect(['APP_URL', 'AUDIT_RETENTION_DAYS', 'NOTIFY_MAIL_TO', 'DB_ADMIN_EXCEPTION'], $r['changed'])));
        self::assertArrayNotHasKey('DB_HOST', $r['values']);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('bad')]
    public function testInvalidValuesAreRejected(string $key, string $value): void
    {
        $r = Settings::validate([$key => $value], []);
        self::assertArrayHasKey($key, $r['errors']);
        self::assertArrayNotHasKey($key, $r['values']);
    }

    public static function bad(): array
    {
        return [['APP_URL', 'http://example.org'], ['APP_URL', 'https://a.org/pfad'], ['APP_URL', 'javascript:alert(1)'], ['DB_PORT', '0'], ['DB_PORT', 'abc'], ['DB_NAME', 'a;drop'],
            ['DB_HOST', 'host name'], ['ENTRA_TENANT_ID', 'kaputt'], ['AUDIT_RETENTION_DAYS', '30'], ['AUDIT_ARCHIVE_RETENTION_DAYS', '100'], ['SESSION_REVALIDATE_SECONDS', '10'],
            ['NOTIFY_MAIL_TO', 'a@example.org,b'], ['NOTIFY_MAIL_TRANSPORT', 'ftp'], ['APP_TIMEZONE', 'Mars/Base'], ['AGENT_API_AUDIENCE', 'ftp://x'], ['MAIL_CERT_PATH', '../../etc/passwd'], ['MAIL_KEY_PATH', 'config/certs/../x.key'], ['MAIL_CERT_PATH', 'public/x.crt'], ['MAIL_KEY_PATH', '/var/www/public/x.key'], ['DB_USER', "a\nb"]];
    }

    public function testSecretEmptyKeepsAndNewIsReturnedButNeverRequiredToMatch(): void
    {
        self::assertArrayNotHasKey('DB_PASS', Settings::validate(['DB_PASS' => ''], ['DB_PASS' => 'alt'])['values']);
        self::assertArrayNotHasKey('SMTP_PASS', Settings::validate(['SMTP_PASS' => ''], ['SMTP_PASS' => 'alt'])['values']);
        self::assertSame('p!ss', Settings::validate(['SMTP_PASS' => 'p!ss'], [])['values']['SMTP_PASS']);
        self::assertSame('neu-geheim', Settings::validate(['DB_PASS' => 'neu-geheim'], ['DB_PASS' => 'alt'])['values']['DB_PASS']);
    }

    public function testUncheckedBoolClearsIt(): void
    {
        self::assertSame('', Settings::validate(['DB_ADMIN_EXCEPTION' => '0'], ['DB_ADMIN_EXCEPTION' => '1'])['values']['DB_ADMIN_EXCEPTION']);
    }

    /** Regression: Pflichtfelder, die leer abgeschickt werden und schon leer sind, dürfen das Speichern anderer Felder nicht verhindern. */
    public function testEmptyUnchangedRequiredFieldsDoNotBlockOtherChanges(): void
    {
        $post = ['DB_HOST' => '', 'DB_NAME' => '', 'DB_USER' => '', 'APP_URL' => '', 'ENTRA_TENANT_ID' => '', 'NOTIFY_MAIL_TO' => 'a@example.org', 'SMTP_HOST' => 'smtp.office365.com'];
        $r = Settings::validate($post, []);
        self::assertSame([], $r['errors']);
        self::assertSame(['NOTIFY_MAIL_TO', 'SMTP_HOST'], $r['changed']);
        // Leeren eines vorhandenen Pflichtwerts bleibt verboten
        self::assertArrayHasKey('DB_HOST', Settings::validate(['DB_HOST' => ''], ['DB_HOST' => 'x'])['errors']);
    }
}
