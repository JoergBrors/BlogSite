<?php
use BlogSite\View as V;

$scopes = \BlogSite\Mcp\Tokens::SCOPES;
/** Werkzeuge nach Themen (ADR-UX-007: Hilfe einklappbar; ADR-UX-006: Eingaben im Dialog). */
$themeOf = ['research_list_components' => 'Recherche', 'research_get_knowledge' => 'Recherche', 'knowledge_get_item' => 'Recherche', 'knowledge_search_documents' => 'Recherche', 'catalog_capabilities' => 'Anreicherung lesen', 'engineering_start' => 'Engineering', 'engineering_status' => 'Engineering', 'engineering_list' => 'Engineering', 'engineering_adopt' => 'Engineering', 'engineering_dispatch' => 'Engineering', 'engineering_overview' => 'Engineering', 'source_probe' => 'Engineering', 'source_probe_result' => 'Engineering', 'draft_save' => 'Engineering', 'draft_get' => 'Engineering', 'draft_list' => 'Engineering', 'draft_validate' => 'Engineering', 'draft_diff' => 'Engineering', 'draft_submit' => 'Engineering', 'engineering_resume' => 'Engineering', 'engineering_cancel' => 'Engineering', 'quality_report_get' => 'Engineering', 'knowledge_get_document' => 'Recherche', 'research_request_run' => 'Recherche', 'catalog_validate' => 'Catalog-Verwaltung (Admin)', 'catalog_diff' => 'Catalog-Verwaltung (Admin)', 'catalog_update' => 'Catalog-Verwaltung (Admin)', 'catalog_rollback' => 'Catalog-Verwaltung (Admin)', 'catalog_lookup' => 'Catalog-Verwaltung (Admin)', 'catalog_search' => 'Catalog-Verwaltung (Admin)', 'enrichment_validate' => 'Catalog-Verwaltung (Admin)', 'enrichment_update_profile' => 'Catalog-Verwaltung (Admin)', 'enrichment_test' => 'Catalog-Verwaltung (Admin)', 'enrichment_status' => 'Catalog-Verwaltung (Admin)', 'research_admin_list_articles' => 'Recherche-Verwaltung (Admin)', 'research_admin_get_article' => 'Recherche-Verwaltung (Admin)', 'research_admin_get_component' => 'Recherche-Verwaltung (Admin)', 'research_admin_update_component' => 'Recherche-Verwaltung (Admin)', 'enrichment_list_profiles' => 'Anreicherung lesen', 'enrichment_get_profile' => 'Anreicherung lesen', 'catalog_list' => 'Anreicherung lesen', 'catalog_get' => 'Anreicherung lesen', 'enrichment_propose_profile' => 'Anreicherung vorschlagen', 'catalog_propose_change' => 'Anreicherung vorschlagen', 'article_search' => 'Artikel lesen', 'article_get_public' => 'Artikel lesen', 'article_list_topics' => 'Artikel lesen', 'article_list_categories' => 'Artikel lesen',
    'article_create_draft' => 'Entwürfe und Überarbeitung', 'article_request_revision' => 'Entwürfe und Überarbeitung', 'article_request_review' => 'Review (Prüfhinweise)',
    'job_get_status' => 'Aufträge verfolgen', 'job_get_result' => 'Aufträge verfolgen', 'job_cancel' => 'Aufträge verfolgen',
    'media_upload' => 'Bilder', 'media_upload_file' => 'Bilder', 'media_probe_file' => 'Bilder', 'media_select' => 'Bilder', 'media_probe_widget' => 'Bilder', 'media_upload_widget' => 'Bilder', 'media_list' => 'Bilder', 'article_set_cover_image' => 'Bilder', 'article_attach_media' => 'Bilder'];
