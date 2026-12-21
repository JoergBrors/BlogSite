<?php
use BlogSite\View as V;

/** @var array<string,mixed>|null $connEdit */
$ce = $connEdit ?? null;
$ge = $groupEdit ?? null;
$mark = static fn(?bool $ok): string => $ok === true ? '<span class="mc-status ok"><span aria-hidden="true">✓</span> Erledigt</span>' : ($ok === false ? '<span class="mc-status warn"><span aria-hidden="true">!</span> Offen</span>' : '<span class="mc-status"><span aria-hidden="true">–</span> Übersprungen</span>');
$runtimeById = [];
foreach ($runtimes as $r) {
    $runtimeById[(int) $r['id']] = $r;
}
$idByConn = [];
foreach ($identities as $i) {
    $idByConn[(int) $i['connection_id']] = $i;
}
$selGroups = array_values(array_filter($groups, static fn($g) => (int) $g['azure_id'] === (int) $sel));
$memberConns = [];
foreach ($membership as $cid => $names) {
    foreach ($selGroups as $g) {
        if (in_array($g['name'], $names, true)) {
            $memberConns[$cid] = true;
        }
    }
}
?>
<h1>Azure und Verarbeitungsgruppen</h1>
<?= V::render('_admin-nav', ['active' => 'azure']) ?>
<p class="lead">Aufträge laufen über Azure Queue Storage: BlogSite darf nur senden, jede Runtime holt mit einer eigenen Identität und einem lokal erzeugten Zertifikat ab. Hier liegen nur Bezeichner – keine Schlüssel, kein Shared Key. BlogSite legt in Azure nichts an; die nötigen Schritte stehen weiter unten zum Kopieren.</p>
<?php if (!empty($message)): ?><p class="notice" role="<?= $ok ? 'status' : 'alert' ?>" tabindex="-1" id="meldung"><?= V::e($message) ?></p><?php endif; ?>

<nav aria-label="Auf dieser Seite" class="meta"><a href="#verbindungen">Verbindungen</a> · <a href="#gruppen">Verarbeitungsgruppen</a><?php if ($sel > 0): ?> · <a href="#status">Einrichtungsstatus</a> · <a href="#test">Verbindungstest</a> · <a href="#runtimes">Runtimes</a> · <a href="#anleitung">Einrichtung in Azure</a><?php endif; ?></nav>

<section aria-labelledby="verbindungen">
<h2 id="verbindungen">Azure-Verbindungen</h2>
<?php if (!$items): ?><p class="meta">Noch keine Verbindung. Lege unten die erste an.</p><?php else: ?>
<div class="table-scroll"><table class="checks">
  <caption class="sr-only">Gespeicherte Azure-Verbindungen</caption>
  <thead><tr><th scope="col">Name</th><th scope="col">Speicherkonto</th><th scope="col">Mandant (Tenant)</th><th scope="col">Sender-Client-ID</th><th scope="col">Letzter Test</th><th scope="col">Aktionen</th></tr></thead>
  <tbody>
<?php foreach ($items as $a): $t = $a['last_test_json'] ? (json_decode((string) $a['last_test_json'], true) ?: []) : []; $tOk = $t ? !in_array(false, array_column($t, 'ok'), true) : null; ?>
  <tr<?= (int) $a['id'] === (int) $sel ? ' aria-current="true"' : '' ?>>
    <th scope="row"><?= V::e($a['name']) ?><?= (int) $a['id'] === (int) $sel ? ' <span class="meta">(ausgewählt)</span>' : '' ?></th>
    <td><code><?= V::e($a['storage_account']) ?></code></td>
    <td><code><?= V::e($a['tenant_id']) ?></code></td>
    <td><?= $a['sender_client_id'] ? '<code>' . V::e($a['sender_client_id']) . '</code>' : '<span class="meta">fehlt</span>' ?></td>
    <td><?= $tOk === null ? '<span class="meta">noch nicht getestet</span>' : ($tOk ? '<span class="mc-status ok"><span aria-hidden="true">✓</span> bestanden</span>' : '<span class="mc-status bad"><span aria-hidden="true">✕</span> nicht bestanden</span>') . '<br><span class="meta">' . V::e((string) $a['last_test_at']) . ' UTC</span>' ?></td>
    <td>
      <a class="btn" href="/admin/azure?id=<?= (int) $a['id'] ?>#status" aria-label="Status und Einrichtung von <?= V::e($a['name']) ?> öffnen">Öffnen</a>
      <a class="btn" href="/admin/azure?bearbeiten=<?= (int) $a['id'] ?>&amp;id=<?= (int) $a['id'] ?>#verbindung-form" aria-label="<?= V::e($a['name']) ?> bearbeiten">Bearbeiten</a>
      <form method="post" action="/admin/azure/test" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="azure" value="<?= (int) $a['id'] ?>"><button class="btn" type="submit" aria-label="Verbindung <?= V::e($a['name']) ?> testen">Testen</button></form>
      <details class="meta"><summary>Löschen …</summary>
        <form method="post" action="/admin/azure/loeschen"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="azure" value="<?= (int) $a['id'] ?>">
          <p>Entfernt die Verbindung <strong><?= V::e($a['name']) ?></strong> samt Runtime-Identitäten aus BlogSite. Zugeordnete Gruppen bleiben ohne Verbindung bestehen. In Azure ändert sich nichts.</p>
          <button class="btn" type="submit" aria-label="Verbindung <?= V::e($a['name']) ?> endgültig entfernen">Endgültig entfernen</button></form></details>
    </td></tr>
