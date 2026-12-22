<?php
declare(strict_types=1);

namespace BlogSite\Mcp;

use BlogSite\Azure\QueueClient;
use PDO;

/**
 * Aufträge mit Zustandsmaschine (ADR-CONNECT-012): registered → enqueued → claimed → running → result_received → done | failed | poison.
 * Der Auftrag wird vor dem Senden dauerhaft registriert; ein fehlgeschlagenes Senden bleibt sichtbar und wird opportunistisch wiederholt
 * (bei Aufrufen, Agent-Sync und per Knopf – kein Cron). Mindestens einmal; Idempotenz über idempotency_key. Nutzdaten sind öffentliche Eingaben;
 * die Queue erhält nur neutrale Metadaten und die Job-ID.
 */
final class Jobs
{
    /** Erlaubte Operationen (Allowlist; die Runtime prüft zusätzlich lokal). */
    public const OPS = ['probe.ping', 'article.draft.request', 'article.revise.request', 'article.review.request'];
    public const MAX_PAYLOAD = 64000; // Platz für einen fertigen Artikeltext (markdown, bis 50000 Zeichen)
    public const MAX_SEND_ATTEMPTS = 8;
    private const NEXT = [
        'registered' => ['enqueued', 'failed'],
        'enqueued' => ['claimed', 'running', 'done', 'failed', 'poison'],
        'claimed' => ['running', 'result_received', 'done', 'failed', 'poison'],
        'running' => ['result_received', 'done', 'failed', 'poison'],
        'result_received' => ['done', 'failed'],
    ];

    /** @param \Closure():\DateTimeImmutable $now */
    public function __construct(private readonly PDO $pdo, private readonly \Closure $now)
    {
    }

    private function ts(?\DateTimeImmutable $t = null): string
    {
        return ($t ?? ($this->now)())->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /** @param array<string,mixed> $payload @return array{id:string,created:bool} @throws \InvalidArgumentException */
    public function register(int $group, string $op, array $payload, ?string $component, ?string $idemKey, string $by, int $ttl = 86400): array
    {
        $json = json_encode($payload === [] ? new \stdClass() : $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!in_array($op, self::OPS, true) || $json === false || strlen($json) > self::MAX_PAYLOAD) {
            throw new \InvalidArgumentException('Operation unbekannt oder Eingabe zu groß.');
        }
        if (($component !== null && preg_match('/^[a-z0-9][a-z0-9-]{1,27}$/', $component) !== 1) || ($idemKey !== null && preg_match('/^[A-Za-z0-9._:-]{8,80}$/', $idemKey) !== 1)) {
            throw new \InvalidArgumentException('Komponente oder Idempotenzschlüssel ungültig.');
        }
        if ($idemKey !== null) {
            $st = $this->pdo->prepare('SELECT id FROM mcp_jobs WHERE idempotency_key = ?');
            $st->execute([$idemKey]);
            if ($id = $st->fetchColumn()) {
                return ['id' => (string) $id, 'created' => false];
            }
        }
        $now = ($this->now)();
        $id = strtoupper(substr(bin2hex(random_bytes(13)), 0, 26));
        $this->pdo->prepare('INSERT INTO mcp_jobs (id, idempotency_key, group_id, operation, component, payload, created_by, expires_at, created_at) VALUES (?,?,?,?,?,?,?,?,?)')
            ->execute([$id, $idemKey, $group, $op, $component, $json, $by, $this->ts($now->modify('+' . max(60, min(604800, $ttl)) . ' seconds')), $this->ts($now)]);
        return ['id' => $id, 'created' => true];
    }

    /** Sendet die Metadaten-Nachricht. Fehler bleiben als „registered“ mit Backoff sichtbar. */
    public function dispatch(string $id, ?QueueClient $queue, ?string $queueName): bool
    {
        $j = $this->get($id);
        if (!$j || $j['state'] !== 'registered') {
            return false;
        }
        $now = ($this->now)();
        if (strtotime((string) $j['expires_at'] . ' UTC') <= $now->getTimestamp()) {
            $this->finish($id, 'failed', 'expired');
            return false;
        }
        try {
            if ($queue === null || $queueName === null) {
                throw new \RuntimeException('Keine Queue');
            }
            $queue->put($queueName, json_encode(['v' => 1, 'jobId' => $id, 'op' => $j['operation'], 'exp' => strtotime((string) $j['expires_at'] . ' UTC')], JSON_UNESCAPED_SLASHES));
            $this->pdo->prepare("UPDATE mcp_jobs SET state = 'enqueued', enqueued_at = ?, code = NULL, send_attempts = send_attempts + 1 WHERE id = ? AND state = 'registered'")->execute([$this->ts($now), $id]);
            return true;
        } catch (\Throwable) {
            $n = (int) $j['send_attempts'] + 1;
            if ($n >= self::MAX_SEND_ATTEMPTS) {
                $this->pdo->prepare("UPDATE mcp_jobs SET send_attempts = ?, state = 'failed', code = 'send_failed', finished_at = ? WHERE id = ? AND state = 'registered'")->execute([$n, $this->ts($now), $id]);
                return false;
            }
            $delay = min(3600, 30 * (2 ** $n)) + random_int(0, 15); // Backoff mit Jitter
            $this->pdo->prepare("UPDATE mcp_jobs SET send_attempts = ?, code = 'send_pending', next_send_at = ? WHERE id = ? AND state = 'registered'")->execute([$n, $this->ts($now->modify("+{$delay} seconds")), $id]);
            return false;
        }
    }

    /**
     * Opportunistisches Wiederholen fälliger Sendungen.
     * @param \Closure(int):array{0:?QueueClient,1:?string} $resolve Gruppe → [Client, Queue-Name]
     */
    public function retryDue(\Closure $resolve, int $limit = 5): int
    {
        $st = $this->pdo->prepare("SELECT id, group_id FROM mcp_jobs WHERE state = 'registered' AND (next_send_at IS NULL OR next_send_at <= ?) ORDER BY created_at LIMIT " . (int) $limit);
        $st->execute([$this->ts()]);
        $n = 0;
        foreach ($st->fetchAll() as $r) {
            [$q, $name] = $resolve((int) $r['group_id']);
            $n += $this->dispatch((string) $r['id'], $q, $name) ? 1 : 0;
        }
        return $n;
    }

    /** @return array<string,mixed>|null */
    public function get(string $id): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM mcp_jobs WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch() ?: null;
    }

