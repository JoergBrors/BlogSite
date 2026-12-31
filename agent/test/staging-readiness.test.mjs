// Bereitschaftsprüfung für Cloud-/Staging-Tests: Logik ohne Systemzugriff; ohne vollständige Voraussetzungen bleibt der Cloud-Lauf BLOCKED (nie bestanden).
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { evaluate, summarize } from '../../tools/capabilities/staging-readiness.mjs';

const OK = { STAGING_BASE_URL: 'https://staging.example.net', STAGING_DB_NAME: 'blogsite_staging', STAGING_AGENT_DATA: '/srv/staging-agent', STAGING_AGENT_PAIRING: 'x', STAGING_LLM_MODE: 'mock', STAGING_APPROVAL: 'FREIGABE-2026-12' };
const facts = { productionHosts: ['www.prod-site.example'], dockerAvailable: false, defaultAgentData: '/home/u/.blogsite-agent' };
const st = (env, f = facts) => Object.fromEntries(evaluate(env, f).map((x) => [x.id, x.status]));

test('Ohne jede Konfiguration: Cloud-Lauf BLOCKED, nichts READY außer den Standardverboten', () => {
  const s = summarize(evaluate({}, facts)); assert.equal(s.cloudRun, 'BLOCKED'); assert.ok(s.blocked.includes('S1') && s.blocked.includes('S3') && s.blocked.includes('S9'));
});
test('Vollständig und isoliert: READY (nicht ausgeführt) – aber kein „bestanden“', () => {
  const s = summarize(evaluate(OK, facts)); assert.equal(s.cloudRun, 'READY (nicht ausgeführt)'); assert.deepEqual(s.blocked, []);
});
test('Produktion wird nie als Staging akzeptiert (Host gleich, Unterdomäne der Produktionsdomäne)', () => {
  assert.equal(st({ ...OK, STAGING_BASE_URL: 'https://www.prod-site.example' }).S2, 'BLOCKED'); assert.equal(st({ ...OK, STAGING_BASE_URL: 'https://brors.org' }).S2, 'BLOCKED'); assert.equal(st({ ...OK, STAGING_BASE_URL: 'https://www.brors.org' }).S2, 'BLOCKED');
});
test('Ziel: nur https ohne Zugangsdaten; http, Zugangsdaten und Unsinn blockieren', () => {
  for (const u of ['http://staging.example.net', 'https://user:pw@staging.example.net', 'kein-url', '']) assert.equal(st({ ...OK, STAGING_BASE_URL: u }).S1, 'BLOCKED', u);
});
test('Datenbank und Agent-Ordner müssen von Produktion/Standard unterscheidbar sein', () => {
  for (const n of ['blogsite', 'brors', '', 'prod_blogsite']) assert.equal(st({ ...OK, STAGING_DB_NAME: n }).S3, 'BLOCKED', n); assert.equal(st({ ...OK, STAGING_DB_NAME: 'test_replay' }).S3, 'READY');
  assert.equal(st({ ...OK, STAGING_AGENT_DATA: '/home/u/.blogsite-agent' }).S4, 'BLOCKED'); assert.equal(st({ ...OK, STAGING_AGENT_DATA: '' }).S4, 'BLOCKED');
});
test('Kostenpflichtige LLM-Läufe: Anbieter-Schlüssel oder unbekannter Modus blockieren; Werte erscheinen nie im Bericht', () => {
  const env = { ...OK, OPENAI_API_KEY: 'sk-GEHEIM-123', STAGING_LLM_MODE: 'live' }; const items = evaluate(env, facts);
  assert.equal(items.find((x) => x.id === 'S6').status, 'BLOCKED'); assert.equal(items.find((x) => x.id === 'S7').status, 'BLOCKED'); assert.ok(!JSON.stringify(items).includes('sk-GEHEIM-123'));
});
test('Veröffentlichen/Deployen ist nie freigegeben; fehlende Betreiberfreigabe blockiert', () => {
  assert.equal(st({ ...OK, STAGING_ALLOW_PUBLISH: '1' }).S8, 'BLOCKED'); assert.equal(st({ ...OK, STAGING_ALLOW_DEPLOY: '1' }).S8, 'BLOCKED'); assert.equal(st({ ...OK, STAGING_APPROVAL: '' }).S9, 'BLOCKED');
});
test('Docker ist nur ein Hinweis: fehlt es, bleibt die Cloud-Bewertung unverändert', () => {
  assert.equal(summarize(evaluate(OK, { ...facts, dockerAvailable: false })).cloudRun, summarize(evaluate(OK, { ...facts, dockerAvailable: true })).cloudRun);
});