<?php endforeach; ?>
  </tbody></table></div>
<?php endif; ?>

<form method="post" action="/admin/azure/verbindung" class="stack" id="verbindung-form">
  <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
  <fieldset>
    <legend><?= $ce ? 'Verbindung ändern: ' . V::e($ce['name']) : 'Neue Verbindung anlegen' ?></legend>
    <p class="meta">Pflichtfelder sind mit „Pflicht“ gekennzeichnet. Alle Angaben sind Bezeichner, keine Geheimnisse.</p>
    <label for="az-name">Name (Pflicht)</label>
    <input class="field" id="az-name" name="name" maxlength="40" required pattern="[a-z0-9][a-z0-9\-]{1,39}" aria-describedby="az-name-h" value="<?= V::e((string) ($ce['name'] ?? '')) ?>"<?= $ce ? ' readonly' : '' ?>>
    <small id="az-name-h" class="meta"><?= $ce ? 'Der Name bleibt beim Ändern gleich.' : 'Kleinbuchstaben, Ziffern und Bindestrich, 2 bis 40 Zeichen.' ?></small>
    <label for="az-tenant">Mandanten-ID, Tenant (Pflicht)</label>
    <input class="field" id="az-tenant" name="tenant" required pattern="[0-9a-fA-F\-]{36}" inputmode="text" autocomplete="off" aria-describedby="az-tenant-h" value="<?= V::e((string) ($ce['tenant_id'] ?? '')) ?>">
    <small id="az-tenant-h" class="meta">GUID, z. B. aus Entra ID → Übersicht → Verzeichnis-ID (Mandanten-ID).</small>
    <label for="az-account">Speicherkonto (Pflicht)</label>
    <input class="field" id="az-account" name="account" required pattern="[a-z0-9]{3,24}" autocomplete="off" aria-describedby="az-account-h" value="<?= V::e((string) ($ce['storage_account'] ?? '')) ?>">
    <small id="az-account-h" class="meta">3 bis 24 Kleinbuchstaben und Ziffern.</small>
    <label for="az-client">Client-ID der BlogSite-Sender-App (empfohlen)</label>
    <input class="field" id="az-client" name="client" pattern="[0-9a-fA-F\-]{36}" autocomplete="off" aria-describedby="az-client-h" value="<?= V::e((string) ($ce['sender_client_id'] ?? '')) ?>">
    <small id="az-client-h" class="meta">GUID der App-Registrierung, die Nachrichten sendet. Ohne sie ist kein Test und kein Senden möglich.</small>
    <label for="az-sub">Abonnement-ID (optional)</label>
    <input class="field" id="az-sub" name="subscription" pattern="[0-9a-fA-F\-]{36}" autocomplete="off" aria-describedby="az-sub-h" value="<?= V::e((string) ($ce['subscription_id'] ?? '')) ?>">
    <small id="az-sub-h" class="meta">Nur für die generierten Befehle weiter unten.</small>
    <label for="az-rg">Ressourcengruppe (optional)</label>
    <input class="field" id="az-rg" name="rg" maxlength="90" autocomplete="off" aria-describedby="az-rg-h" value="<?= V::e((string) ($ce['resource_group'] ?? '')) ?>">
    <small id="az-rg-h" class="meta">Nur für die generierten Befehle weiter unten.</small>
    <p><button class="btn btn-primary" type="submit"><?= $ce ? 'Änderungen speichern' : 'Verbindung anlegen' ?></button>
    <?php if ($ce): ?><a class="btn" href="/admin/azure<?= $sel > 0 ? '?id=' . (int) $sel : '' ?>">Abbrechen</a><?php endif; ?></p>
  </fieldset>
