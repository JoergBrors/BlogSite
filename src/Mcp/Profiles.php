<?php
declare(strict_types=1);

namespace BlogSite\Mcp;

use BlogSite\Auth\{Authorization, Identity};

/**
 * Zentrale, maschinenlesbare Registry der MCP-Berechtigungsprofile (ADR-CONNECT-020). Einzige Quelle für Setup-Assistent, MCP-Verwaltung,
 * Token-Dialog, OAuth-Zustimmung und Diagnose: Scope → Anwendungsberechtigung, Profile, Werkzeuggruppen. Keine zweite Matrix pflegen.
 * Entra-App-Rollen (Anmeldung/Anwendung) und MCP-Scopes (Rechte eines Tokens) sind verschieden: ein Scope wirkt nur, wenn der Besitzer
 * zusätzlich die passende App-Rolle hat (Berechtigung → Authorization::MATRIX).
 */
final class Profiles
{
    /** Werkzeug → Gruppe (Anzeige und Sammelschalter). */
    public const THEME_OF = ['mcp_diagnose' => 'Verbindung und Diagnose', 'adapter_test' => 'Adapter-Tests', 'adapter_test_suite' => 'Adapter-Tests', 'adapter_test_status' => 'Adapter-Tests', 'adapter_test_report' => 'Adapter-Tests', 'adapter_compare' => 'Adapter-Tests', 'adapter_regression_list' => 'Adapter-Tests', 'research_list_components' => 'Recherche', 'research_get_knowledge' => 'Recherche', 'knowledge_get_item' => 'Recherche', 'knowledge_search_documents' => 'Recherche', 'catalog_capabilities' => 'Anreicherung lesen', 'adapter_list' => 'Anreicherung lesen', 'adapter_get' => 'Anreicherung lesen', 'adapter_health' => 'Anreicherung lesen', 'adapter_runtime_info' => 'Anreicherung lesen', 'engineering_start' => 'Engineering', 'engineering_status' => 'Engineering', 'engineering_list' => 'Engineering', 'engineering_adopt' => 'Engineering', 'engineering_dispatch' => 'Engineering', 'engineering_overview' => 'Engineering', 'engineering_evidence' => 'Engineering', 'source_probe' => 'Engineering', 'source_probe_result' => 'Engineering', 'draft_save' => 'Engineering', 'draft_get' => 'Engineering', 'draft_list' => 'Engineering', 'draft_validate' => 'Engineering', 'draft_diff' => 'Engineering', 'draft_submit' => 'Engineering', 'engineering_resume' => 'Engineering', 'engineering_cancel' => 'Engineering', 'quality_report_get' => 'Engineering', 'knowledge_get_document' => 'Recherche', 'catalog_get_enrichments' => 'Recherche', 'catalog_list_documents' => 'Recherche', 'catalog_get_document' => 'Recherche', 'catalog_search_documents' => 'Recherche', 'catalog_get_facts' => 'Recherche', 'catalog_search_facts' => 'Recherche', 'catalog_get_delta' => 'Recherche', 'catalog_get_statistics' => 'Recherche', 'research_request_run' => 'Recherche', 'catalog_validate' => 'Catalog-Verwaltung (Admin)', 'catalog_diff' => 'Catalog-Verwaltung (Admin)', 'catalog_update' => 'Catalog-Verwaltung (Admin)', 'catalog_rollback' => 'Catalog-Verwaltung (Admin)', 'catalog_lookup' => 'Catalog-Verwaltung (Admin)', 'catalog_search' => 'Catalog-Verwaltung (Admin)', 'enrichment_validate' => 'Catalog-Verwaltung (Admin)', 'enrichment_rule_propose' => 'Engineering', 'enrichment_plan_read' => 'Catalog-Verwaltung (Admin)', 'enrichment_run_propose' => 'Engineering', 'enrichment_update_profile' => 'Catalog-Verwaltung (Admin)', 'enrichment_test' => 'Catalog-Verwaltung (Admin)', 'enrichment_status' => 'Catalog-Verwaltung (Admin)', 'enrichment_plan' => 'Catalog-Verwaltung (Admin)', 'enrichment_request_run' => 'Catalog-Verwaltung (Admin)', 'enrichment_run_status' => 'Catalog-Verwaltung (Admin)', 'enrichment_run_report' => 'Catalog-Verwaltung (Admin)', 'enrichment_cancel' => 'Catalog-Verwaltung (Admin)', 'research_admin_list_articles' => 'Recherche-Verwaltung (Admin)', 'research_admin_get_article' => 'Recherche-Verwaltung (Admin)', 'research_admin_get_component' => 'Recherche-Verwaltung (Admin)', 'research_admin_update_component' => 'Recherche-Verwaltung (Admin)', 'enrichment_list_profiles' => 'Anreicherung lesen', 'enrichment_get_profile' => 'Anreicherung lesen', 'catalog_list' => 'Anreicherung lesen', 'catalog_get' => 'Anreicherung lesen', 'enrichment_propose_profile' => 'Anreicherung vorschlagen', 'catalog_propose_change' => 'Anreicherung vorschlagen', 'article_search' => 'Artikel lesen', 'article_get_public' => 'Artikel lesen', 'article_get_content' => 'Artikel lesen', 'article_get_outline' => 'Artikel lesen', 'article_get_section' => 'Artikel lesen', 'article_get_sources' => 'Artikel lesen', 'article_get_media' => 'Artikel lesen', 'article_get_version' => 'Artikel lesen', 'article_list_topics' => 'Artikel lesen', 'article_list_categories' => 'Artikel lesen',

    'article_create_draft' => 'Entwürfe und Überarbeitung', 'article_request_revision' => 'Entwürfe und Überarbeitung', 'article_request_review' => 'Review (Prüfhinweise)',

    'job_get_status' => 'Aufträge verfolgen', 'job_get_result' => 'Aufträge verfolgen', 'job_cancel' => 'Aufträge verfolgen',

    'media_upload' => 'Bilder', 'media_upload_file' => 'Bilder', 'media_probe_file' => 'Bilder', 'media_select' => 'Bilder', 'media_probe_widget' => 'Bilder', 'media_upload_widget' => 'Bilder', 'media_list' => 'Bilder', 'article_set_cover_image' => 'Bilder', 'article_attach_media' => 'Bilder'];

