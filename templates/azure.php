<?php
use BlogSite\View as V;

/** Dialoge als Überlagerung (ADR-UX-006): Kopf mit Schließen-Schaltfläche; ohne JavaScript öffnet der Anker (:target), Schließen = href="#". */
$dlgHead = static function (string $id, string $title): string {
    return '<div class="overlay-head"><h2 id="' . $id . '-t">' . V::e($title) . '</h2><a class="icon-btn" href="#" data-dialog-close aria-label="Dialog schließen: ' . V::e($title) . '">' . V::icon('close') . '</a></div>';
};
$connDialog = static function (string $id, string $title, ?array $row) use ($csrf, $dlgHead): void { ?>
<dialog id="<?= $id ?>" class="overlay overlay-dialog" aria-labelledby="<?= $id ?>-t">
  <form method="post" action="/admin/azure/verbindung" autocomplete="off">
    <?= $dlgHead($id, $title) ?>
    <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
    <div class="dlg-body">
      <p class="dlg-lead">Pflichtfelder sind mit „Pflicht“ gekennzeichnet. Alle Angaben sind Bezeichner, keine Geheimnisse.</p>
      <div class="fld"><label for="<?= $id ?>-name">Name (Pflicht)</label>
        <input class="field" id="<?= $id ?>-name" name="name" maxlength="40" required pattern="[a-z0-9][a-z0-9\-]{1,39}" aria-describedby="<?= $id ?>-name-h" value="<?= V::e((string) ($row['name'] ?? '')) ?>"<?= $row ? ' readonly' : '' ?>>
        <small id="<?= $id ?>-name-h" class="hint"><?= $row ? 'Der Name bleibt beim Ändern gleich.' : 'Kleinbuchstaben, Ziffern und Bindestrich, 2 bis 40 Zeichen.' ?></small></div>
      <div class="fld"><label for="<?= $id ?>-tenant">Mandanten-ID, Tenant (Pflicht)</label>
        <input class="field" id="<?= $id ?>-tenant" name="tenant" required pattern="[0-9a-fA-F\-]{36}" aria-describedby="<?= $id ?>-tenant-h" value="<?= V::e((string) ($row['tenant_id'] ?? '')) ?>">
        <small id="<?= $id ?>-tenant-h" class="hint">GUID, z. B. aus Entra ID → Übersicht → Verzeichnis-ID.</small></div>
      <div class="fld"><label for="<?= $id ?>-account">Speicherkonto (Pflicht)</label>
        <input class="field" id="<?= $id ?>-account" name="account" required pattern="[a-z0-9]{3,24}" aria-describedby="<?= $id ?>-account-h" value="<?= V::e((string) ($row['storage_account'] ?? '')) ?>">
        <small id="<?= $id ?>-account-h" class="hint">3 bis 24 Kleinbuchstaben und Ziffern.</small></div>
      <div class="fld"><label for="<?= $id ?>-client">Client-ID der BlogSite-Sender-App (empfohlen)</label>
        <input class="field" id="<?= $id ?>-client" name="client" pattern="[0-9a-fA-F\-]{36}" aria-describedby="<?= $id ?>-client-h" value="<?= V::e((string) ($row['sender_client_id'] ?? '')) ?>">
        <small id="<?= $id ?>-client-h" class="hint">GUID der App-Registrierung, die Nachrichten sendet. Ohne sie sind Test und Senden nicht möglich.</small></div>
      <div class="fld"><label for="<?= $id ?>-sub">Abonnement-ID (optional)</label>
        <input class="field" id="<?= $id ?>-sub" name="subscription" pattern="[0-9a-fA-F\-]{36}" aria-describedby="<?= $id ?>-sub-h" value="<?= V::e((string) ($row['subscription_id'] ?? '')) ?>">
        <small id="<?= $id ?>-sub-h" class="hint">Nur für die generierten Azure-Befehle.</small></div>
      <div class="fld"><label for="<?= $id ?>-rg">Ressourcengruppe (optional)</label>
        <input class="field" id="<?= $id ?>-rg" name="rg" maxlength="90" aria-describedby="<?= $id ?>-rg-h" value="<?= V::e((string) ($row['resource_group'] ?? '')) ?>">
        <small id="<?= $id ?>-rg-h" class="hint">Nur für die generierten Azure-Befehle.</small></div>
    </div>
    <div class="dlg-foot">
      <a class="btn" href="#" data-dialog-close>Abbrechen</a>
      <button class="btn" type="submit" name="then" value="test">Speichern und testen</button>
      <button class="btn btn-primary" type="submit"><?= $row ? 'Änderungen speichern' : 'Verbindung anlegen' ?></button>
    </div>
  </form>
</dialog>
<?php };
$groupDialog = static function (string $id, string $title, ?array $row, array $items, int $sel) use ($csrf, $dlgHead): void { ?>
<dialog id="<?= $id ?>" class="overlay overlay-dialog" aria-labelledby="<?= $id ?>-t">
  <form method="post" action="/admin/azure/gruppe" autocomplete="off">
    <?= $dlgHead($id, $title) ?>
    <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
    <div class="dlg-body">
      <div class="fld"><label for="<?= $id ?>-name">Name (Pflicht)</label>
        <input class="field" id="<?= $id ?>-name" name="name" maxlength="40" required pattern="[a-z0-9][a-z0-9\-]{1,39}" aria-describedby="<?= $id ?>-name-h" value="<?= V::e((string) ($row['name'] ?? '')) ?>"<?= $row ? ' readonly' : '' ?>>
        <small id="<?= $id ?>-name-h" class="hint">Kleinbuchstaben, Ziffern und Bindestrich.</small></div>
      <div class="fld"><label for="<?= $id ?>-azure">Azure-Verbindung</label>
        <select class="field" id="<?= $id ?>-azure" name="azure"><option value="">– keine –</option><?php foreach ($items as $a): ?><option value="<?= (int) $a['id'] ?>"<?= ($row ? (int) $row['azure_id'] === (int) $a['id'] : (int) $a['id'] === $sel) ? ' selected' : '' ?>><?= V::e($a['name']) ?></option><?php endforeach; ?></select></div>
      <div class="fld"><label for="<?= $id ?>-queue">Queue</label>
        <input class="field" id="<?= $id ?>-queue" name="queue" maxlength="63" pattern="[a-z0-9][a-z0-9\-]{1,61}[a-z0-9]" aria-describedby="<?= $id ?>-queue-h" value="<?= V::e((string) ($row['queue_name'] ?? '')) ?>">
        <small id="<?= $id ?>-queue-h" class="hint">3 bis 63 Kleinbuchstaben, Ziffern und Bindestriche. Die Queue muss in Azure existieren.</small></div>
      <div class="fld"><label for="<?= $id ?>-desc">Beschreibung (optional)</label>
        <input class="field" id="<?= $id ?>-desc" name="description" maxlength="200" value="<?= V::e((string) ($row['description'] ?? '')) ?>"></div>
    </div>
    <div class="dlg-foot"><a class="btn" href="#" data-dialog-close>Abbrechen</a><button class="btn btn-primary" type="submit"><?= $row ? 'Änderungen speichern' : 'Gruppe anlegen' ?></button></div>
  </form>
</dialog>
<?php };
/** Bestätigungsdialog für Löschen/Widerrufen: nennt, was passiert und was unverändert bleibt. */
$confirmDialog = static function (string $id, string $title, string $action, array $hidden, string $text, string $button) use ($csrf, $dlgHead): void { ?>
<dialog id="<?= $id ?>" class="overlay overlay-dialog" aria-labelledby="<?= $id ?>-t">
  <form method="post" action="<?= V::e($action) ?>">
    <?= $dlgHead($id, $title) ?>
    <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><?php foreach ($hidden as $k => $v): ?><input type="hidden" name="<?= V::e($k) ?>" value="<?= V::e((string) $v) ?>"><?php endforeach; ?>
    <div class="dlg-body"><p><?= $text ?></p></div>
    <div class="dlg-foot"><a class="btn" href="#" data-dialog-close>Abbrechen</a><button class="btn btn-primary" type="submit"><?= V::e($button) ?></button></div>
  </form>
</dialog>
<?php };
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
<h2 id="verbindungen">1. Azure-Verbindung</h2>
<p class="action-bar"><a class="btn btn-primary" href="#dlg-conn-new" data-dialog-open="dlg-conn-new">Neue Verbindung …</a> <a class="btn" href="#dlg-grp-new" data-dialog-open="dlg-grp-new">Neue Verbindungs-Gruppe …</a></p>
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
    <td><?= $tOk === null ? '<span class="meta">noch nicht getestet</span>' : ($tOk ? '<span class="mc-status ok"><span aria-hidden="true">✓</span> bestanden</span>' : '<span class="mc-status bad"><span aria-hidden="true">✕</span> nicht bestanden</span>') . '<br><span class="meta">' . V::e((string) $a['last_test_at']) . ' UTC</span>' . ($tOk === false ? '<br><span class="meta">Grund: ' . V::e((string) (array_values(array_filter($t, static fn($x) => $x['ok'] === false))[0]['detail'] ?? '')) . '</span>' : '') ?></td>
    <td>
      <a class="btn" href="/admin/azure?id=<?= (int) $a['id'] ?>#status" aria-label="Status und Einrichtung von <?= V::e($a['name']) ?> öffnen">Öffnen</a>
      <a class="btn" href="#dlg-conn-<?= (int) $a['id'] ?>" data-dialog-open="dlg-conn-<?= (int) $a['id'] ?>" aria-label="Verbindung <?= V::e($a['name']) ?> bearbeiten">Bearbeiten</a>
      <form method="post" action="/admin/azure/test" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="azure" value="<?= (int) $a['id'] ?>"><button class="btn" type="submit" aria-label="Verbindung <?= V::e($a['name']) ?> testen">Testen</button></form>
      <a class="btn" href="#dlg-del-conn-<?= (int) $a['id'] ?>" data-dialog-open="dlg-del-conn-<?= (int) $a['id'] ?>" aria-label="Verbindung <?= V::e($a['name']) ?> löschen">Löschen …</a>
    </td></tr>
