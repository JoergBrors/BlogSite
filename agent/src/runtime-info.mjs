// Runtime-Kennzeichnung (ohne Abhängigkeiten, damit Registry und Quality Gates sie ohne Importzyklus nutzen).
import { readFileSync } from 'node:fs';

const pkg = (() => { try { return JSON.parse(readFileSync(new URL('../package.json', import.meta.url), 'utf8')); } catch { return {}; } })();
export const AGENT_VERSION = String(pkg.version ?? '0');
/** Build-Commit nur aus Umgebung/build-info.json (sonst null = unbekannt, nie geraten). */
export const BUILD_COMMIT = (() => { let c = process.env.AGENT_BUILD_COMMIT ?? null; if (!c) { try { c = JSON.parse(readFileSync(new URL('../build-info.json', import.meta.url), 'utf8')).commit ?? null; } catch { /* nicht vorhanden */ } } return c ? String(c).slice(0, 40) : null; })();
