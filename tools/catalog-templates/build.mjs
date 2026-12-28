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
// Übersicht der Lookup-Quellen, Darstellungsregeln und Link-Richtlinien je Catalog (aus den Catalog-JSONs erzeugt, nichts von Hand gepflegt).
{
  const AUTH = { 'services.nvd.nist.gov': 'NVD_API_KEY (agent.env)' };
  const lk = ['# Lookups, Darstellungsregeln und Link-Richtlinien je Catalog', '', 'Erzeugt aus `catalogs/templates/*.catalog.json` (`node tools/catalog-templates/build.mjs`). Alle Logik steht im JSON des Catalogs; im Code liegen nur das Vokabular (Kennungstypen `cve`, `ghsa`, Zielfelder, Platzhalter) und die Host-Schlüssel-Zuordnung (ADR-CATALOG-020).', ''];
  let any = false;
  for (const t of TEMPLATES) {
    let def; try { def = JSON.parse(readFileSync(new URL(`${t.id}.catalog.json`, dir), 'utf8')); } catch { continue; }
    const lks = def.sources.filter((x) => x.lookup), dsp = def.sources.filter((x) => x.display), lp = def.linkPolicy?.enabled ? def.linkPolicy : null;
    if (!lks.length && !dsp.length && !lp) continue; any = true;
    lk.push(`## ${def.name} (\`${def.id}\`)`, '');
    if (lks.length) {
      lk.push('| Prio | Lookup-Quelle | Kennung | Host | je Lauf | Pause | Zwischenspeicher | Kennzahlen | Hinweis / Schlüssel |', '|---|---|---|---|---|---|---|---|---|');
      for (const x of [...lks].sort((a, b) => (a.lookup.priority ?? 50) - (b.lookup.priority ?? 50))) { const host = new URL(x.url).hostname, at = Object.keys(x.rules?.map ?? {}).filter((k) => k.startsWith('attr:')).map((k) => k.slice(5)).join(', ');
        lk.push(`| ${x.lookup.priority ?? 50}${x.lookup.stopIfFound ? ' (Stopp bei Fund)' : ''} | \`${x.id}\` – ${x.name} | ${x.lookup.keyType} | ${host} | ${x.lookup.maxPerRun ?? 20} | ${(x.lookup.minIntervalMs ?? 1000) / 1000} s | ${x.lookup.cacheDays ?? 7} Tage | ${at || '–'}${x.rules?.map?.references ? ', Verweise' : ''}${x.rules?.detectLinks ? ', Link-Erkennung' : ''} | ${[x.attribution ? 'Quellenhinweis' : '', AUTH[host] ? `optional ${AUTH[host]}` : ''].filter(Boolean).join('; ') || '–'} |`); }
      lk.push('');
    }
    if (dsp.length) { lk.push('Darstellung im Recherche-Kontext (`display`): ' + dsp.map((x) => `\`${x.id}\`${x.display.badge ? ` → Kennzeichen „${x.display.badge}“` : ''}${x.display.summary ? ', Vorlage für die Zusammenfassung' : ''}`).join('; ') + '.', ''); }
    if (lp) lk.push(`Link-Richtlinie: Detailseiten dürfen von ${lp.hosts.map((h) => `\`${h}\``).join(', ')} gelesen werden (höchstens ${lp.maxLinks} je Eintrag, ${Math.round(lp.maxBytes / 1000)} KB).`, '');
    const att = def.sources.filter((x) => x.attribution); if (att.length) lk.push('Quellenhinweise: ' + att.map((x) => `\`${x.id}\``).join(', ') + ' (werden Berichten automatisch angehängt).', '');
  }
  if (any) writeFileSync(new URL('../../docs/CATALOG-LOOKUPS.md', import.meta.url), lk.join('\n'));
}
console.log(`Quellen übernommen: ${kept}, nicht übernommen: ${dropped}`);