</form>
</section>

<?php if ($sel > 0 && $selRow): ?>
<?php
$hasClient = (string) ($selRow['sender_client_id'] ?? '') !== '';
$certOk = (bool) ($cert && $cert['info']);
$hasQueue = $groupQueue !== '';
$hasMember = (bool) $memberConns;
$allCerts = $memberConns && count(array_filter(array_keys($memberConns), static fn($c) => !empty($idByConn[$c]['cert_thumbprint']) && !empty($idByConn[$c]['client_id']))) === count($memberConns);
$tested = $test ? !in_array(false, array_column($test, 'ok'), true) : null;
?>
<section aria-labelledby="status">
<h2 id="status">Einrichtungsstatus: <?= V::e($selRow['name']) ?></h2>
<p class="meta">Abgleich dessen, was BlogSite weiß. Ob Azure die Rollen tatsächlich vergeben hat, zeigt erst der Verbindungstest.</p>
<div class="table-scroll"><table class="checks">
  <caption class="sr-only">Einrichtungsstatus der Verbindung <?= V::e($selRow['name']) ?></caption>
  <thead><tr><th scope="col">Schritt</th><th scope="col">Stand</th><th scope="col">Was zu tun ist</th></tr></thead>
  <tbody>
    <tr><th scope="row">Verbindung gespeichert</th><td><?= $mark(true) ?></td><td>Speicherkonto <code><?= V::e($selRow['storage_account']) ?></code></td></tr>
    <tr><th scope="row">Sender-Client-ID eingetragen</th><td><?= $mark($hasClient) ?></td><td><?= $hasClient ? '<code>' . V::e($selRow['sender_client_id']) . '</code>' : 'Client-ID der BlogSite-Sender-App oben eintragen (Bearbeiten).' ?></td></tr>
    <tr><th scope="row">BlogSite-Zertifikat (Sender) aktiv</th><td><?= $mark($certOk) ?></td><td><?= $certOk ? 'Gültig bis ' . V::e(date('d.m.Y', (int) ($cert['info']['validTo'] ?? 0))) . '. <a href="/admin/zertifikate/azure.cer">Öffentliches Zertifikat (.cer) herunterladen</a> und in der Sender-App hochladen.' : 'Unter <a href="/admin/einstellungen">Einstellungen → Zertifikate</a> „Azure-Queue-App“ erzeugen und aktivieren.' ?></td></tr>
    <tr><th scope="row">Queue einer Gruppe zugeordnet</th><td><?= $mark($hasQueue) ?></td><td><?= $hasQueue ? 'Queue <code>' . V::e($groupQueue) . '</code>' : 'Unten eine Verarbeitungsgruppe mit Queue für diese Verbindung anlegen.' ?></td></tr>
    <tr><th scope="row">Mindestens eine Runtime in der Gruppe</th><td><?= $mark($hasMember) ?></td><td><?= $hasMember ? count($memberConns) . ' Runtime(s)' : 'Unten bei „Runtimes“ eine Runtime aufnehmen.' ?></td></tr>
    <tr><th scope="row">Runtimes: Client-ID und Zertifikat gemeldet</th><td><?= $mark($hasMember ? $allCerts : false) ?></td><td><?= $allCerts ? 'Alle Mitglieder haben Client-ID und Zertifikat.' : 'Unter „Runtimes“ Client-ID eintragen und das Zertifikat von der Runtime erzeugen lassen.' ?></td></tr>
    <tr><th scope="row">Verbindungstest bestanden</th><td><?= $mark($tested) ?></td><td><?= $tested === null ? 'Noch nicht getestet – „Verbindung testen“ wählen.' : ($tested ? 'Zuletzt am ' . V::e((string) $selRow['last_test_at']) . ' UTC.' : 'Der letzte Test ist fehlgeschlagen, Details unten.') ?></td></tr>
  </tbody></table></div>
</section>