<?php endforeach; ?>
  </tbody></table></div>
<?php endif; ?>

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
<section aria-labelledby="anleitung">
<h2 id="anleitung">2. Einrichtung in Azure (Checkliste und Befehle)</h2>
<?php if (!$steps): ?><p class="meta">Lege unten eine Verarbeitungsgruppe mit Queue für diese Verbindung an, dann erscheinen die Befehle.</p><?php else: ?>
<details class="help"><summary>Hilfe: Checkliste und Azure-CLI-Befehle anzeigen</summary><div class="help-body">
<ol><?php foreach ($steps as $s): ?><li><strong><?= V::e($s['title']) ?></strong> – <?= V::e($s['why']) ?><pre tabindex="0"><code><?= V::e($s['cli']) ?></code></pre></li><?php endforeach; ?></ol>
<p class="meta">Platzhalter in spitzen Klammern ersetzt du selbst. BlogSite führt diese Befehle nie aus.</p>
</div></details>
<?php endif; ?>
</section>
<?php endif; ?>

<section aria-labelledby="gruppen">
<h2 id="gruppen">3. Verarbeitungsgruppen und Queue</h2>
<details class="help"><summary>Hilfe: Gruppen und Queues</summary><div class="help-body"><p class="meta">Eine Gruppe verbindet Runtimes mit einer Queue. Eine neue Queue legst du nur bei einer anderen Sicherheitsgrenze an.</p></div></details>
<?php if (!$groups): ?><p class="meta">Noch keine Gruppe.</p><?php else: ?>
<div class="table-scroll"><table class="checks">
  <caption class="sr-only">Verarbeitungsgruppen</caption>
  <thead><tr><th scope="col">Gruppe</th><th scope="col">Queue und Verbindung</th><th scope="col">Runtimes</th><th scope="col">Aktionen</th></tr></thead><tbody>
