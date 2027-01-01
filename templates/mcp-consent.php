<?php
use BlogSite\View as V;

$labels = \BlogSite\Mcp\Tokens::SCOPES;
$plain = \BlogSite\Mcp\Profiles::SCOPE_PLAIN;
$mins = static fn(int $s): string => $s >= 3600 ? (string) intdiv($s, 3600) . ' Stunde' . (intdiv($s, 3600) > 1 ? 'n' : '') : (string) intdiv($s, 60) . ' Minuten';
?>
<?php if ($step === 'done'): ?>
<h1><?= $denied ? 'Zugriff abgelehnt' : 'Zugriff erlaubt' ?></h1>
<p class="lead"><?= $denied ? 'Es wurde nichts freigegeben.' : 'Die Zustimmung wurde gespeichert.' ?> Weiter geht es mit einem Klick (die Weiterleitung geschieht nicht automatisch, damit die Sicherheitsrichtlinie der Seite eingehalten bleibt):</p>
<p><a class="btn btn-primary" href="<?= V::e($target) ?>" rel="noopener noreferrer">Zurück zu <?= V::e($client['name']) ?></a></p>
<?php else: ?>
<?php
$granted = array_values($scopes);
$offerList = array_values($offer ?? []);
$askedList = array_values($asked ?? []);
$rows = array_values(array_unique(array_merge($askedList, $granted, $offerList)));
$profileName = \BlogSite\Mcp\Profiles::labelForScopes($granted);
$reason = static fn(string $s): string => in_array($s, \BlogSite\Mcp\Profiles::PERSONAL_ONLY, true) ? 'Nur mit persönlichem Token, nie über OAuth.' : 'Deinem Konto fehlt die Rolle oder der Client ist für dieses Recht nicht freigegeben.';
$priv = !empty($privileged) || $offerList !== [];
?>
<h1>Zugriff erlauben?</h1>
<p class="lead"><strong><?= V::e($client['name']) ?></strong> möchte in deinem Namen auf BlogSite zugreifen.<?= $profileName ? ' Das entspricht dem Profil <strong>' . V::e($profileName) . '</strong>.' : '' ?></p>
<?php if (!$scopes): ?><p class="notice" role="alert">Für die angefragten Rechte fehlt dir die Rolle. Es kann nichts freigegeben werden.</p><?php endif; ?>

<h2>Angefordert und erteilt</h2>
<div class="table-scroll"><table class="cs-rights"><thead><tr><th scope="col">Recht</th><th scope="col">Was der Client damit kann</th><th scope="col">Angefordert</th><th scope="col">Ergebnis</th></tr></thead><tbody>
<?php foreach ($rows as $s): $isG = in_array($s, $granted, true); $isO = in_array($s, $offerList, true); $isA = in_array($s, $askedList, true); $p = $plain[$s] ?? [$s, $labels[$s] ?? '', '']; ?>
<tr><th scope="row"><?= V::e($p[0]) ?><br><code><?= V::e($s) ?></code></th>
<td data-label="Was der Client damit kann"><?= V::e($p[1]) ?><?= $p[2] !== '' ? '<br><span class="meta">' . V::e($p[2]) . '</span>' : '' ?></td>
<td data-label="Angefordert"><?= $isA ? 'ja' : 'nein' ?></td>
<td data-label="Ergebnis"><?php if ($isG): ?><strong>wird erteilt</strong><?php elseif ($isO): ?><strong>zusätzlich möglich</strong><br><span class="meta">nur mit deinem Häkchen unten</span><?php else: ?>nicht erteilt<br><span class="meta"><?= V::e($reason($s)) ?></span><?php endif; ?></td></tr>
<?php endforeach; ?>
</tbody></table></div>
<?php $missing = array_values(array_diff($askedList, $granted, $offerList)); if ($scopes && $missing): ?><p class="notice" role="status"><strong>Nicht freigegeben:</strong> <?= V::e(implode(', ', $missing)) ?> – der Client sieht deshalb nur die passenden Werkzeuge. (Entwürfe anlegen: BlogSite.Author oder BlogSite.Editor.)</p><?php endif; ?>

