// Capability Coverage (Discovery): Schema-Angebot und Agent-Fähigkeit müssen übereinstimmen oder ausdrücklich als „nicht verfügbar“ geführt sein.
// Bekannter, ausdrücklich dokumentierter Stand: html und opml sind im Schema erlaubt, aber keine Laufzeit-Quelltypen des Agents.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import { join, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';
import { parseSource, parseOpml } from '../src/catalog/adapters.mjs';
import { providerTypes } from '../src/catalog/enrich/providers.mjs';

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const php = (f) => readFileSync(join(ROOT, f), 'utf8');
const list = (src, name) => [...(src.match(new RegExp(`const ${name} = \\[([^\\]]*)\\]`))?.[1] ?? '').matchAll(/'([a-z_]+)'/g)].map((m) => m[1]);
const SOURCE_TYPES = list(php('src/Catalog/CatalogSchema.php'), 'SOURCE_TYPES');
const RULE_TYPES = list(php('src/Catalog/CatalogSchemaV2.php'), 'RULE_TYPES');
const KNOWN_UNAVAILABLE_SOURCE_TYPES = ['html', 'opml']; // Entscheidung/Implementierung offen (siehe docs/CAPABILITIES.md)

test('Schema-Quelltypen: jeder Typ wird vom Agent verarbeitet oder steht ausdrücklich auf der Liste „nicht verfügbar“', () => {
  assert.deepEqual(SOURCE_TYPES, ['rss', 'atom', 'json', 'csv', 'html', 'opml'], 'Schema geändert: Abdeckung und Liste prüfen');
  for (const t of SOURCE_TYPES) {
    let code = 'ok'; try { parseSource(t, t === 'json' ? '[]' : t === 'csv' ? 'a\n1' : '<x/>', {}); } catch (e) { code = e.code ?? 'error'; }
    if (KNOWN_UNAVAILABLE_SOURCE_TYPES.includes(t)) assert.equal(code, 'unsupported', `${t} ist als nicht verfügbar geführt, muss vom Agent abgelehnt werden (sonst Liste anpassen)`);
    else assert.notEqual(code, 'unsupported', `${t} ist im Schema, wird aber vom Agent nicht verarbeitet`);
  }
});

test('OPML ist Import-/Export-Format für Feed-Sammlungen (nicht Laufzeit-Quelltyp): parseOpml liest Feeds, parseSource lehnt opml ab', () => {
  const opml = '<?xml version="1.0"?><opml version="2.0"><body><outline text="Gruppe"><outline type="rss" text="A" xmlUrl="https://a.example/feed"/><outline type="atom" text="B" xmlUrl="https://b.example/atom"/></outline></body></opml>';
  const feeds = parseOpml(opml);
  assert.ok(Array.isArray(feeds) && feeds.length === 2, JSON.stringify(feeds));
  assert.throws(() => parseSource('opml', opml, {}), (e) => e.code === 'unsupported');
});

test('Enrichment-Regeltypen: jeder Schema-Typ hat einen registrierten Agent-Provider und umgekehrt', () => {
  assert.deepEqual([...RULE_TYPES].sort(), [...providerTypes()].sort());
});

test('Nicht umgesetzte Vorlagen sind als „available: false“ markiert und haben keine Regel', () => {
  const dir = join(ROOT, 'catalogs/enrichment-templates');
  for (const f of readdirSync(dir).filter((n) => n.endsWith('.json'))) {
    const t = JSON.parse(readFileSync(join(dir, f), 'utf8'));
    if (t.available === false) assert.deepEqual(t.rule, {}, `${t.id}: geplante Vorlage darf keine ausführbare Regel tragen`);
    else assert.ok(providerTypes().includes(t.rule?.type), `${t.id}: verfügbare Vorlage braucht registrierten Provider (${t.rule?.type})`);
  }
});
