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

    /** F-08: gleiche Kennung in mehreren Quellen wird gemeinsam ausgewählt, das Limit bleibt hart. */
    public function testSelectGroupsSourceRecordsOfTheSameEntityWithinLimit(): void
    {
        Env::load(dirname(__DIR__, 2) . '/config');
        try {
            $pdo = Db::pdo();
            $pdo->query('SELECT 1 FROM catalog_item_identifiers LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('Keine Datenbank.');
        }
        $key = 'zz-select-entity';
        $pdo->prepare('DELETE FROM catalogs WHERE catalog_key = ?')->execute([$key]);
        try {
            $pdo->prepare("INSERT INTO catalogs (catalog_key, name, category, visibility, is_template, enabled, created_at, updated_at) VALUES (?, 'ZZ Entity', 'other', 'public', 0, 1, NOW(), NOW())")->execute([$key]);
            $cid = (int) $pdo->lastInsertId();
            $ins = $pdo->prepare("INSERT INTO catalog_records (catalog_id, source_id, external_id, catalog_version, title, published_at, retrieved_at, first_seen_at, content_hash) VALUES (?, ?, ?, 1, ?, ?, NOW(), NOW(), ?)");
            $idq = $pdo->prepare("INSERT INTO catalog_item_identifiers (record_id, id_type, id_value, rule_id) VALUES (?, 'cve', ?, 'r')");
            $recent = gmdate('Y-m-d H:i:s', time() - 3600);
            $old = gmdate('Y-m-d H:i:s', time() - 5 * 86400);
            for ($i = 0; $i < 10; $i++) { // neuere Einträge anderer Kennungen in Quelle b verdrängen sonst den Eintrag der gemeinsamen CVE
                $ins->execute([$cid, 'src-b', 'B-' . $i, 'B ' . $i, $recent, hash('sha256', 'b' . $i)]);
            }
            $ins->execute([$cid, 'src-a', 'CVE-2026-7777', 'A gemeinsame CVE', $recent, hash('sha256', 'a')]);
            $a = (int) $pdo->lastInsertId();
            $ins->execute([$cid, 'src-b', 'CVE-2026-7777', 'B gemeinsame CVE', $old, hash('sha256', 'bb')]);
            $b = (int) $pdo->lastInsertId();
            $ins->execute([$cid, 'src-c', 'CVE-2026-7777', 'C gemeinsame CVE', $old, hash('sha256', 'cc')]);
            $c = (int) $pdo->lastInsertId();
            foreach ([$a, $b, $c] as $id) { $idq->execute([$id, 'CVE-2026-7777']); }
            $kq = new KnowledgeQuery($pdo, static fn() => new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
            $rows = $kq->select([$key], gmdate('Y-m-d H:i:s', time() - 7 * 86400), 4);
            $this->assertCount(4, $rows, 'Limit bleibt hart');
            $sources = array_column(array_filter($rows, static fn($r) => $r['external_id'] === 'CVE-2026-7777'), 'source');
            sort($sources);
            $this->assertSame(['src-a', 'src-b', 'src-c'], $sources, 'alle Quellen-Datensätze derselben CVE gemeinsam, ohne Überschreiben');
            $this->assertCount(3, array_unique(array_column(array_filter($rows, static fn($r) => $r['external_id'] === 'CVE-2026-7777'), 'id')));
        } finally {
            $pdo->prepare('DELETE FROM catalogs WHERE catalog_key = ?')->execute([$key]);
        }
    }
}
