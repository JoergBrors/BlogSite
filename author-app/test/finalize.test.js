import test from 'node:test';
import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { addSri, connectSrc, csp } from '../tools/finalize.mjs';

test('SRI: Skripte und Stylesheets erhalten sha384, Hash passt zum Inhalt', () => {
  const files = { 'app.js': 'console.log(1)', 'app.css': 'a{}' };
  const out = addSri('<link rel="stylesheet" href="app.css"><script type="module" src="app.js"></script><link rel="icon" href="data:,">', (f) => files[f]);
  assert.match(out, new RegExp(`href="app.css" integrity="sha384-${createHash('sha384').update('a{}').digest('base64').replace(/[+/=]/g, '\\$&')}"`));
  assert.match(out, /src="app.js" integrity="sha384-/);
  assert.ok(!/data:,"[^>]*integrity/.test(out));
  assert.equal(addSri(out, (f) => files[f]), out, 'idempotent');
});

test('CSP: connect-src standardmäßig none; nur https- oder Loopback-Origins; keine Pfade', () => {
  assert.equal(connectSrc(''), "'none'");
  assert.equal(connectSrc('https://blog.example, https://b.example/'), 'https://blog.example https://b.example');
  assert.equal(connectSrc('http://127.0.0.1:8765'), 'http://127.0.0.1:8765');
  for (const bad of ['http://blog.example', 'https://blog.example/pfad', '*', "'unsafe-inline'"]) assert.throws(() => connectSrc(bad), bad);
  assert.match(csp("'none'"), /default-src 'none'; script-src 'self'/);
  assert.ok(!/unsafe-eval|script-src[^;]*unsafe-inline/.test(csp("'none'")));
});
