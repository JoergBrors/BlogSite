<?php

declare(strict_types=1);

namespace BlogSite\Editorial;

use BlogSite\Agents\ReviewTasks;
use BlogSite\Auth\Identity;
use PDO;

/**
 * Review und Freigabe von KI-Texten aus öffentlichen MCP-Aufträgen (ADR-CONNECT-014).
 * Ein Mensch liest die Vorschau, ergänzt die Angaben und gibt frei. Nur Publisher veröffentlichen; Agenten und MCP nie.
 */
final class PlainReview
{
    public const OPS = ['article.draft.request' => 'Entwurf', 'article.revise.request' => 'Überarbeitung'];
    /** Kennzeichen des Testadapters (runner/src/adapters/mock.mjs): solcher Platzhaltertext wird nie veröffentlicht. */
    public const MOCK_MARKER = 'Synthetischer Entwurf (Testadapter';

    /** Aufgaben ohne MCP-Auftrag stammen aus einer geplanten KI-Recherche-Komponente (Ergebnis im Klartext, Freigabe wie bei KI-Texten). */
    public static function isResearch(array $task): bool
    {
        return (string) ($task['job_op'] ?? '') === '' && empty($task['mcp_job_id']);
    }

    /** Freigabefähig: bestellter KI-Text oder Recherche-Ergebnis (Überprüfungsnotizen 'article.review.request' sind kein Text). */
    public static function reviewable(array $task): bool
    {
        return isset(self::OPS[(string) ($task['job_op'] ?? '')]) || self::isResearch($task);
    }

    public static function isMockText(string $text): bool
    {
        return str_contains($text, self::MOCK_MARKER);
    }

    public function __construct(private readonly PDO $pdo, private readonly Publishing $publishing, private readonly ReviewTasks $tasks, private readonly ?\BlogSite\Mcp\McpMedia $mcpMedia = null)
    {
    }

    /** Artikel mit dieser Adresse und Sprache, in jedem Status (für Anzeige und bewusstes Überschreiben). @return ?array{id:int,status:string,title:string,kind:string,published_at:?string} */
    public function clash(string $slug, string $lang): ?array
    {
        $st = $this->pdo->prepare('SELECT id, status, title, kind, published_at FROM articles WHERE slug = ? AND lang = ? ORDER BY (status = \'published\') DESC, id LIMIT 1');
        $st->execute([$slug, $lang]);
        $r = $st->fetch();
        return $r ? ['id' => (int) $r['id'], 'status' => (string) $r['status'], 'title' => (string) $r['title'], 'kind' => (string) $r['kind'], 'published_at' => $r['published_at'] !== null ? (string) $r['published_at'] : null] : null;
    }