    /** Beschreibung je Werkzeuggruppe. */
    public const THEMES = ['Verbindung und Diagnose' => 'Lesende Diagnose des eigenen Zugangs (effektive Rechte, fehlende Berechtigungen, freigegebene Werkzeuge). Gibt nie Tokens oder Angaben zu anderen Clients aus.', 'Anreicherung lesen' => 'Zentrale Anreicherungsprofile und öffentliche Catalogs lesen (nur Konfiguration und öffentliche Daten, nie private Catalogs).', 'Anreicherung vorschlagen' => 'Änderungen an Profilen oder Catalogs vorschlagen. Ein Vorschlag ändert nichts, bis ein Mensch ihn auf der Seite Anreicherung übernimmt. Standardmäßig ausgeschaltet.', 'Catalog-Verwaltung (Admin)' => 'Nur für Administratoren mit persönlichem Token und Scope catalog:admin: prüfen, vergleichen, speichern, zurückrollen, testen. Zentrale Profile bleiben über MCP unveränderlich; Änderungen aktivieren nie etwas. Standardmäßig ausgeschaltet.', 'Adapter-Tests' => 'Nur für Administratoren mit persönlichem Token und Scope adapter:test: deklarative Fixture-Suites am Agent starten und Ergebnisse lesen. Lokal, ohne Netz, Provider und KI; keine Live-Tests, ändert nichts. Standardmäßig ausgeschaltet.', 'Engineering' => 'Nur für Administratoren mit Scope engineering:propose (persönliches Token oder ein einzeln dafür freigegebener OAuth-Client): Quellen prüfen lassen, Catalog-Entwürfe speichern, prüfen, vergleichen und zur Freigabe einreichen. Schreibt nur Entwürfe, aktiviert nie etwas; die Freigabe erfolgt im Cockpit. Standardmäßig ausgeschaltet.', 'Recherche-Verwaltung (Admin)' => 'Nur für Administratoren mit persönlichem Token und Scope catalog:admin: veröffentlichte KI-Recherche-Artikel vollständig lesen (mit Hinweis auf abgeschnittenen Text) und die Recherche-Einstellungen einer Komponente lesen und ändern (neue Version, Budget höchstens 10 EUR). Artikeltext wird hier nie geschrieben; Texte und Überarbeitungen laufen über die Entwurfswerkzeuge und werden von Menschen freigegeben. Standardmäßig ausgeschaltet.', 'Recherche' => 'Recherche-Komponenten auflisten, gespeichertes Wissen lesen und Läufe anstoßen; Ergebnisse prüft ein Mensch.', 'Artikel lesen' => 'Nur veröffentlichte Artikel, nur lesend.', 'Bilder' => 'Bilder hochladen (JPEG, PNG, WebP, max. 2 MB; öffentlich freigegeben) und Artikeln als Titelbild oder Textbild vorschlagen. Ein Mensch übernimmt sie bei der Freigabe oder im Editor; es wird nie automatisch veröffentlicht. Standardmäßig ausgeschaltet.', 'Entwürfe und Überarbeitung' => 'Beauftragt Entwürfe oder Überarbeitungen; das Ergebnis liegt verschlüsselt zur menschlichen Prüfung bereit. Veröffentlichte Artikel bleiben unverändert.', 'Review (Prüfhinweise)' => 'Beauftragt eine inhaltliche Prüfung (Fakten, Stil, Aufbau, Quellen); das Ergebnis sind Hinweise für Menschen.', 'Aufträge verfolgen' => 'Status, Ergebnis-Hinweis und Abbruch eigener Aufträge.'];

