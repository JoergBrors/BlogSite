<?php
use BlogSite\View as V;
/** @var ?array<string,mixed> $cur @var ?array<string,mixed> $doc */
$hidden = '<input type="hidden" name="csrf" value="' . V::e($csrf) . '">';
?>
<h1>Kostenmatrix</h1>
<?= V::render('_admin-nav', ['active' => 'kostenmatrix']) ?>
<?php if (!empty($message)): ?><p class="notice" role="<?= $ok ? 'status' : 'alert' ?>"><?= V::e($message) ?></p><?php endif; ?>
<p class="meta">Öffentliche Listenpreise der KI-Anbieter als Daten (JSON, ohne Zugangsdaten). Hier einspielen; die Agents holen die aktive Version bei ihrem nächsten Abgleich. Mit den Installationspaketen und dem Docker-Image kommt eine Ausgangsfassung mit. Die Matrix ändert keine Kostenerfassung: gemessene Kosten kommen weiter aus den konfigurierten Preisen, unbekannte bleiben unbekannt.</p>

<section aria-labelledby="h-cm-cur">
  <h2 id="h-cm-cur">Aktive Version</h2>
  <?php if (!$cur): ?>
    <p class="meta">Noch nichts eingespielt. Die Agents verwenden die mitgelieferte Matrix.</p>
  <?php else: ?>
    <p>Version <strong><?= (int) $cur['version'] ?></strong> · Stand der Preise <strong><?= V::e($cur['retrievedAt']) ?></strong> · <?= (int) $cur['models'] ?> Modelle · <?= V::e(number_format($cur['size'] / 1024, 1, ',', '.')) ?> kB · eingespielt <?= V::e(substr($cur['createdAt'], 0, 16)) ?> UTC<br>
      <span class="meta">SHA-256 <code><?= V::e(substr($cur['checksum'], 0, 16)) ?>…</code> · <a href="/admin/kostenmatrix/download">JSON herunterladen</a></span></p>
    <?php if ($doc): ?>
    <div class="table-wrap" role="region" aria-label="Inhalt der aktiven Kostenmatrix" tabindex="0"><table class="checks">
      <thead><tr><th>Anbieter</th><th>Modelle</th><th>Werkzeuge</th><th>Quellen</th></tr></thead>
      <tbody>
      <?php foreach ((array) ($doc['providers'] ?? []) as $pk => $p): $srcs = []; foreach ((array) ($p['models'] ?? []) as $m) { $srcs[(string) ($m['source'] ?? '')] = true; } ?>
        <tr><th scope="row"><?= V::e((string) $pk) ?></th><td><?= count((array) ($p['models'] ?? [])) ?></td><td><?= count((array) ($p['tools'] ?? [])) ?></td>
          <td><?php foreach ((array) ($doc['sources'] ?? []) as $s): if (isset($srcs[$s['id'] ?? ''])): ?><a href="<?= V::e((string) $s['url']) ?>" rel="noopener noreferrer"><?= V::e((string) $s['id']) ?></a> <?php endif; endforeach; ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php if (!empty($doc['disclaimer'])): ?><p class="meta"><?= V::e((string) $doc['disclaimer']) ?></p><?php endif; ?>
    <?php endif; ?>
  <?php endif; ?>
</section>

<?php if (!empty($canManage)): ?>
<section aria-labelledby="h-cm-up">
  <h2 id="h-cm-up">Neue Version einspielen</h2>
  <form method="post" action="/admin/kostenmatrix/hochladen" enctype="multipart/form-data" class="stack">
    <?= $hidden ?>
    <label>JSON-Datei (höchstens 1 MB) <input type="file" name="datei" accept="application/json,.json"></label>
    <details><summary>oder JSON einfügen</summary><label>JSON <textarea name="json" rows="8" spellcheck="false" autocomplete="off"></textarea></label></details>
    <p class="meta">Geprüft werden Aufbau, https-Quellen, Verweise der Modelle auf Quellen und alle Preise (Zahlen von 0 bis 100.000). Eine ungültige Datei wird abgelehnt und ändert nichts. Die neue Version wird sofort aktiv; frühere bleiben für den Rückweg erhalten.</p>
    <button class="btn btn-primary" type="submit">Prüfen und einspielen</button>
  </form>
</section>
<?php endif; ?>

<section aria-labelledby="h-cm-ver">
  <h2 id="h-cm-ver">Versionen</h2>
  <?php if (!$versions): ?><p class="meta">Keine Versionen.</p><?php else: ?>
  <div class="table-wrap" role="region" aria-label="Versionen der Kostenmatrix" tabindex="0"><table class="checks">
    <thead><tr><th>Version</th><th>Preisstand</th><th>Modelle</th><th>Eingespielt (UTC)</th><th>Prüfsumme</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($versions as $v): ?>
      <tr><th scope="row"><?= (int) $v['version'] ?><?= $v['active'] ? ' <strong>(aktiv)</strong>' : '' ?></th><td><?= V::e($v['retrievedAt']) ?></td><td><?= (int) $v['models'] ?></td><td><?= V::e(substr($v['createdAt'], 0, 16)) ?></td><td><code><?= V::e(substr($v['checksum'], 0, 12)) ?></code></td>
        <td><?php if (!empty($canManage) && !$v['active']): ?><form method="post" action="/admin/kostenmatrix/aktivieren" class="inline"><?= $hidden ?><input type="hidden" name="version" value="<?= (int) $v['version'] ?>"><button class="btn-line" type="submit">Aktivieren</button></form><?php endif; ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</section>

<section aria-labelledby="h-cm-rt">
  <h2 id="h-cm-rt">Stand der Runtimes</h2>
  <?php if (!$runtimes): ?><p class="meta">Noch keine Runtime hat ihren Stand gemeldet (Agent 0.2.3 oder neuer).</p><?php else: ?>
  <div class="table-wrap" role="region" aria-label="Kostenmatrix je Runtime" tabindex="0"><table class="checks">
    <thead><tr><th>Runtime</th><th>Verwendete Matrix</th><th>Zuletzt gemeldet (UTC)</th></tr></thead>
    <tbody>
    <?php foreach ($runtimes as $r): $cs = $cur['checksum'] ?? ''; ?>
      <tr><th scope="row"><?= V::e($r['name']) ?></th>
        <td><?php if ($r['checksum'] === ''): ?>mitgelieferte Matrix<?php elseif ($r['version'] !== null): ?>Version <?= (int) $r['version'] ?><?= $r['checksum'] === $cs ? ' (aktuell)' : ' <strong>(veraltet)</strong>' ?><?php else: ?>unbekannte Version <code><?= V::e(substr($r['checksum'], 0, 8)) ?></code><?php endif; ?></td>
        <td><?= V::e(substr($r['seenAt'], 0, 16)) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</section>
