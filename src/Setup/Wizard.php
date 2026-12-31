<?php
declare(strict_types=1);

namespace BlogSite\Setup;

use BlogSite\Auth\{Authorization, CurlHttp, OidcException};
use PDO;

/**
 * Ablauf des Setup-Assistenten (Setup-ADR, Abschnitt 2). Jeder Schritt validiert serverseitig und
 * aktiviert Konfiguration erst nach erfolgreicher Prüfung. Geheimnisse werden nie wieder angezeigt.
 */
final class Wizard
{
    public const STEPS = [
        '01' => ['Systemvoraussetzungen', false],
        '02' => ['Datenbank', false],
        '03' => ['Allgemeine Einstellungen', false],
        '04' => ['Microsoft Entra ID', false],
        '05' => ['Zertifikat', false],
        '06' => ['Entra-Checkliste', false],
        '07' => ['Anmeldung und Rollenprüfung', false],
        '08' => ['age-Empfängerschlüssel', false],
        '09' => ['MCP-Server', true],
        '10' => ['KI-Agenten', true],
        '11' => ['Sicherheitsprüfung und Migrationen', false],
        '12' => ['Connect, Release, Support und Rechtliches', true],
        '13' => ['MCP und KI-Integrationen', true],
        '14' => ['Abschluss', false],
    ];

    /** Voraussetzungen je Schritt */
    private const NEEDS = ['03' => ['02'], '04' => ['03'], '05' => ['03'], '06' => ['04', '05'], '07' => ['04', '05', '06'], '09' => ['03'], '10' => ['03'], '11' => ['02', '03', '04', '05', '08'], '12' => ['03'], '13' => ['11'], '14' => ['07', '11']];
    private const REQUIRED = ['02', '03', '04', '05', '07', '08', '11'];

    private ConfigWriter $writer;

    public function __construct(private readonly string $root, private readonly string $configDir, private readonly SetupState $state)
    {
        $this->writer = new ConfigWriter($configDir . '/.env');
    }

    /** @return list<array{id:string,label:string,status:string,optional:bool,locked:bool}> */
    public function overview(): array
    {
        $out = [];
        foreach (self::STEPS as $key => [$label, $optional]) {
            $id = (string) $key; // numerische Schlüssel wie "10" werden von PHP zu int
            $status = $id === '01' ? 'always' : $this->state->status($id);
            $out[] = ['id' => $id, 'label' => $label, 'status' => $status, 'optional' => $optional, 'locked' => !$this->unlocked($id)];
        }
        return $out;
    }

    public function unlocked(string $step): bool
    {
        foreach (self::NEEDS[$step] ?? [] as $need) {
            if (!in_array($this->state->status($need), ['done', 'skipped'], true)) {
                return false;
            }
        }
        return true;
    }

    /** @return list<string> Gründe, die den Abschluss verhindern */
    public function finishBlockers(): array
    {
        $b = [];
        foreach (self::REQUIRED as $id) {
            if ($this->state->status($id) !== 'done') {
                $b[] = 'Schritt ' . $id . ' (' . self::STEPS[$id][0] . ') ist nicht abgeschlossen.';
            }
        }
        $s = $this->state->all();
        if (empty($s['admin']['oid'])) {
            $b[] = 'Es fehlt eine erfolgreiche Entra-Anmeldung mit Administratorrolle.';
        }
        if (($s['security']['errors'] ?? 1) !== 0) {
            $b[] = 'Die Sicherheitsprüfung hat Fehler oder wurde nicht erfolgreich ausgeführt.';
        }
        return $b;
    }

    /** @return array<string,string> */
    public function cfg(): array
    {
        return $this->writer->read();
    }

    /* ---------------- Ansichten ---------------- */

