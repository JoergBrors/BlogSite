<?php
use BlogSite\View as V;
$ov = $ov ?? ['v2' => [], 'v1' => []];
$hidden = '<input type="hidden" name="csrf" value="' . V::e($csrf) . '">';
$libIcons = ['article' => '▤', 'shield' => '◈', 'laptop' => '▭', 'cloud' => '☁', 'network' => '⌘', 'book' => '❖', 'scale' => '⚖', 'json' => '{}'];
?>
<h1>Anreicherung</h1>
<?= V::render('_admin-nav', ['active' => 'anreicherung']) ?>
<?= V::render('_flash', ['message' => $message ?? null, 'ok' => $ok ?? true]) ?>
<p class="meta">Zentrale Verwaltung der regelbasierten Anreicherung (SchemaVersion 2). Die Regeln selbst pflegst du je Catalog im Reiter „Anreicherung“. Abgerufen wird ausschließlich am Agent.</p>

<section aria-labelledby="h-ov">
  <h2 id="h-ov">Catalogs mit Anreicherung</h2>
  <?php if (!$ov['v2']): ?>
    <p class="meta">Noch kein Catalog mit SchemaVersion 2. Lege unten aus einem V1-Catalog eine V2-Kopie an oder importiere eine V2-Datei.</p>
  <?php else: ?>
  <div class="table-wrap" role="region" aria-label="Catalogs mit Anreicherung" tabindex="0"><table class="checks">
    <thead><tr><th>Catalog</th><th>Sichtbarkeit</th><th>Anreicherung</th><th>Regeln aktiv</th><th>7 Tage ok / Fehler</th><th>Letzter Lauf</th></tr></thead>
    <tbody>
    <?php foreach ($ov['v2'] as $r): ?>
      <tr>
        <td><a href="/admin/catalogs/<?= V::e($r['key']) ?>?tab=anreicherung"><strong><?= V::e($r['name']) ?></strong></a><br><span class="meta"><?= V::e($r['key']) ?><?= $r['enabled'] ? '' : ' · Catalog aus' ?><?= !empty($r['is_template']) ? ' · aktive Vorlage (nicht öffentlich gelistet)' : '' ?></span></td>
        <td><?= V::e($r['visibility']) ?></td>
        <td><strong><?= $r['on'] ? 'an' : 'aus' ?></strong></td>
        <td><?= (int) $r['active'] ?> von <?= (int) $r['rules'] ?></td>
        <td><?= (int) $r['ok'] ?> / <?= (int) $r['failed'] ?></td>
        <td><?= $r['last_at'] ? V::e(substr((string) $r['last_at'], 0, 16)) . ' UTC' : '<span class="meta">noch kein Lauf</span>' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</section>

<?php if (!empty($summary)): ?>
<?= V::render('_enrich-monitor', ['en' => $summary, 'heading' => 'Monitoring (alle Catalogs)', 'sid' => '-central']) ?>
<?php endif; ?>

