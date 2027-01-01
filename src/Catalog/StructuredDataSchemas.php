<?php

declare(strict_types=1);

namespace BlogSite\Catalog;

/**
 * Maschinenlesbare JSON-Schemas und Beispiele der strukturierten Datenerfassung (ADR-CATALOG-031/032). Alles wird aus den Konstanten der tatsächlich
 * eingesetzten Validatoren (FactSchemas, CatalogSchema) abgeleitet; es gibt keine zweite Liste. Ein Test prüft, dass jedes Beispiel durch die echten
 * Validatoren geht, jedes Schema-Feld angenommen und jedes andere Feld abgelehnt wird, und dass agent/src/catalog/structured-schemas.json aktuell ist.
 */
final class StructuredDataSchemas
{
    public const VERSION = 1;
    private const DIALECT = 'https://json-schema.org/draft/2020-12/schema';

    /** @return array<string,mixed> */
    public static function build(): array
    {
        $s = self::schemas();
        return [
            'version' => self::VERSION, 'dialect' => self::DIALECT,
            'note' => 'Nicht aufgeführte Felder werden abgelehnt (additionalProperties=false, serverseitig erzwungen); nichts wird still ignoriert. Reihenfolge zum Erstellen: linkPolicy → factSchemas → expectations, dann catalog_validate, dann isolierter Test (Engineering-Dry-Run ohne Persistenz).',
            'workflow' => ['catalog_capabilities(section=structured_data)', 'catalog_validate', 'draft_save/draft_validate', 'engineering_start (isolierter Dry-Run, Fixtures statt Live)', 'Bericht lesen (Quality Gates facts_*, documents_*, expectations_*)'],
            'adapters' => self::adapters(),
            'contentTypes' => ['perLinkType' => CatalogSchema::LINK_CONTENT_TYPES, 'accepted' => array_merge(...array_values(CatalogSchema::LINK_CONTENT_TYPES)),
                'note' => 'application/pdf wird nur akzeptiert, wenn linkPolicy.types „pdf“ enthält; der Agent wertet PDFs mit dem Adapter pdf.text (Abschnitte) und pdf.table (Tabellen) aus. Die Content-Type-Liste der Anreicherungsregeln (enrichment.rules[].http.allowedContentTypes) ist davon getrennt und kennt kein PDF.'],
            'dataTypes' => self::dataTypes(),
            'normalization' => ['stringOps' => FactSchemas::NORMALIZE_OPS, 'note' => 'Reihenfolge wie angegeben; nur bei Feldtyp string; Agent und Server wenden dieselben idempotenten Schritte an. Der natürliche Schlüssel wird serverseitig aus dem Schema neu gebildet (kleingeschrieben, „|“-getrennt).'],
            'provenance' => ['schema' => $s['provenance'], 'note' => 'Herkunft je Fakt: Adresse des Dokuments, Tabelle, Zeile, Seite. Höchstens 20 Schlüssel; der Server bildet daraus keine Fakten.'],
            'schemas' => $s,
            'examples' => self::examples(),
        ];
    }

    /** @return array<string,mixed> */
    private static function adapters(): array
    {
        return [
            'factExtraction' => array_map(static fn($k) => ['kind' => $k, 'adapterId' => FactSchemas::ADAPTER_OF[$k], 'runtimeCheck' => 'adapter_get(adapterId) zeigt je Runtime, ob der Adapter gemeldet wird; fehlt er, wird der Fakten-Schritt dort nicht ausgeführt (Gate unknown, nie PASS)'], FactSchemas::KINDS),
            'documentExtraction' => [['adapterId' => 'pdf.text', 'trigger' => 'linkPolicy.types enthält pdf', 'configuration' => 'keine; Grenzen über linkPolicy.maxBytes/maxTotalBytes'], ['adapterId' => 'reference.links', 'trigger' => 'linkPolicy.maxDepth ≥ 2', 'configuration' => 'linkPolicy (hosts, paths, exclude, excludePatterns, prefer)']],
            'minimumAgentVersion' => '0.2.9',
            'notSupported' => ['OCR gescannter PDFs (Status not_extractable)', 'JavaScript-gerenderte Tabellen', 'verschlüsselte PDFs', 'Tabellen in Bildern'],
        ];
    }