    /** @return array<string,mixed> */
    public function view(string $step, ?PDO $pdo = null): array
    {
        $c = $this->cfg();
        $base = rtrim($c['APP_URL'] ?? '', '/');
        $s = $this->state->all();
        return match ($step) {
            '02' => ['host' => $c['DB_HOST'] ?? '127.0.0.1', 'port' => $c['DB_PORT'] ?? '3306', 'name' => $c['DB_NAME'] ?? '', 'user' => $c['DB_USER'] ?? '', 'passSet' => ($c['DB_PASS'] ?? '') !== '', 'ssl' => $c['DB_SSL_CA'] ?? ''],
            '03' => ['title' => $c['SITE_TITLE'] ?? 'BlogSite', 'url' => $c['APP_URL'] ?? '', 'lang' => $c['APP_LANG'] ?? 'de', 'tz' => $c['APP_TIMEZONE'] ?? 'Europe/Berlin', 'media' => $c['MEDIA_MAX_MB'] ?? '10', 'phpMax' => ini_get('upload_max_filesize') . ' / ' . ini_get('post_max_size')],
            '04' => ['tenant' => $c['ENTRA_TENANT_ID'] ?? '', 'client' => $c['ENTRA_CLIENT_ID'] ?? '', 'redirect' => $base . '/auth/callback', 'rolesJson' => json_encode(self::appRoles(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), 'base' => $base],
            '05' => ['cert' => $this->certInfo()],
            '06' => ['items' => $this->checklist($c, $s), 'probe' => $s['tenant_probe'] ?? null, 'redirect' => $base . '/auth/callback', 'cert' => $this->certInfo()],
            '07' => ['admin' => $s['admin'] ?? null, 'denied' => $s['admin_denied'] ?? null, 'configured' => $this->entraReady($c)],
            '08' => ['recipient' => $c['AGE_RECIPIENT'] ?? ''],
            '09' => ['servers' => $this->readJson('mcp.json')['servers'] ?? []],
            '10' => ['agents' => $this->readJson('agents.json')['agents'] ?? [], 'tz' => $c['APP_TIMEZONE'] ?? 'Europe/Berlin'],
            '11' => ['result' => $s['security'] ?? null],
            '12' => $this->connectInfo($c),
            '13' => $this->mcpProfileView($c, $pdo),
            '14' => ['blockers' => $this->finishBlockers(), 'steps' => $this->overview()],
            default => [],
        };
    }

    /* ---------------- Aktionen ---------------- */

    /** @param array<string,mixed> $in @return array{ok:bool,message:string} */
    public function submit(string $step, array $in, ?PDO $pdo = null): array
    {
        if (!isset(self::STEPS[$step]) || $step === '01') {
            return $this->fail('Unbekannter Schritt.');
        }
        if (!$this->unlocked($step)) {
            return $this->fail('Zuerst die vorherigen Schritte abschließen.');
        }
        return match ($step) {
            '02' => $this->saveDb($in),
            '03' => $this->saveGeneral($in),
            '04' => $this->saveEntra($in),
            '05' => $this->makeCert(),
            '06' => $this->saveChecklist($in),
            '08' => $this->saveAge($in),
            '09' => $this->saveMcp($in),
            '10' => $this->saveAgent($in),
            '11' => $this->securityAndMigrate($pdo),
            '12' => $this->saveConnectInfo($in),
            '13' => $this->saveMcpProfile($in, $pdo),
            default => $this->fail('Dieser Schritt hat keine Eingabe.'),
        };
    }

    /** @param array<string,mixed> $in */
    private function saveDb(array $in): array
    {
        $old = $this->cfg();
        [$host, $e1] = Validators::dbHost((string) ($in['host'] ?? ''));
        [$name, $e2] = Validators::identifier((string) ($in['name'] ?? ''), 'Datenbankname');
        [$user, $e3] = Validators::identifier((string) ($in['user'] ?? ''), 'Benutzer', 80);
        [$port, $e4] = Validators::intRange((string) ($in['port'] ?? ''), 1, 65535, 'Port');
        $pass = (string) ($in['pass'] ?? '');
        if ($pass === '') {
            $pass = $old['DB_PASS'] ?? ''; // leer lassen = vorhandenes Passwort behalten
        }
        $ssl = trim((string) ($in['ssl'] ?? ''));
        if ($err = $e1 ?? $e2 ?? $e3 ?? $e4) {
            return $this->fail($err);
        }
        if ($ssl !== '' && !is_file($ssl)) {
            return $this->fail('Die CA-Datei für TLS wurde nicht gefunden.');
        }
        try {
            $opts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5];
            if ($ssl !== '') {
                $opts[PDO::MYSQL_ATTR_SSL_CA] = $ssl;
            }
            $pdo = new PDO("mysql:host=$host;port=$port;dbname=$name;charset=utf8mb4", $user, $pass, $opts);
            $pdo->query('SELECT VERSION()');
        } catch (\Throwable $e) {
            $code = $e instanceof \PDOException ? (string) ($e->errorInfo[1] ?? $e->getCode()) : 'unbekannt';
            return $this->fail("Verbindung fehlgeschlagen (Fehlercode $code). Host, Port, Name und Zugangsdaten prüfen.");
        }
        $this->writer->merge(['DB_HOST' => $host, 'DB_PORT' => (string) $port, 'DB_NAME' => $name, 'DB_USER' => $user, 'DB_PASS' => $pass, 'DB_SSL_CA' => $ssl]);
        $this->state->done('02');
        return $this->ok('Datenbankverbindung erfolgreich geprüft und gespeichert.');
    }

