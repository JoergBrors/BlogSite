<?php
use BlogSite\View as V;

/** Einreichung eines einzelnen Catalogs (ADR-RESEARCH-008). @var array<string,mixed> $def @var array<string,mixed> $s @var bool $exists */
$pending = $s['status'] === 'pending';
?>
<h1>Einreichung Nr. <?= (int) $s['id'] ?> – Catalog</h1>
<p><a href="/admin/komponenten/vorlagen">← Komponenten-Vorlagen</a></p>
<?php if (!empty($message)): ?><p class="notice" role="<?= $ok ? 'status' : 'alert' ?>"><?= V::e($message) ?></p><?php endif; ?>
<table class="checks"><tbody>
  <tr><th scope="row">Name</th><td><?= V::e((string) ($def['name'] ?? '')) ?> <code><?= V::e((string) ($def['id'] ?? '')) ?></code> · Version <?= V::e((string) ($def['version'] ?? '')) ?></td></tr>
  <tr><th scope="row">Beschreibung</th><td><?= V::e((string) ($def['description'] ?? '')) ?></td></tr>
  <tr><th scope="row">Sichtbarkeit</th><td><?= ($def['visibility'] ?? 'public') === 'public' ? 'öffentlich (Ergebnisse dürfen zentral gespeichert werden)' : 'privat' ?></td></tr>
  <tr><th scope="row">Eingereicht</th><td><?= V::e(V::dateTime($s['submitted_at'])) ?><?= str_starts_with((string) $s['submitted_by'], 'anon-') ? ' · ohne Anmeldung' : '' ?></td></tr>
  <tr><th scope="row">Status</th><td><?= V::e($s['status']) ?><?= $s['result_key'] ? ' · ' . V::e($s['result_key']) : '' ?></td></tr>
</tbody></table>
<?php if ($exists && $pending): ?><p class="notice" role="status">Ein Catalog mit dieser ID gibt es schon; er würde nicht überschrieben. Zum Freigeben bitte ablehnen und eine andere ID anfordern.</p><?php endif; ?>
<h2>Quellen (<?= count((array) ($def['sources'] ?? [])) ?>) – alle starten deaktiviert</h2>
<ul><?php foreach ((array) ($def['sources'] ?? []) as $src): ?><li><?= V::e((string) ($src['name'] ?? '')) ?> <span class="meta">(<?= V::e((string) ($src['type'] ?? '')) ?><?= !empty($src['lookup']) ? ', Lookup ' . V::e((string) $src['lookup']['keyType']) : '' ?>, <?= V::e((string) ($src['trust'] ?? '')) ?>) <?= V::e((string) ($src['url'] ?? '')) ?></span></li><?php endforeach; ?></ul>
<?php if (!empty($def['linkPolicy']['enabled'])): ?><p class="notice" role="status">Link-Richtlinie: Der Agent dürfte Detailseiten dieser Hosts lesen: <?= V::e(implode(', ', (array) $def['linkPolicy']['hosts'])) ?></p><?php endif; ?>
<details><summary>Definition (JSON)</summary><pre class="mc-json" tabindex="0"><?= V::e((string) json_encode($def, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?></pre></details>
<?php if ($pending && !empty($isAdmin)): ?>
<h2>Entscheidung (Administrator)</h2>
<form method="post" action="/admin/komponenten/vorlagen/<?= (int) $s['id'] ?>/freigeben" class="stack"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
  <p class="meta">Legt den Catalog an. Catalog und alle Quellen bleiben deaktiviert; prüfe sie danach mit Health-Check und Vorschau.</p>
  <p><button class="btn btn-primary" type="submit"<?= $exists ? ' disabled' : '' ?>>Freigeben und als Catalog anlegen</button></p></form>
<form method="post" action="/admin/komponenten/vorlagen/<?= (int) $s['id'] ?>/ablehnen" class="stack"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
  <p><label>Begründung bei Ablehnung (optional)<br><input class="field" name="note" maxlength="500"></label></p><p><button class="btn" type="submit">Ablehnen</button></p></form>
<?php elseif ($s['status'] === 'approved' && !empty($isAdmin)): ?>
<h2>Öffentliche Bereitstellung</h2>
<form method="post" action="/admin/komponenten/vorlagen/<?= (int) $s['id'] ?>/oeffentlich" class="stack"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="on" value="<?= !empty($s['is_public']) ? '0' : '1' ?>">
  <p class="meta"><?= !empty($s['is_public']) ? 'Dieser Catalog ist öffentlich abrufbar.' : 'Nicht öffentlich. Wenn du ihn bereitstellst, kann jede Person ihn ohne Anmeldung herunterladen.' ?></p>
  <p><button class="btn" type="submit"><?= !empty($s['is_public']) ? 'Nicht mehr öffentlich' : 'Öffentlich bereitstellen' ?></button></p></form>
<?php endif; ?>