$themes = ['Anreicherung lesen' => 'Zentrale Anreicherungsprofile und öffentliche Catalogs lesen (nur Konfiguration und öffentliche Daten, nie private Catalogs).', 'Anreicherung vorschlagen' => 'Änderungen an Profilen oder Catalogs vorschlagen. Ein Vorschlag ändert nichts, bis ein Mensch ihn auf der Seite Anreicherung übernimmt. Standardmäßig ausgeschaltet.', 'Catalog-Verwaltung (Admin)' => 'Nur für Administratoren mit persönlichem Token und Scope catalog:admin: prüfen, vergleichen, speichern, zurückrollen, testen. Zentrale Profile bleiben über MCP unveränderlich; Änderungen aktivieren nie etwas. Standardmäßig ausgeschaltet.', 'Engineering' => 'Nur für Administratoren mit persönlichem Token und Scope engineering:propose: Quellen prüfen lassen, Catalog-Entwürfe speichern, prüfen, vergleichen und zur Freigabe einreichen. Schreibt nur Entwürfe, aktiviert nie etwas; die Freigabe erfolgt im Cockpit. Standardmäßig ausgeschaltet.', 'Recherche-Verwaltung (Admin)' => 'Nur für Administratoren mit persönlichem Token und Scope catalog:admin: veröffentlichte KI-Recherche-Artikel vollständig lesen (mit Hinweis auf abgeschnittenen Text) und die Recherche-Einstellungen einer Komponente lesen und ändern (neue Version, Budget höchstens 10 EUR). Artikeltext wird hier nie geschrieben; Texte und Überarbeitungen laufen über die Entwurfswerkzeuge und werden von Menschen freigegeben. Standardmäßig ausgeschaltet.', 'Recherche' => 'Recherche-Komponenten auflisten, gespeichertes Wissen lesen und Läufe anstoßen; Ergebnisse prüft ein Mensch.', 'Artikel lesen' => 'Nur veröffentlichte Artikel, nur lesend.', 'Bilder' => 'Bilder hochladen (JPEG, PNG, WebP, max. 2 MB; öffentlich freigegeben) und Artikeln als Titelbild oder Textbild vorschlagen. Ein Mensch übernimmt sie bei der Freigabe oder im Editor; es wird nie automatisch veröffentlicht. Standardmäßig ausgeschaltet.', 'Entwürfe und Überarbeitung' => 'Beauftragt Entwürfe oder Überarbeitungen; das Ergebnis liegt verschlüsselt zur menschlichen Prüfung bereit. Veröffentlichte Artikel bleiben unverändert.', 'Review (Prüfhinweise)' => 'Beauftragt eine inhaltliche Prüfung (Fakten, Stil, Aufbau, Quellen); das Ergebnis sind Hinweise für Menschen.', 'Aufträge verfolgen' => 'Status, Ergebnis-Hinweis und Abbruch eigener Aufträge.'];
$dlgHead = static function (string $id, string $title): string {
    return '<div class="overlay-head"><h2 id="' . $id . '-t">' . V::e($title) . '</h2><a class="icon-btn" href="#" data-dialog-close aria-label="Dialog schließen: ' . V::e($title) . '">' . V::icon('close') . '</a></div>';
};
?>
<h1>MCP-Plattform</h1>
<?= V::render('_admin-nav', ['active' => 'mcp-plattform']) ?>
<?php if (!empty($message)): ?><p class="notice" role="<?= $ok ? 'status' : 'alert' ?>"><?= V::e($message) ?></p><?php endif; ?>
<?php if (!empty($newToken)): ?><p class="notice" role="status"><strong>Dein neues Token (nur jetzt sichtbar):</strong><br><code><?= V::e($newToken) ?></code></p><?php endif; ?>

<section aria-labelledby="verbindung">
<h2 id="verbindung">1. Verbindung für KI-Clients</h2>
<p class="lead">Endpunkt: <code><?= V::e($base) ?>/mcp</code> (Streamable HTTP). KI-Clients lesen veröffentlichte Artikel, beauftragen Entwürfe, Überarbeitungen und Reviews. <strong>Eingaben sind öffentlich freigegeben</strong>; BlogSite veröffentlicht nie automatisch, Ergebnisse prüft ein Mensch.</p>
<details class="help"><summary>Hilfe: Client verbinden</summary><div class="help-body"><p class="meta">Claude, ChatGPT und ähnliche Clients melden sich per OAuth an (PKCE S256); die Zustimmung erteilt eine angemeldete Person. Einfache Clients nutzen ein persönliches Token als <code>Authorization: Bearer …</code>. Welche Werkzeuge ein Client sieht, hängt vom Recht des Tokens (Scope), deiner Rolle und der Freigabe unter 3 ab. Schreibrechte (<code>drafts:write</code>) setzen die Rolle BlogSite.Author oder BlogSite.Editor voraus.</p></div></details>
</section>

