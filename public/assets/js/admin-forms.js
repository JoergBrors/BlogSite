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
})();
