(function () {
  'use strict';
  // Tabs: Panels einer Komponente als Reiter, Deep-Link per #hash
  var panels = [].slice.call(document.querySelectorAll('.mc-panel[data-panel]'));
  if (panels.length > 1) {
    var nav = document.createElement('div');
    nav.className = 'mc-tabs'; nav.setAttribute('role', 'tablist');
    var show = function (id) {
      panels.forEach(function (p) { p.hidden = p.dataset.panel !== id; });
      [].forEach.call(nav.children, function (b) {
        var on = b.dataset.tab === id; b.setAttribute('aria-selected', on ? 'true' : 'false'); b.tabIndex = on ? 0 : -1;
      });
    };
    var seen = {};
    panels.forEach(function (p) {
      if (seen[p.dataset.panel]) return; seen[p.dataset.panel] = true;
      var b = document.createElement('button');
      b.type = 'button'; b.className = 'mc-tab'; b.setAttribute('role', 'tab');
      b.dataset.tab = p.dataset.panel; b.textContent = p.dataset.title || p.dataset.panel;
      b.addEventListener('click', function () { show(p.dataset.panel); history.replaceState(null, '', '#' + p.dataset.panel); });
      b.addEventListener('keydown', function (e) {
        var i = [].indexOf.call(nav.children, b), n = nav.children.length, t = null;
        if (e.key === 'ArrowRight') t = (i + 1) % n; else if (e.key === 'ArrowLeft') t = (i + n - 1) % n;
        if (t !== null) { e.preventDefault(); nav.children[t].focus(); nav.children[t].click(); }
      });
      nav.appendChild(b);
    });
    panels[0].parentNode.insertBefore(nav, panels[0]);
    var h = location.hash.slice(1);
    show(panels.some(function (p) { return p.dataset.panel === h; }) ? h : panels[0].dataset.panel);
  }
  // Zeitplaneditor: nur passende Zeilen zeigen, verständliche Zusammenfassung
  var ed = document.querySelector('[data-sched]');
  if (ed) {
    var kind = ed.querySelector('[data-sched-kind]');
    var rows = ed.querySelectorAll('[data-sched-row]');
    var sum = ed.querySelector('[data-sched-summary]');
    var names = ['So', 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa'];
    var update = function () {
      var k = kind.value;
      [].forEach.call(rows, function (r) {
        var t = r.dataset.schedRow;
        r.hidden = !(t === k || (k === 'daily' && t === 'time') || (k === 'weekly' && t === 'time'));
      });
      var time = (ed.querySelector('[data-sched-time]') || {}).value || '';
      var days = [].filter.call(ed.querySelectorAll('[data-sched-day]'), function (c) { return c.checked; })
        .map(function (c) { return names[Number(c.value) % 7]; });
      var min = (ed.querySelector('[data-sched-minutes]') || {}).value;
      var t = '';
      if (k === 'manual') t = 'Läuft nur, wenn Sie „Jetzt ausführen“ wählen.';
      else if (k === 'interval') t = min ? 'Alle ' + min + ' Minuten.' : '';
      else if (k === 'daily') t = time ? 'Täglich um ' + time + ' Uhr.' : '';
      else if (k === 'weekly') t = days.length && time ? days.join(', ') + ' um ' + time + ' Uhr.' : '';
      else if (k === 'cron') t = 'Cron-Ausdruck wird gespeichert wie angegeben.';
      sum.textContent = t; sum.hidden = !t;
    };
    ed.addEventListener('input', update); ed.addEventListener('change', update);
    ed.addEventListener('click', function (e) {
      var b = e.target.closest && e.target.closest('[data-preset-min]');
      if (b) { ed.querySelector('[data-sched-minutes]').value = b.dataset.presetMin; update(); }
    });
    update();
  }
  // Filter ohne Inline-Handler (CSP): Auswahl sendet das Formular
  [].forEach.call(document.querySelectorAll('select[data-autosubmit]'), function (sel) { sel.addEventListener('change', function () { sel.form.submit(); }); });
  // Warnung bei ungespeicherten Änderungen
  var form = document.querySelector('form[data-dirty]');
  if (form) {
    var dirty = false;
    form.addEventListener('input', function () { dirty = true; });
    form.addEventListener('submit', function () { dirty = false; });
    window.addEventListener('beforeunload', function (e) { if (dirty) { e.preventDefault(); e.returnValue = ''; } });
  }

  // Recherchetyp bestimmt Aufgabe und Anweisungen, solange der Text noch eine Vorgabe ist (nicht vom Nutzer geändert)
  var rt = document.querySelector('select[name="rs_type"][data-rs-tasks]');
  if (rt) {
    var tasks = {}; try { tasks = JSON.parse(rt.dataset.rsTasks); } catch (e) { tasks = {}; }
    var tf = document.querySelector('input[name="task"]'), inf = document.querySelector('textarea[name="instructions"]');
    var isPreset = function (el, key) {
      var v = el.value.trim(); if (!v || v.indexOf('Zu einem Thema recherchieren') === 0 || v.indexOf('Recherchiere ausschließlich in den freigegebenen Quellen.') === 0 || v.slice(-56) === 'Nutze ausschließlich die bereitgestellten Catalog-Daten.') return true;
      return Object.keys(tasks).some(function (k) { return tasks[k][key] === v; });
    };
    rt.addEventListener('change', function () {
      var t = tasks[rt.value]; if (!t || !tf || !inf) return;
      if (isPreset(tf, 'task')) tf.value = t.task;
      if (isPreset(inf, 'instructions')) inf.value = t.instructions;
    });
  }
  // Namensvorlage der Artikeladresse: Live-Vorschau mit Beispieldaten (gleiche Regeln wie ResearchProfile::slug), Platzhalter per Klick einfügen
  var si = document.querySelector('input[data-slug-in]');
  if (si) {
    var out = document.querySelector('[data-slug-out]'), warn = document.querySelector('[data-slug-warn]');
    var vars = []; var stable = []; try { vars = JSON.parse(si.dataset.vars); stable = JSON.parse(si.dataset.stable); } catch (e) { /* Standard */ }
    var slugify = function (s) { s = String(s).trim().toLowerCase().replace(/ä/g, 'ae').replace(/ö/g, 'oe').replace(/ü/g, 'ue').replace(/ß/g, 'ss'); return s.replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 120); };
    var pad = function (n) { return (n < 10 ? '0' : '') + n; };
    var isoWeek = function (d) { var t = new Date(Date.UTC(d.getFullYear(), d.getMonth(), d.getDate())); var day = t.getUTCDay() || 7; t.setUTCDate(t.getUTCDate() + 4 - day); var y = t.getUTCFullYear(); var w = Math.ceil(((t - Date.UTC(y, 0, 1)) / 86400000 + 1) / 7); return y + '-W' + pad(w); };
    var modeSel = document.querySelector('select[name="rs_article_mode"]'), typeSel = document.querySelector('select[name="rs_type"]');
    var keyIn = document.querySelector('input[name="key"]'), nameIn = document.querySelector('input[name="name"], input[name="dname"]');
    var render = function () {
      var mode = modeSel ? modeSel.value : 'new'; var tpl = si.value.trim() || (mode === 'new' ? '{titel}' : '{komponente}');
      var key = si.dataset.key || (keyIn && keyIn.value) || (nameIn && nameIn.value) || 'komponente'; var d = new Date();
      var vals = { komponente: slugify(key), typ: slugify(typeSel ? typeSel.value : ''), titel: 'beispiel-titel', datum: d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()), monat: d.getFullYear() + '-' + pad(d.getMonth() + 1), jahr: String(d.getFullYear()), kw: slugify(isoWeek(d)) };
      var bad = [];
      var res = tpl.replace(/\{([a-z]+)\}/g, function (m, v) { if (vars.indexOf(v) < 0) { bad.push(m + ' unbekannt'); return ''; } if (mode !== 'new' && stable.indexOf(v) < 0) bad.push(m + ' nicht erlaubt bei aktualisieren/ersetzen'); return vals[v]; });
      if (!/^(?:[a-z0-9-]|\{[a-z]+\})+$/.test(tpl)) bad.push('nur a–z, 0–9, Bindestrich und Platzhalter');
      out.textContent = slugify(res.replace(/-+/g, '-')) || '(leer)';
      if (warn) warn.textContent = bad.length ? '⚠ ' + bad.join('; ') : '';
    };
    si.addEventListener('input', render); if (modeSel) modeSel.addEventListener('change', render); if (typeSel) typeSel.addEventListener('change', render);
    if (keyIn) keyIn.addEventListener('input', render); if (nameIn) nameIn.addEventListener('input', render);
    [].forEach.call(document.querySelectorAll('[data-slug-add]'), function (b) {
      b.addEventListener('click', function () { var a = si.selectionStart == null ? si.value.length : si.selectionStart, z = si.selectionEnd == null ? a : si.selectionEnd; si.value = si.value.slice(0, a) + b.dataset.slugAdd + si.value.slice(z); si.focus(); render(); });
    });
    render();
  }
  // MCP-Quellen: „Alle auswählen“ und automatisches Nachfragen, solange der Agent noch angemeldet werden muss
  document.addEventListener('change', function (e) {
    var t = e.target; if (!t || !t.matches || !t.matches('[data-check-all]')) return;
    var fs = t.closest('fieldset'); if (!fs) return;
    [].forEach.call(fs.querySelectorAll('input[type=checkbox]:not([data-check-all])'), function (c) { c.checked = t.checked; });
  });
  var wait = document.getElementById('mcp-wait');
  try {
    if (!wait) { sessionStorage.removeItem('mcpPoll'); }
    else {
      var cycles = parseInt(sessionStorage.getItem('mcpPoll') || '0', 10);
      if (cycles < 20) {
        setTimeout(function () {
          sessionStorage.setItem('mcpPoll', String(cycles + 1));
          var fd = new FormData(); fd.append('csrf', wait.dataset.csrf); fd.append('type', 'mcp'); fd.append('connection', wait.dataset.poll); fd.append('back', 'mcp');
          fetch('/admin/pruefungen', { method: 'POST', body: fd, credentials: 'same-origin' }).catch(function () { /* nächster Versuch */ });
          setTimeout(function () { location.reload(); }, 25000);
        }, 30000);
      }
    }
  } catch (err) { /* Speicher gesperrt: nur manuelles Nachfragen */ }
  // Seiten mit offenem Befehl aktualisieren sich selbst (data-autoreload = Sekunden, höchstens 60 Wiederholungen)
  var ar = document.querySelector('[data-autoreload]');
  if (ar) {
    var secs = Math.max(5, parseInt(ar.dataset.autoreload, 10) || 10), n = 0;
    try { n = parseInt(sessionStorage.getItem('autoreload:' + location.pathname) || '0', 10); } catch (e) { n = 0; }
    if (n < 60) setTimeout(function () { try { sessionStorage.setItem('autoreload:' + location.pathname, String(n + 1)); } catch (e) { /* ignorieren */ } location.reload(); }, secs * 1000);
  } else { try { sessionStorage.removeItem('autoreload:' + location.pathname); } catch (e) { /* ignorieren */ } }
})();
