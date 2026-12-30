<?php
declare(strict_types=1);

namespace BlogSite\Connect;

use PDO;

/**
 * Gemeinsames Prüfsystem (ADR-PLATFORM-011): fordert lesende Prüfungen bei einer Runtime an (Befehl `probe`) und zeigt die Ergebnisse
 * mit Lösungshinweis. Prüfungen ändern nichts fachlich; es werden nie Schlüssel oder Inhalte übertragen.
 */
final class Probes
{
    public const TYPES = ['secret' => 'Secret vorhanden?', 'feed' => 'Feed erkennen und Vorschau', 'azure' => 'Azure-Anmeldung und Queue-Zugriff', 'mcp' => 'MCP-Server und Werkzeuge erkennen', 'catalog' => 'Catalog prüfen', 'schedule' => 'Zeitplan-Vorschau'];

    /** @param \Closure():\DateTimeImmutable $now */
    public function __construct(private readonly PDO $pdo, private readonly \Closure $now)
    {
    }

    /** @param array<string,mixed> $in @throws \InvalidArgumentException */
    public function request(int $conn, string $type, array $in, string $by): string
    {
        $p = ['type' => $type];
        foreach (($type === 'mcp' ? ['ref', 'server'] : ['ref', 'url', 'server']) as $k) { // Auswahl (…_pick) gilt, wenn nichts eingetippt wurde
            if (trim((string) ($in[$k] ?? '')) === '' && is_string($in[$k . '_pick'] ?? null)) {
                $in[$k] = $in[$k . '_pick'];
            }
        }
        switch ($type) {
            case 'secret':
                $ref = trim((string) ($in['ref'] ?? ''));
                if (!ConfigService::validSecretRef($ref)) {
                    throw new \InvalidArgumentException('Secret-Referenz ungültig.');
                }
                $p['ref'] = $ref;
                break;
            case 'feed':
                $url = trim((string) ($in['url'] ?? ''));
                if (preg_match('#^https://[^\s/@]+(/\S*)?$#', $url) !== 1 || strlen($url) > 300) {
                    throw new \InvalidArgumentException('Adresse muss mit https:// beginnen.');
                }
                $p['url'] = $url;
                break;
            case 'azure':
                break;
            case 'mcp':
                $u = trim((string) ($in['url'] ?? ''));
                if ($u !== '') { // MCP-Server per URL abfragen (Auth erkennen, Werkzeuge listen)
                    $n = trim((string) ($in['name'] ?? ''));
                    if (preg_match('/^[a-z0-9][a-z0-9_-]{1,39}$/', $n) !== 1) {
                        throw new \InvalidArgumentException('Name ungültig: 2–40 Zeichen, nur Kleinbuchstaben a–z, Ziffern, Bindestrich und Unterstrich, am Anfang Buchstabe oder Ziffer (z. B. „docs-server“). Großbuchstaben und Leerzeichen sind nicht erlaubt.');
                    }
                    if (!str_starts_with($u, 'https://')) {
                        throw new \InvalidArgumentException('Adresse ungültig: sie muss mit https:// beginnen.');
                    }
                    if (preg_match('#^https://[^\s/@?\#]+(/[A-Za-z0-9._~/-]{0,200})?$#', $u) !== 1 || strlen($u) > 300) {
                        throw new \InvalidArgumentException('Adresse ungültig: erlaubt sind Rechnername (optional mit Port) und ein Pfad aus Buchstaben, Ziffern und . _ ~ / -. Parameter (?…), Zugangsdaten (Benutzer@) und Sonderzeichen sind nicht erlaubt; Schlüssel gehören lokal an den Agent.');
                    }
                    $p['url'] = $u;
                    $p['name'] = $n;
                    break;
                }
                $s = trim((string) ($in['server'] ?? ''));
                if ($s === '') { // leer = alle lokalen Server der Runtime abfragen
                    break;
                }
                if (preg_match('/^[a-z0-9_-]{1,40}$/', $s) !== 1) {
                    throw new \InvalidArgumentException('MCP-Server-Kennung ungültig.');
                }
                $p['server'] = $s;
                break;
            case 'catalog':
                $key = trim((string) ($in['catalog'] ?? ''));
                $src = trim((string) ($in['source'] ?? ''));
                if (preg_match('/^[a-z0-9][a-z0-9.-]{2,59}$/', $key) !== 1 || ($src !== '' && preg_match('/^[a-z0-9][a-z0-9-]{1,39}$/', $src) !== 1)) {
                    throw new \InvalidArgumentException('Catalog oder Quelle ungültig.');
                }
                $p['catalog'] = $key;
                if ($src !== '') {
                    $p['source'] = $src;
                }
                $mode = (string) ($in['mode'] ?? 'health');
                if (!in_array($mode, ['health', 'fields', 'preview', 'enrich_test'], true)) {
                    throw new \InvalidArgumentException('Prüfmodus ungültig.');
                }
                if ($mode === 'enrich_test') { // Testlabor: gespeicherte Regel per ID, optional eine Test-Adresse; kein Speichern
                    $rule = trim((string) ($in['rule'] ?? ''));
                    $url = trim((string) ($in['url'] ?? ''));
                    if (preg_match('/^[a-z][a-z0-9-]{1,38}$/', $rule) !== 1 || ($url !== '' && (strlen($url) > 300 || preg_match('#^https://[^\s]{4,}$#', $url) !== 1))) {
                        throw new \InvalidArgumentException('Regel oder Test-Adresse ungültig (nur https, höchstens 300 Zeichen).');
                    }
                    $p['mode'] = 'enrich_test';
                    $p['rule'] = $rule;
                    if ($url !== '') {
                        $p['url'] = $url;
                    }
                } elseif ($mode !== 'health') {
                    if ($src === '') {
                        throw new \InvalidArgumentException('Für Felder und Vorschau eine Quelle wählen.');
                    }
                    $p['mode'] = $mode;
                }
                $tk = trim((string) ($in['key'] ?? ''));
                if ($mode !== 'health' && $tk !== '') {
                    if (preg_match('/^[A-Za-z0-9-]{3,40}$/', $tk) !== 1) {
                        throw new \InvalidArgumentException('Testkennung ungültig.');
                    }
                    $p['key'] = $tk;
                }
                if ($mode === 'preview') {
                    $p['rules'] = \BlogSite\Catalog\CatalogSchema::rules((array) ($in['rules'] ?? []), $src);
                    $g = (new \BlogSite\Catalog\CatalogRepository($this->pdo, $this->now))->get((string) $p['catalog']);
                    foreach ((array) ($g['definition']['sources'] ?? []) as $ss) { // unveränderte Regeln: der Agent nimmt die gespeicherten (lange Ersatzpfade passen sonst nicht in den Befehl)
                        if (($ss['id'] ?? '') === $src && self::canon($ss['rules'] ?? []) === self::canon($p['rules'])) {
                            unset($p['rules']);
                            $p['stored'] = 1;
                        }
                    }
                    if (strlen((string) json_encode($p)) > 1000) {
                        throw new \InvalidArgumentException('Regeln zu groß für eine Vorschau (höchstens ca. 1000 Zeichen). Tipp: erst speichern, dann prüfen – gespeicherte Regeln haben keine Längengrenze.');
                    }
                }
                break;
            case 'schedule':
                $kind = (string) ($in['kind'] ?? '');
                if (!in_array($kind, ['interval', 'daily', 'weekly', 'cron'], true)) {
                    throw new \InvalidArgumentException('Zeitplanart ungültig.');
                }
                $s = ['kind' => $kind];
                if ($kind === 'interval') {
                    $s['minutes'] = (int) ($in['minutes'] ?? 0);
                } elseif ($kind === 'cron') {
                    $s['cron'] = trim((string) ($in['cron'] ?? ''));
                } else {
                    $s['time'] = trim((string) ($in['time'] ?? ''));
                    if ($kind === 'weekly') {
                        $s['weekday'] = (int) ($in['weekday'] ?? 1);
                    }
                }
                $p['schedule'] = $s;
                break;
            default:
                throw new \InvalidArgumentException('Prüfungsart unbekannt.');
        }
        $ok = $this->pdo->prepare("SELECT 1 FROM connect_connections WHERE id = ? AND status = 'active' AND FIND_IN_SET('agent.sync', scopes) > 0");
        $ok->execute([$conn]);
        if (!$ok->fetchColumn()) {
            throw new \InvalidArgumentException('Runtime unbekannt oder nicht aktiv.');
        }
        return (new AgentPush($this->pdo, $this->now))->enqueueCommand($conn, null, 'probe', $by, $p);
    }

