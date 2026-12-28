<?php
use BlogSite\View as V;

/** @var list<array<string,mixed>> $keys */
?>
<h1>Kurz-URL</h1>
<?= V::render('_admin-nav', ['active' => 'kurzlinks']) ?>
<p class="lead">Kurzadressen wie <code><?= V::e($base) ?>/au38we8f</code>. Die Seite selbst nutzt dieselbe Schnittstelle wie externe Systeme; der Dienst ist austauschbar (<code>SHORTLINK_PROVIDER</code>: <code>local</code>, <code>http</code>, <code>off</code>; aktuell <strong><?= V::e($provider) ?></strong>). Beschreibung der API: <a href="/support/kurz-url-api">Hilfe → Kurz-URL-API</a>.</p>
<p class="meta">Dienst für neue Kurzlinks: <strong><?= V::e($provider) ?></strong> · Basis: <code><?= V::e($base) ?></code> · <a href="/admin/einstellungen">Einstellungen ändern</a> (Gruppe „Kurz-URL“). Bereits erstellte Kurzlinks bleiben immer erhalten und funktionieren weiter, auch nach einem Wechsel des Dienstes; sie werden nie gelöscht, nur deaktiviert.</p>
<?php if (!empty($message)): ?><p class="notice" role="<?= $ok ? 'status' : 'alert' ?>"><?= V::e($message) ?></p><?php endif; ?>
<?php if (!empty($newKey)): ?><p class="notice" role="alert">Neuer API-Schlüssel (nur jetzt sichtbar, bitte sicher ablegen): <code><?= V::e($newKey) ?></code></p><?php endif; ?>
<?php if (!empty($newLink)): ?><p class="notice" role="status">Dein Kurzlink: <code><?= V::e($newLink) ?></code> <a href="<?= V::e($newLink) ?>" target="_blank" rel="noopener">Öffnen</a></p><?php endif; ?>
<?php
$back = '/admin/kurzlinks?' . http_build_query(array_filter(['q' => $q, 'status' => $status === 'all' ? '' : $status, 'c' => $cursor], static fn($v) => $v !== ''));
$modeText = ['neueste' => 'Neueste zuerst', 'code' => 'Treffer nach Anfang des Codes', 'adresse-anfang' => 'Treffer nach Anfang der Ziel-Adresse', 'adresse-enthaelt' => 'Treffer, die den Text in der Ziel-Adresse enthalten', 'adresse-wort' => 'Treffer nach Wörtern in der Ziel-Adresse (höchstens 25, genauer suchen für weniger)'][$mode] ?? '';
?>
<h2>Kurzlinks suchen und verwalten</h2>
<form method="get" action="/admin/kurzlinks" class="kl-row" role="search">
  <label class="kl-grow">Suche <input class="field" type="search" name="q" value="<?= V::e($q) ?>" maxlength="200" placeholder="Code, Kurzadresse oder Teil der Ziel-Adresse (z. B. azure-news)" autocomplete="off"></label>
  <label>Status <select class="field" name="status"><option value="all"<?= $status === 'all' ? ' selected' : '' ?>>alle</option><option value="active"<?= $status === 'active' ? ' selected' : '' ?>>aktiv</option><option value="off"<?= $status === 'off' ? ' selected' : '' ?>>deaktiviert</option></select></label>
  <button class="btn btn-primary" type="submit">Suchen</button>
  <?php if ($q !== '' || $status !== 'all'): ?><a class="btn" href="/admin/kurzlinks">Zurücksetzen</a><?php endif; ?>
