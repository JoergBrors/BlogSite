// Kurzlink-Verwaltung: Adresse kopieren, alle Zeilen der Seite wählen. Nichts wird gespeichert oder gesendet.
(function () {
  'use strict';
  document.addEventListener('click', function (e) {
    var t = e.target.closest ? e.target.closest('[data-copy],[data-select-all]') : null;
    if (!t) return;
    if (t.hasAttribute('data-select-all')) {
      var boxes = document.querySelectorAll('input[name="codes[]"]');
      var all = Array.prototype.every.call(boxes, function (b) { return b.checked; });
      Array.prototype.forEach.call(boxes, function (b) { b.checked = !all; });
      return;
    }
    var v = t.getAttribute('data-copy'), old = t.textContent;
    var done = function () { t.textContent = 'Kopiert'; setTimeout(function () { t.textContent = old; }, 1500); };
    if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(v).then(done, function () { window.prompt('Kopieren:', v); });
    else window.prompt('Kopieren:', v);
  });
})();
