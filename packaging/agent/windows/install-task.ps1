# Richtet Datenordner, Zugriffsrechte und die Autostart-Aufgabe des BlogSite Agents ein (läuft durch den Installer als Administrator).
$ErrorActionPreference = 'Stop'
$app = Split-Path -Parent $MyInvocation.MyCommand.Path
$base = Join-Path $env:ProgramData 'BlogSite Agent'
New-Item -ItemType Directory -Force (Join-Path $base 'data') | Out-Null
# Nur SYSTEM und Administratoren (Vollzugriff) sowie der Dienstkonto LOCAL SERVICE (Ändern): Schlüssel, Datenbank und Protokoll mit Einrichtungs-Token sind nicht für andere Benutzer lesbar.
& icacls.exe $base /inheritance:r /grant:r '*S-1-5-18:(OI)(CI)F' '*S-1-5-32-544:(OI)(CI)F' '*S-1-5-19:(OI)(CI)M' | Out-Null
$env = Join-Path $base 'agent.env'
if (-not (Test-Path $env)) {
@'
# Konfiguration des BlogSite Agents. Änderungen wirken nach Neustart der Aufgabe "BlogSite Agent" (Aufgabenplanung) oder des Rechners.
# Profil: connect | worker | research | all-in-one
AGENT_PROFILE=worker
# Oberfläche nur lokal erreichbar.
AGENT_UI_BIND=127.0.0.1
AGENT_UI_PORT=8787
# Provider-Schlüssel nur hier eintragen (Datei ist nur für Administratoren und den Agenten lesbar), z. B.:
# OPENAI_API_KEY=
# ANTHROPIC_API_KEY=
'@ | Set-Content -Path $env -Encoding ASCII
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
