/* HTML-Baum -> Markdown (GFM-Teilmenge, die der Server rendert). Rein und ohne DOM, damit sie getestet werden kann.
   Knoten: { t: '#text', v } oder { t: 'tag', a: {href,class,align,start}, c: [Knoten] }. */
(function (root) {
  'use strict';
  var BLOCK = { p: 1, div: 1, h1: 1, h2: 1, h3: 1, h4: 1, h5: 1, h6: 1, ul: 1, ol: 1, blockquote: 1, pre: 1, hr: 1, table: 1, section: 1, article: 1, figure: 1, li: 1 };
  function esc(s) { return s.replace(/([\\`*_\[\]<])/g, '\\$1'); }
  function text(n) { return n.t === '#text' ? n.v : (n.t === 'br' ? '\n' : (n.c || []).map(text).join('')); }
  function wrap(m, s) { var x = /^(\s*)([\s\S]*?)(\s*)$/.exec(s); return x[2] === '' ? s : x[1] + m + x[2] + m + x[3]; }
  function inline(nodes) {
    return nodes.map(function (n) {
      if (n.t === '#text') return esc(n.v.replace(/\s+/g, ' '));
      var inner = function () { return inline(n.c || []); };
      switch (n.t) {
        case 'strong': case 'b': return wrap('**', inner());
        case 'em': case 'i': return wrap('*', inner());
        case 'del': case 's': case 'strike': return wrap('~~', inner());
        case 'code': { var c = text(n); var f = c.indexOf('`') >= 0 ? '``' : '`'; return f + c + f; }
        case 'br': return '  \n';
        case 'img': { var p = n.a && n.a['data-md']; return p && /^media\/[0-9a-f]{64}\.(jpg|png|webp)$/.test(p) ? '\n\n![' + ((n.a.alt || '').replace(/[\[\]\n]/g, ' ').trim()) + '](' + p + ')\n\n' : ''; }
        case 'script': case 'style': return '';
        case 'a': {
          var h = (n.a && n.a.href) || '', t = inner();
          if (!/^(https?:\/\/|mailto:|\/|#)/i.test(h) || t.trim() === '') return t;
          return '[' + t + '](' + h.replace(/ /g, '%20').replace(/\)/g, '%29') + ')';
        }
        default: return inner();
      }
    }).join('');
  }
  function para(nodes) { return inline(nodes).replace(/[ \t]*\n\n[ \t]*/g, '\n\n').replace(/[ \t]+\n/g, function (m) { return /^ {2,}\n$/.test(m) ? m : '\n'; }).replace(/\u00a0/g, ' ').trim(); }
  function listItem(li, marker) {
    var inl = [], nested = [], parts = [], loose = false;
    (li.c || []).forEach(function (n) {
      if (n.t === 'ul' || n.t === 'ol') { if (inl.length) { parts.push(para(inl)); inl = []; } nested.push(n); }
      else if (n.t === 'p') { loose = true; if (inl.length) { parts.push(para(inl)); inl = []; } parts.push(para(n.c || [])); }
      else inl.push(n);
    });
    if (inl.length) parts.push(para(inl));
    parts = parts.filter(function (p) { return p !== ''; });
    var pad = ' '.repeat(marker.length);
    var body = (parts.join('\n\n') || '').split('\n').map(function (l, i) { return i === 0 ? marker + l : (l === '' ? '' : pad + l); });
    nested.forEach(function (n) { body = body.concat(list(n).split('\n').map(function (l) { return pad + l; })); });
    return { text: body.join('\n'), loose: loose };
  }
  function list(n) {
    var ord = n.t === 'ol', i = parseInt((n.a && n.a.start) || '1', 10) || 1, out = [], loose = false;
    (n.c || []).forEach(function (li) {
      if (li.t !== 'li') return;
      var r = listItem(li, ord ? (i++) + '. ' : '- ');
      loose = loose || r.loose; out.push(r.text);
    });
    return out.join(loose ? '\n\n' : '\n');
  }
  function table(n) {
    var rows = [];
    (function walk(x) { (x.c || []).forEach(function (k) { if (k.t === 'tr') rows.push(k); else if (k.c) walk(k); }); })(n);
    if (!rows.length) return '';
    var cells = rows.map(function (r) { return (r.c || []).filter(function (c) { return c.t === 'td' || c.t === 'th'; }); });
    var cols = Math.max.apply(null, cells.map(function (r) { return r.length; }));
    function row(r) { var o = []; for (var i = 0; i < cols; i++) o.push(r[i] ? para(r[i].c || []).replace(/\n/g, ' ').replace(/\|/g, '\\|') : ''); return '| ' + o.join(' | ') + ' |'; }
    var sep = []; for (var i = 0; i < cols; i++) { var al = cells[0][i] && cells[0][i].a && cells[0][i].a.align; sep.push(al === 'center' ? ':---:' : al === 'right' ? '---:' : al === 'left' ? ':---' : '---'); }
    return [row(cells[0]), '| ' + sep.join(' | ') + ' |'].concat(cells.slice(1).map(row)).join('\n');
  }
  function blocks(nodes) {
    var out = [], buf = [];
    function flush() { if (buf.length) { var p = para(buf); if (p) out.push(p); buf = []; } }
    nodes.forEach(function (n) {
      if (n.t === '#text' || !BLOCK[n.t]) { buf.push(n); return; }
      flush();
      var m = /^h([1-6])$/.exec(n.t), s;
      if (m) { s = para(n.c || []); if (s) out.push('#'.repeat(+m[1]) + ' ' + s.replace(/\n/g, ' ')); }
      else if (n.t === 'p') { s = para(n.c || []); if (s) out.push(s); }
      else if (n.t === 'ul' || n.t === 'ol') { s = list(n); if (s) out.push(s); }
      else if (n.t === 'blockquote') { s = blocks(n.c || []).replace(/\n$/, ''); if (s) out.push(s.split('\n').map(function (l) { return l === '' ? '>' : '> ' + l; }).join('\n')); }
      else if (n.t === 'pre') {
        var code = (n.c || []).filter(function (c) { return c.t === 'code'; })[0];
        var lang = code && code.a && /language-([\w+-]+)/.exec(code.a['class'] || '');
        var body = text(code || n).replace(/\n$/, ''), f = body.indexOf('```') >= 0 ? '~~~~' : '```';
        out.push(f + (lang ? lang[1] : '') + '\n' + body + '\n' + f);
      }
      else if (n.t === 'hr') out.push('---');
      else if (n.t === 'table') { s = table(n); if (s) out.push(s); }
      else if (n.t === 'li') { s = para(n.c || []); if (s) out.push(s); }
      else { s = blocks(n.c || []).replace(/\n$/, ''); if (s) out.push(s); }
    });
    flush();
    return out.join('\n\n') + '\n';
  }
  var api = { toMarkdown: function (nodes) { return blocks(nodes).replace(/^\n+/, '').replace(/\n{3,}/g, '\n\n'); } };
  if (typeof module !== 'undefined' && module.exports) module.exports = api; else root.BSMd = api;
})(typeof window !== 'undefined' ? window : globalThis);
