<?php
use BlogSite\Connect\ConfigService as CS;
use BlogSite\View as V;

/** @var string $typ @var array<string,string> $pre @var array<string,string> $old */
$needs = $pre['needs'];
$offer = [];
foreach ($mcpChoices as $srv) {
    if (!empty($srv['enabled'])) { foreach ((array) $srv['tools'] as $tn) { $offer[$srv['name'] . '/' . $tn] = ''; } }
}
foreach ($mcpReported as $k => $rts) { $offer[$k] ??= implode(', ', $rts); }
$activeProviders = array_values(array_filter($providers, static fn($p) => (int) $p['enabled'] === 1));
$activeRecipients = array_values(array_filter($recipientList, static fn($r) => $r['status'] === 'active'));
$blockers = [];
$plainDefault = $plainDefault ?? false;
if (!$activeRecipients && $typ !== 'mcp-worker' && !$plainDefault) { $blockers[] = 'Es gibt noch keinen aktiven Empfängerschlüssel. <a href="/admin/empfaenger">Empfänger anlegen</a>.'; }
if ($needs === 'tools' && !$offer) { $blockers[] = 'Es sind noch keine MCP-Werkzeuge bekannt. Unter <a href="/admin/pruefungen">Prüfungen</a> „MCP-Server und Werkzeuge erkennen“ ausführen oder eine <a href="/admin/agenten/mcp-quellen">MCP-Quelle</a> anlegen.'; }
?>
<h2><?= V::e(CS::COMPONENTS[$typ] ?? $typ) ?></h2>
<p class="meta"><?= V::e($pre['text']) ?> <a href="/admin/komponenten/neu?modus=assistent">Anderen Typ wählen</a></p>
<?php foreach ($blockers as $b): ?><p class="notice" role="alert"><?= $b ?></p><?php endforeach; ?>
<form method="post" action="/admin/komponenten" class="stack" data-dirty>
  <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="modus" value="assistent"><input type="hidden" name="component" value="<?= V::e($typ) ?>">
  <p><label>Name<br><input class="field" name="name" maxlength="80" required value="<?= V::e($old['name'] ?? '') ?>"></label></p>

  <?php if ($needs === 'url'): ?>
  <?php if ($feeds): ?><p><label>Bekannte Adresse<br><select class="field" name="monitor_url_pick"><option value="">– wählen oder unten eintragen –</option><?php foreach ($feeds as $f): ?><option value="<?= V::e($f) ?>"><?= V::e($f) ?></option><?php endforeach; ?></select></label></p><?php endif; ?>
  <p><label><?= $feeds ? 'Oder neue Adresse (https://…)' : 'Adresse (https://…)' ?><br><input class="field" name="monitor_url" maxlength="300" inputmode="url" value="<?= V::e($old['monitor_url'] ?? '') ?>"></label></p>
  <?php elseif ($needs === 'tools'): ?>
  <fieldset><legend>Werkzeuge (mindestens eines)</legend>
    <?php foreach ($offer as $key => $from): ?><label class="mc-check"><input type="checkbox" name="tools_pick[]" value="<?= V::e($key) ?>"> <code><?= V::e($key) ?></code><?= $from !== '' ? ' <span class="mc-help">von Runtime ' . V::e($from) . '</span>' : '' ?></label><?php endforeach; ?>
  </fieldset>
  <?php elseif ($needs === 'sources'): ?>
  <?php $catChoices = $catalogChoices ?? []; $haveCats = (array) ($old['catalogs_pick'] ?? []); ?>
  <?php if ($catChoices): ?>
  <fieldset><legend>Wissensbasis (Catalogs)</legend>
    <input type="hidden" name="catalogs_form" value="1">
    <?php foreach ($catChoices as $cc): ?><label class="mc-check"><input type="checkbox" name="catalogs_pick[]" value="<?= V::e($cc['catalog_key']) ?>"<?= in_array($cc['catalog_key'], $haveCats, true) ? ' checked' : '' ?>> <?= V::e($cc['name']) ?> <span class="mc-help"><?= (int) $cc['records'] ?> Datensätze · neuester Eintrag <?= V::e($cc['newest'] ? substr((string) $cc['newest'], 0, 10) : 'keiner') ?> · <?= ['ok' => 'Abrufe in Ordnung', 'failing' => 'Quellen mit Fehler', 'unknown' => 'noch nicht abgerufen'][$cc['health']] ?? '' ?> · <?= $cc['visibility'] === 'public' ? 'öffentlich' : 'privat – nur lokal verarbeitet' ?></span></label><?php endforeach; ?>
    <p class="mc-help">Die Recherche nutzt ausschließlich diese Catalogs. Verwaltung unter <a href="/admin/catalogs">Catalogs</a>.</p>
  </fieldset>
    <?php $rp = $rpDef ?? \BlogSite\Connect\ResearchProfile::defaults(); if (isset($old['rs_depth'])) { try { $rp = \BlogSite\Connect\ResearchProfile::validate(\BlogSite\Connect\ResearchProfile::fromForm($old)); } catch (\InvalidArgumentException) { /* Standard behalten */ } } $sel = fn(string $name, array $opts, string $cur) => '<select class="field" name="' . $name . '">' . implode('', array_map(static fn($k, $l) => '<option value="' . V::e((string) $k) . '"' . ((string) $k === $cur ? ' selected' : '') . '>' . V::e($l) . '</option>', array_keys($opts), $opts)) . '</select>'; ?>
    <input type="hidden" name="research_form" value="1">
    <p><label>Analysezeitraum<br><?= $sel('rs_period', \BlogSite\Connect\ResearchProfile::PERIOD, $rp['period']) ?></label></p>
    <p><label class="mc-check"><input type="checkbox" name="rs_deeplinks" value="1"<?= !empty($rp['deepLinks']) ? ' checked' : '' ?>> Technische Referenzlinks vertiefen (nur Hosts, die der Catalog freigibt)</label></p>
    <?php if (isset($modus)): ?>
    <p><button class="btn" type="submit" formaction="/admin/komponenten/vorschau" formnovalidate>Vorschau (Testlauf ohne KI)</button></p>
    <?php $pv = $preview ?? null; if (is_array($pv)): ?>
    <div class="mc-panel" id="wiz-vorschau" role="status"><h4>Vorschau</h4>
      <ul>
        <?php if (!empty($pv['warning'])): ?><li role="alert"><strong>Achtung, wenig Daten:</strong> <?= V::e((string) $pv['warning']) ?></li><?php endif; ?>
        <li><strong><?= (int) $pv['items'] ?></strong> Einträge im Zeitraum (<?= (int) $pv['facts'] ?> Fakten, <?= (int) $pv['evidence'] ?> Belege)<?= $pv['titles'] ? ': ' . V::e(implode(' · ', array_map(static fn($t) => mb_substr($t, 0, 60), $pv['titles']))) : '' ?></li>
        <li>Ergebnis: <?= ['none' => 'keine neuen Einträge – es würde nichts erzeugt und keine KI aufgerufen', 'rules' => 'regelbasierter Bericht ohne KI', 'ai' => 'KI-Analyse nötig (Modus laut Auswahl)'][$pv['outcome']] ?></li>
        <li>Geschätzte Eingabe-Token: <?= (int) $pv['tokensEst'] ?> <span class="mc-help">(Schätzung, ca. 4 Zeichen je Token; kein Messwert)</span></li>
        <li>Kosten: <?php if ($pv['outcome'] !== 'ai'): ?>0 € – keine KI<?php elseif ($pv['measuredRuns'] > 0): ?>Preise sind nicht hinterlegt, daher keine Hochrechnung. Gemessen aus <?= (int) $pv['measuredRuns'] ?> früheren KI-Läufen: Ø <?= V::e(number_format($pv['measuredAvgCents'] / 100, 2, ',', '.')) ?> €, höchstens <?= V::e(number_format($pv['measuredMaxCents'] / 100, 2, ',', '.')) ?> € je Lauf<?php else: ?><strong>nicht verfügbar</strong> – Preise sind nicht hinterlegt und es gibt noch keine gemessenen KI-Läufe<?php endif; ?>. Das Höchstbudget (<?= V::e(number_format((float) $pv['budgetEur'], 2, ',', '.')) ?> €) begrenzt die Ausführung am Agent.</li>
      </ul>
      <p class="mc-help">Die Vorschau liest nur die Wissensbasis, ruft keine KI auf und speichert nichts.</p>
    </div>
    <?php endif; ?>
    <?php else: ?>
    <p class="mc-help">Die Recherche liest nur gespeicherte Einträge, Fakten und Belege der gewählten Catalogs – kein erneutes Abrufen. Kostenschätzung: <strong>nicht verfügbar</strong>; das Höchstbudget begrenzt die Ausführung.</p>
    <?php endif; ?>
  <?php else: ?><p class="notice" role="alert">Noch keine aktiven Catalogs. Unter <a href="/admin/catalogs">Catalogs</a> eine Vorlage übernehmen und aktivieren.</p><?php endif; ?>
  <?php endif; ?>

  <p><label>Wie oft?<br><select class="field" name="schedule_preset">
    <?php foreach (['manual' => 'Nur manuell starten', 'h1' => 'Stündlich', 'd7' => 'Täglich um 07:00', 'w1' => 'Montags um 07:00'] as $k => $l): ?><option value="<?= $k ?>"<?= $pre['schedule'] === $k ? ' selected' : '' ?>><?= V::e($l) ?></option><?php endforeach; ?></select></label></p>

  <?php if (isset($rp, $sel)): ?>
  <h4>Recherche-Aufgabe: Typ, Tiefe, Ausführung und Artikel</h4>
    <p><label>Recherchetyp<br><?= str_replace('<select class="field" name="rs_type"', '<select class="field" data-rs-tasks="' . V::e((string) json_encode(\BlogSite\Connect\ResearchProfile::tasks(), JSON_UNESCAPED_UNICODE)) . '" name="rs_type"', $sel('rs_type', \BlogSite\Connect\ResearchProfile::TYPES, $rp['type'])) ?></label></p>
    <p><label>Analysetiefe<br><?= $sel('rs_depth', \BlogSite\Connect\ResearchProfile::DEPTH, $rp['depth']) ?></label></p>
    <p><label>Kosten- und Ausführungsmodus<br><?= $sel('rs_mode', \BlogSite\Connect\ResearchProfile::MODE, $rp['mode']) ?></label><span class="mc-help">Batch (halber Preis, Ergebnis nach Minuten bis 24 Stunden) gibt es mit „openai“ ohne eigenes Gateway und ohne KI-Websuche; sonst läuft der Bericht live. „Ausschließlich Batch“ meldet dann einen Fehler statt live zu laufen.</span></p>
    <p><label>Höchstbudget je Lauf (€)<br><input class="field" name="rs_budget" inputmode="decimal" maxlength="6" value="<?= V::e((string) $rp['budgetEur']) ?>"></label></p>
    <p><label>Ergebnis<br><?= $sel('rs_output', \BlogSite\Connect\ResearchProfile::OUTPUT, $rp['output']) ?></label></p>
    <p><label class="mc-check"><input type="checkbox" name="rs_article" value="1"<?= !empty($rp['asResearch']) ? ' checked' : '' ?>> Ergebnis als Artikel in „KI-Recherche“ verwenden (weiter nur nach manueller Freigabe)</label></p>
    <p><label>Artikel-Verhalten<br><?= $sel('rs_article_mode', \BlogSite\Connect\ResearchProfile::ARTICLE_MODE, $rp['articleMode'] ?? 'new') ?></label><span class="mc-help">Gilt für Zeitplan, „Jetzt ausführen“ und den MCP-Server. Veröffentlicht wird immer erst nach manueller Freigabe.</span></p>
    <p><label>Namensvorlage der Artikeladresse (leer = Standard)<br><input class="field" name="rs_slug" maxlength="80" autocomplete="off" spellcheck="false" data-slug-in data-key="<?= V::e((string) ($wkey ?? '')) ?>" data-vars="<?= V::e((string) json_encode(array_keys(\BlogSite\Connect\ResearchProfile::SLUG_VARS))) ?>" data-stable="<?= V::e((string) json_encode(\BlogSite\Connect\ResearchProfile::SLUG_STABLE)) ?>" placeholder="<?= V::e(\BlogSite\Connect\ResearchProfile::slugTemplateOf($rp)) ?>" value="<?= V::e((string) ($rp['slugTemplate'] ?? '')) ?>"></label>
    <span class="mc-help">Platzhalter einfügen: <?php foreach (\BlogSite\Connect\ResearchProfile::SLUG_VARS as $pv => $pl): ?><button class="btn" type="button" data-slug-add="{<?= V::e($pv) ?>}" title="<?= V::e($pl) ?>">{<?= V::e($pv) ?>}</button> <?php endforeach; ?></span>
    <span class="mc-help" role="status" aria-live="polite">Vorschau der Adresse: <strong data-slug-out><?= V::e(\BlogSite\Connect\ResearchProfile::slug($rp, (string) ($wkey ?? 'komponente'), 'Beispiel-Titel', new \DateTimeImmutable('now', new \DateTimeZone('UTC')))) ?></strong> <span data-slug-warn></span></span>
    <span class="mc-help">Neuer Artikel: Standard ist der Titel. Aktualisieren/ersetzen: die Adresse muss stabil bleiben, erlaubt sind nur {komponente}, {typ} und {jahr}; Standard ist {komponente}.</span></p>
    <p><label class="mc-check"><input type="checkbox" name="rs_web" value="1"<?= !empty($rp['webSearch']) ? ' checked' : '' ?>> Zusätzlich KI-Websuche erlauben (nur OpenAI, Google und Anthropic; weicht von „nur Catalogs“ ab)</label><span class="mc-help">Die KI darf begrenzt (je nach Tiefe 2–8 Suchen) im Web recherchieren. Treffer sind unvertrauenswürdig, werden im Bericht mit Quellenliste und Hinweis gekennzeichnet und kosten zusätzlich (Kosten bleiben unbekannt, solange keine Preise hinterlegt sind). Den Bericht prüft weiterhin ein Mensch.</span></p>
    <p><label>Kontextform<br><?= $sel('rs_ctx', \BlogSite\Connect\ResearchProfile::CONTEXT_FORMAT, $rp['contextFormat'] ?? 'legacy') ?></label><span class="mc-help">Kompakt spart Eingabe-Token (gleiche Inhalte, kurze Bezeichner). Standard: bisherige Form.</span></p>
    <p><label>Artikel erzeugen<br><?= $sel('rs_chapters', \BlogSite\Connect\ResearchProfile::CHAPTER_MODE, $rp['chapterMode'] ?? 'off') ?></label><span class="mc-help">Kapitelweise schützt lange Artikel vor Abschneiden; nur der fehlgeschlagene Teil wird wiederholt. Bei Tiefe „ausführlich“ und „tief“ gibt es dann kein Teil-Update („Aktualisierung großer Artikel“): es wird immer der ganze Artikel erzeugt.</span></p>
    <p><label>Aktualisierung großer Artikel<br><?= $sel('rs_delta', \BlogSite\Connect\ResearchProfile::CONTEXT_DELTA, $rp['contextDelta'] ?? 'off') ?></label><span class="mc-help">Nur bei „Artikel aktualisieren“: Statt des ganzen bisherigen Artikels gehen nur die betroffenen Kapitel ans Modell; jeder 10. Lauf und jede Unsicherheit erzeugen den ganzen Artikel. Nicht bei kapitelweiser Erzeugung (Tiefe „ausführlich“ und „tief“) und nur bei „seit letztem Lauf“. Spart Eingabe, Ausgabe und Laufzeit; die Einsparung ist bis zu echten Läufen eine Schätzung.</span></p>
    <p><label>Wartezeit auf Anreicherung (Sekunden)<br><input class="field mc-short" name="rs_enrich_wait" type="number" min="0" max="120" value="<?= V::e((string) ($rp['enrichWaitSeconds'] ?? 0)) ?>"></label><span class="mc-help">Der Lauf wartet höchstens so lange auf laufende Anreicherung der Catalogs; danach startet er mit dem vorhandenen Stand und vermerkt ihn als unvollständig. 0 = nicht warten.</span></p>
    <p><label>Priorisierung der Einträge<br><select class="field" name="rs_rank"><?php foreach (['' => 'Aus (nach Datum)', 'neutral' => 'Neutral (Aktualität, Vertrauen)', 'security' => 'Sicherheit (KEV, CVSS, EPSS …)'] as $k => $l): ?><option value="<?= V::e($k) ?>"<?= ($rp['rankProfile'] ?? '') === $k ? ' selected' : '' ?>><?= V::e($l) ?></option><?php endforeach; ?></select></label><span class="mc-help">Regelbasiert ohne KI; Unbekanntes zählt nie als 0. Bei knappem Kontext kommen die höchstbewerteten Einträge zuerst.</span></p>
  <?php endif; ?>

  <p><label>KI-Anbieter<br><select class="field" name="provider_profile">
    <?php foreach ($activeProviders as $p): ?><option value="<?= V::e($p['name']) ?>"><?= V::e($p['name']) ?> (<?= V::e($p['provider']) ?>)</option><?php endforeach; ?>
    <?php $direct = $typ === 'mcp-worker'; ?>
    <option value="direct"<?= $direct ? ' selected' : '' ?>>Text direkt übernehmen (ohne KI – der KI-Client liefert den fertigen Text)</option>
    <option value="mock"<?= !$direct && !$activeProviders ? ' selected' : '' ?>>Testbetrieb (Platzhaltertext, keine KI, keine Kosten)</option></select></label>
    <?php if (!$activeProviders && !$direct): ?><span class="mc-help">Noch kein Providerprofil: unter <a href="/admin/provider">KI-Provider</a> eines anlegen.</span><?php endif; ?></p>
  <?php if ($modelChecks): ?><p><label>Modell<br><select class="field" name="model_pick"><option value="">– Standard des Anbieters –</option>
    <?php foreach ($modelChecks as $pn => $mc): if (empty($mc['models'])) { continue; } ?><optgroup label="<?= V::e($pn) ?>"><?php foreach ($mc['models'] as $mn): ?><option value="<?= V::e($mn) ?>"><?= V::e($mn) ?></option><?php endforeach; ?></optgroup><?php endforeach; ?></select></label></p><?php endif; ?>


  <input type="hidden" name="delivery_form" value="1">
  <p><label class="mc-check"><input type="checkbox" name="encrypt_results" value="1"<?= $plainDefault ? '' : ' checked' ?>> Ergebnisse mit age verschlüsseln</label>
    <span class="mc-help">Standard „aus“, wenn die Verschlüsselungs-Richtlinie Klartext erlaubt (wie bei normalen Blog-Einträgen). Klartext-Ergebnisse gehen nur in die Prüfung und werden nie veröffentlicht.</span></p>
  <?php if ($activeRecipients): ?><fieldset><legend><?= $typ === 'mcp-worker' ? 'Optional: Ergebnisse verschlüsselter Aufträge verschlüsseln für' : 'Ergebnisse verschlüsseln für' ?></legend>
    <?php foreach ($activeRecipients as $r): ?><label class="mc-check"><input type="checkbox" name="recipient_ids[]" value="<?= (int) $r['id'] ?>" checked> <?= V::e($r['name']) ?></label><?php endforeach; ?></fieldset><?php endif; ?>

  <details class="help"><summary>Aufgabe und Anweisungen anpassen (Vorschlag ist vorausgefüllt)</summary>
    <p><label>Aufgabe<br><input class="field" name="task" maxlength="200" required value="<?= V::e($old['task'] ?? $pre['task']) ?>"></label></p>
    <p><label>Anweisungen<br><textarea class="field" name="instructions" rows="6" maxlength="8000" required><?= V::e($old['instructions'] ?? $pre['instructions']) ?></textarea></label></p></details>
  <p class="mc-sticky"><button class="btn btn-primary" type="submit"<?= $blockers ? ' disabled aria-describedby="wiz-blocked"' : '' ?>>Komponente anlegen</button> <a class="btn" href="/admin/komponenten">Abbrechen</a>
    <?php if ($blockers): ?><span id="wiz-blocked" class="mc-help"><strong>Gesperrt:</strong> <?= count($blockers) ?> Voraussetzung<?= count($blockers) > 1 ? 'en fehlen' : ' fehlt' ?> – siehe Hinweis<?= count($blockers) > 1 ? 'e' : '' ?> oben.</span><?php endif; ?></p>
</form>