    /** @param array<string,mixed> $in */
    private function saveGeneral(array $in): array
    {
        $loop = in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
        [$url, $e1] = Validators::baseUrl((string) ($in['url'] ?? ''), $loop);
        [$title, $e2] = Validators::title((string) ($in['title'] ?? ''));
        [$tz, $e3] = Validators::timezone((string) ($in['tz'] ?? ''));
        [$lang, $e4] = Validators::choice((string) ($in['lang'] ?? ''), ['de'], 'Sprache');
        [$media, $e5] = Validators::intRange((string) ($in['media'] ?? ''), 1, 100, 'Medienlimit (MB)');
        if ($err = $e1 ?? $e2 ?? $e3 ?? $e4 ?? $e5) {
            return $this->fail($err);
        }
        $this->writer->merge(['APP_URL' => $url, 'SITE_TITLE' => $title, 'APP_TIMEZONE' => $tz, 'APP_LANG' => $lang, 'MEDIA_MAX_MB' => (string) $media] + (isset($this->cfg()['APP_SECRET']) ? [] : ['APP_SECRET' => base64_encode(random_bytes(32))]));
        $this->state->done('03');
        return $this->ok('Allgemeine Einstellungen gespeichert.');
    }

    /** @param array<string,mixed> $in */
    private function saveEntra(array $in): array
    {
        [$t, $e1] = Validators::guid((string) ($in['tenant'] ?? ''));
        [$c, $e2] = Validators::guid((string) ($in['client'] ?? ''));
        if ($err = $e1 ?? $e2) {
            return $this->fail($err);
        }
        if (($in['account'] ?? 'single') !== 'single') {
            return $this->fail('Unterstützt wird ausschließlich Single Tenant.');
        }
        $this->writer->merge(['ENTRA_TENANT_ID' => $t, 'ENTRA_CLIENT_ID' => $c]);
        $this->state->done('04');
        return $this->ok('Entra-Angaben gespeichert.');
    }

    private function makeCert(): array
    {
        $base = $this->configDir . '/certs/blogsite-entra';
        if (is_file("$base.key")) {
            return $this->ok('Es existiert bereits ein Zertifikat. Ein Wechsel erfolgt kontrolliert über die Zertifikatsrotation.');
        }
        try {
            $g = new CertificateGenerator();
            $host = (string) parse_url($this->cfg()['APP_URL'] ?? '', PHP_URL_HOST);
            $cert = $g->generate('BlogSite-Entra' . ($host !== '' ? '-' . $host : ''), 365, 3072, getenv('OPENSSL_CONF') ?: null);
            $g->store($cert, $this->configDir . '/certs', $this->root . '/public');
        } catch (\Throwable) {
            return $this->fail('Das Zertifikat konnte nicht erzeugt werden. OpenSSL-Konfiguration prüfen.');
        }
        $this->writer->merge(['ENTRA_CERT_PATH' => "$base.crt", 'ENTRA_KEY_PATH' => "$base.key", 'ENTRA_CERT_THUMBPRINT' => $cert['thumbprintSha1']]);
        $this->state->done('05');
        return $this->ok('Zertifikat erzeugt. Lade die .cer-Datei in Entra hoch und vergleiche den Fingerabdruck.');
    }

