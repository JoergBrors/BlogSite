# Öffnet die Einrichtungs-Adresse des lokalen BlogSite Agents (Token steht im Protokoll, das nur Administratoren lesen dürfen).
$id = [Security.Principal.WindowsIdentity]::GetCurrent()
if (-not (New-Object Security.Principal.WindowsPrincipal $id).IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
  Start-Process powershell.exe -Verb RunAs -ArgumentList '-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', "`"$($MyInvocation.MyCommand.Path)`""
  exit
}
$log = Join-Path $env:ProgramData 'BlogSite Agent\agent.log'
$line = if (Test-Path $log) { Select-String -Path $log -Pattern 'Einrichtung: (http\S+)' | Select-Object -Last 1 }
if ($line) { Start-Process $line.Matches[0].Groups[1].Value } else { Write-Host 'Noch keine Einrichtungs-Adresse. Aufgabe "BlogSite Agent" in der Aufgabenplanung prüfen.'; Read-Host 'Enter zum Schließen' | Out-Null }
