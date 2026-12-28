<?php
/** Reiter „Anreicherung“ (ADR-CATALOG-024): Regelliste, Assistent, JSON-Prüfung. Ohne Inline-Skript; jede Änderung wird als neue Version gespeichert. */
use BlogSite\View as V;

$def = $c['definition'];
$v2 = (int) ($def['schemaVersion'] ?? 1) === 2;
$en = $def['enrichment'] ?? ['enabled' => false, 'rules' => []];
$rules = (array) ($en['rules'] ?? []);
$ids = array_column($rules, 'id');
$edit = (string) ($_GET['edit'] ?? '');
$wizard = isset($_GET['wizard']) || $edit !== '';
$cur = null;
foreach ($rules as $r) {
    if ($r['id'] === $edit) {
        $cur = $r;
    }
}
if (is_array($draft ?? null) && isset($_GET['wizard'])) {
    $cur = $draft['rule'];
    $edit = (string) $draft['edit'];
}
$cur ??= ['type' => 'article_url', 'limits' => ['maxPerRun' => 30, 'cacheDays' => 7, 'minIntervalMs' => 2000], 'http' => ['allowedHosts' => [], 'maxBytes' => 500000, 'timeoutSeconds' => 20, 'maxRedirects' => 2], 'extract' => ['title' => true, 'description' => true, 'articleBody' => true, 'author' => true, 'publishedAt' => true, 'updatedAt' => true, 'references' => true, 'identifiers' => ['cve', 'ghsa']], 'output' => ['target' => 'enrichment.article']];
$types = ['article_url' => 'Originalartikel laden', 'reference_url' => 'Verlinkte Referenzseite laden', 'json_api' => 'JSON-Schnittstelle (je Kennung)', 'legacy_lookup' => 'Vorhandene Lookup-Quelle nutzen'];
$p = static fn(string $k, mixed $d = ''): string => V::e((string) ($cur[$k] ?? $d));
$fx = ['title' => 'Titel', 'description' => 'Beschreibung', 'articleBody' => 'Textauszug', 'author' => 'Autor', 'publishedAt' => 'Veröffentlicht', 'updatedAt' => 'Aktualisiert', 'references' => 'Links'];
$act = static fn(string $verb, string $rid, string $label, string $extra = ''): string => '<form method="post" action="/admin/catalogs/' . $verb . '" class="inline">' . $GLOBALS['__enh'] . '<input type="hidden" name="rule" value="' . V::e($rid) . '">' . $extra . '<button class="btn" type="submit">' . $label . '</button></form>';
$GLOBALS['__enh'] = $hidden;
?>
<p class="meta">Regelbasierte Anreicherung ohne KI: Originalartikel laden, Kennungen (CVE, GHSA, CWE, ATT&amp;CK) und Links erkennen, vorhandene Lookups anstoßen. Die Abrufe führt ausschließlich der Agent aus; der Server speichert nur Ergebnisse öffentlicher Catalogs. Neue Regeln starten deaktiviert.</p>
<?php if (!$v2): ?>
  <p class="notice" role="status">Dieser Catalog nutzt SchemaVersion 1 und wird unverändert weiter ausgeführt. Anreicherungsregeln gibt es nur in Catalogs mit SchemaVersion 2 (neue Datei importieren oder eine V2-Kopie anlegen); automatisch umgestellt wird nichts.</p>
  <?php if (!empty($canManage)): ?>
  <form method="post" action="/admin/catalogs/v2-kopie" class="stack"><?= $hidden ?>
    <p><label>ID der V2-Kopie <input class="field" name="new_id" required maxlength="60" pattern="[a-z0-9][a-z0-9.\-]{2,59}" value="<?= V::e(substr($key, 0, 55) . '-v2') ?>"></label> <button class="btn btn-primary" type="submit">Als V2-Kopie anlegen</button></p>
    <p class="meta">Das Original bleibt unverändert und läuft weiter. Die Kopie ist ein eigener Catalog; sie und ihre Quellen starten deaktiviert, die Anreicherung ist ausgeschaltet und hat noch keine Regeln.</p>
  </form>
  <?php endif; ?>
