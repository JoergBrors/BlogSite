<?php
use BlogSite\Connect\ConfigService as CS;
use BlogSite\View as V;

/** @var array<string,mixed> $def @var list<array<string,mixed>> $providers @var list<array<string,mixed>> $recipientList */
$def = $def ?? [];
$recipientList = $recipientList ?? [];
$mcpChoices = $mcpChoices ?? [];
$haveTools = (array) ($def['tools'] ?? []);
$offered = [];
$mcpReported = $mcpReported ?? [];
$modelChecks = $modelChecks ?? [];
$s = $def['schedule'] ?? ['kind' => 'manual'];
$val = static fn(string $k): string => V::e((string) ($def[$k] ?? ''));
$rtk = ($def['component'] ?? '') === 'research' ? \BlogSite\Connect\ResearchProfile::taskFor((string) ($def['research']['type'] ?? '')) : null; // Aufgabe folgt dem Recherchetyp, solange die allgemeine Vorgabe unverändert ist
$taskVal = $rtk !== null && in_array((string) ($def['task'] ?? ''), ['', \BlogSite\Connect\ResearchProfile::GENERIC_TASK], true) ? V::e($rtk['task']) : $val('task');
$insVal = $rtk !== null && ((string) ($def['instructions'] ?? '') === '' || str_starts_with((string) $def['instructions'], 'Recherchiere ausschließlich in den freigegebenen Quellen.') || str_ends_with((string) $def['instructions'], 'Nutze ausschließlich die bereitgestellten Catalog-Daten.')) ? V::e($rtk['instructions']) : $val('instructions');
$list = static fn(string $k): string => V::e(implode("\n", (array) ($def[$k] ?? [])));
$have = (array) ($def['recipients'] ?? []);
$known = array_column($recipientList, 'public_key');
$manual = array_values(array_diff($have, $known));
$wd = ['1' => 'Mo', '2' => 'Di', '3' => 'Mi', '4' => 'Do', '5' => 'Fr', '6' => 'Sa', '7' => 'So'];
?>
<section class="mc-panel" data-panel="typ" data-title="Typ" aria-labelledby="pn-typ">
  <h3 id="pn-typ">Komponententyp</h3>
  <p><label>Typ<br><select class="field" name="component"><?php foreach (CS::COMPONENTS as $ck => $cl): ?><option value="<?= V::e($ck) ?>"<?= ($def['component'] ?? 'custom') === $ck ? ' selected' : '' ?>><?= V::e($cl) ?></option><?php endforeach; ?></select></label></p>
  <p class="mc-help">Monitor-Typen (RSS/Atom, Webseite, API, Crawler) brauchen eine Ziel-URL; MCP-Typen mindestens ein Werkzeug unter „MCP-Tools“. Die Prüfung läuft serverseitig und lokal an der Runtime.</p>
  <p><label>Ziel-URL (nur Monitor-Typen, https)<br><input class="field" name="monitor_url" maxlength="300" inputmode="url" value="<?= V::e((string) ($def['monitor']['url'] ?? '')) ?>"></label></p>
  <div class="mc-grid two">
    <p><label>Themen (eines je Zeile, optional)<br><textarea class="field" name="monitor_include" rows="3"><?= V::e(implode("\n", (array) ($def['monitor']['include'] ?? []))) ?></textarea></label></p>
    <p><label>Ausschlüsse (eines je Zeile, optional)<br><textarea class="field" name="monitor_exclude" rows="3"><?= V::e(implode("\n", (array) ($def['monitor']['exclude'] ?? []))) ?></textarea></label></p>
  </div>
</section>