    /** @param array<string,mixed> $in */
    private function saveChecklist(array $in): array
    {
        if (($in['action'] ?? '') === 'probe') {
            return $this->probeTenant();
        }
        $checked = array_keys(array_filter((array) ($in['item'] ?? [])));
        $valid = array_column($this->checklist($this->cfg(), $this->state->all()), 'id');
        $this->state->update(static function (array $s) use ($checked, $valid) {
            $s['checklist'] = array_values(array_intersect($checked, $valid));
            return $s;
        });
        $open = array_filter($this->checklist($this->cfg(), $this->state->all()), static fn($i) => $i['required'] && !$i['done']);
        if ($open) {
            return $this->fail('Noch offen: ' . implode(', ', array_column($open, 'label')));
        }
        $this->state->done('06');
        return $this->ok('Checkliste gespeichert.');
    }

    private function probeTenant(): array
    {
        $c = $this->cfg();
        $ok = false;
        try {
            $doc = json_decode((new CurlHttp())->get('https://login.microsoftonline.com/' . ($c['ENTRA_TENANT_ID'] ?? '') . '/v2.0/.well-known/openid-configuration'), true);
            $ok = is_array($doc) && ($doc['issuer'] ?? '') === 'https://login.microsoftonline.com/' . ($c['ENTRA_TENANT_ID'] ?? '') . '/v2.0';
        } catch (OidcException) {
            $ok = false;
        }
        $this->state->update(static function (array $s) use ($ok) {
            $s['tenant_probe'] = ['ok' => $ok, 'at' => time()];
            return $s;
        });
        return $ok ? $this->ok('Tenant erreichbar und Issuer bestätigt (technisch verifiziert).') : $this->fail('Der Tenant konnte nicht bestätigt werden (GUID oder Netzwerk prüfen).');
    }

    /** @param array<string,mixed> $in */
    private function saveAge(array $in): array
    {
        [$k, $err] = Validators::ageRecipient((string) ($in['recipient'] ?? ''));
        if ($err) {
            return $this->fail($err);
        }
        $this->writer->merge(['AGE_RECIPIENT' => $k]);
        $this->state->done('08');
        return $this->ok('Öffentlicher Empfängerschlüssel gespeichert.');
    }

    /**
     * Schritt 12 (optional): zeigt den Stand von Connect, Release-Manifest, Support und Rechtstexten. Es werden keine Angaben erfunden;
     * die Betreiberdaten pflegt der Administrator später unter Admin → Einstellungen → „Rechtliche Angaben“.
     * @param array<string,string> $c @return array<string,mixed>
     */
    private function connectInfo(array $c): array
    {
        $dl = \BlogSite\Support::downloads($this->root . '/release-manifest.json', (string) ($c['RELEASE_BASE_URL'] ?? ''));
        return ['api' => \BlogSite\Connect\ConnectApi::SERVER_API, 'appUrl' => (string) ($c['APP_URL'] ?? ''), 'release' => $dl === null ? null : ['version' => $dl['version'], 'compatible' => $dl['compatible'], 'image' => $dl['image'] !== null],
            'releaseBase' => (string) ($c['RELEASE_BASE_URL'] ?? ''), 'legalMissing' => \BlogSite\Legal::missing($c), 'legalReviewed' => \BlogSite\Legal::reviewed($c)];
    }

    /** @param array<string,mixed> $in */
    private function saveConnectInfo(array $in): array
    {
        $this->state->done('12', ($in['action'] ?? '') === 'skip' ? 'skipped' : 'done');
        return $this->ok(($in['action'] ?? '') === 'skip' ? 'Übersprungen. Connect und Rechtliches lassen sich später im Administrationscenter einrichten.' : 'Zur Kenntnis genommen.');
    }

