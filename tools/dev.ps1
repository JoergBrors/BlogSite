# Startet BlogSite lokal mit der projektlokalen PHP-Laufzeit. Ändert weder PATH noch Systemeinstellungen.
param([string]$Php='C:\PHP\php-8.5.14-runtime', [int]$Port=8765, [switch]$Check)
$root = Split-Path $PSScriptRoot -Parent
$exe = Join-Path $Php 'php.exe'
$ini = Join-Path $PSScriptRoot 'php\php-dev.ini'
$cnf = Join-Path $Php 'extras\ssl\openssl.cnf'
if (-not $env:OPENSSL_CONF -and (Test-Path $cnf)) { $env:OPENSSL_CONF = $cnf }
$log = Join-Path $root '.dev\php-error.log'   # PHP-Fehlerlog zusätzlich als Datei (lesbar für Diagnose; .dev ist gitignoriert)
New-Item -ItemType Directory -Force (Split-Path $log) | Out-Null
$args = @('-c', $ini, '-d', "extension_dir=$(Join-Path $Php 'ext')", '-d', "error_log=$log")
if ($Check) { & $exe @args -v; & $exe @args -m; return }
& $exe @args -S "127.0.0.1:$Port" -t (Join-Path $root 'public') (Join-Path $root 'public\router.php')

