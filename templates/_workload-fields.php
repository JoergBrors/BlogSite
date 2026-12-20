<?php
use BlogSite\Connect\ConfigService as CS;
use BlogSite\View as V;

/** @var array<string,mixed> $def @var list<array<string,mixed>> $providers */
$def = $def ?? [];
$s = $def['schedule'] ?? ['kind' => 'manual'];
$val = static fn(string $k): string => V::e((string) ($def[$k] ?? ''));
$list = static fn(string $k): string => V::e(implode("\n", (array) ($def[$k] ?? [])));
?>
<p><label>Anzeigename<br><input class="field" name="dname" maxlength="80" required value="<?= $val('name') ?>"></label></p>
<p><label>Aufgabe (eine Zeile)<br><input class="field" name="task" maxlength="200" required value="<?= $val('task') ?>"></label></p>
<p><label>Anweisungen<br><textarea class="field" name="instructions" rows="5" maxlength="8000" required><?= $val('instructions') ?></textarea></label></p>
<fieldset><legend>KI-Anbieter</legend>
  <p><label>Anbieter <select class="field" name="provider"><?php foreach (CS::PROVIDERS as $p): ?><option value="<?= V::e($p) ?>"<?= ($def['provider'] ?? 'mock') === $p ? ' selected' : '' ?>><?= V::e($p === 'mock' ? 'mock (Test, kein Anbieter)' : $p) ?></option><?php endforeach; ?></select></label></p>
  <p><label>Providerprofil <select class="field" name="provider_profile"><option value="">– keines –</option><?php foreach ($providers as $p): if (!(int) $p['enabled']) { continue; } ?><option value="<?= V::e($p['name']) ?>"<?= ($def['provider_profile'] ?? '') === $p['name'] ? ' selected' : '' ?>><?= V::e($p['name']) ?></option><?php endforeach; ?></select></label></p>
  <p><label>Modell (optional)<br><input class="field" name="model" maxlength="80" value="<?= $val('model') ?>"></label></p>
</fieldset>
<fieldset><legend>Zeitplan</legend>
  <p><label>Art <select class="field" name="skind"><?php foreach (['manual' => 'nur manuell', 'interval' => 'Intervall', 'daily' => 'täglich', 'weekly' => 'wöchentlich', 'cron' => 'Cron (5 Felder)', 'event' => 'ereignisgesteuert'] as $k => $l): ?><option value="<?= $k ?>"<?= ($s['kind'] ?? '') === $k ? ' selected' : '' ?>><?= V::e($l) ?></option><?php endforeach; ?></select></label></p>
  <p><label>Intervall in Minuten (mind. 5) <input class="field" name="sminutes" type="number" min="5" max="1440" value="<?= V::e((string) ($s['minutes'] ?? '')) ?>"></label></p>
  <p><label>Uhrzeit (täglich/wöchentlich, HH:MM) <input class="field" name="stime" maxlength="5" value="<?= V::e((string) ($s['time'] ?? '')) ?>"></label>
     <label>Wochentag (1 = Montag) <input class="field" name="sweekday" type="number" min="1" max="7" value="<?= V::e((string) ($s['weekday'] ?? '')) ?>"></label></p>
  <p><label>Cron <input class="field" name="scron" maxlength="60" value="<?= V::e((string) ($s['cron'] ?? '')) ?>"></label>
     <label>Zeitzone <input class="field" name="stz" maxlength="40" placeholder="Europe/Berlin" value="<?= V::e((string) ($s['timezone'] ?? '')) ?>"></label></p>
  <p><label>Nachholfenster in Minuten <input class="field" name="catchup" type="number" min="0" max="1440" value="<?= $val('catchupMinutes') ?>"></label></p>
</fieldset>
<fieldset><legend>Grenzen</legend>
  <p><label>Höchstkosten je Lauf (EUR) <input class="field" name="cost" type="number" step="0.01" min="0" max="100" value="<?= $val('maxCostEur') ?>"></label>
     <label>Höchstlaufzeit (Sekunden) <input class="field" name="runtime" type="number" min="10" max="3600" value="<?= $val('maxRuntimeSeconds') ?>"></label></p>
</fieldset>
<p><label>Quellen (eine je Zeile)<br><textarea class="field" name="sources" rows="3"><?= $list('sources') ?></textarea></label></p>
<p><label>MCP-Werkzeuge (Server/Werkzeug, eine je Zeile)<br><textarea class="field" name="tools" rows="2"><?= $list('tools') ?></textarea></label></p>
<p><label>Öffentliche age-Schlüssel der Empfänger (age1…, eine je Zeile)<br><textarea class="field" name="recipients" rows="2"><?= $list('recipients') ?></textarea></label></p>
<p class="meta">Ergebnisse werden lokal verschlüsselt und gehen immer in die Prüfung; Komponenten veröffentlichen nie. Zugangsdaten und private Schlüssel gehören nicht hierher.</p>
