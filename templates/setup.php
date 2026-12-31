<?php
use BlogSite\View as V;

$icon = ['ok' => '✓ in Ordnung', 'warn' => '! Warnung', 'error' => '✗ Fehler', 'unchecked' => '○ nicht geprüft'];
$stat = ['done' => '✓ erledigt', 'skipped' => '– übersprungen', 'todo' => '○ offen', 'always' => '○ Prüfung'];
$field = static function (string $id, string $label, string $value = '', string $type = 'text', string $extra = '', string $hint = '') {
    echo '<label for="' . V::e($id) . '">' . V::e($label) . '</label>';
    echo '<input class="field" id="' . V::e($id) . '" name="' . V::e($id) . '" type="' . V::e($type) . '" value="' . V::e($value) . '" ' . $extra . '>';
    if ($hint !== '') {
        echo '<p class="meta">' . V::e($hint) . '</p>';
    }
};
$form = static function (string $step, string $csrf) {
    echo '<form method="post" action="/setup/step/' . V::e($step) . '" class="stack" autocomplete="off">';
    echo '<input type="hidden" name="csrf" value="' . V::e($csrf) . '">';
};
?>
<h1>Einrichtung</h1>
<?php if (!empty($flash)): ?><p class="notice" role="<?= $flash['ok'] ? 'status' : 'alert' ?>"><?= V::e($flash['message']) ?></p><?php endif; ?>

<?php if ($mode === 'token'): ?>
<p class="lead">Dieser Bereich ist geschützt. Gib den Bootstrap-Token ein, der dir über einen administrativen Weg (z. B. SFTP oder CLI) bereitgestellt wurde.</p>
<form method="post" action="/setup/token" class="stack">
  <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
  <label for="token">Bootstrap-Token</label>
  <input id="token" name="token" type="password" autocomplete="off" required class="field">
  <button class="btn btn-primary" type="submit">Weiter</button>
</form>

<?php elseif ($mode === 'overview'): ?>
<p class="lead">12 Schritte. Pflichtschritte müssen erledigt sein; MCP und KI-Agenten sind optional.</p>
<ol class="checks-list">
<?php foreach ($steps as $s): ?>
  <li>
    <?php if ($s['locked']): ?>
      <span><?= V::e($s['id']) ?> – <?= V::e($s['label']) ?></span> <span class="meta">gesperrt, vorherige Schritte fehlen</span>
    <?php else: ?>
      <a href="/setup/step/<?= V::e($s['id']) ?>"><?= V::e($s['id']) ?> – <?= V::e($s['label']) ?></a>
      <span class="meta"><?= V::e($stat[$s['status']] ?? $s['status']) ?><?= $s['optional'] ? ' · optional' : '' ?></span>
    <?php endif; ?>
  </li>
<?php endforeach; ?>
</ol>

<?php else: ?>
<p><a href="/setup">← Übersicht</a></p>
<h2>Schritt <?= V::e($step) ?> – <?= V::e($label) ?></h2>

<?php if ($step === '01'): ?>
<p class="meta">Fehler blockieren den Abschluss. Nicht prüfbare Tarifmerkmale sind manuell zu bestätigen.</p>
<table class="checks">
  <thead><tr><th>Prüfung</th><th>Zustand</th><th>Hinweis</th></tr></thead>
  <tbody>
  <?php foreach ($checks as $c): ?>
    <tr class="state-<?= V::e($c['state']) ?>"><td><?= V::e($c['label']) ?></td><td><?= V::e($icon[$c['state']]) ?></td><td><?= V::e($c['detail']) ?></td></tr>
  <?php endforeach; ?>
  </tbody>
</table>
<?php if ($blocked): ?><p class="notice" role="alert">Es gibt Fehler. Der Abschluss der Einrichtung ist blockiert.</p><?php endif; ?>

