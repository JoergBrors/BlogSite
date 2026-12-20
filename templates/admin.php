<?php
use BlogSite\View as V;
?>
<h1>Administration</h1>
<?= V::render('_admin-nav', ['active' => 'admin']) ?>
<p class="lead">Betrieb und Konfiguration. Die Rolle Admin hat bewusst keine redaktionellen Rechte und kein Audit-Leserecht (Funktionstrennung).</p>

<h2>Systemzustand</h2>
<table class="checks">
  <tbody>
    <tr><th scope="row">PHP</th><td><?= V::e($system['php']) ?></td></tr>
    <tr><th scope="row">Datenbankmigrationen</th><td><?= (int) $system['applied'] ?> angewendet<?= $system['pending'] ? ', <strong>' . count($system['pending']) . ' ausstehend</strong> (' . V::e(implode(', ', $system['pending'])) . ')' : ', keine ausstehend' ?></td></tr>
    <tr><th scope="row">Zeitzone</th><td><?= V::e($system['tz']) ?></td></tr>
    <tr><th scope="row">Audit-Aufbewahrung</th><td><?= $system['retention'] ? (int) $system['retention'] . ' Tage (Löschen nur per tools/audit-prune.php mit Archiv)' : 'nicht festgelegt – es wird nie gelöscht' ?></td></tr>
    <tr><th scope="row">Agenten</th><td><?= (int) $system['agents_on'] ?> aktiv von <?= (int) $system['agents'] ?></td></tr>
    <tr><th scope="row">MCP-Server</th><td><?= (int) $system['mcp_on'] ?> aktiv von <?= (int) $system['mcp'] ?></td></tr>
    <tr><th scope="row">Offene Prüfaufgaben</th><td><?= (int) $system['review']['open'] ?><?= $system['review']['overdue'] ? ' – <span class="notice" role="alert">mindestens eine seit mehr als 3 Tagen</span>' : '' ?></td></tr>
  </tbody>
</table>

<h2>Geheimnisse</h2>
<p class="meta">Nur Zustand, nie Werte. Ablauf und Rotation: <code>docs/SECRET-ROTATION.md</code>, Prüfung auch per <code>tools/secret-check.php</code>.</p>
<table class="checks">
  <thead><tr><th>Geheimnis</th><th>Status</th><th>Detail</th></tr></thead>
  <tbody>
  <?php $st = ['ok' => 'in Ordnung', 'warn' => 'bald handeln', 'critical' => 'KRITISCH', 'missing' => 'fehlt', 'error' => 'FEHLER']; foreach ($system['secrets'] as $s): ?>
    <tr><th scope="row"><?= V::e($s['name']) ?></th><td><?= $s['status'] === 'ok' ? '' : '<span class="notice" role="alert">' ?><?= V::e($st[$s['status']] ?? $s['status']) ?><?= $s['status'] === 'ok' ? '' : '</span>' ?></td><td><?= V::e($s['detail']) ?></td></tr>
  <?php endforeach; ?>
  </tbody>
</table>

<?php if (!\BlogSite\Legal::ready()): ?>
<p class="notice" role="status"><strong>Rechtliche Angaben unvollständig.</strong> Impressum, Datenschutz und Disclaimer zeigen nur „Angaben werden ergänzt“, bis beides erfüllt ist – <a href="/admin/einstellungen">Einstellungen → Rechtliche Angaben</a>:<br>
Pflichtfelder: <?= \BlogSite\Legal::missing() ? 'es fehlen ' . \BlogSite\View::e(implode(', ', \BlogSite\Legal::missing())) : 'vollständig' ?><br>
Prüfbestätigung („rechtlich geprüft“): <?= \BlogSite\Legal::reviewed() ? 'gesetzt' : 'fehlt' ?><br>Dies ist keine Rechtsberatung.</p>
<?php endif; ?>
<h2>Bereiche</h2>
<ul class="app-list">
  <li><a href="/admin/einstellungen"><strong>Einstellungen</strong></a> – Datenbank, Anwendung, Anmeldung, Aufbewahrung, E-Mail, Sicherheit</li>
  <li><a href="/admin/verbindungen"><strong>Runtimes</strong></a> – gekoppelte Agent-Runtimes, Zertifikate und Konfigurationsstand</li>
  <li><a href="/admin/komponenten"><strong>Komponenten</strong></a> – Workloads anlegen, einer Runtime zuweisen und übergeben</li>
  <li><a href="/admin/agenten"><strong>Zeitpläne und Jobs</strong></a> – Läufe und Zeitpläne, wie von den Runtimes gemeldet</li>
  <li><a href="/admin/provider"><strong>KI-Provider</strong></a> – Provider-Profile mit Secret-Referenz (nie der Wert)</li>
  <li><a href="/admin/agenten/mcp-quellen"><strong>MCP</strong></a> – freigegebene MCP-Server und Werkzeuge</li>
  <li><a href="/admin/benutzer"><strong>Benutzer und Rollen</strong></a> – Rollen und Runtime-Zuordnung</li>
</ul>
<p class="meta">Benutzer und Rollen werden ausschließlich in Microsoft Entra ID verwaltet. Dieser Server speichert nur pseudonyme Kennungen.</p>
<p><a href="/workspace">← Arbeitsbereich</a></p>
