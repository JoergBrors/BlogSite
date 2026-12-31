<?php
declare(strict_types=1);

namespace BlogSite\Connect;

use BlogSite\Catalog\CatalogSchema;

/**
 * Hilfe-Paket (ZIP) zum Erstellen von Import-JSON durch Menschen oder ein LLM (ADR-RESEARCH-008): leere Vorlagen, Beispiele und Markdown-Hilfen.
 * Alle Feldlisten entstehen aus dem Code (Schema, Konstanten); es enthält nie Zugangsdaten oder Daten dieser Installation.
 * Das ZIP wird ohne Erweiterung geschrieben (Methode „gespeichert“), damit es überall läuft.
 */
final class LlmKit
{
    /** Leere Catalog-Definition zum Ausfüllen. @return array<string,mixed> */
    public static function blankCatalog(): array
    {
        return ['schemaVersion' => 1, 'id' => 'meine.quellen', 'name' => 'Meine Quellen', 'version' => '1.0.0', 'category' => 'other', 'visibility' => 'public',
            'description' => 'Beschreibung des Catalogs (bis 300 Zeichen)', 'retention_days' => 90, 'history_days' => 90,
            'sources' => [['id' => 'beispiel-feed', 'name' => 'Beispiel-Feed', 'type' => 'rss', 'url' => 'https://example.org/feed.xml', 'trust' => 'community', 'enabled' => false, 'rules' => new \stdClass()]],
            'processing' => array_map(static fn($s) => ['type' => $s], ['fetch', 'parse', 'map', 'filter', 'normalize', 'deduplicate']), 'policy' => ['reviewRequired' => true, 'autoPublish' => false]];
    }

    /** Vollständiges, gültiges Beispiel mit Listenquelle, Lookup-Quelle, Kennzahlen, Verweisen und Link-Richtlinie. @return array<string,mixed> */
    public static function exampleCatalog(): array
    {
        $c = self::blankCatalog();
        $c['id'] = 'beispiel.schwachstellen';
        $c['name'] = 'Beispiel: Schwachstellen mit Anreicherung';
        $c['category'] = 'security';
        $c['description'] = 'CISA-KEV-Liste, angereichert per CVE-Kennung mit NVD (CVSS) und EPSS.';
        $c['sources'] = [
            ['id' => 'cisa-kev', 'name' => 'CISA Known Exploited Vulnerabilities', 'type' => 'json', 'url' => 'https://www.cisa.gov/sites/default/files/feeds/known_exploited_vulnerabilities.json', 'trust' => 'official', 'enabled' => false,
                'rules' => ['items' => 'vulnerabilities', 'map' => ['external_id' => 'cveID', 'title' => 'vulnerabilityName', 'summary' => 'shortDescription', 'published_at' => 'dateAdded', 'vendor' => 'vendorProject', 'products' => 'product'], 'detectLinks' => true]],
            ['id' => 'nvd-detail', 'name' => 'NVD – Einzelabruf je CVE', 'type' => 'json', 'url' => 'https://services.nvd.nist.gov/rest/json/cves/2.0?cveId={key}', 'trust' => 'official', 'enabled' => false,
                'lookup' => ['keyType' => 'cve', 'sample' => 'CVE-2024-3094', 'batch' => 1, 'maxPerRun' => 10, 'minIntervalMs' => 7000, 'cacheDays' => 14],
                'rules' => ['items' => 'vulnerabilities', 'map' => ['external_id' => 'cve.id', 'title' => 'cve.id', 'summary' => 'cve.descriptions[0].value', 'published_at' => 'cve.published', 'references' => 'cve.references[].url',
                    'attr:cvss' => 'cve.metrics.cvssMetricV31[0].cvssData.baseScore', 'attr:severity' => 'cve.metrics.cvssMetricV31[0].cvssData.baseSeverity']]],
            ['id' => 'epss-lookup', 'name' => 'FIRST EPSS – je CVE', 'type' => 'json', 'url' => 'https://api.first.org/data/v1/epss?cve={key}', 'trust' => 'official', 'enabled' => false,
                'lookup' => ['keyType' => 'cve', 'batch' => 50, 'maxPerRun' => 100, 'minIntervalMs' => 1000, 'cacheDays' => 1],
                'rules' => ['items' => 'data', 'map' => ['external_id' => 'cve', 'title' => 'cve', 'published_at' => 'date', 'attr:epss' => 'epss', 'attr:percentile' => 'percentile']]],
        ];
        $c['linkPolicy'] = ['enabled' => true, 'hosts' => ['www.cisa.gov'], 'paths' => ['/news-events/'], 'types' => ['html'], 'maxLinks' => 2, 'maxBytes' => 500000];
        return $c;
    }