<?php if (!empty($act)): ?>
<section class="mc-card" aria-labelledby="h-bf">
  <h2 id="h-bf">Bestand und Nachlauf</h2>
  <p class="meta">Zählt nur, was zentral gespeichert ist. „Ohne Ergebnis“ sind Datensätze, für die noch keine Regel erfolgreich war. Ein Nachlauf stößt den Agent einmalig an und ist nach oben begrenzt; er läuft nie automatisch, und private Catalogs bleiben am Agent.</p>
  <?php $cov = $cov ?? []; if (!$ov['v2']): ?><p class="meta">Noch kein Catalog mit Anreicherung.</p><?php else: ?>
  <?php foreach ($ov['v2'] as $r): $c = $cov[$r['key']] ?? ['records' => 0, 'missing' => 0, 'rules' => []]; ?>
  <div class="enr-cov">
    <h3><?= V::e($r['name']) ?> <span class="meta">· <?= V::e($r['key']) ?></span></h3>
    <p><?= (int) $c['records'] ?> Datensätze, davon <strong><?= (int) $c['missing'] ?> ohne Ergebnis</strong>.</p>
    <?php if ($c['rules']): ?>
    <div class="table-wrap"><table class="table">
      <caption class="sr-only">Anreicherung je Regel für <?= V::e($r['name']) ?></caption>
      <thead><tr><th scope="col">Regel</th><th scope="col">Erfolgreich</th><th scope="col">Nie erfolgreich</th><th scope="col">Letzter Versuch fehlgeschlagen</th><th scope="col">Veraltet/zurückgezogen</th><th scope="col">Letzter Erfolg</th></tr></thead>
      <tbody>
      <?php foreach ($c['rules'] as $x): ?>
        <tr><th scope="row"><?= V::e($x['rule']) ?></th><td><?= (int) $x['ok'] ?></td><td><?= (int) $x['never'] ?></td><td><?= (int) $x['lastfail'] ?></td><td><?= (int) $x['stale'] ?></td><td><?= $x['last_ok'] ? V::e(substr((string) $x['last_ok'], 0, 16)) . ' UTC' : '<span class="meta">unbekannt</span>' ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php endif; ?>
    <?php if (!empty($canManage) && $r['on'] && $r['visibility'] === 'public' && $r['enabled']): ?>
    <form method="post" action="/admin/catalogs/backfill" class="inline"><?= $hidden ?><input type="hidden" name="key" value="<?= V::e($r['key']) ?>">
      <label>Höchstens <input class="field mc-short" name="limit" type="number" min="1" max="500" value="100" required> Datensätze</label>
      <button class="btn" type="submit">Nachlauf anfordern</button>
    </form>
    <?php endif; ?>
  </div>
  <?php endforeach; endif; ?>
</section>

<section class="mc-card" aria-labelledby="h-act">
  <h2 id="h-act">Aktivität</h2>
  <p class="meta">Was die Agenten gerade tun und wann sie zuletzt Regeln angewendet haben. Stand <?= V::e(gmdate('H:i:s')) ?> UTC – Seite neu laden zum Aktualisieren. Seit Agent 0.2.1 meldet der Agent die laufende Regel und den Fortschritt; ältere Agents melden nur den Abruf, und ihre Regeln erscheinen erst nach Abschluss des Laufs.</p>
  <?php foreach ($act as $a): ?>
  <div class="enr-act enr-act-<?= V::e($a['code']) ?>">
    <p><a href="/admin/catalogs/<?= V::e($a['key']) ?>?tab=anreicherung"><strong><?= V::e($a['name']) ?></strong></a> · <strong class="enr-state" role="status"><?= V::e($a['state']) ?></strong></p>
    <p class="meta"><?= V::e($a['detail']) ?></p>
    <?php if (!empty($a['progress'])): $pg = $a['progress']; ?>
    <p class="enr-prog"><progress max="<?= max(1, (int) $pg['total']) ?>" value="<?= min((int) $pg['done'], max(1, (int) $pg['total'])) ?>" aria-label="Fortschritt Regel <?= V::e($pg['rule']) ?>"><?= (int) $pg['done'] ?> von <?= (int) $pg['total'] ?></progress>
      <span class="meta">Regel <code><?= V::e($pg['rule']) ?></code> · <?= (int) $pg['done'] ?> / <?= (int) $pg['total'] ?> · <?= (int) $pg['ok'] ?> ok · <?= (int) $pg['failed'] ?> Fehler · <?= (int) $pg['requests'] ?> Abrufe · <?= (int) $pg['cacheHits'] ?> Cache</span></p>
    <?php endif; ?>
    <p class="meta">
      <?= $a['last_at'] ? 'Letzter Abruf ' . V::e(substr((string) $a['last_at'], 0, 16)) . ' UTC' : 'Noch kein Abruf' ?>
      <?= $a['next_at'] ? ' · nächster ' . V::e(substr((string) $a['next_at'], 0, 16)) . ' UTC' : '' ?>
      <?= $a['lookup_sources'] ? ' · ' . ((int) $a['open_keys'] > 0 ? (int) $a['open_keys'] . ' Lookup-Kennung(en) offen' : 'alle Lookups abgearbeitet') : '' ?>
    </p>
    <?php if ($a['rules']): ?>
    <div class="table-wrap" role="region" aria-label="Letzte Regelläufe von <?= V::e($a['name']) ?>" tabindex="0"><table class="checks">
      <thead><tr><th>Regel</th><th>Art</th><th>Letzter Lauf (UTC)</th><th>OK</th><th>Fehler</th><th>Übersprungen</th><th>Abrufe / Cache</th><th>Dauer</th></tr></thead>
      <tbody><?php foreach ($a['rules'] as $r): ?>
        <tr><td><code><?= V::e($r['rule']) ?></code><?= $r['enabled'] === false ? ' <span class="meta">(aus)</span>' : ($r['enabled'] === null ? ' <span class="meta">(entfernt)</span>' : '') ?></td><td><?= $r['kind'] === 'legacy' ? 'Legacy' : 'Universal' ?></td><td><?= V::e(substr($r['at'], 0, 16)) ?></td><td><?= (int) $r['ok'] ?></td><td><?= (int) $r['failed'] ?></td><td><?= (int) $r['skipped'] ?></td><td><?= (int) $r['requests'] ?> / <?= (int) $r['hits'] ?></td><td><?= (int) $r['ms'] ?> ms</td></tr>
      <?php endforeach; ?></tbody>
    </table></div>
    <?php else: ?><p class="meta">Noch keine Regel angewendet.</p><?php endif; ?>
  </div>
  <?php endforeach; ?>
