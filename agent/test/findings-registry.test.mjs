// Finding Registry (F-40): vollständig, eindeutig, mit Ursache; behobene Befunde brauchen einen Testnachweis, offene eine Entscheidung oder Arbeitsnotiz.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { join, dirname } from 'node:path';

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const { findings } = JSON.parse(readFileSync(join(ROOT, 'tools/capabilities/findings.json'), 'utf8'));
const STATUS = ['open', 'fixed', 'closed', 'accepted', 'verified'], PRIO = ['P1', 'P2', 'P3', 'P4'];

test('lückenlose, eindeutige Nummerierung F-01…', () => { findings.forEach((f, i) => assert.equal(f.id, 'F-' + String(i + 1).padStart(2, '0'))); assert.equal(new Set(findings.map((f) => f.id)).size, findings.length); });
test('Pflichtfelder und erlaubte Werte', () => { for (const f of findings) { assert.ok(STATUS.includes(f.status), f.id); assert.ok(PRIO.includes(f.priority), f.id); assert.ok(f.title && f.cause, f.id); } });
test('behobene Befunde haben Korrektur und Testnachweis (außer ungültig)', () => { for (const f of findings.filter((x) => x.status === 'fixed')) { assert.ok(f.fix && f.fix.length > 5, f.id + ' Korrektur'); assert.ok(f.evidence && f.evidence.length > 5, f.id + ' Nachweis'); } });
test('offene Befunde: Entscheidung oder Arbeitsnotiz', () => { for (const f of findings.filter((x) => x.status === 'open')) assert.ok((f.decision && f.decision.length > 3) || /in Arbeit|offen/.test(f.fix ?? ''), f.id); });
