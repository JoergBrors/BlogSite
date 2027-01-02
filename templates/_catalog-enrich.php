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
$lib = array_values($lib ?? \BlogSite\Catalog\EnrichmentEditor::library());
usort($lib, static fn($a, $b) => [$b['available'], $a['title']] <=> [$a['available'], $b['title']]);
$tpl = (string) ($_GET['tpl'] ?? '');
if ($cur === null && $tpl !== '') {
    foreach ($lib as $t) {
        if ($t['id'] === $tpl && $t['available']) {
            $cur = $t['rule'];
            $cur['profile'] = ['id' => $t['id'], 'version' => $t['version'] ?? 1];
            $cur['id'] = in_array($cur['id'], $ids, true) ? substr($cur['id'], 0, 33) . '-2' : $cur['id'];
            $wizard = true;
        }
    }
}
$cur ??= ['type' => 'article_url', 'limits' => ['maxPerRun' => 30, 'cacheDays' => 7, 'minIntervalMs' => 2000], 'http' => ['allowedHosts' => [], 'maxBytes' => 500000, 'timeoutSeconds' => 20, 'maxRedirects' => 2], 'extract' => ['title' => true, 'description' => true, 'articleBody' => true, 'author' => true, 'publishedAt' => true, 'updatedAt' => true, 'references' => true, 'identifiers' => ['cve', 'ghsa']], 'output' => ['target' => 'enrichment.article']];
$icons = ['article_url' => '▤', 'reference_url' => '↗', 'json_api' => '{}', 'legacy_lookup' => '◈'];
$libIcons = ['article' => '▤', 'shield' => '◈', 'laptop' => '▭', 'cloud' => '☁', 'network' => '⌘', 'book' => '❖', 'scale' => '⚖', 'json' => '{}'];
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
  <p class="meta"><a class="btn" href="<?= $base ?>/export?format=v1">Als V1 exportieren</a> Nur möglich, wenn der Catalog keine Anreicherungsregeln enthält; sonst nennt die Meldung, was V1 nicht abbilden kann.</p>
  <?php if (!empty($canManage)): ?>
  <form method="post" action="/admin/catalogs/anr-schalter" class="inline"><?= $hidden ?><input type="hidden" name="on" value="<?= !empty($en['enabled']) ? '0' : '1' ?>"><span>Anreicherung dieses Catalogs ist <strong><?= !empty($en['enabled']) ? 'eingeschaltet' : 'ausgeschaltet' ?></strong>.</span> <button class="btn" type="submit"><?= !empty($en['enabled']) ? 'Ausschalten' : 'Einschalten' ?></button></form>
  <?php endif; ?>
  <?php if (!empty($plan)) { echo V::render('_reenrich-plan', ['plan' => $plan]); } ?>
  <?php if (!empty($mon)) { echo V::render('_enrich-monitor', ['en' => $mon, 'heading' => 'Monitoring dieses Catalogs', 'sid' => '-cat', 'more' => '/admin/anreicherung']); } ?>
  <p class="meta">Grenzen je Lauf: höchstens <?= (int) ($en['execution']['maxRequestsPerRun'] ?? 60) ?> Abrufe, Tiefe <?= (int) ($en['execution']['maxDepth'] ?? 2) ?>, <?= (int) ($en['execution']['maxRunSeconds'] ?? 120) ?> s · Zwischenspeicher: <?= V::e((string) ($en['cache']['scope'] ?? 'public-global')) ?>.</p>
  <?php foreach ((array) ($warnings ?? []) as $w): ?><p class="notice" role="status">Hinweis: <?= V::e($w) ?></p><?php endforeach; ?>
  <?php if (!$rules): ?><p>Noch keine Regeln. Wähle unten eine Vorlage aus der Bibliothek oder starte den Assistenten.</p><?php else: ?>
  <h2>Lookup- und Anreicherungsregeln</h2>
  <p class="meta">Regeln laufen der Reihe nach, abhängige Regeln erst nach ihren Vorgängern.</p>
  <ul class="enr-rules" aria-label="Anreicherungsregeln">
  <?php foreach ($rules as $r): $on = !empty($r['enabled']); ?>
    <li class="enr-rule">
      <span class="tile" aria-hidden="true"><?= V::e($icons[$r['type']] ?? '•') ?></span>
      <div class="enr-rule-text"><strong><?= V::e($r['name']) ?></strong><br><span class="meta"><?= V::e($types[$r['type']] ?? $r['type']) ?> · <?= V::e(!empty($r['sourceIds']) ? implode(', ', $r['sourceIds']) : 'alle Quellen') ?><?= !empty($r['dependsOn']) ? ' · nach ' . V::e(implode(', ', $r['dependsOn'])) : '' ?></span><br>
        <span class="meta"><code><?= V::e($r['input']['field']) ?></code> → <code><?= V::e($r['output']['target']) ?></code><?= !empty($r['http']['allowedHosts']) ? ' · ' . V::e(implode(', ', $r['http']['allowedHosts'])) : '' ?></span></div>
      <span class="enr-state<?= $on ? ' on' : '' ?>"><span aria-hidden="true"><?= $on ? '✓' : '⏸' ?></span> <?= $on ? 'aktiv' : 'aus' ?></span>
      <?php if (!empty($canManage)): ?><div class="enr-acts"><?= $act('anr-umschalten', $r['id'], $on ? 'Deaktivieren' : 'Aktivieren') ?> <a class="btn" href="<?= $base ?>?tab=anreicherung&amp;test=<?= V::e($r['id']) ?>">Testen</a> <a class="btn" href="<?= $base ?>?tab=anreicherung&amp;edit=<?= V::e($r['id']) ?>">Bearbeiten</a> <?= $act('anr-hoch', $r['id'], '↑') ?> <?= $act('anr-runter', $r['id'], '↓') ?> <?= $act('anr-duplizieren', $r['id'], 'Duplizieren') ?> <?= $act('anr-loeschen', $r['id'], 'Löschen') ?></div><?php endif; ?>
    </li>
  <?php endforeach; ?>
  </ul>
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
    <?php if (!$wizard): ?>
    <h2>Lookup-Bibliothek</h2>
    <p class="meta">Vorkonfigurierte Anreicherungsprofile. „Verwenden“ öffnet den Assistenten mit der Vorlage; gespeichert wird erst nach der Prüfung, die Regel startet deaktiviert.</p>
    <ul class="enr-lib">
    <?php foreach ($lib as $t): ?>
      <li class="enr-tile<?= $t['available'] ? '' : ' off' ?>">
        <span class="tile" aria-hidden="true"><?= V::e($libIcons[$t['icon']] ?? '•') ?></span>
        <strong><?= V::e($t['title']) ?></strong><span class="meta"><?= V::e($t['subtitle']) ?></span>
        <?php if ($t['available']): ?><a class="btn" href="<?= $base ?>?tab=anreicherung&amp;tpl=<?= V::e($t['id']) ?>" aria-label="<?= V::e($t['title']) ?> verwenden">Verwenden</a><?php else: ?><span class="meta">geplant</span><?php endif; ?>
        <?php if ($t['note'] !== ''): ?><span class="meta"><?= V::e($t['note']) ?></span><?php endif; ?>
      </li>
    <?php endforeach; ?>
    </ul>
    <p><a class="btn btn-primary" href="<?= $base ?>?tab=anreicherung&amp;wizard=1">Neue Regel (Assistent)</a></p>
    <?php else:
      $hasDraft = is_array($draft ?? null) && isset($_GET['wizard']);
      $steps = ['Typ', 'Quelle', 'Extraktion', 'Limits', 'JSON'];
      $ctype = (string) ($cur['type'] ?? 'article_url');
      $radios = ['article_url' => 'Originalartikel laden', 'reference_url' => 'Referenzlinks vertiefen', 'json_api' => 'JSON-API abfragen', 'legacy_lookup' => 'CVE – bestehender Lookup', 'legacy_lookup_ghsa' => 'GHSA – bestehender Lookup', 'legacy_lookup_adv' => 'ADV – bestehender Lookup'];
      $curField = (string) ($cur['input']['field'] ?? ''); $curRadio = $ctype === 'legacy_lookup' && $curField === 'identifiers.ghsa' ? 'legacy_lookup_ghsa' : ($ctype === 'legacy_lookup' && $curField === 'identifiers.adv' ? 'legacy_lookup_adv' : $ctype);
    ?>
    <section class="enr-wiz" data-wizard data-start="<?= $hasDraft ? 5 : 1 ?>" aria-labelledby="wz-h">
    <h2 id="wz-h"><?= $edit !== '' ? 'Regel bearbeiten' : 'Neue Anreicherungsregel' ?></h2>
    <ol class="wz-steps" aria-label="Schritte"><?php foreach ($steps as $i => $l): ?><li data-step-label="<?= $i + 1 ?>"><?= V::e($l) ?></li><?php endforeach; ?></ol>
    <form method="post" action="/admin/catalogs/anr-vorschau" class="stack"><?= $hidden ?><input type="hidden" name="rule" value="<?= V::e($edit) ?>"><?php if (!empty($cur['profile']['id'])): ?><input type="hidden" name="profile_id" value="<?= V::e($cur['profile']['id']) ?>"><input type="hidden" name="profile_version" value="<?= (int) $cur['profile']['version'] ?>"><?php endif; ?>
      <fieldset data-step="1"><legend>1 · Typ</legend>
        <?php if (!empty($cur['profile']['id'])): ?><p class="meta">Basiert auf dem globalen Profil „<?= V::e($cur['profile']['id']) ?>“ (Version <?= (int) $cur['profile']['version'] ?>). Deine Änderungen gelten nur für diesen Catalog.</p><?php endif; ?>
        <p><label>Bezeichnung <input class="field" name="name" required maxlength="120" value="<?= $p('name') ?>"></label>
        <label>Kennung der Regel (a–z, 0–9, Bindestrich) <input class="field" name="rule_id" required maxlength="39" pattern="[a-z][a-z0-9\-]{1,38}" value="<?= $p('id') ?>"<?= $edit !== '' ? ' readonly' : '' ?>></label></p>
        <div role="radiogroup" aria-label="Was soll die Regel tun?"><p><strong>Was soll die Regel tun?</strong></p>
        <?php foreach ($radios as $v => $l): ?><p><label><input type="radio" name="type" value="<?= $v ?>"<?= $curRadio === $v ? ' checked' : '' ?>> <?= V::e($l) ?></label></p><?php endforeach; ?></div></fieldset>
      <fieldset data-step="2"><legend>2 · Quelle</legend>
        <p><label>Eingabefeld <input class="field" name="field" maxlength="40" value="<?= V::e((string) ($cur['input']['field'] ?? '')) ?>" list="anr-fields"></label><datalist id="anr-fields"><option value="canonical_url"><option value="references"><option value="identifiers.cve"><option value="identifiers.ghsa"></datalist>
        <label>Ergebnis unter <code>enrichment.</code> <input class="field" name="target" required maxlength="20" pattern="[a-z][a-z_]{1,19}" value="<?= V::e(preg_replace('/^enrichment\./', '', (string) ($cur['output']['target'] ?? 'enrichment.article'))) ?>"></label></p>
        <p>Nur für Einträge aus: <?php foreach ($def['sources'] as $s): if (!empty($s['lookup'])) { continue; } ?><label><input type="checkbox" name="sourceIds[]" value="<?= V::e($s['id']) ?>"<?= in_array($s['id'], (array) ($cur['sourceIds'] ?? []), true) ? ' checked' : '' ?>> <?= V::e($s['name']) ?></label> <?php endforeach; ?> <span class="meta">(keine Auswahl = alle)</span></p>
        <p>Läuft nach: <?php foreach ($ids as $i): if ($i === $edit) { continue; } ?><label><input type="checkbox" name="dependsOn[]" value="<?= V::e($i) ?>"<?= in_array($i, (array) ($cur['dependsOn'] ?? []), true) ? ' checked' : '' ?>> <?= V::e($i) ?></label> <?php endforeach; ?><?= $ids ? '' : '–' ?></p>
        <p>Nur wenn <input class="field" name="when_field" aria-label="Bedingung: Feld" maxlength="40" placeholder="z. B. identifiers.cve" value="<?= V::e((string) ($cur['when']['field'] ?? '')) ?>"> <select class="field" name="when_op" aria-label="Bedingung: Operator"><option value="">(immer)</option><?php foreach (['not_empty' => 'ist nicht leer', 'empty' => 'ist leer', 'equals' => 'ist gleich', 'contains' => 'enthält'] as $o => $l): ?><option value="<?= $o ?>"<?= ($cur['when']['operator'] ?? '') === $o ? ' selected' : '' ?>><?= V::e($l) ?></option><?php endforeach; ?></select> <input class="field" name="when_value" aria-label="Bedingung: Wert" maxlength="100" value="<?= V::e((string) ($cur['when']['value'] ?? '')) ?>"></p>
        <div data-types="legacy_lookup legacy_lookup_ghsa legacy_lookup_adv"><p><label>Lookup-Quellen, je Zeile <code>catalog-id/quellen-id</code><br><textarea class="field" name="lookups" rows="3" maxlength="1000"><?php foreach ((array) ($cur['lookupSources'] ?? []) as $l) { echo V::e($l['catalogId'] . '/' . $l['sourceId'] . "\n"); } ?></textarea></label></p><p><label>Mehrere Quellen <select class="field" name="lookupStrategy"><?php foreach (['all' => 'alle befragen (Standard, z. B. NVD + EPSS)', 'first_found' => 'je Kennung nach dem ersten Treffer stoppen (Reihenfolge der Zeilen)', 'source_flags' => 'Merkmal „stopIfFound“ der Quellen beachten'] as $sv => $sl): ?><option value="<?= V::e($sv) ?>"<?= ((string) ($cur['lookupStrategy'] ?? 'all')) === $sv ? ' selected' : '' ?>><?= V::e($sl) ?></option><?php endforeach; ?></select></label></p></div>
        <div data-types="article_url reference_url json_api"><p><label>Erlaubte Hosts (einer je Zeile, nur https)<br><textarea class="field" name="hosts" rows="3" maxlength="1000"><?= V::e(implode("\n", (array) ($cur['http']['allowedHosts'] ?? []))) ?></textarea></label></p></div></fieldset>
      <fieldset data-step="3"><legend>3 · Extraktion</legend>
        <div data-types="article_url reference_url"><p><?php foreach ($fx as $k => $l): ?><label><input type="checkbox" name="extract[]" value="<?= $k ?>"<?= !empty($cur['extract'][$k]) ? ' checked' : '' ?>> <?= V::e($l) ?></label> <?php endforeach; ?></p>
        <p>Kennungen erkennen: <?php foreach (['cve' => 'CVE', 'ghsa' => 'GHSA', 'adv' => 'ADV', 'cwe' => 'CWE', 'mitre_attack' => 'ATT&CK'] as $k => $l): ?><label><input type="checkbox" name="identifiers[]" value="<?= $k ?>"<?= in_array($k, (array) ($cur['extract']['identifiers'] ?? []), true) ? ' checked' : '' ?>> <?= V::e($l) ?></label> <?php endforeach; ?></p></div>
        <div data-types="json_api"><p><label>Adresse mit genau einem <code>{key}</code> <input class="field" name="url" maxlength="300" value="<?= $p('url') ?>"></label></p>
        <p><label>Listenpfad <input class="field" name="items" maxlength="100" value="<?= V::e((string) ($cur['rules']['items'] ?? '')) ?>"></label></p>
        <p><label>Pagination <select class="field" name="pg_mode"><?php foreach (['' => 'keine (erste Seite, höchstens 5 Ergebnisse)', 'page' => 'Seitenzähler', 'offset' => 'Offset', 'cursor' => 'Cursor aus der Antwort'] as $pv => $pl): ?><option value="<?= V::e($pv) ?>"<?= ((string) ($cur['pagination']['mode'] ?? '')) === $pv ? ' selected' : '' ?>><?= V::e($pl) ?></option><?php endforeach; ?></select></label>
        <label>Parameter <input class="field" name="pg_param" maxlength="31" value="<?= V::e((string) ($cur['pagination']['param'] ?? '')) ?>"></label> <label>Seitengröße <input class="field" name="pg_size" inputmode="numeric" maxlength="3" value="<?= V::e((string) ($cur['pagination']['size'] ?? '')) ?>"></label> <label>Größenparameter <input class="field" name="pg_size_param" maxlength="31" value="<?= V::e((string) ($cur['pagination']['sizeParam'] ?? '')) ?>"></label> <label>Cursor-Pfad <input class="field" name="pg_cursor_path" maxlength="100" value="<?= V::e((string) ($cur['pagination']['cursorPath'] ?? '')) ?>"></label> <label>Seiten (höchstens 10) <input class="field" name="pg_max_pages" inputmode="numeric" maxlength="2" value="<?= V::e((string) ($cur['pagination']['maxPages'] ?? '')) ?>"></label> <label>Ergebnisse (höchstens 200) <input class="field" name="pg_max_results" inputmode="numeric" maxlength="3" value="<?= V::e((string) ($cur['pagination']['maxResults'] ?? '')) ?>"></label></p>
        <p><label>Feldzuordnung (je Zeile <code>feld=pfad</code>)<br><textarea class="field" name="map" rows="3" maxlength="1000"><?php foreach ((array) ($cur['rules']['map'] ?? []) as $k => $pp) { echo V::e($k . '=' . $pp . "\n"); } ?></textarea></label></p></div>
        <div data-types="legacy_lookup legacy_lookup_ghsa legacy_lookup_adv"><p class="meta">Die Extraktion übernimmt die gewählte Lookup-Quelle selbst.</p></div></fieldset>
      <fieldset data-step="4"><legend>4 · Limits</legend>
        <p><label>Höchstens je Lauf <input class="field" type="number" name="maxPerRun" min="1" max="100" value="<?= (int) ($cur['limits']['maxPerRun'] ?? 30) ?>"></label> <label>Zwischenspeicher (Tage) <input class="field" type="number" name="cacheDays" min="1" max="30" value="<?= (int) ($cur['limits']['cacheDays'] ?? 7) ?>"></label> <span data-types="article_url reference_url json_api"><label>Pause zwischen Abrufen (ms) <input class="field" type="number" name="minIntervalMs" min="0" max="60000" value="<?= (int) ($cur['limits']['minIntervalMs'] ?? 2000) ?>"></label></span></p>
        <div data-types="article_url reference_url json_api"><p><label>Höchstgröße (Bytes) <input class="field" type="number" name="maxBytes" min="10000" max="1000000" value="<?= (int) ($cur['http']['maxBytes'] ?? 500000) ?>"></label> <label>Zeitlimit (s) <input class="field" type="number" name="timeout" min="1" max="30" value="<?= (int) ($cur['http']['timeoutSeconds'] ?? 20) ?>"></label> <label>Weiterleitungen <input class="field" type="number" name="maxRedirects" min="0" max="3" value="<?= (int) ($cur['http']['maxRedirects'] ?? 2) ?>"></label></p></div></fieldset>
      <fieldset data-step="5"><legend>5 · JSON</legend>
        <?php if ($hasDraft): ?>
          <section aria-labelledby="anr-prev"><h3 id="anr-prev">Prüfung</h3>
          <?php if ($draft['error']): ?><p class="notice" role="alert"><?= V::e($draft['error']) ?></p><?php else: ?><p class="notice" role="status">Die Regel ist gültig. Gespeichert wird als neue Catalog-Version, die Regel bleibt deaktiviert.</p><?php endif; ?>
          <pre><?= V::e(json_encode($draft['rule'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?></pre>
          <?php if (!$draft['error']): ?><button class="btn btn-primary" type="submit" formaction="/admin/catalogs/anr-speichern">Speichern</button><?php endif; ?></section>
        <?php else: ?><p class="meta">„Prüfen und JSON ansehen“ validiert die Regel (Hosts, Grenzen, Abhängigkeiten) und zeigt das JSON. Erst danach kannst du speichern.</p><?php endif; ?></fieldset>
      <p class="wz-nav"><button class="btn" type="button" data-wz-prev hidden>Zurück</button> <button class="btn btn-primary" type="button" data-wz-next hidden>Weiter</button> <button class="btn btn-primary" type="submit" data-wz-submit>Prüfen und JSON ansehen</button> <a class="btn" href="<?= $base ?>?tab=anreicherung">Abbrechen</a></p>
    </form>
    <script src="/assets/js/catalog-enrich.js?v=<?= (int) @filemtime(dirname(__DIR__) . '/public/assets/js/catalog-enrich.js') ?>" defer></script>
    </section>
    <?php endif; ?>
  <?php endif; ?>
<?php endif; ?>