<section aria-labelledby="zugang">
<h2 id="zugang">2. Zugang: Clients und Tokens</h2>
<p class="action-bar"><a class="btn btn-primary" href="#dlg-token" data-dialog-open="dlg-token">Persönliches Token erzeugen …</a><?php if ($manage): ?> <a class="btn" href="#dlg-client" data-dialog-open="dlg-client">OAuth-Client anlegen …</a><?php endif; ?></p>
<?php if ($manage): ?>
<h3>OAuth-Clients</h3>
<details class="help"><summary>Hilfe: OAuth-Clients</summary><div class="help-body"><p class="meta">Öffentliche Registrierung ist begrenzt (Tageslimit, nur bekannte Redirect-Hosts). Ein gesperrter Client kann keine neuen Anmeldungen starten.</p></div></details>
<?php if ($clients): ?><div class="table-scroll"><table class="checks"><thead><tr><th>Client</th><th>Herkunft</th><th>Status</th></tr></thead><tbody>
<?php foreach ($clients as $c): ?><tr><td><strong><?= V::e($c['name']) ?></strong><br><code><?= V::e($c['client_id']) ?></code><br><span class="meta"><?= V::e(implode(', ', (array) json_decode((string) $c['redirect_uris'], true))) ?></span></td><td><?= V::e($c['source']) ?></td>
  <td><form method="post" action="/admin/mcp-plattform/client-aus" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="client" value="<?= V::e($c['client_id']) ?>"><input type="hidden" name="on" value="<?= (int) $c['enabled'] ? '0' : '1' ?>"><button class="btn" type="submit"><?= (int) $c['enabled'] ? 'Sperren' : 'Aktivieren' ?></button></form></td></tr><?php endforeach; ?>
</tbody></table></div><?php endif; ?>
<?php endif; ?>
<h3>Tokens und Anmeldungen</h3>
<details class="help"><summary>Hilfe: Tokens</summary><div class="help-body"><p class="meta">BlogSite speichert nur einen Hash. Rollenänderungen wirken erst bei neuen Tokens – daher die kurze Laufzeit. Widerruf gilt sofort.</p></div></details>
<?php if (!$tokens): ?><p class="meta">Keine Tokens.</p><?php else: ?>
<div class="table-scroll"><table class="checks"><thead><tr><th>Art</th><th>Bezeichnung / Client</th><?php if ($manage): ?><th>Besitzer</th><?php endif; ?><th>Rechte</th><th>Ablauf</th><th>Zuletzt</th><th></th></tr></thead><tbody>
<?php foreach ($tokens as $t): ?><tr><td><?= V::e($t['kind']) ?></td><td><?= V::e((string) ($t['label'] ?? $t['client_id'])) ?></td><?php if ($manage): ?><td><code><?= V::e(substr((string) $t['owner_oid'], 0, 8)) ?></code></td><?php endif; ?>
  <td><?= V::e($t['scopes']) ?></td><td><?= V::e($t['expires_at']) ?></td><td><?= V::e((string) $t['last_used_at']) ?: '–' ?></td>
  <td><?php if ($t['revoked_at'] === null): ?><form method="post" action="/admin/mcp-plattform/token-widerruf" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="id" value="<?= (int) $t['id'] ?>"><button class="btn" type="submit">Widerrufen</button></form><?php else: ?>widerrufen<?php endif; ?></td></tr><?php endforeach; ?>
</tbody></table></div><?php endif; ?>
</section>

<?php if ($manage): ?>
<section aria-labelledby="werkzeuge">
<h2 id="werkzeuge">3. Werkzeuge nach Themen</h2>
<details class="help"><summary>Hilfe: Freigabe</summary><div class="help-body"><p class="meta">Lesewerkzeuge sind standardmäßig an. Schreibende Werkzeuge schaltest du bewusst frei. Veröffentlichen, Löschen, Rollen und Zugangsdaten gibt es über MCP nie.</p></div></details>
<?php foreach ($themes as $th => $thDesc): ?>
<h3><?= V::e($th) ?></h3><p class="meta"><?= V::e($thDesc) ?></p>
<div class="table-scroll"><table class="checks"><caption class="sr-only">Werkzeuge: <?= V::e($th) ?></caption><thead><tr><th scope="col">Werkzeug</th><th scope="col">Scope</th><th scope="col">Status</th></tr></thead><tbody>
<?php foreach ($tools as $t): if (($themeOf[$t['name']] ?? 'Sonstige') !== $th) { continue; } ?><tr><td><code><?= V::e($t['name']) ?></code><br><span class="meta"><?= V::e($t['desc']) ?></span></td><td><?= V::e($t['scope']) ?></td>
  <td><form method="post" action="/admin/mcp-plattform/werkzeug" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="tool" value="<?= V::e($t['name']) ?>"><input type="hidden" name="on" value="<?= $t['on'] ? '0' : '1' ?>"><button class="btn" type="submit"><?= $t['on'] ? 'Aktiv – abschalten' : 'Aus – einschalten' ?></button></form></td></tr><?php endforeach; ?>
