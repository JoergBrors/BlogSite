<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\View;
use PHPUnit\Framework\TestCase;

/** Rendert templates/wissen.php (Knowledge Browser, M12): keine PHP-Meldungen, Escaping, Tabellen mit Überschriften, kein Inline-Style. */
final class KnowledgeBrowserRenderTest extends TestCase
{
    private function render(array $v): string
    {
        set_error_handler(static function (int $no, string $msg): bool {
            throw new \ErrorException($msg, 0, $no);
        });
        try {
            return View::render('wissen', $v + ['cats' => [['key' => 'tst-x', 'name' => 'Test <b>']], 'sel' => 'tst-x', 'tab' => 'uebersicht', 'data' => []]);
        } finally {
            restore_error_handler();
        }
    }

    public function testEveryTabRendersWithEscapingAndNoInlineStyles(): void
    {
        $fact = ['factType' => 'standing', 'naturalKey' => '2026|1', 'values' => ['rider' => '<script>x</script>'], 'revision' => 2, 'conflict' => true, 'verification' => 'extracted', 'validUntil' => null, 'provenance' => ['sourceId' => 'gmm', 'observedAt' => '2027-01-01 10:00:00', 'sources' => []]];
        $sets = [
            'uebersicht' => ['statistics' => ['records' => 3, 'enrichments' => 1, 'documents' => 2, 'factsCurrent' => 5, 'factConflicts' => 1, 'factsByType' => ['standing' => 5], 'lastFactUpdate' => null]],
            'fakten' => ['total' => 30, 'offset' => 0, 'nextOffset' => 25, 'catalog' => 'tst-x', 'items' => [$fact]],
            'dokumente' => ['total' => 1, 'offset' => 0, 'nextOffset' => null, 'catalog' => 'tst-x', 'items' => [['title' => '<i>T</i>', 'url' => 'https://a.example/x', 'type' => 'pdf', 'dataClass' => null, 'revision' => 1, 'extractionStatus' => null, 'indexStatus' => null, 'sections' => 2, 'tables' => 1, 'fetchedAt' => '2027-01-01 09:00:00']]],
            'anreicherung' => ['total' => 1, 'offset' => 0, 'nextOffset' => null, 'catalog' => 'tst-x', 'items' => [['recordId' => 4, 'ruleId' => 'r1', 'type' => 'http', 'data' => ['a' => '<b>'], 'provenance' => ['sources' => ['https://a.example'], 'fetchedAt' => '2027-01-01 09:00:00']]]],
            'aenderungen' => ['total' => 1, 'offset' => 0, 'nextOffset' => null, 'catalog' => 'tst-x', 'documentsChanged' => 1, 'items' => [['factType' => 'standing', 'naturalKey' => 'k', 'revision' => 1, 'change' => 'new', 'conflict' => false, 'updatedAt' => '2027-01-01 09:00:00']]],
        ];
        foreach ($sets as $tab => $data) {
            $html = $this->render(['tab' => $tab, 'data' => $data + ['tab' => $tab]]);
            self::assertStringNotContainsString('<script>x', $html, $tab);
            self::assertStringNotContainsString('<b>T', $html);
            self::assertStringNotContainsString(' style=', $html, $tab);
            self::assertSame(substr_count($html, '<table'), substr_count($html, '<caption'), $tab . ': jede Tabelle hat eine Beschriftung');
            self::assertMatchesRegularExpression('/<label for="wk-catalog"/', $html);
        }
        self::assertStringContainsString('Weitere anzeigen', $this->render(['tab' => 'fakten', 'data' => $sets['fakten'] + ['tab' => 'fakten']]));
        self::assertStringContainsString('Wähle einen Catalog', $this->render(['sel' => '']));
    }

    public function testAdapterHealthPageRendersAndNeverClaimsReadyWithoutReport(): void
    {
        set_error_handler(static function (int $no, string $msg): bool {
            throw new \ErrorException($msg, 0, $no);
        });
        try {
            $info = [['runtime' => 1, 'name' => 'Dev <x>', 'agentVersion' => '0.2.8', 'buildCommit' => 'abcdef1234567', 'registryVersion' => 3, 'engineRev' => 'e1', 'lastContact' => '2027-01-01 09:00:00', 'meta' => ['stale' => true]], ['runtime' => 2, 'name' => 'Alt', 'agentVersion' => null, 'buildCommit' => null, 'lastContact' => null, 'meta' => []]];
            $html = View::render('adapter-gesundheit', ['info' => $info, 'health' => [1 => ['health' => 'unknown', 'degraded' => [], 'notBound' => ['pdf.table']]],
                'list' => [['runtime' => 1, 'name' => 'Dev <x>', 'adapters' => [['id' => 'pdf.table', 'type' => 'extract', 'version' => '1.0.0', 'supported' => true, 'health' => 'ready']]], ['runtime' => 2, 'name' => 'Alt', 'adapters' => []]]]);
        } finally {
            restore_error_handler();
        }
        self::assertStringNotContainsString('Dev <x>', $html);
        self::assertStringContainsString('nicht gemeldet', $html);
        self::assertStringContainsString('Meldung veraltet', $html);
        self::assertSame(substr_count($html, '<table'), substr_count($html, '<caption'));
        self::assertStringNotContainsString(' style=', $html);
    }
}