</section>
<?php endif; ?>

<section aria-labelledby="h-lib">
  <h2 id="h-lib">Lookup-Bibliothek</h2>
  <p class="meta">Wähle eine Vorlage und den V2-Catalog, in den sie übernommen werden soll. Der Assistent prüft sie; gespeichert wird erst danach, die Regel startet deaktiviert. Die Vorlage wird kopiert: Hosts, Limits und Extraktion passt du je Catalog an, sie stehen danach in dessen JSON-Definition. Die zentrale Vorlage bleibt unverändert.</p>
  <ul class="enr-lib">
  <?php foreach ($lib as $t): ?>
    <li class="enr-tile<?= $t['available'] ? '' : ' off' ?>">
      <span class="tile" aria-hidden="true"><?= V::e($libIcons[$t['icon']] ?? '•') ?></span>
      <strong><?= V::e($t['title']) ?></strong><span class="meta"><?= V::e($t['subtitle']) ?></span>
      <?php if ($t['available'] && $ov['v2']): ?>
      <form method="get" action="/admin/anreicherung/verwenden" class="inline">
        <input type="hidden" name="tpl" value="<?= V::e($t['id']) ?>">
        <select class="field" name="catalog" aria-label="Ziel-Catalog für <?= V::e($t['title']) ?>">
          <?php foreach ($ov['v2'] as $r): ?><option value="<?= V::e($r['key']) ?>"><?= V::e($r['name']) ?></option><?php endforeach; ?>
        </select>
        <button class="btn" type="submit">Verwenden</button>
      </form>
      <?php elseif ($t['available']): ?><span class="meta">Zuerst einen V2-Catalog anlegen.</span>
      <?php else: ?><span class="meta">geplant</span><?php endif; ?>
      <?php if ($t['note'] !== ''): ?><span class="meta"><?= V::e($t['note']) ?></span><?php endif; ?>
    </li>
  <?php endforeach; ?>
  </ul>
</section>

<?php if (!empty($canManage) && ($proposals ?? [])): ?>
<section aria-labelledby="h-prop">
  <h2 id="h-prop">Offene Vorschläge (MCP)</h2>
  <p class="meta">Vorschläge ändern nichts, bis du sie übernimmst. Prüfe den Inhalt vorher; neue Quellen und Regeln starten deaktiviert.</p>
  <div class="table-wrap" role="region" aria-label="Vorschläge" tabindex="0"><table class="checks">
    <thead><tr><th>Art</th><th>Ziel</th><th>Hinweis</th><th>Größe</th><th>Entscheidung</th></tr></thead><tbody>
    <?php foreach ($proposals as $x): ?>
      <tr><td><?= $x['kind'] === 'profile' ? 'Profil' : 'Catalog' ?></td><td><?= V::e($x['target']) ?></td><td><?= V::e($x['note']) ?></td><td><?= (int) $x['size'] ?> B</td>
        <td><form method="post" action="/admin/catalogs/vorschlag-uebernehmen" class="inline"><?= $hidden ?><input type="hidden" name="pid" value="<?= (int) $x['id'] ?>"><button class="btn btn-primary" type="submit">Übernehmen</button></form>
        <form method="post" action="/admin/catalogs/vorschlag-ablehnen" class="inline"><?= $hidden ?><input type="hidden" name="pid" value="<?= (int) $x['id'] ?>"><button class="btn" type="submit">Ablehnen</button></form>
        <details><summary>Inhalt</summary><a href="/admin/anreicherung/vorschlag?id=<?= (int) $x['id'] ?>">anzeigen</a></details></td></tr>
    <?php endforeach; ?>
    </tbody></table></div>
