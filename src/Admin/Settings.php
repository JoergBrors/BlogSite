<?php
declare(strict_types=1);

namespace BlogSite\Admin;

/**
 * Einstellungen, die im Admin-Bereich änderbar sind (zuvor nur im Setup). Streng validiert; Geheimnisse sind schreibgeschützt in der Anzeige
 * (nie ausgegeben, leeres Feld = unverändert). Entra-Zertifikatspfade bleiben bewusst außen vor (Rotation bzw. .env.local).
 */
final class Settings
{
    public const GROUPS = [
        'db' => 'Datenbank', 'app' => 'Anwendung', 'entra' => 'Anmeldung (Microsoft Entra ID)', 'retention' => 'Aufbewahrung',
        'shortlink' => 'Kurz-URL', 'mail' => 'Benachrichtigung und E-Mail', 'legal' => 'Rechtliche Angaben (Betreiber)', 'security' => 'Sicherheit', 'pubmcp' => 'Öffentlicher Lese-MCP und Catalogs',
    ];

    /** Kurzbeschreibung je Gruppe (Anzeige unter der Überschrift). */
    public const GROUP_HELP = [
        'db' => 'Zugang zur MariaDB. Neue Zugangsdaten werden vor dem Speichern getestet.',
        'entra' => 'Falsche Werte sperren die Anmeldung aus – deshalb ist beim Speichern eine Bestätigung nötig.',
        'pubmcp' => 'Lesender Zugriff für Dritte ohne Anmeldung. Standardmäßig aus. Es gibt nur veröffentlichte Inhalte; alles hier ist Auswahl statt Freitext.',
    ];

    /** Klartext-Beschriftungen für Auswahlfelder (multi:…). */
    public const OPTION_LABELS = [
        'PUBLIC_MCP_TOOLS' => [
            'list_posts' => 'Artikel auflisten (list_posts)', 'search_posts' => 'Artikel suchen (search_posts)', 'get_post' => 'Einen Artikel lesen (get_post)',
            'list_tags' => 'Kategorien auflisten (list_tags)', 'get_site_info' => 'Seiteninfo (get_site_info)',
            'list_catalogs' => 'Catalogs auflisten (list_catalogs)', 'search_catalog_items' => 'Catalog-Einträge suchen (search_catalog_items)', 'get_catalog_item' => 'Catalog-Eintrag lesen (get_catalog_item)',
        ],
        'PUBLIC_MCP_AREAS' => ['blog' => 'Blog', 'recherche' => 'KI-Recherche', 'outside' => 'Outside'],
    ];

    /** Zulässige Zahlenbereiche (Eingabe: Ziffern, dann Bereichsprüfung). */
    public const RANGES = [
        'DB_PORT' => [1, 65535], 'SMTP_PORT' => [1, 65535], 'MEDIA_MAX_MB' => [1, 50], 'AUDIT_RETENTION_DAYS' => [90, 36500],
        'AUDIT_ARCHIVE_RETENTION_DAYS' => [365, 36500], 'SESSION_REVALIDATE_SECONDS' => [300, 1800], 'PUBLIC_MCP_MAX_LIMIT' => [1, 50], 'PUBLIC_MCP_RATE' => [1, 600],
    ];

