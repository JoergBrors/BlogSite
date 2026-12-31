<?php
use BlogSite\View as V;

?>
<h1>MCP und KI-Integrationen einrichten</h1>
<?= V::render('_admin-nav', ['active' => 'mcp-plattform']) ?>
<?php if (!empty($message)): ?><p class="notice" role="<?= $ok ? 'status' : 'alert' ?>"><?= V::e($message) ?></p><?php endif; ?>
<p class="lead">Wähle ein Berechtigungsprofil. BlogSite zeigt, was sich ändert und was noch fehlt, bevor etwas angewendet wird. Du kannst den Dialog jederzeit wiederholen; wiederholtes Anwenden erzeugt keine Dopplungen und nimmt nie Rechte zurück, die du an anderer Stelle vergeben hast.</p>
<?php if (!empty($current['profile'])): ?><p class="meta">Zuletzt angewendet: <strong><?= V::e((string) $current['profile']) ?></strong> (<?= V::e((string) $current['appliedAt']) ?> UTC).</p><?php endif; ?>
<?php
$applyAction = '/admin/mcp-plattform/einrichtung';
$viewAction = '/admin/mcp-plattform/einrichtung';
$applyHidden = [];
$applyExtra = ' <button class="btn" type="submit" name="act" value="rollback" formnovalidate>Letzte Anwendung zurücknehmen</button> <button class="btn" type="submit" name="act" value="dismiss" formnovalidate>Später entscheiden</button>';
echo V::render('_mcp-profile', compact('profiles', 'selected', 'plan', 'checks', 'current', 'csrf', 'applyAction', 'viewAction', 'applyHidden', 'applyExtra', 'base'));
?>
<p><a class="btn" href="/admin/mcp-plattform">Zurück zur MCP-Plattform</a></p>