<section aria-labelledby="test">
<h2 id="test">Verbindungstest</h2>
<p>Prüft vom BlogSite-Server aus: Konfiguration, Zertifikat, Anmeldung bei Entra ID und Zugriff auf die Queue. <strong>Der Test sendet eine neutrale Testnachricht</strong> (nur „synthetic“, Lebensdauer <?= (int) \BlogSite\Azure\AzureCheck::TTL_SECONDS ?> Sekunden). Sie wird nicht als Auftrag verarbeitet; eine Runtime verwirft sie als ungültig.</p>
<form method="post" action="/admin/azure/test" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="azure" value="<?= (int) $sel ?>"><button class="btn btn-primary" type="submit">Verbindung <?= V::e($selRow['name']) ?> testen</button></form>
<?php if ($test): ?>
<div class="table-scroll"><table class="checks">
  <caption>Ergebnis vom <?= V::e((string) $selRow['last_test_at']) ?> UTC</caption>
  <thead><tr><th scope="col">Prüfung</th><th scope="col">Ergebnis</th><th scope="col">Hinweis</th></tr></thead><tbody>
<?php foreach ($test as $t): ?><tr><th scope="row"><?= V::e($t['label']) ?></th><td><?= $t['ok'] === true ? '<span class="mc-status ok"><span aria-hidden="true">✓</span> in Ordnung</span>' : ($t['ok'] === false ? '<span class="mc-status bad"><span aria-hidden="true">✕</span> fehlgeschlagen</span>' : '<span class="mc-status"><span aria-hidden="true">–</span> übersprungen</span>') ?></td><td><?= V::e($t['detail']) ?></td></tr><?php endforeach; ?>
  </tbody></table></div>
<?php endif; ?>
</section>

<section aria-labelledby="runtimes">
<h2 id="runtimes">Runtimes und Agent-Zugriff</h2>
<p class="meta">Jede Runtime braucht einen eigenen Service Principal (Client-ID). Das Zertifikat erzeugt die Runtime lokal und meldet nur Fingerabdruck und Ablauf; der private Schlüssel verlässt sie nie.</p>
<?php if (!$runtimes): ?><p class="meta">Es gibt noch keine gekoppelte Runtime.</p><?php else: ?>
<div class="table-scroll"><table class="checks">
  <caption class="sr-only">Runtimes und ihr Azure-Stand für <?= V::e($selRow['name']) ?></caption>
  <thead><tr><th scope="col">Runtime</th><th scope="col">Gruppen</th><th scope="col">Client-ID</th><th scope="col">Zertifikat</th><th scope="col">Identität</th><th scope="col">Letzter Runtime-Test</th><th scope="col">Aktionen</th></tr></thead><tbody>
<?php foreach ($runtimes as $r): $cid = (int) $r['id']; $idn = $idByConn[$cid] ?? null; $pr = $lastProbe[$r['name']] ?? null; $groupsOf = $membership[$cid] ?? []; ?>
  <tr>
    <th scope="row"><?= V::e($r['name']) ?><br><span class="meta">Status: <?= V::e((string) $r['status']) ?><?= $r['reported_at'] ? ', zuletzt gemeldet ' . V::e((string) $r['reported_at']) . ' UTC' : ', noch nie gemeldet' ?></span></th>
    <td><?= $groupsOf ? V::e(implode(', ', $groupsOf)) : '<span class="meta">keine</span>' ?></td>
    <td><?= $idn && $idn['client_id'] ? '<code>' . V::e((string) $idn['client_id']) . '</code>' : '<span class="meta">fehlt</span>' ?></td>
    <td><?= $idn && $idn['cert_thumbprint'] ? '<code>' . V::e(substr((string) $idn['cert_thumbprint'], 0, 16)) . '…</code><br><span class="meta">bis ' . V::e((string) $idn['cert_not_after']) . '</span>' : '<span class="meta">nicht gemeldet</span>' ?></td>
    <td><?= $idn ? V::e((string) $idn['status']) . ($idn['last_auth_at'] ? '<br><span class="meta">letzte Anmeldung ' . V::e((string) $idn['last_auth_at']) . '</span>' : '') : '<span class="meta">nicht angelegt</span>' ?></td>
    <td><?php if ($pr): ?><?= $pr['code'] === 'ok' ? '<span class="mc-status ok"><span aria-hidden="true">✓</span> in Ordnung</span>' : ($pr['code'] === null ? '<span class="mc-status warn"><span aria-hidden="true">…</span> wartet</span>' : '<span class="mc-status bad"><span aria-hidden="true">✕</span> ' . V::e((string) $pr['code']) . '</span>') ?><br><span class="meta"><?= V::e((string) $pr['hint']) ?> (<?= V::e((string) $pr['at']) ?>)</span><?php else: ?><span class="meta">noch nicht getestet</span><?php endif; ?></td>
    <td>
      <form method="post" action="/admin/azure/runtime-test" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="azure" value="<?= (int) $sel ?>"><input type="hidden" name="connection" value="<?= $cid ?>"><button class="btn" type="submit" aria-label="Azure-Zugriff der Runtime <?= V::e($r['name']) ?> testen">Runtime testen</button></form>
      <form method="post" action="/admin/azure/identitaet" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="azure" value="<?= (int) $sel ?>"><input type="hidden" name="connection" value="<?= $cid ?>"><button class="btn" type="submit" name="cert" value="1" formnovalidate aria-label="Zertifikat von Runtime <?= V::e($r['name']) ?> erzeugen lassen">Zertifikat erzeugen</button></form>
    </td></tr>
