/* WYSIWYG-Editor der Redaktion (ADR-UX-008): contenteditable, speichert Markdown. Ohne JavaScript bleibt das Markdown-Feld bedienbar.
   Der Server ist maßgeblich: Markdown wird dort bereinigt (kein rohes HTML, nur sichere Links). */
(function () {
  'use strict';
  function tree(node) {
    if (node.nodeType === 3) return { t: '#text', v: node.nodeValue };
    if (node.nodeType !== 1) return null;
    var a = {};
    ['href', 'class', 'align', 'start', 'data-md', 'alt'].forEach(function (k) { if (node.hasAttribute(k)) a[k] = node.getAttribute(k); });
    var c = [];
    node.childNodes.forEach(function (k) { var t = tree(k); if (t) c.push(t); });
    return { t: node.tagName.toLowerCase(), a: a, c: c };
  }
  function init(box) {
    var src = box.querySelector('.wy-src'), area = box.querySelector('.wy-area'), bar = box.querySelector('.wy-bar');
    var toggle = box.querySelector('[data-wy-mode]'), linkRow = box.querySelector('.wy-link'), status = box.querySelector('.wy-status');
    var form = box.closest('form'), mode = 'wysiwyg', dirty = false, saved = null;
    box.classList.add('wy-js');
    function md() { return window.BSMd.toMarkdown(Array.prototype.map.call(area.childNodes, tree).filter(Boolean)); }
    function sync() { if (mode === 'wysiwyg') src.value = md(); }
    function say(t) { if (status) status.textContent = t; }
    function exec(cmd, val) { area.focus(); document.execCommand('styleWithCSS', false, false); document.execCommand(cmd, false, val || null); dirty = true; refresh(); }
    function refresh() {
      bar.querySelectorAll('[data-cmd]').forEach(function (b) {
        var c = b.getAttribute('data-cmd');
        if (c === 'bold' || c === 'italic' || c === 'insertUnorderedList' || c === 'insertOrderedList') { try { b.setAttribute('aria-pressed', document.queryCommandState(c) ? 'true' : 'false'); } catch (e) {} }
      });
    }
    bar.addEventListener('click', function (e) {
      var b = e.target.closest('button[data-cmd]'); if (!b) return;
      var c = b.getAttribute('data-cmd'), v = b.getAttribute('data-val');
      if (c === 'link') return openLink();
      if (c === 'image') return openImages();
      if (c === 'formatBlock') return exec(c, v && v.charAt(0) !== '<' ? '<' + v + '>' : v);
      exec(c, v);
    });
    var range = null, imgBox = box.querySelector('.wy-img');
    function insertImage(it) {
      var d = box.getAttribute('data-draft'), p = document.createElement('p'), im = document.createElement('img');
      im.setAttribute('data-md', it.path); im.setAttribute('alt', it.alt || ''); im.setAttribute('src', '/workspace/bild/' + it.sha + (d ? '?entwurf=' + encodeURIComponent(d) : ''));
      p.appendChild(im); area.focus();
      var s = window.getSelection(), r = range || (s.rangeCount ? s.getRangeAt(0) : null);
      if (r && area.contains(r.commonAncestorContainer)) { var blk = r.startContainer; while (blk && blk.parentNode !== area) blk = blk.parentNode; if (blk) { blk.parentNode.insertBefore(p, blk.nextSibling); } else area.appendChild(p); } else area.appendChild(p);
      dirty = true; imgBox.hidden = true; say('Bild eingefügt.');
    }
    function openImages() {
      var s = window.getSelection(); range = s.rangeCount ? s.getRangeAt(0).cloneRange() : null;
      imgBox.hidden = false; var ul = imgBox.querySelector('.wy-img-list'); ul.textContent = 'Lädt …';
      fetch('/workspace/bilder', { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (j) {
        ul.textContent = '';
        if (!j.images.length) { ul.textContent = 'Noch keine Bilder im Pool.'; return; }
        j.images.forEach(function (it) {
          var li = document.createElement('li'), im = document.createElement('img'), b = document.createElement('button');
          im.src = '/workspace/bild/' + it.sha; im.alt = ''; im.width = 64; im.className = 'wy-thumb';
          b.type = 'button'; b.className = 'btn'; b.textContent = 'Einfügen: ' + (it.alt || it.path) + (it.mcp ? ' (MCP' + (it.slug ? ', ' + it.slug : '') + ')' : '');
          b.addEventListener('click', function () { insertImage(it); });
          li.appendChild(im); li.appendChild(b); ul.appendChild(li);
        });
      }).catch(function () { ul.textContent = 'Bildpool nicht erreichbar.'; });
    }
    imgBox.addEventListener('click', function (e) {
      var b = e.target.closest('button[data-act]'); if (!b) return;
      if (b.getAttribute('data-act') === 'close') { imgBox.hidden = true; area.focus(); return; }
      var fd = new FormData(); fd.append('csrf', box.getAttribute('data-csrf'));
      ['image', 'alt', 'creator', 'license', 'caption'].forEach(function (n) { var el = imgBox.querySelector('[name=' + n + ']'); if (el.type === 'file') { if (el.files[0]) fd.append('image', el.files[0]); } else fd.append(n, el.value); });
      say('Bild wird hochgeladen …'); b.disabled = true;
      fetch('/workspace/bilder', { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) { return r.json().then(function (j) { if (!r.ok) throw new Error(j.error || 'Upload fehlgeschlagen.'); return j; }); })
        .then(function (j) { insertImage(j); }).catch(function (err) { say(err.message); }).then(function () { b.disabled = false; });
    });
    function openLink() {
      var s = window.getSelection(); range = s.rangeCount ? s.getRangeAt(0).cloneRange() : null;
      linkRow.hidden = false; linkRow.querySelector('input').focus();
    }
    function closeLink() { linkRow.hidden = true; area.focus(); if (range) { var s = window.getSelection(); s.removeAllRanges(); s.addRange(range); } }
    linkRow.addEventListener('click', function (e) {
      var b = e.target.closest('button'); if (!b) return;
      var a = b.getAttribute('data-act'), inp = linkRow.querySelector('input'), url = inp.value.trim();
      if (a === 'cancel') { closeLink(); return; }
      if (a === 'remove') { closeLink(); exec('unlink'); inp.value = ''; return; }
      if (!/^(https?:\/\/|mailto:)/i.test(url)) { inp.setCustomValidity('Bitte eine Adresse mit https:// angeben.'); inp.reportValidity(); return; }
      inp.setCustomValidity(''); closeLink(); exec('createLink', url); inp.value = '';
    });
    linkRow.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); linkRow.querySelector('[data-act=ok]').click(); } if (e.key === 'Escape') { e.preventDefault(); closeLink(); } });
    area.addEventListener('keydown', function (e) { if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') { e.preventDefault(); openLink(); } });
    area.addEventListener('input', function () { dirty = true; });
    area.addEventListener('keyup', refresh); area.addEventListener('mouseup', refresh);
    area.addEventListener('paste', function (e) { // nur Text einfügen: kein fremdes Layout, keine Skripte
      e.preventDefault(); var t = (e.clipboardData || window.clipboardData).getData('text/plain'); document.execCommand('insertText', false, t);
    });
    area.addEventListener('drop', function (e) { e.preventDefault(); });
    toggle.addEventListener('click', function () {
      if (mode === 'wysiwyg') {
        src.value = md(); mode = 'markdown'; area.hidden = true; bar.hidden = true; src.hidden = false; src.focus();
        toggle.textContent = 'Zur Textansicht'; toggle.setAttribute('aria-pressed', 'true');
      } else {
        var fd = new FormData(); fd.append('csrf', box.getAttribute('data-csrf')); fd.append('body', src.value); if (box.getAttribute('data-draft')) fd.append('entwurf', box.getAttribute('data-draft'));
        say('Vorschau wird geladen …'); toggle.disabled = true;
        fetch(box.getAttribute('data-preview'), { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) { if (!r.ok) throw 0; return r.text(); }).then(function (h) {
          area.innerHTML = h; mode = 'wysiwyg'; area.hidden = false; bar.hidden = false; src.hidden = true; toggle.textContent = 'Markdown anzeigen'; toggle.setAttribute('aria-pressed', 'false'); say(''); area.focus();
        }).catch(function () { say('Vorschau nicht möglich. Bleibe in der Markdown-Ansicht.'); }).then(function () { toggle.disabled = false; });
      }
    });
    if (form) form.addEventListener('submit', function () { sync(); dirty = false; });
    window.addEventListener('beforeunload', function (e) { if (dirty) { e.preventDefault(); e.returnValue = ''; } });
    src.addEventListener('input', function () { dirty = true; });
    src.hidden = true; area.hidden = false; saved = md(); void saved;
    // Schmale Bildschirme: Angaben zum Artikel eingeklappt, der Text steht im Vordergrund
    var meta = form && form.querySelector('details.rv-meta');
    if (meta && window.matchMedia('(max-width: 79.99rem)').matches) meta.open = false;
  }
  document.addEventListener('DOMContentLoaded', function () { if (!window.BSMd) return; document.querySelectorAll('[data-wysiwyg]').forEach(init); });
})();
