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
$env = Join-Path $base 'agent.env'
if (-not (Test-Path $env)) {
# Erstinstallation: ist der gewünschte Port schon belegt, abbrechen statt einen nicht erreichbaren Agenten zu hinterlassen.
$busy = $null -ne (Get-NetTCPConnection -State Listen -LocalPort $Port -ErrorAction SilentlyContinue)
if ($busy) { throw "Port $Port ist bereits belegt. Installation erneut mit einem freien Port starten, z. B. msiexec /i BlogSite-Agent.msi UI_PORT=8788" }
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
'@).Replace('@PROFILE@', $Profile).Replace('@NAME@', $Name).Replace('@PORT@', [string]$Port) | Set-Content -Path $env -Encoding ASCII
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