    /** @return array<string,mixed> */
    private static function dataTypes(): array
    {
        return ['types' => FactSchemas::TYPES, 'details' => [
            'string' => 'Text ≤ 500 Zeichen; optional normalize.', 'integer' => 'Ganzzahl; Tausendertrennzeichen nach locale.', 'decimal' => 'Dezimalzahl; locale auto|de|en (Dezimalkomma bei de).',
            'boolean' => 'ja/nein/true/false/1/0/x.', 'date' => 'YYYY-MM-DD; akzeptiert TT.MM.JJJJ und JJJJ-MM-TT.', 'datetime' => 'YYYY-MM-DDTHH:MM:SS (ohne Zeitzone, UTC).',
            'duration' => 'Millisekunden (ganzzahlig); akzeptiert m:ss.mmm und h:mm:ss.mmm.', 'url' => 'https-Adresse ≤ 400 Zeichen.', 'enum' => 'Wert aus values (1–50 kurze Werte), Vergleich ohne Groß-/Kleinschreibung.']];
    }

    /** @return array<string,mixed> */
    private static function schemas(): array
    {
        $obj = static fn(array $props, array $req = []) => ['type' => 'object', 'additionalProperties' => false, 'properties' => $props] + ($req ? ['required' => $req] : []);
        $name = ['type' => 'string', 'pattern' => '^[a-z][a-z0-9_]{0,39}$'];
        $field = $obj([
            'name' => $name, 'type' => ['type' => 'string', 'enum' => FactSchemas::TYPES, 'default' => 'string'], 'required' => ['type' => 'boolean', 'default' => false],
            'values' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 50, 'items' => ['type' => 'string', 'maxLength' => 60], 'description' => 'nur bei type=enum'],
            'normalize' => ['type' => 'array', 'minItems' => 1, 'items' => ['type' => 'string', 'enum' => FactSchemas::NORMALIZE_OPS], 'description' => 'nur bei type=string'],
        ], ['name']);
        $select = $obj([
            'id' => ['type' => 'string', 'maxLength' => 100, 'description' => 'id-Attribut der Tabelle'], 'class' => ['type' => 'string', 'maxLength' => 100, 'description' => 'eine CSS-Klasse der Tabelle'],
            'heading' => ['type' => 'string', 'maxLength' => 100, 'description' => 'Text der Überschrift/Beschriftung vor der Tabelle (enthält, ohne Groß-/Kleinschreibung)'],
            'index' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 99, 'description' => 'Position der Tabelle auf der Seite (ab 0)'],
            'headerHas' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 10, 'items' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 60], 'description' => 'Kopfzellen, die die Tabelle ALLE enthalten muss'],
            'headerHasAny' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 10, 'items' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 60], 'description' => 'Alternative Kopfzellen: mindestens eine muss vorkommen (für Seiten mit wechselnden Überschriften wie „Punkte“/„Summe“)'],
            'headingAny' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 10, 'items' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 60], 'description' => 'Alternative Überschriften/Beschriftungen vor der Tabelle: mindestens eine muss enthalten sein'],
            'minColumns' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 60, 'description' => 'Mindestzahl der Spalten (schließt schmale Hilfstabellen aus)'],
        ]);
        $column = $obj(['name' => $name + ['description' => 'Zielfeld aus fields'], 'from' => ['type' => 'array', 'maxItems' => 10, 'items' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 80], 'description' => 'Kopfzeilen-Aliasse (erster Treffer gewinnt)'], 'loose' => ['type' => 'boolean'],
            'position' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 60, 'description' => 'Spaltenposition ab 1 nach Auflösung von colspan/rowspan; für leere oder wechselnde Kopfzellen (z. B. „#“). Nicht zusammen mit join'],
            'join' => ['type' => 'array', 'minItems' => 2, 'maxItems' => 6, 'items' => ['oneOf' => [['type' => 'integer', 'minimum' => 1, 'maximum' => 60], ['type' => 'string', 'minLength' => 1, 'maxLength' => 80]]], 'description' => 'Mehrspalten-Zusammenführung (Positionen oder Kopfnamen) in ein string-Feld, z. B. Vorname + Nachname'],
            'separator' => ['type' => 'string', 'maxLength' => 5, 'default' => ' ', 'description' => 'Trenner für join'],
            'transform' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 6, 'items' => ['oneOf' => [['type' => 'string', 'enum' => array_values(array_diff(FactSchemas::TRANSFORM_OPS, array_keys(FactSchemas::TRANSFORM_PARAMS)))], ['type' => 'object', 'properties' => ['op' => ['type' => 'string', 'enum' => array_keys(FactSchemas::TRANSFORM_PARAMS)], 'find' => ['type' => 'string', 'maxLength' => 40], 'with' => ['type' => 'string', 'maxLength' => 40], 'value' => ['type' => 'string', 'maxLength' => 40], 'pattern' => ['type' => 'string', 'maxLength' => 80, 'description' => 'regulärer Ausdruck (Unicode), Eingabe ≤ 400 Zeichen'], 'group' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 9]], 'required' => ['op'], 'additionalProperties' => false]]], 'description' => 'Transformationen VOR der Typumwandlung, in angegebener Reihenfolge']], ['name']);
        $extractProps = [
            'kind' => ['type' => 'string', 'enum' => FactSchemas::KINDS], 'urlMatch' => ['type' => 'string', 'maxLength' => 200, 'description' => 'regulärer Ausdruck auf die Dokumentadresse'],
            'sourceIds' => ['type' => 'array', 'maxItems' => 20, 'items' => ['type' => 'string', 'pattern' => '^[a-z0-9][a-z0-9-]{1,39}$']],
            'select' => $select, 'columns' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 40, 'items' => $column],
            'constants' => ['type' => 'object', 'description' => 'feste Werte für Felder ohne Spalte (z. B. season)', 'additionalProperties' => ['type' => ['string', 'number', 'boolean']]],
            'locale' => ['type' => 'string', 'enum' => ['auto', 'de', 'en'], 'default' => 'auto'], 'skipRowIf' => ['type' => 'string', 'maxLength' => 200, 'description' => 'regulärer Ausdruck (ohne Groß-/Kleinschreibung) auf die Zeile; Treffer werden übersprungen'],
            'headerStart' => ['type' => 'string', 'maxLength' => 80, 'description' => 'Text, mit dem die Kopfzeile beginnt (mehrzeilige Köpfe, PDF)'], 'page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'description' => 'nur pdf.table'],
        ];
        $html = $obj(array_merge($extractProps, ['kind' => ['const' => 'html.table']]), ['kind', 'columns']);
        unset($html['properties']['page']);
        $pdf = $obj(array_merge($extractProps, ['kind' => ['const' => 'pdf.table']]), ['kind', 'columns']);
        unset($pdf['properties']['select']);
        $freshness = $obj(['maxAgeDays' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 3650], 'severity' => ['type' => 'string', 'enum' => FactSchemas::FRESHNESS_SEVERITIES, 'default' => 'warning']], ['maxAgeDays']);
        $factSchema = $obj([
            'type' => $name, 'schemaVersion' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 99, 'default' => 1], 'dataClass' => ['type' => 'string', 'enum' => FactSchemas::DATA_CLASSES, 'default' => 'fact'],
            'naturalKey' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 6, 'items' => $name, 'description' => 'Felder aus fields; alle müssen required=true sein'],
            'fields' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 40, 'items' => $field],
            'validity' => $obj(['fromField' => $name, 'untilField' => $name]) + ['description' => 'Datumsfelder (type=date); abgelaufene Fakten zählen im Gate facts_freshness'],
            'effectiveField' => $name + ['description' => 'Feld vom Typ date/datetime'], 'freshness' => $freshness + ['description' => 'Fakten-Aktualität je Typ (getrennt von der Quellen-Aktualität)'],
            'extract' => ['oneOf' => [$html, $pdf]],
        ], ['type', 'naturalKey', 'fields']);
        $prefer = $obj(['match' => ['type' => 'string', 'pattern' => '^[a-z0-9._~/-]{1,60}$', 'description' => 'Textbaustein (kleingeschrieben) in Pfad oder Linktext'], 'weight' => ['type' => 'integer', 'minimum' => -10, 'maximum' => 10]], ['match', 'weight']);
        $tok = ['type' => 'string', 'pattern' => '^[a-z0-9._~/-]{1,60}$'];
        $val = ['type' => 'string', 'pattern' => '^[A-Za-z0-9_-]{1,24}$'];
        $ladder = static fn(array $allowed, string $desc) => ['type' => 'array', 'minItems' => 1, 'maxItems' => 8, 'items' => ['oneOf' => [['type' => 'string', 'enum' => $allowed], ['type' => 'array', 'minItems' => 1, 'maxItems' => 5, 'items' => ['type' => 'string', 'enum' => $allowed]]]], 'description' => $desc];
        $classify = $obj(['docType' => ['type' => 'object', 'maxProperties' => 20, 'propertyNames' => $tok, 'additionalProperties' => $val, 'description' => 'Textbaustein → Dokumenttyp'],
            'class' => ['type' => 'object', 'maxProperties' => 20, 'propertyNames' => $tok, 'additionalProperties' => $val, 'description' => 'Textbaustein → Klasse (z. B. Rennklasse)'], 'season' => ['type' => 'boolean', 'description' => 'Saison = das EINZIGE Jahr 19xx/20xx in den Quellen aus from (Upload-Ordner /uploads/JJJJ/MM/ zählen nie; mehrere verschiedene Jahre ⇒ Saison unbekannt, nie geraten)'],
            'from' => $ladder(CatalogSchema::CLASSIFY_SOURCES, 'Rangfolge der Quellen für Typ und Klasse (höchster Rang zuerst; verschachtelte Liste = gleicher Rang): die erste Gruppe mit Treffer entscheidet, niedrigere bestätigen oder werden verworfen; Konflikt nur bei verschiedenen Werten im GLEICHEN Rang'),
            'seasonFrom' => $ladder(CatalogSchema::SEASON_SOURCES, 'Rangfolge der Quellen nur für die Saison (Standard: from). parent = belegtes Eltern-Dokument (classify.inherit), textPattern = gezieltes Textmuster (seasonTextPattern), text = Fließtext (Jahre nach Kontext). Vorschlag: url, title, heading, caption, parent, textPattern, text'),
            'urlRules' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 30, 'items' => $obj(['path' => ['type' => 'string', 'pattern' => '^/[A-Za-z0-9._~/%-]{0,99}$'], 'match' => ['type' => 'string', 'enum' => CatalogSchema::URL_RULE_MATCH, 'default' => 'exact'], 'docType' => $val, 'class' => $val, 'season' => ['type' => 'integer', 'minimum' => 1900, 'maximum' => 2100]], ['path']), 'description' => 'Explizite Adressregeln mit höchstem Rang (vor allen Textbausteinen): exact vor prefix, längerer Präfix zuerst; mindestens eines von docType, class, season'],
            'docTypePriority' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 20, 'uniqueItems' => true, 'items' => $val, 'description' => 'Deterministische Rangfolge der Dokumenttypen (Werte aus classify.docType, höchste Priorität zuerst), wenn im gleichen Rang mehrere Typen passen; ohne Eintrag ⇒ Konflikt statt Raten'],
            'seasonTextPattern' => ['type' => 'string', 'maxLength' => 80, 'description' => 'gezieltes Textmuster (Gruppe 1 = Jahr) für die Quelle textPattern, z. B. „saison (20\\d{2})“'],
            'textContext' => $obj(['window' => ['type' => 'integer', 'minimum' => 10, 'maximum' => 80, 'default' => 30], 'historical' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 12, 'items' => ['type' => 'string', 'minLength' => 3, 'maxLength' => 30]], 'publication' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 12, 'items' => ['type' => 'string', 'minLength' => 3, 'maxLength' => 30]], 'validity' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 12, 'items' => ['type' => 'string', 'minLength' => 3, 'maxLength' => 30]]]) + ['description' => 'Kontext von Jahreszahlen in Textquellen: steht eines der Schlüsselwörter im Fenster (Zeichen) vor dem Jahr, ist es historisch/Veröffentlichung/Gültigkeit und nie Saison (im Report als ignorierter Kandidat mit Begründung)'],
            'multiClass' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9_-]{1,24}$', 'description' => 'Klassenwert für Dokumente, in denen mehrere verschiedene Klassen vorkommen (klassenübergreifend); sonst wird keine Klasse geraten'],
            'seasonPattern' => ['type' => 'string', 'maxLength' => 80, 'description' => 'regulärer Ausdruck auf den Adresspfad mit Gruppe 1 = Jahr, wenn die Adresse die Saison ausdrücklich kodiert (Rang vor allen anderen Saisonquellen; Fließtextjahre heben ihn nie auf)'],
            'shortYears' => $obj(['century' => ['type' => 'integer', 'enum' => [1900, 2000]], 'min' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 99], 'max' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 99]], ['century', 'min', 'max']) + ['description' => 'zweistellige Jahre in Datumsangaben (tt.mm.jj): nur mit season=true; Jahrhundert fest, zulässiger Bereich min–max (Spanne ≤ 20 Jahre), Werte außerhalb werden verworfen und im Report ausgewiesen. Gilt nur für Text-Quellen (title, heading, caption, text), nie für Adressen'],
            'inherit' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 3, 'items' => ['type' => 'string', 'enum' => CatalogSchema::CLASSIFY_FIELDS], 'description' => 'Felder, die ein Dokument von seinem eindeutig verknüpften Eltern-Dokument (parentUrl, im selben Lauf) übernimmt, wenn es sie selbst nicht belegt; abweichende Werte bleiben und werden als Konflikt gekennzeichnet'],
            'requirements' => ['type' => 'object', 'minProperties' => 1, 'maxProperties' => 20, 'propertyNames' => $tok, 'additionalProperties' => $obj([
                'require' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => CatalogSchema::CLASSIFY_FIELDS], 'description' => 'Pflichtfelder für diesen Dokumenttyp (Standard: alle konfigurierten ohne notApplicable)'],
                'notApplicable' => ['type' => 'object', 'propertyNames' => ['enum' => CatalogSchema::CLASSIFY_FIELDS], 'additionalProperties' => ['type' => 'string', 'minLength' => 8, 'maxLength' => 160], 'description' => 'Feld → Begründung, warum es für diesen Dokumenttyp nicht anwendbar ist'],
                'seasonMode' => ['type' => 'string', 'enum' => CatalogSchema::SEASON_MODES, 'default' => 'required', 'description' => 'required = Saison Pflicht; not_applicable = keine Saison (Begründung nötig); cross_season = saisonübergreifend gültig; unknown_validity = Gültigkeit unbekannt (nie als PASS gewertet, Gate documents_validity_known bleibt unknown)'],
            ]) + ['description' => 'Schlüssel = Dokumenttyp aus classify.docType'], 'description' => 'Klassifizierungsanforderungen je Dokumenttyp; nicht anwendbare Felder brauchen eine nachvollziehbare Begründung']]);
        $pathT = ['type' => 'string', 'pattern' => '^/[A-Za-z0-9._~/-]{0,99}$'];
        $linkPolicy = $obj([
            'enabled' => ['type' => 'boolean', 'default' => false], 'hosts' => ['type' => 'array', 'maxItems' => 20, 'items' => ['type' => 'string']], 'paths' => ['type' => 'array', 'maxItems' => 10, 'items' => $pathT, 'description' => 'Pfadanfänge; leer = alle'],
            'types' => ['type' => 'array', 'minItems' => 1, 'items' => ['type' => 'string', 'enum' => CatalogSchema::LINK_TYPES], 'default' => ['html', 'json', 'text']], 'maxLinks' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 5, 'default' => 2],
            'maxBytes' => ['type' => 'integer', 'minimum' => 50000, 'maximum' => 2000000, 'default' => 1000000], 'exactPaths' => ['type' => 'array', 'maxItems' => 20, 'items' => $pathT], 'exclude' => ['type' => 'array', 'maxItems' => 20, 'items' => $pathT],
            'excludePatterns' => ['type' => 'array', 'maxItems' => 20, 'items' => $tok, 'description' => 'Textbausteine in Pfad (Server und Agent) oder Linktext (Agent); ausgeschlossene Links zählen nie auf maxLinks/maxRequests'],
            'prefer' => ['type' => 'array', 'maxItems' => 20, 'items' => $prefer], 'classify' => $classify,
            'maxDepth' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 2], 'maxRequests' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100], 'maxTotalBytes' => ['type' => 'integer', 'minimum' => 100000, 'maximum' => 20000000], 'maxRunSeconds' => ['type' => 'integer', 'minimum' => 5, 'maximum' => 300],
        ]);
        $count = $obj(['min' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 1000000]], ['min']);
        $expect = $obj([
            'facts' => ['type' => 'object', 'description' => 'Schlüssel = Faktentyp aus factSchemas', 'additionalProperties' => $obj(['min' => ['type' => 'integer', 'minimum' => 0], 'max' => ['type' => 'integer', 'minimum' => 0]])],
            'documents' => $obj(['min' => ['type' => 'integer', 'minimum' => 0], 'byClass' => ['type' => 'object', 'additionalProperties' => $count], 'byDocType' => ['type' => 'object', 'additionalProperties' => $count],
                'byContentType' => ['type' => 'object', 'propertyNames' => ['enum' => CatalogSchema::LINK_TYPES], 'additionalProperties' => $count], 'bySeason' => ['type' => 'object', 'propertyNames' => ['pattern' => '^(19|20)\\d{2}$'], 'additionalProperties' => $count]]),
        ]);
        $sourceFresh = $obj(['kind' => ['type' => 'string', 'enum' => CatalogSchema::FRESHNESS_KINDS], 'basis' => ['type' => 'string', 'enum' => CatalogSchema::FRESHNESS_BASES], 'maxAgeDays' => ['type' => 'integer', 'minimum' => CatalogSchema::FRESHNESS_MAX_AGE[0], 'maximum' => CatalogSchema::FRESHNESS_MAX_AGE[1]],
            'severity' => ['type' => 'string', 'enum' => CatalogSchema::FRESHNESS_SEVERITIES], 'validityDays' => ['type' => 'integer', 'minimum' => CatalogSchema::FRESHNESS_VALIDITY[0], 'maximum' => CatalogSchema::FRESHNESS_VALIDITY[1]],
            'season' => $obj(['from' => ['type' => 'string', 'pattern' => '^(0[1-9]|1[0-2])-(0[1-9]|[12][0-9]|3[01])$']])]);
        $provenance = ['type' => 'object', 'maxProperties' => 20, 'properties' => ['url' => ['type' => 'string'], 'table' => ['type' => 'integer'], 'row' => ['type' => 'integer', 'minimum' => 1], 'page' => ['type' => 'integer', 'minimum' => 1]], 'additionalProperties' => ['type' => ['string', 'number', 'boolean']]];
        return [
            'factSchemas' => ['type' => 'array', 'maxItems' => 10, 'items' => $factSchema], 'factSchema' => $factSchema, 'field' => $field, 'extractHtmlTable' => $html, 'extractPdfTable' => $pdf, 'selector' => $select, 'columnMapping' => $column,
            'linkPolicy' => $linkPolicy, 'linkPolicyClassify' => $classify, 'linkPolicyPrefer' => ['type' => 'array', 'maxItems' => 20, 'items' => $prefer], 'expectations' => $expect,
            'sourceFreshness' => $sourceFresh + ['description' => 'Quellen-Aktualität (sources[].freshness); kind=reglements/documents/facts mit basis=validity für Reglement-Gültigkeit'], 'factFreshness' => $freshness, 'provenance' => $provenance,
        ];
    }

    /** @return array<string,mixed> Beispiele (minimal/full) je Schema; alle werden in Tests durch die echten Validatoren geprüft */
    public static function examples(): array
    {
        $min = ['type' => 'championship_standing', 'naturalKey' => ['season', 'rank'], 'fields' => [['name' => 'season', 'type' => 'integer', 'required' => true], ['name' => 'rank', 'type' => 'integer', 'required' => true]]];
        $full = [
            'type' => 'championship_standing', 'schemaVersion' => 1, 'dataClass' => 'fact', 'naturalKey' => ['season', 'class', 'rank'],
            'fields' => [['name' => 'season', 'type' => 'integer', 'required' => true], ['name' => 'class', 'type' => 'enum', 'values' => ['600'], 'required' => true], ['name' => 'rank', 'type' => 'integer', 'required' => true],
                ['name' => 'rider', 'type' => 'string', 'required' => true, 'normalize' => ['collapse_space']], ['name' => 'points', 'type' => 'decimal', 'required' => true], ['name' => 'valid_until', 'type' => 'date']],
            'validity' => ['untilField' => 'valid_until'], 'freshness' => ['maxAgeDays' => 90, 'severity' => 'warning'],
            'extract' => ['kind' => 'html.table', 'urlMatch' => '/ergebnisse_600ccm/?$', 'sourceIds' => ['gmm-results'], 'select' => ['headerHas' => ['Platz', 'Punkte']],
                'columns' => [['name' => 'rank', 'from' => ['Platz', 'Pos.']], ['name' => 'rider', 'from' => ['Fahrer', 'Name']], ['name' => 'points', 'from' => ['Punkte', 'Pkt.']]], 'constants' => ['season' => 2026, 'class' => '600'], 'locale' => 'de', 'skipRowIf' => '^(gast|guest)'],
        ];
        $pdf = ['type' => 'race_result', 'naturalKey' => ['race', 'rank'], 'fields' => [['name' => 'race', 'type' => 'integer', 'required' => true], ['name' => 'rank', 'type' => 'integer', 'required' => true], ['name' => 'rider', 'type' => 'string', 'required' => true], ['name' => 'time_ms', 'type' => 'duration']],
            'extract' => ['kind' => 'pdf.table', 'urlMatch' => '\\.pdf$', 'columns' => [['name' => 'rank', 'from' => ['Platz']], ['name' => 'rider', 'from' => ['Fahrer']], ['name' => 'time_ms', 'from' => ['Zeit']]], 'constants' => ['race' => 1], 'page' => 1, 'headerStart' => 'Platz']];
        $lpMin = ['enabled' => true, 'hosts' => ['www.example.org']];
        $lpFull = ['enabled' => true, 'hosts' => ['www.example.org'], 'paths' => ['/ergebnisse_600ccm/', '/rennbericht-', '/wp-content/uploads/'], 'types' => ['html', 'pdf'], 'maxLinks' => 5, 'maxBytes' => 500000, 'exactPaths' => ['/reglement'], 'exclude' => ['/impressum'],
            'excludePatterns' => ['125ccm', '300ccm'], 'prefer' => [['match' => '600', 'weight' => 5], ['match' => '.pdf', 'weight' => 2]],
            'classify' => ['docType' => ['rennbericht' => 'report', 'ergebnis' => 'results', 'reglement' => 'regulation'], 'class' => ['600ccm' => '600', '125ccm' => '125'], 'season' => true, 'from' => ['url', 'title', 'heading', 'caption'], 'seasonFrom' => ['url', 'title', 'heading', 'caption', 'parent', 'textPattern', 'text'], 'urlRules' => [['path' => '/reglement/', 'match' => 'exact', 'docType' => 'regulation'], ['path' => '/saison-2027/', 'match' => 'prefix', 'season' => 2027]], 'docTypePriority' => ['regulation', 'results', 'report'], 'seasonTextPattern' => 'saison (20\\d{2})', 'textContext' => ['window' => 30, 'historical' => ['rückblick', 'vorjahr', 'archiv'], 'publication' => ['veröffentlicht', 'erschienen'], 'validity' => ['gültig bis', 'gilt ab']], 'multiClass' => 'multi', 'seasonPattern' => 'saison-(20\\d{2})', 'shortYears' => ['century' => 2000, 'min' => 20, 'max' => 40], 'inherit' => ['season', 'class'], 'requirements' => ['regulation' => ['require' => ['docType'], 'notApplicable' => ['class' => 'Reglement gilt klassenübergreifend', 'season' => 'Gültigkeit nicht je Saison belegt'], 'seasonMode' => 'unknown_validity']]], 'maxDepth' => 2, 'maxRequests' => 30, 'maxTotalBytes' => 5000000, 'maxRunSeconds' => 120];
        $expMin = ['facts' => ['championship_standing' => ['min' => 1]]];
        $expFull = ['facts' => ['championship_standing' => ['min' => 36, 'max' => 36]], 'documents' => ['min' => 5, 'byClass' => ['600' => ['min' => 5]], 'byDocType' => ['report' => ['min' => 2]], 'byContentType' => ['pdf' => ['min' => 1]], 'bySeason' => ['2026' => ['min' => 5]]]];
        $fresh = ['kind' => 'reglements', 'basis' => 'validity', 'validityDays' => 365, 'severity' => 'warning'];
        $minSchema = $min + ['extract' => ['kind' => 'html.table', 'select' => ['index' => 0], 'columns' => [['name' => 'rank', 'from' => ['Platz']]], 'constants' => ['season' => 2026]]];
        $catalogMin = ['schemaVersion' => 1, 'id' => 'example.minimal-facts', 'name' => 'Minimal-Catalog mit Fakten', 'version' => '1.0.0', 'category' => 'other', 'visibility' => 'public',
            'sources' => [['id' => 'feed', 'name' => 'Feed', 'type' => 'rss', 'url' => 'https://www.example.org/feed.xml', 'trust' => 'community', 'enabled' => false, 'rules' => ['map' => new \stdClass(), 'filter' => [], 'detectLinks' => false]]],
            'processing' => [['type' => 'fetch'], ['type' => 'parse'], ['type' => 'map']], 'linkPolicy' => $lpMin + ['paths' => ['/'], 'types' => ['html'], 'maxLinks' => 2, 'maxBytes' => 500000],
            'factSchemas' => [$minSchema]];
        $catalogFull = $catalogMin;
        $catalogFull['id'] = 'example.full-facts';
        $catalogFull['name'] = 'Voll ausgebauter Catalog mit Fakten';
        $catalogFull['linkPolicy'] = $lpFull;
        $catalogFull['factSchemas'] = [$full, $pdf];
        $catalogFull['expectations'] = $expFull;
        $catalogFull['sources'][0]['freshness'] = $fresh;
        return [
            'factSchema' => ['minimal' => $min, 'full' => $full, 'pdfTable' => $pdf], 'factSchemas' => ['minimal' => [$min], 'full' => [$full, $pdf]],
            'extractHtmlTable' => ['minimal' => ['kind' => 'html.table', 'columns' => [['name' => 'rank', 'from' => ['Platz']]]], 'full' => $full['extract']],
            'extractPdfTable' => ['minimal' => ['kind' => 'pdf.table', 'columns' => [['name' => 'rank', 'from' => ['Platz']]]], 'full' => $pdf['extract']],
            'selector' => ['minimal' => ['index' => 0], 'full' => ['id' => 'championship', 'class' => 'standings', 'heading' => 'Meisterschaft', 'headerHas' => ['Platz'], 'headerHasAny' => ['Punkte', 'Summe'], 'headingAny' => ['Meisterschaft', 'Gesamtwertung'], 'minColumns' => 5]],
            'columnMapping' => ['minimal' => ['name' => 'rank'], 'full' => ['name' => 'rank', 'from' => ['Platz', 'Pos.'], 'loose' => true, 'position' => 1, 'transform' => ['trim', ['op' => 'strip_suffix', 'value' => '.']]], 'join' => ['name' => 'rider', 'join' => [2, 3], 'separator' => ' ', 'transform' => ['collapse_space']]],
            'linkPolicy' => ['minimal' => $lpMin, 'full' => $lpFull], 'linkPolicyClassify' => ['minimal' => ['season' => true], 'full' => $lpFull['classify']], 'linkPolicyPrefer' => ['minimal' => [['match' => '600', 'weight' => 3]], 'full' => $lpFull['prefer']],
            'expectations' => ['minimal' => $expMin, 'full' => $expFull], 'sourceFreshness' => ['minimal' => ['kind' => 'reglements'], 'full' => $fresh], 'factFreshness' => ['minimal' => ['maxAgeDays' => 90], 'full' => ['maxAgeDays' => 90, 'severity' => 'error']],
            'catalog' => ['minimal' => $catalogMin, 'full' => $catalogFull],
        ];
    }
}
