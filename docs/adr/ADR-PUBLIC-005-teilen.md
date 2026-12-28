# ADR-PUBLIC-005 – Artikel und markierte Abschnitte teilen

Status: angenommen (Slice 1 der Public-Experience-Planung)

## Entscheidung
- Der Reader hat in der Toolbar die Schaltfläche „Teilen“ (nur mit JavaScript sichtbar). Ohne Auswahl teilt sie den Artikel (System-Teilen, sonst Link kopieren). Mit noch bestehender Textauswahl teilt sie den Abschnitt.
- Markiert man im Artikeltext mindestens 8 Zeichen, erscheint eine Leiste: **Link zum Abschnitt kopieren**, **Zitat kopieren**, **Teilen …** (Web Share API, nur wenn vorhanden). Auf Touch-Geräten und schmalen Fenstern sitzt die Leiste unten über der Tab-Leiste (≥ 44 px), sonst über der Auswahl. Esc schließt sie.
- Abschnittslinks verwenden Textfragmente (`#:~:text=`): kurze Auswahl ganz, lange als `Anfang,Ende` (je 5 Wörter). `-`, `,`, `&` werden maskiert. Auswahlen über mehrere Blöcke werden auf den ersten Block gekürzt, weil Fragmente keine Blockgrenzen überspannen. Browser ohne Textfragmente öffnen den Artikel normal.
- Die Adresse stammt aus der konfigurierten `APP_URL` (validiert), nie aus dem Host-Header; ohne gültige `APP_URL` bleibt sie relativ.

## Datenschutz und Barrierefreiheit
Alles läuft im Browser. Es wird nichts an den Server gesendet, gespeichert oder gezählt. Ergebnisse werden in einer Live-Region angesagt. Tastatur: Text markieren (Umschalt+Pfeile), dann die Toolbar-Schaltfläche „Teilen“ benutzen.

## Grenzen
Textfragmente funktionieren in Chromium, Safari ab 18.2 und Firefox ab 131. Kopieren braucht die Zwischenablage-API (sichere Umgebung); sonst wird der Text als Mitteilung angezeigt.

## Tests
`tests/js/share.test.mjs` (Fragmentbildung, Escaping, Blockgrenzen, Zitat), `tests/Unit/ShareRenderTest.php` (Adresse/Titel/Leiste im Artikel, Host-Header ohne Wirkung). Im Browser (Auswahlverhalten, Positionierung) noch nicht gesehen.
