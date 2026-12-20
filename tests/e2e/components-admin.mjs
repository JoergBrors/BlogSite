// Komponenten, Provider und Runtime-Zuweisung im Admin (ADR-PLATFORM-002/004/005/008/010) gegen den Dev-Server, synthetische Sitzungen.
import { execFileSync } from 'node:child_process';
let failed = 0;
const ok = (c, m) => { console.log((c ? 'PASS ' : 'FAIL ') + m); if (!c) failed++; };
const php = (...a) => execFileSync('powershell', ['-File', '../../tools/php.ps1', ...a], { encoding: 'utf8' }).trim();
const WS = process.env.WS || 'http://127.0.0.1:8765';
const mk = (oid, roles) => { const [sid, csrf] = php('make-session.php', oid, roles).split(' '); return { sid, csrf }; };
const admin = mk('test-cp-admin', 'BlogSite.Admin'), editor = mk('test-cp-editor', 'BlogSite.Editor');
const req = (p, s, o = {}) => fetch(WS + p, { redirect: 'manual', ...o, headers: { cookie: 'blogsite_dev=' + s.sid, ...(o.headers ?? {}) } });
const post = (p, s, body) => req(p, s, { method: 'POST', headers: { 'content-type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams(body).toString() });
const flash = async (s, p) => { const h = await (await req(p, s)).text(); return (h.match(/<p class="notice" role="(?:status|alert)">([^<]*)</) ?? [])[1] ?? ''; };

for (const p of ['/admin/komponenten', '/admin/provider']) {
  ok((await fetch(WS + p, { redirect: 'manual' })).status === 302, `${p}: ohne Anmeldung → Login`);
  ok((await req(p, editor)).status === 403, `${p}: Redakteur 403`);
}
const list = await req('/admin/komponenten', admin);
const lh = await list.text();
ok(list.status === 200 && /<h1>Komponenten<\/h1>/.test(lh) && /no-store/.test(list.headers.get('cache-control') ?? '') && />Runtimes</.test(lh) && />KI-Provider</.test(lh), 'Komponenten-Seite mit neuer Navigation');
ok(!/value="openai"[^>]*>OpenAI Agent/.test(await (await req('/admin/verbindungen', admin)).text()), 'Verbindung anlegen bietet keine KI-Anbieter-Typen mehr');

// Verbindungstypen
const vh = await (await req('/admin/verbindungen', admin)).text();
ok(/value="docker"/.test(vh) && /value="author_app"/.test(vh) && !/value="research"/.test(vh) && !/value="crawler"/.test(vh), 'Typenliste: Runtime, Author App, eigenständig');
await post('/admin/verbindungen', admin, { csrf: admin.csrf, name: 'test-cp-old', type: 'openai' });
ok(/role="alert"/.test(await (await req('/admin/verbindungen', admin)).text()), 'Server lehnt alten Anbietertyp ab');

// Provider: nur Referenz
ok((await post('/admin/provider', admin, { name: 'tst-prov', provider: 'openai' })).status === 403, 'Provider ohne CSRF → 403');
await post('/admin/provider', admin, { csrf: admin.csrf, name: 'tst-prov', provider: 'openai', model: 'gpt-x', endpoints: 'https://api.example.com/v1', secret_ref: 'sk-live-abcdef0123456789' });
ok(/role="alert"/.test(await (await req('/admin/provider', admin)).text()), 'Schlüssel als Referenz wird abgelehnt');
await post('/admin/provider', admin, { csrf: admin.csrf, name: 'tst-prov', provider: 'openai', model: 'gpt-x', endpoints: 'https://api.example.com/v1', secret_ref: 'openai_main', max_cost: '1.5' });
const ph = await (await req('/admin/provider', admin)).text();
ok(/tst-prov/.test(ph) && /openai_main/.test(ph), 'Providerprofil gespeichert');

// Komponente ohne JSON anlegen
const base = { csrf: admin.csrf, key: 'tst-comp', name: 'Testkomponente', kind: 'research', dname: 'Test', task: 'Prüfe', instructions: 'Fasse zusammen.', provider: 'mock', provider_profile: '', skind: 'interval', sminutes: '30' };
ok((await post('/admin/komponenten', admin, { ...base, csrf: 'x' })).status === 403, 'Anlegen ohne CSRF → 403');
await post('/admin/komponenten', admin, { ...base, skind: 'interval', sminutes: '1' });
ok(/role="alert"/.test(await (await req('/admin/komponenten', admin)).text()), 'Intervall unter 5 Minuten wird abgelehnt');
const c = await post('/admin/komponenten', admin, base);
ok(c.status === 302 && c.headers.get('location') === '/admin/komponenten/tst-comp', 'Anlegen → Detailseite');
const dh = await (await req('/admin/komponenten/tst-comp', admin)).text();
ok(/Komponente: Testkomponente/.test(dh) && /Nicht zugewiesen/.test(dh) && /Versionen/.test(dh), 'Detailseite: nicht zugewiesen, Versionen');
ok((await req('/admin/komponenten/tst-comp', editor)).status === 403 && (await req('/admin/komponenten/gibt-es-nicht', admin)).status === 404, 'Detail: Rollen und 404');
await post('/admin/komponenten/tst-comp/speichern', admin, { ...base, task: 'Neue Aufgabe' });
ok(/Neue Aufgabe/.test(await (await req('/admin/komponenten/tst-comp', admin)).text()) && />2 \(aktuell\)</.test(await (await req('/admin/komponenten/tst-comp', admin)).text()), 'Änderung erzeugt Version 2');
await post('/admin/komponenten/tst-comp/speichern', admin, { ...base, task: 'x', provider: 'evil' });
ok(/role="alert"/.test(await (await req('/admin/komponenten/tst-comp', admin)).text()), 'Ungültiger Anbieter abgelehnt');
ok(/mit der Zuweisung|nicht zugewiesen/i.test(await (await req('/admin/komponenten', admin)).text()), 'Liste zeigt „nicht zugewiesen“');
// Umwandlungsassistent für eine frühere Anbieterverbindung
const [rt, old] = php('legacy-seed.php').split(' ');
const odh = await (await req('/admin/verbindungen/' + old, admin)).text();
ok(/In Komponente umwandeln/.test(odh), 'Altverbindung bietet die Umwandlung an');
ok(!/In Komponente umwandeln/.test(await (await req('/admin/verbindungen/' + rt, admin)).text()), 'Runtime bietet sie nicht an');
await post(`/admin/verbindungen/${old}/umwandeln`, admin, { csrf: admin.csrf, target: rt });
ok(/role="alert"/.test(await (await req('/admin/verbindungen/' + old, admin)).text()), 'ohne Bestätigung wird nichts umgewandelt');
const cv = await post(`/admin/verbindungen/${old}/umwandeln`, admin, { csrf: admin.csrf, target: rt, confirm: '1' });
const loc = cv.headers.get('location') ?? '';
ok(cv.status === 302 && /^\/admin\/komponenten\/test-cp-testme/.test(loc), 'Umwandlung → neue Komponente');
const ch = await (await req(loc, admin)).text();
ok(/test-cp-runtime/.test(ch) && />Aktivieren</.test(ch), 'Komponente ist der Runtime zugewiesen und noch deaktiviert');
ok(/widerrufen/.test(await (await req('/admin/verbindungen/' + old, admin)).text()), 'alte Verbindung ist widerrufen');
const rh = await (await req('/admin/verbindungen/' + rt, admin)).text();
ok(/Komponenten und Konfiguration/.test(rh) && /test-cp-testme/.test(rh), 'Runtime-Detail listet die Komponente');
await post('/admin/agenten/befehl', admin, { csrf: admin.csrf, connection: rt, kind: 'publish_definition', agent_key: 'tst-x' });
ok(/Befehl hinterlegt/.test(await flash(admin, '/admin/agenten')), 'Befehl „Definition anfordern“ wird angenommen');
// Rollen der Control Plane (ADR-PLATFORM-007)
const viewer = mk('test-cp-viewer', 'BlogSite.Viewer'), oper = mk('test-cp-oper', 'BlogSite.WorkloadOperator'), radm = mk('test-cp-radm', 'BlogSite.RuntimeAdmin'), wadm = mk('test-cp-wadm', 'BlogSite.WorkloadAdmin');
ok((await req('/admin/komponenten', viewer)).status === 200 && (await req('/admin/verbindungen', viewer)).status === 200, 'Viewer darf lesen');
ok((await post('/admin/komponenten', viewer, { ...base, csrf: viewer.csrf, key: 'tst-v' })).status === 403 && (await post('/admin/verbindungen', viewer, { csrf: viewer.csrf, name: 'test-cp-v', type: 'docker' })).status === 403, 'Viewer darf nichts ändern');
ok((await post('/admin/komponenten/tst-comp/speichern', oper, { ...base, csrf: oper.csrf })).status === 403, 'Operator darf nicht konfigurieren');
ok((await post('/admin/komponenten/tst-comp/aktiv', oper, { csrf: oper.csrf, on: '1' })).status === 302, 'Operator darf aktivieren/pausieren');
ok((await post('/admin/agenten/befehl', oper, { csrf: oper.csrf, connection: rt, kind: 'refresh_status' })).status === 302, 'Operator darf Befehle senden');
ok((await post('/admin/agenten/mcp', oper, { csrf: oper.csrf, name: 'test-x', url: 'https://x.example' })).status === 403, 'Operator darf keine MCP-Server freigeben');
ok((await post('/admin/komponenten/tst-comp/speichern', wadm, { ...base, csrf: wadm.csrf, task: 'WA' })).status === 302 && (await post('/admin/verbindungen/' + rt + '/aktiv', wadm, { csrf: wadm.csrf, on: '1' })).status === 403, 'WorkloadAdmin konfiguriert, verwaltet aber keine Runtimes');
ok((await post('/admin/verbindungen/' + rt + '/aktiv', radm, { csrf: radm.csrf, on: '1' })).status === 302 && (await post('/admin/komponenten', radm, { ...base, csrf: radm.csrf, key: 'tst-r' })).status === 403, 'RuntimeAdmin verwaltet Runtimes, aber keine Komponenten');
ok((await req('/admin/system', viewer)).status === 403 && (await req('/admin', viewer)).status === 200 && (await req('/workspace/entwuerfe', viewer)).status !== 200, 'Control-Rollen haben weder Plattform-Admin noch redaktionelle Rechte');
// Zugriff auf die lokale Oberfläche
await post(`/admin/verbindungen/${rt}/benutzer`, radm, { csrf: radm.csrf, oid: 'test-cp-person', role: 'operator' });
ok(/test-cp-person/.test(await (await req('/admin/verbindungen/' + rt, radm)).text()), 'Runtime-Zugriff erteilt');
await post(`/admin/verbindungen/${rt}/benutzer`, radm, { csrf: radm.csrf, oid: 'test-cp-person', role: 'root' });
ok(/role="alert"/.test(await (await req('/admin/verbindungen/' + rt, radm)).text()), 'ungültige Rolle abgelehnt');
await post(`/admin/verbindungen/${rt}/benutzer-entfernen`, radm, { csrf: radm.csrf, oid: 'test-cp-person' });
ok(!/test-cp-person/.test(await (await req('/admin/verbindungen/' + rt, radm)).text()), 'Runtime-Zugriff entzogen');
// U5: Assistent, Empfängerverwaltung, Reiter
const nh = await req('/admin/komponenten/neu', admin);
const nt = await nh.text();
ok(nh.status === 200 && /data-panel="zeitplan"/.test(nt) && /name="sday\[\]"/.test(nt), 'Assistent: Schritte und Zeitplaneditor');
ok((await req('/admin/komponenten/neu', editor)).status === 403, 'Assistent: Redakteur 403');
ok(/data-panel="uebersicht"/.test(await (await req('/admin/komponenten/tst-comp', admin)).text()), 'Detail mit Reitern');
const rk = 'age1' + 'q'.repeat(58);
ok((await req('/admin/empfaenger', editor)).status === 403, 'Empfänger: Redakteur 403');
await post('/admin/empfaenger', admin, { csrf: admin.csrf, name: 'tst-empf', public_key: 'AGE-SECRET-KEY-1ABC' });
ok(/role="alert"/.test(await (await req('/admin/empfaenger', admin)).text()), 'Privater Schlüssel abgelehnt');
await post('/admin/empfaenger', admin, { csrf: admin.csrf, name: 'tst-empf', public_key: rk });
ok(/tst-empf/.test(await (await req('/admin/empfaenger', admin)).text()), 'Empfänger angelegt');
ok((await post('/admin/komponenten/tst-comp/ausfuehren', admin, { csrf: admin.csrf })).status === 302, 'Jetzt ausführen ohne Zuweisung wird abgefangen');
// Verlauf, Kosten, Duplizieren, Archivieren
const dd = await (await req('/admin/komponenten/tst-comp', admin)).text();
ok(/data-panel="historie"/.test(dd) && /data-panel="kosten"/.test(dd) && /Gemessen/.test(dd), 'Detail: Reiter Laufhistorie und Kosten');
ok((await post('/admin/komponenten/tst-comp/duplizieren', admin, { csrf: 'x', new_key: 'tst-copy' })).status === 403, 'Duplizieren ohne CSRF → 403');
await post('/admin/komponenten/tst-comp/duplizieren', admin, { csrf: admin.csrf, new_key: 'tst-copy' });
ok(/Kopie von/.test(await (await req('/admin/komponenten/tst-copy', admin)).text()), 'Duplizieren legt eine Kopie an');
await post('/admin/komponenten/tst-copy/archivieren', admin, { csrf: admin.csrf });
ok(!/tst-copy/.test(await (await req('/admin/komponenten', admin)).text()) && /tst-copy/.test(await (await req('/admin/komponenten?archiv=1', admin)).text()), 'Archivieren blendet aus der Liste aus');
await post('/admin/komponenten/tst-copy/wiederherstellen', admin, { csrf: admin.csrf });
ok(/tst-copy/.test(await (await req('/admin/komponenten', admin)).text()), 'Wiederherstellen');
ok((await req('/admin/monitoring?komponente=tst-comp&provider=mock', admin)).status === 200 && (await req('/admin/monitoring?komponente=%3Cx%3E', admin)).status === 200, 'Monitoring-Filter nach Komponente und Provider');
php('cleanup.php');
console.log(failed ? `\n${failed} FEHLER` : '\nalle bestanden');
process.exit(failed ? 1 : 0);
