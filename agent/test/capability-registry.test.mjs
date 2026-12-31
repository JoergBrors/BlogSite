// Prüft die kuratierte Testzuordnung (F-38): jede Zuordnung verweist auf existierende Testdateien, jede Capability hat Dateien oder einen Begründungseintrag.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { existsSync, readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { join, dirname } from 'node:path';

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const { map } = JSON.parse(readFileSync(join(ROOT, 'tools/capabilities/coverage-map.json'), 'utf8'));

test('Zuordnung: Dateien existieren', () => { for (const [id, v] of Object.entries(map)) for (const f of v.files) assert.ok(existsSync(join(ROOT, f)), `${id}: ${f} fehlt`); });
test('Zuordnung: Dateien oder Begründung (kein stilles Leer)', () => { for (const [id, v] of Object.entries(map)) assert.ok(v.files.length > 0 || (v.untested && v.untested.length > 10), `${id}: weder Tests noch Begründung`); });
test('Zuordnung: eindeutige IDs im Schema kategorie.name', () => { for (const id of Object.keys(map)) assert.match(id, /^[a-z]+(\.[a-z0-9_-]+)+$/); });
test('Zuordnung: filter.op.not_contains und filter.op.equals sind erfasst (F-38)', () => { assert.ok(map['filter.op.not_contains'].files.length > 0); assert.ok(map['filter.op.equals'].files.length > 0); });
