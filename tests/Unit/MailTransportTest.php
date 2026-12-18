<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\Agents\{GraphMailer, SmtpChannel, SmtpMailer};
use BlogSite\Auth\{AppTokenProvider, HttpClient};
use PHPUnit\Framework\TestCase;

final class MailTransportTest extends TestCase
{
    private static array $pems;

    public static function setUpBeforeClass(): void
    {
        $k = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($k, $key);
        $csr = openssl_csr_new(['commonName' => 'test'], $k);
        openssl_x509_export(openssl_csr_sign($csr, null, $k, 1), $cert);
        self::$pems = [$cert, $key];
    }

    private function tokens(array &$posts, string $tokenType = 'Bearer'): AppTokenProvider
    {
        $http = new class($posts, $tokenType) implements HttpClient {
            public function __construct(private array &$posts, private string $tt) {}
            public function get(string $url): string { return '{}'; }
            public function postForm(string $url, array $form): string { $this->posts[] = [$url, $form]; return json_encode(['access_token' => 'TOK-SECRET', 'token_type' => $this->tt, 'expires_in' => 3600]); }
        };
        return new AppTokenProvider('tenant-1', 'client-1', self::$pems[0], self::$pems[1], $http);
    }

    public function testAppTokenUsesCertificateAssertionAndCaches(): void
    {
        $posts = [];
        $t = $this->tokens($posts);
        $this->assertSame('TOK-SECRET', $t->token('https://graph.microsoft.com/.default'));
        $t->token('https://graph.microsoft.com/.default');
        $this->assertCount(1, $posts, 'Token wird zwischengespeichert (nur im Speicher)');
        [$url, $form] = $posts[0];
        $this->assertSame('https://login.microsoftonline.com/tenant-1/oauth2/v2.0/token', $url);
        $this->assertSame(['client_credentials', 'client-1', 'https://graph.microsoft.com/.default'], [$form['grant_type'], $form['client_id'], $form['scope']]);
        $this->assertArrayNotHasKey('client_secret', $form);
        $parts = explode('.', $form['client_assertion']);
        $hdr = json_decode(base64_decode(strtr($parts[0], '-_', '+/')), true);
        $claims = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);
        $this->assertSame('RS256', $hdr['alg']);
        $this->assertArrayHasKey('x5t#S256', $hdr);
        $this->assertSame(['client-1', 'client-1', $url], [$claims['iss'], $claims['sub'], $claims['aud']]);
        $this->expectException(\BlogSite\Auth\OidcException::class);
        $bad = [];
        $this->tokens($bad, 'MAC')->token('x');
    }

    public function testGraphMailerSendsAsMailboxWithoutSavingAndRejectsInjection(): void
    {
        $posts = [];
        $calls = [];
        $g = new GraphMailer($this->tokens($posts), function (string $url, string $bearer, string $json) use (&$calls): int { $calls[] = compact('url', 'bearer', 'json'); return 202; });
        $this->assertTrue($g->send(['team@example.org'], 'shared@example.org', '[BlogSite] Test', "Text äöü\n"));
        $this->assertSame('https://graph.microsoft.com/v1.0/users/shared%40example.org/sendMail', $calls[0]['url']);
        $this->assertSame('TOK-SECRET', $calls[0]['bearer']);
        $j = json_decode($calls[0]['json'], true);
        $this->assertSame([false, 'Text', 'team@example.org'], [$j['saveToSentItems'], $j['message']['body']['contentType'], $j['message']['toRecipients'][0]['emailAddress']['address']]);
        $this->assertSame('https://graph.microsoft.com/.default', $posts[0][1]['scope']);
        foreach ([[['a@example.org', "b@example.org\r\nBcc:x@example.org"], 'shared@example.org', 's'], [['a@example.org'], "shared@example.org\n", 's'], [['a@example.org'], 'shared@example.org', "s\r\nBcc: x"], [[], 'shared@example.org', 's']] as [$to, $from, $sub]) {
            $this->assertFalse($g->send($to, $from, $sub, 'b'));
        }
        $this->assertCount(1, $calls, 'bei ungültigen Eingaben wird nichts gesendet');
        $fail = new GraphMailer($this->tokens($posts), fn() => 403);
        $this->assertFalse($fail->send(['a@example.org'], 'shared@example.org', 's', 'b'));
        $this->assertSame('Graph sendMail: HTTP 403', $fail->lastError());
        $this->assertStringNotContainsString('TOK-SECRET', (string) $fail->lastError());
        $badToken = new GraphMailer($this->tokens($posts, 'MAC'), fn() => 202);
        $this->assertFalse($badToken->send(['a@example.org'], 'shared@example.org', 's', 'b'));
        $this->assertStringStartsWith('Token von Entra:', (string) $badToken->lastError());
    }

    /** Skriptgesteuerter SMTP-Server. @return array{0:SmtpChannel,1:object} */
    private function server(array $script, bool $tls = true): array
    {
        $ch = new class($script, $tls) implements SmtpChannel {
            public array $written = [];
            public bool $tlsStarted = false;
            public bool $closed = false;
            private array $queue = [];
            public function __construct(private array $script, private bool $tls) { $this->queue = ['220 smtp ready']; }
            public function readLine(): ?string { return array_shift($this->queue); }
            public function write(string $data): void
            {
                $this->written[] = $data;
                $cmd = strtoupper(substr($data, 0, 4));
                $resp = match (true) {
                    str_starts_with($data, 'EHLO') => ['250-smtp', '250-STARTTLS', '250 AUTH XOAUTH2'],
                    $cmd === 'STAR' => ['220 go'],
                    str_starts_with($data, 'AUTH') => [$this->script['auth'] ?? '235 ok'],
                    str_starts_with($data, 'MAIL') => ['250 ok'],
                    str_starts_with($data, 'RCPT') => ['250 ok'],
                    $cmd === 'DATA' => ['354 go'],
                    str_ends_with($data, ".\r\n") => ['250 queued'],
                    default => [],
                };
                array_push($this->queue, ...$resp);
            }
            public function startTls(): bool { $this->tlsStarted = $this->tls; return $this->tls; }
            public function close(): void { $this->closed = true; }
        };
        return [$ch, $ch];
    }

    public function testSmtpXoauth2FullDialogRequiresTlsBeforeAuth(): void
    {
        [$ch] = $this->server([]);
        $tokenAskedAfterTls = null;
        $m = new SmtpMailer(fn() => $ch, 'shared@example.org', function () use ($ch, &$tokenAskedAfterTls) { $tokenAskedAfterTls = $ch->tlsStarted; return 'TOK-SECRET'; });
        $this->assertTrue($m->send(['team@example.org', 'zwei@example.org'], 'shared@example.org', 'Betreff äö', "Hallo\nWelt"));
        $this->assertTrue($tokenAskedAfterTls, 'Token/Passwort wird erst nach erfolgreichem STARTTLS abgefragt');
        $w = implode('', $ch->written);
        $this->assertLessThan(strpos($w, 'AUTH XOAUTH2'), strpos($w, 'STARTTLS'));
        preg_match('/AUTH XOAUTH2 (\S+)/', $w, $a);
        $this->assertSame("user=shared@example.org\x01auth=Bearer TOK-SECRET\x01\x01", base64_decode($a[1]));
        $this->assertStringContainsString('RCPT TO:<zwei@example.org>', $w);
        $this->assertStringContainsString('Content-Transfer-Encoding: base64', $w);
        $this->assertStringNotContainsString('Hallo', $w, 'Text ist Base64-kodiert');
        $this->assertTrue($ch->closed);
    }

    public function testSmtpFailsClosedWithoutTlsOnRejectedAuthAndOnInjection(): void
    {
        [$noTls] = $this->server([], false);
        $asked = false;
        $m = new SmtpMailer(fn() => $noTls, 'u@example.org', function () use (&$asked) { $asked = true; return 'x'; });
        $this->assertFalse($m->send(['a@example.org'], 'u@example.org', 's', 'b'));
        $this->assertFalse($asked, 'ohne TLS wird kein Geheimnis gesendet');
        $this->assertStringNotContainsString('AUTH', implode('', $noTls->written));
        [$rej] = $this->server(['auth' => '535 denied']);
        $this->assertFalse((new SmtpMailer(fn() => $rej, 'u@example.org', fn() => 'x'))->send(['a@example.org'], 'u@example.org', 's', 'b'));
        $this->assertStringNotContainsString('MAIL FROM', implode('', $rej->written));
        $this->assertTrue($rej->closed);
        [$inj] = $this->server([]);
        $mi = new SmtpMailer(fn() => $inj, 'u@example.org', fn() => 'x');
        $this->assertFalse($mi->send(["a@example.org>\r\nRCPT TO:<evil@example.org"], 'u@example.org', 's', 'b'));
        $this->assertFalse($mi->send(['a@example.org'], 'u@example.org', "s\r\nBcc: x", 'b'));
        $this->assertSame([], $inj->written, 'bei ungültigen Eingaben wird nicht einmal verbunden');
    }

    public function testSocketChannelRejectsUnsafeTargets(): void
    {
        foreach (['127.0.0.1', 'localhost', 'a b.example', "x.example\r\n", 'smtp'] as $host) {
            try {
                new \BlogSite\Agents\SocketChannel($host, 587);
                $this->fail($host);
            } catch (\RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