    /**
     * Bekannte Ziele für Auswahllisten (keine Geheimnisse: nur Referenznamen, Server-Kennungen, öffentliche Feed-Adressen).
     * @return array{refs:list<string>,servers:list<string>,feeds:list<string>}
     */
    public function knownTargets(): array
    {
        $refs = array_values(array_filter(array_map('strval', $this->pdo->query("SELECT DISTINCT secret_ref FROM provider_profiles WHERE secret_ref IS NOT NULL AND secret_ref <> '' ORDER BY secret_ref")->fetchAll(PDO::FETCH_COLUMN))));
        $servers = array_map('strval', $this->pdo->query('SELECT name FROM mcp_servers ORDER BY name')->fetchAll(PDO::FETCH_COLUMN));
        foreach (array_keys($this->reportedTools()) as $k) {
            $servers[] = explode('/', $k)[0];
        }
        $feeds = [];
        foreach ($this->pdo->query("SELECT params, result_data FROM connect_commands WHERE kind = 'probe' AND result_code = 'ok' ORDER BY created_at DESC LIMIT 60")->fetchAll() as $r) {
            $p = json_decode((string) $r['params'], true) ?: [];
            if (($p['type'] ?? '') !== 'feed') {
                continue;
            }
            foreach ((array) ((json_decode((string) $r['result_data'], true) ?: [])['feeds'] ?? []) as $u) {
                if (is_string($u) && preg_match('#^https://[^\s]{4,300}$#', $u) === 1) {
                    $feeds[] = $u;
                }
            }
        }
        return ['refs' => array_values(array_unique($refs)), 'servers' => array_values(array_unique($servers)), 'feeds' => array_values(array_unique($feeds))];
    }

