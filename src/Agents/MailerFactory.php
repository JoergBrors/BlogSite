<?php
declare(strict_types=1);

namespace BlogSite\Agents;

use BlogSite\Auth\{AppTokenProvider, CurlHttp};
use BlogSite\Env;

/**
 * Wählt den Versandweg aus der Serverkonfiguration (NOTIFY_MAIL_TRANSPORT = php | graph | smtp).
 * graph und smtp+xoauth2 nutzen eine eigene Entra-App-Registrierung für den Versand (MAIL_CLIENT_ID mit Zertifikat), getrennt von der Anmelde-App.
 * Fehlt etwas, ist der Versand aus (null) – es gibt keinen stillen Rückfall auf einen anderen Weg.
 */
final class MailerFactory
{
    public static function fromEnv(): ?Mailer
    {
        $transport = (string) Env::get('NOTIFY_MAIL_TRANSPORT', 'php');
        $capture = (string) Env::get('MAIL_CAPTURE_FILE'); // nur Entwicklung: Fänger statt Versand, ausschließlich bei lokaler APP_URL
        if ($capture !== '' && preg_match('#^http://(localhost|127\.0\.0\.1)(:\d+)?$#', (string) Env::get('APP_URL')) === 1) {
            return new FileMailer($capture);
        }
        if ($transport === 'php') {
            return new PhpMailer();
        }
        if ($transport === 'graph_oauth') {
            return self::delegated();
        }
        if (!in_array($transport, ['graph', 'smtp'], true)) {
            return null;
        }
        $smtpAuth = (string) Env::get('SMTP_AUTH', 'xoauth2');
        if ($transport === 'smtp' && $smtpAuth === 'plain') {
            $host = (string) Env::get('SMTP_HOST');
            $user = (string) Env::get('SMTP_USER');
            $pass = (string) Env::get('SMTP_PASS');
            $port = (int) Env::get('SMTP_PORT', '587');
            return $host === '' || $user === '' || $pass === '' ? null
                : new SmtpMailer(static fn() => new SocketChannel($host, $port), $user, static fn() => $pass, 'plain', self::ehlo());
        }
        $tokens = self::tokens();
        if (!$tokens) {
            return null;
        }
        if ($transport === 'graph') {
            return new GraphMailer($tokens, GraphMailer::curlPost(...));
        }
        $host = (string) Env::get('SMTP_HOST', 'smtp.office365.com');
        $user = (string) Env::get('SMTP_USER', (string) Env::get('NOTIFY_MAIL_FROM'));
        $port = (int) Env::get('SMTP_PORT', '587');
        return $user === '' ? null : new SmtpMailer(static fn() => new SocketChannel($host, $port), $user, static fn() => $tokens->token('https://outlook.office365.com/.default'), 'xoauth2', self::ehlo());
    }

    /** Zertifikat und Schlüssel der Versand-App (relative Pfade gelten ab dem Projektordner). @return array{0:string,1:string}|null */
    public static function certPair(): ?array
    {
        $root = dirname(__DIR__, 2);
        $c = Env::get('MAIL_CERT_PATH') ? \BlogSite\Admin\CertFiles::absolute((string) Env::get('MAIL_CERT_PATH'), $root) : '';
        $k = Env::get('MAIL_KEY_PATH') ? \BlogSite\Admin\CertFiles::absolute((string) Env::get('MAIL_KEY_PATH'), $root) : '';
        return $c !== '' && $k !== '' && is_file($c) && is_file($k) ? [(string) file_get_contents($c), (string) file_get_contents($k)] : null;
    }

    public static function delegatedAuth(): ?\BlogSite\Auth\DelegatedMailAuth
    {
        $pair = self::certPair();
        $tenant = Env::get('ENTRA_TENANT_ID');
        $client = Env::get('MAIL_CLIENT_ID');
        $base = rtrim((string) Env::get('APP_URL', ''), '/');
        return $pair && $tenant && $client && str_starts_with($base, 'https://')
            ? new \BlogSite\Auth\DelegatedMailAuth($tenant, $client, $base . '/admin/oauth/mail/callback', $pair[0], $pair[1], new CurlHttp()) : null;
    }

    /** Versand mit OAuth-Anmeldung (delegiert): Refresh-Token liegt wie die DB-Zugangsdaten in config/.env. */
    private static function delegated(): ?Mailer
    {
        $auth = self::delegatedAuth();
        if (!$auth || !Env::get('MAIL_REFRESH_TOKEN')) {
            return null;
        }
        $writer = new \BlogSite\Setup\ConfigWriter(dirname(__DIR__, 2) . '/config/.env');
        $tokens = new \BlogSite\Auth\DelegatedTokens($auth, static fn() => (string) ($writer->read()['MAIL_REFRESH_TOKEN'] ?? Env::get('MAIL_REFRESH_TOKEN', '')), static fn(string $t) => $writer->merge(['MAIL_REFRESH_TOKEN' => $t]));
        return new GraphMailer($tokens, GraphMailer::curlPost(...), 'https://graph.microsoft.com/v1.0', true);
    }

    private static function ehlo(): string
    {
        $h = (string) parse_url((string) Env::get('APP_URL'), PHP_URL_HOST);
        return preg_match('/^[a-z0-9.-]{1,253}$/i', $h) ? $h : 'blogsite.local';
    }

    private static function tokens(): ?AppTokenProvider
    {
        $tenant = Env::get('ENTRA_TENANT_ID');
        $client = Env::get('MAIL_CLIENT_ID');
        $root = dirname(__DIR__, 2);
        $cert = Env::get('MAIL_CERT_PATH') ? \BlogSite\Admin\CertFiles::absolute((string) Env::get('MAIL_CERT_PATH'), $root) : null;
        $key = Env::get('MAIL_KEY_PATH') ? \BlogSite\Admin\CertFiles::absolute((string) Env::get('MAIL_KEY_PATH'), $root) : null;
        if (!$tenant || !$client || !$cert || !$key || !is_file($cert) || !is_file($key)) {
            return null;
        }
        return new AppTokenProvider($tenant, $client, (string) file_get_contents($cert), (string) file_get_contents($key), new CurlHttp());
    }
}
