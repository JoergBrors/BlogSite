// Panel „Token-Größe“ der Komponentendetailseite (letzter Wert, Maximum, Wachstum, Limit-Warnung) gegen den Dev-Server, synthetische Daten.
import { execFileSync } from 'node:child_process';
let failed = 0;
const ok = (c, m) => { console.log((c ? 'PASS ' : 'FAIL ') + m); if (!c) failed++; };
const php = (...a) => execFileSync('powershell', ['-File', '../../tools/php.ps1', ...a], { encoding: 'utf8' }).trim();
const WS = process.env.WS || 'http://127.0.0.1:8765';
const [sid, csrf] = php('make-session.php', 'test-tok-admin', 'BlogSite.Admin').split(' ');
const req = (p, o = {}) => fetch(WS + p, { redirect: 'manual', ...o, headers: { cookie: '__Host-blogsite=' + sid, ...(o.headers ?? {}) } });
// = async () => ((await (await req('/admin/komponenten/neu?modus=experte')).text()).match(/role="alert">([^<]*)</) ?? [])[1];
//base = { csrf, key: 'tst-tok', name: 'Tokentest', kind: 'research', dname: 'Test', task: 'Prüfe', instructions: 'Fasse zusammen.', provider: 'mock', provider_profile: '', skind: 'interval', sminutes: '30', modus: 'experte', delivery: 'plain' };
try {
  php('token-seed.php', 'seed');
  let rr = await req('/admin/komponenten/tst-tok'); let h = await rr.text();
  ok(rr.status === 200 && /data-panel="token"/.test(h), 'Panel vorhanden');
  const t = (h.match(/data-panel="token"[\s\S]*?<\/section>/) ?? [''])[0];
  ok(/9\.500/.test(t) && /7\.950/.test(t), 'letzter/maximaler Wert Ein- und Ausgabe');
  ok(/\+51,6 %/.test(t) || /\+5\d,\d %/.test(t), 'Wachstum Eingabe wird als Prozent ausgewiesen: ' + (t.match(/[+-]?\d+,\d %/g) ?? []).join(' '));
  ok(/8\.000/.test(t) && /99 %/.test(t) && /role="status"/.test(t), 'Limit, Nutzung und Warnung ab 90 %');
} finally {
  php('token-seed.php', 'clean');
  php('cleanup.php');
}
console.log(failed ? `${failed} FEHLER` : 'ALLE OK');
process.exit(failed ? 1 : 0);
