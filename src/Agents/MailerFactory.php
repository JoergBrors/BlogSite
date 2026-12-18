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
        if ($transport === 'php') {
            return new PhpMailer();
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