    /** @param array<string,mixed> $in */
    private function saveMcp(array $in): array
    {
        $action = (string) ($in['action'] ?? 'add');
        $data = $this->readJson('mcp.json') + ['servers' => []];
        if ($action === 'skip') {
            $this->state->done('09', 'skipped');
            return $this->ok('MCP übersprungen. Du kannst es später im Administrationscenter einrichten.');
        }
        if ($action === 'finish') {
            $this->state->done('09');
            return $this->ok('MCP-Konfiguration übernommen.');
        }
        if ($action === 'remove') {
            $data['servers'] = array_values(array_filter($data['servers'], static fn($s) => $s['name'] !== (string) ($in['name'] ?? '')));
            $this->writeJson('mcp.json', $data);
            return $this->ok('Server entfernt.');
        }
        [$name, $e1] = Validators::identifier((string) ($in['name'] ?? ''), 'Name', 40);
        [$url, $e2] = Validators::publicHttpsUrl((string) ($in['url'] ?? ''));
        [$tr, $e3] = Validators::choice((string) ($in['transport'] ?? ''), ['streamable-http', 'sse'], 'Transport');
        [$auth, $e4] = Validators::choice((string) ($in['auth'] ?? ''), ['none', 'bearer', 'entra'], 'Authentifizierung');
        [$tools, $e5] = Validators::toolNames((string) ($in['tools'] ?? ''));
        $ref = null;
        $e6 = null;
        if ($auth === 'bearer') {
            [$ref, $e6] = Validators::secretRef((string) ($in['secret_ref'] ?? ''));
        }
        if ($err = $e1 ?? $e2 ?? $e3 ?? $e4 ?? $e5 ?? $e6) {
            return $this->fail($err);
        }
        $data['servers'] = array_values(array_filter($data['servers'], static fn($s) => $s['name'] !== $name));
        // Nur der Name eines Secrets in der externen Laufzeit wird gespeichert, nie der Wert (STRATO-ADR).
        $data['servers'][] = ['name' => $name, 'url' => $url, 'transport' => $tr, 'auth' => $auth, 'secretRef' => $ref, 'allowedTools' => $tools, 'enabled' => false];
        $this->writeJson('mcp.json', $data);
        return $this->ok('Server gespeichert (deaktiviert, bis er ausdrücklich freigegeben wird).');
    }

    /** @param array<string,string> $c @return array<string,mixed> */
    private function mcpProfileView(array $c, ?PDO $pdo): array
    {
        $profiles = array_filter(\BlogSite\Mcp\Profiles::all(), static fn($p) => !empty($p['setup']));
        if ($pdo === null) {
            return ['available' => false, 'profiles' => $profiles];
        }
        $now = static fn() => new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        try {
            $ps = new \BlogSite\Mcp\ProfileSetup($pdo, $now);
            $cur = $ps->current();
            $sel = (string) ($_GET['profile'] ?? '');
            $sel = \BlogSite\Mcp\Profiles::get($sel) !== null ? $sel : ($cur['profile'] ?? 'research_reader');
            $diag = new \BlogSite\Mcp\Diagnostics($pdo, $now, (string) ($c['APP_URL'] ?? ''));
            return ['available' => true, 'profiles' => $profiles, 'selected' => $sel, 'plan' => $ps->plan($sel, (string) ($c['APP_URL'] ?? '')), 'checks' => $diag->system($sel, $ps->granted()), 'current' => $cur];
        } catch (\Throwable) {
            return ['available' => false, 'profiles' => $profiles]; // Tabellen fehlen: erst Schritt „Migrationen“ ausführen
        }
    }