    /**
     * Von Runtimes gemeldete Werkzeuge (letzte erfolgreiche Abfrage je Runtime) – nur Auswahl-Metadaten.
     * @return array<string,list<string>> Schlüssel server/werkzeug → Runtime-Namen
     */
    public function reportedTools(): array
    {
        $rows = $this->pdo->query("SELECT m.params, m.result_data, c.name AS runtime FROM connect_commands m JOIN connect_connections c ON c.id = m.connection_id WHERE m.kind = 'probe' AND m.result_code = 'ok' AND m.status = 'acknowledged' ORDER BY m.created_at DESC LIMIT 60")->fetchAll();
        $seen = [];
        $out = [];
        foreach ($rows as $r) {
            $p = json_decode((string) $r['params'], true) ?: [];
            if (($p['type'] ?? '') !== 'mcp' || isset($seen[$r['runtime']])) {
                continue;
            }
            $d = json_decode((string) $r['result_data'], true) ?: [];
            if (!isset($d['t']) || !is_array($d['t'])) {
                continue;
            }
            $seen[$r['runtime']] = true;
            foreach ($d['t'] as $k) {
                if (is_string($k) && preg_match('#^[a-z0-9_-]{1,40}/[\w.\-]{1,64}$#', $k) === 1) {
                    $out[$k][] = (string) $r['runtime'];
                }
            }
        }
        ksort($out);
        return $out;
    }