    /** Vollständiges Beispiel einer Recherche-Vorlage. @return array<string,mixed> */
    public static function exampleTemplate(): array
    {
        $t = ComponentTemplate::export('beispiel-schwachstellen', [
            'name' => 'Beispiel: Schwachstellen-Tagesbericht', 'description' => 'Fasst neue und aktiv ausgenutzte Schwachstellen der letzten Tage zusammen.',
            'task' => 'Erstelle einen Bericht über neue und aktiv ausgenutzte Schwachstellen.',
            'instructions' => "Rolle: Sicherheitsanalyst. Datengrundlage: ausschließlich die Catalog-Einträge im Datenblock (inklusive „Anreicherung“ mit CVSS und EPSS).\nGliederung: 1. Überblick, 2. Aktiv ausgenutzt (CISA KEV), 3. Hohe Dringlichkeit (CVSS und EPSS), 4. Empfehlungen.\nRegeln: Erfinde nichts. Fehlende Angaben nennst du „unbekannt“. Jede Aussage mit Quelle und Link.",
            'research' => array_replace(ResearchProfile::defaults(), ['type' => 'security', 'depth' => 'standard', 'period' => '7d']), 'schedule' => ['kind' => 'manual'],
        ], [self::exampleCatalog()]);
        $t['template']['author'] = 'BlogSite';
        $t['template']['tags'] = ['security', 'cve'];
        return $t;
    }

