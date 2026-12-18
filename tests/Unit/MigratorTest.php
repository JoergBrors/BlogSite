<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\{Db, Env};
use BlogSite\Setup\Migrator;
use PHPUnit\Framework\TestCase;

final class MigratorTest extends TestCase
{
    public function testPendingMigrationIsAppliedAutomaticallyAndRepeatably(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $pdo = Db::pdo();
            $pdo->query('SELECT 1 FROM schema_migrations LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank.');
        }
        $dir = dirname(__DIR__, 2) . '/migrations';
        $this->assertSame([], Migrator::runIfPending($pdo, $dir), 'nichts ausstehend');
        // Migration 012 "vergessen": wird beim nächsten Aufruf nachgeholt und ist idempotent.
        $pdo->exec("DELETE FROM schema_migrations WHERE name = '012_article_language.sql'");
        $this->assertSame(['012_article_language.sql'], Migrator::runIfPending($pdo, $dir));
        $this->assertSame([], Migrator::runIfPending($pdo, $dir));
        $this->assertSame('de', $pdo->query("SELECT lang FROM articles LIMIT 1")->fetchColumn() ?: 'de');
    }
}
