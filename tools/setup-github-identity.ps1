<#
.SYNOPSIS
  Legt die Entra-Identität für GitHub Actions an (OIDC-Föderation, keine Geheimnisse) und weist ihr die App-Rolle BlogSite.Agent zu.
.DESCRIPTION
  Schritte: 1) App-Registrierung + Dienstprinzipal  2) Federated Credential für repo:<GITHUB_REPO>:environment:<GITHUB_ENVIRONMENT>
            3) Rollenzuweisung BlogSite.Agent auf dem Dienstprinzipal der BlogSite-API.
  Standard ist ein Trockenlauf (zeigt die Schritte, ruft nichts in Azure auf). Mit -Apply wird az tatsächlich ausgeführt – nur nach
  ausdrücklicher Freigabe, mit einem Konto, das Anwendungen anlegen und Rollen zuweisen darf. Es wird kein Client Secret erzeugt.
#>
[CmdletBinding()]
param(
  [string]$EnvFile = (Join-Path (Split-Path $PSScriptRoot -Parent) 'config\pool.env'),
  [switch]$Apply
)
$ErrorActionPreference = 'Stop'
. (Join-Path $PSScriptRoot 'pool-env.lib.ps1')

$e = Read-PoolEnv $EnvFile
$errs = Test-PoolEnv $e @('AZURE_TENANT_ID', 'GITHUB_REPO', 'GITHUB_ENVIRONMENT', 'GITHUB_ENTRA_APP_NAME', 'BLOGSITE_API_SP_OBJECT_ID')
if ($errs) { $errs | ForEach-Object { Write-Error $_ -ErrorAction Continue }; exit 1 }

$name = $e['GITHUB_ENTRA_APP_NAME']
$subject = "repo:$($e['GITHUB_REPO']):environment:$($e['GITHUB_ENVIRONMENT'])"
$fedBody = @{ name = 'github-actions'; issuer = 'https://token.actions.githubusercontent.com'; subject = $subject; audiences = @('api://AzureADTokenExchange'); description = "GitHub Actions $($e['GITHUB_REPO'])" } | ConvertTo-Json -Compress

Write-Host "Mandant:     $($e['AZURE_TENANT_ID'])"
Write-Host "Entra-App:   $name"
Write-Host "Föderation:  $subject  (Aussteller token.actions.githubusercontent.com)"
Write-Host "Rolle:       BlogSite.Agent auf Dienstprinzipal $($e['BLOGSITE_API_SP_OBJECT_ID'])"
if (-not $Apply) {
  Write-Host "`n(Trockenlauf) Es würde ausgeführt:"
  Write-Host "  az ad app create --display-name $name --sign-in-audience AzureADMyOrg"
  Write-Host "  az ad sp create --id <appId>"
  Write-Host "  az ad app federated-credential create --id <appId> --parameters '$fedBody'"
  Write-Host "  az rest POST /servicePrincipals/$($e['BLOGSITE_API_SP_OBJECT_ID'])/appRoleAssignedTo  (Rolle BlogSite.Agent -> neuer Dienstprinzipal)"
  Write-Host "Mit -Apply ausführen (Freigabe nötig). Danach GITHUB_ENTRA_CLIENT_ID in pool.env eintragen und tools\pool-env.ps1 -GitHub -Apply ausführen."
  exit 0
}

function Invoke-Az { $out = az @args; if ($LASTEXITCODE) { throw "az fehlgeschlagen: $($args[0..2] -join ' ')" }; return $out }
$acct = Invoke-Az account show --output json | ConvertFrom-Json
if ($acct.tenantId -ne $e['AZURE_TENANT_ID']) { throw "Angemeldet im falschen Mandanten ($($acct.tenantId))" }

$existing = Invoke-Az ad app list --display-name $name --query '[0].appId' --output tsv
if ($existing) { Write-Host "App existiert bereits: $existing"; $appId = $existing }
else { $appId = Invoke-Az ad app create --display-name $name --sign-in-audience AzureADMyOrg --query appId --output tsv; Write-Host "App angelegt: $appId" }

$sp = Invoke-Az ad sp list --filter "appId eq '$appId'" --query '[0].id' --output tsv
if (-not $sp) { $sp = Invoke-Az ad sp create --id $appId --query id --output tsv; Write-Host "Dienstprinzipal angelegt: $sp" }

$feds = Invoke-Az ad app federated-credential list --id $appId --query "[?subject=='$subject'].name" --output tsv
if (-not $feds) {
  $tmp = New-TemporaryFile; try { Set-Content -LiteralPath $tmp -Value $fedBody -Encoding UTF8; Invoke-Az ad app federated-credential create --id $appId --parameters "@$tmp" --output none } finally { Remove-Item $tmp -Force }
  Write-Host "Föderation angelegt ($subject)"
} else { Write-Host 'Föderation existiert bereits.' }

$api = Invoke-Az rest --method GET --url "https://graph.microsoft.com/v1.0/servicePrincipals/$($e['BLOGSITE_API_SP_OBJECT_ID'])?`$select=appRoles" | ConvertFrom-Json
$role = $api.appRoles | Where-Object { $_.value -eq 'BlogSite.Agent' -and $_.isEnabled } | Select-Object -First 1
if (-not $role) { throw 'App-Rolle BlogSite.Agent fehlt an der BlogSite-API – zuerst im Manifest anlegen.' }
$body = @{ principalId = $sp; resourceId = $e['BLOGSITE_API_SP_OBJECT_ID']; appRoleId = $role.id } | ConvertTo-Json -Compress
$tmp = New-TemporaryFile
try { Set-Content -LiteralPath $tmp -Value $body -Encoding UTF8; Invoke-Az rest --method POST --url "https://graph.microsoft.com/v1.0/servicePrincipals/$($e['BLOGSITE_API_SP_OBJECT_ID'])/appRoleAssignedTo" --body "@$tmp" --headers 'Content-Type=application/json' --output none; Write-Host 'Rolle BlogSite.Agent zugewiesen.' }
catch { Write-Warning "Rollenzuweisung nicht angelegt (existiert sie schon?): $($_.Exception.Message)" } finally { Remove-Item $tmp -Force }

Write-Host "`nFertig. Trage in config\pool.env ein:  GITHUB_ENTRA_CLIENT_ID=$appId"
