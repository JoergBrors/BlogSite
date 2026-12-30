<?php
declare(strict_types=1);

namespace BlogSite\Connect;

use BlogSite\Catalog\CatalogSchema;

/**
 * Komponenten-Vorlage (Export/Import/Einreichung, ADR-RESEARCH-004): eine Recherche als eine JSON-Datei – Definition der Komponente
 * (Aufgabe, Anweisungen, Recherche-Profil, Zeitplan, Limits) und die eingebetteten Catalogs mit allen Quellen.
 * Enthält NIE Zugangsdaten, Provider/Modell, Empfängerschlüssel, MCP-Werkzeuge oder Laufzeit-Zuweisungen: das legt der Importeur lokal fest.
 * Import aktiviert nichts: Catalogs und Quellen bleiben deaktiviert, die Komponente ist nicht zugewiesen.
 */
final class ComponentTemplate
{
    public const KIND = 'blogsite.component-template';
    public const VERSION = 1;
    public const MAX_BYTES = 300_000;

    /**
     * @param array<string,mixed> $def aktuelle Definition der Komponente @param list<array<string,mixed>> $catalogs Definitionen der verwendeten Catalogs
     * @return array<string,mixed>
     */
    public static function export(string $key, array $def, array $catalogs): array
    {
        $rp = ResearchProfile::validate(is_array($def['research'] ?? null) ? $def['research'] : []);
        $cat = array_map(static fn(array $c) => self::cleanCatalog($c), $catalogs);
        return [
            'kind' => self::KIND, 'schemaVersion' => self::VERSION,
            'template' => ['id' => $key, 'name' => (string) ($def['name'] ?? $key), 'version' => '1.0.0', 'description' => (string) ($def['description'] ?? ''), 'author' => '', 'license' => 'CC0-1.0', 'tags' => []],
            'component' => [
                'type' => 'research', 'name' => (string) ($def['name'] ?? $key), 'description' => (string) ($def['description'] ?? ''),
                'task' => (string) ($def['task'] ?? ''), 'instructions' => (string) ($def['instructions'] ?? ''),
                'research' => $rp, 'catalogs' => array_values(array_map(static fn(array $c) => (string) $c['id'], $cat)),
                'schedule' => is_array($def['schedule'] ?? null) ? $def['schedule'] : ['kind' => 'manual'],
                'delivery' => ($def['delivery'] ?? 'encrypted') === 'plain' ? 'plain' : 'encrypted',
                'maxCostEur' => (float) ($def['maxCostEur'] ?? 1), 'maxRuntimeSeconds' => (int) ($def['maxRuntimeSeconds'] ?? 300),
            ],
            'catalogs' => $cat,
            '_hilfe' => self::help(),
        ];
    }

    /** Leere, vollständig beschriebene Vorlage zum Ausfüllen (von Hand oder durch ein LLM). @return array<string,mixed> */
    public static function blank(): array
    {
        $t = self::export('meine-recherche', [
            'name' => 'Meine Recherche', 'description' => 'Kurze Beschreibung, was die Recherche liefert (höchstens 500 Zeichen).',
            'task' => 'Eine Zeile: was soll recherchiert werden?', 'instructions' => 'Rolle, Datengrundlage, verbindliche Gliederung und Regeln (höchstens 8000 Zeichen).',
            'research' => ResearchProfile::defaults(), 'schedule' => ['kind' => 'manual'],
        ], [[
            'schemaVersion' => 1, 'id' => 'meine.quellen', 'name' => 'Meine Quellen', 'version' => '1.0.0', 'category' => 'other', 'visibility' => 'public',
            'description' => 'Beschreibung des Catalogs', 'retention_days' => 90, 'history_days' => 90,
            'sources' => [['id' => 'beispiel-feed', 'name' => 'Beispiel-Feed', 'type' => 'rss', 'url' => 'https://example.org/feed.xml', 'trust' => 'community', 'enabled' => false, 'rules' => new \stdClass()]],
            'processing' => array_map(static fn($s) => ['type' => $s], ['fetch', 'parse', 'map', 'filter', 'normalize', 'deduplicate']), 'policy' => ['reviewRequired' => true, 'autoPublish' => false],
        ]]);
        $t['component']['catalogs'] = ['meine.quellen'];
        return $t;
    }

