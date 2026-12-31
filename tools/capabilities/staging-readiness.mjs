// Staging-/Cloud-Bereitschaftsprüfung (nur lesend): stellt fest, ob ein ISOLIERTES Staging für Cloud-Ende-zu-Ende-Tests vorbereitet ist.
// Es provisioniert nichts, ruft nichts im Netz ab, schreibt nichts außer dem Bericht und gibt nie Werte von Zugangsdaten aus (nur ob gesetzt).
// Status: READY = Voraussetzung erfüllt (nichts ausgeführt) · BLOCKED = fehlt/unsicher (zählt nicht als bestanden). Es gibt kein PASS: ein Cloud-Lauf ist nicht Teil dieses Skripts.
// Aufruf: node tools/capabilities/staging-readiness.mjs   (Konfiguration über STAGING_*-Umgebungsvariablen, siehe docs/STAGING-TEST-PLAN.md)
import { writeFileSync, mkdirSync, readFileSync, existsSync } from 'node:fs';
import { spawnSync } from 'node:child_process';
import { join, resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const PAID_KEYS = ['ANTHROPIC_API_KEY', 'OPENAI_API_KEY', 'GOOGLE_API_KEY', 'AZURE_AI_API_KEY'];
const isPublicHost = (h) => /^[a-z0-9.-]+\.[a-z]{2,}$/i.test(h) && !/(^|\.)(localhost|local|internal|lan)$/i.test(h);

/**
 * @param {Record<string,string|undefined>} env  Umgebung
 * @param {{productionHosts?:string[], dockerAvailable?:boolean, defaultAgentData?:string}} facts  gesammelte Fakten (testbar ohne Systemzugriff)
 * @returns {{id:string, title:string, status:'READY'|'BLOCKED', reason:string}[]}
 */
export function evaluate(env, facts = {}) {
  const out = []; const add = (id, title, ok, reasonOk, reasonBad) => out.push({ id, title, status: ok ? 'READY' : 'BLOCKED', reason: ok ? reasonOk : reasonBad });
  const prod = (facts.productionHosts ?? []).map((h) => h.toLowerCase());
  let url = null; try { url = env.STAGING_BASE_URL ? new URL(env.STAGING_BASE_URL) : null; } catch { url = null; }
  add('S1', 'Staging-Ziel definiert (STAGING_BASE_URL, https)', !!url && url.protocol === 'https:' && !url.username && !url.password, 'gesetzt', 'STAGING_BASE_URL fehlt oder ist kein https-Ziel ohne Zugangsdaten – es gibt kein isoliertes Staging');
  add('S2', 'Staging ist nicht die Produktion', !!url && !prod.includes(url.hostname.toLowerCase()) && !/(^|\.)brors\.org$/i.test(url.hostname), 'Host weicht von den bekannten Produktionshosts ab', url ? 'Host entspricht der Produktion oder ist nicht ausreichend unterscheidbar' : 'kein Ziel');
  add('S3', 'Eigene Staging-Datenbank (Name enthält „staging“ oder beginnt mit „test_“)', /^(test_[a-z0-9_]+|[a-z0-9_]*staging[a-z0-9_]*)$/i.test(env.STAGING_DB_NAME ?? ''), 'Name unterscheidbar von Produktion', 'STAGING_DB_NAME fehlt oder ist nicht eindeutig als Staging/Test erkennbar');
  add('S4', 'Eigener Agent-Datenordner (≠ Standardordner)', !!env.STAGING_AGENT_DATA && resolve(env.STAGING_AGENT_DATA) !== resolve(facts.defaultAgentData ?? '/nonexistent-default'), 'getrennter Ordner', 'STAGING_AGENT_DATA fehlt oder entspricht dem Standardordner des Agenten');
  add('S5', 'Staging-eigene Agent-Zugangsdaten (nur Vorhandensein geprüft)', !!env.STAGING_AGENT_PAIRING, 'vorhanden (Wert nicht gelesen/ausgegeben)', 'STAGING_AGENT_PAIRING fehlt: kein produktiver Agent darf gekoppelt werden');
  const mode = env.STAGING_LLM_MODE ?? '';
  add('S6', 'LLM nur Mock/Aufzeichnung (STAGING_LLM_MODE=mock oder record)', ['mock', 'record'].includes(mode), 'Modus: ' + mode, 'STAGING_LLM_MODE fehlt oder erlaubt echte Anbieter – kostenpflichtige Läufe sind nicht freigegeben');
  const paid = PAID_KEYS.filter((k) => env[k]);
  add('S7', 'Keine Anbieter-Schlüssel in der Testumgebung', paid.length === 0, 'keine gesetzt', `gesetzt: ${paid.join(', ')} (Werte nicht ausgegeben) – für den Staging-Lauf entfernen`);
  add('S8', 'Keine automatische Veröffentlichung / kein Produktivdeployment', env.STAGING_ALLOW_PUBLISH !== '1' && env.STAGING_ALLOW_DEPLOY !== '1', 'nicht freigegeben (Standard)', 'STAGING_ALLOW_PUBLISH/DEPLOY=1 gesetzt: nicht erlaubt');
  add('S9', 'Freigabe des Betreibers für einen Staging-Lauf dokumentiert (STAGING_APPROVAL=Kennung)', /^[A-Za-z0-9._-]{3,60}$/.test(env.STAGING_APPROVAL ?? ''), 'Freigabekennung vorhanden', 'keine ausdrückliche Freigabe hinterlegt');
  add('S10', 'Lokaler Webspace-Nachbau möglich (Docker) – nur Hinweis, ersetzt keinen Cloud-Test', !!facts.dockerAvailable, 'Docker gefunden', 'Docker nicht gefunden');
  return out;
}

export function summarize(items) {
  const cloud = items.filter((x) => x.id !== 'S10'); const blocked = cloud.filter((x) => x.status === 'BLOCKED');
  return { cloudRun: blocked.length ? 'BLOCKED' : 'READY (nicht ausgeführt)', blocked: blocked.map((x) => x.id), ready: cloud.length - blocked.length, total: cloud.length };
}

if (process.argv[1] && resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
  const ROOT = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');
  const prodHosts = []; // Produktionshost nur zum Vergleich aus der lokalen Konfiguration lesen, nie ausgeben
  try { const e = join(ROOT, 'config/.env'); if (existsSync(e)) { const m = /^APP_URL=(.+)$/m.exec(readFileSync(e, 'utf8')); if (m) prodHosts.push(new URL(m[1].trim().replace(/^["']|["']$/g, '')).hostname); } } catch { /* ohne Vergleich weiter */ }
  const docker = spawnSync('docker', ['--version'], { encoding: 'utf8', timeout: 8000 }); const home = process.env.USERPROFILE || process.env.HOME || '';
  const items = evaluate(process.env, { productionHosts: prodHosts, dockerAvailable: docker.status === 0, defaultAgentData: join(home, '.blogsite-agent') });
  const s = summarize(items); const OUT = join(ROOT, 'artifacts/capability-coverage'); mkdirSync(OUT, { recursive: true });
  writeFileSync(join(OUT, 'staging-readiness.json'), JSON.stringify({ generated: new Date().toISOString(), summary: s, items }, null, 1));
  const md = ['# Staging-/Cloud-Bereitschaft', '', `Cloud-Lauf: **${s.cloudRun}** (${s.ready}/${s.total} Voraussetzungen erfüllt). Es wurde nichts ausgeführt, provisioniert oder abgerufen.`, '', '| ID | Voraussetzung | Status | Grund |', '|---|---|---|---|', ...items.map((x) => `| ${x.id} | ${x.title} | ${x.status} | ${x.reason} |`), ''].join('\n');
  writeFileSync(join(OUT, 'staging-readiness.md'), md); console.log(md); process.exit(0);
}