<?php endforeach; ?>
  </tbody></table></div>

<form method="post" action="/admin/azure/identitaet" class="stack">
  <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="azure" value="<?= (int) $sel ?>">
  <fieldset><legend>Client-ID einer Runtime eintragen oder ändern</legend>
    <label for="id-conn">Runtime</label>
    <select class="field" id="id-conn" name="connection"><?php foreach ($runtimes as $r): ?><option value="<?= (int) $r['id'] ?>"><?= V::e($r['name']) ?></option><?php endforeach; ?></select>
    <label for="id-client">Client-ID der Runtime-App (Pflicht)</label>
    <input class="field" id="id-client" name="client" required pattern="[0-9a-fA-F\-]{36}" autocomplete="off" aria-describedby="id-client-h">
    <small id="id-client-h" class="meta">GUID der eigenen App-Registrierung dieser Runtime (nicht die des Senders).</small>
    <p><button class="btn btn-primary" type="submit">Client-ID speichern</button></p>
  </fieldset>
</form>
<?php if ($identities): ?>
<form method="post" action="/admin/azure/identitaet" class="stack">
  <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="azure" value="<?= (int) $sel ?>"><input type="hidden" name="revoke" value="1">
  <fieldset><legend>Identität einer Runtime widerrufen</legend>
    <p class="meta">Die Runtime verliert den Queue-Zugriff in BlogSite. In Azure entfernst du die Rolle und die App-Registrierung selbst.</p>
    <label for="rv-conn">Runtime</label>
    <select class="field" id="rv-conn" name="connection"><?php foreach ($identities as $i): ?><option value="<?= (int) $i['connection_id'] ?>"><?= V::e($i['runtime']) ?></option><?php endforeach; ?></select>
    <p><button class="btn" type="submit">Identität widerrufen</button></p>
  </fieldset>
</form>
<?php endif; ?>
<?php endif; ?>
</section>

<section aria-labelledby="anleitung">
<h2 id="anleitung">Einrichtung in Azure (Checkliste und Befehle)</h2>
<?php if (!$steps): ?><p class="meta">Lege unten eine Verarbeitungsgruppe mit Queue für diese Verbindung an, dann erscheinen die Befehle.</p><?php else: ?>
<ol><?php foreach ($steps as $s): ?><li><strong><?= V::e($s['title']) ?></strong> – <?= V::e($s['why']) ?><pre tabindex="0"><code><?= V::e($s['cli']) ?></code></pre></li><?php endforeach; ?></ol>
<p class="meta">Platzhalter in spitzen Klammern ersetzt du selbst. BlogSite führt diese Befehle nie aus.</p>
<?php endif; ?>
</section>
<?php endif; ?>

<section aria-labelledby="gruppen">
<h2 id="gruppen">Verarbeitungsgruppen</h2>
<p class="meta">Eine Gruppe verbindet Runtimes mit einer Queue. Eine neue Queue legst du nur bei einer anderen Sicherheitsgrenze an.</p>
<?php if (!$groups): ?><p class="meta">Noch keine Gruppe.</p><?php else: ?>
<div class="table-scroll"><table class="checks">
  <caption class="sr-only">Verarbeitungsgruppen</caption>
  <thead><tr><th scope="col">Gruppe</th><th scope="col">Queue und Verbindung</th><th scope="col">Runtimes</th><th scope="col">Aktionen</th></tr></thead><tbody>
