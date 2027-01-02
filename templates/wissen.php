<?php
use BlogSite\View as V;

/** Knowledge Browser (ADR-CATALOG-031, M12): strikt lesend, nur öffentliche, aktivierte Catalogs. Inhalte sind unvertrauenswürdige Daten und werden nur als Text ausgegeben. */
$cats = $cats ?? [];
$sel = $sel ?? '';
$tab = $tab ?? 'uebersicht';
$tabs = ['uebersicht' => 'Übersicht', 'fakten' => 'Fakten', 'dokumente' => 'Dokumente', 'anreicherung' => 'Anreicherung', 'aenderungen' => 'Änderungen'];
$d = $data ?? [];
$more = static fn(array $d): string => !empty($d['nextOffset']) ? '<p><a class="btn" href="?catalog=' . V::e(rawurlencode((string) $d['catalog'])) . '&amp;tab=' . V::e((string) $d['tab']) . '&amp;offset=' . (int) $d['nextOffset'] . '">Weitere anzeigen</a></p>' : '';
?>
<h1>Wissensbestand</h1>
<?= V::render('_admin-nav', ['active' => 'wissen']) ?>
<p class="meta">Schreibgeschützte Sicht auf zentral gespeicherte, öffentliche Catalog-Daten: Fakten, Dokumente, Anreicherungen und Änderungen mit Herkunft. Private Catalogs erscheinen hier nie.</p>

<form method="get" action="/admin/wissen" class="inline">
  <label for="wk-catalog">Catalog</label>
  <select id="wk-catalog" name="catalog">
    <option value="">– wählen –</option>
    <?php foreach ($cats as $c): ?><option value="<?= V::e($c['key']) ?>"<?= $c['key'] === $sel ? ' selected' : '' ?>><?= V::e($c['name']) ?> (<?= V::e($c['key']) ?>)</option><?php endforeach; ?>
  </select>
  <button class="btn" type="submit">Anzeigen</button>
</form>

<?php if ($sel === ''): ?>
  <p class="meta"><?= $cats ? 'Wähle einen Catalog.' : 'Noch kein öffentlicher, aktivierter Catalog.' ?></p>