    /** key => [gruppe, label, typ, hilfe] – Typen: text|int|url|guid|bool|secret|enum:a,b|email-list */
    public const FIELDS = [
        'DB_HOST' => ['db', 'Datenbank-Server', 'text', 'Hostname oder IP, z. B. rdbms.strato.de'],
        'DB_PORT' => ['db', 'Port', 'int', 'Standard 3306'],
        'DB_NAME' => ['db', 'Datenbankname', 'text', ''],
        'DB_USER' => ['db', 'Datenbankbenutzer', 'text', ''],
        'DB_PASS' => ['db', 'Datenbankpasswort', 'secret', 'Wird nie angezeigt. Leer lassen = unverändert. Neue Zugangsdaten werden vor dem Speichern getestet.'],
        'DB_SSL_CA' => ['db', 'TLS-Zertifikat der Datenbank (Pfad, optional)', 'text', ''],
        'SITE_TITLE' => ['app', 'Titel der Website', 'text', ''],
        'SITE_AUTHOR' => ['app', 'Autorenname (Anzeige, strukturierte Daten)', 'text-opt', 'Erscheint als Autor (Person) in den strukturierten Daten und in der öffentlichen API. Leer = Titel der Website.'],
        'AUTHOR_SAMEAS' => ['app', 'Eigene Profile des Autors (https, kommagetrennt, höchstens 5)', 'https-list', 'z. B. GitHub- und LinkedIn-Profil. Hilft Suchmaschinen, den Autor zuzuordnen. Nur öffentliche Adressen, keine Zugangsdaten.'],
        'APP_URL' => ['app', 'Basis-URL', 'url', 'https://… (http nur für localhost)'],
        'APP_LANG' => ['app', 'Standardsprache', 'enum:de,en', 'Wird verwendet, wenn der Browser keine aktivierte Sprache anfordert und die Besucherin oder der Besucher nichts gewählt hat.'],
        'APP_LANGS' => ['app', 'Aktivierte Sprachen', 'enum:de+en,de,en', 'Sprachen der Oberfläche und der Artikel. Besucher wählen selbst per Umschalter (Cookie, kein Personenbezug).'],
        'RELEASE_BASE_URL' => ['app', 'Download-Basisadresse für Releases (optional)', 'text-opt', 'https://…/releases/download – ohne Versionspfad; ohne Wert erscheinen im Supportbereich keine Download-Links.'],
        'APP_TIMEZONE' => ['app', 'Zeitzone', 'text', 'z. B. Europe/Berlin'],
        'MEDIA_MAX_MB' => ['app', 'Maximale Mediengröße (MB)', 'int', '1–50'],
        'SHORTLINK_PROVIDER' => ['shortlink', 'Dienst für neue Kurzlinks', 'enum:local,http,off', 'local = eigene Datenbank (Standard), http = anderer Dienst mit derselben API, off = nur lange Adressen. Bereits erstellte Kurzlinks bleiben immer erhalten und funktionieren weiter, egal was hier steht.'],
        'SHORTLINK_BASE_URL' => ['shortlink', 'Basis der Kurzadressen (optional)', 'url', 'https://host – leer = Basis-URL der Website. Alte Kurzadressen funktionieren weiter, solange der Host auf diese Installation zeigt.'],
        'SHORTLINK_ENDPOINT' => ['shortlink', 'Endpunkt des fremden Dienstes (nur bei „http“)', 'url', 'https://host des Dienstes mit derselben API (siehe Hilfe „Kurz-URL-API“).'],
        'SHORTLINK_API_KEY' => ['shortlink', 'API-Schlüssel des fremden Dienstes (nur bei „http“)', 'secret', 'Wird nie angezeigt. Leer lassen = unverändert.'],
        'ENTRA_TENANT_ID' => ['entra', 'Mandanten-ID (Tenant)', 'guid', 'Falsche Werte sperren die Anmeldung aus.'],
        'ENTRA_CLIENT_ID' => ['entra', 'Anwendungs-ID (Client)', 'guid', 'Falsche Werte sperren die Anmeldung aus.'],
        'AUDIT_RETENTION_DAYS' => ['retention', 'Audit-Aufbewahrung (Tage)', 'int-opt', 'Mindestens 90. Leer = nie löschen.'],
        'AUDIT_ARCHIVE_RETENTION_DAYS' => ['retention', 'Aufbewahrung der Audit-Archive (Tage)', 'int-opt', 'Mindestens 365. Leer = nie löschen.'],
        'NOTIFY_MAIL_TO' => ['mail', 'Teampostfach (bis zu 5 Adressen)', 'email-list', 'Kommagetrennt. Leer = keine E-Mails.'],
        'NOTIFY_MAIL_FROM' => ['mail', 'Absenderadresse', 'email', ''],
        'NOTIFY_MAIL_TRANSPORT' => ['mail', 'Versandweg', 'enum:php,graph,graph_oauth,smtp', 'php = mail() des Hosters (Absender muss ein Postfach der Domain sein; sendmail_path/sendmail_from setzt der Hoster bzw. eine php.ini im Webspace). graph = Microsoft 365 „im Namen von“ per App-Berechtigung (empfohlen), graph_oauth = Versand als angemeldeter Benutzer (OAuth-Anmeldung unten, Refresh-Token), smtp = eigener SMTP-Server.'],
        'MAIL_CLIENT_ID' => ['mail', 'Anwendungs-ID der Versand-App (Graph/SMTP-OAuth)', 'guid-opt', ''],
        'MAIL_CERT_PATH' => ['mail', 'Zertifikat der Versand-App (Pfad auf dem Server)', 'path', 'z. B. config/certs/blogsite-mail.crt – per SFTP hochgeladen, nur öffentlicher Teil.'],
        'MAIL_KEY_PATH' => ['mail', 'Privater Schlüssel der Versand-App (Pfad auf dem Server)', 'path', 'z. B. config/certs/blogsite-mail.key – nur der Pfad; der Schlüssel wird nie angezeigt oder heruntergeladen.'],
        'SMTP_HOST' => ['mail', 'SMTP-Server', 'text', 'Office 365: smtp.office365.com'],
        'SMTP_PORT' => ['mail', 'SMTP-Port', 'int', '587 (STARTTLS)'],
        'SMTP_AUTH' => ['mail', 'SMTP-Anmeldung', 'enum:xoauth2,plain', 'plain = Benutzer und Passwort (STARTTLS), xoauth2 = Office 365 mit App-Token (kein Passwort)'],
        'SMTP_PASS' => ['mail', 'SMTP-Passwort', 'secret', 'Wird nie angezeigt, nur in config/.env gespeichert. Leer lassen = unverändert.'],
        'SMTP_USER' => ['mail', 'SMTP-Benutzer / Absenderpostfach', 'text', ''],
        'LEGAL_NAME' => ['legal', 'Name des Betreibers', 'text-opt', 'Pflicht für Impressum und Datenschutz. Es werden keine Angaben ergänzt oder erfunden.'],
        'LEGAL_STREET' => ['legal', 'Straße und Hausnummer', 'text-opt', 'Pflicht.'],
        'LEGAL_CITY' => ['legal', 'PLZ und Ort', 'text-opt', 'Pflicht.'],
        'LEGAL_COUNTRY' => ['legal', 'Land', 'text-opt', ''],
        'LEGAL_EMAIL' => ['legal', 'Kontakt-E-Mail', 'email-opt', 'Pflicht.'],
        'LEGAL_PHONE' => ['legal', 'Telefon (optional)', 'text-opt', ''],
        'LEGAL_REGISTER' => ['legal', 'Registerangaben (optional)', 'text-opt', 'z. B. Registergericht und -nummer, falls zutreffend.'],
        'LEGAL_VAT' => ['legal', 'Umsatzsteuer-ID (optional)', 'text-opt', ''],
        'LEGAL_RESPONSIBLE' => ['legal', 'Verantwortlich für Inhalte / Datenschutz (optional)', 'text-opt', ''],
        'LEGAL_REVIEWED' => ['legal', 'Angaben und Seiten wurden vom Betreiber rechtlich geprüft', 'bool', 'Erst dann werden Impressum, Datenschutz und Disclaimer angezeigt. Diese Software bietet keine Rechtsberatung.'],
        'AGENT_LOGIN_OFF' => ['security', 'Eigene Anmeldung für Agent-Benutzer (/auth/agent) abschalten', 'bool', 'Nur einschalten, wenn niemand sich über das lokale Agent-Konto (Passwort/E-Mail-Code) anmeldet; die Seiten antworten dann mit 404. Standard: aus (Anmeldung bleibt erreichbar, ohne Konto nutzlos, mit Ratenbegrenzung).'],
        'PUBLIC_CATALOGS' => ['pubmcp', 'Öffentliche Catalog-Ergebnisse (REST-API und MCP) einschalten', 'bool', 'Nur Ergebnisse öffentlicher, aktiver Catalogs: Titel, Zusammenfassung, Link zur Meldung, Hersteller, Produkte, Kennungen. Nie Quellen, Anreicherungsregeln oder Herkunft (ADR-PUBLIC-007). Standard: aus.'],
        'PUBLIC_MCP' => ['pubmcp', 'Lese-MCP (/mcp/public) einschalten', 'bool', 'Nur lesend, ohne Anmeldung, nur veröffentlichte Artikel, begrenzt auf 60 Aufrufe/Minute je Aufrufer (ADR-PUBLIC-003). Standard: aus.'],
        'PUBLIC_MCP_TOOLS' => ['pubmcp', 'Erlaubte Werkzeuge', 'multi:list_posts,search_posts,get_post,list_tags,get_site_info,list_catalogs,search_catalog_items,get_catalog_item', 'Alle angehakt = alles erlaubt. Abgewählte Werkzeuge sind weder sichtbar noch aufrufbar; Catalog-Werkzeuge gibt es nur, wenn die Catalog-Ergebnisse oben eingeschaltet sind.'],
        'PUBLIC_MCP_AREAS' => ['pubmcp', 'Erlaubte Bereiche', 'multi:blog,recherche,outside', 'Alle angehakt = alle Bereiche. Bei Einschränkung ist der Bereich bei Liste und Suche Pflicht, und die Kategorienliste entfällt. Mindestens ein Bereich.'],
        'PUBLIC_MCP_MAX_LIMIT' => ['pubmcp', 'Höchste Trefferzahl je Aufruf', 'int-opt', 'Leer = 50.'],
        'PUBLIC_MCP_RATE' => ['pubmcp', 'Aufrufe pro Minute und Aufrufer', 'int-opt', 'Leer = 60.'],
        'USAGE_STATS' => ['security', 'Nutzungszähler einschalten (anonyme Tageszähler)', 'bool', 'Zählt Artikel-, Feed-, API- und MCP-Aufrufe je Tag, ohne IP, Referer, User-Agent oder Suchtexte; 90 Tage Aufbewahrung (ADR-PUBLIC-004). Standard: aus.'],
        'SESSION_REVALIDATE_SECONDS' => ['security', 'Rollen-Neubestätigung (Sekunden)', 'int-opt', '300–1800, Standard 600'],
        'DB_ADMIN_EXCEPTION' => ['security', 'Ausnahme: Datenbankbenutzer mit erweiterten Rechten', 'bool', 'Setzt die Prüfung von Fehler auf Warnung (ADR-SEC-001). Ersetzt keine Rechtetrennung.'],
        'SINGLE_PERSON_EXCEPTION' => ['security', 'Vier-Augen-Prinzip ausschalten (Ein-Personen-Freigabe)', 'bool', 'Ist es aus, dürfen Autoren ihre eigenen Entwürfe selbst prüfen und freigeben (auch wer mitbearbeitet hat); im Editor erscheint „Speichern und veröffentlichen“. Veröffentlichen bleibt dem Publisher vorbehalten. Jede Aktion steht weiter im Audit-Protokoll.'],
    ];