</tbody></table></div>
<?php endforeach; ?>
</section>

<section aria-labelledby="auftraege">
<h2 id="auftraege">4. Aufträge und Verarbeitungsgruppe</h2>
<?php $mcpGroup = array_values(array_filter($groups, static fn($g) => (int) $g['mcp_enabled']))[0] ?? null; ?>
<?php if (!$mcpGroup): ?><p class="notice" role="status">Aufträge sind ausgeschaltet: Die schreibenden Werkzeuge liefern „nicht eingerichtet“. Zum Einschalten eine Gruppe und eine Komponente festlegen.</p>
<?php elseif (trim((string) ($mcpGroup['mcp_component'] ?? '')) !== '' && !in_array($mcpGroup['mcp_component'], array_column($components ?? [], 'workload_key'), true) && isset($components)): ?><p class="notice" role="alert"><strong>Die Komponente „<?= V::e($mcpGroup['mcp_component']) ?>“ gibt es nicht mehr.</strong> Die Runtime bricht deshalb jeden Auftrag mit „unknown_component“ ab. Wähle über „Verarbeitungsgruppe festlegen …“ eine vorhandene Komponente.</p>
<?php elseif (trim((string) ($mcpGroup['mcp_component'] ?? '')) === ''): ?><p class="notice" role="alert"><strong>Keine Komponente eingetragen.</strong> Die Gruppe „<?= V::e($mcpGroup['name']) ?>“ nimmt Aufträge an, aber die Runtime bricht jeden mit „unknown_component“ ab. Trage über „Verarbeitungsgruppe festlegen“ die Kennung der Komponente ein.</p>
<?php endif; ?>
<p class="action-bar"><a class="btn" href="#dlg-gruppe" data-dialog-open="dlg-gruppe">Verarbeitungsgruppe festlegen …</a></p>
<p class="meta">Zustände: <?= V::e(implode(', ', array_map(static fn($k, $v) => "$k $v", array_keys($counts), $counts)) ?: 'noch keine Aufträge') ?></p>
<?php if ($jobs): ?><div class="table-scroll"><table class="checks"><thead><tr><th>Auftrag</th><th>Zustand</th><th>Versuche</th><th>Angelegt</th><th></th></tr></thead><tbody>
<?php foreach ($jobs as $j): ?><tr><td><code><?= V::e(substr($j['id'], 0, 10)) ?></code> <?= V::e($j['operation']) ?><br><span class="meta"><?= V::e($j['grp']) ?></span></td><td><?= V::e($j['state']) ?><?= $j['code'] ? ' (' . V::e($j['code']) . ')' : '' ?></td><td><?= (int) $j['send_attempts'] ?></td><td><?= V::e($j['created_at']) ?></td>
  <td><form method="post" action="/admin/mcp-plattform/job" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="job" value="<?= V::e($j['id']) ?>">
    <?php if (in_array($j['code'], ['send_failed', 'send_pending'], true)): ?><button class="btn" name="act" value="resend" type="submit">Erneut senden</button><?php endif; ?>
    <?php if (in_array($j['state'], ['failed', 'poison'], true) && !in_array($j['code'], ['send_failed', 'send_pending'], true)): ?><button class="btn" name="act" value="retry" type="submit">Erneut senden</button><?php endif; ?>
    <?php if (!in_array($j['state'], ['done', 'failed', 'poison'], true)): ?><button class="btn" name="act" value="cancel" type="submit">Abbrechen</button><?php endif; ?></form></td></tr><?php endforeach; ?>
</tbody></table></div><?php endif; ?>
</section>
<?php endif; ?>

<dialog id="dlg-token" class="overlay overlay-dialog" aria-labelledby="dlg-token-t">
  <form method="post" action="/admin/mcp-plattform/token" autocomplete="off">
    <?= $dlgHead('dlg-token', 'Persönliches Token erzeugen') ?>
    <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
    <div class="dlg-body">
      <div class="fld"><label for="dlg-token-label">Bezeichnung (Pflicht)</label><input class="field" id="dlg-token-label" name="label" maxlength="60" required></div>
      <div class="fld"><label for="dlg-token-days">Gültig in Tagen (1 bis 30, mit Administrator-Scope höchstens 7)</label><input class="field mc-short" id="dlg-token-days" name="days" type="number" min="1" max="30" value="7"></div>
      <fieldset><legend>Rechte</legend>
        <label class="mc-check"><input type="checkbox" name="scope[]" value="articles:read" checked> <?= V::e($scopes['articles:read']) ?></label>
        <?php if ($canWrite): ?><label class="mc-check"><input type="checkbox" name="scope[]" value="drafts:write"> <?= V::e($scopes['drafts:write']) ?></label><?php endif; ?></fieldset>
      <p class="hint">Das Token wird nach dem Erzeugen nur einmal angezeigt.</p>
    </div>
    <div class="dlg-foot"><a class="btn" href="#" data-dialog-close>Abbrechen</a><button class="btn btn-primary" type="submit">Token erzeugen</button></div>
  </form>