<section class="mc-panel" data-panel="quellen" data-title="Quellen" aria-labelledby="pn-quellen">
  <h3 id="pn-quellen">Catalogs (Informationsquellen)</h3>
  <?php $catChoices = $catalogChoices ?? []; $haveCats = (array) ($old['catalogs_pick'] ?? $def['catalogs'] ?? []); ?>
  <?php if ($catChoices || $haveCats): ?>
  <fieldset><legend>Wissensbasis (Catalogs)</legend>
    <input type="hidden" name="catalogs_form" value="1">
    <?php foreach ($catChoices as $cc): ?><label class="mc-check"><input type="checkbox" name="catalogs_pick[]" value="<?= V::e($cc['catalog_key']) ?>"<?= in_array($cc['catalog_key'], $haveCats, true) ? ' checked' : '' ?>> <?= V::e($cc['name']) ?> <span class="mc-help"><?= (int) $cc['records'] ?> Datensätze · neuester Eintrag <?= V::e($cc['newest'] ? substr((string) $cc['newest'], 0, 10) : 'keiner') ?> · <?= ['ok' => 'Abrufe in Ordnung', 'failing' => 'Quellen mit Fehler', 'unknown' => 'noch nicht abgerufen'][$cc['health']] ?? '' ?> · <?= $cc['visibility'] === 'public' ? 'öffentlich' : 'privat – nur lokal verarbeitet' ?></span></label><?php endforeach; ?>
    <p class="mc-help">Die Recherche nutzt ausschließlich diese Catalogs. Verwaltung unter <a href="/admin/catalogs">Catalogs</a>.</p>
  </fieldset>
  <?php $rpDef = isset($def['research']) ? $def['research'] : null; ?>
  <?php if (($def['component'] ?? '') === 'research' || $rpDef): ?>
    <?php $rp = ($rpDef ?? null) ?: \BlogSite\Connect\ResearchProfile::defaults(); if (isset($old['rs_depth'])) { try { $rp = \BlogSite\Connect\ResearchProfile::validate(\BlogSite\Connect\ResearchProfile::fromForm($old)); } catch (\InvalidArgumentException) { /* Standard behalten */ } } $sel = fn(string $name, array $opts, string $cur) => '<select class="field" name="' . $name . '">' . implode('', array_map(static fn($k, $l) => '<option value="' . V::e((string) $k) . '"' . ((string) $k === $cur ? ' selected' : '') . '>' . V::e($l) . '</option>', array_keys($opts), $opts)) . '</select>'; ?>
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
  <?php endif; ?>
  <?php else: ?><p class="mc-help">Noch keine aktiven Catalogs. Unter <a href="/admin/catalogs">Catalogs</a> eine Vorlage übernehmen und aktivieren.</p><?php endif; ?>
  <p class="mc-help">Externe Informationen kommen aus Catalogs (ADR-CATALOG-012). Einzelne Quellen gibt es an der Komponente nicht mehr; eine begrenzte KI-Websuche ist nur auf ausdrückliche Einstellung möglich (ADR-RESEARCH-007).</p>
</section>

<section class="mc-panel" data-panel="konfiguration" data-title="Aufgabe" aria-labelledby="pn-konfiguration">
  <h3 id="pn-konfiguration">Aufgabe und Anbieter</h3>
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
  <p><label>Anzeigename<br><input class="field" name="dname" maxlength="80" required value="<?= $val('name') ?>"></label></p>
  <p><label>Aufgabe (eine Zeile)<br><input class="field" name="task" maxlength="200" required value="<?= $taskVal ?>"></label></p>
  <p><label>Anweisungen<br><textarea class="field" name="instructions" rows="6" maxlength="8000" required><?= $insVal ?></textarea></label></p>
  <div class="mc-grid two">
    <p><label>KI-Anbieter<br><select class="field" name="provider"><?php foreach (CS::PROVIDERS as $p): ?><option value="<?= V::e($p) ?>"<?= ($def['provider'] ?? 'mock') === $p ? ' selected' : '' ?>><?= V::e($p === 'mock' ? 'mock (Testbetrieb, Platzhaltertext)' : ($p === 'direct' ? 'direct (Text direkt übernehmen, ohne KI)' : $p)) ?></option><?php endforeach; ?></select></label></p>
    <p><label>Providerprofil<br><select class="field" name="provider_profile"><option value="">– keines –</option><?php foreach ($providers as $p): if (!(int) $p['enabled']) { continue; } ?><option value="<?= V::e($p['name']) ?>"<?= ($def['provider_profile'] ?? '') === $p['name'] ? ' selected' : '' ?>><?= V::e($p['name']) ?> (<?= V::e($p['provider']) ?>)</option><?php endforeach; ?></select></label></p>
    <?php $curModel = (string) ($def['model'] ?? ''); $inList = false; ?>
    <p><label>Modell<br><select class="field" name="model_pick"><option value="">– Standard des Anbieters –</option>
      <?php foreach ($modelChecks as $pn => $mc): if (empty($mc['models'])) { continue; } ?><optgroup label="<?= V::e($pn) ?> (Runtime <?= V::e($mc['runtime']) ?>)">
        <?php foreach ($mc['models'] as $mn): if ($mn === $curModel) { $inList = true; } ?><option value="<?= V::e($mn) ?>"<?= $mn === $curModel ? ' selected' : '' ?>><?= V::e($mn) ?></option><?php endforeach; ?></optgroup>
      <?php endforeach; ?>
      <?php if ($curModel !== '' && !$inList): ?><option value="<?= V::e($curModel) ?>" selected><?= V::e($curModel) ?> (gespeichert)</option><?php endif; ?></select></label>
      <?php if (!$modelChecks): ?><span class="mc-help">Noch keine Modelle bekannt: beim KI-Provider „Modelle abrufen“ wählen, dann erscheinen sie hier.</span><?php endif; ?></p>
  </div>
  <p class="mc-help">Das Providerprofil enthält nur den Namen eines Geheimnisses. Den Schlüssel hinterlegst du lokal an der Runtime.</p>