<?php elseif ($step === '02'): ?>
<?php $form($step, $csrf); ?>
  <?php $field('host', 'Datenbank-Host', $d['host'], 'text', 'required'); ?>
  <?php $field('port', 'Port', $d['port'], 'text', 'required inputmode="numeric"'); ?>
  <?php $field('name', 'Datenbankname', $d['name'], 'text', 'required'); ?>
  <?php $field('user', 'Benutzer', $d['user'], 'text', 'required', 'Verwende einen Benutzer mit minimalen Rechten, kein Root-Konto.'); ?>
  <?php $field('pass', 'Passwort', '', 'password', 'autocomplete="new-password"', $d['passSet'] ? 'Ein Passwort ist gespeichert. Leer lassen, um es zu behalten. Es wird nie angezeigt.' : 'Wird nie wieder angezeigt.'); ?>
  <?php $field('ssl', 'CA-Datei für TLS (optional)', $d['ssl']); ?>
  <button class="btn btn-primary" type="submit">Verbindung prüfen und speichern</button>
</form>

<?php elseif ($step === '03'): ?>
<?php $form($step, $csrf); ?>
  <?php $field('title', 'Seitentitel', $d['title'], 'text', 'required maxlength="80"'); ?>
  <?php $field('url', 'Basis-URL', $d['url'], 'text', 'required', 'Nur Schema und Host, z. B. https://blog.example.de. Sie bestimmt die Redirect-URI für Entra.'); ?>
  <?php $field('lang', 'Sprache', $d['lang'], 'text', 'required readonly'); ?>
  <?php $field('tz', 'Zeitzone', $d['tz'], 'text', 'required'); ?>
  <?php $field('media', 'Medienlimit je Datei (MB)', $d['media'], 'text', 'required inputmode="numeric"', 'PHP erlaubt aktuell: ' . $d['phpMax'] . ' (Upload / POST).'); ?>
  <button class="btn btn-primary" type="submit">Speichern</button>
</form>

<?php elseif ($step === '04'): ?>
<?php $form($step, $csrf); ?>
  <?php $field('tenant', 'Verzeichnis-ID (Tenant ID)', $d['tenant'], 'text', 'required'); ?>
  <?php $field('client', 'Anwendungs-ID (Client ID)', $d['client'], 'text', 'required'); ?>
  <input type="hidden" name="account" value="single">
  <p class="meta">Unterstützt wird ausschließlich Single Tenant.</p>
  <button class="btn btn-primary" type="submit">Speichern</button>
</form>
<h3>Redirect-URI</h3>
<p><code><?= V::e($d['redirect']) ?></code></p>
<h3>App Roles (JSON-Vorlage)</h3>
<p class="meta">In der App-Registrierung unter „App roles“ → „Create app role“ bzw. im Manifest einfügen. Die Rolle KI-Agent ist eine Anwendungsrolle ohne Veröffentlichungsrecht.</p>
<pre><code><?= V::e($d['rolesJson']) ?></code></pre>

<?php elseif ($step === '05'): ?>
<?php if ($d['cert']): ?>
<dl class="facts">
  <dt>Fingerabdruck (SHA-1, wie in Entra angezeigt)</dt><dd><code><?= V::e($d['cert']['sha1']) ?></code></dd>
  <dt>Fingerabdruck (SHA-256)</dt><dd><code><?= V::e($d['cert']['sha256']) ?></code></dd>
  <dt>Gültig bis</dt><dd><?= V::e($d['cert']['validTo']) ?></dd>
</dl>
<p><a class="btn btn-primary" href="/setup/cert.cer" download>Öffentliches Zertifikat herunterladen (.cer)</a></p>
<p class="meta">Der private Schlüssel liegt nur auf dem Server außerhalb des Webroots und ist nicht herunterladbar. Lade ausschließlich die .cer-Datei in Entra unter „Certificates &amp; secrets“ hoch.</p>
<?php else: ?>
<p>Erzeugt ein Schlüsselpaar (RSA 3072, SHA-256, 12 Monate) und ein selbstsigniertes Client-Zertifikat. Es dient nur der Anmeldung dieser Anwendung bei Entra, nicht als TLS-Zertifikat.</p>
<?php $form($step, $csrf); ?>
  <button class="btn btn-primary" type="submit">Zertifikat erzeugen</button>
</form>
<?php endif; ?>

