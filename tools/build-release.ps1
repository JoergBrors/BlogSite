# Baut das Paket für den Webspace (Erstinstallation und Updates). Ändert nichts am Repository, lädt nichts hoch.
# Aufruf: powershell -File tools\build-release.ps1 [-Out build]
# Enthalten: public (ohne router.php), src, templates, migrations, tools (Betrieb), config/.env.example, Produktions-vendor.
# Nie enthalten: .env, Zertifikate, Schlüssel, installed.lock, Sitzungen, Tests, Autoren-App, Runner, Entwicklungswerkzeuge.
param([string]$Out = 'build')
$ErrorActionPreference = 'Stop'
$root = Split-Path $PSScriptRoot -Parent
$php = 'C:\PHP\php-8.5.14-runtime\php.exe'; $composer = 'C:\PHP\composer\composer.phar'
$cnf = 'C:\PHP\php-8.5.14-runtime\extras\ssl\openssl.cnf'; if (-not $env:OPENSSL_CONF -and (Test-Path $cnf)) { $env:OPENSSL_CONF = $cnf }
$phpArgs = @('-c', (Join-Path $PSScriptRoot 'php\php-dev.ini'), '-d', 'extension_dir=C:\PHP\php-8.5.14-runtime\ext')
$stamp = Get-Date -Format 'yyyyMMdd-HHmm'
$sha = (git -C $root rev-parse --short HEAD).Trim()
$dirty = [bool](git -C $root status --porcelain)
$outDir = Join-Path $root $Out; $stage = Join-Path $outDir "blogsite-$stamp"
if (Test-Path $stage) { throw "Zielordner existiert bereits: $stage" }
New-Item -ItemType Directory -Force "$stage\config" | Out-Null
foreach ($d in 'src', 'templates', 'migrations') { Copy-Item (Join-Path $root $d) "$stage\$d" -Recurse }
Copy-Item (Join-Path $root 'public') "$stage\public" -Recurse
Remove-Item "$stage\public\router.php" -Force   # nur für den PHP-Entwicklungsserver
Copy-Item (Join-Path $root '.htaccess') "$stage\.htaccess"   # Absicherung bei falscher Dokumentenwurzel
New-Item -ItemType Directory "$stage\tools" | Out-Null
foreach ($t in 'bootstrap-token.php', 'migrate.php', 'backup.php', 'restore.php', 'secret-check.php', 'rotate-cert.php', 'audit-prune.php', 'audit-archive.php', 'notify-tasks.php', 'pool-key.php') { Copy-Item (Join-Path $root "tools\$t") "$stage\tools\$t" }
Copy-Item (Join-Path $root 'config\.env.example') "$stage\config\.env.example"
New-Item -ItemType Directory "$stage\config\certs" -Force | Out-Null
Copy-Item (Join-Path $root 'tools\deny.htaccess') "$stage\config\.htaccess"; Copy-Item (Join-Path $root 'tools\deny.htaccess') "$stage\config\certs\.htaccess"
foreach ($f in 'composer.json', 'composer.lock', 'THIRD_PARTY_NOTICES.md') { Copy-Item (Join-Path $root $f) "$stage\$f" }
Push-Location $stage
$ErrorActionPreference = 'Continue'   # Composer schreibt Fortschritt nach stderr
try { & $php @phpArgs $composer install --no-dev --optimize-autoloader --no-interaction --no-progress 2>&1 | ForEach-Object { "$_" } | Select-Object -Last 3; if ($LASTEXITCODE) { throw 'composer install fehlgeschlagen' } } finally { Pop-Location; $ErrorActionPreference = 'Stop' }
# Schutzprüfungen: verbotene Dateien, Syntax, Geheimnisse
$bad = Get-ChildItem $stage -Recurse -Force -File | Where-Object { $_.Name -match '^\.env($|\.)' -and $_.Name -ne '.env.example' -or $_.Name -in 'installed.lock', 'router.php' -or $_.Extension -in '.key', '.pem', '.pfx', '.age', '.p12' -or $_.FullName -match '\\tests\\' -and $_.FullName -notmatch '\\vendor\\' }
if ($bad) { throw ('Verbotene Dateien im Paket: ' + ($bad.FullName -join ', ')) }
$syntax = Get-ChildItem "$stage\src", "$stage\public", "$stage\templates", "$stage\tools", "$stage\migrations" -Recurse -Filter *.php | ForEach-Object { $r = & $php @phpArgs -l $_.FullName 2>&1 | ForEach-Object { "$_" }; if ($LASTEXITCODE) { $r } }
if ($syntax) { throw ('PHP-Syntaxfehler: ' + ($syntax -join '; ')) }
& python (Join-Path $root 'tools\secret-scan.py') $stage 2>&1 | ForEach-Object { "$_" } | Select-Object -Last 4
if ($LASTEXITCODE) { throw 'Secret-Scan meldet Funde im Paket' }
"BlogSite-Paket $stamp`nCommit: $sha$(if ($dirty) { ' (Arbeitsverzeichnis mit uncommitteten Änderungen!)' })`nGebaut mit: tools/build-release.ps1`n" | Set-Content "$stage\VERSION.txt" -Encoding utf8
$zip = "$stage.zip"; Compress-Archive -Path "$stage\*" -DestinationPath $zip
$h = (Get-FileHash $zip -Algorithm SHA256).Hash.ToLower()
"$h  $(Split-Path $zip -Leaf)" | Set-Content "$zip.sha256" -Encoding ascii
"Paket: $zip`nSHA-256: $h`nDateien: $((Get-ChildItem $stage -Recurse -File).Count)  Größe: $([math]::Round((Get-Item $zip).Length/1MB,2)) MB"
if ($dirty) { Write-Warning 'Arbeitsverzeichnis hat uncommittete Änderungen: das Paket entspricht nicht exakt dem Commit.' }
