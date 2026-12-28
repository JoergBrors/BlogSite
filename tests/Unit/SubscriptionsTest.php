<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\Subscriptions\Subscriptions;
use PHPUnit\Framework\TestCase;

final class SubscriptionsTest extends TestCase
{
    private \PDO $pdo;
    /** @var list<array{string,string,array<string,string>}> */
    private array $sent = [];

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('pdo_sqlite fehlt.');
        }
        $this->pdo = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC]);
        $this->pdo->exec('CREATE TABLE subscriptions (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT, email_sha TEXT, area TEXT, topic TEXT NOT NULL DEFAULT "", lang TEXT, token_hash TEXT, status TEXT, created_at TEXT, confirmed_at TEXT NULL, UNIQUE (email_sha, area, topic))');
        $this->pdo->exec('CREATE TABLE topics (id INTEGER PRIMARY KEY, name TEXT)');
        $this->pdo->exec('CREATE TABLE article_topics (article_id INT, topic_id INT)');
        $this->pdo->exec("INSERT INTO topics VALUES (1,'Cloud'), (2,'Karriere')");
        $this->pdo->exec('INSERT INTO article_topics VALUES (1,1), (2,2)');
        $this->pdo->exec('CREATE TABLE subscription_sent (subscription_id INT, article_id INT, sent_at TEXT, PRIMARY KEY (subscription_id, article_id))');
        $this->pdo->exec('CREATE TABLE subscription_links_used (link_sha TEXT PRIMARY KEY, uses INT NOT NULL DEFAULT 1, used_at TEXT)');
        $this->pdo->exec('CREATE TABLE subscription_sessions (sess_sha TEXT PRIMARY KEY, email_sha TEXT, expires_at TEXT)');
        $this->pdo->exec("CREATE TABLE articles (id INTEGER PRIMARY KEY, slug TEXT, lang TEXT, kind TEXT, title TEXT, summary TEXT, published_at TEXT, ai_assisted INT, status TEXT, is_test_data INT)");
        $this->pdo->exec("INSERT INTO articles VALUES (1,'zero-day','de','research','Neue <Lücke>','Kurzfassung','2026-12-28 08:00:00',1,'published',0), (2,'privat','de','outside','Privat','x','2026-12-28 08:00:00',0,'published',0)");
    }

    private function svc(bool $ok = true): Subscriptions
    {
        return new Subscriptions($this->pdo, 'https://brors.org', function (string $to, string $subj, array $mail) use ($ok): bool { $this->sent[] = [$to, $subj, $mail]; return $ok; }, fn(string $u) => 'https://brors.org/ab12cd34', fn() => new \DateTimeImmutable('2026-12-28 10:00:00', new \DateTimeZone('UTC')), 'geheim');
    }

    private function tokenFrom(array $mail, string $path): string
    {
        $this->assertSame(1, preg_match('#' . preg_quote($path, '#') . '\?t=(\d+\.[0-9a-f]{48})#', $mail['text'], $m), $mail['text']);
        return $m[1];
    }

    public function testDoubleOptInThenDispatchThenUnsubscribe(): void
    {
        $s = $this->svc();
        $s->subscribe(' Leser@Example.org ', 'recherche', 'de');
        $this->assertCount(1, $this->sent);
        $this->assertSame('leser@example.org', $this->sent[0][0]);
        $this->assertSame(0, $s->notifyArticle('zero-day', 'de'), 'vor der Bestätigung wird nichts gesendet');
        $t = $this->tokenFrom($this->sent[0][2], '/abo/bestaetigen');
        $this->assertFalse($s->confirm('1.' . str_repeat('0', 48)));
        $this->assertTrue($s->confirm($t));
        $this->sent = [];
        $this->assertSame(1, $s->notifyArticle('zero-day', 'de'));
        $this->assertSame(0, $s->notifyArticle('zero-day', 'de'), 'jeder Artikel nur einmal je Abonnent');
        $this->assertSame(0, $s->notifyArticle('privat', 'de'), 'anderer Bereich');
        $mail = $this->sent[0][2];
        $this->assertStringContainsString('https://brors.org/ab12cd34', $mail['html'], 'Kurzadresse im Button');
        $this->assertStringContainsString('Artikel lesen', $mail['html']);
        $this->assertStringNotContainsString('<Lücke>', $mail['html'], 'Titel wird maskiert');
        $this->assertMatchesRegularExpression('#<a href="https://brors\.org/abo/verwalten\?t=\d+\.[0-9a-f]{48}"[^>]*>Abbestellen</a>#', $mail['html'], 'kleiner Abbestellen-Button in der HTML-Mail');
        $unsub = $this->tokenFrom($mail, '/abo/verwalten');
        $this->assertTrue($s->unsubscribe($unsub));
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM subscriptions')->fetchColumn(), 'Abmeldung löscht die Adresse');
        $this->assertFalse($s->unsubscribe($unsub));
    }

    public function testActiveAddressIsNotRevealedAndInvalidInputRejected(): void
    {
        $s = $this->svc();
        $s->subscribe('a@example.org', 'recherche', 'de');
        $s->confirm($this->tokenFrom($this->sent[0][2], '/abo/bestaetigen'));
        $this->sent = [];
        $s->subscribe('a@example.org', 'recherche', 'de');
        $this->assertSame([], $this->sent, 'bereits aktive Adresse: keine Mail, gleiche Antwort');
        foreach (['kaputt', "a@example.org\nBcc: x@example.org", 'a@b.c,d@e.f'] as $bad) {
            try {
                $s->subscribe($bad, 'recherche', 'de');
                $this->fail('erwartet: Ablehnung');
            } catch (\InvalidArgumentException) {
                $this->assertTrue(true);
            }
        }
        $this->expectException(\InvalidArgumentException::class);
        $s->subscribe('b@example.org', 'unbekannt', 'de');
    }

    public function testFailedSendCanBeRetried(): void
    {
        $s = $this->svc();
        $s->subscribe('c@example.org', 'recherche', 'de');
        $s->confirm($this->tokenFrom($this->sent[0][2], '/abo/bestaetigen'));
        $this->assertSame(0, $this->svc(false)->notifyArticle('zero-day', 'de'));
        $this->assertSame(1, $s->notifyArticle('zero-day', 'de'), 'nach Fehler erneut möglich');
    }

    public function testSelfServiceUnsubscribeIsNeutralAndWorks(): void
    {
        $s = $this->svc();
        $s->subscribe('d@example.org', 'recherche', 'de');
        $s->confirm($this->tokenFrom($this->sent[0][2], '/abo/bestaetigen'));
        $this->sent = [];
        $s->requestUnsubscribe('unbekannt@example.org', 'de');
        $this->assertSame([], $this->sent, 'unbekannte Adresse: keine Mail, gleiche Antwort');
        $s->requestUnsubscribe('D@Example.org', 'de');
        $this->assertCount(1, $this->sent);
        $this->assertSame('d@example.org', $this->sent[0][0]);
        $this->assertTrue($s->unsubscribe($this->tokenFrom($this->sent[0][2], '/abo/verwalten')));
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM subscriptions')->fetchColumn());
        $this->expectException(\InvalidArgumentException::class);
        $s->requestUnsubscribe('kaputt', 'de');
    }

    public function testSeveralAreasGetOneMailAndOneClickConfirmsAll(): void
    {
        $s = $this->svc();
        $s->subscribeAreas('leser@example.org', ['recherche', 'blog', 'outside', 'blog'], 'de');
        $this->assertCount(1, $this->sent, 'eine Mail für alle Bereiche');
        $this->assertSame(3, (int) $this->pdo->query("SELECT COUNT(*) FROM subscriptions WHERE status = 'pending'")->fetchColumn());
        $this->assertTrue($s->confirm($this->tokenFrom($this->sent[0][2], '/abo/bestaetigen')));
        $this->assertSame(3, (int) $this->pdo->query("SELECT COUNT(*) FROM subscriptions WHERE status = 'active'")->fetchColumn());
        $this->sent = [];
        $s->subscribeAreas('leser@example.org', ['blog'], 'de');
        $this->assertSame([], $this->sent, 'bereits aktiv: nichts senden');
        $this->expectException(\InvalidArgumentException::class);
        $s->subscribeAreas('leser@example.org', ['unbekannt'], 'de');
    }

    public function testPublicWriteRoutesAreAllowedAndNothingElse(): void
    {
        foreach (['/abonnieren', '/abo/bestaetigen', '/abo/abmelden', '/api/shortlinks', '/api/teilen/kurzlink'] as $p) {
            $this->assertTrue(\BlogSite\App::publicWrite('POST', $p), $p);
        }
        $this->assertTrue(\BlogSite\App::publicWrite('DELETE', '/api/shortlinks/ab12cd34'));
        $this->assertFalse(\BlogSite\App::publicWrite('DELETE', '/abonnieren'));
        $this->assertFalse(\BlogSite\App::publicWrite('POST', '/blog/x'));
        $this->assertFalse(\BlogSite\App::publicWrite('PUT', '/api/shortlinks/ab12cd34'));
    }

    public function testTopicSubscriptionGetsOnlyMatchingArticlesAndNoDuplicates(): void
    {
        $this->pdo->exec("INSERT INTO articles VALUES (3,'cloud-blog','de','blog','Cloud Artikel','x','2026-12-28 09:00:00',0,'published',0), (4,'karriere-blog','de','blog','Karriere Artikel','x','2026-12-28 09:00:00',0,'published',0)");
        $this->pdo->exec('INSERT INTO article_topics VALUES (3,1), (4,2)');
        $s = $this->svc();
        $s->subscribeSelection('t@example.org', [], [['blog', 'Cloud']], 'de');
        $this->assertCount(1, $this->sent);
        $this->assertStringContainsString('Technischer Blog · Cloud', $this->sent[0][2]['text']);
        $this->assertTrue($s->confirm($this->tokenFrom($this->sent[0][2], '/abo/bestaetigen')));
        $this->sent = [];
        $this->assertSame(1, $s->notifyArticle('cloud-blog', 'de'));
        $this->assertSame(0, $s->notifyArticle('karriere-blog', 'de'), 'anderes Thema');
        $this->assertSame(0, $s->notifyArticle('privat', 'de'), 'anderer Bereich');
        // Bereich + Thema derselben Adresse: nur eine Mail je Artikel
        $s->subscribeSelection('t@example.org', ['blog'], [], 'de');
        $this->assertTrue($s->confirm($this->tokenFrom($this->sent[1][2], '/abo/bestaetigen')));
        $this->pdo->exec("INSERT INTO articles VALUES (5,'cloud-zwei','de','blog','Cloud zwei','x','2026-12-28 10:00:00',0,'published',0)");
        $this->pdo->exec('INSERT INTO article_topics VALUES (5,1)');
        $this->sent = [];
        $this->assertSame(1, $s->notifyArticle('cloud-zwei', 'de'));
        $this->assertCount(1, $this->sent);
        $this->expectException(\InvalidArgumentException::class);
        $s->subscribeSelection('t@example.org', [], [['blog', 'GibtEsNicht']], 'de');
    }

    public function testSameOriginAcceptsOwnHostAndRejectsForeign(): void
    {
        $this->assertTrue(\BlogSite\App::sameOrigin(''));
        $this->assertTrue(\BlogSite\App::sameOrigin('https://gast.example.test', 'gast.example.test'));
        $this->assertFalse(\BlogSite\App::sameOrigin('https://evil.example', 'gast.example.test'));
        $this->assertTrue(\BlogSite\App::sameOrigin('http://gast.example.test:8080', 'gast.example.test:8080'), 'auch lokal über http');
        $this->assertTrue(\BlogSite\App::sameOrigin('null', 'gast.example.test', 'same-origin'), 'Origin null (no-referrer) mit Sec-Fetch-Site');
        $this->assertFalse(\BlogSite\App::sameOrigin('null', 'gast.example.test', 'cross-site'));
        $this->assertFalse(\BlogSite\App::sameOrigin('null', 'gast.example.test', ''));
        $this->assertFalse(\BlogSite\App::sameOrigin('https://gast.example.test', ''));
        $this->assertFalse(\BlogSite\App::sameOrigin('https://gast.example.test', 'gast.example.test/x'));
    }

    public function testManageListsAllUnfollowsSomeOrAllAndFollowsSuggestions(): void
    {
        $this->pdo->exec('INSERT INTO topics VALUES (3,\'Leer\')');
        $s = $this->svc();
        $s->subscribeSelection('m@example.org', ['recherche', 'blog'], [['blog', 'Cloud']], 'de');
        $this->assertCount(1, $this->sent);
        $s->confirm($this->tokenFrom($this->sent[0][2], '/abo/bestaetigen'));
        $this->sent = [];
        $s->requestUnsubscribe('m@example.org', 'de');
        $this->assertCount(1, $this->sent, 'eine Mail mit der Liste, nicht eine je Abo');
        $this->assertStringContainsString('Technischer Blog · Cloud', $this->sent[0][2]['text']);
        $t = $this->tokenFrom($this->sent[0][2], '/abo/verwalten');
        $m = $s->manage($t);
        $this->assertCount(3, $m['subs']);
        $this->assertNull($s->manage('1.' . str_repeat('a', 48)));
        // entfolgen: einzelne Auswahl (auch das Token-Abo), Rest bleibt erreichbar
        $ids = array_column(array_filter($m['subs'], static fn($x) => $x['area'] === 'recherche'), 'id');
        $r = $s->removeSelected($t, $ids);
        $this->assertSame(1, $r['removed']);
        $this->assertNotNull($r['token']);
        $this->assertCount(2, $s->manage($r['token'])['subs']);
        // folgen: sofort aktiv, unbekanntes Thema wird abgelehnt
        $this->assertTrue($s->follow($r['token'], 'blog', 'Karriere'));
        $this->assertCount(3, $s->manage($r['token'])['subs']);
        $this->assertSame('active', array_values(array_filter($s->manage($r['token'])['subs'], static fn($x) => $x['topic'] === 'Karriere'))[0]['status']);
        try {
            $s->follow($r['token'], 'blog', 'GibtEsNicht');
            $this->fail('unbekanntes Thema');
        } catch (\InvalidArgumentException) {
        }
        // fremde IDs einer anderen Adresse bleiben unberührt
        $s->subscribe('x@example.org', 'outside', 'de');
        $other = (int) $this->pdo->query("SELECT id FROM subscriptions WHERE area = 'outside'")->fetchColumn();
        $this->assertSame(0, $s->removeSelected($r['token'], [$other])['removed']);
        // alles beenden
        $all = $s->removeAll($r['token']);
        $this->assertSame(3, $all['removed']);
        $this->assertNull($all['token']);
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM subscriptions')->fetchColumn(), 'nur die andere Adresse bleibt');
    }

    public function testUnknownTopicIsSkippedAndErrorsNameTheReason(): void
    {
        $s = $this->svc();
        $s->subscribeSelection('k@example.org', ['blog'], [['blog', 'GibtEsNicht'], ['blog', 'Cloud']], 'de');
        $this->assertSame(2, (int) $this->pdo->query('SELECT COUNT(*) FROM subscriptions')->fetchColumn(), 'Bereich und bekanntes Thema, unbekanntes Thema ausgelassen');
        try {
            $s->subscribeSelection('kaputt', ['blog'], [], 'de');
            $this->fail('E-Mail');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame(Subscriptions::E_EMAIL, $e->getCode());
        }
        try {
            $s->subscribeSelection('k2@example.org', [], [['blog', 'GibtEsNicht']], 'de');
            $this->fail('Auswahl');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame(Subscriptions::E_NONE, $e->getCode());
        }
    }

    public function testConfirmationMailShowsSummaryWithAreasTopicsAndArticle(): void
    {
        $s = $this->svc();
        $s->subscribeSelection('s@example.org', ['recherche'], [['blog', 'Cloud']], 'de', 'Azure <Radar>');
        $m = $this->sent[0][2];
        foreach (['Ganze Bereiche', 'KI-Recherche', 'Themen', 'Technischer Blog · Cloud', 'Ausgelöst vom Artikel', 'Azure <Radar>', 'Du erhältst', 's@example.org'] as $needle) {
            $this->assertStringContainsString($needle, $m['text'], $needle);
        }
        $this->assertStringContainsString('Azure &lt;Radar&gt;', $m['html'], 'Titel wird maskiert');
        $this->sent = [];
        $s->subscribeSelection('t@example.org', ['blog'], [], 'en');
        $this->assertStringNotContainsString('Topics', $this->sent[0][2]['text'], 'ohne Themen keine Themenzeile');
        $this->assertStringContainsString('Whole areas', $this->sent[0][2]['text']);
    }

    public function testArticleSubscriptionNeedsOnlyAddressAndGetsActivationMailWithSummary(): void
    {
        $s = $this->svc();
        $s->subscribeSelection('a@example.org', ['recherche'], [], 'de', 'Azure Radar'); // vom Artikel aus: nur Bereich, kein Thema
        $this->assertCount(1, $this->sent);
        $this->assertTrue($s->confirm($this->tokenFrom($this->sent[0][2], '/abo/bestaetigen')));
        $this->assertCount(2, $this->sent, 'nach der Bestätigung folgt eine Abschlussmail');
        [$to, $subject, $mail] = $this->sent[1];
        $this->assertSame('a@example.org', $to);
        $this->assertSame('Dein Abonnement ist aktiv', $subject);
        foreach (['Ganze Bereiche', 'KI-Recherche', 'Du erhältst', 'a@example.org'] as $needle) {
            $this->assertStringContainsString($needle, $mail['text'], $needle);
        }
        $this->assertStringNotContainsString('Themen:', $mail['text'], 'ohne Thema keine Themenzeile');
        $m = $s->manage($this->tokenFrom($mail, '/abo/verwalten'));
        $this->assertCount(1, $m['subs'], 'der Verwaltungsknopf der Abschlussmail funktioniert');
        $this->assertTrue($s->confirm($this->tokenFrom($this->sent[0][2], '/abo/bestaetigen')));
        $this->assertCount(2, $this->sent, 'zweiter Klick auf denselben Link sendet nichts erneut');
        // mit Thema parallel: Themenzeile erscheint
        $this->sent = [];
        $s->subscribeSelection('b@example.org', ['blog'], [['blog', 'Cloud']], 'en');
        $s->confirm($this->tokenFrom($this->sent[0][2], '/abo/bestaetigen'));
        $this->assertSame('Your subscription is active', $this->sent[1][1]);
        $this->assertStringContainsString('Technical blog · Cloud', $this->sent[1][2]['text']);
    }

    public function testManageLinkWorksTwiceAndOpensShortSession(): void
    {
        $s = $this->svc();
        $s->subscribeSelection('einmal@example.org', ['recherche'], [], 'de');
        $s->confirm($this->tokenFrom($this->sent[0][2], '/abo/bestaetigen'));
        $t = $this->tokenFrom($this->sent[1][2], '/abo/verwalten'); // Abschlussmail
        $this->assertFalse($s->linkUsed($t));
        $sid = $s->openLink($t);
        $this->assertNotNull($sid);
        $this->assertFalse($s->linkUsed($t), 'nach der ersten Nutzung noch eine übrig');
        $sid2 = $s->openLink($t);
        $this->assertNotNull($sid2, 'zweite Nutzung über den Dialog erlaubt');
        $this->assertTrue($s->linkUsed($t));
        $this->assertNull($s->openLink($t), 'dritter Aufruf mit demselben Link'); 
        $this->assertNotNull($s->tokenOfSession($sid));
        $this->assertNull($s->tokenOfSession(str_repeat('0', 48)));
        $this->assertNotNull($s->manage((string) $s->tokenOfSession($sid)));
        $s->endSession($sid);
        $this->assertNull($s->tokenOfSession($sid));
    }

    public function testSingleArticleSubscriptionOnlyGetsThatArticleAndItsUpdates(): void
    {
        $s = $this->svc();
        $s->subscribeSelection('solo@example.org', [], [], 'de', 'Neue <Lücke>', 'zero-day');
        $s->confirm($this->tokenFrom($this->sent[0][2], '/abo/bestaetigen'));
        $this->assertStringContainsString('Nur dieser Artikel', $this->sent[1][2]['text']);
        $m = $s->manage($this->tokenFrom($this->sent[1][2], '/abo/verwalten'));
        $this->assertSame([['artikel', 'zero-day']], array_map(static fn($x) => [$x['area'], $x['topic']], $m['subs']));
        $this->assertStringContainsString('Neue <Lücke>', $m['subs'][0]['label']);
        $this->sent = [];
        $this->assertSame(1, $s->notifyArticle('zero-day', 'de'), 'Meldung für den abonnierten Artikel');
        $this->assertSame(0, $s->notifyArticle('zero-day', 'de'), 'Doppelaufruf kurz danach sendet nichts');
        $this->assertSame(0, $s->notifyArticle('privat', 'de'), 'andere Artikel (auch im selben Bereich) nicht');
        $this->pdo->exec("UPDATE subscription_sent SET sent_at = '2026-12-28 08:00:00'");
        $this->assertSame(1, $s->notifyArticle('zero-day', 'de'), 'eine spätere Aktualisierung meldet sich erneut');
        $this->assertSame(0, $s->notifyArticle('zero-day', 'en'), 'nur in der abonnierten Sprache');
    }
}