<?php foreach ($groups as $g): ?><tr>
  <th scope="row"><?= V::e($g['name']) ?><?= $g['description'] ? '<br><span class="meta">' . V::e((string) $g['description']) . '</span>' : '' ?></th>
  <td><?= $g['queue_name'] ? '<code>' . V::e($g['queue_name']) . '</code> @ ' . V::e((string) $g['azure']) : '<span class="meta">keine Queue</span>' ?></td>
  <td><?= V::e((string) $g['runtimes']) ?: '<span class="meta">keine</span>' ?></td>
  <td>
    <a class="btn" href="#dlg-grp-<?= (int) $g['id'] ?>" data-dialog-open="dlg-grp-<?= (int) $g['id'] ?>" aria-label="Gruppe <?= V::e($g['name']) ?> bearbeiten">Bearbeiten</a>
    <form method="post" action="/admin/azure/mitglied" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="group" value="<?= (int) $g['id'] ?>">
      <label class="sr-only" for="m-<?= (int) $g['id'] ?>">Runtime für Gruppe <?= V::e($g['name']) ?></label>
      <select class="field" id="m-<?= (int) $g['id'] ?>" name="connection"><?php foreach ($runtimes as $r): ?><option value="<?= (int) $r['id'] ?>"><?= V::e($r['name']) ?></option><?php endforeach; ?></select>
      <label class="sr-only" for="o-<?= (int) $g['id'] ?>">Aktion</label>
      <select class="field" id="o-<?= (int) $g['id'] ?>" name="on"><option value="1">aufnehmen</option><option value="0">entfernen</option></select>
      <button class="btn" type="submit" aria-label="Mitgliedschaft in Gruppe <?= V::e($g['name']) ?> ändern">Ändern</button></form>
    <a class="btn" href="#dlg-del-grp-<?= (int) $g['id'] ?>" data-dialog-open="dlg-del-grp-<?= (int) $g['id'] ?>" aria-label="Gruppe <?= V::e($g['name']) ?> löschen">Löschen …</a>
  </td></tr><?php endforeach; ?>
  </tbody></table></div>