<?php foreach ($groups as $g): ?><tr>
  <th scope="row"><?= V::e($g['name']) ?><?= $g['description'] ? '<br><span class="meta">' . V::e((string) $g['description']) . '</span>' : '' ?></th>
  <td><?= $g['queue_name'] ? '<code>' . V::e($g['queue_name']) . '</code> @ ' . V::e((string) $g['azure']) : '<span class="meta">keine Queue</span>' ?></td>
  <td><?= V::e((string) $g['runtimes']) ?: '<span class="meta">keine</span>' ?></td>
  <td>
    <a class="btn" href="/admin/azure?gruppe=<?= V::e($g['name']) ?><?= $sel > 0 ? '&amp;id=' . (int) $sel : '' ?>#gruppe-form" aria-label="Gruppe <?= V::e($g['name']) ?> bearbeiten">Bearbeiten</a>
    <form method="post" action="/admin/azure/mitglied" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="group" value="<?= (int) $g['id'] ?>">
      <label class="sr-only" for="m-<?= (int) $g['id'] ?>">Runtime für Gruppe <?= V::e($g['name']) ?></label>
      <select class="field" id="m-<?= (int) $g['id'] ?>" name="connection"><?php foreach ($runtimes as $r): ?><option value="<?= (int) $r['id'] ?>"><?= V::e($r['name']) ?></option><?php endforeach; ?></select>
      <label class="sr-only" for="o-<?= (int) $g['id'] ?>">Aktion</label>
      <select class="field" id="o-<?= (int) $g['id'] ?>" name="on"><option value="1">aufnehmen</option><option value="0">entfernen</option></select>
      <button class="btn" type="submit" aria-label="Mitgliedschaft in Gruppe <?= V::e($g['name']) ?> ändern">Ändern</button></form>
    <details class="meta"><summary>Löschen …</summary>
      <form method="post" action="/admin/azure/gruppe-loeschen"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="group" value="<?= (int) $g['id'] ?>">
        <p>Entfernt die Gruppe <strong><?= V::e($g['name']) ?></strong>, ihre Zuordnungen <strong>und die zugehörigen Aufträge</strong> aus BlogSite. Die Queue in Azure bleibt bestehen.</p>
        <button class="btn" type="submit" aria-label="Gruppe <?= V::e($g['name']) ?> endgültig entfernen">Endgültig entfernen</button></form></details>
  </td></tr><?php endforeach; ?>
  </tbody></table></div>
<?php endif; ?>

<form method="post" action="/admin/azure/gruppe" class="stack" id="gruppe-form">
  <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
  <fieldset><legend><?= $ge ? 'Gruppe ändern: ' . V::e($ge['name']) : 'Neue Gruppe anlegen' ?></legend>
    <label for="g-name">Name (Pflicht)</label>
    <input class="field" id="g-name" name="name" maxlength="40" required pattern="[a-z0-9][a-z0-9\-]{1,39}" aria-describedby="g-name-h" value="<?= V::e((string) ($ge['name'] ?? '')) ?>"<?= $ge ? ' readonly' : '' ?>>
    <small id="g-name-h" class="meta">Kleinbuchstaben, Ziffern und Bindestrich.</small>
    <label for="g-azure">Azure-Verbindung</label>
    <select class="field" id="g-azure" name="azure"><option value="">– keine –</option><?php foreach ($items as $a): ?><option value="<?= (int) $a['id'] ?>"<?= ($ge ? (int) $ge['azure_id'] === (int) $a['id'] : (int) $a['id'] === (int) $sel) ? ' selected' : '' ?>><?= V::e($a['name']) ?></option><?php endforeach; ?></select>
    <label for="g-queue">Queue</label>
    <input class="field" id="g-queue" name="queue" maxlength="63" pattern="[a-z0-9][a-z0-9\-]{1,61}[a-z0-9]" aria-describedby="g-queue-h" value="<?= V::e((string) ($ge['queue_name'] ?? '')) ?>">
    <small id="g-queue-h" class="meta">3 bis 63 Kleinbuchstaben, Ziffern und Bindestriche, muss in Azure existieren.</small>
    <label for="g-desc">Beschreibung (optional)</label>
    <input class="field" id="g-desc" name="description" maxlength="200" value="<?= V::e((string) ($ge['description'] ?? '')) ?>">
    <p><button class="btn btn-primary" type="submit"><?= $ge ? 'Änderungen speichern' : 'Gruppe anlegen' ?></button>
    <?php if ($ge): ?><a class="btn" href="/admin/azure<?= $sel > 0 ? '?id=' . (int) $sel : '' ?>">Abbrechen</a><?php endif; ?></p>
  </fieldset>
</form>
</section>