    /** @return list<array{runtime:string,type:string,target:string,code:?string,at:string,done:bool,data:array<string,mixed>,hint:string}> */
    public function recent(int $limit = 30): array
    {
        $rows = $this->pdo->query("SELECT m.connection_id, m.params, m.status, m.result_code, m.result_data, m.created_at, c.name AS runtime FROM connect_commands m JOIN connect_connections c ON c.id = m.connection_id WHERE m.kind = 'probe' ORDER BY m.created_at DESC LIMIT " . (int) $limit)->fetchAll();
        $out = [];
        foreach ($rows as $r) {
            $p = json_decode((string) $r['params'], true) ?: [];
            $d = json_decode((string) $r['result_data'], true) ?: [];
            $type = (string) ($p['type'] ?? '?');
            $code = $r['result_code'] !== null ? (string) $r['result_code'] : null;
            $out[] = ['runtime' => (string) $r['runtime'], 'type' => $type, 'target' => (string) ($p['ref'] ?? $p['url'] ?? $p['server'] ?? $p['catalog'] ?? ($p['schedule']['kind'] ?? '')), 'code' => $code, 'at' => (string) $r['created_at'],
                'name' => (string) ($p['name'] ?? ''), 'conn' => (int) $r['connection_id'], 'done' => $r['status'] === 'acknowledged', 'data' => $d, 'hint' => self::hint($type, $code, $r['status'] === 'expired')];
        }
        return $out;
    }

    /**
     * Letzte Catalog-Prüfungen (Health-Check) eines Catalogs, neueste zuerst.
     * @return list<array{runtime:string,at:string,done:bool,code:?string,source:string,rows:list<array<string,mixed>>}>
     */
    public function catalogResults(string $key, int $limit = 5): array
    {
        $st = $this->pdo->prepare("SELECT m.params, m.status, m.result_code, m.result_data, m.created_at, c.name AS runtime FROM connect_commands m JOIN connect_connections c ON c.id = m.connection_id WHERE m.kind = 'probe' AND m.params LIKE ? AND m.params LIKE ? ORDER BY m.created_at DESC LIMIT 30");
        $st->execute(['%"type":"catalog"%', '%"catalog":' . json_encode($key) . '%']); // je Catalog filtern, sonst verdrängen Abrufe anderer Catalogs die Ergebnisse
        $out = [];
        foreach ($st->fetchAll() as $r) {
            $p = json_decode((string) $r['params'], true) ?: [];
            if (($p['catalog'] ?? '') !== $key || isset($p['mode'])) {
                continue;
            }
            $d = json_decode((string) $r['result_data'], true) ?: [];
            $rows = [];
            foreach (is_array($d['s'] ?? null) ? $d['s'] : [] as $x) {
                if (is_array($x) && is_string($x['i'] ?? null) && is_string($x['c'] ?? null)) {
                    $rows[] = $x;
                }
            }
            $out[] = ['runtime' => (string) $r['runtime'], 'at' => (string) $r['created_at'], 'done' => $r['status'] === 'acknowledged', 'code' => $r['result_code'] !== null ? (string) $r['result_code'] : null, 'source' => (string) ($p['source'] ?? ''), 'rows' => $rows];
            if (count($out) >= $limit) {
                break;
            }
        }
        return $out;
    }

