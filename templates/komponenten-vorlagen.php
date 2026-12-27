<?php
use BlogSite\View as V;

/** @var list<array<string,mixed>> $subs @var bool $canManage @var bool $isAdmin */
$st = ['pending' => 'wartet auf Freigabe', 'approved' => 'freigegeben', 'rejected' => 'abgelehnt'];
?>
<h1>Komponenten-Vorlagen</h1>
<p><a href="/admin/komponenten">← Komponenten</a></p>
<?php if (!empty($message)): ?><p class="notice" role="<?= $ok ? 'status' : 'alert' ?>"><?= V::e($message) ?></p><?php endif; ?>
<p class="lead">Eine Recherche lässt sich als eine JSON-Datei exportieren: Aufgabe, Anweisungen, Recherche-Profil, Zeitplan und alle Catalogs mit ihren Quellen. Sie enthält keine Zugangsdaten, keinen KI-Anbieter und keine Zuweisung. Importierte Vorlagen bleiben deaktiviert, bis sie jemand bewusst aktiviert.</p>

<h2>Vorlage herunterladen</h2>
<p class="meta">Öffentlich (auch ohne Anmeldung): <a href="/vorlagen">Seite „Vorlagen“</a> mit Hilfe-Paket (ZIP) für KI-Modelle, leeren Vorlagen, mitgelieferten Catalogs und freigegebenen Vorlagen – und der Möglichkeit, Vorlagen und Catalogs einzureichen.</p>
<ul>
  <li><a class="btn" href="/vorlagen/hilfe-paket.zip" download>Hilfe-Paket (ZIP) – leer, aber dokumentiert</a> <span class="meta">Markdown-Hilfen, leere Vorlagen und Beispiele, damit ein KI-Modell die Import-JSON erzeugen kann</span></li>
  <li><a class="btn" href="/admin/komponenten/vorlagen/leer.json" download>Leere Vorlage mit Beschreibung aller Felder (JSON)</a> <span class="meta">zum Ausfüllen von Hand oder durch ein KI-Modell; die Beschreibung steht im Block „_hilfe“.</span></li>
  <li>Eine vorhandene Recherche exportierst du auf ihrer Detailseite („Als Vorlage exportieren“).</li>
</ul>

<?php if (!empty($canManage)): ?>
<h2>Vorlage importieren oder einreichen</h2>
<form method="post" action="/admin/komponenten/vorlagen/pruefen" enctype="multipart/form-data" class="stack">
  <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
  <p><label>Datei (JSON, höchstens 300 KB)<br><input class="field" type="file" name="file" accept="application/json,.json"></label></p>
  <p><label>oder JSON einfügen<br><textarea class="field" name="raw" rows="8" maxlength="300000" spellcheck="false"></textarea></label></p>
  <p><button class="btn btn-primary" type="submit">Prüfen</button> <span class="meta">Zuerst wird nur geprüft und angezeigt, was importiert würde. Danach kannst du lokal importieren oder zur Veröffentlichung einreichen.</span></p>
</form>
<?php endif; ?>

<h2><?= !empty($isAdmin) ? 'Einreichungen' : 'Deine Einreichungen' ?></h2>
<?php if (!$subs): ?><p class="meta">Noch keine Einreichungen.</p><?php else: ?>
<div class="table-scroll"><table class="checks">
  <thead><tr><th>Nr.</th><th>Art</th><th>Vorlage</th><th>Version</th><th>Eingereicht</th><th>Status</th></tr></thead>
  <tbody><?php foreach ($subs as $s): ?>
    <tr><td><a href="/admin/komponenten/vorlagen/<?= (int) $s['id'] ?>"><?= (int) $s['id'] ?></a></td>
      <td><?= ($s['kind'] ?? 'component') === 'catalog' ? 'Catalog' : 'Recherche' ?><?= !empty($s['is_public']) ? '<br><span class="meta">öffentlich</span>' : '' ?><?= str_starts_with((string) $s['submitted_by'], 'anon-') ? '<br><span class="meta">ohne Anmeldung</span>' : '' ?></td>
      <td><strong><?= V::e($s['name']) ?></strong><br><span class="meta"><code><?= V::e($s['template_id']) ?></code></span></td>
      <td><?= V::e($s['version']) ?></td><td><?= V::e(V::dateTime($s['submitted_at'])) ?></td>
      <td><?= V::e($st[$s['status']] ?? $s['status']) ?><?= $s['result_key'] ? ' · <a href="/admin/komponenten/' . V::e($s['result_key']) . '">' . V::e($s['result_key']) . '</a>' : '' ?><?= $s['decision_note'] ? '<br><span class="meta">' . V::e($s['decision_note']) . '</span>' : '' ?></td></tr>
  <?php endforeach; ?></tbody>
</table></div>
<?php endif; ?>
