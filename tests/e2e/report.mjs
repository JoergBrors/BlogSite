// Erzeugt docs/ACCEPTANCE-REPORT.md aus den JSON-Ergebnissen (security.mjs, acceptance.mjs). Aufruf: node report.mjs
import { readFileSync, writeFileSync, existsSync } from 'node:fs';
const load = (f) => (existsSync(f) ? JSON.parse(readFileSync(f, 'utf8')) : { at: null, results: [] });
const sec0 = load('out/results-security.json'), res = load('out/results-restore.json'), acc = load('out/results-acceptance.json');
const sec = { at: sec0.at, results: [...sec0.results, ...res.results] };
const accFx = load('out/results-acceptance-firefox.json'), accWk = load('out/results-acceptance-webkit.json');
const status = (r) => (r.ok === null ? 'Info' : r.ok ? 'bestanden' : 'FEHLGESCHLAGEN');
const group = (rs) => { const g = {}; for (const r of rs) (g[r.id] ??= []).push(r); return g; };
const sum = (rs) => `${rs.filter((r) => r.ok === true).length}/${rs.filter((r) => r.ok !== null).length}`;

const SEC = {
  'SEC-T01': ['automatisiert', 'security.mjs'], 'SEC-T02': ['automatisiert', 'security.mjs'], 'SEC-T03': ['automatisiert', 'security.mjs (Rollen, fremde IDs)'],
  'SEC-T04': ['automatisiert (Tabellen-Scan statt mysqldump)', 'security.mjs, leak-scan.php'], 'SEC-T05': ['automatisiert (Dateiscan; Anhänge sind Teil des Chiffrats)', 'security.mjs, leak-scan.php'],
  'SEC-T06': ['automatisiert (Dateiscan)', 'security.mjs'], 'SEC-T07': ['automatisiert', 'security.mjs, agent-contract.mjs'], 'SEC-T08': ['automatisiert', 'security.mjs, agent-contract.mjs'],
  'SEC-T09': ['automatisiert', 'restore.mjs (Entschlüsselung nach Restore nur mit Offline-Schlüsseldatei + Passphrase)'], 'SEC-T10': ['automatisiert', 'acceptance.mjs'],
  'SEC-T11': ['automatisiert', 'security.mjs (XSS, SQL, CSRF, Upload, Methoden, Pfade)'], 'SEC-T12': ['Unit + Vertragstest', 'AgentsTest, agent-contract.mjs'],
  'SEC-T13': ['Unit-Test', 'PublishingTest (Hash, Medien, Rückzug)'], 'SEC-T14': ['automatisiert (Logs, Temp, Backup-Datei)', 'security.mjs, restore.mjs'], 'SEC-T15': ['Unit-Test', 'OidcClientTest (Tenant, Nonce, Signatur); echte Entra-Prüfung offen'],
  'SEC-T16': ['Unit-Test', 'PublishingTest::testOlderPublicVersionCanBeRestoredWithoutNewApproval'], 'SEC-T17': ['automatisiert', 'security.mjs, AgentsTest'],
  'SEC-T18': ['automatisiert', 'tools/secret-scan.py, tools/audit-composer.py, npm audit'], 'SEC-T19': ['automatisiert', 'security.mjs'],
  'SEC-T20': ['automatisiert', 'author.mjs (keine externen Anfragen, connect-src none)'], 'SEC-T21': ['teilweise', 'Ablauf getestet; Rollenwiderruf wirkt erst nach der absoluten Sitzungsfrist (dokumentiert)'],
  'SEC-T22': ['teilweise', 'restore.mjs: Backup/Restore in leere Tabellen mit Prüfsumme, Vergleich, Agentensperre; ECHTER Hostwechsel (zweite DB/Server) bleibt manuell offen'],
};
const ADR = {
  'ADR-001': 'Designreview gegen Apple HIG: manuell (Design-Review), kein automatischer Nachweis',
  'ADR-002': 'Kontrast + Glas-Regeln automatisiert; Sichtprüfung bei reduzierter Transparenz manuell',
  'ADR-003': 'Spalten/Lesebreite automatisiert; Artikelwechsel ohne Scrollen: smoke.mjs',
  'ADR-004': 'Klickpfade: smoke.mjs (1 Klick Artikelwechsel/Suche); praktische Mausweg-Prüfung manuell',
  'ADR-005': 'Hauptpfade per Tastatur automatisiert; Browser-Tastaturkürzel manuell',
  'ADR-006': 'Tab-Bar/Home: automatisiert + smoke.mjs; echte Touch-Geräte manuell',
  'ADR-007': 'Sheet: smoke.mjs (Touch-Emulation); echte Geräte manuell',
  'ADR-008': 'Breakpoints automatisiert (Chromium); Firefox/Safari manuell',
  'ADR-009': 'Suche: smoke.mjs', 'ADR-010': 'Home/Zurück/Reload: smoke.mjs',
  'ADR-011': 'Typografie automatisiert; lange Artikel/Zoom manuell nachsehen',
  'ADR-012': 'Token-Lint + reduzierte Bewegung automatisiert', 'ADR-013': 'Systemschema automatisiert; manuelle Auswahl + Reload: smoke.mjs',
  'ADR-014': 'axe (WCAG 2.2 AA), Tastatur, Reflow, Zielgröße automatisiert; Screenreader (VoiceOver/NVDA) manuell OFFEN',
  'ADR-015': 'Labormessung automatisiert; Felddaten (75. Perzentil) offen (kein Livebetrieb)',
  'ADR-016': 'Cache Storage/Offline automatisiert; iOS/Android-PWA manuell',
};
let md = `# Abnahmebericht (automatisierter Teil)\n\nErzeugt von \`tests/e2e/report.mjs\` aus den Ergebnissen der Abnahmeskripte. **Dies ist kein Freigabenachweis:** manuelle Prüfungen (Screenreader, Safari/Firefox, echte Geräte, Designreview, Felddaten, Restore) stehen unten als offen. Keine Freigabe, solange MUSS-Kriterien offen sind.\n\n`;
md += `- Umgebung: lokaler Dev-Server (PHP ${'8.5'}, MariaDB 12.3), Chromium (Microsoft Edge), synthetische Testdaten, simulierte Sitzungen (kein Entra)\n- Sicherheitsläufe: ${sec.at ?? 'nicht gelaufen'}\n- Design-Läufe: ${acc.at ?? 'nicht gelaufen'}\n- Zusätzlich (separat, siehe unten): PHPUnit, Autoren-App-Tests, Runner-Tests, smoke.mjs, author.mjs, agent-contract.mjs, Token-Lint\n\n`;
md += `## Sicherheit (ADR-SEC-001, SEC-T01…T22)\n\n| ID | Stand | Nachweis | Läufe |\n|---|---|---|---|\n`;
const sg = group([...sec.results, ...acc.results]);
for (const [id, [st, how]] of Object.entries(SEC)) md += `| ${id} | ${st} | ${how} | ${sg[id] ? sum(sg[id]) : '–'} |\n`;
md += `\n### Einzelergebnisse Sicherheit\n\n| ID | Ergebnis | Prüfung |\n|---|---|---|\n` + sec.results.map((r) => `| ${r.id} | ${status(r)} | ${r.msg.replace(/\|/g, '/')} |\n`).join('');
md += `\n## Design (DESIGN-ACCEPTANCE, ADR-001…016)\n\n| ADR | Automatisiert | Hinweis |\n|---|---|---|\n`;
const ag = group(acc.results);
for (const [id, note] of Object.entries(ADR)) md += `| ${id} | ${ag[id] ? sum(ag[id]) : 'smoke.mjs / –'} | ${note} |\n`;
md += `\n### Einzelergebnisse Design\n\n| ID | Ergebnis | Prüfung |\n|---|---|---|\n` + acc.results.map((r) => `| ${r.id} | ${status(r)} | ${r.msg.replace(/\|/g, '/')} |\n`).join('');
md += `\n## Browsermatrix (automatisiert, Desktop-Engines)\n\n| Engine | Läufe | Stand | Grenzen des Werkzeugs |\n|---|---|---|---|\n`;
for (const [name, a, note] of [['Chromium (Edge)', acc, 'volle Abdeckung inkl. CPU-/Netz-Drosselung'], ['Firefox 162.0 (Playwright)', accFx, 'Offline über eigenen Testserver (smoke.mjs; setOffline erreicht den Service Worker nicht); keine Drosselung; kein Layout-Shift-Timing'], ['WebKit 27.2 (Playwright, Windows)', accWk, 'Tab-Reihenfolge nicht automatisierbar (Safari: Option+Tab); keine Drosselung; kein echtes Safari/iOS']]) md += `| ${name} | ${a.at ? sum(a.results) : 'nicht gelaufen'} | ${a.at ? (a.results.some((r) => r.ok === false) ? 'FEHLER' : 'bestanden') : '–'} | ${note} |\n`;
md += `\nZusätzlich: smoke.mjs (Suche, Navigation, Sheet, Theme, Service Worker) läuft in allen drei Engines (\`BROWSER=edge|firefox|webkit\`). **Gefunden:** Playwright-WebKit stürzte bei 390 px Breite in \`document.startViewTransition\` ab; die Seitenüberblendung ist deshalb in Safari-Browsern abgeschaltet, bis sie in echtem Safari geprüft ist.\n`;
md += `\n## Offen (manuell oder nur mit Freigabe)\n\n- Screenreader (VoiceOver, NVDA, TalkBack) und manuelle Tastaturdurchgänge (ADR-014, MUSS)\n- Safari, Firefox, iOS-Safari/PWA, Android Chrome (Testmatrix; lokal ist nur Chromium/Edge installiert)\n- Designreview gegen Apple HIG (ADR-001) und Sichtprüfung reduzierter Transparenz\n- Core Web Vitals als Felddaten (75. Perzentil) – erst im Livebetrieb möglich\n- Echte Entra-Anmeldung, Maschinenidentität, MFA (nur mit Tenant und ausdrücklicher Freigabe)\n- Restore auf einem anderen Host/einer zweiten Datenbank (SEC-T22; lokal nur in Präfix-Tabellen geübt, siehe docs/BACKUP-RESTORE.md)\n- STRATO-Tarifprüfung (PHP-/MariaDB-Version, Limits, Cron, ausgehendes HTTPS)\n- Kein Live-Deployment ohne ausdrückliche Freigabe\n`;
writeFileSync('../../docs/ACCEPTANCE-REPORT.md', md);
console.log('docs/ACCEPTANCE-REPORT.md geschrieben');
