<?php
// Diagnose für den Webspace: zeigt nur, ob PHP läuft und welche Umgebung ankommt. Enthält keine Geheimnisse, kein phpinfo().
// Einmalig in public/ ablegen, https://<domain>/test.php aufrufen, danach SOFORT LÖSCHEN.
declare(strict_types=1);
header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');
$root = dirname(__DIR__);
$yn = static fn (bool $b): string => $b ? 'ja' : 'NEIN';
echo "BlogSite Webspace-Test\n======================\n";
echo "PHP läuft:               ja\n";
echo "PHP-Version:             " . PHP_VERSION . " (" . PHP_SAPI . ")\n";
echo "Mindestens PHP 8.2:      " . $yn(version_compare(PHP_VERSION, '8.2.0', '>=')) . "\n";
echo "HTTPS:                   " . $yn(($_SERVER['HTTPS'] ?? '') !== '' && ($_SERVER['HTTPS'] ?? '') !== 'off') . "\n";
echo "Host:                    " . ($_SERVER['HTTP_HOST'] ?? '?') . "\n";
echo "Dokumentenwurzel:        " . ($_SERVER['DOCUMENT_ROOT'] ?? '?') . "\n";
echo "Diese Datei:             " . __FILE__ . "\n";
echo "Ordner darüber:          " . $root . "\n";
echo "  config/ vorhanden:     " . $yn(is_dir($root . '/config')) . "\n";
echo "  src/ vorhanden:        " . $yn(is_dir($root . '/src')) . "\n";
echo "  vendor/ vorhanden:     " . $yn(is_file($root . '/vendor/autoload.php')) . "\n";
echo "  config/ beschreibbar:  " . $yn(is_dir($root . '/config') && is_writable($root . '/config')) . "\n";
echo "  config/ außerhalb der Webwurzel: " . $yn(!str_starts_with(realpath($root . '/config') ?: '', realpath($_SERVER['DOCUMENT_ROOT'] ?? '') ?: "\0")) . "\n";
foreach (['pdo_mysql', 'openssl', 'mbstring', 'curl', 'intl', 'sodium', 'gd', 'json', 'ctype'] as $e) {
    echo str_pad("Erweiterung $e:", 25) . $yn(extension_loaded($e)) . "\n";
}
echo "memory_limit:            " . ini_get('memory_limit') . "\n";
echo "upload_max_filesize:     " . ini_get('upload_max_filesize') . "\n";
echo "post_max_size:           " . ini_get('post_max_size') . "\n";
echo "max_execution_time:      " . ini_get('max_execution_time') . "\n";
echo "open_basedir:            " . (ini_get('open_basedir') ?: '(nicht gesetzt)') . "\n";
echo "disable_functions:       " . (ini_get('disable_functions') ?: '(keine)') . "\n";
echo "allow_url_fopen:         " . (ini_get('allow_url_fopen') ? 'an' : 'aus') . "\n";
echo "Zeitzone:                " . date_default_timezone_get() . "\n";
echo "\nNach dem Test diese Datei löschen!\n";
