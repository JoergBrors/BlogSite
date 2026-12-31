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
    public static function build(array $mcpTools, string $detail = 'standard'): array
    {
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
            'mapping' => ['targets' => CatalogSchema::MAP_TARGETS, 'filterOperators' => CatalogSchema::FILTER_OPS, 'trust' => CatalogSchema::TRUST],
            'identifiers' => ['types' => array_keys(CatalogSchema::KEY_PATTERNS), 'enrichmentTypes' => CatalogSchemaV2::IDENT_TYPES],
            'enrichment' => [
                'ruleTypes' => CatalogSchemaV2::RULE_TYPES,
                'lookupStrategies' => CatalogSchemaV2::LOOKUP_STRATEGIES,
                'paginationModes' => CatalogSchemaV2::PAGINATION_MODES,
                'limits' => ['maxRules' => CatalogSchemaV2::MAX_RULES, 'paginationMaxPages' => CatalogSchemaV2::PAGINATION_MAX_PAGES, 'paginationMaxResults' => CatalogSchemaV2::PAGINATION_MAX_RESULTS, 'defaultRetentionDays' => CatalogSchema::DEFAULT_RETENTION],
            ],
            'deepLinks' => ['linkTypes' => CatalogSchema::LINK_TYPES, 'contentTypes' => CatalogSchemaV2::CONTENT_TYPES, 'extractFlags' => CatalogSchemaV2::EXTRACT_FLAGS, 'mcpRead' => ['knowledge_search_documents', 'knowledge_get_document']],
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
            $out['agentFunctions'] = ['catalog.fetch', 'catalog.lookup', 'catalog.enrich', 'catalog.probe (geplant)', 'research.run'];
            $out['tests'] = ['enrichment_test', 'catalog_validate', 'enrichment_validate', 'catalog_diff'];
        }
        if ($detail === 'full') {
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
