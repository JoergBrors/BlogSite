# ADR-UX-013 – Dokument-Scroll, H1 und Reflow im Shell-Modus

Status: angenommen (lokal umgesetzt, nicht deployt)

## Befunde und Entscheidung
- **UI-001 äußerer Dokument-Scroll (ab 768 px):** Absolut positionierte Hilfselemente (`.sr-only`-Label, Honeypot `.hp` der Abo-Box am Artikelende) hatten keinen Positionierungskontext und verlängerten das Dokument; neben dem inneren Scroll von `.reader` gab es einen zweiten. `.list` und `.reader` sind im Shell-Modus jetzt `position: relative`. Mobil (< 768 px) bleibt das native Dokument-Scrollen.
- **UI-005 H1:** Genau eine H1 je Seite. Die Listenüberschrift ist auf Übersichten die H1 (neben einem Artikel H2); eine führende H1 im Artikeltext, die dem Titel entspricht, entfällt beim Rendern (`View::proseHtml`), andere H1 im Text werden H2. Der gespeicherte Text bleibt unverändert.
- **UI-002 Navigation:** In der Schiene (768–1023 px) stehen die Sprachknöpfe untereinander, kein horizontaler Überlauf.
- **Reflow (UI-008/010):** Die Kopfleiste der Startseite bricht bei < 360 px um, kein horizontaler Überlauf bei 320 px (WCAG 1.4.10).
- **UI-003/004 geprüft, kein Änderungsbedarf gefunden:** Ergebniszeile bleibt `role=status` und stimmt mit dem Filter überein, die Kopfzeile ändert beim Filtern ihre Höhe nicht.
- **UI-007 Suchdialog und UI-002 Navigation (Nachtrag nach Live-Prüfung):** Gegen die Produktion (viele Treffer und Themen) zeigten R05/R07 zwei Fehler, die der Dev-Bestand mit 3 Artikeln verdeckt hatte: Der Suchdialog ragte um 22 px unter das Fenster (Oberkante `max(space-5, 10dvh)` plus volle Höhe) und die Navigation lief bei langen Themen horizontal über. Jetzt: `max-height: 100dvh − Oberkante − space-4`, Themenspalte `minmax(0,1fr)` mit Umbruch, `overflow-x: hidden`. R05/R07 füllen den Dev-Bestand synthetisch (30 lange Themen, 40 Treffer) und schlagen mit dem alten CSS fehl.
- **Nicht umgesetzt:** Lesefokus-Schaltfläche und Inhaltsverzeichnis (UI-006), Themenliste/Metadaten-Priorisierung (UI-009) – optionale Kleinschritte, eigener Schritt.

## Betroffene ADRs
ADR-UX-001 (Shell), ADR-UX-012 (Einstellungsseite, getrennt), DESIGN-ACCEPTANCE (Desktop/Mobile). Echte iPhone-/Safari-Abnahme steht aus.

## Tests
`tests/e2e/ui-scroll.mjs` (UI-R01…R08, nur öffentliche Seiten, Dev-Server), `tests/Unit/ProseHtmlTest.php`, `python tools/lint-tokens.py`.