<?php endif; ?>

</section>

<?php if ($sel > 0 && $selRow): ?>
<section aria-labelledby="runtimes">
<h2 id="runtimes">4. Runtimes: Identität und Zertifikat</h2>
<details class="help"><summary>Hilfe: Ablauf für Runtimes</summary><div class="help-body"><p class="meta">Jede Runtime braucht einen eigenen Service Principal (Client-ID). Ablauf: (a) „Zertifikat erzeugen“ – die Runtime erzeugt es lokal (oder direkt in der Agent-Oberfläche unter „Azure-Queue“), (b) „.cer herunterladen“ und in der Entra-App der Runtime hochladen, (c) Client-ID eintragen, (d) „Runtime testen“. Der private Schlüssel verlässt die Runtime nie.</p></div></details>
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
      <a class="btn" href="#dlg-rt-client-<?= $cid ?>" data-dialog-open="dlg-rt-client-<?= $cid ?>" aria-label="Client-ID der Runtime <?= V::e($r['name']) ?> eintragen oder ändern">Client-ID …</a>
      <?php if ($idn && !empty($idn['cert_der'])): ?><a class="btn" href="/admin/azure/runtime-zertifikat?connection=<?= $cid ?>" download aria-label="Öffentliches Zertifikat der Runtime <?= V::e($r['name']) ?> als .cer herunterladen">.cer herunterladen</a><?php endif; ?>
      <?php if ($idn): ?><a class="btn" href="#dlg-rt-revoke-<?= $cid ?>" data-dialog-open="dlg-rt-revoke-<?= $cid ?>" aria-label="Identität der Runtime <?= V::e($r['name']) ?> widerrufen">Widerrufen …</a><?php endif; ?>
    </td></tr>
<?php endforeach; ?>
  </tbody></table></div>
<?php endif; ?>
</section>

