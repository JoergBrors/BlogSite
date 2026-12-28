<?php

declare(strict_types=1);

namespace BlogSite\Subscriptions;

use BlogSite\Agents\MailTemplate;
use PDO;

/**
 * E-Mail-Abonnements (ADR-PUBLIC-007): Double-Opt-in, je Mail ein Empfänger, keine Tracking-Pixel, Abmeldung löscht die Adresse.
 * Der Versand läuft über einen Closure (Empfänger, Betreff, Mail), damit Tests und Versandwege austauschbar bleiben.
 */
final class Subscriptions
{
    public const AREAS = ['recherche', 'blog', 'outside'];
    public const BATCH = 100;
    private const PENDING_DAYS = 3;

    /** @param \Closure(string,string,array{text:string,html:string}):bool $send @param \Closure(string):string $short Adresse → Kurzadresse */
    public function __construct(private readonly PDO $pdo, private readonly string $baseUrl, private readonly \Closure $send, private readonly ?\Closure $short = null, private readonly ?\Closure $now = null, private readonly string $secret = '')
    {
    }

    private function ts(): string
    {
        return ($this->now ? ($this->now)() : new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /** Stabiler Prüfwert je Abonnement (HMAC über Kennung und Adressprüfwert): alte Mails behalten gültige Links, es wird kein Token gespeichert. */
    private function tokenFor(int $id, string $emailSha): string
    {
        return substr(hash_hmac('sha256', 'sub|' . $id . '|' . $emailSha, $this->secret), 0, 48);
    }

    private function abs(string $path): string
    {
        return rtrim($this->baseUrl, '/') . $path;
    }

    public static function validEmail(string $e): bool
    {
        return strlen($e) <= 190 && !preg_match('/[\r\n\x00,<>;\s]/', $e) && filter_var($e, FILTER_VALIDATE_EMAIL) !== false;
    }

    /** Immer dieselbe neutrale Antwort (verrät nicht, ob die Adresse schon bekannt ist). @throws \InvalidArgumentException bei ungültiger Eingabe */
    public function subscribe(string $email, string $area, string $lang): void
    {
        $email = strtolower(trim($email));
        if (!self::validEmail($email) || !in_array($area, self::AREAS, true)) {
            throw new \InvalidArgumentException('Bitte eine gültige E-Mail-Adresse und einen Bereich wählen.');
        }
        $lang = $lang === 'en' ? 'en' : 'de';
        $this->pdo->prepare('DELETE FROM subscriptions WHERE status = ? AND created_at < ?')->execute(['pending', (new \DateTimeImmutable($this->ts()))->modify('-' . self::PENDING_DAYS . ' days')->format('Y-m-d H:i:s')]);
        $sha = hash('sha256', $email);
        $s = $this->pdo->prepare('SELECT id, status FROM subscriptions WHERE email_sha = ? AND area = ?');
        $s->execute([$sha, $area]);
        $row = $s->fetch();
        if ($row && $row['status'] === 'active') {
            return; // bereits aktiv: nichts senden, nichts verraten
        }
        if ($row) {
            $this->pdo->prepare('UPDATE subscriptions SET lang = ?, created_at = ? WHERE id = ?')->execute([$lang, $this->ts(), $row['id']]);
            $id = (int) $row['id'];
        } else {
            $this->pdo->prepare('INSERT INTO subscriptions (email, email_sha, area, lang, token_hash, status, created_at) VALUES (?,?,?,?,?,?,?)')->execute([$email, $sha, $area, $lang, '', 'pending', $this->ts()]);
            $id = (int) $this->pdo->lastInsertId();
        }
        $token = $this->tokenFor($id, $sha);
        $de = $lang !== 'en';
        $mail = MailTemplate::render(
            $de ? 'Bitte Abonnement bestätigen' : 'Please confirm your subscription',
            $de ? 'Du hast neue Artikel aus dem Bereich „' . self::areaName($area, true) . '“ angefordert. Ohne Bestätigung wird nichts gesendet; die Anfrage verfällt nach ' . self::PENDING_DAYS . ' Tagen.' : 'You requested new articles from “' . self::areaName($area, false) . '”. Nothing is sent without confirmation; the request expires after ' . self::PENDING_DAYS . ' days.',
            [[$de ? 'Bereich' : 'Area', self::areaName($area, $de)], [$de ? 'Adresse' : 'Address', $email]],
            [$de ? 'Abonnement bestätigen' : 'Confirm subscription', $this->abs('/abo/bestaetigen?t=' . $id . '.' . $token)],
            $de ? 'Wenn du das nicht warst, ignoriere diese Nachricht; es wird dann nichts gespeichert, was über diese Anfrage hinausgeht.' : 'If this was not you, ignore this message.',
        );
        ($this->send)($email, $de ? 'Bitte Abonnement bestätigen' : 'Please confirm your subscription', $mail);
    }

    public static function areaName(string $area, bool $de): string
    {
        return ['recherche' => $de ? 'KI-Recherche' : 'AI research', 'blog' => $de ? 'Technischer Blog' : 'Technical blog', 'outside' => $de ? 'Persönlicher Blog' : 'Personal blog'][$area] ?? $area;
    }

    /** @return ?array{id:int,status:string,area:string,lang:string} Zeile zum Token (Prüfwert wird zeitkonstant verglichen) */
    public function byToken(string $t): ?array
    {
        if (!preg_match('/^(\d{1,9})\.([0-9a-f]{48})$/', $t, $m)) {
            return null;
        }
        $s = $this->pdo->prepare('SELECT id, status, area, lang, email_sha FROM subscriptions WHERE id = ?');
        $s->execute([(int) $m[1]]);
        $r = $s->fetch();
        if (!$r || $this->secret === '' || !hash_equals($this->tokenFor((int) $r['id'], (string) $r['email_sha']), $m[2])) {
            return null;
        }
        return ['id' => (int) $r['id'], 'status' => (string) $r['status'], 'area' => (string) $r['area'], 'lang' => (string) $r['lang']];
    }

    public function confirm(string $t): bool
    {
        $r = $this->byToken($t);
        if (!$r) {
            return false;
        }
        $this->pdo->prepare("UPDATE subscriptions SET status = 'active', confirmed_at = ? WHERE id = ?")->execute([$this->ts(), $r['id']]);
        return true;
    }

    public function unsubscribe(string $t): bool
    {
        $r = $this->byToken($t);
        if (!$r) {
            return false;
        }
        $this->pdo->prepare('DELETE FROM subscription_sent WHERE subscription_id = ?')->execute([$r['id']]);
        $this->pdo->prepare('DELETE FROM subscriptions WHERE id = ?')->execute([$r['id']]);
        return true;
    }

    /**
     * Meldet einen veröffentlichten Artikel allen aktiven Abonnenten des Bereichs (gleiche Sprache), höchstens BATCH je Aufruf.
     * @return int Anzahl gesendeter Nachrichten
     */
    public function notifyArticle(string $slug, string $lang): int
    {
        $a = $this->pdo->prepare("SELECT id, slug, lang, kind, title, summary, published_at, ai_assisted FROM articles WHERE slug = ? AND lang = ? AND status = 'published' AND is_test_data = 0");
        $a->execute([$slug, $lang]);
        $art = $a->fetch();
        if (!$art) {
            return 0;
        }
        $area = ['research' => 'recherche', 'outside' => 'outside'][(string) $art['kind']] ?? 'blog';
        $q = $this->pdo->prepare("SELECT s.id, s.email, s.lang FROM subscriptions s WHERE s.status = 'active' AND s.area = ? AND s.lang = ? AND NOT EXISTS (SELECT 1 FROM subscription_sent x WHERE x.subscription_id = s.id AND x.article_id = ?) ORDER BY s.id LIMIT " . self::BATCH);
        $q->execute([$area, (string) $art['lang'], (int) $art['id']]);
        $url = $this->abs('/' . ['recherche' => 'recherche', 'outside' => 'outside', 'blog' => 'blog'][$area] . '/' . $art['slug']);
        $short = $this->short ? ($this->short)($url) : $url;
        $n = 0;
        foreach ($q->fetchAll() as $sub) {
            $claim = $this->pdo->prepare('INSERT INTO subscription_sent (subscription_id, article_id, sent_at) VALUES (?,?,?)');
            try {
                $claim->execute([$sub['id'], $art['id'], $this->ts()]);
            } catch (\PDOException) {
                continue; // parallel bereits belegt
            }
            $token = $this->tokenFor((int) $sub['id'], hash('sha256', (string) $sub['email']));
            $de = $sub['lang'] !== 'en';
            $mail = MailTemplate::render(
                (string) $art['title'],
                (string) ($art['summary'] ?? '') !== '' ? (string) $art['summary'] : ($de ? 'Neuer Artikel veröffentlicht.' : 'New article published.'),
                array_values(array_filter([[$de ? 'Bereich' : 'Area', self::areaName($area, $de)], [$de ? 'Veröffentlicht' : 'Published', substr((string) $art['published_at'], 0, 10)], (int) $art['ai_assisted'] === 1 ? [$de ? 'Hinweis' : 'Note', $de ? 'KI-gestützt erstellt und von einem Menschen geprüft' : 'AI-assisted, reviewed by a person'] : null])),
                [$de ? 'Artikel lesen' : 'Read article', $short],
                ($de ? 'Du erhältst diese Nachricht, weil du „' . self::areaName($area, true) . '“ abonniert hast. Abmelden: ' : 'You receive this because you subscribed to “' . self::areaName($area, false) . '”. Unsubscribe: ') . $this->abs('/abo/abmelden?t=' . $sub['id'] . '.' . $token),
            );
            if (($this->send)((string) $sub['email'], (string) $art['title'], $mail)) {
                $n++;
            } else {
                $this->pdo->prepare('DELETE FROM subscription_sent WHERE subscription_id = ? AND article_id = ?')->execute([$sub['id'], $art['id']]);
            }
        }
        return $n;
    }

    /** Versandweg aus der Serverkonfiguration (wie die Prüfaufgaben-Mails); null, wenn keine Mail eingerichtet ist. */
    public static function fromEnv(PDO $pdo): ?self
    {
        $from = (string) \BlogSite\Env::get('NOTIFY_MAIL_FROM');
        $base = (string) \BlogSite\Env::get('APP_URL');
        $mailer = \BlogSite\Agents\MailerFactory::fromEnv();
        if (!$mailer || !filter_var($from, FILTER_VALIDATE_EMAIL) || !str_starts_with($base, 'https://')) {
            return null;
        }
        $send = static fn(string $to, string $subject, array $mail): bool => $mailer instanceof \BlogSite\Agents\HtmlMailer
            ? $mailer->sendHtml([$to], $from, $subject, $mail['text'], $mail['html'])
            : $mailer->send([$to], $from, $subject, $mail['text']);
        return new self($pdo, $base, $send, static fn(string $u): string => \BlogSite\ShortLinks\ShortLinks::shorten($pdo, $u), null, (string) \BlogSite\Env::get('APP_SECRET', ''));
    }
}