</dialog>
<?php if ($manage): ?>
<dialog id="dlg-client" class="overlay overlay-dialog" aria-labelledby="dlg-client-t">
  <form method="post" action="/admin/mcp-plattform/client" autocomplete="off">
    <?= $dlgHead('dlg-client', 'OAuth-Client anlegen') ?>
    <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
    <div class="dlg-body">
      <div class="fld"><label for="dlg-client-name">Name (Pflicht)</label><input class="field" id="dlg-client-name" name="name" maxlength="80" required></div>
      <div class="fld"><label for="dlg-client-uris">Redirect-URIs (Pflicht, https, eine je Zeile)</label><textarea class="field" id="dlg-client-uris" name="uris" rows="3" required></textarea></div>
    </div>
    <div class="dlg-foot"><a class="btn" href="#" data-dialog-close>Abbrechen</a><button class="btn btn-primary" type="submit">Client anlegen</button></div>
  </form>
</dialog>
<dialog id="dlg-gruppe" class="overlay overlay-dialog" aria-labelledby="dlg-gruppe-t">
  <form method="post" action="/admin/mcp-plattform/gruppe" autocomplete="off">
    <?= $dlgHead('dlg-gruppe', 'Verarbeitungsgruppe für MCP-Aufträge') ?>
    <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
    <div class="dlg-body">
      <div class="fld"><label for="dlg-gruppe-g">Verarbeitungsgruppe</label><select class="field" id="dlg-gruppe-g" name="group"><option value="">– keine (Aufträge aus) –</option><?php foreach ($groups as $g): ?><option value="<?= (int) $g['id'] ?>"<?= (int) $g['mcp_enabled'] ? ' selected' : '' ?>><?= V::e($g['name']) ?><?= $g['queue_name'] ? '' : ' (ohne Queue)' ?></option><?php endforeach; ?></select></div>
      <div class="fld"><label class="mc-check"><input type="checkbox" name="encrypt" value="1"<?= (int) ((array_values(array_filter($groups, static fn($g) => (int) $g['mcp_enabled']))[0]['mcp_plain'] ?? 1)) === 1 ? '' : ' checked' ?>> Ergebnisse mit age verschlüsseln</label>
        <small class="hint">Aus (derzeit Standard): Ergebnisse öffentlicher MCP-Aufträge liegen als Klartext in BlogSite und sind dort direkt lesbar. Ein: wie bisher nur als Chiffrat, lokal zu entschlüsseln. Gilt nie für private Inhalte (ADR-CONNECT-013).</small></div>
      <div class="fld"><label for="dlg-gruppe-c">Komponente (Pflicht, sobald eine Gruppe gewählt ist)</label><?php $curC = (string) (array_values(array_filter($groups, static fn($g) => (int) $g['mcp_enabled']))[0]['mcp_component'] ?? ''); $keys = array_column($components ?? [], 'workload_key'); ?><select class="field" id="dlg-gruppe-c" name="component" aria-describedby="dlg-gruppe-c-h"><option value="">– keine –</option><?php foreach ($components ?? [] as $cc): ?><option value="<?= V::e($cc['workload_key']) ?>"<?= $cc['workload_key'] === $curC ? ' selected' : '' ?>><?= V::e($cc['name']) ?> (<?= V::e($cc['workload_key']) ?>)</option><?php endforeach; ?><?php if ($curC !== '' && !in_array($curC, $keys, true)): ?><option value="<?= V::e($curC) ?>" selected><?= V::e($curC) ?> (existiert nicht mehr)</option><?php endif; ?></select>
        <small id="dlg-gruppe-c-h" class="hint">Eine Komponente, die der Runtime in der Gruppe zugewiesen ist (Neue: unter „Komponenten“ → Assistent). Ohne Komponente werden Aufträge nicht ausgeführt; BlogSite speichert die Gruppe dann nicht.</small></div>
    </div>
    <div class="dlg-foot"><a class="btn" href="#" data-dialog-close>Abbrechen</a><button class="btn btn-primary" type="submit">Speichern</button></div>
  </form>
</dialog>
<?php endif; ?>