<?php elseif ($step === '06'): ?>
<p class="meta">Punkte mit „automatisch geprüft“ verifiziert BlogSite selbst. Alle anderen musst du in Entra durchführen und hier bestätigen. Die Bestätigung ist keine technische Prüfung.</p>
<?php $form($step, $csrf); ?>
  <ul class="checks-list">
  <?php foreach ($d['items'] as $i): ?>
    <li>
      <?php if ($i['kind'] === 'verified'): ?>
        <span>✓ <?= V::e($i['label']) ?></span> <span class="meta">automatisch geprüft<?= $i['required'] ? '' : ' (nicht erforderlich)' ?></span>
      <?php else: ?>
        <label><input type="checkbox" name="item[<?= V::e($i['id']) ?>]" value="1"<?= $i['done'] ? ' checked' : '' ?>> <?= V::e($i['label']) ?><?= $i['required'] ? '' : ' (optional)' ?></label>
      <?php endif; ?>
      <?php if ($i['hint']): ?><br><span class="meta"><?= V::e($i['hint']) ?></span><?php endif; ?>
    </li>
  <?php endforeach; ?>
  </ul>
  <p class="meta">Redirect-URI: <code><?= V::e($d['redirect']) ?></code><?= $d['cert'] ? ' · Zertifikat SHA-1: <code>' . V::e($d['cert']['sha1']) . '</code>' : '' ?></p>
  <button class="btn btn-primary" type="submit">Checkliste speichern</button>
  <button class="btn" type="submit" name="action" value="probe">Tenant technisch prüfen</button>
</form>
<?php if ($d['probe']): ?><p class="meta">Letzte Tenant-Prüfung: <?= $d['probe']['ok'] ? 'bestätigt' : 'nicht bestätigt' ?>.</p><?php endif; ?>

<?php elseif ($step === '07'): ?>
<?php if (!$d['configured']): ?>
<p class="notice" role="alert">Die Entra-Konfiguration ist unvollständig (Schritte 03 bis 05).</p>
<?php endif; ?>
<?php if ($d['admin']): ?>
<p class="notice" role="status">Angemeldet als <?= V::e($d['admin']['name']) ?> mit Rolle BlogSite.Admin. Diese Identität gilt als erster Administrator.</p>
<?php elseif ($d['denied']): ?>
<p class="notice" role="alert">Die Anmeldung war erfolgreich, aber ohne Administratorrolle. Gefundene Rollen: <?= V::e($d['denied']['roles'] ? implode(', ', $d['denied']['roles']) : 'keine') ?>.</p>
<?php endif; ?>
<p>Melde dich mit deinem Entra-Konto an. Die Einrichtung kann nur abgeschlossen werden, wenn diese Anmeldung die Rolle BlogSite.Admin trägt.</p>
<p><a class="btn btn-primary" href="/auth/login">Mit Microsoft anmelden</a></p>

<?php elseif ($step === '08'): ?>
<?php $form($step, $csrf); ?>
  <?php $field('recipient', 'Öffentlicher age-Schlüssel (age1…)', $d['recipient'], 'text', 'required spellcheck="false"', 'Erzeuge das Schlüsselpaar lokal. Gib hier ausschließlich den öffentlichen Schlüssel ein. Der private Schlüssel gehört nie auf den Server.'); ?>
  <button class="btn btn-primary" type="submit">Speichern</button>
</form>

<?php elseif ($step === '09'): ?>
<p class="meta">Optional. Server werden deaktiviert gespeichert. Zugangsdaten werden nicht abgelegt, nur der Name des Secrets in der externen Laufzeit.</p>
<?php foreach ($d['servers'] as $s): ?>
<?php $form($step, $csrf); ?>
  <input type="hidden" name="action" value="remove"><input type="hidden" name="name" value="<?= V::e($s['name']) ?>">
  <p><strong><?= V::e($s['name']) ?></strong> · <?= V::e($s['url']) ?> · <?= V::e($s['transport']) ?> · Auth: <?= V::e($s['auth']) ?> <button class="btn" type="submit">Entfernen</button></p>
</form>
<?php endforeach; ?>
<?php $form($step, $csrf); ?>
  <input type="hidden" name="action" value="add">
  <?php $field('name', 'Name', '', 'text', 'required'); ?>
  <?php $field('url', 'URL (https, öffentlich, Port 443)', '', 'text', 'required'); ?>
  <label for="transport">Transport</label>
  <select class="field" id="transport" name="transport"><option>streamable-http</option><option>sse</option></select>
  <label for="auth">Authentifizierung</label>
  <select class="field" id="auth" name="auth"><option value="none">keine</option><option value="bearer">Bearer (Secret-Name)</option><option value="entra">Entra</option></select>
  <?php $field('secret_ref', 'Secret-Name (nur bei Bearer, z. B. MCP_TOKEN)', ''); ?>
  <?php $field('tools', 'Erlaubte Werkzeuge (kommagetrennt, keine Pauschalfreigabe)', '', 'text', 'required'); ?>
  <button class="btn btn-primary" type="submit">Server hinzufügen</button>
