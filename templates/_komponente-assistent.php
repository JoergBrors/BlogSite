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
  <?php $catChoices = $catalogChoices ?? []; $haveCats = []; ?>
  <?php if ($catChoices || $haveCats): ?>
  <fieldset><legend>Catalogs (gepflegte Quellensammlungen)</legend>
    <input type="hidden" name="catalogs_form" value="1">
    <?php foreach ($catChoices as $cc): ?><label class="mc-check"><input type="checkbox" name="catalogs_pick[]" value="<?= V::e($cc['catalog_key']) ?>"<?= in_array($cc['catalog_key'], $haveCats, true) ? ' checked' : '' ?>> <?= V::e($cc['name']) ?> <span class="mc-help"><?= $cc['visibility'] === 'public' ? 'öffentlich' : 'privat – nur lokal verarbeitet' ?></span></label><?php endforeach; ?>
    <p><label><input type="radio" name="catalog_mode" value="combine"<?= true ? ' checked' : '' ?>> Mit den einzelnen Quellen kombinieren</label>
       <label><input type="radio" name="catalog_mode" value="replace"<?= false ? ' checked' : '' ?>> Einzelne Quellen durch Catalogs ersetzen</label></p>
    <p class="mc-help">Der Agent holt die Einträge der aktiven Quellen und gibt sie als unvertrauenswürdige Daten an die Recherche. Verwaltung unter <a href="/admin/catalogs">Catalogs</a>.</p>
  </fieldset>
  <?php else: ?><p class="mc-help">Noch keine aktiven Catalogs. Unter <a href="/admin/catalogs">Catalogs</a> eine Vorlage übernehmen und aktivieren.</p><?php endif; ?>
  <?php if ($knownSources): ?><fieldset><legend>Quellen</legend>
    <?php foreach ($knownSources as $su): ?><label class="mc-check"><input type="checkbox" name="sources_pick[]" value="<?= V::e($su) ?>"> <code><?= V::e($su) ?></code></label><?php endforeach; ?></fieldset><?php endif; ?>
  <p><label>Neue Quelle (https://…, optional)<br><input class="field" name="sources" maxlength="300" inputmode="url"></label></p>
  <?php endif; ?>

  <p><label>Wie oft?<br><select class="field" name="schedule_preset">
    <?php foreach (['manual' => 'Nur manuell starten', 'h1' => 'Stündlich', 'd7' => 'Täglich um 07:00', 'w1' => 'Montags um 07:00'] as $k => $l): ?><option value="<?= $k ?>"<?= $pre['schedule'] === $k ? ' selected' : '' ?>><?= V::e($l) ?></option><?php endforeach; ?></select></label></p>

  <p><label>KI-Anbieter<br><select class="field" name="provider_profile">
    <?php foreach ($activeProviders as $p): ?><option value="<?= V::e($p['name']) ?>"><?= V::e($p['name']) ?> (<?= V::e($p['provider']) ?>)</option><?php endforeach; ?>
    <?php $direct = $typ === 'mcp-worker'; ?>
    <option value="direct"<?= $direct ? ' selected' : '' ?>>Text direkt übernehmen (ohne KI – der KI-Client liefert den fertigen Text)</option>
    <option value="mock"<?= !$direct && !$activeProviders ? ' selected' : '' ?>>Testbetrieb (Platzhaltertext, keine KI, keine Kosten)</option></select></label>
    <?php if (!$activeProviders && !$direct): ?><span class="mc-help">Noch kein Providerprofil: unter <a href="/admin/provider">KI-Provider</a> eines anlegen.</span><?php endif; ?></p>
  <?php if ($modelChecks): ?><p><label>Modell<br><select class="field" name="model_pick"><option value="">– Standard des Anbieters –</option>
    <?php foreach ($modelChecks as $pn => $mc): if (empty($mc['models'])) { continue; } ?><optgroup label="<?= V::e($pn) ?>"><?php foreach ($mc['models'] as $mn): ?><option value="<?= V::e($mn) ?>"><?= V::e($mn) ?></option><?php endforeach; ?></optgroup><?php endforeach; ?></select></label></p><?php endif; ?>

  <input type="hidden" name="web_search_form" value="1">
  <p><label class="mc-check"><input type="checkbox" name="web_search" value="1"> Google-Websuche für aktuelle Informationen nutzen</label>
    <span class="mc-help">Nur bei Provider Google wirksam: Das Modell sucht selbst im Web, der Entwurf bekommt ein Quellenverzeichnis. Suchanfragen werden zusätzlich berechnet.</span></p>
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