<?php else: ?>
  <?php if (!empty($canManage)): ?>
  <form method="post" action="/admin/catalogs/anr-schalter" class="inline"><?= $hidden ?><input type="hidden" name="on" value="<?= !empty($en['enabled']) ? '0' : '1' ?>"><span>Anreicherung dieses Catalogs ist <strong><?= !empty($en['enabled']) ? 'eingeschaltet' : 'ausgeschaltet' ?></strong>.</span> <button class="btn" type="submit"><?= !empty($en['enabled']) ? 'Ausschalten' : 'Einschalten' ?></button></form>
  <?php endif; ?>
  <p class="meta">Grenzen je Lauf: höchstens <?= (int) ($en['execution']['maxRequestsPerRun'] ?? 60) ?> Abrufe, Tiefe <?= (int) ($en['execution']['maxDepth'] ?? 2) ?>, <?= (int) ($en['execution']['maxRunSeconds'] ?? 120) ?> s · Zwischenspeicher: <?= V::e((string) ($en['cache']['scope'] ?? 'public-global')) ?>.</p>
  <?php foreach ((array) ($warnings ?? []) as $w): ?><p class="notice" role="status">Hinweis: <?= V::e($w) ?></p><?php endforeach; ?>
  <?php if (!$rules): ?><p>Noch keine Regeln.</p><?php else: ?>
  <div class="table-wrap" role="region" aria-label="Anreicherungsregeln" tabindex="0"><table class="checks"><thead><tr><th>Regel</th><th>Typ</th><th>Eingabe → Ziel</th><th>Hängt ab von</th><th>Status</th><?php if (!empty($canManage)): ?><th>Aktion</th><?php endif; ?></tr></thead><tbody>
  <?php foreach ($rules as $r): ?>
    <tr><td><strong><?= V::e($r['name']) ?></strong><br><code><?= V::e($r['id']) ?></code></td><td><?= V::e($types[$r['type']] ?? $r['type']) ?></td>
      <td><code><?= V::e($r['input']['field']) ?></code> → <code><?= V::e($r['output']['target']) ?></code><?php if (!empty($r['http']['allowedHosts'])): ?><br><span class="meta"><?= V::e(implode(', ', $r['http']['allowedHosts'])) ?></span><?php endif; ?></td>
      <td><?= V::e(implode(', ', (array) ($r['dependsOn'] ?? [])) ?: '–') ?></td><td><?= !empty($r['enabled']) ? 'aktiv' : 'aus' ?></td>
      <?php if (!empty($canManage)): ?><td><?= $act('anr-umschalten', $r['id'], !empty($r['enabled']) ? 'Deaktivieren' : 'Aktivieren') ?> <a class="btn" href="<?= $base ?>?tab=anreicherung&amp;test=<?= V::e($r['id']) ?>">Testen</a> <a class="btn" href="<?= $base ?>?tab=anreicherung&amp;edit=<?= V::e($r['id']) ?>">Bearbeiten</a> <?= $act('anr-hoch', $r['id'], '↑') ?> <?= $act('anr-runter', $r['id'], '↓') ?> <?= $act('anr-duplizieren', $r['id'], 'Duplizieren') ?> <?= $act('anr-loeschen', $r['id'], 'Löschen') ?></td><?php endif; ?></tr>
  <?php endforeach; ?>
  </tbody></table></div>
  <?php endif; ?>

  <?php if (!empty($test) && in_array($test['rule'], $ids, true)): $tr = $test['res']; $td = $tr['data'] ?? []; ?>
    <section aria-labelledby="anr-test"><h2 id="anr-test">Testlabor: <code><?= V::e($test['rule']) ?></code></h2>
    <p class="meta">Führt die Regel (mit ihren Abhängigkeiten, auch wenn sie deaktiviert ist) am Agent aus, mit derselben Prüfung der Adressen wie im Lauf. Es wird nichts gespeichert und nichts übertragen.</p>
    <?php if (!empty($canManage) && !empty($runtimes)): ?>
    <form method="post" action="/admin/catalogs/anr-test" class="stack"><?= $hidden ?><input type="hidden" name="rule" value="<?= V::e($test['rule']) ?>">
      <p><label>Runtime <select class="field" name="connection"><?php foreach ($runtimes as $rt): ?><option value="<?= (int) $rt['id'] ?>"><?= V::e($rt['name']) ?></option><?php endforeach; ?></select></label>
      <label>Test-Adresse (optional, https; sonst erster Eintrag der Quelle) <input class="field" name="test_url" maxlength="300" type="url"></label>
      <button class="btn btn-primary" type="submit">Test starten</button></p>
    </form>
    <?php elseif (empty($runtimes)): ?><p class="notice" role="status">Keine aktive Runtime gekoppelt.</p><?php endif; ?>
    <?php if ($tr === null): ?><p>Noch kein Test angefordert.</p>
    <?php elseif (!$tr['done']): ?><p class="notice" role="status">Angefordert (<?= V::e($tr['at']) ?> UTC), wartet auf <?= V::e($tr['runtime']) ?>. Seite neu laden.</p>
    <?php else: ?>
      <p class="notice" role="<?= $tr['code'] === 'ok' ? 'status' : 'alert' ?>">Ergebnis von <?= V::e($tr['runtime']) ?> (<?= V::e($tr['at']) ?> UTC): <strong><?= V::e((string) $tr['code']) ?></strong> – <?= V::e(\BlogSite\Connect\Probes::sourceHint((string) $tr['code'])) ?></p>
      <?php if ($td): ?>
      <p class="meta">Eintrag: <?= V::e((string) ($td['rec'] ?? '')) ?> · <code><?= V::e((string) ($td['url'] ?? '')) ?></code> · <?= (int) ($td['req'] ?? 0) ?> Abruf(e)</p>
      <div class="table-wrap" role="region" aria-label="Schritte" tabindex="0"><table class="checks"><thead><tr><th>Regel</th><th>Status</th><th>Code</th><th>Abrufe</th><th>Cache</th><th>Bytes</th><th>ms</th></tr></thead><tbody>
      <?php foreach ((array) ($td['steps'] ?? []) as $st): ?><tr><td><code><?= V::e((string) $st['r']) ?></code></td><td><?= V::e((string) $st['s']) ?></td><td><?= V::e((string) $st['c']) ?></td><td><?= (int) $st['q'] ?></td><td><?= (int) $st['h'] ?></td><td><?= (int) $st['b'] ?></td><td><?= (int) $st['ms'] ?></td></tr><?php endforeach; ?>
      </tbody></table></div>
      <h3>Vorher / Nachher</h3>
      <div class="table-wrap" role="region" aria-label="Vorher und Nachher" tabindex="0"><table class="checks"><thead><tr><th></th><th>Vorher (Eintrag)</th><th>Nachher (angereichert)</th></tr></thead><tbody>
        <tr><th scope="row">Kennungen</th><td><?= V::e(json_encode($td['before']['ident'] ?? new stdClass())) ?></td><td><?= V::e(json_encode($td['after']['ident'] ?? new stdClass())) ?></td></tr>
        <tr><th scope="row">Links</th><td>–</td><td><?= (int) ($td['after']['refs'] ?? 0) ?></td></tr>
        <tr><th scope="row">Felder</th><td>–</td><td><?= V::e(implode(', ', (array) ($td['after']['fields'] ?? [])) ?: '–') ?></td></tr>
        <tr><th scope="row">Titel</th><td><?= V::e((string) ($td['rec'] ?? '')) ?></td><td><?= V::e((string) ($td['after']['title'] ?? '')) ?></td></tr>
      </tbody></table></div>
      <?php if (!empty($td['prov'])): ?><p class="meta">Herkunft: <?= V::e(implode(' · ', (array) $td['prov'])) ?></p><?php endif; ?>
      <?php endif; ?>
    <?php endif; ?></section>
  <?php endif; ?>

  <?php if (!empty($canManage)): ?>
    <?php if (!$wizard): ?><p><a class="btn btn-primary" href="<?= $base ?>?tab=anreicherung&amp;wizard=1">Neue Regel (Assistent)</a></p><?php else: ?>
    <h2><?= $edit !== '' ? 'Regel bearbeiten' : 'Neue Regel' ?></h2>
    <?php if (is_array($draft ?? null) && isset($_GET['wizard'])): ?>
      <section aria-labelledby="anr-prev"><h3 id="anr-prev">Prüfung</h3>
      <?php if ($draft['error']): ?><p class="notice" role="alert"><?= V::e($draft['error']) ?></p><?php else: ?><p class="notice" role="status">Die Regel ist gültig. Gespeichert wird als neue Catalog-Version, die Regel bleibt deaktiviert.</p><?php endif; ?>
      <pre><?= V::e(json_encode($draft['rule'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?></pre>
      <?php if (!$draft['error']): ?><form method="post" action="/admin/catalogs/anr-speichern" class="inline"><?= $hidden ?><button class="btn btn-primary" type="submit">Speichern</button></form><?php endif; ?></section>
    <?php endif; ?>
    <form method="post" action="/admin/catalogs/anr-vorschau" class="stack"><?= $hidden ?><input type="hidden" name="rule" value="<?= V::e($edit) ?>">
      <fieldset><legend>1. Was soll passieren?</legend>
        <p><label>Typ <select class="field" name="type"><?php foreach ($types as $t => $l): ?><option value="<?= $t ?>"<?= ($cur['type'] ?? '') === $t ? ' selected' : '' ?>><?= V::e($l) ?></option><?php endforeach; ?></select></label></p>
        <p><label>Kennung der Regel (a–z, 0–9, Bindestrich) <input class="field" name="rule_id" required maxlength="39" pattern="[a-z][a-z0-9\-]{1,38}" value="<?= $p('id') ?>"<?= $edit !== '' ? ' readonly' : '' ?>></label> <label>Name <input class="field" name="name" required maxlength="120" value="<?= $p('name') ?>"></label></p></fieldset>
      <fieldset><legend>2. Eingabe und Quelle</legend>
        <p><label>Eingabefeld <input class="field" name="field" required maxlength="40" value="<?= V::e((string) ($cur['input']['field'] ?? 'canonical_url')) ?>" list="anr-fields"></label><datalist id="anr-fields"><option value="canonical_url"><option value="references"><option value="identifiers.cve"><option value="identifiers.ghsa"></datalist>
        <label>Ergebnis unter <code>enrichment.</code> <input class="field" name="target" required maxlength="20" pattern="[a-z][a-z_]{1,19}" value="<?= V::e(preg_replace('/^enrichment\./', '', (string) ($cur['output']['target'] ?? 'enrichment.article'))) ?>"></label></p>
        <p>Nur für Einträge aus: <?php foreach ($def['sources'] as $s): if (!empty($s['lookup'])) { continue; } ?><label><input type="checkbox" name="sourceIds[]" value="<?= V::e($s['id']) ?>"<?= in_array($s['id'], (array) ($cur['sourceIds'] ?? []), true) ? ' checked' : '' ?>> <?= V::e($s['name']) ?></label> <?php endforeach; ?> <span class="meta">(keine Auswahl = alle)</span></p>
        <p>Läuft nach: <?php foreach ($ids as $i): if ($i === $edit) { continue; } ?><label><input type="checkbox" name="dependsOn[]" value="<?= V::e($i) ?>"<?= in_array($i, (array) ($cur['dependsOn'] ?? []), true) ? ' checked' : '' ?>> <?= V::e($i) ?></label> <?php endforeach; ?><?= $ids ? '' : '–' ?></p>
        <p>Nur wenn <input class="field" name="when_field" aria-label="Bedingung: Feld" maxlength="40" placeholder="z. B. identifiers.cve" value="<?= V::e((string) ($cur['when']['field'] ?? '')) ?>"> <select class="field" name="when_op" aria-label="Bedingung: Operator"><option value="">(immer)</option><?php foreach (['not_empty' => 'ist nicht leer', 'empty' => 'ist leer', 'equals' => 'ist gleich', 'contains' => 'enthält'] as $o => $l): ?><option value="<?= $o ?>"<?= ($cur['when']['operator'] ?? '') === $o ? ' selected' : '' ?>><?= V::e($l) ?></option><?php endforeach; ?></select> <input class="field" name="when_value" aria-label="Bedingung: Wert" maxlength="100" value="<?= V::e((string) ($cur['when']['value'] ?? '')) ?>"></p></fieldset>
      <fieldset><legend>3. Abruf (nicht bei „Lookup-Quelle“)</legend>
        <p><label>Erlaubte Hosts (einer je Zeile, nur https)<br><textarea class="field" name="hosts" rows="3" maxlength="1000"><?= V::e(implode("\n", (array) ($cur['http']['allowedHosts'] ?? []))) ?></textarea></label></p>
        <p><label>Höchstgröße (Bytes) <input class="field" type="number" name="maxBytes" min="10000" max="1000000" value="<?= (int) ($cur['http']['maxBytes'] ?? 500000) ?>"></label> <label>Zeitlimit (s) <input class="field" type="number" name="timeout" min="1" max="30" value="<?= (int) ($cur['http']['timeoutSeconds'] ?? 20) ?>"></label> <label>Weiterleitungen <input class="field" type="number" name="maxRedirects" min="0" max="3" value="<?= (int) ($cur['http']['maxRedirects'] ?? 2) ?>"></label></p></fieldset>
      <fieldset><legend>4a. Extraktion (Artikel/Referenz)</legend>
        <p><?php foreach ($fx as $k => $l): ?><label><input type="checkbox" name="extract[]" value="<?= $k ?>"<?= !empty($cur['extract'][$k]) ? ' checked' : '' ?>> <?= V::e($l) ?></label> <?php endforeach; ?></p>
        <p>Kennungen erkennen: <?php foreach (['cve' => 'CVE', 'ghsa' => 'GHSA', 'cwe' => 'CWE', 'mitre_attack' => 'ATT&CK'] as $k => $l): ?><label><input type="checkbox" name="identifiers[]" value="<?= $k ?>"<?= in_array($k, (array) ($cur['extract']['identifiers'] ?? []), true) ? ' checked' : '' ?>> <?= V::e($l) ?></label> <?php endforeach; ?></p></fieldset>
      <fieldset><legend>4b. JSON-Schnittstelle</legend>
        <p><label>Adresse mit genau einem <code>{key}</code> <input class="field" name="url" maxlength="300" value="<?= $p('url') ?>"></label></p>
        <p><label>Listenpfad <input class="field" name="items" maxlength="100" value="<?= V::e((string) ($cur['rules']['items'] ?? '')) ?>"></label></p>
        <p><label>Feldzuordnung (je Zeile <code>feld=pfad</code>)<br><textarea class="field" name="map" rows="3" maxlength="1000"><?php foreach ((array) ($cur['rules']['map'] ?? []) as $k => $pp) { echo V::e($k . '=' . $pp . "\n"); } ?></textarea></label></p></fieldset>
      <fieldset><legend>4c. Lookup-Quellen</legend>
        <p><label>Je Zeile <code>catalog-id/quellen-id</code><br><textarea class="field" name="lookups" rows="2" maxlength="1000"><?php foreach ((array) ($cur['lookupSources'] ?? []) as $l) { echo V::e($l['catalogId'] . '/' . $l['sourceId'] . "\n"); } ?></textarea></label></p></fieldset>
      <fieldset><legend>5. Grenzen</legend>
        <p><label>Höchstens je Lauf <input class="field" type="number" name="maxPerRun" min="1" max="100" value="<?= (int) ($cur['limits']['maxPerRun'] ?? 30) ?>"></label> <label>Zwischenspeicher (Tage) <input class="field" type="number" name="cacheDays" min="1" max="30" value="<?= (int) ($cur['limits']['cacheDays'] ?? 7) ?>"></label> <label>Pause zwischen Abrufen (ms) <input class="field" type="number" name="minIntervalMs" min="0" max="60000" value="<?= (int) ($cur['limits']['minIntervalMs'] ?? 2000) ?>"></label></p></fieldset>
      <p><button class="btn btn-primary" type="submit">Prüfen und JSON ansehen</button> <a class="btn" href="<?= $base ?>?tab=anreicherung">Abbrechen</a></p>
    </form>
    <?php endif; ?>
  <?php endif; ?>
<?php endif; ?>
