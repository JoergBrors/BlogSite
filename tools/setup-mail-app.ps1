<#
.SYNOPSIS
  Richtet die Entra-App für den Mailversand "im Namen" eines Postfachs ein (Microsoft Graph, Anwendungsberechtigung Mail.Send, Zertifikat statt Secret).
.DESCRIPTION
  1) Erzeugt lokal ein Zertifikat (Schlüssel privat, .cer öffentlich) – nie im Repository.
  2) Mit -Apply: legt die App an, gibt Mail.Send (Anwendung) hinzu, lädt NUR das öffentliche Zertifikat hoch und fordert die Administratorzustimmung an.
  3) Gibt den Exchange-Befehl aus, der die App auf EIN Postfach beschränkt. Ohne diese Einschränkung dürfte die App im Namen JEDES Postfachs senden.
  Standard ist ein Trockenlauf (nur Zertifikat + Anzeige). Entra/Exchange werden nur mit -Apply bzw. durch dich angefasst.
#>
[CmdletBinding()]
param(
  [Parameter(Mandatory)][string]$TenantId,
  [Parameter(Mandatory)][string]$Mailbox,          # Absenderpostfach, z. B. blogsite@brors.org
  [string]$AppName = 'blogsite-mail',
  [string]$OutDir = (Join-Path (Split-Path $PSScriptRoot -Parent) 'out\mail-cert'),
  [int]$Days = 365,
  [string]$RedirectUri = '',                       # für die OAuth-Anmeldung (delegiert), z. B. https://brors.org/admin/oauth/mail/callback

  [switch]$Apply
)
$ErrorActionPreference = 'Stop'
if ($TenantId -notmatch '^[0-9a-fA-F]{8}-([0-9a-fA-F]{4}-){3}[0-9a-fA-F]{12}$') { throw 'TenantId ist keine GUID.' }
if ($Mailbox -notmatch '^[^@\s]+@[^@\s]+\.[A-Za-z]{2,}$') { throw 'Mailbox ist keine E-Mail-Adresse.' }
$root = Split-Path $PSScriptRoot -Parent
$name = 'blogsite-mail'

if (-not (Test-Path "$OutDir\$name.cer")) {
  & (Join-Path $PSScriptRoot 'php.ps1') (Join-Path $PSScriptRoot 'make-mail-cert.php') "--out=$OutDir" "--days=$Days" "--name=$name"
  if ($LASTEXITCODE) { throw 'Zertifikat konnte nicht erzeugt werden.' }
} else { Write-Host "Zertifikat existiert bereits: $OutDir\$name.cer (wird weiterverwendet)" }
$cer = Join-Path $OutDir "$name.cer"

$graphDelegatedMailSend = 'e383f46e-2787-4529-855e-0e479a3ffac0'   # Mail.Send (Delegated)
$graph = '00000003-0000-0000-c000-000000000000'; $mailSend = 'b633e1c5-b582-4048-a93e-9f11b44c7e96'   # Microsoft Graph / Mail.Send (Application)
if (-not $Apply) {
  Write-Host "`n(Trockenlauf) Es würde ausgeführt:"
  Write-Host "  az ad app create --display-name $AppName --sign-in-audience AzureADMyOrg"
  Write-Host "  az ad sp create --id <appId>"
  Write-Host "  az ad app permission add --id <appId> --api $graph --api-permissions $mailSend=Role"
  if ($RedirectUri) { Write-Host "  az ad app permission add --id <appId> --api $graph --api-permissions $graphDelegatedMailSend=Scope ; az ad app update --id <appId> --web-redirect-uris $RedirectUri" }
  Write-Host "  az ad app credential reset --id <appId> --cert @$cer --append     (nur das ÖFFENTLICHE Zertifikat)"
  Write-Host "  az ad app permission admin-consent --id <appId>                   (Administratorzustimmung)"
} else {
  function Invoke-Az { $o = az @args; if ($LASTEXITCODE) { throw "az fehlgeschlagen: $($args[0..2] -join ' ')" }; return $o }
  $acct = Invoke-Az account show --output json | ConvertFrom-Json
  if ($acct.tenantId -ne $TenantId) { throw "Angemeldet im falschen Mandanten ($($acct.tenantId))." }
  $appId = Invoke-Az ad app list --display-name $AppName --query '[0].appId' --output tsv
  if (-not $appId) { $appId = Invoke-Az ad app create --display-name $AppName --sign-in-audience AzureADMyOrg --query appId --output tsv; Write-Host "App angelegt: $appId" } else { Write-Host "App existiert: $appId" }
  if (-not (Invoke-Az ad sp list --filter "appId eq '$appId'" --query '[0].id' --output tsv)) { Invoke-Az ad sp create --id $appId --output none }
  Invoke-Az ad app permission add --id $appId --api $graph --api-permissions "$mailSend=Role" --output none
  if ($RedirectUri) {
    if ($RedirectUri -notmatch '^https://[a-z0-9.-]+/admin/oauth/mail/callback$') { throw 'RedirectUri muss https://<host>/admin/oauth/mail/callback sein.' }
    Invoke-Az ad app permission add --id $appId --api $graph --api-permissions "$graphDelegatedMailSend=Scope" --output none
    Invoke-Az ad app update --id $appId --web-redirect-uris $RedirectUri --output none
    Write-Host "OAuth-Anmeldung vorbereitet: Umleitungs-URI $RedirectUri, delegierte Berechtigung Mail.Send."
  }
  Invoke-Az ad app credential reset --id $appId --cert "@$cer" --append --output none
  Write-Host 'Öffentliches Zertifikat hochgeladen.'
  try { Invoke-Az ad app permission admin-consent --id $appId --output none; Write-Host 'Administratorzustimmung erteilt.' }
  catch { Write-Warning 'Zustimmung nicht möglich (fehlende Rechte?). Im Portal: App-Registrierungen → API-Berechtigungen → Administratorzustimmung erteilen.' }
  Write-Host "`nMAIL_CLIENT_ID=$appId"
}
Write-Host @"

NÄCHSTE SCHRITTE
1. Exchange Online (PowerShell, als Exchange-Admin) – App auf ein Postfach beschränken (sonst darf sie im Namen aller senden):
     Connect-ExchangeOnline
     New-DistributionGroup -Name 'blogsite-mail-sender' -Type Security -Members $Mailbox      # oder eine vorhandene Gruppe
     New-ApplicationAccessPolicy -AppId <MAIL_CLIENT_ID> -PolicyScopeGroupId blogsite-mail-sender@<domain> -AccessRight RestrictAccess -Description 'BlogSite Mailversand'
     Test-ApplicationAccessPolicy -Identity $Mailbox -AppId <MAIL_CLIENT_ID>                    # muss "Granted" melden
2. Auf den Server (SFTP) nach config/certs/ kopieren: $name.crt und $name.key aus $OutDir. Den Schlüssel NIE an Dritte geben oder in Git ablegen; danach lokal löschen.
3. Im Admin-Bereich → Einstellungen → E-Mail: Versandweg "graph", Anwendungs-ID (MAIL_CLIENT_ID), Zertifikatspfad (config/certs/$name.crt), Schlüsselpfad (config/certs/$name.key), Absender $Mailbox speichern, "Testmail senden".
4. Das öffentliche Zertifikat lässt sich im Admin-Bereich jederzeit herunterladen (Einstellungen → Zertifikate); der private Schlüssel nie.
"@
