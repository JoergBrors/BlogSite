// Erzeugt catalogs/templates/*.catalog.json (nur real geprüfte Quellen) und docs/CATALOG-SOURCES.md aus candidates.mjs + check-result.json.
import { readFileSync, writeFileSync, mkdirSync, rmSync } from 'node:fs';
import { TEMPLATES } from './candidates.mjs';

const res = JSON.parse(readFileSync(new URL('./check-result.json', import.meta.url), 'utf8'));
const dir = new URL('../../catalogs/templates/', import.meta.url);
rmSync(dir, { recursive: true, force: true }); mkdirSync(dir, { recursive: true });
const HINT = { http_404: 'Adresse existiert nicht (mehr) – Feed-Adresse beim Anbieter prüfen', rate_limited: 'Abruf wird begrenzt (HTTP 429)', blocked: 'Host/Weiterleitung nicht erlaubt', xml_invalid: 'Antwort ist kein gültiges XML', xml_unsafe: 'Antwort enthält DOCTYPE/ENTITY (abgelehnt)', too_large: 'Antwort zu groß', network: 'nicht erreichbar', schema: 'Feldzuordnung liefert nichts' };
const md = ['# Catalog-Quellen: geprüfte Quellen und Kandidaten', '', `Stand der Abrufprüfung: ${res.checkedAt.slice(0, 10)} (\`tools/catalog-templates/check-sources.mjs\`, echte GET-Abrufe mit der Parser-Engine des Agents).`,
  'Nur Quellen mit Status **ok** und mindestens einem Eintrag sind in die Templates übernommen; alle Quellen starten in BlogSite **deaktiviert**. Nutzungsbedingungen, Urheberrecht und Abruflimits der Anbieter sind vor dem Aktivieren zu prüfen. Community-Quellen liefern Hinweise und Erfahrungsberichte, keine bestätigten Fakten.', ''];
let kept = 0, dropped = 0;
for (const t of TEMPLATES) {
  const ok = [], bad = [];
  for (const s of t.sources) { const r = res.results[s.url]; (r?.code === 'ok' && r.count > 0 ? ok : bad).push([s, r]); }
  if (ok.length) {
    const def = { schemaVersion: 1, id: t.id, name: t.name, version: '1.0.0', category: t.category, visibility: 'public', description: t.description, retention_days: 90, history_days: 90,
      sources: ok.map(([s]) => ({ ...s, enabled: false, rules: s.rules ?? {} })), processing: ['fetch', 'parse', 'map', 'filter', 'normalize', 'deduplicate'].map((type) => ({ type })), policy: { reviewRequired: true, autoPublish: false } };
    writeFileSync(new URL(`${t.id}.catalog.json`, dir), JSON.stringify(def, null, 2) + '\n'); kept += ok.length;
  }
  dropped += bad.length;
  md.push(`## ${t.name} (\`${t.id}\`)`, '', '| Quelle | Typ | Status | Einträge | Neuester Eintrag |', '|---|---|---|---|---|');
  for (const [s, r] of [...ok, ...bad]) md.push(`| [${s.name}](${s.url}) | ${s.type} | ${r?.code === 'ok' && r.count > 0 ? '✔ übernommen' : (r?.code === 'ok' ? 'leer – nicht übernommen' : `✖ ${r?.code ?? 'ungeprüft'} – ${HINT[r?.code] ?? ''}`)} | ${r?.count ?? '–'} | ${r?.newest?.slice(0, 10) ?? '–'} |`);
  md.push('');
}
md.push('## Bewusst nicht enthalten', '', '- **Microsoft 365 Message Center** (Graph API, mandantenspezifisch): ausschließlich ein *privater* Catalog; Ergebnisse dürfen nie auf den Server oder in externe KI-Anfragen gelangen.',
  '- **NIST NVD**: die API liefert ohne Datumsfenster die ältesten CVE zuerst; dynamische Zeitfenster (`pubStartDate`) sind mit festen Quell-URLs nicht abbildbar.', '- **FIRST EPSS und CVE Program**: nur als Listen der *Top-100* (EPSS) bzw. des *letzten Deltas* (cvelistV5) enthalten – keine Abfrage einzelner CVEs und keine vollständige Historie; OSV bleibt außen vor (Abfrage-API).', '- **Nicht abrufbar oder ohne Feed (geprüft)**: Google Project Zero und Google Cloud Security Bulletins (Weiterleitung auf nicht erlaubten Host), OpenSSL, Apache, SAP, Apple Security Releases und Broadcom/VMware Advisories (kein öffentlicher Feed gefunden), Shadowserver, Reddit (r/netsec, r/cybersecurity), ENISA, BSI-Kurzinformationen (HTTP 404). Diese brauchen Rule-Builder-Regeln für HTML-Seiten oder eine Freigabe des Hosts.',
  '- **Reddit, Anthropic, ENISA, BSI, Proxmox, Microsoft Tech Community (Boards)**: bei der Prüfung nicht abrufbar (siehe Tabellen); Adressen müssen beim Anbieter erfragt werden.', '- **Azure Architecture Center, Microsoft Adoption, Cisco/Fortinet-Webseiten**: kein Feed – HTML-Adapter folgt.', '');
writeFileSync(new URL('../../docs/CATALOG-SOURCES.md', import.meta.url), md.join('\n'));
console.log(`Quellen übernommen: ${kept}, nicht übernommen: ${dropped}`);
