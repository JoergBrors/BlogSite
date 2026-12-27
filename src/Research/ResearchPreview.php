<?php
declare(strict_types=1);

namespace BlogSite\Research;

use BlogSite\Connect\ResearchProfile;
use BlogSite\Knowledge\KnowledgeQuery;
use PDO;

/**
 * Testlauf-Vorschau (ADR-RESEARCH-003): rechnet nur lesend auf der Wissensbasis, ruft nie eine KI auf und speichert nichts.
 * Kosten: nur gemessene Werte früherer KI-Läufe; es gibt keine Preise im Code, daher keine Hochrechnung in Euro.
 */
final class ResearchPreview
{
    public function __construct(private readonly PDO $pdo, private readonly \Closure $now)
    {
    }

    /**
     * @param list<string> $catalogs @param array<string,mixed> $profile validiertes Profil
     * @return array<string,mixed>
     */
    public function compute(array $catalogs, array $profile): array
    {
        $now = ($this->now)()->getTimestamp();
        $span = ['24h' => 86400, '7d' => 7 * 86400, '30d' => 30 * 86400, 'since_last' => 30 * 86400][$profile['period']] ?? 30 * 86400;
        $limit = ResearchProfile::DEPTH_ITEMS[$profile['depth']] ?? 25;
        $items = (new KnowledgeQuery($this->pdo, $this->now))->select($catalogs, gmdate('Y-m-d H:i:s', $now - $span), $limit);
        $chars = 0;
        $facts = 0;
        $evidence = 0;
        foreach ($items as $i) {
            $chars += mb_strlen((string) $i['title']) + mb_strlen((string) ($i['url'] ?? '')) + 20;
            foreach ($i['facts'] as $f) {
                $chars += mb_strlen((string) $f['predicate'] . (string) $f['value']) + 4;
                $facts++;
            }
            $evidence += (int) $i['evidence'];
        }
        $needsAi = $items !== [] && $profile['mode'] !== 'no_ai';
        $h = $this->pdo->prepare("SELECT COUNT(*) AS n, AVG(cost_cents) AS avg_c, MAX(cost_cents) AS max_c FROM ai_usage WHERE ai_mode = 'live' AND cost_cents IS NOT NULL");
        $h->execute();
        $hist = $h->fetch() ?: [];
        $n = (int) ($hist['n'] ?? 0);
        return [
            'items' => count($items), 'facts' => $facts, 'evidence' => $evidence, 'tokensEst' => (int) ceil($chars / 4),
            'titles' => array_map(static fn($i) => (string) $i['title'], array_slice($items, 0, 5)),
            'outcome' => $items === [] ? 'none' : ($needsAi ? 'ai' : 'rules'),
            'measuredRuns' => $n, 'measuredAvgCents' => $n > 0 ? (int) round((float) $hist['avg_c']) : null, 'measuredMaxCents' => $n > 0 ? (int) $hist['max_c'] : null,
            'budgetEur' => $profile['budgetEur'], 'warning' => ResearchProfile::lowWarning(count($items), $profile),
        ];
    }
}
