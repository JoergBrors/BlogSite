// Teilen (ADR-PUBLIC-005/006): Artikel und markierte Abschnitte. Das Zusammensetzen läuft im Browser. Nur bei "Abschnitt-Link", "Zitat" und "Teilen" wird die Adresse
// (samt markiertem Textfragment) an /api/teilen/kurzlink gesendet, um einen Kurzlink zu erhalten; ohne Antwort bleibt der lange Link.
// Abschnitts-Links nutzen Textfragmente (#:~:text=). Browser ohne Unterstützung öffnen den Artikel normal – der Link bleibt gültig.
(function (root) {
  'use strict';
  var MIN = 8, MAX_QUOTE = 600, WORDS = 5, WHOLE = 80;
  var norm = function (s) { return String(s == null ? '' : s).replace(/[\u0000-\u0008\u000b\u000c\u000e-\u001f]/g, ' ').replace(/[ \t\u00a0]+/g, ' ').trim(); };
  /** Textfragment-Kodierung: percent-kodiert, zusätzlich "-" (Trennzeichen für Prefix/Suffix). */
  var enc = function (s) { return encodeURIComponent(s).replace(/-/g, '%2D'); };
  /** Auswahltext → ein zusammenhängender Block (Fragmente passen nicht über Blockgrenzen). */
  var block = function (text) {
    var parts = String(text == null ? '' : text).split(/\n+/).map(norm).filter(Boolean);
    return parts.length ? parts[0] : '';
  };
  /** Fragmentteil (ohne "#:~:text="): kurze Auswahl ganz, lange als "Anfang,Ende". */
  function fragment(text) {
    var t = block(text);
    if (t.length < MIN) return '';
    var w = t.split(' ');
    if (t.length <= WHOLE || w.length <= WORDS * 2 + 2) return enc(t);
    return enc(w.slice(0, WORDS).join(' ')) + ',' + enc(w.slice(-WORDS).join(' '));
  }
  /** Link zum Abschnitt: Artikeladresse ohne bestehenden Anker + Textfragment. */
  function sectionLink(url, text) {
    var f = fragment(text), base = String(url).replace(/#.*$/, '');
    return f ? base + '#:~:text=' + f : base;
  }
  /** Zitat mit Quelle und fertigem Link (lang oder kurz). */
  function quoteWith(text, title, link) {
    var t = block(text); if (t.length > MAX_QUOTE) t = t.slice(0, MAX_QUOTE).replace(/\s+\S*$/, '') + ' …';
    return '„' + t + '“ – ' + norm(title) + '\n' + link;
  }
  /** Zitat mit Quelle und Link zum Abschnitt. */
  function quote(text, title, url) { return quoteWith(text, title, sectionLink(url, text)); }
  var api = { fragment: fragment, sectionLink: sectionLink, quote: quote, quoteWith: quoteWith, block: block, MIN: MIN };
  if (typeof module === 'object' && module.exports) module.exports = api;
  if (typeof document === 'undefined') return;

  var bar = null, last = '', timer = 0;
  var $ = function (s, r) { return (r || document).querySelector(s); };
  var doc = function () { return $('article.doc[data-share-url]'); };
  var say = function (msg) { var s = $('[data-share-status]'); if (s) { s.textContent = ''; setTimeout(function () { s.textContent = msg; }, 30); } };
  var coarse = function () { return matchMedia('(pointer: coarse)').matches || innerWidth < 768; };
  var copy = function (text, ok) {
    var done = function () { say(ok); };
    if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(text).then(done, function () { say(text); });
    else say(text); // kein Zugriff auf die Zwischenablage: Text als Mitteilung, damit er markiert werden kann
  };
  /** Kurzlink für eine Adresse; bei jedem Fehler (Netz, Limit, Zeit) bleibt der lange Link. */
  function shortOf(link) {
    var c = typeof AbortController !== 'undefined' ? new AbortController() : null, t = c ? setTimeout(function () { c.abort(); }, 4000) : 0;
    return fetch('/api/teilen/kurzlink', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ url: link }), credentials: 'omit', signal: c ? c.signal : undefined })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (j) { return j && typeof j.short === 'string' && /^https:\/\//.test(j.short) ? j.short : link; })
      .catch(function () { return link; })
      .then(function (v) { if (t) clearTimeout(t); return v; });
  }
  /** Kopieren mit nachgelieferter Zeichenkette; ClipboardItem hält die Geste offen (Safari). */
  function copyLater(p, ok) {
    if (window.ClipboardItem && navigator.clipboard && navigator.clipboard.write) {
      navigator.clipboard.write([new ClipboardItem({ 'text/plain': p.then(function (v) { return new Blob([v], { type: 'text/plain' }); }) })]).then(function () { say(ok); }, function () { p.then(function (v) { copy(v, ok); }); });
    } else p.then(function (v) { copy(v, ok); });
  }
  function selected() {
    var sel = getSelection(); if (!sel || sel.isCollapsed || !sel.rangeCount) return null;
    var r = sel.getRangeAt(0), n = r.commonAncestorContainer, el = n.nodeType === 1 ? n : n.parentElement;
    if (!el || !el.closest('article.doc .prose')) return null;
    var t = block(sel.toString()); return t.length >= MIN ? { text: sel.toString(), rect: r.getBoundingClientRect() } : null;
  }
  function hide() { if (bar) bar.hidden = true; }
  function update() {
    var d = doc(); bar = d && $('[data-share-bar]', d); if (!bar) return;
    var s = selected();
    if (!s) { if (!bar.contains(document.activeElement)) hide(); return; }
    last = s.text; bar.hidden = false; bar.classList.toggle('share-bar--bottom', coarse());
    if (coarse()) { bar.style.top = ''; bar.style.left = ''; return; }
    var h = bar.offsetHeight, w = bar.offsetWidth;
    bar.style.top = Math.max(8, s.rect.top - h - 8) + 'px';
    bar.style.left = Math.min(Math.max(8, s.rect.left + s.rect.width / 2 - w / 2), innerWidth - w - 8) + 'px';
  }
  function act(kind) {
    var d = doc(); if (!d) return;
    var url = d.dataset.shareUrl, title = d.dataset.shareTitle, msg = d.dataset;
    var sel = last, long = sectionLink(url, sel);
    if (kind === 'link') copyLater(shortOf(long), msg.shareCopied);
    else if (kind === 'quote') copyLater(shortOf(long).then(function (l) { return quoteWith(sel, title, l); }), msg.shareCopied);
    else if (kind === 'system' && navigator.share) shortOf(long).then(function (l) { return navigator.share({ title: title, text: '„' + block(sel) + '“', url: l }); }).catch(function () {});
    else if (kind === 'article') { var whole = msg.shortUrl || url; if (navigator.share) navigator.share({ title: title, url: whole }).catch(function () {}); else copy(whole, msg.shareCopied); }
  }
  document.addEventListener('selectionchange', function () { clearTimeout(timer); timer = setTimeout(update, 120); });
  document.addEventListener('mousedown', function (e) { if (e.target.closest && e.target.closest('[data-share-bar]')) e.preventDefault(); }); // Auswahl beim Klick behalten
  document.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('[data-share-act],[data-share-open]'); if (!b) return;
    if (b.matches('[data-share-open]')) { var s = selected(); if (s) { last = s.text; act(navigator.share ? 'system' : 'link'); } else act('article'); return; } // nur eine noch bestehende Auswahl zählt
    act(b.dataset.shareAct); hide();
  });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && bar && !bar.hidden) { hide(); } });
  var init = function () { document.querySelectorAll('[data-share-open]').forEach(function (b) { b.hidden = false; }); document.querySelectorAll('[data-share-system]').forEach(function (b) { b.hidden = !navigator.share; }); };
  document.addEventListener('DOMContentLoaded', init);
  new MutationObserver(init).observe(document.documentElement, { childList: true, subtree: true });
})(typeof globalThis !== 'undefined' ? globalThis : this);
