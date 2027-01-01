<?php
use BlogSite\View as V;

$labels = \BlogSite\Mcp\Tokens::SCOPES;
?>
<?php if ($step === 'done'): ?>
<h1><?= $denied ? 'Zugriff abgelehnt' : 'Zugriff erlaubt' ?></h1>
<p class="lead"><?= $denied ? 'Es wurde nichts freigegeben.' : 'Die Zustimmung wurde gespeichert.' ?> Weiter geht es mit einem Klick (die Weiterleitung geschieht nicht automatisch, damit die Sicherheitsrichtlinie der Seite eingehalten bleibt):</p>
<p><a class="btn btn-primary" href="<?= V::e($target) ?>" rel="noopener noreferrer">Zurück zu <?= V::e($client['name']) ?></a></p>
<?php else: ?>
<h1>Zugriff erlauben?</h1>
<p class="lead"><strong><?= V::e($client['name']) ?></strong> möchte in deinem Namen auf BlogSite zugreifen.</p>
<?php if (!$scopes): ?><p class="notice" role="alert">Für die angefragten Rechte fehlt dir die Rolle. Es kann nichts freigegeben werden.</p><?php else: ?>
<ul><?php foreach ($scopes as $s): ?><li><strong><?= V::e($s) ?></strong> – <?= V::e($labels[$s] ?? '') ?></li><?php endforeach; ?></ul>
<?php endif; ?>
<?php $missing = array_values(array_diff($asked ?? [], $scopes)); if ($scopes && $missing): ?><p class="notice" role="status"><strong>Nicht freigegeben:</strong> <?= V::e(implode(', ', $missing)) ?> – dafür fehlt deinem Konto die Rolle (Entwürfe anlegen: BlogSite.Author oder BlogSite.Editor). Der Client sieht deshalb nur die passenden Werkzeuge.</p><?php endif; ?>
<p class="meta">Eingaben über diese Verbindung gelten als öffentlich. BlogSite veröffentlicht nie automatisch; Entwürfe prüft ein Mensch. Den Zugriff kannst du jederzeit unter „MCP-Plattform“ widerrufen.</p>
<form method="post" action="/oauth/authorize" class="stack">
  <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
  <?php if (!empty($privileged)): ?><p class="notice" role="alert"><strong>Erhöhte Rechte:</strong> <?= V::e(implode(', ', $privileged)) ?> erlaubt dem Client, in deinem Namen Catalog-Entwürfe zu erstellen, zu testen und zur Freigabe einzureichen. Aktiviert wird nie etwas; die Freigabe erfolgt durch einen Administrator im Cockpit. Die Zugriffsdauer ist kurz (15 Minuten, danach erneuert sich der Zugriff automatisch, solange die Freigabe besteht).</p>
  <label class="mc-check"><input type="checkbox" name="confirm_privileged" value="1" required> Ich bestätige die erhöhten Rechte ausdrücklich.</label><?php endif; ?>
  <?php if (!empty($offer)): ?><p class="notice" role="status"><strong>Zusätzlich möglich:</strong> Ein Administrator hat diesen Client für <?= V::e(implode(', ', $offer)) ?> freigegeben, der Client hat den Scope aber nicht angefordert. Er wird nur erteilt, wenn du ihn unten ausdrücklich ankreuzt (Catalog-Entwürfe erstellen, testen und zur Freigabe einreichen; aktiviert wird nie etwas; kurze Zugriffsdauer von 15 Minuten).</p>
  <label class="mc-check"><input type="checkbox" name="extra_engineering" value="1"> <?= V::e(implode(', ', $offer)) ?> zusätzlich erteilen (erhöhte Rechte, ausdrücklich bestätigt)</label><?php endif; ?>
  <?php foreach ($query as $k => $v): ?><input type="hidden" name="<?= V::e((string) $k) ?>" value="<?= V::e((string) $v) ?>"><?php endforeach; ?>
  <p><button class="btn btn-primary" type="submit" name="decision" value="allow"<?= $scopes ? '' : ' disabled' ?>>Erlauben</button>
     <button class="btn" type="submit" name="decision" value="deny" formnovalidate>Ablehnen</button></p>
</form>
<?php endif; ?>
