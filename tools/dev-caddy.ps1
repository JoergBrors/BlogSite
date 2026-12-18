# Startet BlogSite lokal mit Caddy + mehreren php-cgi-Workern (parallele Anfragen, anders als php -S).
# Voraussetzung: C:\PHP\caddy\caddy.exe (Release v2.11.9, SHA-512 geprüft). Stoppen: Strg+C.
param([int]$Port = 8765, [int]$Workers = 4, [string]$Caddy = 'C:\PHP\caddy\caddy.exe', [string]$Php = 'C:\PHP\php-8.5.14-runtime')
$root = Split-Path $PSScriptRoot -Parent
$cnf = Join-Path $Php 'extras\ssl\openssl.cnf'
if (-not $env:OPENSSL_CONF -and (Test-Path $cnf)) { $env:OPENSSL_CONF = $cnf }
if (Get-NetTCPConnection -LocalPort $Port -State Listen -ErrorAction SilentlyContinue) { throw "Port $Port ist belegt (z. B. tools\dev.ps1 beenden)." }
$env:PHP_FCGI_MAX_REQUESTS = '500'
$ini = Join-Path $PSScriptRoot 'php\php-dev.ini'
$ports = 9101..(9100 + $Workers)
$procs = foreach ($p in $ports) {
  Start-Process -PassThru -WindowStyle Hidden -FilePath (Join-Path $Php 'php-cgi.exe') -ArgumentList @('-b', "127.0.0.1:$p", '-c', $ini, '-d', "extension_dir=$(Join-Path $Php 'ext')")
}
$env:BLOGSITE_ROOT = ($root -replace '\\', '/')
$env:BLOGSITE_PORT = "$Port"
$env:BLOGSITE_UPSTREAMS = ($ports | ForEach-Object { "127.0.0.1:$_" }) -join ' '
try { & $Caddy run --config (Join-Path $PSScriptRoot 'caddy\Caddyfile') --adapter caddyfile }
finally { $procs | Where-Object { $_ -and -not $_.HasExited } | Stop-Process -Force }
