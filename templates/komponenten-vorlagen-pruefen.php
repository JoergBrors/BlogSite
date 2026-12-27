<?php
use BlogSite\View as V;

/** @var array<string,mixed> $p @var string $mode neu|einreichung @var array<string,mixed>|null $s @var list<bool> $existing */
$c = $p['component'];
$rp = $c['research'];
$s = $s ?? null;
$pending = $s !== null && $s['status'] === 'pending';
?>
<h1><?= $s ? 'Einreichung Nr. ' . (int) $s['id'] : 'Vorlage prüfen' ?></h1>
<p><a href="/admin/komponenten/vorlagen">← Komponenten-Vorlagen</a></p>
<?php if (!empty($message)): ?><p class="notice" role="<?= $ok ? 'status' : 'alert' ?>"><?= V::e($message) ?></p><?php endif; ?>
<?php if ($s): ?><p class="meta">Status: <strong><?= V::e(['pending' => 'wartet auf Freigabe', 'approved' => 'freigegeben', 'rejected' => 'abgelehnt'][$s['status']] ?? $s['status']) ?></strong> · eingereicht <?= V::e(V::dateTime($s['submitted_at'])) ?><?= $s['result_info'] ? ' · ' . V::e($s['result_info']) : '' ?><?= $s['decision_note'] ? ' · ' . V::e($s['decision_note']) : '' ?></p><?php endif; ?>

<h2>Inhalt</h2>
<table class="checks"><tbody>
  <tr><th scope="row">Vorlage</th><td><strong><?= V::e($p['template']['name']) ?></strong> <code><?= V::e($p['template']['id']) ?></code> v<?= V::e($p['template']['version']) ?><?= $p['template']['author'] !== '' ? ' · ' . V::e($p['template']['author']) : '' ?><?= $p['template']['license'] !== '' ? ' · Lizenz ' . V::e($p['template']['license']) : '' ?><br><span class="meta"><?= V::e($p['template']['description']) ?></span></td></tr>
  <tr><th scope="row">Recherche</th><td><?= V::e(\BlogSite\Connect\ResearchProfile::TYPES[$rp['type']] ?? $rp['type']) ?> · Tiefe <?= V::e($rp['depth']) ?> · Zeitraum <?= V::e($rp['period']) ?> · Modus <?= V::e($rp['mode']) ?> · Budget <?= V::e((string) $rp['budgetEur']) ?> € · Zustellung <?= V::e($c['delivery']) ?></td></tr>
  <tr><th scope="row">Aufgabe</th><td><?= V::e($c['task']) ?></td></tr>
  <tr><th scope="row">Zugriff auf externe Hosts</th><td><?= $p['hosts'] ? V::e(implode(', ', $p['hosts'])) : 'keine' ?> <span class="meta">(aus den Quellen der Catalogs; alle Quellen starten deaktiviert)</span></td></tr>
</tbody></table>
<details open><summary>Anweisungen (Prompt) – vor der Freigabe lesen</summary><pre class="mc-json" tabindex="0"><?= V::e($c['instructions']) ?></pre></details>

<h2>Catalogs (<?= count($p['catalogs']) ?>)</h2>
<?php foreach ($p['catalogs'] as $i => $cat): ?>
<details><summary><strong><?= V::e($cat['name']) ?></strong> <code><?= V::e($cat['id']) ?></code> · <?= count($cat['sources']) ?> Quellen · <?= $cat['visibility'] === 'public' ? 'öffentlich' : 'privat' ?> · <?= !empty($existing[$i]) ? 'ID existiert lokal schon (wird nicht überschrieben)' : 'neu' ?></summary>
  <ul><?php foreach ($cat['sources'] as $src): ?><li><?= V::e($src['name']) ?> <span class="meta">(<?= V::e($src['type']) ?>, <?= V::e($src['trust']) ?>) <?= V::e($src['url']) ?></span></li><?php endforeach; ?></ul>
</details>
<?php endforeach; ?>
<?php $missing = array_diff($c['catalogs'], array_column($p['catalogs'], 'id')); if ($missing): ?><p class="notice" role="status">Die Komponente nutzt außerdem Catalogs, die nicht eingebettet sind: <?= V::e(implode(', ', $missing)) ?>. Sie müssen lokal schon existieren.</p><?php endif; ?>