    /** Scope → verständliche Beschreibung für Zustimmung und Einrichtung: [Titel, was der Client damit kann, Grenze]. */
    public const SCOPE_PLAIN = [
        'articles:read' => ['Lesen', 'Veröffentlichte Artikel und freigegebenes Wissen lesen und durchsuchen.', 'Ändert nichts.'],
        'drafts:write' => ['Entwürfe beauftragen', 'Entwurfsaufträge anlegen und Überarbeitungen anfordern. Eingaben gelten als öffentlich.', 'Veröffentlicht nie; ein Mensch prüft jeden Entwurf.'],
        'engineering:propose' => ['Catalog-Entwürfe erstellen', 'Catalog-Entwürfe erstellen, testen lassen und zur Freigabe einreichen.', 'Aktiviert nie; die Freigabe erfolgt durch einen Administrator im Cockpit.'],
        'catalog:admin' => ['Catalogs verwalten', 'Catalogs und Anreicherung verwalten.', 'Nur mit persönlichem Token, nie über OAuth.'],
        'catalog:review' => ['Catalogs prüfen', 'Catalogs und Anreicherungsregeln lesend prüfen: validieren, vergleichen, Kennungen und Inhalte nachschlagen, Monitoring ansehen.', 'Ändert nichts und ruft nichts ab. Nur für einzeln freigegebene Clients.'],
        'adapter:test' => ['Adapter testen', 'Deklarative Adapter-Testsuiten am Agent starten und Ergebnisse lesen.', 'Lokal, ohne Netz, Provider und KI; keine Live-Tests. Nur mit persönlichem Token, nie über OAuth.'],
        'enrichment:propose' => ['Regeländerungen beantragen', 'Änderungen an einzelnen Anreicherungsregeln vorschlagen: optimieren, aktivieren, deaktivieren oder zurücksetzen.', 'Aktiviert nie selbst: jede Änderung wird ein Antrag, den ein Administrator im Cockpit prüft und freigibt. Nur für einzeln freigegebene Clients.'],
    ];

    /** Name des Profils, dessen Scopes genau den übergebenen entsprechen (für die Anzeige), sonst null. @param list<string> $scopes */
    public static function labelForScopes(array $scopes): ?string
    {
        sort($scopes);
        foreach (self::all() as $id => $p) {
            $have = $p['scopes'];
            sort($have);
            if ($have !== [] && $have === $scopes) {
                return (string) $p['label'];
            }
        }
        return null;
    }

