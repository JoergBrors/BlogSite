<?php

declare(strict_types=1);

namespace BlogSite\Catalog;

/**
 * Maschinenlesbares Capability-Verzeichnis (ADR-CATALOG-030). Rein lesend; alle Werte werden aus den
 * Schema-Konstanten abgeleitet (keine zweite Wahrheit). Unterscheidet implementiert / teilweise / geplant.
 */
final class CatalogCapabilities
{
    public const VERSION = 1;
    public const DETAILS = ['summary', 'standard', 'full'];

    /** @param list<string> $mcpTools Namen der registrierten MCP-Werkzeuge */
    public static function build(array $mcpTools, string $detail = 'standard', string $section = ''): array
    {
        if ($section === 'structured_data') {
            return ['capabilityVersion' => self::VERSION, 'detail' => 'full', 'structuredData' => StructuredDataSchemas::build()];
        }
        $detail = in_array($detail, self::DETAILS, true) ? $detail : 'standard';
        $runtime = CatalogSchema::RUNTIME_SOURCE_TYPES;
        $out = [
            'capabilityVersion' => self::VERSION,
            'detail' => $detail,
            'note' => 'Nur hier als „supported“ gelistete Konfigurationen dürfen erzeugt werden. „planned“ und „schemaOnly“ werden abgelehnt oder sind ohne Wirkung.',
            'sourceTypes' => [
                'supported' => $runtime,
                'schemaOnly' => array_values(array_diff(CatalogSchema::SOURCE_TYPES, $runtime)),
                'csvDelimiters' => CatalogSchema::CSV_DELIMITERS,
                'importFormats' => array_keys(CatalogImport::FORMATS),
            ],
            // Quellenspezifische Aktualität: Feld `freshness` je Quelle (draft_save/draft_validate, verlustfrei gespeichert und an die Agent-Runtime übergeben).
            'freshness' => [
                'supported' => true,
                'field' => 'sources[].freshness',
                'note' => 'Optional. Ohne Angabe gilt unverändert: Bezug published_at, 30 Tage, Schweregrad error. verified_at/fetched_at gelten nie als inhaltliche Aktualisierung (nur basis=verified, ausdrücklich). Kritische Sicherheits- und Laufzeitbefunde bleiben blockierend; Warnungen blockieren nicht, brauchen aber eine begründete Administratorentscheidung.',
                'schema' => [
                    'type' => 'object', 'additionalProperties' => false,
                    'properties' => [
                        'kind' => ['type' => 'string', 'enum' => CatalogSchema::FRESHNESS_KINDS, 'default' => 'news', 'defaultMaxAgeDays' => ['news' => 30, 'historical' => null, 'events' => 365, 'reglements' => 730]],
                        'basis' => ['type' => 'string', 'enum' => CatalogSchema::FRESHNESS_BASES, 'default' => 'published', 'meaning' => ['published' => 'published_at', 'updated' => 'updated_at, sonst published_at', 'verified' => 'letzte erfolgreiche Quellenprüfung (keine inhaltliche Aktualisierung)', 'season' => 'neuester Eintrag seit Saisonbeginn (season.from)', 'validity' => 'effective_at, optional validityDays', 'none' => 'keine Altersgrenze (historisch)']],
                        'maxAgeDays' => ['type' => 'integer', 'minimum' => CatalogSchema::FRESHNESS_MAX_AGE[0], 'maximum' => CatalogSchema::FRESHNESS_MAX_AGE[1]],
                        'severity' => ['type' => 'string', 'enum' => CatalogSchema::FRESHNESS_SEVERITIES, 'default' => 'error', 'meaning' => ['error' => 'Überschreitung = fail', 'warning' => 'Überschreitung = warn (nichtkritisch)', 'critical' => 'Überschreitung blockiert']],
                        'season' => ['type' => 'object', 'properties' => ['from' => ['type' => 'string', 'pattern' => '^(0[1-9]|1[0-2])-(0[1-9]|[12][0-9]|3[01])$', 'example' => '03-01']], 'requiredWith' => 'basis=season'],
                        'validityDays' => ['type' => 'integer', 'minimum' => CatalogSchema::FRESHNESS_VALIDITY[0], 'maximum' => CatalogSchema::FRESHNESS_VALIDITY[1], 'usedWith' => 'basis=validity'],
                    ],
                ],
                'dateFields' => ['published_at', 'updated_at', 'effective_at'], 'runtimeFields' => ['fetched_at', 'verified_at'],
                'verdicts' => ['pass', 'warn', 'fail', 'unknown', 'not_applicable'],
                'reportFields' => ['appliedFreshness[] (pro Quelle: kind, basis, thresholdDays, severity, configured)'],
            ],
            'mapping' => ['targets' => CatalogSchema::MAP_TARGETS, 'filterOperators' => CatalogSchema::FILTER_OPS, 'trust' => CatalogSchema::TRUST],
            'identifiers' => ['types' => array_keys(CatalogSchema::KEY_PATTERNS), 'enrichmentTypes' => CatalogSchemaV2::IDENT_TYPES],
            'enrichment' => [
                'ruleTypes' => CatalogSchemaV2::RULE_TYPES,
                'lookupStrategies' => CatalogSchemaV2::LOOKUP_STRATEGIES,
                'paginationModes' => CatalogSchemaV2::PAGINATION_MODES,
                'limits' => ['maxRules' => CatalogSchemaV2::MAX_RULES, 'paginationMaxPages' => CatalogSchemaV2::PAGINATION_MAX_PAGES, 'paginationMaxResults' => CatalogSchemaV2::PAGINATION_MAX_RESULTS, 'defaultRetentionDays' => CatalogSchema::DEFAULT_RETENTION],
            ],
            'deepLinks' => ['linkTypes' => CatalogSchema::LINK_TYPES, 'contentTypes' => array_values(array_unique(array_merge(...array_values(CatalogSchema::LINK_CONTENT_TYPES)))), 'enrichmentContentTypes' => CatalogSchemaV2::CONTENT_TYPES, 'extractFlags' => CatalogSchemaV2::EXTRACT_FLAGS, 'mcpRead' => ['knowledge_search_documents', 'knowledge_get_document']],
            'inputFields' => CatalogSchemaV2::INPUT_FIELDS,
            'conditions' => CatalogSchemaV2::WHEN_OPS,
            'pipelineSteps' => CatalogSchema::STEPS,
            'planned' => ['source html/opml als laufende Quelle', 'Masterprofile legal-research, research-papers', 'Engineering-Workflow (ADR-CATALOG-030, Entwurf)'],
            'knownGaps' => [
                'Kennungslisten pro Datensatz werden bei 50 gekürzt und als unvollständig gekennzeichnet',
                'legacy_lookup: 50-Schlüssel-Grenze nicht gekennzeichnet',
                'Keine automatische Aktivierung: Aktivieren erfordert immer einen Administrator',
            ],
            'security' => ['activation' => 'admin_only', 'externalFetch' => 'agent_only', 'privateData' => 'never_central', 'sourcesAreData' => true],
        ];
        if ($detail !== 'summary') {
            $out['mcpTools'] = array_values($mcpTools);
            $out['agentFunctions'] = ['catalog.fetch', 'catalog.lookup', 'catalog.enrich', 'catalog.probe', 'research.run'];
            $out['tests'] = ['enrichment_test', 'catalog_validate', 'enrichment_validate', 'catalog_diff'];
        }
        if ($detail === 'full') {
            $out['structuredData'] = StructuredDataSchemas::build();
            $out['schemas'] = ['catalogSchemaVersions' => [1, 2], 'forbiddenKeysPattern' => 'Schlüssel mit secret/password/credential/api key/token/script/exec/eval werden abgelehnt'];
        }
        return $out;
    }

    /** Prüft, ob ein Wert laut Verzeichnis unterstützt ist (für Entwurfsprüfung). */
    public static function supportsSourceType(string $type): bool
    {
        return in_array($type, CatalogSchema::RUNTIME_SOURCE_TYPES, true);
    }
}
