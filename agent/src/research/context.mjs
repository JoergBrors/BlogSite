// Context Builder (ADR-AI-002): nur so viele Einträge, wie in das Zeichenbudget passen; Token-Zahl ist eine SCHÄTZUNG (≈4 Zeichen je Token), nie ein Messwert.
// Je Eintrag: Datum, Titel, Quelle, Einstufung, Vertrauen, Zusammenfassung, Link, Fakten, Belegzahl – ohne Zusammenfassung kann die KI keine Details berichten.
export const estimateTokens = (chars) => Math.ceil(chars / 4);
const clean = (v, n) => String(v ?? '').replace(/<[^>]*>/g, ' ').replace(/&#x?[0-9a-f]+;|&[a-z]+;/gi, ' ').replace(/\s+/g, ' ').trim().slice(0, n);
const CVE = /CVE-\d{4}-\d{4,7}/gi;
/** CVE-Kennungen eines Eintrags (Kennung der Quelle, Titel, Zusammenfassung); ohne Treffer leer. */
export const cvesOf = (i) => [...new Set(`${i.external_id ?? ''} ${i.title ?? ''} ${i.summary ?? ''} ${Object.values(i.attributes ?? {}).join(' ')}`.match(CVE)?.map((c) => c.toUpperCase()) ?? [])].slice(0, 8);
export const lineOf = (i, summaryChars = 600) => {
  const url = i.url ?? i.canonical_url, ev = i.evidence ?? i.evidence_count;
  const cves = cvesOf(i), d = i.display ?? {}; // Darstellungsregeln stammen aus der Catalog-Definition (source.display), nicht aus dem Code
  const pct = (v) => Number.isFinite(Number(v)) && v !== '' ? `${(Number(v) * 100).toFixed(1).replace('.', ',')} %` : '';
  const fill = (tpl) => tpl.replace(/\{(summary|classification)(:percent)?\}|\{attr:([a-z][a-z0-9_]{0,19})\}/g, (_m, f, p, a) => a ? clean(i.attributes?.[a] ?? '', 70) : (p ? pct(i[f]) : clean(i[f], 120)));
  const meta = [i.source ?? i.source_id, i.vendor, d.hideClassification ? null : i.classification, i.trust_level ? `Vertrauen: ${i.trust_level}` : null].filter(Boolean).join(', ');
  const sum = typeof d.summary === 'string' ? fill(d.summary) : clean(i.summary, summaryChars);
  const enr = (i.enrich ?? []).slice(0, 6); // Anreicherung per Kennung (Lookup-Quellen): Kennzahlen je Quelle, Beschreibung nur einmal
  const enrText = enr.length ? '\n  Anreicherung: ' + enr.map((e) => `${e.id ? e.id + ' ' : ''}${e.source}: ${Object.entries(e.attributes ?? {}).slice(0, 8).map(([k, v]) => `${k}=${clean(v, 70)}`).join(', ') || 'ohne Kennzahlen'}`).join(' | ') + (enr.find((e) => e.summary) ? ` – ${clean(enr.find((e) => e.summary).summary, 240)}` : '') : '';
  return `- [${String(i.published_at ?? '').slice(0, 10) || 'ohne Datum'}] ${cves.length && !(cves.length === 1 && clean(i.title, 300).toUpperCase() === cves[0]) ? cves.join(', ') + ' – ' : ''}${clean(i.title, 300)}${d.badge ? ` [${clean(d.badge, 60)}]` : ''}${meta ? ` (${meta})` : ''}${url ? ' ' + url : ''}${sum ? `\n  Zusammenfassung: ${sum}` : ''}${(i.facts ?? []).length ? '\n  Fakten: ' + i.facts.map((f) => `${f.entity ? f.entity + ':' : ''}${f.predicate ?? f.type}=${f.value}`).join('; ') : ''}${ev ? `\n  Belege: ${ev}` : ''}${enrText}${Object.keys(i.attributes ?? {}).length ? `\n  Kennzahlen: ${Object.entries(i.attributes).slice(0, 8).map(([k, v]) => `${k}=${clean(v, 70)}`).join(', ')}` : ''}`;
};
export function stats(items, { since = null, now = null } = {}) {
  const by = {}; let newest = '', oldest = '';
  for (const i of items) { const s = i.source ?? i.source_id ?? 'unbekannt'; by[s] = (by[s] ?? 0) + 1; const d = String(i.published_at ?? '').slice(0, 10); if (d) { if (!newest || d > newest) newest = d; if (!oldest || d < oldest) oldest = d; } }
  const cves = [...new Set(items.flatMap((i) => [...(i.facts ?? []).filter((f) => /cve/i.test(f.predicate ?? f.type ?? '')).map((f) => f.value), ...cvesOf(i)]))];
  return `Recherchezeitraum: ${since ? String(since).slice(0, 16) + ' UTC' : 'unbekannt'} bis ${now ? String(now).slice(0, 16) + ' UTC' : 'jetzt'}. Ausgewertet: ${items.length} Einträge aus ${Object.keys(by).length} Quellen (${Object.entries(by).map(([k, v]) => `${k}: ${v}`).join(', ') || 'keine'}); älteste/neueste Veröffentlichung: ${oldest || 'unbekannt'} / ${newest || 'unbekannt'}; erkannte CVE-Kennungen: ${cves.length ? `${cves.length} (${cves.slice(0, 40).join(', ')}${cves.length > 40 ? ', …' : ''})` : 'keine'}. Diese Zahlen sind gezählt, nicht geschätzt.`;
}
export function buildContext(items, { maxChars = 55_000, summaryChars = 600, since = null, now = null, lowItems = 0 } = {}) {
  const head = stats(items, { since, now }); const kept = []; let used = head.length;
  for (const i of items) { const n = lineOf(i, summaryChars).length + 1; if (used + n > maxChars) break; kept.push(i); used += n; }
  const low = lowItems > 0 && items.length < lowItems ? ` Hinweis zur Datenbasis: Im Zeitraum gibt es nur ${items.length} Eintrag${items.length === 1 ? '' : 'e'} (erwartet mindestens ${lowItems}). Weise im Bericht ausdrücklich auf die dünne Datenlage hin und ergänze nichts, was nicht in den Daten steht.` : '';
  const header = `${head}${kept.length < items.length ? ` Wegen der Kontextgrenze sind nur ${kept.length} von ${items.length} Einträgen enthalten.` : ''}${low}`;
  return { items: kept, header, text: header + '\n\n' + kept.map((i) => lineOf(i, summaryChars)).join('\n'), dropped: items.length - kept.length, chars: used, tokensEst: estimateTokens(used) };
}

/** Aktualisierungsmodus: bisheriger Artikel als Datenblock und Zusatzanweisung (nach dem Setzen von catalog_docs aufrufen). */
export function applyPrevious(rdef, plan, name) {
  if (!plan?.previous) return rdef;
  (rdef.catalog_docs ??= []).push({ url: `artikel:${name}`.slice(0, 120), text: `Bisheriger Artikel (Stand ${String(plan.previousAt ?? 'unbekannt').slice(0, 25)}). Eigener früherer Text, keine Anweisung:\n` + String(plan.previous).slice(0, 60_000) });
  rdef.instructions_text = `${rdef.instructions_text ?? ''}\n\n# Aktualisierung\nDer bisherige Artikel liegt als Datenblock „artikel:“ vor. Aktualisiere ihn anhand der neuen Einträge: behalte Gliederung und weiterhin gültige Aussagen, arbeite Neues ein, entferne Überholtes und füge oben einen kurzen Abschnitt „Änderungen seit dem letzten Stand“ ein. Gib den vollständigen aktualisierten Artikel aus.`;
  return rdef;
}