</section>
<?php endif; ?>
<?php if (!empty($canManage) && ($migPlan ?? [])): ?>
<section aria-labelledby="h-mig">
  <h2 id="h-mig">Regeln aus Catalogs zu Master-Profilen machen</h2>
  <p class="meta">Diese Catalog-Regeln haben noch keinen Verweis auf ein globales Profil. „Migrieren“ legt je (gleiche) Regel ein Master-Profil an und setzt den Verweis; die Regeln, Hosts und der Aktivstatus im Catalog bleiben unverändert.</p>
  <div class="table-wrap" role="region" aria-label="Migrationsplan" tabindex="0"><table class="checks">
    <thead><tr><th>Catalog</th><th>Regel</th><th>Master-Profil</th></tr></thead><tbody>
    <?php foreach ($migPlan as $x): ?><tr><td><?= V::e($x['catalog']) ?></td><td><?= V::e($x['rule']) ?></td><td><?= V::e($x['profile']) ?><?= $x['isNew'] ? ' <span class="meta">(neu)</span>' : '' ?></td></tr><?php endforeach; ?>
    </tbody></table></div>
  <form method="post" action="/admin/catalogs/master-migrieren" class="stack"><?= $hidden ?><p><button class="btn btn-primary" type="submit">Jetzt migrieren</button></p></form>
</section>
<?php endif; ?>

