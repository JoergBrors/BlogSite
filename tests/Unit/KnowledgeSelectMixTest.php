<?php

declare(strict_types=1);

namespace BlogSite\Tests\Unit;

use BlogSite\Db;
use BlogSite\Env;
use BlogSite\Knowledge\KnowledgeQuery;
use PHPUnit\Framework\TestCase;

/** Auswahl für Recherchen: liefert die Kennung der Quelle (CVE) und mischt die Quellen, statt eine große Quelle bevorzugen zu lassen. Eigener Test-Catalog, wird aufgeräumt. */
final class KnowledgeSelectMixTest extends TestCase
{
    public function testSelectReturnsExternalIdAndMixesSources(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $pdo = Db::pdo();
            $pdo->query('SELECT 1 FROM catalog_records LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank.');
        }
        $key = 'zz-select-mix';
        $pdo->prepare('DELETE FROM catalogs WHERE catalog_key = ?')->execute([$key]);
        try {
            $pdo->prepare("INSERT INTO catalogs (catalog_key, name, category, visibility, is_template, enabled, created_at, updated_at) VALUES (?, 'ZZ Mix', 'other', 'public', 0, 1, NOW(), NOW())")->execute([$key]);
            $cid = (int) $pdo->lastInsertId();
            $ins = $pdo->prepare("INSERT INTO catalog_records (catalog_id, source_id, external_id, catalog_version, title, published_at, retrieved_at, first_seen_at, content_hash) VALUES (?, ?, ?, 1, ?, ?, NOW(), NOW(), ?)");
            $recent = gmdate('Y-m-d H:i:s', time() - 3600);
            for ($i = 0; $i < 20; $i++) {
                $ins->execute([$cid, 'advisories', 'GHSA-' . $i, 'Advisory ' . $i, $recent, hash('sha256', 'a' . $i)]);
            }
            $ins->execute([$cid, 'cisa-kev', 'CVE-2026-0001', 'KEV Eintrag', gmdate('Y-m-d H:i:s', time() - 86400), hash('sha256', 'k')]);
            $ins->execute([$cid, 'msrc', 'CVE-2026-0002', 'MSRC Eintrag', gmdate('Y-m-d H:i:s', time() - 90000), hash('sha256', 'm')]);

            $rows = (new KnowledgeQuery($pdo, static fn() => new \DateTimeImmutable("now", new \DateTimeZone("UTC"))))->select([$key], gmdate('Y-m-d H:i:s', time() - 7 * 86400), 6);
            $ids = array_column($rows, 'external_id');
            $this->assertContains('CVE-2026-0001', $ids);
            $this->assertContains('CVE-2026-0002', $ids);
            $this->assertCount(6, $rows);
        } finally {
            $pdo->prepare('DELETE FROM catalogs WHERE catalog_key = ?')->execute([$key]);
        }
    }
}
