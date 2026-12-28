<?php
declare(strict_types=1);

namespace BlogSite\Agents;

use PDO;

/**
 * E-Mail-Benachrichtigung über offene Prüfaufgaben. Datenschutz: Empfänger kommen ausschließlich aus der Serverkonfiguration (Teampostfach,
 * keine Personenadressen in der Datenbank); die Nachricht enthält nur Anzahl und Link, nie Titel, Agentennamen, Inhalte oder Kennungen.
 * Jede Aufgabe löst je Art höchstens eine Nachricht aus (notification_log). Bei Versandfehler wird später erneut versucht.
 */
final class Notifier
{
    public const MAX_RECIPIENTS = 5;

    /** @param list<string> $to */
    public function __construct(
        private readonly PDO $pdo,
        private readonly Mailer $mailer,
        private readonly array $to,
        private readonly string $from,
        private readonly string $baseUrl,
        private readonly \Closure $now,
    ) {
    }

    /** @return list<string> gültige Adressen aus einer kommagetrennten Konfiguration (höchstens MAX_RECIPIENTS), sonst leer */
    public static function parseRecipients(?string $raw): array
    {
        $list = array_values(array_unique(array_filter(array_map('trim', explode(',', (string) $raw)))));
        foreach ($list as $a) {
            if (!filter_var($a, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n\x00<>]/', $a)) {
                return [];
            }
        }
        return count($list) > self::MAX_RECIPIENTS ? [] : $list;
    }

    /** Aus der Serverkonfiguration; null, wenn keine (gültigen) Empfänger oder kein Absender gesetzt sind. */
    public static function fromEnv(PDO $pdo, \Closure $now, ?Mailer $mailer = null): ?self
    {
        $to = self::parseRecipients(\BlogSite\Env::get('NOTIFY_MAIL_TO'));
        $from = (string) \BlogSite\Env::get('NOTIFY_MAIL_FROM');
        $url = (string) \BlogSite\Env::get('APP_URL');
        if (!$to || !filter_var($from, FILTER_VALIDATE_EMAIL) || !str_starts_with($url, 'https://')) {
            return null;
        }
        $mailer ??= MailerFactory::fromEnv();
        return $mailer ? new self($pdo, $mailer, $to, $from, $url, $now) : null;
    }

