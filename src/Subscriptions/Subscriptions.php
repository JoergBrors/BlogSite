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
    public const E_EMAIL = 1;
    public const E_NONE = 2;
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

    /** Suchwert der Adresse: HMAC mit dem Server-Geheimnis (kein einfacher Hash, der sich per Wörterbuch erraten ließe). */
    private function shaOf(string $email): string
    {
        return hash_hmac('sha256', 'sub-email|' . $email, $this->secret);
    }

    private function key(): string
    {
        return hash_hmac('sha256', 'sub-email-key-v1', $this->secret, true);
    }

    /** Die Adresse muss zum Versand lesbar bleiben (ein Hash allein reicht dafür nicht): verschlüsselt gespeichert (libsodium, Schlüssel aus APP_SECRET). */
    private function seal(string $email): string
    {
        $n = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return 'v1:' . base64_encode($n . sodium_crypto_secretbox($email, $n, $this->key()));
    }

    private function open(string $stored): ?string
    {
        if (!str_starts_with($stored, 'v1:')) {
            return null;
        }
        $raw = base64_decode(substr($stored, 3), true);
        if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return null;
        }
        $p = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $this->key());
        return $p === false ? null : $p;
    }

    private function abs(string $path): string
    {
        return rtrim($this->baseUrl, '/') . $path;
    }

    public static function validEmail(string $e): bool
    {
        return strlen($e) <= 190 && !preg_match('/[\r\n\x00,<>;\s]/', $e) && filter_var($e, FILTER_VALIDATE_EMAIL) !== false;
    }

    /** Ein Bereich; siehe subscribeAreas(). @throws \InvalidArgumentException bei ungültiger Eingabe */
    public function subscribe(string $email, string $area, string $lang): void
    {
        $this->subscribeAreas($email, [$area], $lang);
    }

    /**
     * Mehrere Bereiche mit EINER Bestätigungsmail; der Bestätigungslink aktiviert alle offenen Anfragen dieser Adresse.
     * Immer dieselbe neutrale Antwort (verrät nicht, ob die Adresse schon bekannt ist).
     * @param list<string> $areas
     * @throws \InvalidArgumentException bei ungültiger Eingabe
     */
    public function subscribeAreas(string $email, array $areas, string $lang): void
    {
        $this->subscribeSelection($email, $areas, [], $lang);
    }

    /**
     * Bereiche und/oder Themen (Thema = Bereich blog|outside plus Themenname); eine Bestätigungsmail für alles.
     * @param list<string> $areas @param list<array{0:string,1:string}> $topics
     * @throws \InvalidArgumentException bei ungültiger Eingabe
     */
    public function subscribeSelection(string $email, array $areas, array $topics, string $lang, ?string $articleTitle = null, ?string $articleSlug = null): void
    {
        $email = strtolower(trim($email));
        $areas = array_values(array_unique(array_filter($areas, 'is_string')));
        $items = [];
        foreach ($areas as $a) {
            $items[] = [$a, ''];
        }
        $known = $this->pdo->prepare('SELECT COUNT(*) FROM topics WHERE name = ?');
        foreach (array_slice($topics, 0, 20) as [$ta, $tn]) {
            $known->execute([$tn]);
            if (!in_array($ta, ['blog', 'outside'], true) || mb_strlen($tn) > 100 || (int) $known->fetchColumn() === 0) {
                continue; // unbekanntes Thema: auslassen (der Rest der Auswahl bleibt gültig)
            }
            $items[] = [$ta, $tn];
        }
        if ($articleSlug !== null && preg_match('/^[a-z0-9][a-z0-9-]{0,99}$/', $articleSlug) === 1) {
            $ka = $this->pdo->prepare("SELECT COUNT(*) FROM articles WHERE slug = ? AND status = 'published' AND is_test_data = 0");
            $ka->execute([$articleSlug]);
            if ((int) $ka->fetchColumn() > 0) {
                $items[] = [self::ARTICLE, $articleSlug];
            }
        }
        if (!self::validEmail($email)) {
            throw new \InvalidArgumentException('Bitte eine gültige E-Mail-Adresse eingeben.', self::E_EMAIL);
        }
        if ($items === [] || array_diff($areas, self::AREAS) !== []) {
            throw new \InvalidArgumentException('Bitte mindestens einen Bereich oder ein Thema wählen.', self::E_NONE);
        }
        $lang = $lang === 'en' ? 'en' : 'de';
        $this->pdo->prepare('DELETE FROM subscriptions WHERE status = ? AND created_at < ?')->execute(['pending', (new \DateTimeImmutable($this->ts()))->modify('-' . self::PENDING_DAYS . ' days')->format('Y-m-d H:i:s')]);
        if ($this->secret === '') {
            throw new \RuntimeException('APP_SECRET fehlt.');
        }
        $sha = $this->shaOf($email);
        $ids = [];
        $areaNames = [];
        $topicNames = [];
        $articleNames = [];
        foreach ($items as [$area, $topic]) {
            $s = $this->pdo->prepare('SELECT id, status FROM subscriptions WHERE email_sha = ? AND area = ? AND topic = ?');
            $s->execute([$sha, $area, $topic]);
            $row = $s->fetch();
            if ($row && $row['status'] === 'active') {
                continue; // bereits aktiv: nichts senden, nichts verraten
            }
            if ($row) {
                $this->pdo->prepare('UPDATE subscriptions SET lang = ?, created_at = ? WHERE id = ?')->execute([$lang, $this->ts(), $row['id']]);
                $ids[] = (int) $row['id'];
            } else {
                $this->pdo->prepare('INSERT INTO subscriptions (email, email_sha, area, topic, lang, token_hash, status, created_at) VALUES (?,?,?,?,?,?,?,?)')->execute([$this->seal($email), $sha, $area, $topic, $lang, '', 'pending', $this->ts()]);
                $ids[] = (int) $this->pdo->lastInsertId();
            }
            if ($area === self::ARTICLE) {
                $articleNames[] = $this->labelOf($area, $topic, $lang !== 'en', $lang);
            } elseif ($topic === '') {
                $areaNames[] = self::areaName($area, $lang !== 'en');
            } else {
                $topicNames[] = self::label($area, $topic, $lang !== 'en');
            }
        }
        if ($ids === []) {
            return;
        }
        $id = $ids[0];
        $token = $this->tokenFor($id, $sha);
        $de = $lang !== 'en';
        $rows = [];
        if ($areaNames !== []) {
            $rows[] = [$de ? 'Ganze Bereiche' : 'Whole areas', implode(', ', $areaNames)];
        }
        if ($topicNames !== []) {
            $rows[] = [$de ? 'Themen' : 'Topics', implode(', ', $topicNames)];
        }
        if ($articleNames !== []) {
            $rows[] = [$de ? 'Nur dieser Artikel' : 'Only this article', implode(', ', $articleNames)];
        } elseif ($articleTitle !== null && $articleTitle !== '') {
            $rows[] = [$de ? 'Ausgelöst vom Artikel' : 'Started from article', mb_substr($articleTitle, 0, 120)];
        }
        $rows[] = [$de ? 'Du erhältst' : 'You will receive', $articleNames !== [] && $areaNames === [] && $topicNames === [] ? ($de ? 'eine Mail, wenn dieser Artikel aktualisiert wird, mit Abbestellknopf' : 'an e-mail when this article is updated, with an unsubscribe button') : ($de ? 'eine Mail je neuem Artikel, mit Abbestellknopf' : 'one e-mail per new article, with an unsubscribe button')];
        $rows[] = [$de ? 'Adresse' : 'Address', $email];
        $mail = MailTemplate::render(
            $de ? 'Bitte Abonnement bestätigen' : 'Please confirm your subscription',
            $de ? 'Das hast du ausgewählt. Mit dem Button bestätigst du alles auf einmal; ohne Bestätigung wird nichts gesendet, die Anfrage verfällt nach ' . self::PENDING_DAYS . ' Tagen.' : 'This is what you selected. The button confirms everything at once; nothing is sent without confirmation and the request expires after ' . self::PENDING_DAYS . ' days.',
            $rows,
            [$de ? 'Abonnement bestätigen' : 'Confirm subscription', $this->abs('/abo/bestaetigen?t=' . $id . '.' . $token)],
            $de ? 'Wenn du das nicht warst, ignoriere diese Nachricht; es wird dann nichts gespeichert, was über diese Anfrage hinausgeht.' : 'If this was not you, ignore this message.',
        );
        ($this->send)($email, $de ? 'Bitte Abonnement bestätigen' : 'Please confirm your subscription', $mail);
    }

    /**
     * Selbstbedienung: schickt für jedes Abonnement der Adresse eine Mail mit Abmeldelink. Antwortet nie, ob die Adresse bekannt ist.
     * @throws \InvalidArgumentException bei ungültiger Adresse
     */
    public function requestUnsubscribe(string $email, string $lang): void
    {
        $email = strtolower(trim($email));
        if (!self::validEmail($email)) {
            throw new \InvalidArgumentException('Bitte eine gültige E-Mail-Adresse angeben.');
        }
        if ($this->secret === '') {
            throw new \RuntimeException('APP_SECRET fehlt.');
        }
        $s = $this->pdo->prepare('SELECT id, area, topic, lang, email_sha FROM subscriptions WHERE email_sha = ? ORDER BY area, topic, id LIMIT 50');
        $s->execute([$this->shaOf($email)]);
        $rows = $s->fetchAll();
        if ($rows === []) {
            return; // nichts verraten, nichts senden
        }
        $de = $rows[0]['lang'] !== 'en';
        $details = array_map(fn($r) => [$de ? 'Abonnement' : 'Subscription', $this->labelOf((string) $r['area'], (string) $r['topic'], $de, (string) $r['lang'])], array_slice($rows, 0, 12));
        $mail = MailTemplate::render(
            $de ? 'Deine Abonnements verwalten' : 'Manage your subscriptions',
            $de ? 'Du hast angefordert, deine Abonnements zu verwalten. Mit dem Button siehst du alle Abonnements dieser Adresse und kannst allen oder einzelnen folgen oder entfolgen.' : 'You asked to manage your subscriptions. The button shows all subscriptions for this address; you can unfollow all or just some of them.',
            $details,
            [$de ? 'Abonnements verwalten' : 'Manage subscriptions', $this->abs('/abo/verwalten?t=' . $rows[0]['id'] . '.' . $this->tokenFor((int) $rows[0]['id'], (string) $rows[0]['email_sha']))],
            $de ? 'Wenn du das nicht angefordert hast, ignoriere diese Nachricht; dein Abonnement bleibt dann unverändert.' : 'If you did not request this, ignore this message; your subscription stays unchanged.',
        );
        ($this->send)($email, $de ? 'Deine Abonnements verwalten' : 'Manage your subscriptions', $mail);
    }

    /**
     * Verwaltungsseite zum Token: alle Abonnements derselben Adresse (offen und aktiv).
     * @return ?array{token:string,subs:list<array{id:int,area:string,topic:string,status:string,label:string}>,lang:string}
     */
    public function manage(string $t): ?array
    {
        $r = $this->byToken($t);
        if (!$r) {
            return null;
        }
        $q = $this->pdo->prepare('SELECT id, area, topic, status FROM subscriptions WHERE email_sha = ? ORDER BY area, topic, id LIMIT 100');
        $q->execute([$r['sha']]);
        $de = $r['lang'] !== 'en';
        $subs = array_map(fn($x) => ['id' => (int) $x['id'], 'area' => (string) $x['area'], 'topic' => (string) $x['topic'], 'status' => (string) $x['status'], 'label' => $this->labelOf((string) $x['area'], (string) $x['topic'], $de, $r['lang'])], $q->fetchAll());
        return ['token' => $t, 'subs' => $subs, 'lang' => $r['lang']];
    }

    public const SESSION_MINUTES = 30;
    public const LINK_USES = 2; // Mail-Link: zweimal über den Dialog nutzbar (z. B. Scanner oder versehentlich geschlossenes Fenster), danach verbraucht
    public const ARTICLE = 'artikel'; // area 'artikel', topic = Slug: nur dieser eine Artikel (Änderungen), nicht Bereich oder Thema

    /** Ist der Mail-Link zur Verwaltung verbraucht (alle erlaubten Nutzungen aufgebraucht)? */
    public function linkUsed(string $t): bool
    {
        $q = $this->pdo->prepare('SELECT uses FROM subscription_links_used WHERE link_sha = ?');
        $q->execute([hash('sha256', $t)]);
        $n = $q->fetchColumn();
        return $n !== false && (int) $n >= self::LINK_USES;
    }

    /**
     * Verbraucht eine von LINK_USES Nutzungen des Mail-Links und eröffnet eine kurze Sitzung; null bei ungültigem oder schon benutztem Link.
     * @return ?string Sitzungskennung für das Cookie (gespeichert wird nur ihr Hash)
     */
    public function openLink(string $t): ?string
    {
        $r = $this->byToken($t);
        if (!$r || $this->linkUsed($t)) {
            return null;
        }
        $h = hash('sha256', $t);
        $up = $this->pdo->prepare('UPDATE subscription_links_used SET uses = uses + 1, used_at = ? WHERE link_sha = ? AND uses < ?');
        $up->execute([$this->ts(), $h, self::LINK_USES]);
        if ($up->rowCount() !== 1) {
            try {
                $this->pdo->prepare('INSERT INTO subscription_links_used (link_sha, uses, used_at) VALUES (?,1,?)')->execute([$h, $this->ts()]);
            } catch (\PDOException) {
                return null; // Nutzungen aufgebraucht oder parallel angelegt
            }
        }
        $this->pdo->prepare('DELETE FROM subscription_sessions WHERE expires_at < ?')->execute([$this->ts()]);
        $sid = bin2hex(random_bytes(24));
        $exp = (new \DateTimeImmutable($this->ts(), new \DateTimeZone('UTC')))->modify('+' . self::SESSION_MINUTES . ' minutes')->format('Y-m-d H:i:s');
        $this->pdo->prepare('INSERT INTO subscription_sessions (sess_sha, email_sha, expires_at) VALUES (?,?,?)')->execute([hash('sha256', $sid), $r['sha'], $exp]);
        return $sid;
    }

    /** Token für die Verwaltung aus der Sitzung ; null, wenn abgelaufen oder nichts mehr abonniert ist. */
    public function tokenOfSession(string $sid): ?string
    {
        if (preg_match('/^[0-9a-f]{48}$/', $sid) !== 1) {
            return null;
        }
        $q = $this->pdo->prepare('SELECT email_sha FROM subscription_sessions WHERE sess_sha = ? AND expires_at >= ?');
        $q->execute([hash('sha256', $sid), $this->ts()]);
        $sha = $q->fetchColumn();
        return $sha === false ? null : $this->tokenFor1((string) $sha);
    }

    public function endSession(string $sid): void
    {
        $this->pdo->prepare('DELETE FROM subscription_sessions WHERE sess_sha = ?')->execute([hash('sha256', $sid)]);
    }

    /** Neues Token für ein noch vorhandenes Abonnement derselben Adresse (nach dem Entfernen des Token-Abonnements); null, wenn keines übrig ist. */
    public function tokenFor1(string $sha): ?string
    {
        $q = $this->pdo->prepare('SELECT id FROM subscriptions WHERE email_sha = ? ORDER BY id LIMIT 1');
        $q->execute([$sha]);
        $id = $q->fetchColumn();
        return $id === false ? null : $id . '.' . $this->tokenFor((int) $id, $sha);
    }

    /**
     * Entfernt ausgewählte Abonnements der Adresse zum Token (leere Auswahl = nichts). @param list<int> $ids
     * @return array{removed:int,token:?string} token = Token für die Verwaltungsseite danach (null, wenn nichts mehr übrig ist)
     */
    public function removeSelected(string $t, array $ids): array
    {
        $r = $this->byToken($t);
        if (!$r) {
            return ['removed' => 0, 'token' => null];
        }
        $n = 0;
        foreach (array_slice(array_unique(array_map('intval', $ids)), 0, 100) as $id) {
            $d = $this->pdo->prepare('DELETE FROM subscriptions WHERE id = ? AND email_sha = ?');
            $d->execute([$id, $r['sha']]);
            if ($d->rowCount() === 1) {
                $this->pdo->prepare('DELETE FROM subscription_sent WHERE subscription_id = ?')->execute([$id]);
                $n++;
            }
        }
        return ['removed' => $n, 'token' => $this->tokenFor1($r['sha'])];
    }

    /** @return array{removed:int,token:?string} */
    public function removeAll(string $t): array
    {
        $r = $this->byToken($t);
        if (!$r) {
            return ['removed' => 0, 'token' => null];
        }
        $q = $this->pdo->prepare('SELECT id FROM subscriptions WHERE email_sha = ?');
        $q->execute([$r['sha']]);
        return $this->removeSelected($t, array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN)));
    }

    /**
     * Folgen über die Verwaltungsseite: die Adresse ist durch den Link aus der Mail bereits bestätigt, das Abonnement ist sofort aktiv.
     * @throws \InvalidArgumentException bei unbekanntem Bereich/Thema
     */
    public function follow(string $t, string $area, string $topic): bool
    {
        $r = $this->byToken($t);
        if (!$r) {
            return false;
        }
        if ($topic === '' ? !in_array($area, self::AREAS, true) : (!in_array($area, ['blog', 'outside'], true) || mb_strlen($topic) > 100 || !$this->topicExists($topic))) {
            throw new \InvalidArgumentException('Unbekannter Bereich oder unbekanntes Thema.');
        }
        $e = $this->pdo->prepare('SELECT id FROM subscriptions WHERE email_sha = ? AND area = ? AND topic = ?');
        $e->execute([$r['sha'], $area, $topic]);
        $own = $this->pdo->prepare('SELECT email FROM subscriptions WHERE id = ?');
        $own->execute([$r['id']]);
        $enc = (string) $own->fetchColumn();
        if ($e->fetchColumn() !== false) {
            $this->pdo->prepare("UPDATE subscriptions SET status = 'active', confirmed_at = COALESCE(confirmed_at, ?) WHERE email_sha = ? AND area = ? AND topic = ?")->execute([$this->ts(), $r['sha'], $area, $topic]);
            return true;
        }
        $this->pdo->prepare("INSERT INTO subscriptions (email, email_sha, area, topic, lang, token_hash, status, created_at, confirmed_at) VALUES (?,?,?,?,?,?,'active',?,?)")->execute([$enc, $r['sha'], $area, $topic, $r['lang'], '', $this->ts(), $this->ts()]);
        return true;
    }

    private function topicExists(string $name): bool
    {
        $k = $this->pdo->prepare('SELECT COUNT(*) FROM topics WHERE name = ?');
        $k->execute([$name]);
        return (int) $k->fetchColumn() > 0;
    }

    /** Wie label(), bei Einzelartikel-Abos mit dem Titel des Artikels. */
    private function labelOf(string $area, string $topic, bool $de, string $lang): string
    {
        if ($area !== self::ARTICLE) {
            return self::label($area, $topic, $de);
        }
        $q = $this->pdo->prepare("SELECT title FROM articles WHERE slug = ? AND status = 'published' ORDER BY (lang = ?) DESC LIMIT 1"); // ohne Übersetzung gilt die vorhandene Fassung
        $q->execute([$topic, $lang]);
        $title = $q->fetchColumn();
        return ($de ? 'Artikel' : 'Article') . ': ' . ($title !== false ? mb_substr((string) $title, 0, 90) : $topic);
    }

    /** "Technischer Blog" bzw. "Technischer Blog · Cloud" bei Themen-Abos. */
    public static function label(string $area, string $topic, bool $de): string
    {
        return $area === self::ARTICLE ? ($de ? 'Artikel' : 'Article') . ': ' . $topic : self::areaName($area, $de) . ($topic !== '' ? ' · ' . $topic : '');
    }

    public static function areaName(string $area, bool $de): string
    {
        return ['recherche' => $de ? 'KI-Recherche' : 'AI research', 'blog' => $de ? 'Technischer Blog' : 'Technical blog', 'outside' => $de ? 'Persönlicher Blog' : 'Personal blog'][$area] ?? $area;
    }

    /** @return ?array{id:int,status:string,area:string,lang:string,sha:string} Zeile zum Token (Prüfwert wird zeitkonstant verglichen) */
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
        return ['id' => (int) $r['id'], 'status' => (string) $r['status'], 'area' => (string) $r['area'], 'lang' => (string) $r['lang'], 'sha' => (string) $r['email_sha']];
    }

    public function confirm(string $t): bool
    {
        $r = $this->byToken($t);
        if (!$r) {
            return false;
        }
        // Der Link bestätigt alle offenen Anfragen derselben Adresse (eine Mail für mehrere Bereiche)
        $sha = $r['sha'];
        $open = $this->pdo->prepare("SELECT id, email, area, topic, lang FROM subscriptions WHERE email_sha = ? AND status = 'pending' ORDER BY area, topic, id");
        $open->execute([$sha]);
        $new = $open->fetchAll();
        $this->pdo->prepare("UPDATE subscriptions SET status = 'active', confirmed_at = ? WHERE email_sha = ? AND status = 'pending'")->execute([$this->ts(), $sha]);
        if ($new !== []) {
            $this->sendActivated($new, $sha); // nur bei neu aktivierten Abonnements; ein zweiter Klick auf den Link sendet nichts
        }
        return true;
    }

    /**
     * Abschlussmail nach der Bestätigung: Abonnement ist aktiv, mit Zusammenfassung (Bereiche, Themen) und Knopf zur Verwaltung.
     * @param list<array<string,mixed>> $rows
     */
    private function sendActivated(array $rows, string $sha): void
    {
        $addr = $this->open((string) $rows[0]['email']);
        if ($addr === null) {
            return;
        }
        $de = $rows[0]['lang'] !== 'en';
        $areas = [];
        $topics = [];
        $arts = [];
        foreach ($rows as $x) {
            if ((string) $x['area'] === self::ARTICLE) {
                $arts[] = $this->labelOf(self::ARTICLE, (string) $x['topic'], $de, (string) $x['lang']);
            } elseif ((string) $x['topic'] === '') {
                $areas[] = self::areaName((string) $x['area'], $de);
            } else {
                $topics[] = self::label((string) $x['area'], (string) $x['topic'], $de);
            }
        }
        $details = [];
        if ($arts !== []) {
            $details[] = [$de ? 'Nur dieser Artikel' : 'Only this article', implode(', ', $arts)];
        }
        if ($areas !== []) {
            $details[] = [$de ? 'Ganze Bereiche' : 'Whole areas', implode(', ', $areas)];
        }
        if ($topics !== []) {
            $details[] = [$de ? 'Themen' : 'Topics', implode(', ', $topics)];
        }
        $details[] = [$de ? 'Du erhältst' : 'You will receive', $de ? 'eine Mail je neuem Artikel, mit Abbestellknopf' : 'one e-mail per new article, with an unsubscribe button'];
        $details[] = [$de ? 'Adresse' : 'Address', $addr];
        $mail = MailTemplate::render(
            $de ? 'Dein Abonnement ist aktiv' : 'Your subscription is active',
            $de ? 'Danke, die Bestätigung hat geklappt. Das hast du abonniert:' : 'Thank you, the confirmation worked. This is what you subscribed to:',
            $details,
            [$de ? 'Abonnements verwalten' : 'Manage subscriptions', $this->abs('/abo/verwalten?t=' . $rows[0]['id'] . '.' . $this->tokenFor((int) $rows[0]['id'], $sha))],
            $de ? 'Mit dem Button kannst du jederzeit Abonnements beenden oder weiteren Themen folgen.' : 'With the button you can end subscriptions or follow more topics at any time.',
        );
        ($this->send)($addr, $de ? 'Dein Abonnement ist aktiv' : 'Your subscription is active', $mail);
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
        $q = $this->pdo->prepare("SELECT s.id, s.email, s.email_sha, s.lang, s.area, s.topic FROM subscriptions s WHERE s.status = 'active' AND ((s.area = 'artikel' AND s.topic = ? AND (s.lang = ? OR NOT EXISTS (SELECT 1 FROM articles o WHERE o.slug = s.topic AND o.lang = s.lang AND o.status = 'published'))) OR (s.area <> 'artikel' AND s.lang = ? AND ((s.topic = '' AND s.area = ?) OR (s.topic <> '' AND s.area = ? AND s.topic IN (SELECT t.name FROM topics t JOIN article_topics atp ON atp.topic_id = t.id WHERE atp.article_id = ?))) AND NOT EXISTS (SELECT 1 FROM subscription_sent x WHERE x.subscription_id = s.id AND x.article_id = ?))) ORDER BY s.id LIMIT " . self::BATCH);
        $q->execute([(string) $art['slug'], (string) $art['lang'], (string) $art['lang'], $area, $area === 'outside' ? 'outside' : 'blog', (int) $art['id'], (int) $art['id']]);
        $url = $this->abs('/' . ['recherche' => 'recherche', 'outside' => 'outside', 'blog' => 'blog'][$area] . '/' . $art['slug']);
        $short = $this->short ? ($this->short)($url) : $url;
        $n = 0;
        $mailed = [];
        foreach ($q->fetchAll() as $sub) {
            $isArt = (string) $sub['area'] === self::ARTICLE;
            if ($isArt) { // Einzelartikel: jede Veröffentlichung einer neuen Fassung meldet sich einmal (kurze Sperre gegen Doppelaufrufe)
                $last = $this->pdo->prepare('SELECT sent_at FROM subscription_sent WHERE subscription_id = ? AND article_id = ?');
                $last->execute([$sub['id'], $art['id']]);
                $prev = $last->fetchColumn();
                if ($prev !== false && strtotime((string) $prev . ' UTC') > strtotime($this->ts() . ' UTC') - 600) {
                    continue;
                }
                $this->pdo->prepare('DELETE FROM subscription_sent WHERE subscription_id = ? AND article_id = ?')->execute([$sub['id'], $art['id']]);
            }
            $claim = $this->pdo->prepare('INSERT INTO subscription_sent (subscription_id, article_id, sent_at) VALUES (?,?,?)');
            try {
                $claim->execute([$sub['id'], $art['id'], $this->ts()]);
            } catch (\PDOException) {
                continue; // parallel bereits belegt
            }
            if (isset($mailed[(string) $sub['email_sha']])) {
                continue; // Bereich und Thema derselben Adresse: der Artikel kommt nur einmal
            }
            $mailed[(string) $sub['email_sha']] = true;
            $token = $this->tokenFor((int) $sub['id'], (string) $sub['email_sha']);
            $de = $sub['lang'] !== 'en';
            $mail = MailTemplate::render(
                (string) $art['title'],
                (string) ($art['summary'] ?? '') !== '' ? (string) $art['summary'] : ($isArt ? ($de ? 'Dieser Artikel wurde aktualisiert.' : 'This article was updated.') : ($de ? 'Neuer Artikel veröffentlicht.' : 'New article published.')),
                array_values(array_filter([[$de ? 'Bereich' : 'Area', self::areaName($area, $de)], [$de ? 'Veröffentlicht' : 'Published', substr((string) $art['published_at'], 0, 10)], (int) $art['ai_assisted'] === 1 ? [$de ? 'Hinweis' : 'Note', $de ? 'KI-gestützt erstellt und von einem Menschen geprüft' : 'AI-assisted, reviewed by a person'] : null])),
                [$de ? 'Artikel lesen' : 'Read article', $short],
                $isArt ? ($de ? 'Du erhältst diese Nachricht, weil du diesen Artikel abonniert hast.' : 'You receive this because you subscribed to this article.') : ($de ? 'Du erhältst diese Nachricht, weil du „' . self::label((string) $sub['area'], (string) $sub['topic'], true) . '“ abonniert hast.' : 'You receive this because you subscribed to “' . self::label((string) $sub['area'], (string) $sub['topic'], false) . '”.'),
                'BlogSite',
                [$de ? 'Abbestellen' : 'Unsubscribe', $this->abs('/abo/verwalten?t=' . $sub['id'] . '.' . $token)],
            );
            $addr = $this->open((string) $sub['email']);
            if ($addr !== null && ($this->send)($addr, (string) $art['title'], $mail)) {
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
        if (!$mailer || !filter_var($from, FILTER_VALIDATE_EMAIL) || !str_starts_with($base, 'https://') || (string) \BlogSite\Env::get('APP_SECRET', '') === '' || !function_exists('sodium_crypto_secretbox')) {
            return null;
        }
        $send = static function (string $to, string $subject, array $mail) use ($mailer, $from): bool {
            $subject = trim((string) preg_replace('/\s+/u', ' ', $subject)); // keine Zeilenumbrüche (Header-Injektion) aus Titeln
            return $mailer instanceof \BlogSite\Agents\HtmlMailer
                ? $mailer->sendHtml([$to], $from, $subject, $mail['text'], $mail['html'])
                : $mailer->send([$to], $from, $subject, $mail['text']);
        };
        return new self($pdo, $base, $send, static fn(string $u): string => \BlogSite\ShortLinks\ShortLinks::shorten($pdo, $u), null, (string) \BlogSite\Env::get('APP_SECRET', ''));
    }
}