    /** @return list<array<string,mixed>> */
    public function recent(int $limit = 50): array
    {
        return $this->pdo->query('SELECT j.id, j.operation, j.component, j.state, j.code, j.send_attempts, j.created_by, j.created_at, j.enqueued_at, j.finished_at, g.name AS grp FROM mcp_jobs j JOIN processing_groups g ON g.id = j.group_id ORDER BY j.created_at DESC LIMIT ' . (int) $limit)->fetchAll();
    }

    /** Zustandszähler für das Monitoring. @return array<string,int> */
    public function counts(): array
    {
        $out = [];
        foreach ($this->pdo->query('SELECT state, COUNT(*) AS n FROM mcp_jobs GROUP BY state')->fetchAll() as $r) {
            $out[(string) $r['state']] = (int) $r['n'];
        }
        return $out;
    }

    /**
     * Kennzahlen für das Monitoring: gemessen (aus der Datenbank), nicht geschätzt.
     * @return array{counts:array<string,int>,open:int,oldest_open_minutes:?int,send_pending:int,poison:int}
     */
    public function overview(): array
    {
        $c = $this->counts();
        $open = (int) array_sum(array_intersect_key($c, array_flip(['registered', 'enqueued', 'claimed', 'running', 'result_received'])));
        $o = $this->pdo->query("SELECT MIN(created_at) FROM mcp_jobs WHERE state IN ('registered','enqueued','claimed','running','result_received')")->fetchColumn();
        $pend = (int) $this->pdo->query("SELECT COUNT(*) FROM mcp_jobs WHERE state = 'registered' AND code IN ('send_pending','send_failed')")->fetchColumn();
        return ['counts' => $c, 'open' => $open, 'oldest_open_minutes' => $o ? (int) floor((($this->now)()->getTimestamp() - (int) strtotime((string) $o . ' UTC')) / 60) : null, 'send_pending' => $pend, 'poison' => $c['poison'] ?? 0];
    }

    /** Die Runtime holt Operation und Nutzdaten – nur wenn sie Mitglied der Gruppe ist. @return array{op:string,payload:array<string,mixed>,component:?string,expires:int}|null */
    public function claim(int $conn, string $id): ?array
    {
        $j = $this->get($id);
        if (!$j) {
            return null;
        }
        $m = $this->pdo->prepare('SELECT 1 FROM group_runtimes WHERE group_id = ? AND connection_id = ?');
        $m->execute([(int) $j['group_id'], $conn]);
        if (!$m->fetchColumn() || in_array($j['state'], ['done', 'failed', 'poison'], true)) {
            return null;
        }
        $exp = (int) strtotime((string) $j['expires_at'] . ' UTC');
        if ($exp <= ($this->now)()->getTimestamp()) {
            $this->finish($id, 'failed', 'expired');
            return null;
        }
        $this->pdo->prepare("UPDATE mcp_jobs SET state = IF(state IN ('registered','enqueued'), 'claimed', state), claimed_by = COALESCE(claimed_by, ?), claimed_at = COALESCE(claimed_at, ?) WHERE id = ?")->execute([$conn, $this->ts(), $id]);
        $payload = json_decode((string) $j['payload'], true) ?: [];
        if (in_array($j['operation'], ['article.revise.request', 'article.review.request'], true)) {
            $payload['article'] = $this->publicArticle($payload); // nur veröffentlichter, öffentlicher Text
        }
        $g = $this->pdo->prepare('SELECT mcp_plain FROM processing_groups WHERE id = ?');
        $g->execute([(int) $j['group_id']]);
        $plain = (new \BlogSite\Editorial\EncryptionPolicy($this->pdo))->mcpPlain((int) $g->fetchColumn() === 1);
        return ['delivery' => $j['operation'] !== 'probe.ping' && $plain ? 'plain' : 'encrypted', 'op' => (string) $j['operation'], 'payload' => $payload, 'component' => $j['component'], 'expires' => $exp];
    }

