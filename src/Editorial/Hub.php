<?php
declare(strict_types=1);

namespace BlogSite\Editorial;

use BlogSite\Auth\Identity;
use PDO;

/** Zahlen für die Reiter der Redaktion (nur Anzahl, keine Inhalte). */
final class Hub
{
    public static function hasReviewAssignments(Identity $id, PDO $pdo): bool
    {
        try {
            $s = $pdo->prepare("SELECT 1 FROM editorial_assignments WHERE kind = 'draft' AND user_oid = ? AND role = 'review' LIMIT 1");
            $s->execute([$id->oid]);
            return $s->fetchColumn() !== false;
        } catch (\Throwable) {
            return false;
        }
    }

    /** @return array{drafts:?int,review:?int,ki:?int,publish:?int,articles:?int} null = Reiter für diese Rolle nicht sichtbar */
    public static function counts(?Identity $id, PDO $pdo): array
    {
        $out = ['drafts' => null, 'review' => null, 'ki' => null, 'publish' => null, 'articles' => null];
        if ($id === null) {
            return $out;
        }
        try {
            $n = static function (string $sql, array $args = []) use ($pdo): int {
                $s = $pdo->prepare($sql);
                $s->execute($args);
                return (int) $s->fetchColumn();
            };
            if ($id->can('draft.create')) {
                $out['drafts'] = $n("SELECT COUNT(*) FROM drafts WHERE author_oid = ? AND status = 'DRAFT'", [$id->oid]);
            }
            if ($id->can('review.perform')) {
                $out['review'] = $n("SELECT COUNT(*) FROM drafts WHERE status = 'IN_REVIEW' AND (author_oid <> ? OR 1 = ?)", [$id->oid, \BlogSite\Env::get('SINGLE_PERSON_EXCEPTION') === '1' ? 1 : 0]);
            } elseif (self::hasReviewAssignments($id, $pdo)) {
                $out['review'] = $n("SELECT COUNT(*) FROM drafts d JOIN editorial_assignments x ON x.kind = 'draft' AND x.ref = d.id AND x.user_oid = ? AND x.role = 'review' WHERE d.status = 'IN_REVIEW' AND d.author_oid <> ?", [$id->oid, $id->oid]);
            }
            if ($id->can('freigabe.view')) {
                $out['ki'] = $n("SELECT COUNT(*) FROM review_tasks t JOIN agent_results r ON r.id = t.result_id WHERE t.state = 'open' AND r.is_plain = 1");
            }
            if ($id->can('publish')) {
                $out['publish'] = $n("SELECT COUNT(*) FROM drafts WHERE status = 'APPROVED'");
            }
            if ($id->can('draft.create')) {
                $out['articles'] = $n("SELECT COUNT(*) FROM articles WHERE status = 'published'");
            }
        } catch (\Throwable) { // Anzeige darf nie scheitern
        }
        return $out;
    }
}
