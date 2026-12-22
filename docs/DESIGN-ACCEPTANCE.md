# Verbindliche Design-Abnahme

Vor Freigabe alle relevanten Kriterien nachweisen. Der automatisierbare Teil läuft lokal in Chromium (`tests/e2e/acceptance.mjs`, `security.mjs`, `smoke.mjs`); Ergebnisse und offene manuelle Punkte stehen in [ACCEPTANCE-REPORT.md](ACCEPTANCE-REPORT.md). Die Kästchen unten bleiben **ungeprüft**, bis auch der manuelle Teil (Screenreader, Safari/Firefox, echte Geräte, Designreview) erledigt ist.

- [ ] ADR-001 Apple Human Interface Guidelines: Designreview gegen https://developer.apple.com/design/human-interface-guidelines/
- [ ] ADR-002 Liquid Glass: Kontrast in hell/dunkel, ohne Blur und bei reduzierter Transparenz prüfen. https://developer.apple.com/design/human-interface-guidelines/materials
- [ ] ADR-003 Desktop-Arbeitsbereich: Alle drei Bereiche prüfen; Artikelwechsel ohne Scrollen zum Artikelanfang. https://developer.apple.com/design/human-interface-guidelines/sidebars
- [ ] ADR-004 Minimale Mauswege: Klickpfade aus langem Artikel messen; keine Rückkehr zum Seitenanfang erforderlich. Mauswege zusätzlich praktisch überprüfen; noch kein numerischer Distanzgrenzwert festgelegt.
- [ ] ADR-005 Tastaturbedienung: Alle Hauptpfade ausschließlich per Tastatur testen; Browserfunktionen respektieren und sichtbare Suchalternative anbieten.
- [ ] ADR-006 Mobile Navigation: Home führt direkt zur Startseite, auch aus Lesemodus; alle vier Tabs testen. https://developer.apple.com/design/human-interface-guidelines/tab-bars
- [ ] ADR-007 Mobiler Artikelwechsel: Öffnen, Filtern, Wechseln und Schließen per Touch und Tastatur; Fokus wiederherstellen.
- [ ] ADR-008 Adaptive Bildschirmarchitektur: Fenster an allen Breakpoints verkleinern/vergrößern, Zustände behalten; schmale Desktopfenster und Zoom testen.
- [ ] ADR-009 Zentraler Suchprompt: Suchbegriff, Themenfilter und Treffer beim Öffnen und Zurück erhalten. https://developer.apple.com/design/human-interface-guidelines/search-fields
- [ ] ADR-010 Navigationszustand: Home und Zurück getrennt aus Lesemodus testen; Direktlink, Reload und Browser-History prüfen.
- [ ] ADR-011 Lesemodus: Lange Artikel, Code und Tabellen auf Desktop/Mobile sowie bei Zoom prüfen.
- [ ] ADR-012 Design-Tokens: Keine verstreuten individuellen Farb- und Abstandswerte ohne Begründung; reduzierte Bewegung respektieren.
- [ ] ADR-013 Hell- und Dunkelmodus: Systemwechsel und manuelle Auswahl einschließlich Reload prüfen.
- [ ] ADR-014 Barrierefreiheit: Manuelle Tastatur- und Screenreader-Tests, Kontrastprüfung, Zoom und Reflow gemäß WCAG 2.2 AA.
- [ ] ADR-015 Performance vor Effekten: Core Web Vitals unter dokumentierten Bedingungen messen; reale Felddaten wenn verfügbar (75. Perzentil).
- [ ] ADR-016 PWA und Datenschutz: Cache Storage online/offline nach öffentlichen und privaten Zugriffen prüfen; keine privaten Routen in Cache-Allowlist.
- [ ] ADR-UX-006 Dialoge als Überlagerung (MUSS): Eingaben und Bestätigungen der Verwaltung öffnen modal; Titel, Schließen, Abbrechen, Escape, Fokus beim Öffnen/Schließen, Hintergrundklick, Bottom Sheet mobil, Betrieb ohne JavaScript (`:target`) per Tastatur und Screenreader prüfen.
- [ ] ADR-UX-007 Hilfe einklappbar (MUSS): Hilfetexte, Checklisten und Befehlsbeispiele im Admin-Bereich stehen in `details.help` (standardmäßig zu); Zustand und Fehler nie eingeklappt.

Testmatrix: Safari, Chromium und Firefox auf Desktop sowie iOS Safari/PWA und Android Chrome; schmale Fenster, große Monitore, Touch, Maus, Tastatur, hell/dunkel, Offline. Ergebnisse und Abweichungen im PR dokumentieren. Keine Freigabe bei unerfüllten MUSS-Kriterien. Automatische CI-Prüfung ist noch einzurichten (Skripte laufen bisher lokal: `npm run smoke|author|security|acceptance|agent|report` in `tests/e2e`).
