# Entfernt die Autostart-Aufgabe und beendet den Agenten. Daten (Schlüssel, Läufe) unter %ProgramData%\BlogSite Agent bleiben erhalten.
$name = 'BlogSite Agent'
try { Stop-ScheduledTask -TaskName $name -ErrorAction SilentlyContinue } catch {}
Get-Process -Name node -ErrorAction SilentlyContinue | Where-Object { $_.Path -like (Join-Path (Split-Path -Parent $MyInvocation.MyCommand.Path) '*') } | Stop-Process -Force -ErrorAction SilentlyContinue
Unregister-ScheduledTask -TaskName $name -Confirm:$false -ErrorAction SilentlyContinue
exit 0