<?php
$form = static function (string $action, bool $withRaw) use ($csrf, $raw, $providers, $runtimes, $recipients, $c, $p): void { ?>
  <form method="post" action="<?= V::e($action) ?>" class="stack">
    <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
    <?php if ($withRaw): ?><textarea name="raw" hidden><?= V::e($raw) ?></textarea><?php endif; ?>
    <p><label>Kennung der Komponente (a–z, 0–9, Bindestrich)<br><input class="field" name="key" maxlength="27" value="<?= V::e(\BlogSite\Connect\ComponentPresets::keyFrom((string) $c['name'])) ?>" required></label></p>
    <p><label class="mc-check"><input type="checkbox" name="import_catalogs" value="1" checked> Catalogs importieren (deaktiviert; vorhandene IDs bleiben unverändert)</label></p>
    <p><label>KI-Anbieter (Provider-Profil)<br><select class="field" name="provider_profile"><option value="mock">mock – nur Test, keine echte KI</option><?php foreach ($providers as $pr): if ((int) ($pr['enabled'] ?? 0) === 1): ?><option value="<?= V::e($pr['name']) ?>"><?= V::e($pr['name']) ?> (<?= V::e($pr['provider']) ?>)</option><?php endif; endforeach; ?></select></label></p>
    <p><label>Zustellung<br><select class="field" name="delivery"><option value="plain"<?= $c['delivery'] === 'plain' ? ' selected' : '' ?>>Klartext (erscheint unter „KI-Texte freigeben“)</option><option value="encrypted"<?= $c['delivery'] === 'encrypted' ? ' selected' : '' ?>>verschlüsselt (Empfängerschlüssel nötig)</option></select></label></p>
    <?php if ($recipients): ?><fieldset><legend>Empfängerschlüssel (nur bei verschlüsselter Zustellung)</legend><?php foreach ($recipients as $r): if (($r['status'] ?? '') !== 'active') { continue; } ?><label class="mc-check"><input type="checkbox" name="recipient_ids[]" value="<?= (int) $r['id'] ?>"> <?= V::e($r['name'] ?? ('#' . $r['id'])) ?></label><?php endforeach; ?></fieldset><?php endif; ?>
    <p><label>Runtime (Agent) zuweisen<br><select class="field" name="connection"><option value="0">nicht zuweisen</option><?php foreach ($runtimes as $rt): ?><option value="<?= (int) $rt['id'] ?>"><?= V::e($rt['name']) ?></option><?php endforeach; ?></select></label></p>
    <p><button class="btn btn-primary" type="submit"><?= $withRaw ? 'Lokal importieren' : 'Freigeben und anlegen' ?></button></p>
  </form>
<?php }; ?>

<?php if ($mode === 'neu' && !empty($canManage)): ?>
<h2>Lokal importieren</h2>
<p class="meta">Legt die Komponente und (optional) die Catalogs bei dir an. Nichts wird aktiviert; die Komponente läuft erst, wenn du die Quellen aktivierst und sie einer Runtime zuweist.</p>
<?php $form('/admin/komponenten/vorlagen/importieren', true); ?>
<h2>Zur Veröffentlichung einreichen</h2>
<form method="post" action="/admin/komponenten/vorlagen/einreichen" class="stack">
  <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><textarea name="raw" hidden><?= V::e($raw) ?></textarea>
  <p class="meta">Ein Administrator prüft Prompt, Quellen und Hosts und entscheidet, ob die Catalogs importiert und die Komponente einer Runtime zugewiesen wird.</p>
  <p><button class="btn" type="submit">Einreichen</button></p>
</form>
<?php elseif ($s !== null && $s['status'] === 'approved' && !empty($isAdmin)): ?>
<h2>Öffentliche Bereitstellung</h2>
<form method="post" action="/admin/komponenten/vorlagen/<?= (int) $s['id'] ?>/oeffentlich" class="stack"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="on" value="<?= !empty($s['is_public']) ? '0' : '1' ?>">
  <p class="meta"><?= !empty($s['is_public']) ? 'Diese Vorlage ist öffentlich abrufbar (Seite „Vorlagen“, ohne Anmeldung).' : 'Nicht öffentlich. Wenn du sie bereitstellst, kann jede Person sie ohne Anmeldung herunterladen – prüfe vorher den Prompt und die Quellen.' ?></p>
  <p><button class="btn" type="submit"><?= !empty($s['is_public']) ? 'Nicht mehr öffentlich' : 'Öffentlich bereitstellen' ?></button></p></form>
<?php elseif ($pending && !empty($isAdmin)): ?>
<h2>Entscheidung (Administrator)</h2>
<?php $form('/admin/komponenten/vorlagen/' . (int) $s['id'] . '/freigeben', false); ?>
<form method="post" action="/admin/komponenten/vorlagen/<?= (int) $s['id'] ?>/ablehnen" class="stack">
  <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
  <p><label>Begründung bei Ablehnung (optional)<br><input class="field" name="note" maxlength="500"></label></p>
  <p><button class="btn" type="submit">Ablehnen</button></p>
</form>
<?php endif; ?>