    private function ts(\DateTimeImmutable $t): string
    {
        return $t->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /** @return int Anzahl der Aufgaben, über die benachrichtigt wurde */
    public function notifyNew(): int
    {
        return $this->run('task_new', "state = 'open'", [], 'Neue Prüfaufgabe', '%d neue Prüfaufgabe(n) aus Agenten-Ergebnissen warten auf einen Redakteur.');
    }

    public function notifyOverdue(int $days = 3): int
    {
        return $this->run('task_overdue', "state = 'open' AND created_at < ?", [$this->ts(($this->now)()->modify("-{$days} days"))], 'Prüfaufgabe überfällig', '%d Prüfaufgabe(n) sind seit mehr als ' . $days . ' Tagen offen.');
    }

    /**
     * Meldet ablaufende oder abgelaufene Zertifikate (Ergebnis von SecretInventory::check). Je Zertifikat und Stufe (Warnung, kritisch, abgelaufen)
     * höchstens eine Nachricht. Inhalt: Bezeichnung und Restlaufzeit, nie Pfade, Fingerabdrücke oder Schlüsselmaterial.
     * @param list<array{name:string, status:string, days:?int, ref?:int}> $items
     * @return int Anzahl gemeldeter Zertifikate
     */
    public function notifySecrets(array $items): int
    {
        if (!$this->to) {
            return 0;
        }
        $lines = [];
        $claimed = [];
        $ins = $this->pdo->prepare('INSERT IGNORE INTO notification_log (kind, ref, sent_at) VALUES (?,?,?)');
        foreach ($items as $i) {
            if (!isset($i['ref'], $i['days']) || !in_array($i['status'], ['warn', 'critical'], true)) {
                continue;
            }
            $kind = isset($i['stage']) ? 'connect_' . $i['stage'] : ($i['days'] < 0 ? 'secret_exp' : ($i['status'] === 'critical' ? 'secret_crit' : 'secret_warn'));
            $ins->execute([$kind, $i['ref'], $this->ts(($this->now)())]);
            if ($ins->rowCount() === 1) {
                $claimed[] = [$kind, $i['ref']];
                $lines[] = '- ' . $i['name'] . ': ' . ($i['days'] < 0 ? 'ABGELAUFEN seit ' . (-$i['days']) . ' Tagen' : 'läuft in ' . $i['days'] . ' Tagen ab');
            }
        }
        if (!$claimed) {
            return 0;
        }
        $details = array_map(static fn(string $l): array => (($p = strpos($l, ': ')) !== false) ? [ltrim(substr($l, 0, $p), '- '), substr($l, $p + 2)] : ['Hinweis', ltrim($l, '- ')], $lines);
        $mail = MailTemplate::render('Zertifikat läuft ab', 'Mindestens ein Zertifikat benötigt Aufmerksamkeit. Ablauf der Erneuerung: docs/SECRET-ROTATION.md (Abschnitt 3).', $details, ['Verwaltung öffnen', rtrim($this->baseUrl, '/') . '/admin'], 'Diese Nachricht enthält bewusst keine Geheimnisse, Pfade oder Fingerabdrücke.');
        $sent = false;
        try {
            $sent = $this->deliver('[BlogSite] Zertifikat läuft ab', $mail);
        } catch (\Throwable $e) {
            error_log('BlogSite notify failed: ' . $e::class);
        }
        if (!$sent) {
            $del = $this->pdo->prepare('DELETE FROM notification_log WHERE kind = ? AND ref = ?');
            foreach ($claimed as [$k, $r]) {
                $del->execute([$k, $r]);
            }
            return 0;
        }
        return count($claimed);
    }

    /** @param array{text:string,html:string} $mail HTML mit Textalternative, wenn der Versandweg es kann; sonst nur Text */
    private function deliver(string $subject, array $mail): bool
    {
        return $this->mailer instanceof HtmlMailer
            ? $this->mailer->sendHtml($this->to, $this->from, $subject, $mail['text'], $mail['html'])
            : $this->mailer->send($this->to, $this->from, $subject, $mail['text']);
    }

    private function run(string $kind, string $cond, array $args, string $subject, string $text): int
    {
        if (!$this->to) {
            return 0;
        }
        $st = $this->pdo->prepare("SELECT id FROM review_tasks WHERE {$cond} AND id NOT IN (SELECT ref FROM notification_log WHERE kind = ?) ORDER BY id LIMIT 200");
        $st->execute([...$args, $kind]);
        $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        if (!$ids) {
            return 0;
        }
        // Zuerst belegen (verhindert Doppelversand bei gleichzeitigen Aufrufen), bei Fehler wieder freigeben.
        $claimed = [];
        $ins = $this->pdo->prepare('INSERT IGNORE INTO notification_log (kind, ref, sent_at) VALUES (?,?,?)');
        foreach ($ids as $id) {
            $ins->execute([$kind, $id, $this->ts(($this->now)())]);
            if ($ins->rowCount() === 1) {
                $claimed[] = $id;
            }
        }
        if (!$claimed) {
            return 0;
        }
        $link = rtrim($this->baseUrl, '/') . '/workspace/agenten';
        $in = implode(',', array_fill(0, count($claimed), '?'));
        $st2 = $this->pdo->prepare("SELECT COUNT(*) AS n, MIN(created_at) AS oldest, SUM(state = 'open') AS open_n FROM review_tasks WHERE id IN ($in)");
        $st2->execute($claimed);
        $agg = $st2->fetch() ?: [];
        $total = (int) $this->pdo->query("SELECT COUNT(*) FROM review_tasks WHERE state = 'open'")->fetchColumn();
        $details = [['In dieser Nachricht', (string) count($claimed) . ' Aufgabe(n)'], ['Insgesamt offen', (string) $total]];
        if (!empty($agg['oldest'])) {
            $details[] = ['Ältester Eingang', (string) $agg['oldest'] . ' UTC'];
        }
        $mail = MailTemplate::render($subject, sprintf($text, count($claimed)), $details, ['Prüfaufgaben öffnen', $link], 'Diese Nachricht enthält bewusst keine Inhalte, Titel oder Agentennamen. Du erhältst sie, weil du als Empfänger für Prüfaufgaben eingetragen bist.');
        $sent = false;
        try {
            $sent = $this->deliver('[BlogSite] ' . $subject, $mail);
        } catch (\Throwable $e) {
            error_log('BlogSite notify failed: ' . $e::class);
        }
        if (!$sent) {
            $del = $this->pdo->prepare('DELETE FROM notification_log WHERE kind = ? AND ref = ?');
            foreach ($claimed as $id) {
                $del->execute([$kind, $id]);
            }
            return 0;
        }
        return count($claimed);
    }
}