</form>
<?php if (!empty($searchError)): ?><p class="notice" role="alert"><?= V::e($searchError) ?></p><?php endif; ?>
<p class="meta"><?= V::e($modeText) ?> · 25 pro Seite. Gesucht wird nach Code, Kurzadresse, Wörtern der Ziel-Adresse (z. B. <code>azure news</code>) oder dem Anfang einer Adresse (<code>https://…</code>).</p>
<?php if (!$links): ?>
  <p class="meta">Keine Kurzlinks gefunden.</p>
<?php else: ?>
<form method="post" action="/admin/kurzlinks/sammel">
  <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="back" value="<?= V::e($back) ?>">
  <div class="table-scroll"><table class="checks"><thead><tr><th><span class="sr-only">Auswählen</span></th><th>Kurzadresse</th><th>Ziel</th><th>Treffer</th><th>Gültig bis</th><th>Status</th><th>Aktionen</th></tr></thead><tbody>
  <?php foreach ($links as $l): $short = $base . '/' . $l['code']; $on = (int) $l['active'] === 1; $exp = $l['expires_at'] !== null && (string) $l['expires_at'] <= gmdate('Y-m-d H:i:s'); ?>
    <tr>
      <td><input type="checkbox" name="codes[]" value="<?= V::e($l['code']) ?>" aria-label="<?= V::e($l['code']) ?> auswählen"></td>
      <td><code><?= V::e($short) ?></code></td>
      <td><a href="<?= V::e($l['target']) ?>" target="_blank" rel="noopener noreferrer"><?= V::e(mb_strimwidth((string) $l['target'], 0, 70, '…')) ?></a></td>
      <td><?= (int) $l['hits'] ?></td>
      <td><?= $l['expires_at'] ? V::e(V::dateTime($l['expires_at'])) : '–' ?></td>
      <td><?= !$on ? 'deaktiviert' : ($exp ? 'abgelaufen' : 'aktiv') ?></td>
      <td class="actions">
        <button class="btn" type="button" data-copy="<?= V::e($short) ?>">Kopieren</button>
        <button class="btn" type="submit" formaction="/admin/kurzlinks/<?= V::e($l['code']) ?>/<?= $on ? 'deaktivieren' : 'aktivieren' ?>"><?= $on ? 'Deaktivieren' : 'Aktivieren' ?></button>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody></table></div>
  <p class="kl-row"><span class="meta">Auswahl:</span>
    <button class="btn" type="submit" name="do" value="off">Deaktivieren</button>
    <button class="btn" type="submit" name="do" value="on">Aktivieren</button>
    <button class="btn" type="button" data-select-all>Alle auf der Seite wählen</button></p>
</form>
<p class="kl-row">
  <?php if ($cursor !== ''): ?><a class="btn" href="/admin/kurzlinks?<?= V::e(http_build_query(array_filter(['q' => $q, 'status' => $status === 'all' ? '' : $status], static fn($v) => $v !== ''))) ?>">Erste Seite</a><?php endif; ?>
  <?php if (!empty($next)): ?><a class="btn" href="/admin/kurzlinks?<?= V::e(http_build_query(array_filter(['q' => $q, 'status' => $status === 'all' ? '' : $status, 'c' => $next], static fn($v) => $v !== ''))) ?>">Weiter</a><?php endif; ?>
</p>
<?php endif; ?>
<h2>Kurzlink erstellen</h2>
<form method="post" action="/admin/kurzlinks/erstellen" class="kl-row">
  <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
  <label class="kl-grow">Ziel-Adresse (https) <input class="field" type="url" name="url" maxlength="2000" required placeholder="https://…"></label>
  <button class="btn btn-primary" type="submit">Erstellen</button>
  <details class="kl-grow"><summary>Optionen</summary>
    <p><label>Eigener Code (genau 8 Zeichen a–z/0–9 mit mindestens einer Ziffer) <input class="field" name="code" maxlength="8" pattern="(?=[a-z]*[0-9])[a-z0-9]{8}" autocomplete="off"></label></p>
    <p><label>Gültig bis <input class="field" type="date" name="expires"></label></p>
  </details>
</form>
<script src="/assets/js/kurzlinks.js" defer></script>
<details>
<summary><h2 style="display:inline">API-Schlüssel</h2></summary>
<h3>API-Schlüssel anlegen</h3>
<form method="post" action="/admin/kurzlinks" class="stack">
  <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
  <p><label>Bezeichnung (wer nutzt den Schlüssel?) <input class="field" name="label" maxlength="80" required></label></p>
  <p><label>Höchstens neue Links pro Tag <input class="field" type="number" name="max_per_day" min="1" max="5000" value="200"></label></p>
  <p><button class="btn btn-primary" type="submit">Schlüssel anlegen</button></p>
</form>
<h3>Schlüssel</h3>
<?php if (!$keys): ?><p class="meta">Noch keine Schlüssel.</p><?php else: ?>
<div class="table-scroll"><table class="checks"><thead><tr><th>Bezeichnung</th><th>Links</th><th>Limit/Tag</th><th>Zuletzt genutzt</th><th>Status</th><th></th></tr></thead><tbody>
<?php foreach ($keys as $k): ?>
  <tr><td><?= V::e($k['label']) ?></td><td><?= (int) $k['links'] ?></td><td><?= (int) $k['max_per_day'] ?></td><td><?= $k['last_used_at'] ? V::e(V::dateTime($k['last_used_at'])) : '–' ?></td>
    <td><?= $k['revoked_at'] ? 'widerrufen' : 'aktiv' ?></td>
    <td><?php if (!$k['revoked_at']): ?><form method="post" action="/admin/kurzlinks/<?= (int) $k['id'] ?>/widerrufen" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><button class="btn" type="submit">Widerrufen</button></form><?php endif; ?></td></tr>
<?php endforeach; ?>
</tbody></table></div>
<?php endif; ?>
</details>
