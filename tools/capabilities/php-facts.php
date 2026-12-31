<?php
// Capability Discovery (PHP-Seite): liest Schema-Konstanten, MCP-Werkzeugregister, Master-Profile und Migrationen. Ausgabe: JSON auf stdout. Keine Datenbankänderung.
$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
use BlogSite\Catalog\{CatalogSchema, CatalogSchemaV2};
$tools = [];
foreach (BlogSite\Mcp\McpServer::catalog() as $name => $t) { $tools[] = ['name' => $name, 'description' => mb_substr((string) $t[0], 0, 160), 'scope' => $t[2] ?? null, 'properties' => array_keys($t[1]['properties'] ?? []), 'required' => $t[1]['required'] ?? []]; }
$profiles = [];
try { BlogSite\Env::load($root . '/config'); putenv('DB_NAME=test_replay'); $pdo = BlogSite\Db::pdo(); if ($pdo->query('SELECT DATABASE()')->fetchColumn() === 'test_replay') { foreach ((new BlogSite\Catalog\EnrichmentMaster($pdo, fn() => new DateTimeImmutable('now', new DateTimeZone('UTC'))))->profileList() as $p) { $profiles[] = ['id' => $p['id'], 'source' => $p['source'], 'type' => $p['type'] ?? null]; } } } catch (Throwable) {}
// Wirksame Validierung: minimale gültige Definition je Quelltyp wirklich durch CatalogSchema::validate schicken (nicht aus Konstanten raten)
$tpl = json_decode((string) file_get_contents($root . '/catalogs/templates/blogsite.apple-macos.catalog.json'), true);
$effective = [];
foreach (CatalogSchema::SOURCE_TYPES as $t) {
    $d = $tpl; $d['sources'] = [array_merge($tpl['sources'][0], ['type' => $t])]; unset($d['enrichment']);
    try { CatalogSchema::validate($d); $effective[$t] = 'accepted'; } catch (\Throwable $e) { $effective[$t] = 'rejected: ' . mb_substr($e->getMessage(), 0, 100); }
}
echo json_encode([
  'runtimeSourceTypes' => CatalogSchema::RUNTIME_SOURCE_TYPES, 'effectiveSourceTypes' => $effective, 'importFormats' => array_keys(BlogSite\Catalog\CatalogImport::FORMATS),
  'sourceTypes' => CatalogSchema::SOURCE_TYPES, 'linkTypes' => CatalogSchema::LINK_TYPES, 'filterOps' => CatalogSchema::FILTER_OPS, 'keyTypes' => array_keys(CatalogSchema::KEY_PATTERNS),
  'ruleTypes' => CatalogSchemaV2::RULE_TYPES, 'mcpTools' => $tools, 'masterProfiles' => $profiles,
  'migrations' => count(glob($root . '/migrations/*.sql') ?: []),
  'adminTemplates' => array_map('basename', glob($root . '/templates/*.php') ?: []),
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), "\n";