<section aria-labelledby="status">
<h2 id="status">5. Einrichtungsstatus: <?= V::e($selRow['name']) ?></h2>
<details class="help"><summary>Hilfe: Einrichtungsstatus</summary><div class="help-body"><p class="meta">Abgleich dessen, was BlogSite weiß. Ob Azure die Rollen tatsächlich vergeben hat, zeigt erst der Verbindungstest.</p></div></details>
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
<h2 id="test">6. Verbindungstest</h2>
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
<?php endif; ?>

<?php /* Dialoge (ADR-UX-006): alle Eingaben und Bestätigungen öffnen in einer Überlagerung */
$connDialog('dlg-conn-new', 'Neue Verbindung anlegen', null);
foreach ($items as $a) {
    $connDialog('dlg-conn-' . (int) $a['id'], 'Verbindung ändern: ' . $a['name'], $a);
    $confirmDialog('dlg-del-conn-' . (int) $a['id'], 'Verbindung löschen: ' . $a['name'], '/admin/azure/loeschen', ['azure' => (int) $a['id']],
        'Entfernt die Verbindung <strong>' . V::e($a['name']) . '</strong> samt Runtime-Identitäten aus BlogSite. Zugeordnete Gruppen bleiben ohne Verbindung bestehen. In Azure ändert sich nichts.', 'Endgültig entfernen');
}
$groupDialog('dlg-grp-new', 'Neue Verarbeitungsgruppe anlegen', null, $items, (int) $sel);
foreach ($groups as $g) {
    $groupDialog('dlg-grp-' . (int) $g['id'], 'Gruppe ändern: ' . $g['name'], $g, $items, (int) $sel);
    $confirmDialog('dlg-del-grp-' . (int) $g['id'], 'Gruppe löschen: ' . $g['name'], '/admin/azure/gruppe-loeschen', ['group' => (int) $g['id']],
        'Entfernt die Gruppe <strong>' . V::e($g['name']) . '</strong>, ihre Zuordnungen <strong>und die zugehörigen Aufträge</strong> aus BlogSite. Die Queue in Azure bleibt bestehen.', 'Endgültig entfernen');
}
if ($sel > 0 && $selRow) {
    foreach ($runtimes as $r) {
        $cid = (int) $r['id'];
        $idn = $idByConn[$cid] ?? null;
        $confirmDialogClient = 'dlg-rt-client-' . $cid; ?>
<dialog id="<?= $confirmDialogClient ?>" class="overlay overlay-dialog" aria-labelledby="<?= $confirmDialogClient ?>-t">
  <form method="post" action="/admin/azure/identitaet" autocomplete="off">
    <?= $dlgHead($confirmDialogClient, 'Client-ID der Runtime ' . $r['name']) ?>
    <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="azure" value="<?= (int) $sel ?>"><input type="hidden" name="connection" value="<?= $cid ?>">
    <div class="dlg-body">
      <div class="fld"><label for="<?= $confirmDialogClient ?>-c">Client-ID der Runtime-App (Pflicht)</label>
        <input class="field" id="<?= $confirmDialogClient ?>-c" name="client" required pattern="[0-9a-fA-F\-]{36}" aria-describedby="<?= $confirmDialogClient ?>-h" value="<?= V::e((string) ($idn['client_id'] ?? '')) ?>">
        <small id="<?= $confirmDialogClient ?>-h" class="hint">GUID der eigenen App-Registrierung dieser Runtime (nicht die des Senders).</small></div>
    </div>
    <div class="dlg-foot"><a class="btn" href="#" data-dialog-close>Abbrechen</a><button class="btn btn-primary" type="submit">Client-ID speichern</button></div>
  </form>
</dialog>
<?php
        if ($idn) {
            $confirmDialog('dlg-rt-revoke-' . $cid, 'Identität widerrufen: ' . $r['name'], '/admin/azure/identitaet', ['azure' => (int) $sel, 'connection' => $cid, 'revoke' => 1],
                'Die Runtime <strong>' . V::e($r['name']) . '</strong> verliert den Queue-Zugriff in BlogSite. In Azure entfernst du Rolle und App-Registrierung selbst.', 'Identität widerrufen');
        }
    }
} ?>