    /**
     * Prüft eine Vorlage streng und liefert die bereinigte Fassung. @return array{template:array<string,mixed>,component:array<string,mixed>,catalogs:list<array<string,mixed>>,hosts:list<string>}
     * @throws \InvalidArgumentException mit verständlicher Meldung
     */
    public static function parse(string $json): array
    {
        if (strlen($json) > self::MAX_BYTES || $json === '') {
            throw new \InvalidArgumentException('Vorlage leer oder größer als ' . (self::MAX_BYTES / 1000) . ' KB.');
        }
        try {
            $d = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new \InvalidArgumentException('Das ist kein gültiges JSON.');
        }
        if (!is_array($d) || ($d['kind'] ?? '') !== self::KIND) {
            throw new \InvalidArgumentException('Keine Komponenten-Vorlage (kind muss „' . self::KIND . '“ sein).');
        }
        if ((int) ($d['schemaVersion'] ?? 0) !== self::VERSION) {
            throw new \InvalidArgumentException('Nicht unterstützte schemaVersion (erwartet ' . self::VERSION . ').');
        }
        foreach (array_keys($d) as $k) {
            if (!in_array($k, ['kind', 'schemaVersion', 'template', 'component', 'catalogs', '_hilfe', '$comment'], true)) {
                throw new \InvalidArgumentException('Unbekanntes Feld auf oberster Ebene: ' . $k);
            }
        }
        $t = is_array($d['template'] ?? null) ? $d['template'] : [];
        $id = (string) ($t['id'] ?? '');
        if (preg_match('/^[a-z0-9][a-z0-9.-]{2,59}$/', $id) !== 1) {
            throw new \InvalidArgumentException('template.id: 3–60 Zeichen a–z, 0–9, Punkt, Bindestrich.');
        }
        $text = static function (mixed $v, int $max, string $label): string {
            $v = is_string($v) ? trim($v) : '';
            if (mb_strlen($v) > $max || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $v) === 1) {
                throw new \InvalidArgumentException($label . ': höchstens ' . $max . ' Zeichen ohne Steuerzeichen.');
            }
            return $v;
        };
        $tpl = ['id' => $id, 'name' => $text($t['name'] ?? '', 80, 'template.name'), 'version' => (string) ($t['version'] ?? '1.0.0'), 'description' => $text($t['description'] ?? '', 500, 'template.description'),
            'author' => $text($t['author'] ?? '', 80, 'template.author'), 'license' => $text($t['license'] ?? '', 40, 'template.license'),
            'tags' => array_slice(array_values(array_filter(array_map(static fn($x) => is_string($x) && preg_match('/^[a-z0-9-]{1,30}$/', $x) === 1 ? $x : null, (array) ($t['tags'] ?? [])))), 0, 10)];
        if ($tpl['name'] === '' || preg_match('/^\d{1,3}\.\d{1,3}\.\d{1,3}$/', $tpl['version']) !== 1) {
            throw new \InvalidArgumentException('template.name fehlt oder template.version hat nicht das Format x.y.z.');
        }
        $c = is_array($d['component'] ?? null) ? $d['component'] : [];
        if (($c['type'] ?? '') !== 'research') {
            throw new \InvalidArgumentException('component.type muss „research“ sein.');
        }
        foreach (array_keys($c) as $k) {
            if (!in_array($k, ['type', 'name', 'description', 'task', 'instructions', 'research', 'catalogs', 'schedule', 'delivery', 'maxCostEur', 'maxRuntimeSeconds'], true)) {
                throw new \InvalidArgumentException('Unbekanntes Feld in component: ' . $k . ' (Provider, Modell, Schlüssel, Empfänger und Werkzeuge gehören nicht in eine Vorlage).');
            }
        }
        $catalogs = [];
        $hosts = [];
        $seen = [];
        $rawCat = $d['catalogs'] ?? [];
        if (!is_array($rawCat) || !array_is_list($rawCat) || count($rawCat) > 10) {
            throw new \InvalidArgumentException('catalogs: Liste mit höchstens 10 Catalog-Definitionen.');
        }
        foreach ($rawCat as $rc) {
            $cd = CatalogSchema::validate(is_array($rc) ? $rc : []);
            if (isset($seen[$cd['id']])) {
                throw new \InvalidArgumentException('Catalog doppelt: ' . $cd['id']);
            }
            $seen[$cd['id']] = true;
            foreach ($cd['sources'] as &$s) {
                $s['enabled'] = false; // Import aktiviert nie
                $hosts[(string) parse_url((string) $s['url'], PHP_URL_HOST)] = true;
            }
            unset($s);
            $catalogs[] = $cd;
        }
        $ids = array_column($catalogs, 'id');
        $ref = array_values(array_filter((array) ($c['catalogs'] ?? $ids), 'is_string'));
        if ($ref === []) {
            throw new \InvalidArgumentException('component.catalogs: mindestens eine Catalog-ID.');
        }
        $rp = ResearchProfile::validate(is_array($c['research'] ?? null) ? $c['research'] : []);
        $def = [
            'name' => $text($c['name'] ?? $tpl['name'], 80, 'component.name'), 'description' => $text($c['description'] ?? '', 500, 'component.description'),
            'task' => $text($c['task'] ?? '', 200, 'component.task'), 'instructions' => $text($c['instructions'] ?? '', 8000, 'component.instructions'),
            'component' => 'research', 'provider' => 'mock', 'review' => true, 'catalogs' => $ref, 'research' => $rp,
            'schedule' => is_array($c['schedule'] ?? null) ? $c['schedule'] : ['kind' => 'manual'],
            'delivery' => ($c['delivery'] ?? 'encrypted') === 'plain' ? 'plain' : 'encrypted',
            'maxCostEur' => (float) ($c['maxCostEur'] ?? 1), 'maxRuntimeSeconds' => (int) ($c['maxRuntimeSeconds'] ?? 300),
        ];
        $v = ConfigService::validateDefinition($def); // dieselben Regeln wie beim Anlegen im Assistenten
        $comp = array_intersect_key($v, array_flip(['name', 'description', 'task', 'instructions', 'catalogs', 'research', 'schedule', 'delivery', 'maxCostEur', 'maxRuntimeSeconds']));
        $comp['type'] = 'research';
        ksort($hosts);
        return ['template' => $tpl, 'component' => $comp, 'catalogs' => $catalogs, 'hosts' => array_keys($hosts)];
    }

    /** @param array<string,mixed> $c @return array<string,mixed> */
    private static function cleanCatalog(array $c): array
    {
        foreach ($c['sources'] ?? [] as $i => $_) {
            $c['sources'][$i]['enabled'] = false;
        }
        return $c;
    }

    /** Beschreibung aller Felder (für Menschen und LLMs; wird beim Import ignoriert). @return array<string,mixed> */
    public static function help(): array
    {
        return [
            'zweck' => 'Diese Datei beschreibt eine KI-Recherche vollständig: Aufgabe und Anweisungen der Komponente, das Recherche-Profil und die Catalogs mit allen Quellen. Sie enthält keine Zugangsdaten, keinen KI-Anbieter und keine Zuweisung – das legt, wer importiert, lokal fest. Beim Import bleibt alles deaktiviert; ein Administrator gibt es frei.',
            'regeln_fuer_llm' => [
                'Gib ausschließlich gültiges JSON zurück, ohne Kommentare und ohne Text davor oder danach.',
                'Behalte kind und schemaVersion unverändert. Entferne _hilfe nicht zwingend; sie wird beim Import ignoriert.',
                'Erfinde keine URLs: nimm nur Feed-/API-Adressen, deren Existenz du sicher kennst oder die der Nutzer genannt hat. Alle Adressen müssen mit https:// beginnen.',
                'Schreibe niemals Zugangsdaten, Tokens, API-Schlüssel, Passwörter oder Skripte in die Datei (werden abgelehnt).',
                'Setze in jeder Quelle enabled auf false. Review ist Pflicht (policy.reviewRequired true, autoPublish false).',
                'Instructions nennen Rolle, Datengrundlage (nur Catalog-Daten, keine Websuche), verbindliche Gliederung, Prioritäten/Bewertung und Regeln („erfinde nichts“, fehlende Angaben = unbekannt, Quellen mit Link).',
            ],
            'felder' => [
                'kind' => 'Immer „' . self::KIND . '“.',
                'schemaVersion' => 'Immer ' . self::VERSION . '.',
                'template.id' => 'Kennung der Vorlage: 3–60 Zeichen aus a–z, 0–9, Punkt, Bindestrich (z. B. „security.tagesradar“).',
                'template.name' => 'Anzeigename (1–80 Zeichen).',
                'template.version' => 'Versionsnummer x.y.z (z. B. 1.0.0); bei Änderungen erhöhen.',
                'template.description' => 'Wofür die Recherche gedacht ist (bis 500 Zeichen).',
                'template.author' => 'Autor oder Organisation (optional, bis 80 Zeichen).',
                'template.license' => 'Lizenz der Vorlage, z. B. CC0-1.0 oder MIT (optional).',
                'template.tags' => 'Bis zu 10 Schlagwörter (a–z, 0–9, Bindestrich).',
                'component.type' => 'Immer „research“.',
                'component.name' => 'Name der Komponente (1–80 Zeichen).',
                'component.task' => 'Eine Zeile (bis 200 Zeichen): was recherchiert wird.',
                'component.instructions' => 'Prompt der Recherche (bis 8000 Zeichen): Rolle, Datengrundlage, Gliederung, Bewertung, Regeln. Die Recherche hat keine Websuche; sie wertet nur die Catalog-Einträge aus.',
                'component.research.type' => 'Recherchetyp. Erlaubt: ' . implode(', ', array_keys(ResearchProfile::TYPES)) . '.',
                'component.research.depth' => 'Analysetiefe. Erlaubt: ' . implode(', ', array_keys(ResearchProfile::DEPTH)) . ' (max. Einträge: ' . json_encode(ResearchProfile::DEPTH_ITEMS) . ').',
                'component.research.period' => 'Zeitraum. Erlaubt: ' . implode(', ', array_keys(ResearchProfile::PERIOD)) . '.',
                'component.research.mode' => 'Ausführungsmodus. Erlaubt: ' . implode(', ', array_keys(ResearchProfile::MODE)) . '. „no_ai“ erzeugt nur einen regelbasierten Bericht ohne KI.',
                'component.research.output' => 'Ergebnisform. Erlaubt: ' . implode(', ', array_keys(ResearchProfile::OUTPUT)) . '.',
                'component.research.budgetEur' => 'Höchstbudget je Lauf in Euro (0–100).',
                'component.research.deepLinks' => 'true = Referenzlinks vertiefen (nur Hosts, die der Catalog über linkPolicy erlaubt).',
                'component.research.asResearch' => 'true = Ergebnis bei der Freigabe als Artikel im Bereich KI-Recherche vorbelegen (veröffentlicht wird nie automatisch).',
                'component.research.articleMode' => 'Artikel-Verhalten. Erlaubt: ' . implode(', ', array_keys(ResearchProfile::ARTICLE_MODE)) . '.',
                'component.research.slugTemplate' => 'Optionale Namensvorlage der Artikeladresse (Platzhalter: ' . implode(', ', array_map(static fn($v) => '{' . $v . '}', array_keys(ResearchProfile::SLUG_VARS))) . '). Bei update/replace nur {komponente}, {typ}, {jahr}. Leer = Standard.',
                'component.research.webSearch' => 'true = begrenzte KI-Websuche zusätzlich zu den Catalogs (nur mit provider openai; Treffer unvertrauenswürdig, Quellenliste wird angehängt). Standard false.',
                'component.catalogs' => 'Liste der Catalog-IDs, die die Recherche nutzt (höchstens 10). Jede ID sollte in „catalogs“ eingebettet sein oder beim Importeur schon existieren.',
                'component.schedule' => 'Zeitplan: {"kind":"manual"} oder {"kind":"daily","at":"07:00"} bzw. interval/weekly/cron laut Zeitplan-Formular; im Zweifel manual.',
                'component.delivery' => '„encrypted“ (Standard, Ergebnis verschlüsselt) oder „plain“ (Klartext, erscheint direkt unter KI-Texte freigeben).',
                'component.maxCostEur / maxRuntimeSeconds' => 'Kosten- und Laufzeitgrenze je Lauf (Euro 0–100; Sekunden 10–3600).',
                'catalogs[].id' => 'Catalog-ID: 3–60 Zeichen a–z, 0–9, Punkt, Bindestrich.',
                'catalogs[].category' => 'Kategorie, z. B. security, cloud, ai, endpoint, other.',
                'catalogs[].visibility' => '„public“ (Ergebnisse dürfen zentral gespeichert werden) oder „private“ (Ergebnisse nur lokal beim Agent).',
                'catalogs[].retention_days / history_days' => 'Aufbewahrung der Ergebnisse bzw. Historie in Tagen (1–730).',
                'catalogs[].sources[]' => 'Quelle mit id (a–z0–9-), name, type (' . implode('|', CatalogSchema::RUNTIME_SOURCE_TYPES) . '), url (https), trust (' . implode('|', CatalogSchema::TRUST) . '; official = Behörde/Hersteller, community = Presse/Foren), enabled (immer false), rules.',
                'catalogs[].sources[].rules' => 'Leeres Objekt für RSS/Atom. Für json: {"items":"<Pfad zur Liste>","map":{"external_id":"<Feld>","title":"<Feld>","summary":"<Feld>","canonical_url":"<Feld>","published_at":"<Feld>"}}. Zuordnungsziele: ' . implode(', ', CatalogSchema::MAP_TARGETS) . '. Optional filters: [{"field":"title","op":"' . implode('|', CatalogSchema::FILTER_OPS) . '","value":"…"}].',
                'catalogs[].sources[].lookup' => 'Nur für Lookup-Quellen (Detailabruf je Kennung): {"keyType":"cve|ghsa","sample":"CVE-2024-30051","batch":1-50,"maxPerRun":1-500,"minIntervalMs":0-60000,"cacheDays":1-30,"priority":1-100,"stopIfFound":true}. priority: kleinere Zahl läuft zuerst (Standard 50); stopIfFound: wurde die Kennung hier gefunden, fragen später laufende Lookups gleichen Kennungstyps sie nicht mehr ab. Die url enthält genau einmal {key} (nie im Host), type ist json. Die Kennungen stammen aus den anderen Quellen des Catalogs; der Agent fragt sie gedrosselt ab und speichert die Antworten als Anreicherung (classification „lookup“).',
                'catalogs[].sources[].rules.map (Kennzahlen)' => 'Zusätzlich zu den Zuordnungszielen: „attr:<name>“ (bis 8, z. B. „attr:cvss“) legt eine Kennzahl ab; „references“ = „liste[].feld“ liest Verweis-URLs aus einer Liste.',
                'catalogs[].sources[].rules.detectLinks' => 'Optional true: erkennt Verweis-URLs im Text des Eintrags (für die Link-Richtlinie).',
                'catalogs[].sources[].display' => 'Optional, reine Daten: Darstellung der Einträge dieser Quelle im Recherche-Kontext. {"badge":"Kennzeichen am Titel (≤60 Zeichen)","summary":"Vorlage mit {summary}, {summary:percent}, {classification}, {classification:percent}, {attr:<name>} (≤240 Zeichen)","hideClassification":true}. Beispiel EPSS: "EPSS-Wahrscheinlichkeit {summary:percent}, Perzentil {classification:percent}". Damit steht die Logik im Catalog, nicht im Code.',
                'catalogs[].sources[].attribution / terms_url' => 'Optional: Quellenhinweis (≤300 Zeichen, nur Text) und https-Adresse der Nutzungsbedingungen. Wird Berichten automatisch angehängt (nicht von der KI formuliert).',
                'catalogs[].processing' => 'Verarbeitungsschritte aus: ' . implode(', ', CatalogSchema::STEPS) . '. Üblich: fetch, parse, map, filter, normalize, deduplicate.',
                'catalogs[].linkPolicy' => 'Optional: {"enabled":true,"hosts":["example.org"],"paths":["/advisory/"],"maxBytes":200000} erlaubt dem Agent, Detailseiten dieser Hosts zu lesen.',
                'catalogs[].policy' => 'Immer {"reviewRequired":true,"autoPublish":false}.',
            ],
            'nicht_enthalten' => 'Provider, Modell, Provider-Profil, Zugangsdaten, Empfängerschlüssel, MCP-Werkzeuge, Zuweisung an eine Runtime. Diese wählt der Administrator beim Freigeben.',
        ];
    }
}