    /** Schlüssel, bei denen eine falsche Eingabe die Anmeldung sperren kann → Bestätigung nötig. */
    public const RISKY = ['ENTRA_TENANT_ID', 'ENTRA_CLIENT_ID', 'APP_URL'];

    /**
     * @param array<string,mixed> $post @param array<string,string> $current
     * @return array{values:array<string,string>,errors:array<string,string>,changed:list<string>}
     */
    public static function validate(array $post, array $current): array
    {
        $values = [];
        $errors = [];
        foreach (self::FIELDS as $key => [, $label, $type]) {
            $raw = $post[$key] ?? null;
            if (str_starts_with($type, 'multi:')) {
                if (!isset($post[$key . '__sent'])) {
                    continue; // Feld nicht gesendet: unverändert
                }
                $opts = explode(',', explode(':', $type)[1]);
                $sel = is_array($raw) ? $raw : [];
                $bad = array_filter($sel, static fn($x) => !is_string($x) || preg_match('/^[a-z_]{1,30}$/', $x) !== 1 || !in_array($x, $opts, true));
                if ($bad !== []) {
                    $errors[$key] = "$label: ungültige Auswahl.";
                    continue;
                }
                $picked = array_values(array_intersect($opts, $sel));
                $new = count($picked) === count($opts) ? '' : ($picked === [] ? 'none' : implode(',', $picked));
            } elseif ($type === 'bool') {
                $new = ($raw === '1') ? '1' : '';
            } elseif (!is_string($raw)) {
                continue; // nicht gesendet: unverändert
            } else {
                $new = trim($raw);
            }
            if ($type === 'secret' && $new === '') {
                continue;
            }
            if (preg_match('/[\r\n\0]/', $new)) {
                $errors[$key] = 'Ungültige Zeichen.';
                continue;
            }
            if ($new === ($current[$key] ?? '') && $type !== 'secret') {
                continue; // unverändert (auch leer): nichts zu prüfen, nichts zu schreiben
            }
            $err = self::check($key, $type, $new);
            if ($err !== null) {
                $errors[$key] = "$label: $err";
                continue;
            }
            if ($new !== ($current[$key] ?? '') || $type === 'secret') {
                $values[$key] = $new;
            }
        }
        return ['values' => $values, 'errors' => $errors, 'changed' => array_keys($values)];
    }