    /**
     * Neuestes Feld-Erkennungs- oder Vorschau-Ergebnis einer Quelle (Rule Builder).
     * @return ?array{runtime:string,at:string,done:bool,code:?string,data:array<string,mixed>}
     */
    public function catalogRuleResult(string $key, string $source, string $mode): ?array
    {
        $st = $this->pdo->prepare("SELECT m.params, m.status, m.result_code, m.result_data, m.created_at, c.name AS runtime FROM connect_commands m JOIN connect_connections c ON c.id = m.connection_id WHERE m.kind = 'probe' AND m.params LIKE ? ORDER BY m.created_at DESC LIMIT 30");
        $st->execute(['%"mode":"' . ($mode === 'preview' ? 'preview' : 'fields') . '"%']);
        foreach ($st->fetchAll() as $r) {
            $p = json_decode((string) $r['params'], true) ?: [];
            if (($p['catalog'] ?? '') === $key && ($p['source'] ?? '') === $source && ($p['mode'] ?? '') === $mode) {
                return ['runtime' => (string) $r['runtime'], 'at' => (string) $r['created_at'], 'done' => $r['status'] === 'acknowledged', 'code' => $r['result_code'] !== null ? (string) $r['result_code'] : null, 'data' => json_decode((string) $r['result_data'], true) ?: []];
            }
        }
        return null;
    }

    /**
     * Neuestes Testlabor-Ergebnis einer Anreicherungsregel.
     * @return ?array{runtime:string,at:string,done:bool,code:?string,data:array<string,mixed>}
     */
    public function enrichTestResult(string $key, string $rule): ?array
    {
        $st = $this->pdo->prepare("SELECT m.params, m.status, m.result_code, m.result_data, m.created_at, c.name AS runtime FROM connect_commands m JOIN connect_connections c ON c.id = m.connection_id WHERE m.kind = 'probe' AND m.params LIKE ? ORDER BY m.created_at DESC LIMIT 30");
        $st->execute(['%"mode":"enrich_test"%']);
        foreach ($st->fetchAll() as $r) {
            $p = json_decode((string) $r['params'], true) ?: [];
            if (($p['catalog'] ?? '') === $key && ($p['rule'] ?? '') === $rule) {
                return ['runtime' => (string) $r['runtime'], 'at' => (string) $r['created_at'], 'done' => $r['status'] === 'acknowledged', 'code' => $r['result_code'] !== null ? (string) $r['result_code'] : null, 'data' => json_decode((string) $r['result_data'], true) ?: []];
            }
        }
        return null;
    }

    /** Hinweis zu einem Quellen-Statuscode des Health-Checks. */
    public static function sourceHint(string $code): string
    {
        return match (true) {
            $code === 'ok' => 'In Ordnung.',
            $code === 'invalid_key' => 'Die Testkennung passt nicht zum Kennungstyp der Quelle (z. B. CVE-2024-3094).',
            $code === 'lookup_needs_key' => 'Lookup-Quelle: wird nur mit einer Kennung abgerufen, nicht als Liste.',
            $code === 'empty' => 'Die Antwort war in Ordnung, enthielt aber keinen Eintrag – Kennung unbekannt oder Pfad zur Liste/Antwort falsch.',
            $code === 'schema' => 'Die Feldzuordnung liefert nichts – Feld umbenannt oder Pfad falsch (Schema-Drift?). Zuordnung prüfen.',
            $code === 'blocked' => 'Ziel nicht erlaubt (nur https, öffentlicher Host; Weiterleitung auf anderen Host).',
            $code === 'host_not_allowed' => 'Host nicht in der Link-Richtlinie des Catalogs: bei Bedarf bewusst freigeben.',
            $code === 'path_not_allowed' => 'Pfad nicht in der Link-Richtlinie des Catalogs.',
            $code === 'type_not_allowed' => 'Dokumenttyp nicht unterstützt oder nicht freigegeben (PDF wird noch nicht gelesen).',
            $code === 'js_required' => 'Die Seite besteht fast nur aus JavaScript (leere Hülle); der Inhalt wird erst im Browser geladen. BlogSite rendert keine Seiten – eine Alternative (Feed, API, Textfassung) wählen.',
            $code === 'login_required' => 'Anmeldeseite statt Inhalt: Der Inhalt ist nur nach Anmeldung verfügbar und wird nicht abgerufen.',
            $code === 'challenge' => 'Bot-Schutz/Challenge statt Inhalt: wird nicht umgangen. Quelle bei Bedarf über Feed oder API beziehen.',
            $code === 'consent_wall' => 'Einwilligungsseite statt Inhalt: Der Inhalt ist ohne Einwilligung nicht abrufbar.',
            $code === 'network' => 'Nicht erreichbar: Adresse, Netzwerk oder Firewall der Runtime prüfen.',
            $code === 'rate_limited' => 'Der Anbieter begrenzt Abrufe (HTTP 429): seltener abrufen oder anderen Zugang nutzen.',
            $code === 'too_large' => 'Antwort größer als 5 MB.',
            in_array($code, ['xml_invalid', 'format'], true) => 'Antwort ist nicht im erwarteten Format (Feed-Adresse und Typ prüfen).',
            $code === 'xml_unsafe' => 'Antwort enthält DOCTYPE/ENTITY und wurde aus Sicherheitsgründen abgelehnt.',
            str_starts_with($code, 'http_') => 'Der Server antwortet mit ' . substr($code, 5) . ' – Adresse prüfen.',
            default => 'Fehlercode ' . $code . '.',
        };
    }