    /** Scope → Anwendungsberechtigung, die der Besitzer zusätzlich haben muss. */
    public const SCOPE_PERMISSION = ['articles:read' => 'personal.area', 'drafts:write' => 'draft.create', 'catalog:admin' => 'workload.manage', 'engineering:propose' => 'workload.manage', 'catalog:review' => 'workload.manage', 'enrichment:propose' => 'workload.manage', 'adapter:test' => 'workload.manage'];

    /** Scopes mit erhöhten Rechten: kurze Laufzeit, Standard aus. */
    public const PRIVILEGED = ['catalog:admin', 'adapter:test', 'engineering:propose', 'catalog:review', 'enrichment:propose'];

    /** Scopes, die über OAuth nie vergeben werden (nur persönliche Tokens). */
    public const PERSONAL_ONLY = ['catalog:admin', 'adapter:test'];

    /** Scopes, die über OAuth nur für ausdrücklich freigegebene Clients vergeben werden. */
    public const CLIENT_APPROVED = ['engineering:propose', 'catalog:review', 'enrichment:propose'];

    /** Administrative Teil-Scopes für OAuth: je Client einzeln freigegeben (mcp_clients.admin_scopes), nie pauschal. */
    public const ADMIN_CLIENT_SCOPES = ['catalog:review', 'enrichment:propose'];

    /** Ein persönliches Administrator-Token (catalog:admin) deckt die feineren Scopes ab; umgekehrt nie. */
    public const SCOPE_IMPLIES = ['catalog:admin' => ['catalog:review', 'enrichment:propose'], 'engineering:propose' => ['enrichment:propose']];

    /** Lesende Adapter-Werkzeuge sind zusätzlich mit dem Engineering-Scope nutzbar (Selbstauskunft der Runtimes, keine Ausführung); alle anderen catalog:review-Werkzeuge bleiben davon unberührt. */
    public const TOOL_ALT_SCOPES = ['adapter_list' => ['engineering:propose'], 'adapter_get' => ['engineering:propose'], 'adapter_health' => ['engineering:propose'], 'adapter_runtime_info' => ['engineering:propose']];

    /** Darf ein Token mit diesen (bereits erweiterten) Scopes das Werkzeug nutzen? Scope des Werkzeugs oder ein ausdrücklich zugelassener Alternativ-Scope. @param list<string> $scopes */
    public static function toolAllowed(string $tool, string $toolScope, array $scopes): bool
    {
        if ($toolScope === '*') {
            return $scopes !== [];
        }
        return in_array($toolScope, $scopes, true) || array_intersect(self::TOOL_ALT_SCOPES[$tool] ?? [], $scopes) !== [];
    }

    private const ENGINEERING_GROUPS = ['Verbindung und Diagnose', 'Engineering', 'Anreicherung lesen', 'Artikel lesen', 'Recherche'];

