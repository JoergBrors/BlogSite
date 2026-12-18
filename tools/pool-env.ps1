<#
.SYNOPSIS
  Liest config/pool.env (Vorlage: config/pool.env.example), prüft sie und trägt die Werte in GitHub-Variablen bzw. Azure-App-Einstellungen ein.
.DESCRIPTION
  Standard ist ein Trockenlauf: Es wird nur angezeigt, was gesetzt würde. Mit -Apply werden gh bzw. az tatsächlich aufgerufen
  (nur nach ausdrücklicher Freigabe verwenden). Die Datei enthält keine Geheimnisse; es werden auch keine Geheimnisse gesetzt.
#>
[CmdletBinding()]
param(
  [string]$EnvFile = (Join-Path (Split-Path $PSScriptRoot -Parent) 'config\pool.env'),
  [switch]$Check, [switch]$GitHub, [switch]$Azure, [switch]$Apply
)
$ErrorActionPreference = 'Stop'

. (Join-Path $PSScriptRoot 'pool-env.lib.ps1')

$e = Read-PoolEnv $EnvFile
if ($GitHub -or $Azure) { $Check = $true }
$req = @('AZURE_TENANT_ID', 'BLOGSITE_API_URL', 'BLOGSITE_API_AUDIENCE', 'POOL_AGENT_AUDIENCE')
if ($GitHub) { $req += 'GITHUB_REPO' }
if ($Azure) { $req += 'AZURE_SUBSCRIPTION_ID', 'AZURE_RESOURCE_GROUP' }
$errs = Test-PoolEnv $e $req
if ($errs) { $errs | ForEach-Object { Write-Error $_ -ErrorAction Continue }; exit 1 }
if ($Check -and -not ($GitHub -or $Azure)) { Write-Host "pool.env ist gültig ($($e.Count) Werte)."; exit 0 }

function Invoke-Planned([string]$Label, [scriptblock]$Do) {
  if ($Apply) { Write-Host "SETZE  $Label"; & $Do } else { Write-Host "(Trockenlauf) $Label" }
}

if ($GitHub) {
  # Variablen, die .github/workflows/agent-runner.yml erwartet. Keine Geheimnisse – Provider-Schlüssel gehören in GitHub Secrets.
  $map = [ordered]@{
    AZURE_TENANT_ID = $e['AZURE_TENANT_ID']; AZURE_CLIENT_ID = $e['GITHUB_ENTRA_CLIENT_ID']
    BLOGSITE_API_URL = $e['BLOGSITE_API_URL']; BLOGSITE_API_AUDIENCE = $e['BLOGSITE_API_AUDIENCE']
  }
  foreach ($k in $map.Keys) {
    if (-not $map[$k]) { Write-Warning "$k ist leer – übersprungen"; continue }
    Invoke-Planned "GitHub-Variable $k=$($map[$k]) ($($e['GITHUB_REPO']))" { gh variable set $k --body $map[$k] --repo $e['GITHUB_REPO']; if ($LASTEXITCODE) { throw "gh fehlgeschlagen" } }
  }
  Write-Host 'Hinweis: OPENAI_API_KEY / ANTHROPIC_API_KEY als GitHub-SECRETS setzen (gh secret set …), nicht als Variablen.'
}

if ($Azure) {
  $settings = [ordered]@{
    POOL_TENANT_ID = $e['AZURE_TENANT_ID']; POOL_AGENT_AUDIENCE = $e['POOL_AGENT_AUDIENCE']; POOL_ALLOWED_OIDS = $e['POOL_ALLOWED_OIDS']
    POOL_REQUIRED_ROLE = $e['POOL_REQUIRED_ROLE']; BLOGSITE_API_URL = $e['BLOGSITE_API_URL']; BLOGSITE_API_AUDIENCE = $e['BLOGSITE_API_AUDIENCE']
    AZURE_CLIENT_ID = $e['POOL_IDENTITY_CLIENT_ID']
  }
  $pairs = @($settings.Keys | Where-Object { $settings[$_] } | ForEach-Object { "$_=$($settings[$_])" })
  # AGENT_AGE_IDENTITIES und Modell-Schlüssel als Key-Vault-Referenzen (Geheimnisse selbst werden hier nie angefasst)
  if ($e['POOL_KEYVAULT_NAME']) {
    foreach ($s in 'AGENT_AGE_IDENTITIES', 'ANTHROPIC_API_KEY', 'OPENAI_API_KEY') {
      $pairs += "$s=@Microsoft.KeyVault(VaultName=$($e['POOL_KEYVAULT_NAME']);SecretName=$($s.ToLower().Replace('_','-')))"
    }
  }
  foreach ($t in @(@('functionapp', $e['POOL_FUNCTION_APP_NAME']), @('webapp', $e['POOL_WEBAPP_NAME']))) {
    if (-not $t[1]) { continue }
    Invoke-Planned "App-Einstellungen für $($t[0]) $($t[1]): $($pairs.Count) Werte" {
      az $t[0] config appsettings set --name $t[1] --resource-group $e['AZURE_RESOURCE_GROUP'] --subscription $e['AZURE_SUBSCRIPTION_ID'] --settings $pairs --output none
      if ($LASTEXITCODE) { throw 'az fehlgeschlagen' }
    }
  }
}