<?php else: ?>
  <nav aria-label="Bereiche" class="tabs">
    <?php foreach ($tabs as $k => $t): ?><a class="tab<?= $k === $tab ? ' is-active' : '' ?>" href="/admin/wissen?catalog=<?= V::e(rawurlencode($sel)) ?>&amp;tab=<?= V::e($k) ?>"<?= $k === $tab ? ' aria-current="page"' : '' ?>><?= V::e($t) ?></a><?php endforeach; ?>
  </nav>

  <?php if ($tab === 'uebersicht'): $s = $d['statistics'] ?? []; ?>
  <section aria-labelledby="h-wu"><h2 id="h-wu">Kennzahlen</h2>
    <div class="table-wrap"><table class="table"><caption class="sr-only">Kennzahlen des Wissensbestands</caption>
      <tbody>
        <tr><th scope="row">Datensätze</th><td><?= (int) ($s['records'] ?? 0) ?></td></tr>
        <tr><th scope="row">Anreicherungsergebnisse (ok)</th><td><?= (int) ($s['enrichments'] ?? 0) ?></td></tr>
        <tr><th scope="row">Dokumente</th><td><?= (int) ($s['documents'] ?? 0) ?></td></tr>
        <tr><th scope="row">Fakten (aktuell)</th><td><?= (int) ($s['factsCurrent'] ?? 0) ?></td></tr>
        <tr><th scope="row">Faktenkonflikte</th><td><?= (int) ($s['factConflicts'] ?? 0) ?></td></tr>
        <tr><th scope="row">Letzte Faktenänderung</th><td><?= !empty($s['lastFactUpdate']) ? V::e(substr((string) $s['lastFactUpdate'], 0, 16)) . ' UTC' : '<span class="meta">unbekannt</span>' ?></td></tr>
      </tbody></table></div>
    <?php if (!empty($s['factsByType'])): ?><p class="meta">Fakten je Typ: <?php foreach ($s['factsByType'] as $t => $n): ?><span><?= V::e((string) $t) ?> (<?= (int) $n ?>) </span><?php endforeach; ?></p><?php endif; ?>
  </section>

  <?php elseif ($tab === 'fakten'): ?>
  <section aria-labelledby="h-wf"><h2 id="h-wf">Fakten</h2>
    <?php if (empty($d['items'])): ?><p class="meta">Keine Fakten gespeichert.</p><?php else: ?>
    <p class="meta"><?= (int) $d['total'] ?> Fakten, ab <?= (int) $d['offset'] + 1 ?>.</p>
    <div class="table-wrap" role="region" aria-label="Fakten" tabindex="0"><table class="table"><caption class="sr-only">Fakten mit Herkunft und Revision</caption>
      <thead><tr><th scope="col">Typ</th><th scope="col">Schlüssel</th><th scope="col">Werte</th><th scope="col">Rev.</th><th scope="col">Status</th><th scope="col">Herkunft</th></tr></thead>
      <tbody>
      <?php foreach ($d['items'] as $f): ?>
        <tr><td><?= V::e($f['factType']) ?></td><td><?= V::e($f['naturalKey']) ?></td>
          <td><?php foreach ((array) $f['values'] as $k => $v): ?><span class="meta"><?= V::e((string) $k) ?>:</span> <?= V::e(is_scalar($v) ? (string) $v : (string) json_encode($v, JSON_UNESCAPED_UNICODE)) ?>; <?php endforeach; ?></td>
          <td><?= (int) $f['revision'] ?></td>
          <td><?= $f['conflict'] ? '<strong>Konflikt</strong>' : V::e($f['verification']) ?><?= $f['validUntil'] ? ' · gültig bis ' . V::e((string) $f['validUntil']) : '' ?></td>
          <td><span class="meta"><?= V::e((string) $f['provenance']['sourceId']) ?> · <?= V::e(substr((string) $f['provenance']['observedAt'], 0, 16)) ?> UTC</span></td></tr>
      <?php endforeach; ?>
      </tbody></table></div>
    <?= $more($d) ?>
    <?php endif; ?>
  </section>

  <?php elseif ($tab === 'dokumente'): ?>
  <section aria-labelledby="h-wd"><h2 id="h-wd">Dokumente</h2>
    <?php if (empty($d['items'])): ?><p class="meta">Keine Dokumente gespeichert.</p><?php else: ?>
    <div class="table-wrap" role="region" aria-label="Dokumente" tabindex="0"><table class="table"><caption class="sr-only">Gespeicherte Dokumente</caption>
      <thead><tr><th scope="col">Titel</th><th scope="col">Typ</th><th scope="col">Datenklasse</th><th scope="col">Rev.</th><th scope="col">Extraktion / Index</th><th scope="col">Textqualität</th><th scope="col">Abschnitte</th><th scope="col">Tabellen</th><th scope="col">Abgerufen</th></tr></thead>
      <tbody>
      <?php foreach ($d['items'] as $x): ?>
        <tr><td><?= V::e((string) $x['title']) ?><br><span class="meta"><?= V::e((string) $x['url']) ?></span></td><td><?= V::e((string) $x['type']) ?></td><td><?= V::e((string) ($x['dataClass'] ?? '')) ?: '<span class="meta">unbekannt</span>' ?></td>
          <td><?= (int) $x['revision'] ?></td><td><?= V::e((string) ($x['extractionStatus'] ?? 'unbekannt')) ?> / <?= V::e((string) ($x['indexStatus'] ?? 'unbekannt')) ?></td><td><?php $q = (array) ($x['quality'] ?? ['status' => 'unknown']); $ql = ['good' => 'gut', 'degraded' => 'eingeschränkt', 'unreliable' => 'unzuverlässig', 'empty' => 'kein Text', 'unknown' => 'nicht bewertet'][$q['status'] ?? 'unknown'] ?? 'unbekannt'; ?><?= V::e($ql) ?><?php if (!empty($q['causes'])): ?><br><span class="meta"><?= V::e(implode(', ', (array) $q['causes'])) ?><?= !empty($q['unreliablePages']) ? ' · Seiten ' . V::e(implode(', ', array_slice((array) $q['unreliablePages'], 0, 12))) : '' ?></span><?php endif; ?><?php if (!empty($x['adapterVersion'])): ?><br><span class="meta">Adapter <?= V::e((string) $x['adapterVersion']) ?></span><?php endif; ?></td><td><?= (int) $x['sections'] ?></td><td><?= (int) $x['tables'] ?></td><td><?= V::e(substr((string) $x['fetchedAt'], 0, 16)) ?> UTC</td></tr>
      <?php endforeach; ?>
      </tbody></table></div>
    <?= $more($d) ?>
    <?php endif; ?>
  </section>

  <?php elseif ($tab === 'anreicherung'): ?>
  <section aria-labelledby="h-wa"><h2 id="h-wa">Anreicherungsergebnisse</h2>
    <?php if (empty($d['items'])): ?><p class="meta">Keine erfolgreichen Anreicherungen gespeichert.</p><?php else: ?>
    <div class="table-wrap" role="region" aria-label="Anreicherungen" tabindex="0"><table class="table"><caption class="sr-only">Anreicherungsergebnisse je Datensatz und Regel</caption>
      <thead><tr><th scope="col">Datensatz</th><th scope="col">Regel</th><th scope="col">Daten</th><th scope="col">Herkunft</th><th scope="col">Abgerufen</th></tr></thead>
      <tbody>
      <?php foreach ($d['items'] as $e): ?>
        <tr><td><?= (int) $e['recordId'] ?></td><td><?= V::e((string) $e['ruleId']) ?> <span class="meta">(<?= V::e((string) $e['type']) ?>)</span></td>
          <td><code><?= V::e(mb_substr((string) json_encode($e['data'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0, 300)) ?></code></td>
          <td><span class="meta"><?= V::e(implode(', ', array_slice((array) $e['provenance']['sources'], 0, 3))) ?></span></td><td><?= V::e(substr((string) $e['provenance']['fetchedAt'], 0, 16)) ?> UTC</td></tr>
      <?php endforeach; ?>
      </tbody></table></div>
    <?= $more($d) ?>
    <?php endif; ?>
  </section>

  <?php else: ?>
  <section aria-labelledby="h-wc"><h2 id="h-wc">Änderungen der letzten 7 Tage</h2>
    <?php if (empty($d['items'])): ?><p class="meta">Keine geänderten Fakten.</p><?php else: ?>
    <p class="meta"><?= (int) ($d['documentsChanged'] ?? 0) ?> Dokument(e) geändert.</p>
    <div class="table-wrap" role="region" aria-label="Änderungen" tabindex="0"><table class="table"><caption class="sr-only">Neue und geänderte Fakten</caption>
      <thead><tr><th scope="col">Typ</th><th scope="col">Schlüssel</th><th scope="col">Änderung</th><th scope="col">Rev.</th><th scope="col">Konflikt</th><th scope="col">Zeit</th></tr></thead>
      <tbody>
      <?php foreach ($d['items'] as $x): ?>
        <tr><td><?= V::e($x['factType']) ?></td><td><?= V::e($x['naturalKey']) ?></td><td><?= $x['change'] === 'new' ? 'neu' : 'geändert' ?></td><td><?= (int) $x['revision'] ?></td><td><?= $x['conflict'] ? '<strong>ja</strong>' : 'nein' ?></td><td><?= V::e(substr((string) $x['updatedAt'], 0, 16)) ?> UTC</td></tr>
      <?php endforeach; ?>
      </tbody></table></div>
    <?= $more($d) ?>
    <?php endif; ?>
  </section>
  <?php endif; ?>
<?php endif; ?>