    /**
     * Profile. auth: erlaubte Authentifizierungsarten; clientApproval: Scopes, die zusätzlich eine Freigabe je OAuth-Client brauchen;
     * runtime: Voraussetzungen am Agent (Befehlsart/Fähigkeit); setup: im Assistenten wählbar.
     * @return array<string,array<string,mixed>>
     */
    public static function all(): array
    {
        return [
            'off' => ['label' => 'MCP deaktiviert', 'description' => 'Der MCP-Endpunkt nimmt keine Anfragen mit Zugang an. Es werden keine Werkzeuge freigegeben.', 'scopes' => [], 'groups' => [], 'auth' => [], 'clientApproval' => [], 'runtime' => [], 'restrictions' => ['Keine Tokens, keine OAuth-Clients'], 'setup' => true, 'privileged' => false, 'order' => 0],
            'public' => ['label' => 'Öffentlicher Lesezugriff', 'description' => 'Nur der öffentliche, anonyme MCP-Endpunkt mit veröffentlichten Inhalten. Kein Zugang, keine Tokens.', 'scopes' => [], 'groups' => [], 'auth' => [], 'clientApproval' => [], 'runtime' => [], 'restrictions' => ['Nur veröffentlichte Inhalte, nur lesend', 'Allowlist der öffentlichen Schnittstelle bleibt unverändert'], 'setup' => true, 'privileged' => false, 'order' => 1, 'publicMcp' => true],
            'research_reader' => ['label' => 'Research Reader', 'setupLabel' => 'Authentifizierte Recherche', 'description' => 'Veröffentlichte Artikel und freigegebenes Wissen lesen.', 'scopes' => ['articles:read'], 'groups' => ['Verbindung und Diagnose', 'Artikel lesen', 'Recherche', 'Anreicherung lesen', 'Aufträge verfolgen'], 'auth' => ['oauth', 'personal'], 'clientApproval' => [], 'runtime' => [], 'restrictions' => ['Nur lesend'], 'setup' => true, 'privileged' => false, 'order' => 2],
            'research_author' => ['label' => 'Research Author', 'setupLabel' => 'Redaktionelle KI-Unterstützung', 'description' => 'Zusätzlich Entwürfe und Überarbeitungen beauftragen; ein Mensch prüft und veröffentlicht.', 'scopes' => ['articles:read', 'drafts:write'], 'groups' => ['Verbindung und Diagnose', 'Artikel lesen', 'Recherche', 'Anreicherung lesen', 'Aufträge verfolgen', 'Entwürfe und Überarbeitung', 'Review (Prüfhinweise)', 'Bilder'], 'auth' => ['oauth', 'personal'], 'clientApproval' => [], 'runtime' => ['Verarbeitungsgruppe mit Komponente für MCP-Aufträge'], 'restrictions' => ['Veröffentlicht nie automatisch', 'Eingaben sind öffentlich freigegeben'], 'setup' => true, 'privileged' => false, 'order' => 3],
            'catalog_engineer' => ['label' => 'Autonomous Catalog Engineer', 'setupLabel' => 'Autonomous Catalog Engineering', 'description' => 'Catalogs analysieren, Quellen prüfen lassen, Entwürfe erstellen, testen und zur Freigabe einreichen. Aktiviert nie; die Freigabe erfolgt im Cockpit.', 'scopes' => ['articles:read', 'engineering:propose'], 'groups' => self::ENGINEERING_GROUPS, 'auth' => ['personal', 'oauth'], 'clientApproval' => ['engineering:propose'], 'runtime' => ['Agent mit Befehl engineering.run und catalog.probe', 'Knowledge Store und mindestens ein aktiver Catalog'], 'restrictions' => ['Nur Entwürfe, keine Aktivierung', 'Rolle mit Berechtigung workload.manage', 'Persönliches Token: höchstens 7 Tage; OAuth nur für einzeln freigegebene Clients mit kurzer Zugriffsdauer'], 'setup' => true, 'privileged' => true, 'order' => 4],
            'research_engineer' => ['label' => 'Autonomous Research Engineer', 'description' => 'Wie Catalog Engineer, zusätzlich Entwurfsaufträge.', 'scopes' => ['articles:read', 'drafts:write', 'engineering:propose'], 'groups' => ['Entwürfe und Überarbeitung', 'Review (Prüfhinweise)', 'Bilder', ...self::ENGINEERING_GROUPS, 'Aufträge verfolgen'], 'auth' => ['personal', 'oauth'], 'clientApproval' => ['engineering:propose'], 'runtime' => ['Agent mit Befehl engineering.run und catalog.probe', 'Verarbeitungsgruppe mit Komponente für MCP-Aufträge'], 'restrictions' => ['Nur Entwürfe, keine Aktivierung', 'Rolle mit Berechtigung workload.manage und draft.create'], 'setup' => false, 'privileged' => true, 'order' => 5],
            'catalog_admin' => ['label' => 'Catalog Administrator', 'setupLabel' => 'Erweiterte Catalog-Administration', 'description' => 'Catalogs und Anreicherung verwalten (prüfen, speichern, zurückrollen, testen). Nur persönliche Tokens, nie über OAuth.', 'scopes' => ['articles:read', 'catalog:admin'], 'groups' => ['Verbindung und Diagnose', 'Catalog-Verwaltung (Admin)', 'Recherche-Verwaltung (Admin)', 'Anreicherung lesen', 'Artikel lesen', 'Recherche'], 'auth' => ['personal'], 'clientApproval' => [], 'runtime' => [], 'restrictions' => ['Nie über OAuth (auch nicht für ChatGPT)', 'Token höchstens 7 Tage', 'Rolle mit Berechtigung workload.manage'], 'setup' => true, 'privileged' => true, 'order' => 6],
            'adapter_engineer' => ['label' => 'Adapter Test Engineer', 'setupLabel' => 'Adapter-Tests (Fixtures)', 'description' => 'Wie Catalog Engineer, zusätzlich Adapter-Testsuiten am Agent starten und Ergebnisse lesen (lokal, ohne Netz, Provider und KI; keine Live-Tests). Nur persönliche Tokens, nie über OAuth.', 'scopes' => ['articles:read', 'engineering:propose', 'adapter:test'], 'groups' => [...self::ENGINEERING_GROUPS, 'Adapter-Tests'], 'auth' => ['personal'], 'clientApproval' => [], 'runtime' => ['Agent mit Befehl adapter.test (aktueller Agent-Stand)'], 'restrictions' => ['Nie über OAuth', 'Token höchstens 7 Tage', 'Rolle mit Berechtigung workload.manage', 'Nur Fixtures, keine Live-Tests, keine Aktivierung'], 'setup' => true, 'privileged' => true, 'order' => 7],
        ];
    }

