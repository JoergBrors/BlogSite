# Startet das lokale Webspace-Abbild. Erzeugt beim ersten Aufruf docker\.env mit Zufallspasswörtern (nicht im Repository).
# Aufruf: powershell -File docker\up.ps1 [-Down] [-Reset]
param([switch]$Down, [switch]$Reset)
$ErrorActionPreference = 'Stop'
Set-Location $PSScriptRoot
function New-Secret([int]$n = 24) { $b = New-Object byte[] $n; [Security.Cryptography.RandomNumberGenerator]::Create().GetBytes($b); ([Convert]::ToBase64String($b) -replace '[^A-Za-z0-9]', '').Substring(0, [Math]::Min($n, 20)) }
if ($Reset) { docker compose down -v; Remove-Item .env -ErrorAction SilentlyContinue; Write-Host 'Alles gelöscht (Webspace, Datenbank, Zertifikat, Zugangsdaten).'; return }
if ($Down) { docker compose down; return }
if (-not (Test-Path .env)) {
  "SFTP_PASSWORD=$(New-Secret)`nDB_PASSWORD=$(New-Secret)`nPHP_VERSION=8.3`nHTTP_PORT=8080`nHTTPS_PORT=8443`nSFTP_PORT=2222`nDB_PORT=3307`nMAIL_UI_PORT=8025" | Set-Content .env -Encoding ascii
  Write-Host 'docker\.env erzeugt (Zufallspasswörter, gitignoriert).'
}
docker compose up -d --build
$e = @{}; Get-Content .env | ForEach-Object { if ($_ -match '^(\w+)=(.*)$') { $e[$Matches[1]] = $Matches[2] } }
@"

Webspace läuft.
  Website      https://localhost:$($e.HTTPS_PORT)   (selbstsigniertes Zertifikat, einmal bestätigen)   http://localhost:$($e.HTTP_PORT)
  SFTP         Host 127.0.0.1  Port $($e.SFTP_PORT)  Benutzer blogsite  Passwort siehe docker\.env  -> Ordner "webspace"
  Datenbank    Host db (im Container-Netz), Name blogsite, Benutzer blogsite, Passwort siehe docker\.env (DB_PASSWORD)
  Mail-Fang    http://localhost:$($e.MAIL_UI_PORT)
Auf den Webspace laden: den INHALT von build\blogsite-<Zeit>\ (public, src, templates, ...) nach "webspace/". Dokumentenwurzel ist webspace/public.
"@ | Write-Host
