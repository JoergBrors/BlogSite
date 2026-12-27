<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\Db;
use BlogSite\Env;
use PHPUnit\Framework\TestCase;

/** Die Tabellen der Intelligence-Plattform sind angelegt (Migrationen 038-042) und werden vom SHOW-TABLES-Backup erfasst. */
final class IntelligenceSchemaTest extends TestCase
{
    public function testTablesExist(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $names = Db::pdo()->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN);
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank.');
        }
        if (!in_array('ai_usage', $names, true)) {
            $this->markTestSkipped('Migration 042 nicht angewendet.');
        }
        foreach (['source_definitions', 'catalog_sources', 'evidence_records', 'technical_entities', 'technical_facts', 'technical_relationships', 'technical_documents', 'technical_document_sections', 'fact_evidence', 'ai_usage'] as $t) {
            $this->assertContains($t, $names, $t);
        }
    }
}
