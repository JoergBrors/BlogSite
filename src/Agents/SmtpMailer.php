<?php
declare(strict_types=1);

namespace BlogSite\Agents;

/**
 * SMTP-Versand mit zwingendem STARTTLS (kein Klartext, keine Authentifizierung vor TLS). Anmeldung per XOAUTH2 (Anwendungstoken für
 * Office 365 / Exchange Online, "SMTP.SendAsApp") oder per PLAIN (nur wenn der Server es erlaubt; Passwort nur in der geschützten Konfiguration).
 * Zugangsdaten und Token erscheinen nie in Fehlern oder Logs. Text wird Base64-kodiert (keine Zeilen-/Punkt-Probleme).
 */
final class SmtpMailer implements HtmlMailer
{
    /** @param \Closure():SmtpChannel $connect @param \Closure():string $secret Passwort oder Zugriffstoken (erst nach TLS abgefragt) */
    public function __construct(
        private readonly \Closure $connect,
        private readonly string $user,
        private readonly \Closure $secret,
        private readonly string $auth = 'xoauth2',
        private readonly string $ehloName = 'blogsite.local',
    ) {
    }

    public function send(array $to, string $from, string $subject, string $body): bool
    {
        return $this->deliver($to, $from, $subject, $body, null);
    }

    public function sendHtml(array $to, string $from, string $subject, string $text, string $html): bool
    {
        return $this->deliver($to, $from, $subject, $text, $html);
    }

    private function deliver(array $to, string $from, string $subject, string $body, ?string $html): bool
    {
        $ok = static fn(string $v): bool => !preg_match('/[\r\n\x00,<>]/', $v) && filter_var($v, FILTER_VALIDATE_EMAIL) !== false;
        if (!$to || !$ok($from) || count(array_filter($to, $ok)) !== count($to) || preg_match('/[\r\n\x00]/', $subject) || !in_array($this->auth, ['xoauth2', 'plain'], true)) {
            return false;
        }
        $ch = null;
        try {
            $ch = ($this->connect)();
            $this->expect($ch, '220');
            $this->cmd($ch, 'EHLO ' . $this->ehloName, '250');
            $this->cmd($ch, 'STARTTLS', '220');
            if (!$ch->startTls()) {
                throw new \RuntimeException('TLS fehlgeschlagen');
            }
            $this->cmd($ch, 'EHLO ' . $this->ehloName, '250');
            $secret = ($this->secret)();
            if ($this->auth === 'xoauth2') {
                $ch->write('AUTH XOAUTH2 ' . base64_encode("user={$this->user}\x01auth=Bearer {$secret}\x01\x01") . "\r\n");
                $r = $this->read($ch);
                if (!str_starts_with($r, '235')) {
                    if (str_starts_with($r, '334')) {
                        $ch->write("\r\n"); // Fehlerdetails quittieren, dann abbrechen
                    }
                    throw new \RuntimeException('Anmeldung abgelehnt');
                }
            } else {
                $ch->write('AUTH PLAIN ' . base64_encode("\0{$this->user}\0{$secret}") . "\r\n");
                if (!str_starts_with($this->read($ch), '235')) {
                    throw new \RuntimeException('Anmeldung abgelehnt');
                }
            }
            $this->cmd($ch, "MAIL FROM:<{$from}>", '250');
            foreach ($to as $a) {
                $this->cmd($ch, "RCPT TO:<{$a}>", '25');
            }
            $this->cmd($ch, 'DATA', '354');
            $msg = "From: {$from}\r\nTo: " . implode(', ', $to) . "\r\nSubject: =?UTF-8?B?" . base64_encode($subject) . "?=\r\nDate: " . gmdate('D, d M Y H:i:s') . " +0000\r\nMessage-ID: <" . bin2hex(random_bytes(12)) . '@' . substr(strrchr($from, '@'), 1) . ">\r\n"
                . ($html === null
                    ? "MIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\nAuto-Submitted: auto-generated\r\n\r\n" . chunk_split(base64_encode($body), 76, "\r\n")
                    : (static function () use ($body, $html): string { [$ct, $rumpf] = Mime::alternative($body, $html); return "MIME-Version: 1.0\r\nContent-Type: {$ct}\r\nAuto-Submitted: auto-generated\r\n\r\n" . $rumpf; })());
            $ch->write($msg . ".\r\n");
            $this->expect($ch, '250');
            $ch->write("QUIT\r\n");
            return true;
        } catch (\Throwable $e) {
            error_log('BlogSite smtp failed: ' . $e::class . ' ' . preg_replace('/[^A-Za-z0-9 .:-]/', '', $e->getMessage()));
            return false;
        } finally {
            $ch?->close();
        }
    }

    private function read(SmtpChannel $ch): string
    {
        $last = '';
        for ($i = 0; $i < 50; $i++) { // mehrzeilige Antworten "250-…" enden mit "250 …"
            $l = $ch->readLine();
            if ($l === null) {
                throw new \RuntimeException('Verbindung verloren');
            }
            $last = $l;
            if (strlen($l) < 4 || $l[3] !== '-') {
                return $l;
            }
        }
        throw new \RuntimeException('Antwort zu lang');
    }

    private function expect(SmtpChannel $ch, string $prefix): void
    {
        if (!str_starts_with($this->read($ch), $prefix)) {
            throw new \RuntimeException('Unerwartete Serverantwort');
        }
    }

    private function cmd(SmtpChannel $ch, string $line, string $prefix): void
    {
        $ch->write($line . "\r\n");
        $this->expect($ch, $prefix);
    }
}