    public static function hint(string $type, ?string $code, bool $expired = false): string
    {
        if ($expired) {
            return 'Die Runtime hat nicht rechtzeitig abgeholt. Läuft sie und ist sie online?';
        }
        if ($code === null) {
            return 'Wartet auf die nächste Synchronisation der Runtime.';
        }
        return match ($code) {
            'ok' => 'In Ordnung.',
            'bad_ref', 'invalid' => 'Eingabe prüfen.',
            'no_secret' => 'Der Schlüssel fehlt an der Runtime: Umgebungsvariable oder Docker-Secret mit dieser Referenz setzen.',
            'unauthorized', 'azure_auth' => 'Anmeldung abgelehnt: Client-ID, Zertifikat in der App-Registrierung und Mandant prüfen.',
            'queue_forbidden' => 'Anmeldung ok, aber kein Recht auf die Queue: Rolle „Storage Queue Data Message Processor“ für die Runtime-App auf Queue-Ebene vergeben.',
            'not_configured' => 'Runtime gehört zu keiner Verarbeitungsgruppe mit Queue oder die Client-ID fehlt.',
            'no_certificate' => 'Zertifikat fehlt: unter „Azure und Gruppen“ von der Runtime erzeugen lassen.',
            'blocked' => 'Ziel gesperrt (privat/lokal oder Host nicht erlaubt).',
            'unknown_catalog' => 'Catalog unbekannt: Der Server kennt ihn nicht.',
            'unknown_source' => 'Quelle im Catalog unbekannt.',
            'partial' => 'Mindestens eine Quelle ist auffällig – Details je Quelle.',
            'no_feed' => 'Auf der Seite wurde kein RSS-/Atom-Feed gefunden. Feed-Adresse direkt angeben?',
            'auth_required' => 'Der MCP-Server verlangt Anmeldung. OAuth: in der lokalen Oberfläche der Runtime anmelden (Tokens bleiben dort); Schlüssel: lokal an der Runtime hinterlegen. Danach Werkzeuge lokal abfragen.',
            'network' => 'Nicht erreichbar: Adresse, Netzwerk und Firewall der Runtime prüfen.',
            'unsupported' => 'Diese Runtime-Version kann das nicht.',
            default => 'Fehlercode ' . $code . ': Runtime-Log prüfen.',
        };
    }

    /** Reihenfolge-unabhängiger Vergleich von Regeln (Schlüsselreihenfolge der Zuordnungen spielt keine Rolle). */
    private static function canon(mixed $v): string
    {
        $n = static function (mixed $x) use (&$n): mixed {
            if (!is_array($x)) {
                return $x;
            }
            $x = array_map($n, $x);
            if (!array_is_list($x)) {
                ksort($x);
            }
            return $x;
        };
        return (string) json_encode($n($v));
    }
}
