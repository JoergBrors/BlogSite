<?php
// Capability Discovery (PHP-Seite): liest Schema-Konstanten, MCP-Werkzeugregister, Master-Profile und Migrationen. Ausgabe: JSON auf stdout. Keine Datenbankänderung.
$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
use BlogSite\Catalog\{CatalogSchema, CatalogSchemaV2};
$tools = [];
foreach (BlogSite\Mcp\McpServer::catalog() as $name => $t) { $tools[] = ['name' => $name, 'description' => mb_substr((string) $t[0], 0, 160), 'scope' => $t[2] ?? null, 'properties' => array_keys($t[1]['properties'] ?? []), 'required' => $t[1]['required'] ?? []]; }
$profiles = [];
try { BlogSite\Env::load($root . '/config'); putenv('DB_NAME=test_replay'); $pdo = BlogSite\Db::pdo(); if ($pdo->query('SELECT DATABASE()')->fetchColumn() === 'test_replay') { foreach ((new BlogSite\Catalog\EnrichmentMaster($pdo, fn() => new DateTimeImmutable('now', new DateTimeZone('UTC'))))->profileList() as $p) { $profiles[] = ['id' => $p['id'], 'source' => $p['source'], 'type' => $p['type'] ?? null]; } } } catch (Throwable) {}
echo json_encode([
  'sourceTypes' => CatalogSchema::SOURCE_TYPES, 'linkTypes' => CatalogSchema::LINK_TYPES, 'filterOps' => CatalogSchema::FILTER_OPS, 'keyTypes' => array_keys(CatalogSchema::KEY_PATTERNS),
  'ruleTypes' => CatalogSchemaV2::RULE_TYPES, 'mcpTools' => $tools, 'masterProfiles' => $profiles,
  'migrations' => count(glob($root . '/migrations/*.sql') ?: []),
  'adminTemplates' => array_map('basename', glob($root . '/templates/*.php') ?: []),
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), "\n";