    /** Öffentlicher Text eines veröffentlichten Artikels für Überarbeitung/Review (gekürzt). @param array<string,mixed> $p @return array<string,mixed> */
    private function publicArticle(array $p): array
    {
        $st = $this->pdo->prepare("SELECT title, summary, body_text, lang, published_at FROM articles WHERE status = 'published' AND kind = ? AND slug = ? ORDER BY (lang = ?) DESC, id LIMIT 1");
        $st->execute([(string) ($p['kind'] ?? 'article'), (string) ($p['slug'] ?? ''), (string) ($p['language'] ?? '')]);
        $r = $st->fetch();
        if (!$r) {
            return ['missing' => true];
        }
        return ['title' => (string) $r['title'], 'summary' => (string) $r['summary'], 'text' => mb_substr((string) $r['body_text'], 0, 9000), 'truncated' => mb_strlen((string) $r['body_text']) > 9000, 'language' => (string) $r['lang'], 'publishedAt' => (string) $r['published_at']];
    }

    /** Statusmeldung der Runtime; unzulässige Übergänge werden ignoriert (idempotent). @return bool angewendet */
    public function report(int $conn, string $id, string $state, ?string $code): bool
    {
        $j = $this->get($id);
        if (!$j || ($j['claimed_by'] !== null && (int) $j['claimed_by'] !== $conn) || !in_array($state, ['running', 'result_received', 'done', 'failed', 'poison'], true)) {
            return false;
        }
        if ($j['state'] === $state) {
            return true;
        }
        if (!in_array($state, self::NEXT[$j['state']] ?? [], true)) {
            return false;
        }
        $code = $code !== null && preg_match('/^[a-z0-9_.:-]{1,40}$/', $code) === 1 ? $code : null;
        $final = in_array($state, ['done', 'failed', 'poison'], true);
        $this->pdo->prepare('UPDATE mcp_jobs SET state = ?, code = ?, claimed_by = COALESCE(claimed_by, ?), finished_at = ? WHERE id = ?')->execute([$state, $code, $conn, $final ? $this->ts() : null, $id]);
        return true;
    }

    public function finish(string $id, string $state, string $code): void
    {
        $this->pdo->prepare("UPDATE mcp_jobs SET state = ?, code = ?, finished_at = ? WHERE id = ? AND state NOT IN ('done','failed','poison')")->execute([$state, $code, $this->ts(), $id]);
    }

    /** Abbruch durch einen Berechtigten (noch nicht abgeschlossen). */
    public function cancel(string $id): void
    {
        $this->finish($id, 'failed', 'cancelled');
    }

    /**
     * Wiederholt einen abgeschlossen fehlgeschlagenen Auftrag als NEUEN Auftrag (gleiche Eingabe, aktuelle Komponente der Gruppe).
     * Ein neuer Auftrag ist nötig, weil die Runtime die alte Auftrags-ID als erledigt kennt und eine Wiederholung sonst als Duplikat verwirft.
     * @return string ID des neuen Auftrags @throws \InvalidArgumentException
     */
    public function retryAsNew(string $id, string $by): string
    {
        $st = $this->pdo->prepare('SELECT j.operation, j.payload, j.group_id, j.state, g.mcp_component FROM mcp_jobs j JOIN processing_groups g ON g.id = j.group_id WHERE j.id = ?');
        $st->execute([$id]);
        $j = $st->fetch();
        if (!$j || !in_array($j['state'], ['failed', 'poison'], true)) {
            throw new \InvalidArgumentException('Nur fehlgeschlagene Aufträge lassen sich wiederholen.');
        }
        $comp = (string) ($j['mcp_component'] ?? '');
        if ($comp === '') {
            throw new \InvalidArgumentException('Der Gruppe ist keine Komponente zugeordnet. Erst unter „Verarbeitungsgruppe festlegen“ eine Komponente eintragen.');
        }
        return $this->register((int) $j['group_id'], (string) $j['operation'], json_decode((string) $j['payload'], true) ?: [], $comp, null, $by)['id'];
    }

    /** Erneutes Senden eines fehlgeschlagenen Sendens. */
    public function resend(string $id): void
    {
        $this->pdo->prepare("UPDATE mcp_jobs SET state = 'registered', send_attempts = 0, next_send_at = NULL, code = NULL, finished_at = NULL WHERE id = ? AND code IN ('send_failed','send_pending') AND expires_at > ?")->execute([$id, $this->ts()]);
    }
}
