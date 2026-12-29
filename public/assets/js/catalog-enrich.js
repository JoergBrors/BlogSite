(function () {
  'use strict';
  // Assistent „Neue Anreicherungsregel“: fünf Schritte mit Zurück/Weiter. Ohne dieses Skript bleibt das Formular vollständig bedienbar
  // (alle Schritte untereinander, alle Felder sichtbar). Nur Anzeige: Der Server prüft und speichert.
  var root = document.querySelector('[data-wizard]');
  if (!root) return;
  var steps = [].slice.call(root.querySelectorAll('fieldset[data-step]'));
  var labels = [].slice.call(root.querySelectorAll('[data-step-label]'));
  var prev = root.querySelector('[data-wz-prev]'), next = root.querySelector('[data-wz-next]'), submit = root.querySelector('[data-wz-submit]');
  var form = root.querySelector('form');
  var n = parseInt(root.getAttribute('data-start'), 10) || 1;
  root.classList.add('wz-js');
  function type() { var c = form.querySelector('input[name=type]:checked'); return c ? c.value : 'article_url'; }
  function typed() {
    var t = type();
    [].forEach.call(root.querySelectorAll('[data-types]'), function (e) { e.hidden = e.getAttribute('data-types').split(' ').indexOf(t) < 0; });
  }
  function show(i) {
    n = Math.max(1, Math.min(steps.length, i));
    steps.forEach(function (s, k) { s.hidden = k + 1 !== n; });
    labels.forEach(function (l, k) { l.classList.toggle('on', k + 1 <= n); if (k + 1 === n) l.setAttribute('aria-current', 'step'); else l.removeAttribute('aria-current'); });
    prev.hidden = n === 1; next.hidden = n === steps.length; submit.hidden = n !== steps.length;
    var f = steps[n - 1].querySelector('input:not([type=hidden]):not([readonly]),select,textarea,button');
    if (f && root.getAttribute('data-moved') === '1') f.focus();
  }
  function valid() { // Browserprüfung nur für den sichtbaren Schritt
    var bad = [].filter.call(steps[n - 1].querySelectorAll('input,select,textarea'), function (e) { return !e.closest('[hidden]') && !e.checkValidity(); })[0];
    if (bad) { bad.reportValidity(); return false; }
    return true;
  }
  prev.addEventListener('click', function () { root.setAttribute('data-moved', '1'); show(n - 1); });
  next.addEventListener('click', function () { if (valid()) { root.setAttribute('data-moved', '1'); show(n + 1); } });
  form.addEventListener('change', function (e) { if (e.target.name === 'type') typed(); });
  form.addEventListener('submit', function (e) { // alle Schritte prüfen, bevor abgeschickt wird: zum ersten ungültigen Feld springen
    if (e.submitter && e.submitter.formAction && /anr-speichern/.test(e.submitter.formAction)) return;
    steps.forEach(function (s) { s.hidden = false; });
    var bad = [].filter.call(form.querySelectorAll('input,select,textarea'), function (x) { return !x.closest('[data-types][hidden]') && !x.checkValidity(); })[0];
    if (bad) { e.preventDefault(); var k = steps.indexOf(bad.closest('fieldset[data-step]')); show(k + 1); bad.reportValidity(); }
  });
  typed(); show(n);
})();
