<?php
declare(strict_types=1);
// Schreibt das Schema-Verzeichnis für den Agent (Laufzeitprüfung "unsupported config"). Aufruf: php tools/export-structured-schemas.php
require dirname(__DIR__) . '/vendor/autoload.php';
$file = dirname(__DIR__) . '/agent/src/catalog/structured-schemas.json';
file_put_contents($file, json_encode(\BlogSite\Catalog\StructuredDataSchemas::build(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
echo "geschrieben: $file\n";