    private static function json(mixed $v): string
    {
        return (string) json_encode($v, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    }

    /** @return array<string,string> Pfad im ZIP → Inhalt */
    public static function files(?array $live = null): array
    {
        $live ??= self::live(null);
        $tpl = ComponentTemplate::blank();
        unset($tpl['_hilfe']);
        $ex = self::exampleTemplate();
        unset($ex['_hilfe']);
        $schemaFile = dirname(__DIR__, 2) . '/src/schemas/component-template.schema.json';
        $f = [
            'README.md' => self::readme(),
            '01-recherche-vorlage.md' => self::templateDoc(),
            '02-catalog-schema.md' => self::catalogDoc(),
            '03-lookup-quellen.md' => self::lookupDoc(),
            '04-prompt-fuer-llm.md' => self::promptDoc(),
            '05-pruefliste-und-fehler.md' => self::checkDoc(),
            'vorlagen/recherche-vorlage-leer.json' => self::json($tpl),
            'vorlagen/catalog-leer.json' => self::json(self::blankCatalog()),
            'beispiele/recherche-vorlage-vollstaendig.json' => self::json($ex),
            'beispiele/catalog-mit-lookup.json' => self::json(self::exampleCatalog()),
        ];
        if (is_file($schemaFile)) {
            $f['schema/component-template.schema.json'] = (string) file_get_contents($schemaFile);
        }
        // Anreicherung (SchemaVersion 2) und zentrale Profile: dynamisch aus Code und aktuellem Bestand (ADR-CATALOG-026)
        $f['06-anreicherung-v2.md'] = self::enrichmentDoc($live);
        $f['vorlagen/catalog-v2-leer.json'] = self::json(self::blankCatalogV2());
        $ex2 = dirname(__DIR__, 2) . '/catalogs/examples/heise-security-article.v2.catalog.json';
        if (is_file($ex2)) {
            $f['beispiele/catalog-v2-mit-anreicherung.json'] = (string) file_get_contents($ex2);
        }
        $sch2 = dirname(__DIR__, 2) . '/docs/schema/catalog-v2.schema.json';
        if (is_file($sch2)) {
            $f['schema/catalog-v2.schema.json'] = (string) file_get_contents($sch2);
        }
        foreach ($live['profiles'] as $p) {
            $f['profile/' . $p['id'] . '.json'] = self::json(['id' => $p['id'], 'version' => $p['version'], 'title' => $p['title'], 'subtitle' => $p['subtitle'], 'icon' => $p['icon'], 'note' => $p['note'], 'rule' => $p['rule']]);
        }
        $f['stand.json'] = self::json(['generatedAt' => gmdate('c'), 'catalogSchemaVersions' => [1, 2], 'enrichmentRuleTypes' => \BlogSite\Catalog\CatalogSchemaV2::RULE_TYPES,
            'profiles' => array_map(static fn($p) => ['id' => $p['id'], 'version' => $p['version'], 'source' => $p['source']], $live['profiles']), 'mcpTools' => self::mcpTools()]);
        return $f;
    }

    /**
     * Aktueller Bestand der globalen Profile (eingebaute und eigene); ohne Datenbank nur die eingebauten. Enthält nur Konfiguration, nie Zugangsdaten.
     * @return array{profiles:list<array<string,mixed>>}
     */
    public static function live(?\PDO $pdo): array
    {
        try {
            $all = (new \BlogSite\Catalog\ProfileRepository($pdo ?? \BlogSite\Db::pdo(), static fn() => new \DateTimeImmutable('now', new \DateTimeZone('UTC'))))->all();
        } catch (\Throwable) {
            $all = [];
            foreach (\BlogSite\Catalog\EnrichmentEditor::library() as $t) {
                $all[$t['id']] = $t + ['source' => 'builtin', 'version' => 1];
            }
        }
        $out = [];
        foreach ($all as $p) {
            if (!empty($p['available'])) {
                $out[] = ['id' => (string) $p['id'], 'version' => (int) ($p['version'] ?? 1), 'title' => (string) $p['title'], 'subtitle' => (string) $p['subtitle'], 'icon' => (string) $p['icon'], 'note' => (string) $p['note'], 'source' => (string) $p['source'], 'rule' => (array) $p['rule']];
            }
        }
        return ['profiles' => $out];
    }

    /** @return list<string> */
    private static function mcpTools(): array
    {
        return array_values(array_filter(array_keys(\BlogSite\Mcp\McpServer::catalog()), static fn($n) => str_starts_with($n, 'enrichment_') || str_starts_with($n, 'catalog_')));
    }

    /** @return array<string,mixed> */
    public static function blankCatalogV2(): array
    {
        $c = self::blankCatalog();
        $c['schemaVersion'] = 2;
        $c['id'] = 'meine.anreicherung';
        $c['enrichment'] = ['enabled' => false, 'execution' => ['mode' => 'deterministic', 'maxRequestsPerRun' => 60, 'maxDepth' => 2, 'maxConcurrency' => 2, 'maxRunSeconds' => 120],
            'cache' => ['enabled' => true, 'scope' => 'public-global', 'negativeCacheHours' => 6], 'rules' => []];
        return $c;
    }

    private static function enrichmentDoc(array $live): string
    {
        $v2 = \BlogSite\Catalog\CatalogSchemaV2::class;
        $l = static fn(array $a): string => '`' . implode('`, `', $a) . '`';
        $rows = '';
        foreach ($live['profiles'] as $p) {
            $rows .= '| `' . $p['id'] . '` | ' . $p['version'] . ' | ' . ($p['source'] === 'builtin' ? 'eingebaut' : 'eigen') . ' | `' . ($p['rule']['type'] ?? '') . '` | ' . str_replace('|', '/', $p['title'] . ' – ' . $p['subtitle']) . " |\n";
        }
        return "# Anreicherung (Catalog SchemaVersion 2)\n\nDiese Datei wird beim Herunterladen aus dem aktuellen Stand der Installation erzeugt (Felder aus dem Code, Profile aus dem Bestand). Sie enthält keine Zugangsdaten.\n\n"
            . "Ein V2-Catalog hat `\"schemaVersion\": 2` und einen Block `enrichment` mit `enabled`, `execution`, `cache` und `rules[]`. Ausgeführt wird nur am Agent; der Server speichert und prüft. Ein Import aktiviert nie etwas (Regeln kommen deaktiviert an).\n\n"
            . "## Möglichkeiten\n\n- Regeltypen: " . $l($v2::RULE_TYPES) . "\n- Eingabefelder: " . $l($v2::INPUT_FIELDS) . "\n- Bedingungen (`when.operator`): " . $l($v2::WHEN_OPS) . "\n- erlaubte Inhaltstypen: " . $l($v2::CONTENT_TYPES) . "\n- Extraktion: " . $l($v2::EXTRACT_FLAGS) . " sowie Kennungen " . $l($v2::IDENT_TYPES) . "\n- höchstens " . $v2::MAX_RULES . " Regeln je Catalog; jede Regel braucht `http.allowedHosts` (https, öffentliche Hosts), Limits und ein Ausgabeziel `enrichment.<name>`\n\n"
            . "## Globale Profile (Master)\n\nProfile sind zentral definierte Regelbausteine. Eine Catalog-Regel enthält ihre eigene angepasste Regel plus `\"profile\": {\"id\": \"…\", \"version\": 1}`. Beim Export eines Catalogs stehen die verwiesenen Profile unter `profiles`; beim Import werden fehlende angelegt, abweichende als Kopie importiert.\n\n"
            . "| Profil | Version | Herkunft | Regeltyp | Titel |\n|---|---|---|---|---|\n" . $rows
            . "\nDie Dateien liegen unter `profile/<id>.json`.\n\n## MCP\n\nLesen: `enrichment_list_profiles`, `enrichment_get_profile`, `catalog_list`, `catalog_get` (nur öffentliche Catalogs). Schreiben: `enrichment_propose_profile`, `catalog_propose_change` erzeugen nur einen **Vorschlag**, den ein Mensch in BlogSite prüft und übernimmt. Verfügbar: " . $l(self::mcpTools()) . ".\n\n### Admin-Werkzeuge (Scope `catalog:admin`)\n\nNur mit persönlichem Token eines Administrators: prüfen (`catalog_validate`, `enrichment_validate`), vergleichen (`catalog_diff`), neue Revision speichern (`catalog_update` mit `baseVersion`), zurückrollen (`catalog_rollback`), gespeicherte Daten durchsuchen (`catalog_lookup`, `catalog_search`), testen und überwachen (`enrichment_test`, `enrichment_status`). **Feste Regel:** Zentrale Profile werden über MCP nie verändert; lege mit `enrichment_update_profile` ein neues Profil an oder ändere die Regel in der Definition des Catalogs. Änderungen aktivieren nie etwas.\n";
    }

    private static function readme(): string
    {
        return <<<'MD'
# BlogSite – Hilfe-Paket für Vorlagen (Recherchen und Catalogs)

Dieses Paket ist **leer, aber dokumentiert**: Es enthält keine Daten dieser Installation, nur leere Vorlagen, Beispiele und Anleitungen.
Damit kannst du (oder ein LLM) eine Datei erzeugen, die BlogSite importieren oder annehmen kann.

## Was lässt sich austauschen?
| Art | Datei | Enthält |
|---|---|---|
| **Recherche-Vorlage** | `*.komponenten-vorlage.json` (`kind: blogsite.component-template`) | die KI-Recherche (Aufgabe, Anweisungen, Profil, Zeitplan, Limits) **und** alle verwendeten Catalogs mit Quellen, Lookup-Quellen, Regeln und Link-Richtlinie |
| **Catalog** | `*.catalog.json` (einzelner Catalog) oder Bundle `{ "catalogs": [ … ] }` | Quellen, Lookup-Quellen, Regeln, Verarbeitung, Link-Richtlinie |

Nicht enthalten sind immer: KI-Anbieter, Modell, Zugangsdaten, Empfängerschlüssel, MCP-Werkzeuge und die Zuweisung an einen Agent. Das legt der Importeur lokal fest.
Ein Import **aktiviert nie etwas**: Quellen kommen deaktiviert an, die Komponente ist nicht zugewiesen, jede KI-Ausgabe wird vor der Veröffentlichung geprüft.

## Dateien in diesem Paket
- `01-recherche-vorlage.md` – alle Felder der Recherche-Vorlage
- `02-catalog-schema.md` – alle Felder eines Catalogs (Quellentypen, Regeln, Filter, Link-Richtlinie)
- `03-lookup-quellen.md` – Anreicherung per Kennung (CVE), Kennzahlen, Verweise
- `04-prompt-fuer-llm.md` – fertiger Prompt, den du einem LLM gibst
- `05-pruefliste-und-fehler.md` – Prüfliste und häufige Fehlermeldungen
- `vorlagen/` – leere Dateien zum Ausfüllen
- `beispiele/` – vollständige, gültige Beispiele
- `schema/` – JSON-Schema der Recherche-Vorlage

## Ablauf
1. Gib dem LLM `04-prompt-fuer-llm.md`, die Dateien `01`–`03` und die leere Vorlage aus `vorlagen/`.
2. Beschreibe, was recherchiert werden soll und welche Quellen du kennst.
3. Das LLM antwortet **nur mit JSON**. Speichere es als Datei.
4. In BlogSite: *Komponenten → Vorlagen → Prüfen* (Recherche) bzw. *Catalogs → Import* (Catalog). Die Prüfung nennt jeden Fehler im Klartext.
5. Optional einreichen: auf der öffentlichen Seite `/vorlagen` (auch ohne Anmeldung). Ein Administrator prüft die Einreichung; nichts wird automatisch übernommen oder veröffentlicht.
MD;
    }

    private static function templateDoc(): string
    {
        $out = "# Recherche-Vorlage: Felder\n\nEine Recherche-Vorlage ist **eine JSON-Datei** mit `kind`, `schemaVersion`, `template`, `component`, `catalogs`. Das Feld `_hilfe` darf fehlen.\n\n";
        $h = ComponentTemplate::help();
        $out .= "## Zweck\n\n" . (string) ($h['zweck'] ?? '') . "\n\n## Regeln für ein LLM\n\n";
        foreach ((array) ($h['regeln_fuer_llm'] ?? []) as $r) {
            $out .= '- ' . (string) $r . "\n";
        }
        $out .= "\n## Felder\n\n| Feld | Bedeutung |\n|---|---|\n";
        foreach ((array) ($h['felder'] ?? []) as $k => $v) {
            $out .= '| `' . $k . '` | ' . str_replace(["\n", '|'], [' ', '\\|'], (string) $v) . " |\n";
        }
        return $out . "\n## Nicht enthalten\n\n" . (string) ($h['nicht_enthalten'] ?? '') . "\n";
    }

    private static function catalogDoc(): string
    {
        $kt = implode(', ', array_keys(CatalogSchema::LOOKUP_KEYS));
        return "# Catalog: Felder\n\nEin Catalog ist eine Sammlung von Quellen mit Regeln. Er wird als eigene Datei (`*.catalog.json`), als Bundle (`{\"catalogs\":[…]}`) oder in einer Recherche-Vorlage (`catalogs[]`) ausgetauscht.\n\n"
            . "## Oberste Ebene\n\n| Feld | Bedeutung |\n|---|---|\n"
            . "| `schemaVersion` | immer `1` |\n| `id` | 3–60 Zeichen: a–z, 0–9, Punkt, Bindestrich (z. B. `security.radar`) |\n| `name` | Anzeigename |\n| `version` | `x.y.z` |\n| `category` | z. B. `security`, `cloud`, `ai`, `endpoint`, `other` |\n"
            . "| `visibility` | `public` (Ergebnisse dürfen zentral gespeichert werden) oder `private` (nur lokal beim Agent) |\n| `description` | bis 300 Zeichen |\n| `retention_days`, `history_days` | 1–730 |\n"
            . "| `sources[]` | höchstens 50 Quellen (siehe unten) |\n| `processing[]` | Schritte aus: " . implode(', ', CatalogSchema::STEPS) . " (üblich: fetch, parse, map, filter, normalize, deduplicate) |\n"
            . "| `sources[].display` | optional: `{\"badge\":\"…\",\"summary\":\"… {summary:percent} …\",\"hideClassification\":true}` – Darstellung im Recherche-Kontext (Platzhalter: summary, classification, jeweils `:percent`, `attr:<name>`) |\n| `sources[].attribution`, `terms_url` | optional: Quellenhinweis (≤300 Zeichen) und https-Adresse der Nutzungsbedingungen; wird Berichten automatisch angehängt |\n| `linkPolicy` | optional, siehe unten |\n| `policy` | immer `{\"reviewRequired\":true,\"autoPublish\":false}` |\n\n"
            . "## Quelle (`sources[]`)\n\n| Feld | Bedeutung |\n|---|---|\n| `id` | 2–40 Zeichen: a–z, 0–9, Bindestrich; eindeutig im Catalog |\n| `name` | Anzeigename |\n"
            . "| `type` | " . implode(', ', CatalogSchema::RUNTIME_SOURCE_TYPES) . " (`html` und `opml` sind noch keine Quelltypen; OPML nur für den Import als Feed-Sammlung) |\n| `url` | **https**, Port 443, öffentlicher Hostname, ohne Zugangsdaten. Bei Lookup-Quellen mit genau einem `{key}` |\n"
            . "| `trust` | " . implode(' / ', CatalogSchema::TRUST) . " (`official` = Behörde oder Hersteller) |\n| `enabled` | in Vorlagen immer `false` |\n| `rules` | Feldzuordnung, Filter (siehe unten); bei RSS/Atom leeres Objekt `{}` |\n| `lookup` | optional: Anreicherung per Kennung, siehe `03-lookup-quellen.md` |\n| `retention_days` | optional, höchstens so viel wie der Catalog |\n\n"
            . "## Regeln (`rules`)\n\n- `items`: Pfad zur Liste im JSON (z. B. `vulnerabilities`, `data.list`); leer, wenn die Antwort selbst eine Liste ist.\n"
            . "- `map`: Zuordnung *Ziel → Feldpfad der Quelle*. Pfade: Buchstaben, Ziffern, `_ : . - [ ]`, z. B. `cve.descriptions[0].value`.\n"
            . "  - Ziele: " . implode(', ', CatalogSchema::MAP_TARGETS) . "\n  - `references`: Pfad zu einer Liste von Adressen, Form `liste[].feld` (z. B. `cve.references[].url`) → Verweise (Deep-Link-Kandidaten)\n"
            . "  - `attr:<name>`: Kennzahl, z. B. `attr:cvss`, `attr:epss` (Name a–z, 0–9, `_`, höchstens 20 Zeichen; höchstens 8 je Datensatz)\n"
            . "- `filter`: Liste `{ \"field\": \"title|summary|products|classification\", \"op\": \"" . implode('|', CatalogSchema::FILTER_OPS) . "\", \"value\": \"…\" }` (höchstens 20)\n"
            . "- `detectLinks`: `true` = https-Adressen im Text der Zusammenfassung als Verweise erkennen\n\n"
            . "Ein Eintrag braucht mindestens `title` (und sinnvollerweise `external_id`, `canonical_url`, `published_at`). RSS/Atom brauchen keine Zuordnung.\n\n"
            . "## Link-Richtlinie (`linkPolicy`, optional)\n\n`{\"enabled\":true,\"hosts\":[\"example.org\"],\"paths\":[\"/advisory/\"],\"types\":[\"html\",\"json\",\"text\",\"markdown\"],\"maxLinks\":2,\"maxBytes\":500000}` – nur ausdrücklich genannte Hosts (und Pfade) dürfen vertieft werden; höchstens 20 Hosts, 10 Pfade, 1–5 Links je Eintrag, 50 KB–2 MB je Abruf. Standard: aus.\n\n"
            . "## Verboten (wird abgelehnt)\n\nZugangsdaten, Tokens, API-Schlüssel, Skripte, Befehle, Ausdrücke in Feldpfaden, Adressen mit Benutzer/Passwort, `http://`, interne Hostnamen (localhost, .local, .internal …), Platzhalter außer `{key}` in Lookup-Quellen. Lookup-Kennungstypen: {$kt}.\n";
    }

    private static function lookupDoc(): string
    {
        return "# Lookup-Quellen (Anreicherung per Kennung)\n\nEine Lookup-Quelle holt zu **einer Kennung** (z. B. `CVE-2027-20601`) Zusatzdaten ab. Der Agent sammelt die Kennungen aus den Einträgen des Catalogs, ruft die Quelle je Kennung auf und hängt Kennzahlen (z. B. CVSS, EPSS) an den passenden Eintrag.\n\n"
            . "## Aufbau\n\n```json\n{ \"id\": \"nvd-detail\", \"name\": \"NVD – Einzelabruf je CVE\", \"type\": \"json\",\n  \"url\": \"https://services.nvd.nist.gov/rest/json/cves/2.0?cveId={key}\", \"trust\": \"official\", \"enabled\": false,\n  \"lookup\": { \"keyType\": \"cve\", \"sample\": \"CVE-2024-3094\", \"batch\": 1, \"maxPerRun\": 10, \"minIntervalMs\": 7000, \"cacheDays\": 14 },\n  \"rules\": { \"items\": \"vulnerabilities\", \"map\": {\n    \"external_id\": \"cve.id\", \"title\": \"cve.id\", \"summary\": \"cve.descriptions[0].value\", \"published_at\": \"cve.published\",\n    \"references\": \"cve.references[].url\", \"attr:cvss\": \"cve.metrics.cvssMetricV31[0].cvssData.baseScore\" } } }\n```\n\n"
            . "## Regeln\n\n- `type` ist `json`. Die Adresse braucht **genau einen** `{key}` im Pfad oder in der Abfrage – **nie** im Hostnamen. Es gibt keine andere Variable.\n"
            . "- `keyType`: `cve`, `ghsa` oder `adv` (feste Muster, kein freier regulärer Ausdruck).\n- `sample`: Beispielkennung für Prüfung und Vorschau (muss zum Typ passen; bei Herstellern wie Microsoft eine Kennung nehmen, die dort existiert).\n"
            . "- `batch` (1–50): Kennungen je Abruf, durch Komma verbunden (z. B. EPSS: `?cve=A,B,C`). `maxPerRun` (1–500) und `minIntervalMs` (0–60000) begrenzen die Last; `cacheDays` (1–30) speichert Antworten.\n"
            . "- `external_id` und `title` müssen die Kennung liefern, damit der Eintrag zugeordnet wird. Antwortet die Quelle mit **einem Objekt statt einer Liste**, lässt man `items` weg.\n- Kennzahlen heißen `attr:<name>` und stehen im Bericht neben dem Eintrag.\n"
            . "- Zugangsdaten (z. B. API-Schlüssel) gehören **nie** in die Datei. Ohne Schlüssel gelten die Limits des Anbieters; wähle `minIntervalMs` und `maxPerRun` entsprechend.\n\n"
            . "## Geprüfte Beispiele\n\n| Quelle | Adresse | Kennzahlen |\n|---|---|---|\n| NVD | `https://services.nvd.nist.gov/rest/json/cves/2.0?cveId={key}` | CVSS, Schweregrad, CWE, Verweise |\n| FIRST EPSS | `https://api.first.org/data/v1/epss?cve={key}` (`batch` 50) | `epss`, `percentile` |\n"
            . "| CVE Program | `https://cveawg.mitre.org/api/cve/{key}` | Beschreibung, Produkte, Verweise |\n| Red Hat | `https://access.redhat.com/hydra/rest/securitydata/cve/{key}.json` | Einstufung, CVSS |\n| Ubuntu | `https://ubuntu.com/security/cves/{key}.json` | Priorität, Status |\n| Microsoft MSRC | `https://api.msrc.microsoft.com/sug/v2.0/en-US/vulnerability/{key}` | ausgenutzt?, Einstufung, CVSS |\n\n"
            . "## Fehlersuche\n\nIm Catalog-Center unter *Regeln* gibt es für Lookup-Quellen eine **Vorschau mit Testkennung**: Sie zeigt die abgerufene Adresse, Antwortzeit, Fehlercode, Kennzahlen und erkannte Verweise.\n";
    }

    private static function promptDoc(): string
    {
        return <<<'MD'
# Prompt für ein LLM

Kopiere den Text unter der Linie in dein LLM und hänge die Dateien `01-recherche-vorlage.md`, `02-catalog-schema.md`, `03-lookup-quellen.md` sowie die passende leere Datei aus `vorlagen/` an. Ersetze die Angaben in `[[ ]]`.

---

Du erzeugst eine Importdatei für BlogSite. Antworte **ausschließlich mit gültigem JSON** (keine Erklärung, kein Markdown-Codeblock, keine Kommentare).

Aufgabe: [[Art: Recherche-Vorlage ODER Catalog]]
Thema: [[Was soll recherchiert werden?]]
Zielgruppe und Sprache: [[…]]
Quellen, die ich kenne (nur diese darfst du verwenden): [[Adressen oder „keine“]]

Regeln:
1. Halte dich strikt an die beigefügten Schemata. Behalte `kind`, `schemaVersion`, `schemaVersion` des Catalogs und `policy` unverändert.
2. Erfinde keine Adressen. Nimm nur Adressen, die ich genannt habe oder deren Existenz du sicher kennst. Alle Adressen beginnen mit `https://`.
3. Schreibe niemals Zugangsdaten, Tokens, API-Schlüssel, Passwörter, Skripte oder Befehle in die Datei.
4. Setze in jeder Quelle `"enabled": false`.
5. Für JSON-Quellen: Gib `items` und `map` nur an, wenn du den Aufbau der Antwort sicher kennst; sonst frage nach einer Beispielantwort. Rate keine Feldpfade.
6. Wenn zu einer Kennung (z. B. CVE) Zusatzdaten nötig sind, nutze eine Lookup-Quelle (`lookup`, Adresse mit genau einem `{key}`) und Kennzahlen (`attr:<name>`).
7. `instructions` der Recherche: Rolle, Datengrundlage (nur Catalog-Daten), verbindliche Gliederung, Bewertung, Regeln („erfinde nichts“, Unbekanntes als „unbekannt“, jede Aussage mit Quelle und Link). Höchstens 8000 Zeichen.
8. Prüfe am Ende: gültiges JSON, alle Pflichtfelder, keine Dubletten bei `id`, Texte innerhalb der Längenlimits.

Beginne jetzt. Gib nur das JSON aus.
MD;
    }

    private static function checkDoc(): string
    {
        return <<<'MD'
# Prüfliste und häufige Fehler

## Vor dem Einreichen
- [ ] Gültiges JSON (z. B. in einem Editor oder mit `jq .` prüfen).
- [ ] `kind` = `blogsite.component-template` (Recherche) bzw. Catalog mit `schemaVersion` 1.
- [ ] Alle `id`-Felder: nur Kleinbuchstaben, Ziffern, Bindestrich (Catalog-ID zusätzlich Punkt).
- [ ] Alle Adressen `https://`, öffentlicher Hostname, keine Zugangsdaten in der Adresse.
- [ ] `enabled` bei jeder Quelle `false`.
- [ ] Keine Geheimnisse, keine Skripte.
- [ ] Datei kleiner als 300 KB.
- [ ] Bei Lookup-Quellen: genau ein `{key}`, `keyType` gesetzt, `sample` passt zum Typ.

## Häufige Fehlermeldungen
| Meldung | Ursache und Lösung |
|---|---|
| „Das ist kein gültiges JSON.“ | Komma, Anführungszeichen oder Klammer fehlt; LLM-Text vor/nach dem JSON entfernen. |
| „Keine Komponenten-Vorlage (kind …)“ | `kind` fehlt oder falsch geschrieben. |
| „Quellen-URL: nur https, Port 443, öffentlicher Hostname“ | `http://`, interner Host oder Zugangsdaten in der Adresse. |
| „Feldzuordnung ungültig (nur Feldpfade)“ | Ziel unbekannt oder Pfad enthält Sonderzeichen wie `(`, `;`, Leerzeichen. |
| „Lookup-Quelle: die Adresse braucht genau einen Platzhalter {key}“ | `{key}` fehlt, steht doppelt oder im Hostnamen. |
| „Platzhalter {key} nur in Lookup-Quellen“ | Adresse einer normalen Quelle enthält `{ }`. |
| „Unbekanntes Feld …“ | Feld, das nicht ins Schema gehört (Provider, Modell, Schlüssel, Empfänger gehören nie in eine Vorlage). |
| „Quellen-ID ungültig oder doppelt“ | `id` zu kurz/lang, Großbuchstaben oder doppelt. |
| „Richtlinie: Prüfung ist Pflicht …“ | `policy` muss `{"reviewRequired":true,"autoPublish":false}` sein. |

Nach dem Import: Quellen im Catalog-Center mit dem **Health-Check** und der **Vorschau** (Reiter Regeln) prüfen, bevor sie aktiviert werden.
MD;
    }

    /** ZIP-Archiv (Methode „gespeichert“, ohne Erweiterung). @param array<string,string> $files */
    public static function zip(array $files, ?int $time = null): string
    {
        $t = $time ?? time();
        $d = getdate($t);
        $dosTime = ($d['hours'] << 11) | ($d['minutes'] << 5) | intdiv($d['seconds'], 2);
        $dosDate = ((max(1980, $d['year']) - 1980) << 9) | ($d['mon'] << 5) | $d['mday'];
        $out = '';
        $central = '';
        $n = 0;
        foreach ($files as $name => $data) {
            $data = (string) $data;
            $crc = (int) hexdec(hash('crc32b', $data));
            $len = strlen($data);
            $off = strlen($out);
            $nm = (string) $name;
            $out .= pack('VvvvvvVVVvv', 0x04034b50, 20, 0x0800, 0, $dosTime, $dosDate, $crc, $len, $len, strlen($nm), 0) . $nm . $data; // 0x0800: Namen in UTF-8
            $central .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0x0800, 0, $dosTime, $dosDate, $crc, $len, $len, strlen($nm), 0, 0, 0, 0, 0, $off) . $nm;
            $n++;
        }
        return $out . $central . pack('VvvvvVVv', 0x06054b50, 0, 0, $n, $n, strlen($central), strlen($out), 0);
    }
}
