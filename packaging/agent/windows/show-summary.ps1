# Zeigt nach der Installation die Zusammenfassung (install-summary.txt, ohne Token oder Schlüssel) und einen Knopf zur Verwaltungsoberfläche.
Add-Type -AssemblyName System.Windows.Forms
Add-Type -AssemblyName System.Drawing
$app = Split-Path -Parent $MyInvocation.MyCommand.Path
$file = Join-Path $app 'install-summary.txt'
$text = if (Test-Path $file) { (Get-Content -Path $file -Encoding UTF8) -join "`r`n" } else { 'Keine Zusammenfassung gefunden. Das Installationsprotokoll liegt unter C:\ProgramData\BlogSite Agent\install.log (nur Administratoren).' }
$f = New-Object Windows.Forms.Form
$f.Text = 'BlogSite Agent – Zusammenfassung'; $f.StartPosition = 'CenterScreen'; $f.Size = New-Object Drawing.Size(760, 460); $f.MinimumSize = New-Object Drawing.Size(560, 360)
$ico = Join-Path $app 'agent.ico'; if (Test-Path $ico) { $f.Icon = New-Object Drawing.Icon($ico) }
$box = New-Object Windows.Forms.TextBox
$box.Multiline = $true; $box.ReadOnly = $true; $box.ScrollBars = 'Vertical'; $box.Font = New-Object Drawing.Font('Consolas', 10); $box.Text = $text; $box.Dock = 'Fill'; $box.SelectionStart = 0; $box.SelectionLength = 0
$bar = New-Object Windows.Forms.FlowLayoutPanel; $bar.Dock = 'Bottom'; $bar.Height = 48; $bar.FlowDirection = 'RightToLeft'; $bar.Padding = New-Object Windows.Forms.Padding(8)
$close = New-Object Windows.Forms.Button; $close.Text = 'Schließen'; $close.AutoSize = $true; $close.Add_Click({ $f.Close() })
$open = New-Object Windows.Forms.Button; $open.Text = 'Agent verwalten (Oberfläche öffnen)'; $open.AutoSize = $true
$open.Add_Click({ Start-Process powershell.exe -ArgumentList '-NoProfile', '-ExecutionPolicy', 'Bypass', '-WindowStyle', 'Hidden', '-File', "`"$(Join-Path $app 'show-setup-url.ps1')`"" })
$bar.Controls.Add($close); $bar.Controls.Add($open)
$f.Controls.Add($box); $f.Controls.Add($bar); $f.AcceptButton = $close
[void]$f.ShowDialog()