    /** Auswahlfeld: leer = alles, „none“ = nichts, sonst Liste aus der Allowlist (nur [a-z_], kommagetrennt, ohne Doppelte). */
    private static function checkMulti(string $key, string $type, string $v): ?string
    {
        $valid = explode(',', explode(':', $type)[1]);
        if ($v === 'none') {
            return $key === 'PUBLIC_MCP_AREAS' ? 'Mindestens ein Bereich muss erlaubt sein.' : null;
        }
        if (preg_match('/^[a-z_]{1,30}(,[a-z_]{1,30}){0,15}$/', $v) !== 1) {
            return 'ungültige Auswahl.';
        }
        $parts = explode(',', $v);
        return !array_diff($parts, $valid) && count($parts) === count(array_unique($parts)) ? null : 'unbekannte Auswahl.';
    }

    private static function check(string $key, string $type, string $v): ?string
    {
        $optional = str_ends_with($type, '-opt') || $type === 'https-list' || str_starts_with($key, 'SHORTLINK_') || $type === 'bool' || str_starts_with($type, 'multi:') || in_array($key, ['DB_SSL_CA', 'SITE_TITLE', 'NOTIFY_MAIL_TO', 'NOTIFY_MAIL_FROM', 'SMTP_USER', 'SMTP_HOST', 'AGENT_API_AUDIENCE', 'SMTP_PORT', 'NOTIFY_MAIL_TRANSPORT', 'SMTP_AUTH', 'MEDIA_MAX_MB', 'MAIL_CERT_PATH', 'MAIL_KEY_PATH'], true);
        if ($v === '') {
            return $optional ? null : 'darf nicht leer sein.';
        }
        $base = explode(':', $type)[0];
        switch ($base) {
            case 'secret':
                return strlen($v) <= 200 ? null : 'zu lang.';
            case 'int':
            case 'int-opt':
                if (preg_match('/^\d{1,6}$/', $v) !== 1) {
                    return 'ganze Zahl erwartet.';
                }
                $n = (int) $v;
                $range = self::RANGES[$key] ?? [0, 999999];
                return $n >= $range[0] && $n <= $range[1] ? null : "Wert zwischen {$range[0]} und {$range[1]}.";
            case 'url':
                $u = parse_url($v);
                $ok = $u !== false && isset($u['host']) && !isset($u['user'], $u['pass']) && (($u['scheme'] ?? '') === 'https' || (($u['scheme'] ?? '') === 'http' && in_array($u['host'], ['localhost', '127.0.0.1'], true)))
                    && !isset($u['query'], $u['fragment']) && ($u['path'] ?? '') === '' && strlen($v) <= 200;
                return $ok ? null : 'nur https://host (http nur für localhost), ohne Pfad.';
            case 'guid':
            case 'guid-opt':
                return preg_match('/^[0-9a-f]{8}-([0-9a-f]{4}-){3}[0-9a-f]{12}$/i', $v) === 1 ? null : 'GUID erwartet.';
            case 'email':
            case 'email-opt':
                return filter_var($v, FILTER_VALIDATE_EMAIL) !== false && strlen($v) <= 120 ? null : 'ungültige Adresse.';
            case 'https-list':
                $list = array_map('trim', explode(',', $v));
                $bad = array_filter($list, static fn($u) => preg_match('#^https://[A-Za-z0-9]([A-Za-z0-9.-]{0,120}[A-Za-z0-9])?(/[A-Za-z0-9._~%/+-]{0,120})?$#', $u) !== 1);
                return count($list) <= 5 && !$bad && count($list) === count(array_unique($list)) ? null : 'bis zu 5 verschiedene Adressen der Form https://host/pfad, kommagetrennt.';
            case 'email-list':
                $list = array_filter(array_map('trim', explode(',', $v)));
                if (count($list) > 5 || array_filter($list, static fn($a) => filter_var($a, FILTER_VALIDATE_EMAIL) === false)) {
                    return 'bis zu 5 gültige Adressen, kommagetrennt.';
                }
                return null;
            case 'path':
                // relativ unter config/certs/ oder absolut; nie mit .. und nie im öffentlichen Ordner
                return preg_match('#^(config/certs/[A-Za-z0-9._-]{1,60}\.(crt|pem|key|cer)|/[A-Za-z0-9._/-]{1,200})$#', $v) === 1 && !str_contains($v, '..') && !str_contains($v, '/public/') ? null : 'Pfad ungültig (config/certs/<Name>.crt|key oder absoluter Pfad).';
            case 'bool':
                return null;
            case 'multi':
                return self::checkMulti($key, $type, $v);
            case 'enum':
                return in_array($v, explode(',', explode(':', $type)[1]), true) ? null : 'unzulässiger Wert.';
            default: // text
                if ($key === 'APP_TIMEZONE') {
                    return in_array($v, \DateTimeZone::listIdentifiers(), true) ? null : 'unbekannte Zeitzone.';
                }
                if ($key === 'DB_HOST' || $key === 'SMTP_HOST') {
                    return preg_match('/^[A-Za-z0-9]([A-Za-z0-9.-]{0,251}[A-Za-z0-9])?$/', $v) === 1 ? null : 'Hostname ungültig.';
                }
                if ($key === 'DB_NAME' || $key === 'DB_USER') {
                    return preg_match('/^[A-Za-z0-9_.@-]{1,64}$/', $v) === 1 ? null : 'nur Buchstaben, Ziffern, _ . @ -';
                }
                return mb_strlen($v) <= 200 ? null : 'zu lang.';
        }
    }
}