    public static function slugify(string $s): string
    {
        $s = strtolower(strtr(trim($s), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss', 'Ä' => 'ae', 'Ö' => 'oe', 'Ü' => 'ue']));
        return substr(trim((string) preg_replace('/[^a-z0-9]+/', '-', $s), '-'), 0, 120);
    }

    /**
     * Vorschlagswerte für die Angaben zum Artikel aus Ergebnistext und Auftrag.
     * @param array<string,mixed> $task Aufgabe mit plain_text, job_op, job_payload
     * @return array{title:string,slug:string,lang:string,summary:string,topics:list<string>,sources:list<string>,body:string,existing:?int,existing_slug:?string,revise:bool,reactivate:bool,clash:?array,mock:bool}
     */
    public function defaults(array $task): array
    {
        $text = Manifest::canonical((string) ($task['plain_text'] ?? ''));
        $p = is_string($task['job_payload'] ?? null) ? (json_decode($task['job_payload'], true) ?: []) : [];
        $meta = ['title' => '', 'summary' => '', 'topics' => [], 'sources' => [], 'lang' => '', 'slug' => ''];
        $body = $text;
        if (str_starts_with($text, "---\n")) {
            try {
                $f = Frontmatter::parse($text);
                $meta = array_intersect_key($f['meta'], $meta) + $meta;
                $body = $f['body'];
            } catch (DraftRejected) { // ungültiges Frontmatter: Text unverändert lassen
            }
        }
        $body = ltrim($body, "\n");
        if ($meta['title'] === '' && preg_match('/^#\s+(.+?)\s*\n/', $body, $m) === 1) {
            $meta['title'] = trim($m[1], " #\t");
            $body = ltrim((string) substr($body, strlen($m[0])), "\n");
        }
        if ($meta['summary'] === '') {
            foreach (preg_split('/\n{2,}/', $body) ?: [] as $para) {
                $plain = trim((string) preg_replace('/[#>*_`\[\]\(\)!-]+/', ' ', $para));
                if (mb_strlen($plain) > 40) {
                    $meta['summary'] = mb_substr((string) preg_replace('/\s+/', ' ', $plain), 0, 280);
                    break;
                }
            }
        }
        $revise = ($task['job_op'] ?? '') === 'article.revise.request';
        $lang = strtolower((string) ($p['language'] ?? $meta['lang'] ?: 'de'));
        $lang = in_array($lang, \BlogSite\I18n::ALL, true) ? $lang : 'de';
        $slug = (string) ($p['slug'] ?? '');
        $existing = null;
        $reactivate = false;
        if ($revise && $slug !== '') {
            $e = $this->pdo->prepare("SELECT id FROM articles WHERE slug = ? AND lang = ? AND status = 'published'");
            $e->execute([$slug, $lang]);
            $existing = ($id = $e->fetchColumn()) === false ? null : (int) $id;
        }
        if ($slug === '' || !$revise) {
            $slug = $meta['slug'] !== '' ? (string) $meta['slug'] : self::slugify($meta['title'] !== '' ? $meta['title'] : (string) ($p['topic'] ?? ''));
        }
        $area = in_array((string) ($p['area'] ?? ''), ['blog', 'outside'], true) ? (string) $p['area'] : 'blog'; // vom MCP-Aufrufer vorgeschlagen; bei der Freigabe wählbar
        if (self::isResearch($task)) { // Recherche-Komponente: Ziel „KI-Recherche“ und fortlaufend aktualisierter Artikel (ADR-RESEARCH-005)
            $local = $this->localKey((string) ($task['agent_key'] ?? '')); // Agent-Schlüssel der Runtime (c<Verbindung>-<Komponente>) → Komponentenschlüssel
            $rp = $this->researchProfile($local);
            $area = !empty($rp['asResearch']) ? 'recherche' : 'blog';
            $mode = (string) ($rp['articleMode'] ?? (!empty($rp['update']) ? 'update' : 'new'));
            $tplSlug = \BlogSite\Connect\ResearchProfile::slug(\BlogSite\Connect\ResearchProfile::validateLenient($rp), $local, $meta['title'], new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
            if ($tplSlug !== '' && ($mode !== 'new' || trim((string) ($rp['slugTemplate'] ?? '')) !== '')) { // Namensvorlage der Komponente bestimmt die Adresse (Standard „neu“: Vorschlag aus dem Titel)
                $slug = $tplSlug;
            }
            if ($mode === 'update' || $mode === 'replace') { // gleicher Artikel: aktualisieren oder ersetzen (Text selbst entsteht am Agent)
                $c = $this->clash($slug, $lang); // jeder Status: ein archivierter Artikel unter dieser Adresse wird wieder aufgenommen und aktualisiert
                $existing = $c === null ? null : $c['id'];
                $revise = $existing !== null;
                $reactivate = $c !== null && $c['status'] !== 'published';
            }
        }
        return ['area' => $area, 'title' => (string) $meta['title'], 'slug' => $slug, 'lang' => $lang, 'summary' => (string) $meta['summary'], 'topics' => array_values((array) $meta['topics']),
            'sources' => array_values((array) $meta['sources']), 'body' => $body, 'existing' => $existing, 'existing_slug' => $existing !== null ? $slug : null, 'revise' => $revise, 'reactivate' => $reactivate, 'clash' => $revise && $existing !== null ? null : $this->clash($slug, $lang), 'mock' => self::isMockText($text)];
    }

    /** @throws DraftRejected wenn der Artikel seit der Basisversion des Auftrags (baseVersion/baseHash) verändert wurde */
    private function assertRevisionBase(string $jobId, int $articleId): void
    {
        $j = $this->pdo->prepare('SELECT payload FROM mcp_jobs WHERE id = ?');
        $j->execute([$jobId]);
        $p = json_decode((string) $j->fetchColumn(), true);
        if (!is_array($p) || empty($p['baseHash'])) {
            return; // Altauftrag ohne Basisangabe: Kompatibilitätspfad, die Freigabe durch einen Menschen bleibt die Kontrolle
        }
        $c = $this->pdo->prepare("SELECT body_md FROM articles WHERE id = ? AND status = 'published'");
        $c->execute([$articleId]);
        $md = $c->fetchColumn();
        $v = $this->pdo->prepare('SELECT version_no FROM article_versions WHERE article_id = ? AND is_current = 1 ORDER BY version_no DESC LIMIT 1');
        $v->execute([$articleId]);
        $ver = $v->fetchColumn();
        if ($md === false || !hash_equals((string) $p['baseHash'], hash('sha256', (string) $md)) || ($ver !== false && (int) ($p['baseVersion'] ?? 0) !== (int) $ver)) {
            throw new DraftRejected('Der Artikel wurde seit der Basisversion dieser Überarbeitung verändert (Versionskonflikt). Bitte zurückweisen und die Überarbeitung auf Basis des aktuellen Stands neu anfordern.');
        }
    }

    /** Komponentenschlüssel zu einem Agent-Schlüssel („c3994-security-check“ → „security-check“). */
    private function localKey(string $agentKey): string
    {
        $st = $this->pdo->prepare('SELECT local_key FROM agents WHERE agent_key = ?');
        $st->execute([$agentKey]);
        $k = $st->fetchColumn();
        return is_string($k) && $k !== '' ? $k : (string) preg_replace('/^c\d+-/', '', $agentKey);
    }

    /** Recherche-Profil der Komponente (aktuelle Version); leer, wenn unbekannt. @return array<string,mixed> */
    private function researchProfile(string $key): array
    {
        $st = $this->pdo->prepare('SELECT v.definition FROM workloads w JOIN workload_versions v ON v.workload_id = w.id AND v.version_no = w.current_version WHERE w.workload_key = ?');
        $st->execute([$key]);
        $def = json_decode((string) ($st->fetchColumn() ?: '{}'), true);
        return is_array($def) && is_array($def['research'] ?? null) ? $def['research'] : [];
    }

    /** @return list<string> vorhandene Themen */
    public function topics(): array
    {
        return array_map('strval', $this->pdo->query('SELECT name FROM topics ORDER BY name')->fetchAll(PDO::FETCH_COLUMN));
    }

    /** Baut den Veröffentlichungstext (Frontmatter + Text) aus den bestätigten Angaben. @param array<string,mixed> $m */
    public static function compose(array $m, string $body): string
    {
        $q = static fn(string $s): string => (string) json_encode($s, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $lines = ['---', 'title: ' . $q((string) $m['title']), 'slug: ' . $m['slug'], 'lang: ' . $m['lang'], 'area: ' . Areas::normalize((string) ($m['area'] ?? 'blog')), 'summary: ' . $q((string) $m['summary'])];
        $lines[] = 'topics:';
        foreach ((array) $m['topics'] as $t) {
            $lines[] = '  - ' . $q((string) $t);
        }
        $lines[] = 'sources:';
        foreach ((array) $m['sources'] as $s) {
            $lines[] = '  - ' . $q((string) $s);
        }
        $lines[] = 'ai_generated: true';
        $lines[] = '---';
        return implode("\n", $lines) . "\n" . $body . (str_ends_with($body, "\n") ? '' : "\n");
    }

    /** Übernimmt einen offenen KI-Text als bearbeitbaren Klartext-Entwurf des Redakteurs (Richtlinie 'Agent-Ergebnis übernehmen' = Klartext). @return string Entwurfs-ID */
    public function toDraft(Identity $actor, int $taskId): string
    {
        $task = $this->tasks->find($actor, $taskId);
        if ($task === null || (int) ($task['is_plain'] ?? 0) !== 1 || !self::reviewable($task) || $task['state'] !== 'open') {
            throw new DraftRejected('Diese Aufgabe ist nicht (mehr) offen oder kein bearbeitbarer KI-Text.');
        }
        $d = $this->defaults($task);
        $md = ArticleForm::compose(['title' => $d['title'] !== '' ? $d['title'] : 'Ohne Titel', 'slug' => $d['slug'] !== '' ? $d['slug'] : 'ohne-titel-' . substr(bin2hex(random_bytes(3)), 0, 6), 'lang' => $d['lang'],
            'summary' => $d['summary'], 'topics' => $d['topics'], 'sources' => $d['sources'], 'area' => $d['area'], 'ai' => true, 'body' => $d['body']]);
        $draft = $this->tasks->adopt($actor, $taskId, $md);
        $this->lastMarkdown = $md;
        return $draft;
    }

    private string $lastMarkdown = '';

    /** Übernimmt den KI-Text als Entwurf und reicht ihn sofort zur Prüfung ein (Prüfmodus). @return string Entwurfs-ID */
    public function toReview(Identity $actor, int $taskId): string
    {
        $draft = $this->toDraft($actor, $taskId);
        $this->publishing->submit($actor, $draft, Publishing::packageHash($this->lastMarkdown));
        return $draft;
    }

    /**
     * Veröffentlicht den Text einer offenen Aufgabe nach Freigabe. Bei einem Fehler bleibt die Aufgabe offen.
     * @param array<string,mixed> $in title, slug, lang, summary, topics[], new_topic, sources (Zeilen „Titel | https://…“)
     * @return array{slug:string,article_id:int,version:int}
     */
    public function publish(Identity $actor, int $taskId, array $in): array
    {
        $task = $this->tasks->find($actor, $taskId);
        if ($task === null || (int) ($task['is_plain'] ?? 0) !== 1 || !self::reviewable($task) || $task['state'] !== 'open') {
            throw new DraftRejected('Diese Aufgabe ist nicht (mehr) offen oder kein veröffentlichungsfähiger KI-Text.');
        }
        if (!$actor->can('publish')) {
            throw new WorkflowDenied('Veröffentlichen darf nur die Rolle Publisher.');
        }
        $d = $this->defaults($task);
        if ($d['mock']) {
            throw new DraftRejected('Dieser Text stammt vom Testadapter (Platzhalter ohne echten Inhalt) und wird nicht veröffentlicht. Stelle die Komponente auf ein echtes Providerprofil um und fordere den Text neu an.');
        }
        $topics = array_values(array_unique(array_filter(array_map('trim', array_merge((array) ($in['topics'] ?? []), [(string) ($in['new_topic'] ?? '')])), static fn($t) => $t !== '')));
        $sources = array_values(array_filter(array_map('trim', preg_split('/\R/', (string) ($in['sources'] ?? '')) ?: []), static fn($l) => $l !== ''));
        $meta = ['title' => trim((string) ($in['title'] ?? '')), 'slug' => $d['revise'] && $d['existing'] !== null ? $d['slug'] : trim((string) ($in['slug'] ?? '')),
            'lang' => $d['revise'] && $d['existing'] !== null ? $d['lang'] : strtolower(trim((string) ($in['lang'] ?? 'de'))), 'area' => Areas::normalize((string) ($in['area'] ?? $d['area'])), 'summary' => trim((string) ($in['summary'] ?? '')), 'topics' => $topics, 'sources' => $sources];
        if ($d['revise'] && $d['existing'] === null) {
            throw new DraftRejected('Der zu überarbeitende Artikel ist nicht (mehr) veröffentlicht. Bitte zurückweisen und einen neuen Entwurf anfordern.');
        }
        $edited = str_replace(["\r\n", "\r"], "\n", (string) ($in['body'] ?? ''));
        $body = trim($edited) !== '' ? $edited : $d['body']; // Text darf im Editor überarbeitet werden
        $media = [];
        $picked = array_values(array_filter(array_map('intval', (array) ($in['media'] ?? [])), static fn(int $i) => $i > 0));
        if ($picked !== [] && $this->mcpMedia !== null) {
            $b = $this->mcpMedia->bundleFor((string) $d['slug'], $picked);
            $media = $b['media'];
            $body = $b['front'] . rtrim($body) . "\n" . $b['back'];
        }
        $markdown = self::compose($meta, $body);
        if ($d['revise'] && $d['existing'] !== null && !empty($task['mcp_job_id'])) { // Revisionsschutz: die Basis der KI-Überarbeitung muss noch dem veröffentlichten Stand entsprechen
            $this->assertRevisionBase((string) $task['mcp_job_id'], (int) $d['existing']);
        }
        $this->tasks->claimForPublishing($actor, $taskId);
        try {
            $target = $d['revise'] ? $d['existing'] : null;
            $takeover = $d['revise'] && !empty($d['reactivate']);
            $overwrote = false;
            if ($target === null) { // neue Adresse: Kollision nur nach ausdrücklicher Bestätigung ersetzen (neue Version desselben Artikels, Historie bleibt)
                $c = $this->clash($meta['slug'], $meta['lang']);
                if ($c !== null) {
                    if (($in['overwrite'] ?? '') !== '1') {
                        throw new DraftRejected('Unter dieser Adresse gibt es bereits den Artikel „' . $c['title'] . '“ (' . $c['status'] . '). Wähle eine andere Adresse oder bestätige, dass du ihn ersetzen willst.');
                    }
                    if ($c['kind'] !== Areas::kind((string) $meta['area']) && ($in['overwrite_kind'] ?? '') !== '1') {
                        throw new DraftRejected('Der vorhandene Artikel liegt in einem anderen Bereich. Bestätige zusätzlich den Bereichswechsel.');
                    }
                    $target = $c['id'];
                    $takeover = true;
                    $overwrote = true;
                }
            }
            $r = $this->publishing->publishPlain($actor, $markdown, $target, $media, $takeover) + ['overwrote' => $overwrote];
            if ($picked !== [] && $this->mcpMedia !== null) {
                $this->mcpMedia->consume($picked);
            }
            if (!empty($task['mcp_job_id'])) { // Auftrag dauerhaft mit dem veröffentlichten Artikel verknüpfen (nur Metadaten)
                try {
                    (new \BlogSite\Mcp\Jobs($this->pdo, static fn() => new \DateTimeImmutable('now', new \DateTimeZone('UTC'))))->recordPublication((string) $task['mcp_job_id'], (int) $r['article_id'], isset($r['version']) ? (int) $r['version'] : null);
                } catch (\Throwable) {
                    // die Veröffentlichung selbst gilt; die Verknüpfung ist ein Zusatz
                }
            }
            return $r;
        } catch (\Throwable $e) {
            $this->tasks->reopen($taskId);
            throw $e;
        }
    }
}
