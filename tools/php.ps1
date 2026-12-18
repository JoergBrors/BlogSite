# Führt PHP mit der projektlokalen Laufzeit und Dev-Konfiguration aus: tools\php.ps1 <args>
$root = Split-Path $PSScriptRoot -Parent
$rt = 'C:\PHP\php-8.5.14-runtime'
$cnf = "$rt\extras\ssl\openssl.cnf"
if (-not $env:OPENSSL_CONF -and (Test-Path $cnf)) { $env:OPENSSL_CONF = $cnf }
& "$rt\php.exe" -c "$PSScriptRoot\php\php-dev.ini" -d "extension_dir=$rt\ext" @args
exit $LASTEXITCODE