</section>

<section class="mc-panel" data-panel="zeitplan" data-title="Zeitplan" aria-labelledby="pn-zeitplan">
  <h3 id="pn-zeitplan">Zeitplan</h3>
  <div class="mc-sched" data-sched>
    <p><label>Wie oft soll die Komponente laufen?<br>
      <select class="field" name="skind" data-sched-kind>
        <?php foreach (['manual' => 'Nur manuell', 'interval' => 'Alle X Minuten', 'daily' => 'Täglich', 'weekly' => 'Wöchentlich', 'cron' => 'Erweitert (Cron)', 'event' => 'Ereignisgesteuert'] as $k => $l): ?><option value="<?= V::e($k) ?>"<?= ($s['kind'] ?? 'manual') === $k ? ' selected' : '' ?>><?= V::e($l) ?></option><?php endforeach; ?>
      </select></label></p>
    <div data-sched-row="interval"><p><label>Alle <input class="field mc-short" name="sminutes" type="number" min="5" max="1440" value="<?= V::e((string) ($s['minutes'] ?? '')) ?>" data-sched-minutes> Minuten (mindestens 5)</label>
      <span class="mc-help" data-sched-presets> Schnellwahl: <button type="button" class="mc-btn" data-preset-min="15">15 min</button> <button type="button" class="mc-btn" data-preset-min="60">stündlich</button> <button type="button" class="mc-btn" data-preset-min="360">alle 6 Std.</button></span></p></div>
    <div data-sched-row="time"><p><label>Uhrzeit <input class="field mc-short" name="stime" maxlength="5" placeholder="08:00" value="<?= V::e((string) ($s['time'] ?? '')) ?>" data-sched-time></label></p></div>
    <div data-sched-row="weekly"><fieldset><legend>An welchen Wochentagen?</legend>
      <?php foreach ($wd as $n => $l): ?><label class="mc-check"><input type="checkbox" name="sday[]" data-sched-day value="<?= $n ?>"<?= (string) ($s['weekday'] ?? '') === (string) $n ? ' checked' : '' ?>> <?= V::e($l) ?></label> <?php endforeach; ?>
      </fieldset></div>
    <div data-sched-row="cron"><p><label>Cron-Ausdruck (fünf Felder) <input class="field" name="scron" maxlength="60" value="<?= V::e((string) ($s['cron'] ?? '')) ?>" data-sched-cron></label></p></div>
    <p><label>Zeitzone <input class="field mc-short" name="stz" maxlength="40" placeholder="Europe/Berlin" value="<?= V::e((string) ($s['timezone'] ?? '')) ?>"></label>
       <label>Nachholfenster (Minuten) <input class="field mc-short" name="catchup" type="number" min="0" max="1440" value="<?= $val('catchupMinutes') ?>"></label></p>
    <p class="mc-alert ok" data-sched-summary role="status" hidden></p>
    <p class="mc-help">Die Zusammenfassung ist eine Vorschau. Die tatsächlichen nächsten Läufe meldet die Runtime selbst; BlogSite plant und startet nichts.</p>
  </div>
</section>

