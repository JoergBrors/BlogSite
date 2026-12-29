# Richtet Datenordner, Zugriffsrechte und die Autostart-Aufgabe des BlogSite Agents ein (läuft durch den Installer als Administrator).
# Optionen kommen aus den MSI-Eigenschaften UI_PORT, AGENT_PROFILE, AGENT_NAME und werden hier streng geprüft; sie gelten nur bei der Erstinstallation (agent.env wird nie überschrieben).
param(
  [ValidateRange(1024, 65535)][int]$Port = 8787,
  [ValidateSet('connect', 'worker', 'research', 'all-in-one')][string]$Profile = 'worker',
  [ValidatePattern('^[A-Za-z0-9 ._-]{0,60}$')][string]$Name = ''
)
$ErrorActionPreference = 'Stop'
$Name = $Name.Trim()
$app = Split-Path -Parent $MyInvocation.MyCommand.Path
$base = Join-Path $env:ProgramData 'BlogSite Agent'
New-Item -ItemType Directory -Force (Join-Path $base 'data') | Out-Null
# Nur SYSTEM und Administratoren (Vollzugriff) sowie der Dienstkonto LOCAL SERVICE (Ändern): Schlüssel, Datenbank und Protokoll mit Einrichtungs-Token sind nicht für andere Benutzer lesbar.
& icacls.exe $base /inheritance:r /grant:r '*S-1-5-18:(OI)(CI)F' '*S-1-5-32-544:(OI)(CI)F' '*S-1-5-19:(OI)(CI)M' | Out-Null
$logFile = Join-Path $base 'install.log'
# Installationsprotokoll (nur Administratoren lesbar): Zeitstempel, Port, Profil, Fehlermeldungen; nie Schlüssel oder Tokens.
function Write-Log([string]$m) { try { Add-Content -Path $logFile -Value ('{0:yyyy-MM-dd HH:mm:ss} {1}' -f (Get-Date), $m) -Encoding UTF8 } catch {} }
function Test-PortBusy([int]$p) { $null -ne (Get-NetTCPConnection -State Listen -LocalPort $p -ErrorAction SilentlyContinue) }
function Find-FreePort([int]$start) {
  for ($p = $start; $p -le [Math]::Min($start + 100, 65535); $p++) { if (-not (Test-PortBusy $p)) { return $p } }
  throw "Kein freier Port zwischen $start und $($start + 100) gefunden. Installation erneut mit einem freien Port starten, z. B. msiexec /i BlogSite-Agent.msi UI_PORT=9000"
}
$note = ''
trap { Write-Log ('FEHLER: ' + $_.Exception.Message); break }
Write-Log "Installation gestartet (gewünschter Port $Port, Profil $Profile)"
$env = Join-Path $base 'agent.env'
if (-not (Test-Path $env)) {
# Erstinstallation: ist der gewünschte Port belegt, wird automatisch der nächste freie gewählt (Hinweis in der Zusammenfassung).
$wanted = $Port
if (Test-PortBusy $Port) { $Port = Find-FreePort ($Port + 1); $note = "Port $wanted war belegt – automatisch Port $Port gewählt."; Write-Log $note }
(@'
# Konfiguration des BlogSite Agents. Änderungen wirken nach Neustart der Aufgabe "BlogSite Agent" (Aufgabenplanung) oder des Rechners.
# Profil: connect | worker | research | all-in-one
AGENT_PROFILE=@PROFILE@
# Anzeigename dieser Installation (nur Anzeige in der Diagnose).
AGENT_NAME=@NAME@
# Oberfläche nur lokal erreichbar.
AGENT_UI_BIND=127.0.0.1
AGENT_UI_PORT=@PORT@
# Provider-Schlüssel nur hier eintragen (Datei ist nur für Administratoren und den Agenten lesbar), z. B.:
# OPENAI_API_KEY=
# ANTHROPIC_API_KEY=
# Betriebsprotokoll (Messwerte je Laufschritt, ohne Inhalte). Standard: aus. Wirkt nach Neustart.
# AGENT_LOG: off | info | debug (debug: zusätzlich je Modellversuch und Catalog-Quelle). Wert direkt hinter dem Gleichheitszeichen, ohne Kommentar in derselben Zeile.
# AGENT_LOG=info
# AGENT_LOG_KEEP_DAYS: 1 bis 3 Tage; ältere Dateien werden täglich gelöscht, frühere Tage gzip-komprimiert.
# AGENT_LOG_KEEP_DAYS=3
# AGENT_LOG_MAX_MB: höchstens so viel je Tag.
# AGENT_LOG_MAX_MB=50
# AGENT_LOG_DIR: Standard ist der Unterordner logs im Datenverzeichnis.
# AGENT_LOG_DIR=
'@).Replace('@PROFILE@', $Profile).Replace('@NAME@', $Name).Replace('@PORT@', [string]$Port) | Set-Content -Path $env -Encoding ASCII
} else {
  # Aktualisierung: vorhandene Einstellungen bleiben; nur ein inzwischen belegter Port wird angepasst.
  $cfg = Get-Content -Path $env
  $pl = $cfg | Where-Object { $_ -match '^AGENT_UI_PORT=(\d+)\s*$' } | Select-Object -First 1
  if ($pl) { $Port = [int]($pl -replace '^AGENT_UI_PORT=', '') }
  $pr = $cfg | Where-Object { $_ -match '^AGENT_PROFILE=(\S+)' } | Select-Object -First 1
  if ($pr) { $Profile = ($pr -replace '^AGENT_PROFILE=', '').Trim() }
  $nm = $cfg | Where-Object { $_ -match '^AGENT_NAME=' } | Select-Object -First 1
  if ($nm) { $Name = ($nm -replace '^AGENT_NAME=', '').Trim() }
  if (Test-PortBusy $Port) {
    $old = $Port; $Port = Find-FreePort ($Port + 1)
    ($cfg -replace '^AGENT_UI_PORT=.*', "AGENT_UI_PORT=$Port") | Set-Content -Path $env -Encoding ASCII
    $note = "Port $old war belegt – automatisch Port $Port gewählt."; Write-Log $note
  }
}
$name = 'BlogSite Agent'
Unregister-ScheduledTask -TaskName $name -Confirm:$false -ErrorAction SilentlyContinue
$action = New-ScheduledTaskAction -Execute (Join-Path $app 'run-agent.cmd') -WorkingDirectory $app
$trigger = New-ScheduledTaskTrigger -AtStartup
# SID statt Kontoname: Der Name ist je Windows-Sprache verschieden (z. B. NT-AUTORITÄT\LOKALER DIENST).
$principal = New-ScheduledTaskPrincipal -UserId 'S-1-5-19' -LogonType ServiceAccount -RunLevel Limited
$settings = New-ScheduledTaskSettingsSet -ExecutionTimeLimit ([TimeSpan]::Zero) -RestartCount 999 -RestartInterval (New-TimeSpan -Minutes 1) -StartWhenAvailable -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -MultipleInstances IgnoreNew
Register-ScheduledTask -TaskName $name -Action $action -Trigger $trigger -Principal $principal -Settings $settings -Description 'BlogSite Agent (lokale Runtime)' -Force | Out-Null
Start-ScheduledTask -TaskName $name
Write-Log "Aufgabe gestartet (Port $Port)"
# Kurz warten, bis der Agent läuft; der tatsächliche Port steht in der Einrichtungs-Adresse im Agent-Protokoll (nur der Port wird übernommen, nie das Token).
$agentLog = Join-Path $base 'agent.log'
for ($i = 0; $i -lt 30; $i++) {
  Start-Sleep -Milliseconds 500
  $m = if (Test-Path $agentLog) { Select-String -Path $agentLog -Pattern 'Einrichtung: http://127\.0\.0\.1:(\d+)/' | Select-Object -Last 1 }
  if ($m) { $Port = [int]$m.Matches[0].Groups[1].Value; break }
}
$ver = try { (Get-Content (Join-Path $app 'agent\package.json') -Raw | ConvertFrom-Json).version } catch { '?' }
$disp = if ($Name) { $Name } else { '(kein Anzeigename)' }
$lines = @(
  "BlogSite Agent $ver – Installation abgeschlossen",
  '',
  "Anzeigename:   $disp",
  "Profil:        $Profile",
  "Oberfläche:    http://127.0.0.1:$Port  (nur lokal erreichbar)",
  'Autostart:     Aufgabe "BlogSite Agent" (startet mit Windows, Konto Lokaler Dienst)',
  "Programm:      $app",
  "Daten/Schlüssel: $base",
  "Konfiguration: $env",
  "Protokolle:    $agentLog und $logFile",
  ''
)
if ($note) { $lines += "Hinweis: $note"; $lines += '' }
$lines += @(
  'Nächste Schritte:',
  '  1. Symbol "BlogSite Agent verwalten" auf dem Desktop (oder im Startmenü) öffnen.',
  '  2. Den Agenten dort mit BlogSite koppeln (Anmeldung im Browser).',
  '  3. Provider-Schlüssel nur in agent.env eintragen, nie in BlogSite.'
)
Set-Content -Path (Join-Path $app 'install-summary.txt') -Value $lines -Encoding UTF8
Write-Log "Installation abgeschlossen (Port $Port)"