    /** @return array<string,mixed>|null */
    public static function get(string $id): ?array
    {
        return self::all()[$id] ?? null;
    }

    /** Anwendungsberechtigung eines Scopes. */
    public static function permissionFor(string $scope): string
    {
        return self::SCOPE_PERMISSION[$scope] ?? 'admin'; // unbekannt: nur Administrator (Deny by Default)
    }

    public static function identityMay(Identity $id, string $scope): bool
    {
        return in_array($scope, array_keys(self::SCOPE_PERMISSION), true) && $id->can(self::permissionFor($scope));
    }

    /** Scopes, die dieser Benutzer in einem persönlichen Token erhalten darf. @return list<string> */
    public static function personalScopes(Identity $id): array
    {
        return array_values(array_filter(array_keys(Tokens::SCOPES), static fn(string $s) => self::identityMay($id, $s)));
    }

    /** Je Scope die App-Rollen, von denen mindestens eine der Besitzer haben muss. @param array<string,mixed> $profile @return array<string,list<string>> */
    public static function rolesByScope(array $profile): array
    {
        $out = [];
        foreach ($profile['scopes'] as $sc) {
            $out[$sc] = Authorization::rolesFor(self::permissionFor($sc));
        }
        return $out;
    }

    /** Werkzeuge eines Profils: Gruppe passt und Scope des Werkzeugs ist im Profil. @return list<string> */
    public static function toolsOf(string $profileId): array
    {
        $p = self::get($profileId);
        if ($p === null) {
            return [];
        }
        $out = [];
        foreach (McpServer::catalog() as $name => $def) {
            if (self::toolAllowed($name, $def[2], self::effectiveScopes($p['scopes'])) && in_array(self::THEME_OF[$name] ?? '', $p['groups'], true)) {
                $out[] = $name;
            }
        }
        return $out;
    }

    /** Scopes samt der durch SCOPE_IMPLIES eingeschlossenen feineren Scopes. @param list<string> $scopes @return list<string> */
    public static function effectiveScopes(array $scopes): array
    {
        $out = $scopes;
        foreach (self::SCOPE_IMPLIES as $broad => $fine) {
            if (in_array($broad, $scopes, true)) {
                $out = array_merge($out, $fine);
            }
        }
        return array_values(array_unique($out));
    }

    /** Werkzeuge einer Gruppe. @return list<string> */
    public static function toolsInGroup(string $group): array
    {
        return array_values(array_filter(array_keys(McpServer::catalog()), static fn(string $n) => (self::THEME_OF[$n] ?? 'Sonstige') === $group));
    }

    /** @return list<string> */
    public static function groups(): array
    {
        return array_keys(self::THEMES);
    }

    /** Profil, dessen Scopes genau diese Menge sind (für Anzeige), sonst null. @param list<string> $scopes */
    public static function matching(array $scopes): ?string
    {
        sort($scopes);
        foreach (self::all() as $id => $p) {
            $s = $p['scopes'];
            sort($s);
            if ($s !== [] && $s === $scopes) {
                return $id;
            }
        }
        return null;
    }
}