<section class="mc-panel" data-panel="mcp" data-title="MCP-Tools" aria-labelledby="pn-mcp">
  <h3 id="pn-mcp">MCP-Werkzeuge</h3>
  <?php if ($mcpChoices || $mcpReported): ?>
  <fieldset><legend>Werkzeuge auswählen</legend>
    <?php foreach ($mcpChoices as $srv): if (empty($srv['enabled'])) { continue; } foreach ((array) $srv['tools'] as $tn): $key = $srv['name'] . '/' . $tn; $offered[] = $key; ?>
      <label class="mc-check"><input type="checkbox" name="tools_pick[]" value="<?= V::e($key) ?>"<?= in_array($key, $haveTools, true) ? ' checked' : '' ?>> <code><?= V::e($key) ?></code></label>
    <?php endforeach; endforeach; ?>
    <?php foreach ($mcpReported as $key => $rts): if (in_array($key, $offered, true)) { continue; } $offered[] = $key; ?>
      <label class="mc-check"><input type="checkbox" name="tools_pick[]" value="<?= V::e($key) ?>"<?= in_array($key, $haveTools, true) ? ' checked' : '' ?>> <code><?= V::e($key) ?></code> <span class="mc-help">von Runtime <?= V::e(implode(', ', $rts)) ?></span></label>
    <?php endforeach; ?></fieldset>
  <?php else: ?><p class="notice" role="status"><strong>Noch keine Werkzeuge bekannt.</strong> Unter <a href="/admin/pruefungen">Prüfungen</a> „MCP-Server und Werkzeuge erkennen“ ohne Kennung ausführen: Die Runtime meldet ihre Werkzeuge, dann erscheinen sie hier zur Auswahl. Alternativ eine <a href="/admin/agenten/mcp-quellen">MCP-Quelle</a> anlegen.</p><?php endif; ?>
  <?php $extra = array_values(array_diff($haveTools, $offered)); ?>
  <details class="help"<?= $extra ? ' open' : '' ?>><summary>Werkzeug, das nur auf dem Agenten existiert</summary>
    <p><label>Werkzeuge (Server/Werkzeug, eine je Zeile)<br><textarea class="field" name="tools" rows="3"><?= V::e(implode("\n", $extra)) ?></textarea></label></p></details>
  <p class="mc-help"><strong>Meist leer lassen.</strong> Eintrag je Zeile im Format <code>server/werkzeug</code>, z. B. <code>blog/article_search</code>; ein bloßer Name ohne Server ist ungültig. Dies sind Wünsche: Freigegeben wird ein Werkzeug erst, wenn die Runtime es lokal erlaubt.</p>
</section>

<section class="mc-panel" data-panel="sicherheit" data-title="Sicherheit und Limits" aria-labelledby="pn-sicherheit">
  <h3 id="pn-sicherheit">Ergebnisse verschlüsseln</h3>
  <?php $delivery = (string) ($def['delivery'] ?? (($plainDefault ?? false) ? 'plain' : 'encrypted')); ?>
  <input type="hidden" name="delivery_form" value="1">
  <p><label class="mc-check"><input type="checkbox" name="encrypt_results" value="1"<?= $delivery === 'encrypted' ? ' checked' : '' ?>> Ergebnisse mit age verschlüsseln (Empfänger nötig)</label></p>
  <p class="mc-help">Standard „aus“, wenn die Verschlüsselungs-Richtlinie Klartext erlaubt (wie bei normalen Blog-Einträgen, Einstellungen → Verschlüsselung). Klartext-Ergebnisse gehen weiter nur in die Prüfung und werden nie veröffentlicht; ist die Verschlüsselung in der Richtlinie wieder an, lehnt BlogSite Klartext-Ergebnisse ab. Private Inhalte gehören nur in verschlüsselte Komponenten.</p>
  <h3>Verschlüsselungsempfänger</h3>
  <?php if ($recipientList): ?>
  <fieldset><legend>Empfänger auswählen</legend>
    <?php foreach ($recipientList as $r): if ($r['status'] !== 'active' && !in_array($r['public_key'], $have, true)) { continue; } ?>
      <label class="mc-check"><input type="checkbox" name="recipient_ids[]" value="<?= (int) $r['id'] ?>"<?= in_array($r['public_key'], $have, true) ? ' checked' : '' ?>> <?= V::e($r['name']) ?> <span class="mc-help"><code><?= V::e(CS::fingerprint($r['public_key'])) ?></code><?= $r['status'] !== 'active' ? ' · stillgelegt' : '' ?></span></label><br>
    <?php endforeach; ?></fieldset>
  <?php else: ?><p class="mc-alert" role="status"><span class="t">Noch kein Empfänger angelegt.</span> <a href="/admin/empfaenger">Empfänger anlegen</a> oder unten einen öffentlichen Schlüssel eintragen. Ohne Empfänger bleibt die Komponente im Zustand „Einrichtung erforderlich“.</p><?php endif; ?>
  <p><label>Weitere öffentliche age-Schlüssel (age1…, eine je Zeile)<br><textarea class="field" name="recipients" rows="2"><?= V::e(implode("\n", $manual)) ?></textarea></label></p>
  <p class="mc-help">Ergebnisse werden lokal verschlüsselt und gehen immer in die Prüfung; Komponenten veröffentlichen nie. Private Schlüssel und Zugangsdaten gehören nicht hierher. Ein Wechsel des Empfängers muss lokal an der Runtime freigegeben werden.</p>
  <h3>Grenzen</h3>
  <div class="mc-grid two">
    <p><label>Höchstkosten je Lauf (EUR)<br><input class="field" name="cost" type="number" step="0.01" min="0" max="100" value="<?= $val('maxCostEur') ?>"></label></p>
    <p><label>Höchstlaufzeit (Sekunden)<br><input class="field" name="runtime" type="number" min="10" max="3600" value="<?= $val('maxRuntimeSeconds') ?>"></label></p>
  </div>
</section>