    /** @param array<string,mixed> $in */
    private function saveMcpProfile(array $in, ?PDO $pdo): array
    {
        $action = (string) ($in['action'] ?? 'apply');
        if ($action === 'skip') {
            $this->state->done('13', 'skipped');
            return $this->ok('Übersprungen. MCP und KI-Integrationen lassen sich später unter Administration → MCP-Plattform → Einrichtung einrichten; die Einrichtung von BlogSite ist davon unabhängig.');
        }
        if ($pdo === null) {
            return $this->fail('Keine Datenbankverbindung. Erst Schritt 11 (Migrationen) abschließen.');
        }
        try {
            $ps = new \BlogSite\Mcp\ProfileSetup($pdo, static fn() => new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
            if ($action === 'finish') {
                $this->state->done('13');
                return $this->ok('MCP-Einrichtung übernommen.');
            }
            $r = $ps->apply((string) ($in['profile'] ?? ''), ($in['confirm'] ?? '') === '1', $this->state->all()['admin']['oid'] ?? null);
            $this->state->done('13');
            return $this->ok('Profil angewendet (' . $r['changed'] . ' Werkzeugfreigaben geändert). Es wurden keine Tokens, Clients oder Rollen verändert.');
        } catch (\InvalidArgumentException $e) {
            return $this->fail($e->getMessage());
        } catch (\Throwable) {
            return $this->fail('Das Profil konnte nicht angewendet werden (Datenbank). Es wurde nichts geändert.');
        }
    }

    /** @param array<string,mixed> $in */
    private function saveAgent(array $in): array
    {
        $action = (string) ($in['action'] ?? 'add');
        $data = $this->readJson('agents.json') + ['agents' => []];
        if ($action === 'skip') {
            $this->state->done('10', 'skipped');
            return $this->ok('KI-Agenten übersprungen. Du kannst sie später einrichten.');
        }
        if ($action === 'finish') {
            $this->state->done('10');
            return $this->ok('Agenten-Konfiguration übernommen.');
        }
        if ($action === 'remove') {
            $data['agents'] = array_values(array_filter($data['agents'], static fn($a) => $a['name'] !== (string) ($in['name'] ?? '')));
            $this->writeJson('agents.json', $data);
            return $this->ok('Agent entfernt.');
        }
        [$name, $e1] = Validators::identifier((string) ($in['name'] ?? ''), 'Name', 40);
        [$prov, $e2] = Validators::choice((string) ($in['provider'] ?? ''), ['openai', 'google', 'azure_foundry'], 'Anbieter');
        [$model, $e3] = Validators::model((string) ($in['model'] ?? ''));
        [$hosts, $e4] = Validators::sourceHosts((string) ($in['sources'] ?? ''));
        [$sched, $e5] = Validators::choice((string) ($in['schedule'] ?? ''), ['manual', 'daily', 'weekly'], 'Zeitplan');
        [$time, $e6] = $sched === 'manual' ? ['', null] : Validators::time((string) ($in['time'] ?? ''));
        [$budget, $e7] = Validators::intRange((string) ($in['budget'] ?? ''), 0, 10000, 'Monatsbudget (EUR)');
        [$runtime, $e8] = Validators::intRange((string) ($in['runtime'] ?? ''), 1, 120, 'Laufzeitlimit (Minuten)');
        [$ref, $e9] = Validators::secretRef((string) ($in['secret_ref'] ?? ''));
        $day = null;
        if ($sched === 'weekly') {
            [$day, $e10] = Validators::choice((string) ($in['weekday'] ?? ''), ['mo', 'di', 'mi', 'do', 'fr', 'sa', 'so'], 'Wochentag');
        }
        if ($err = $e1 ?? $e2 ?? $e3 ?? $e4 ?? $e5 ?? $e6 ?? $e7 ?? $e8 ?? $e9 ?? ($e10 ?? null)) {
            return $this->fail($err);
        }
        $data['agents'] = array_values(array_filter($data['agents'], static fn($a) => $a['name'] !== $name));
        // Keine Anweisungen/Prompts und keine Zugangsdaten auf dem Host; Agenten besitzen keine Publikationsrechte (STRATO-ADR).
        $data['agents'][] = ['name' => $name, 'provider' => $prov, 'model' => $model, 'sourceHosts' => $hosts, 'schedule' => $sched, 'time' => $time, 'weekday' => $day, 'budgetEurMonth' => $budget, 'maxRuntimeMin' => $runtime, 'secretRef' => $ref, 'enabled' => false, 'canPublish' => false];
        $this->writeJson('agents.json', $data);
        return $this->ok('Agent gespeichert (deaktiviert, kann nicht veröffentlichen).');
    }

    private function securityAndMigrate(?PDO $pdo): array
    {
        if (!$pdo) {
            return $this->fail('Keine Datenbankverbindung. Bitte Schritt 02 prüfen.');
        }
        try {
            $applied = Migrator::run($pdo, $this->root . '/migrations');
        } catch (\Throwable) {
            return $this->fail('Migration fehlgeschlagen. Datenbankrechte und Schema prüfen.');
        }
        $results = (new SecurityCheck())->run($this->cfg(), $this->configDir, $this->root . '/public', $pdo);
        $errors = count(array_filter($results, static fn($r) => $r['state'] === 'error'));
        $this->state->update(static function (array $s) use ($results, $errors, $applied) {
            $s['security'] = ['results' => $results, 'errors' => $errors, 'applied' => $applied, 'at' => time()];
            return $s;
        });
        if ($errors > 0) {
            return $this->fail("Sicherheitsprüfung: $errors Fehler. Der Abschluss ist blockiert.");
        }
        $this->state->done('11');
        return $this->ok('Migrationen angewendet und Sicherheitsprüfung bestanden.');
    }

    /** Abschluss: nur, wenn alle serverseitigen Bedingungen erfüllt sind. */
    public function finish(): array
    {
        if ($blockers = $this->finishBlockers()) {
            return $this->fail('Abschluss blockiert: ' . $blockers[0]);
        }
        file_put_contents($this->configDir . '/installed.lock', json_encode(['installed_at' => gmdate('c'), 'admin_oid' => $this->state->all()['admin']['oid'] ?? null]), LOCK_EX);
        @chmod($this->configDir . '/installed.lock', 0600);
        return $this->ok('Einrichtung abgeschlossen.');
    }

    /* ---------------- Hilfen ---------------- */

    /** @param array<string,string> $c @param array<string,mixed> $s @return list<array{id:string,label:string,kind:string,done:bool,required:bool,hint:string}> */
    private function checklist(array $c, array $s): array
    {
        $manual = $s['checklist'] ?? [];
        $m = static fn(string $id, string $label, bool $required, string $hint = '') => ['id' => $id, 'label' => $label, 'kind' => 'manual', 'done' => in_array($id, $manual, true), 'required' => $required, 'hint' => $hint];
        return [
            $m('register', 'App registrations öffnen und BlogSite registrieren', true, 'Entra Admin Center → App registrations → New registration'),
            $m('account', 'Unterstützten Kontotyp wählen: Single Tenant', true),
            ['id' => 'ids', 'label' => 'Tenant ID und Client ID in BlogSite übernommen', 'kind' => 'verified', 'done' => $this->entraIdsOk($c), 'required' => true, 'hint' => 'Automatisch geprüft (Format)'],
            $m('redirect', 'Authentication → Plattform Web → Redirect URI exakt übernehmen', true),
            ['id' => 'logout', 'label' => 'Front-Channel-Logout-URL: nicht verwenden', 'kind' => 'verified', 'done' => true, 'required' => false, 'hint' => 'BlogSite sendet frame-ancestors \'none\'; Front-Channel-Logout in einem iFrame wäre blockiert. Abmeldung erfolgt in BlogSite.'],
            $m('cert', 'Certificates & secrets → Certificates: öffentliches .cer hochladen, Fingerabdruck vergleichen', true),
            $m('roles', 'App Roles anlegen (JSON-Vorlage aus Schritt 04)', true),
            $m('assign', 'Enterprise applications: Benutzer/Gruppen den App Roles zuweisen, mindestens einen Administrator', true),
            $m('perms', 'API-Berechtigungen nur bei konkretem Bedarf vergeben (keine pauschalen Graph-Rechte)', false),
        ];
    }

    /** @param array<string,string> $c */
    private function entraIdsOk(array $c): bool
    {
        return Validators::guid($c['ENTRA_TENANT_ID'] ?? '')[0] !== null && Validators::guid($c['ENTRA_CLIENT_ID'] ?? '')[0] !== null;
    }

    /** @param array<string,string> $c */
    private function entraReady(array $c): bool
    {
        return $this->entraIdsOk($c) && is_file($c['ENTRA_CERT_PATH'] ?? '') && is_file($c['ENTRA_KEY_PATH'] ?? '') && ($c['APP_URL'] ?? '') !== '';
    }

    /** @return array{sha1:string,sha256:string,validTo:string}|null */
    private function certInfo(): ?array
    {
        $f = $this->configDir . '/certs/blogsite-entra.crt';
        if (!is_file($f)) {
            return null;
        }
        $pem = (string) file_get_contents($f);
        $der = (string) base64_decode((string) preg_replace('/-----[^-]+-----|\s+/', '', $pem), true);
        $i = openssl_x509_parse($pem);
        return ['sha1' => strtoupper(sha1($der)), 'sha256' => strtoupper(hash('sha256', $der)), 'validTo' => gmdate('d.m.Y', (int) ($i['validTo_time_t'] ?? 0)) . ' (UTC)'];
    }

    /** App-Roles-Manifest zum Einfügen in Entra (IDs deterministisch, damit die Vorlage stabil bleibt). @return list<array<string,mixed>> */
    public static function appRoles(): array
    {
        $names = [
            Authorization::USER => ['Benutzer', 'Persönlicher Bereich'],
            Authorization::AUTHOR => ['Autor', 'Artikel und Entwürfe erstellen'],
            Authorization::EDITOR => ['Redakteur', 'Redaktionelle Bearbeitung'],
            Authorization::REVIEWER => ['Reviewer', 'Inhalte und Quellen prüfen'],
            Authorization::PUBLISHER => ['Publisher', 'Geprüfte Artikel veröffentlichen'],
            Authorization::ADMIN => ['Administrator', 'Anwendung administrieren'],
            Authorization::AUDITOR => ['Auditor', 'Audit-Protokolle einsehen'],
            Authorization::RUNTIME_ADMIN => ['Runtime Administrator', 'Runtimes koppeln, bestätigen, widerrufen'],
            Authorization::WORKLOAD_ADMIN => ['Workload Administrator', 'Komponenten und KI-Provider verwalten und zuweisen'],
            Authorization::WORKLOAD_OPERATOR => ['Workload Operator', 'Komponenten starten, pausieren und beobachten'],
            Authorization::MCP_ADMIN => ['MCP Administrator', 'MCP-Server und Werkzeuge freigeben'],
            Authorization::SECURITY_ADMIN => ['Security Administrator', 'Sicherheit, Zertifikate und Audit einsehen'],
            Authorization::VIEWER => ['Viewer', 'Control Plane nur lesen'],
            Authorization::AGENT => ['KI-Agent', 'Aktualisierungsvorschläge einreichen (Anwendungsidentität, kein Veröffentlichungsrecht)'],
        ];
        $out = [];
        foreach ($names as $value => [$display, $desc]) {
            $out[] = ['allowedMemberTypes' => $value === Authorization::AGENT ? ['Application'] : ['User'], 'description' => $desc, 'displayName' => $display, 'id' => self::roleGuid($value), 'isEnabled' => true, 'value' => $value];
        }
        return $out;
    }

    public static function roleGuid(string $value): string
    {
        $h = sha1('blogsite-role:' . $value);
        return sprintf('%s-%s-5%s-%s%s-%s', substr($h, 0, 8), substr($h, 8, 4), substr($h, 13, 3), dechex(8 | (hexdec($h[16]) & 3)), substr($h, 17, 3), substr($h, 20, 12));
    }

    /** @return array<string,mixed> */
    private function readJson(string $name): array
    {
        $f = $this->configDir . '/' . $name;
        $d = is_file($f) ? json_decode((string) file_get_contents($f), true) : null;
        return is_array($d) ? $d : [];
    }

    /** @param array<string,mixed> $data */
    private function writeJson(string $name, array $data): void
    {
        $f = $this->configDir . '/' . $name;
        file_put_contents($f . '.tmp', json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);
        @chmod($f . '.tmp', 0600);
        rename($f . '.tmp', $f);
    }

    /** @return array{ok:bool,message:string} */
    private function ok(string $m): array
    {
        return ['ok' => true, 'message' => $m];
    }

    /** @return array{ok:bool,message:string} */
    private function fail(string $m): array
    {
        return ['ok' => false, 'message' => $m];
    }
}