<h2>Laufzeit und Widerruf</h2>
<ul class="cs-facts">
  <li><strong>Zugriffsdauer:</strong> <?= V::e($mins(\BlogSite\Mcp\Tokens::ACCESS_TTL)) ?><?= $priv ? ', bei erhöhten Rechten nur ' . V::e($mins(\BlogSite\Mcp\Tokens::PRIVILEGED_ACCESS_TTL)) : '' ?>; danach erneuert sich der Zugriff automatisch, längstens <?= (int) (\BlogSite\Mcp\Tokens::REFRESH_TTL / 86400) ?> Tage, solange du ihn nicht widerrufst.</li>
  <li><strong>Widerruf:</strong> jederzeit unter „MCP-Plattform“ im Bereich Tokens; er wirkt sofort.</li>
  <li><strong>Nie:</strong> BlogSite veröffentlicht nichts automatisch und aktiviert keine Catalogs. Eingaben über diese Verbindung gelten als öffentlich.</li>
</ul>
<details class="help"><summary>Technische Angaben zum Client</summary><div class="help-body"><p class="meta">Client-ID: <code><?= V::e((string) ($client['client_id'] ?? '')) ?></code><?= !empty($query['redirect_uri']) ? '<br>Rückkehradresse: <code>' . V::e((string) parse_url((string) $query['redirect_uri'], PHP_URL_HOST)) . '</code>' : '' ?></p></div></details>

<form method="post" action="/oauth/authorize" class="stack">
  <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
  <?php if (!empty($privileged)): ?><p class="notice" role="alert"><strong>Erhöhte Rechte:</strong> <?= V::e(implode(', ', $privileged)) ?> erlaubt dem Client in deinem Namen: <?= V::e(implode(' ', array_map(static fn($s) => (\BlogSite\Mcp\Profiles::SCOPE_PLAIN[$s][0] ?? $s) . ' – ' . (\BlogSite\Mcp\Profiles::SCOPE_PLAIN[$s][1] ?? ''), $privileged))) ?> Aktiviert wird nie etwas; die Freigabe erfolgt durch einen Administrator im Cockpit.</p>
  <label class="mc-check"><input type="checkbox" name="confirm_privileged" value="1" required> Ich bestätige die erhöhten Rechte ausdrücklich.</label><?php endif; ?>
  <?php if ($offerList): ?><p class="notice" role="status"><strong>Zusätzlich möglich:</strong> Ein Administrator hat diesen Client für <?= V::e(implode(', ', $offerList)) ?> freigegeben, der Client hat den Scope aber nicht angefordert. Jeder Scope wird nur erteilt, wenn du ihn unten einzeln und ausdrücklich ankreuzt.</p>
  <?php foreach ($offerList as $os): $plain = \BlogSite\Mcp\Profiles::SCOPE_PLAIN[$os] ?? [$os, '', '']; ?>
  <label class="mc-check"><input type="checkbox" name="<?= $os === 'engineering:propose' ? 'extra_engineering' : 'extra_admin[]' ?>" value="<?= $os === 'engineering:propose' ? '1' : V::e($os) ?>"> <?= V::e($os) ?> zusätzlich erteilen – <?= V::e($plain[0]) ?>: <?= V::e($plain[1]) ?> <?= V::e($plain[2]) ?> (erhöhte Rechte, ausdrücklich bestätigt)</label>
  <?php endforeach; endif; ?>
  <?php foreach ($query as $k => $v): ?><input type="hidden" name="<?= V::e((string) $k) ?>" value="<?= V::e((string) $v) ?>"><?php endforeach; ?>
  <p><button class="btn btn-primary" type="submit" name="decision" value="allow"<?= $scopes ? '' : ' disabled' ?>>Erlauben</button>
     <button class="btn" type="submit" name="decision" value="deny" formnovalidate>Ablehnen</button></p>
</form>
<?php endif; ?>
