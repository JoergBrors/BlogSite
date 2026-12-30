// Lokale Regel-Vorschau (ADR-CATALOG-019): wendet die Feldzuordnung des Rule Builders im Browser auf eine eingefügte Beispielantwort an.
// Es wird kein Code ausgeführt und nichts gesendet: JSON.parse, Feldpfade und feste Filter. Die Logik spiegelt agent/src/catalog/adapters.mjs (Paritätstest).
(function (root) {
  'use strict';
  var clean = function (s, max) { return String(s == null ? '' : s).replace(/<(script|style)[\s\S]*?<\/\1>/gi, ' ').replace(/<[^>]*>/g, ' ').replace(/&nbsp;/g, ' ').replace(/[\u0000-\u0008\u000b\u000c\u000e-\u001f\u007f]/g, '').replace(/\s+/g, ' ').trim().slice(0, max || 4000); };
  function getPath(obj, path) {
    var cur = obj, parts = String(path).replace(/\[(\d{1,4})\]/g, '.$1').split('.').filter(Boolean);
    for (var i = 0; i < parts.length; i++) {
      var t = parts[i];
      if (cur == null || typeof cur !== 'object' || t === '__proto__' || t === 'constructor' || t === 'prototype') return undefined;
      cur = Object.prototype.hasOwnProperty.call(cur, t) ? cur[t] : undefined;
    }
    return cur;
  }
  /** Erster nichtleerer Pfad von „a|b|c“. */
  function pick(item, p) {
    var alts = String(p).split('|');
    for (var i = 0; i < alts.length; i++) { var v = getPath(item, alts[i]); if (v != null && v !== '' && !(Array.isArray(v) && !v.length)) return v; }
    return undefined;
  }
  function normalizeItem(item, source, map, opt) {
    map = map || {}; opt = opt || {};
    var get = function (t) { var v = map[t] ? pick(item, map[t]) : undefined; return Array.isArray(v) ? v.map(String).join(', ') : v == null ? '' : typeof v === 'object' ? '' : String(v); };
    var title = clean(get('title'), 300); if (!title) return null;
    var url = get('canonical_url').trim(); if (!/^https:\/\/[^\s<>"]{4,490}$/.test(url)) url = '';
    var date = function (v) { // wie der Agent (adapters.mjs): immer UTC; TT.MM.JJJJ tagesfolgend; mehrdeutige a/b/JJJJ nicht raten; ohne Zone als UTC
      var s = String(v == null ? '' : v).trim(); if (!s) return null;
      var de = /^(\d{1,2})\.(\d{1,2})\.(\d{4})(?:[ T](\d{1,2}):(\d{2})(?::(\d{2}))?)?$/.exec(s);
      if (de) { var hh = +(de[4] || 0), mi = +(de[5] || 0), ss = +(de[6] || 0); var o = new Date(Date.UTC(+de[3], +de[2] - 1, +de[1], hh, mi, ss)); return o.getUTCDate() === +de[1] && o.getUTCMonth() === +de[2] - 1 && hh < 24 && mi < 60 ? o.toISOString() : null; }
      if (/^\d{1,2}\/\d{1,2}\/\d{2,4}/.test(s)) return null;
      var naive = /^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(:\d{2}(\.\d+)?)?$/.test(s);
      var t = Date.parse(naive ? s.replace(' ', 'T') + 'Z' : s); return isFinite(t) ? new Date(t).toISOString() : null; };
    var attributes = {};
    Object.keys(map).forEach(function (t) { var a = /^attr:([a-z][a-z0-9_]{0,19})$/.exec(t); if (a && Object.keys(attributes).length < 8) { var v = get(t); if (v !== '') attributes[a[1]] = clean(v, 120); } });
    var evidence = [];
    if (map.references) {
      var sp = String(map.references).split('[].'), list = getPath(item, sp[0]);
      (Array.isArray(list) ? list : []).forEach(function (x) { var v = sp[1] ? getPath(x, sp[1]) : x; if (typeof v === 'string' && /^https:\/\/[^\s<>"]{4,490}$/.test(v)) evidence.push(v); });
    }
    if (opt.detectLinks) (String(get('summary')).match(/https:\/\/[^\s<>"')\]]{4,300}/g) || []).forEach(function (v) { evidence.push(v.replace(/[.,;:]+$/, '')); });
    var ev = evidence.filter(function (v, i) { return evidence.indexOf(v) === i; }).slice(0, 10);
    var rec = { external_id: clean(get('external_id'), 190) || (url || title), title: title, summary: clean(get('summary')), canonical_url: url, published_at: date(get('published_at')), updated_at: date(get('updated_at')), effective_at: date(get('effective_at')),
      vendor: clean(get('vendor'), 80), products: clean(get('products'), 300), classification: clean(get('classification'), 40), trust_level: (source && source.trust) || 'unknown' };
    if (Object.keys(attributes).length) rec.attributes = attributes;
    if (ev.length) rec.evidence = ev;
    return rec;
  }
  function applyFilters(rec, filters) {
    for (var i = 0; i < (filters || []).length; i++) {
      var f = filters[i], hay = String(rec[f.field] == null ? '' : rec[f.field]).toLowerCase(), v = String(f.value).toLowerCase(), hit;
      if (f.op === 'contains') hit = hay.indexOf(v) >= 0; else if (f.op === 'not_contains') hit = hay.indexOf(v) < 0; else if (f.op === 'equals') hit = hay === v;
      else hit = new RegExp('(^|[^\\p{L}\\p{N}])' + v.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '($|[^\\p{L}\\p{N}])', 'u').test(hay);
      if (!hit) return false;
    }
    return true;
  }
  /** Beispielantwort + Regeln → Datensätze und Diagnose. @returns {{error?:string, records:object[], total:number, filtered:number, dups:number, invalid:number, hints:string[], keys:string[]}} */
  function run(text, rules, opt) {
    opt = opt || {};
    var out = { records: [], total: 0, filtered: 0, dups: 0, invalid: 0, hints: [], keys: [] };
    var j;
    try { j = JSON.parse(text); } catch (e) { out.error = 'Kein gültiges JSON: ' + String(e.message || e).slice(0, 160); return out; }
    var list = rules.items ? getPath(j, rules.items) : j;
    if (opt.single && !Array.isArray(list) && list && typeof list === 'object') list = [list];
    if (!Array.isArray(list)) {
      out.error = rules.items ? 'Unter „' + rules.items + '“ gibt es keine Liste.' : 'Die Antwort ist keine Liste; einen Listenpfad angeben.';
      out.keys = j && typeof j === 'object' ? Object.keys(j).slice(0, 20) : [];
      if (out.keys.length) out.hints.push('Oberste Felder der Antwort: ' + out.keys.join(', '));
      return out;
    }
    var items = list.filter(function (x) { return x && typeof x === 'object'; }).slice(0, 200);
    out.total = items.length;
    var map = rules.map || {}, seen = {}, filled = {};
    items.forEach(function (it) {
      var rec = normalizeItem(it, opt.source, map, { detectLinks: !!rules.detectLinks });
      if (!rec) { out.invalid++; return; }
      Object.keys(map).forEach(function (t) { var v = t === 'references' ? (rec.evidence || []).length : /^attr:/.test(t) ? (rec.attributes || {})[t.slice(5)] : rec[t]; if (v) filled[t] = true; });
      if (!applyFilters(rec, rules.filter)) { out.filtered++; return; }
      if (seen[rec.external_id]) { out.dups++; return; }
      seen[rec.external_id] = true; out.records.push(rec);
    });
    Object.keys(map).forEach(function (t) { if (!filled[t]) out.hints.push('„' + t + '“ bleibt in allen Einträgen leer – Pfad „' + map[t] + '“ prüfen (Schreibweise, Listenindex [0], Ersatzpfade mit |).'); });
    if (items.length && !out.records.length && !out.filtered) out.hints.push('Kein Eintrag hat einen Titel: Zuordnung für „title“ prüfen.');
    if (items[0]) out.keys = Object.keys(items[0]).slice(0, 20);
    return out;
  }
  var api = { getPath: getPath, normalizeItem: normalizeItem, applyFilters: applyFilters, run: run };
  if (typeof module !== 'undefined' && module.exports) module.exports = api;
  root.RulesSandbox = api;

  // ---- Oberfläche (nur im Browser, Reiter „Regeln“) ----
  if (typeof document === 'undefined') return;
  function init() {
    var box = document.querySelector('[data-rb-sandbox]'); if (!box) return;
    var form = document.querySelector('form[action$="/regel-vorschau"]');
    var ta = box.querySelector('textarea'), go = box.querySelector('[data-rb-go]'), res = box.querySelector('[data-rb-result]');
    if (!form || !ta || !go || !res) return;
    var el = function (tag, text, cls) { var e = document.createElement(tag); if (text != null) e.textContent = text; if (cls) e.className = cls; return e; };
    var rulesFromForm = function () {
      var f = new FormData(form), map = {}, r = { items: String(f.get('items') || '').trim(), map: map, filter: [], detectLinks: f.get('detect_links') === '1' };
      f.forEach(function (v, k) { var m = /^map\[(.+)\]$/.exec(k); if (m && String(v).trim()) map[m[1]] = String(v).trim(); });
      var names = f.getAll('attr_name[]'), paths = f.getAll('attr_path[]');
      names.forEach(function (n, i) { n = String(n).trim(); var p = String(paths[i] || '').trim(); if (n && p) map['attr:' + n] = p; });
      var ff = f.getAll('f_field[]'), fo = f.getAll('f_op[]'), fv = f.getAll('f_val[]');
      ff.forEach(function (x, i) { if (String(fv[i] || '').trim()) r.filter.push({ field: x, op: fo[i], value: String(fv[i]).trim() }); });
      return r;
    };
    go.addEventListener('click', function () {
      res.replaceChildren();
      var o = run(ta.value, rulesFromForm(), { single: box.dataset.single === '1', source: { trust: box.dataset.trust } });
      res.appendChild(el('p', 'Lokal geprüft (nichts gesendet): ' + o.total + ' Einträge in der Antwort, ' + o.records.length + ' übernommen' + (o.filtered ? ', ' + o.filtered + ' gefiltert' : '') + (o.dups ? ', ' + o.dups + ' Duplikate' : '') + (o.invalid ? ', ' + o.invalid + ' ohne Titel' : '') + '.', 'meta'));
      if (o.error) res.appendChild(el('p', o.error, 'notice')).setAttribute('role', 'alert');
      o.hints.forEach(function (h) { res.appendChild(el('p', h, 'meta')); });
      if (!o.records.length) return;
      var wrap = el('div', null, 'table-wrap'); wrap.setAttribute('role', 'region'); wrap.setAttribute('aria-label', 'Lokale Vorschau'); wrap.tabIndex = 0;
      var tb = el('table', null, 'checks'), hd = el('tr');
      ['Titel', 'Zusammenfassung', 'Adresse', 'ID', 'Datum', 'Kennzahlen', 'Verweise'].forEach(function (h) { hd.appendChild(el('th', h)); });
      tb.appendChild(el('thead')).appendChild(hd);
      var body = el('tbody');
      o.records.slice(0, 10).forEach(function (r) {
        var tr = el('tr');
        [r.title, r.summary.slice(0, 140), r.canonical_url, r.external_id, (r.published_at || '').slice(0, 10), Object.keys(r.attributes || {}).map(function (k) { return k + '=' + r.attributes[k]; }).join(', '), String((r.evidence || []).length)].forEach(function (c, i) { tr.appendChild(el('td', c || '–', i === 3 ? 'mono' : '')); });
        body.appendChild(tr);
      });
      tb.appendChild(body); wrap.appendChild(tb); res.appendChild(wrap);
    });
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
})(typeof globalThis !== 'undefined' ? globalThis : this);
