# Gemeinsame Funktionen für pool-env.ps1 und setup-github-identity.ps1 (keine Geheimnisse, keine Netzaufrufe).
function Read-PoolEnv([string]$Path) {
  if (-not (Test-Path $Path)) { throw "Datei fehlt: $Path (Vorlage: config\pool.env.example)" }
  $h = [ordered]@{}
  foreach ($line in Get-Content -LiteralPath $Path -Encoding UTF8) {
    if ($line -match '^\s*(#|$)') { continue }
    if ($line -notmatch '^([A-Z][A-Z0-9_]*)=(.*)$') { throw "Ungültige Zeile (erwartet NAME=Wert): $line" }
    $h[$Matches[1]] = $Matches[2].Trim()
  }
  return $h
}

function Test-PoolEnv($e, [string[]]$Required) {
  $errs = @()
  foreach ($k in $Required) { if (-not $e.Contains($k) -or [string]::IsNullOrWhiteSpace($e[$k])) { $errs += "$k fehlt" } }
  foreach ($k in 'AZURE_TENANT_ID', 'AZURE_SUBSCRIPTION_ID', 'POOL_IDENTITY_CLIENT_ID', 'POOL_IDENTITY_PRINCIPAL_ID', 'BLOGSITE_API_SP_OBJECT_ID', 'GITHUB_ENTRA_CLIENT_ID') {
    if ($e.Contains($k) -and $e[$k] -and $e[$k] -notmatch '^[0-9a-fA-F]{8}-([0-9a-fA-F]{4}-){3}[0-9a-fA-F]{12}$') { $errs += "$k ist keine GUID" }
  }
  if ($e.Contains('BLOGSITE_API_URL') -and $e['BLOGSITE_API_URL'] -notmatch '^https://[a-z0-9.-]+$') { $errs += 'BLOGSITE_API_URL: nur https://host (ohne Pfad)' }
  foreach ($k in 'BLOGSITE_API_AUDIENCE', 'POOL_AGENT_AUDIENCE') { if ($e.Contains($k) -and $e[$k] -notmatch '^(api://[A-Za-z0-9._-]+|https://[A-Za-z0-9._/-]+)$') { $errs += "${k}: api://… oder https://…" } }
  if ($e.Contains('GITHUB_REPO') -and $e['GITHUB_REPO'] -notmatch '^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$') { $errs += 'GITHUB_REPO: owner/repo' }
  # Sicherheitsnetz: nichts, was nach Geheimnis aussieht
  foreach ($k in $e.Keys) { if ($e[$k] -match '(AGE-SECRET-KEY-|sk-[A-Za-z0-9]{20,}|-----BEGIN)') { $errs += "$k enthält vermutlich ein Geheimnis – nicht in dieser Datei ablegen" } }
  return $errs
}