</form>
<?php $form($step, $csrf); ?>
  <button class="btn" type="submit" name="action" value="finish">Fertig</button>
  <button class="btn" type="submit" name="action" value="skip">Überspringen</button>
</form>

<?php elseif ($step === '10'): ?>
<p class="meta">Optional. Agenten werden deaktiviert gespeichert und können nicht veröffentlichen. Anweisungen und Schlüssel liegen nicht auf diesem Server, nur der Name des Secrets in der externen Laufzeit.</p>
<?php foreach ($d['agents'] as $a): ?>
<?php $form($step, $csrf); ?>
  <input type="hidden" name="action" value="remove"><input type="hidden" name="name" value="<?= V::e($a['name']) ?>">
  <p><strong><?= V::e($a['name']) ?></strong> · <?= V::e($a['provider']) ?> · <?= V::e($a['model']) ?> · <?= V::e($a['schedule']) ?> <button class="btn" type="submit">Entfernen</button></p>
</form>
<?php endforeach; ?>
<?php $form($step, $csrf); ?>
  <input type="hidden" name="action" value="add">
  <?php $field('name', 'Name', '', 'text', 'required'); ?>
  <label for="provider">Anbieter</label>
  <select class="field" id="provider" name="provider"><option value="openai">OpenAI</option><option value="google">Google</option><option value="azure_foundry">Azure Foundry</option></select>
  <?php $field('model', 'Modell', '', 'text', 'required'); ?>
  <?php $field('sources', 'Erlaubte Quell-Hosts (kommagetrennt)', '', 'text', 'required'); ?>
  <label for="schedule">Zeitplan (<?= V::e($d['tz']) ?>)</label>
  <select class="field" id="schedule" name="schedule"><option value="manual">manuell</option><option value="daily">täglich</option><option value="weekly">wöchentlich</option></select>
  <label for="weekday">Wochentag (nur wöchentlich)</label>
  <select class="field" id="weekday" name="weekday"><?php foreach (['mo', 'di', 'mi', 'do', 'fr', 'sa', 'so'] as $w): ?><option><?= $w ?></option><?php endforeach; ?></select>
  <?php $field('time', 'Uhrzeit (HH:MM)', '06:00'); ?>
  <?php $field('budget', 'Monatsbudget (EUR)', '10', 'text', 'required inputmode="numeric"'); ?>
  <?php $field('runtime', 'Laufzeitlimit (Minuten)', '15', 'text', 'required inputmode="numeric"'); ?>
  <?php $field('secret_ref', 'Secret-Name in der externen Laufzeit (z. B. OPENAI_API_KEY)', '', 'text', 'required'); ?>
  <button class="btn btn-primary" type="submit">Agent hinzufügen</button>
</form>
<?php $form($step, $csrf); ?>
  <button class="btn" type="submit" name="action" value="finish">Fertig</button>
  <button class="btn" type="submit" name="action" value="skip">Überspringen</button>
</form>

<?php elseif ($step === '11'): ?>
<?php if ($d['result']): ?>
<table class="checks">
  <thead><tr><th>Prüfung</th><th>Zustand</th><th>Hinweis</th></tr></thead>
  <tbody>
  <?php foreach ($d['result']['results'] as $c): ?>
    <tr class="state-<?= V::e($c['state']) ?>"><td><?= V::e($c['label']) ?></td><td><?= V::e($icon[$c['state']] ?? $c['state']) ?></td><td><?= V::e($c['detail']) ?></td></tr>
  <?php endforeach; ?>
  </tbody>
</table>
<?php endif; ?>
<?php $form($step, $csrf); ?>
  <p>Wendet ausstehende Datenbankmigrationen an und führt die Sicherheitsprüfung aus. Fehler blockieren den Abschluss.</p>
  <button class="btn btn-primary" type="submit">Migrationen ausführen und prüfen</button>
</form>

