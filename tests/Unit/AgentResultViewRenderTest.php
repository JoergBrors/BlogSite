<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\View;
use PHPUnit\Framework\TestCase;

/** Rendert templates/agenten-ergebnis.php für Review und Überarbeitung: Kontext, nur passende Aktionen, keine PHP-Meldungen. */
final class AgentResultViewRenderTest extends TestCase
{
    /** @param array<string,mixed> $over */
    private function render(array $over): string
    {
        $task = array_replace(['id' => 9, 'result_id' => 4, 'state' => 'open', 'assigned_to' => null, 'assigned_at' => null, 'draft_id' => null, 'dismiss_code' => null, 'created_at' => '2026-12-22 01:00:00', 'resolved_at' => null,
            'mcp_job_id' => '01HZZZZZZZZZZZZZZZZZZZZZZZ', 'agent_key' => 'redaktion', 'bytes' => 2048, 'cipher_sha256' => str_repeat('ab', 32), 'job_op' => 'article.review.request',
            'job_payload' => json_encode(['slug' => 'mein-artikel', 'kind' => 'blog', 'language' => 'de', 'focus' => 'facts'])], $over);
        set_error_handler(static function (int $no, string $msg): bool {
            throw new \ErrorException($msg, 0, $no);
        });
        try {
            return View::render('agenten-ergebnis', ['identity' => (object) ['oid' => 'u1'], 'csrf' => 'x', 'task' => $task]);
        } finally {
            restore_error_handler();
        }
    }

    public function testReviewShowsContextAndReviewDoneButNotAdopt(): void
    {
        $html = $this->render([]);
        foreach (['Review (Prüfhinweise)', 'mein-artikel', 'Fakten', 'Review abgearbeitet', 'Chiffrat laden', 'class="help"'] as $t) {
            self::assertStringContainsString($t, $html);
        }
        self::assertStringNotContainsString('Als Entwurf übernehmen', $html);
        self::assertStringNotContainsString('<option>geprueft', $html);
    }

    public function testRevisionShowsInstructionAndAdopt(): void
    {
        $html = $this->render(['job_op' => 'article.revise.request', 'job_payload' => json_encode(['slug' => 'x', 'instruction' => 'bitte kürzen <b>'])]);
        self::assertStringContainsString('Überarbeitung', $html);
        self::assertStringContainsString('bitte kürzen &lt;b&gt;', $html, 'Eingabe wird maskiert');
        self::assertStringContainsString('Als Entwurf übernehmen', $html);
        self::assertStringNotContainsString('Review abgearbeitet</button>', $html);
    }

    public function testResultWithoutJobStillRenders(): void
    {
        $html = $this->render(['job_op' => null, 'job_payload' => null, 'mcp_job_id' => null]);
        self::assertStringContainsString('kein MCP-Auftrag', $html);
    }
}
