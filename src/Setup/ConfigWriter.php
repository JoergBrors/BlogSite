<?php
declare(strict_types=1);

namespace BlogSite\Setup;

/** Schreibt validierte Werte atomar in config/.env (außerhalb des Webroots, Rechte 0600). Nur erlaubte Schlüssel. */
final class ConfigWriter
{
    public const KEYS = [
        'DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASS', 'DB_SSL_CA',
        'APP_URL', 'APP_SECRET', 'SITE_TITLE', 'APP_LANG', 'APP_LANGS', 'APP_TIMEZONE', 'MEDIA_MAX_MB',
        'ENTRA_TENANT_ID', 'ENTRA_CLIENT_ID', 'ENTRA_CERT_PATH', 'ENTRA_KEY_PATH', 'ENTRA_CERT_THUMBPRINT',
        'AGE_RECIPIENT',
        // Admin-Einstellungen (src/Admin/Settings.php)
        'SHORTLINK_PROVIDER', 'SHORTLINK_BASE_URL', 'SHORTLINK_ENDPOINT', 'SHORTLINK_API_KEY', 'LEGAL_NAME', 'LEGAL_STREET', 'LEGAL_CITY', 'LEGAL_COUNTRY', 'LEGAL_EMAIL', 'LEGAL_PHONE', 'LEGAL_REGISTER', 'LEGAL_VAT', 'LEGAL_RESPONSIBLE', 'LEGAL_REVIEWED', 'RELEASE_BASE_URL',
        'AUDIT_RETENTION_DAYS', 'AUDIT_ARCHIVE_RETENTION_DAYS', 'NOTIFY_MAIL_TO', 'NOTIFY_MAIL_FROM', 'NOTIFY_MAIL_TRANSPORT',
        'SITE_AUTHOR', 'AUTHOR_SAMEAS', 'PUBLIC_MCP', 'PUBLIC_MCP_TOOLS', 'PUBLIC_MCP_AREAS', 'PUBLIC_MCP_MAX_LIMIT', 'PUBLIC_MCP_RATE', 'PUBLIC_CATALOGS', 'AGENT_LOGIN_OFF', 'USAGE_STATS', 'MAIL_CLIENT_ID', 'MAIL_REFRESH_TOKEN', 'MAIL_OAUTH_ACCOUNT', 'MAIL_CERT_PATH', 'MAIL_KEY_PATH', 'ENTRA_CERT_PATH_NEXT', 'ENTRA_KEY_PATH_NEXT', 'MAIL_CERT_PATH_NEXT', 'MAIL_KEY_PATH_NEXT', 'AZURE_CERT_PATH', 'AZURE_KEY_PATH', 'AZURE_CERT_PATH_NEXT', 'AZURE_KEY_PATH_NEXT', 'SMTP_HOST', 'SMTP_PORT', 'SMTP_AUTH', 'SMTP_USER', 'SMTP_PASS', 'SESSION_REVALIDATE_SECONDS', 'DB_ADMIN_EXCEPTION', 'SINGLE_PERSON_EXCEPTION',
    ];

    public function __construct(private readonly string $file)
    {
    }

    /** @return array<string,string> */
    public function read(): array
    {
        $out = [];
        foreach (is_file($this->file) ? (file($this->file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [] as $l) {
            if ($l[0] !== '#' && str_contains($l, '=')) {
                [$k, $v] = explode('=', $l, 2);
                $out[trim($k)] = $v;
            }
        }
        return $out;
    }

    /** @param array<string,string> $values */
    public function merge(array $values): void
    {
        foreach ($values as $k => $v) {
            if (!in_array($k, self::KEYS, true)) {
                throw new \InvalidArgumentException("Schlüssel nicht erlaubt: $k");
            }
            if (preg_match('/[\r\n\0]/', (string) $v)) {
                throw new \InvalidArgumentException("Ungültiger Wert für $k");
            }
        }
        $all = $values + $this->read();
        $lines = ['# Von BlogSite-Setup erzeugt. Enthält Geheimnisse, nie committen, nie im Webroot ablegen.'];
        foreach ($all as $k => $v) {
            $lines[] = "$k=$v";
        }
        $tmp = $this->file . '.tmp';
        file_put_contents($tmp, implode("\n", $lines) . "\n", LOCK_EX);
        @chmod($tmp, 0600);
        rename($tmp, $this->file);
    }
}