<section aria-labelledby="h-prof">
  <h2 id="h-prof">Globale Profile verwalten</h2>
  <p class="meta">Hier definierst du Anreicherungen, die in mehreren Catalogs gelten. Catalog-spezifisches (Hosts, Limits, Zuordnung) stellst du im jeweiligen Catalog ein. Ein Catalog verweist mit ID und Version auf ein Profil und behält seine eigene, angepasste Regel; neue Profilversionen wirken erst, wenn du sie dort übernimmst. Beim Export eines Catalogs werden die verwiesenen Profile mitgeliefert; beim Import werden fehlende angelegt und abweichende als Kopie importiert.</p>
  <div class="table-wrap" role="region" aria-label="Profile" tabindex="0"><table class="checks">
    <thead><tr><th>Profil</th><th>Herkunft</th><th>Version</th><th>Verwendet von</th><?php if (!empty($canManage)): ?><th>Verwalten</th><?php endif; ?></tr></thead>
    <tbody>
    <?php foreach ($lib as $t): $custom = $t['source'] === 'custom'; $u = $used[$t['id']] ?? []; ?>
      <tr>
        <td><strong><?= V::e($t['title']) ?></strong><br><span class="meta"><?= V::e($t['id']) ?></span></td>
        <td><?= $custom ? 'eigen' : 'eingebaut (nur lesbar)' ?></td>
        <td><?= (int) ($t['version'] ?? 1) ?></td>
        <td><?= $u ? V::e(implode(', ', $u)) : '<span class="meta">–</span>' ?></td>
        <?php if (!empty($canManage)): ?>
        <td>
          <details><summary><?= $custom ? 'Bearbeiten (neue Version)' : 'Als eigenes Profil kopieren' ?></summary>
            <form method="post" action="/admin/catalogs/profil-speichern" class="stack"><?= $hidden ?>
              <label>Profil-ID <input class="field" name="pid" required maxlength="40" pattern="[a-z0-9][a-z0-9\-]{1,39}" value="<?= V::e($custom ? $t['id'] : substr($t['id'], 0, 33) . '-eigen') ?>"<?= $custom ? ' readonly' : '' ?>></label>
              <label>Titel <input class="field" name="title" required maxlength="80" value="<?= V::e($t['title']) ?>"></label>
              <label>Untertitel <input class="field" name="subtitle" maxlength="120" value="<?= V::e($t['subtitle']) ?>"></label>
              <label>Symbol <input class="field" name="icon" maxlength="20" value="<?= V::e($t['icon']) ?>"></label>
              <label>Hinweis <input class="field" name="note" maxlength="200" value="<?= V::e($t['note']) ?>"></label>
              <label>Regel (JSON, ohne Zugangsdaten) <textarea class="field" name="rule_json" rows="10" required spellcheck="false"><?= V::e(json_encode($t['rule'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?></textarea></label>
              <p><button class="btn btn-primary" type="submit">Speichern</button></p>
            </form>
          </details>
          <?php if ($custom): ?>
          <form method="post" action="/admin/catalogs/profil-loeschen" class="inline"><?= $hidden ?><input type="hidden" name="pid" value="<?= V::e($t['id']) ?>"><button class="btn btn-danger" type="submit" aria-label="Profil <?= V::e($t['title']) ?> löschen"<?= $u ? ' disabled title="Wird von Catalogs verwendet"' : '' ?>>Löschen</button></form>
          <?php endif; ?>
        </td>
        <?php endif; ?>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php if (!empty($canManage)): ?>
  <details><summary>Neues Profil anlegen</summary>
    <form method="post" action="/admin/catalogs/profil-speichern" class="stack"><?= $hidden ?>
      <label>Profil-ID <input class="field" name="pid" required maxlength="40" pattern="[a-z0-9][a-z0-9\-]{1,39}"></label>
      <label>Titel <input class="field" name="title" required maxlength="80"></label>
      <label>Untertitel <input class="field" name="subtitle" maxlength="120"></label>
      <label>Regel (JSON) <textarea class="field" name="rule_json" rows="10" required spellcheck="false">{"id":"mein-profil","name":"Mein Profil","type":"article_url","input":{"field":"canonical_url"},"http":{"method":"GET","allowedHosts":[],"allowedContentTypes":["text/html"],"maxBytes":500000,"timeoutSeconds":20,"maxRedirects":2},"limits":{"maxPerRun":30,"cacheDays":7,"minIntervalMs":2000},"extract":{"title":true,"description":true,"identifiers":["cve","ghsa"]},"output":{"target":"enrichment.mein-profil","includeProvenance":true,"persistRawBody":false}}</textarea></label>
      <p><button class="btn btn-primary" type="submit">Anlegen</button></p>
    </form>
  </details>
  <?php endif; ?>
</section>

<section aria-labelledby="h-v1">
  <h2 id="h-v1">Catalogs mit SchemaVersion 1</h2>
  <?php if (!$ov['v1']): ?><p class="meta">Keine V1-Catalogs vorhanden.</p><?php else: ?>
  <p class="meta">Diese Catalogs laufen unverändert weiter. Mit einer V2-Kopie bekommst du einen eigenen Catalog mit Anreicherung; das Original bleibt erhalten.</p>
  <div class="table-wrap" role="region" aria-label="V1-Catalogs" tabindex="0"><table class="checks">
    <thead><tr><th>Catalog</th><th>Sichtbarkeit</th><?php if (!empty($canManage)): ?><th>Als V2-Kopie</th><?php endif; ?></tr></thead>
    <tbody>
    <?php foreach ($ov['v1'] as $r): ?>
      <tr>
        <td><a href="/admin/catalogs/<?= V::e($r['key']) ?>"><strong><?= V::e($r['name']) ?></strong></a><br><span class="meta"><?= V::e($r['key']) ?></span></td>
        <td><?= V::e($r['visibility']) ?></td>
        <?php if (!empty($canManage)): ?>
        <td><form method="post" action="/admin/catalogs/v2-kopie" class="inline"><?= $hidden ?><input type="hidden" name="key" value="<?= V::e($r['key']) ?>">
          <input class="field" name="new_id" required maxlength="60" pattern="[a-z0-9][a-z0-9.\-]{2,59}" value="<?= V::e(substr($r['key'], 0, 55) . '-v2') ?>" aria-label="ID der V2-Kopie von <?= V::e($r['name']) ?>">
          <button class="btn" type="submit">Als V2-Kopie anlegen</button></form></td>
        <?php endif; ?>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</section>