<?php elseif ($step === '12'): ?>
<p class="meta">Optional. Nichts davon blockiert die Einrichtung; es wird nichts erfunden oder veröffentlicht.</p>
<ul>
  <li>Connect-API-Version dieser Installation: <strong><?= V::e((string) $d['api']) ?></strong>. Verbindungen (Docker-Agent, MCP, Author App) legst du nach dem Abschluss unter Admin → Verbindungen an. Dafür muss die Adresse der Seite gesetzt sein: <?= $d['appUrl'] !== '' ? '✓ ' . V::e($d['appUrl']) : '✗ fehlt (Schritt 03)' ?>.</li>
  <li>Release: <?php if ($d['release'] === null): ?>kein Release-Manifest vorhanden; Support zeigt keine Downloads.<?php else: ?>Version <?= V::e($d['release']['version']) ?>, <?= $d['release']['compatible'] ? 'kompatibel' : 'NICHT kompatibel (keine Downloads)' ?><?= $d['release']['image'] ? ', Image mit Digest' : '' ?>.<?php endif; ?> Download-Basisadresse: <?= $d['releaseBase'] !== '' ? V::e($d['releaseBase']) : 'nicht gesetzt (Admin → Einstellungen)' ?>.</li>
  <li>Support: unter <code>/support</code> verfügbar (Anleitungen und Referenz, ohne Anmeldung).</li>
  <li>Rechtliches: <?= $d['legalMissing'] ? 'Pflichtangaben fehlen (' . V::e(implode(', ', $d['legalMissing'])) . '). Bis dahin zeigen Impressum und Datenschutz nur einen neutralen Hinweis.' : ($d['legalReviewed'] ? '✓ vollständig und bestätigt.' : 'Angaben vollständig, Prüfbestätigung fehlt.') ?> Pflege: Admin → Einstellungen → „Rechtliche Angaben“. Die Texte müssen rechtlich geprüft werden.</li>
</ul>
<?php $form($step, $csrf); ?>
  <button class="btn" type="submit" name="action" value="finish">Weiter</button>
  <button class="btn" type="submit" name="action" value="skip">Überspringen</button>
</form>

<?php elseif ($step === '13'): ?>
<p class="meta">Optional. Wähle, wofür KI-Clients BlogSite nutzen sollen. Das Profil schaltet nur Werkzeugfreigaben ein; Tokens, OAuth-Clients und Rollen vergibt niemand automatisch. Fehlende Voraussetzungen verhindern die Einrichtung von BlogSite nicht.</p>
<?php if (!$d['available']): ?>
<p class="notice" role="status">Die Datenbank ist noch nicht bereit (Schritt 11, Migrationen). Du kannst diesen Schritt überspringen und später unter Administration → MCP-Plattform → Einrichtung nachholen.</p>
<?php $form($step, $csrf); ?>
  <button class="btn" type="submit" name="action" value="skip">Überspringen</button>
</form>
<?php else: ?>
<?php
$applyAction = '/setup/step/13';
$viewAction = '/setup/step/13';
$applyHidden = ['action' => 'apply'];
$applyExtra = ' <button class="btn" type="submit" name="action" value="finish" formnovalidate>Ohne Änderung weiter</button> <button class="btn" type="submit" name="action" value="skip" formnovalidate>Überspringen</button>';
$profiles = $d['profiles'];
$selected = $d['selected'];
$plan = $d['plan'];
$checks = $d['checks'];
$current = $d['current'];
$base = '';
echo V::render('_mcp-profile', compact('profiles', 'selected', 'plan', 'checks', 'current', 'csrf', 'applyAction', 'viewAction', 'applyHidden', 'applyExtra', 'base'));
?>
<?php endif; ?>

<?php elseif ($step === '14'): ?>
<?php if ($d['blockers']): ?>
<p class="notice" role="alert">Der Abschluss ist blockiert:</p>
<ul><?php foreach ($d['blockers'] as $b): ?><li><?= V::e($b) ?></li><?php endforeach; ?></ul>
<?php else: ?>
<p>Alle Bedingungen sind erfüllt. Nach dem Abschluss ist die Einrichtung gesperrt (404). Eine erneute Aktivierung ist nur offline per SFTP oder CLI möglich.</p>
<?php $form($step, $csrf); ?>
  <button class="btn btn-primary" type="submit">Einrichtung abschließen</button>
</form>
<?php endif; ?>
<?php endif; ?>
<?php endif; ?>
