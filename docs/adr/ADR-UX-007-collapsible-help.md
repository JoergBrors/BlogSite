# ADR-UX-007 – Hilfe im Admin-Bereich ist einklappbar
Status: angenommen auf Anweisung des Betreibers (2026-12-22); ergänzt ADR-UX-001 (Verwaltung) und ADR-014 (Barrierefreiheit)

## Kontext
Erklärtexte, Checklisten und Befehlsbeispiele machten Verwaltungsseiten lang und verdeckten Zustand und Listen (z. B. `/admin/azure`).

## Entscheidung
1. **Hilfe, Anleitungen, Checklisten und Befehlsbeispiele im Admin-Bereich stehen in `<details class="help"><summary>Hilfe: …</summary><div class="help-body">…</div></details>`** und sind standardmäßig eingeklappt.
2. Die Zusammenfassung benennt den Inhalt („Hilfe: Ablauf für Runtimes“), ist per Tastatur bedienbar (natives `details`), hat Fokusring und mindestens 44 px Höhe; kein JavaScript nötig.
3. **Nicht einklappen:** Zustand, Fehlermeldungen, Ergebnisse und Warnungen sowie Texte, ohne die eine Eingabe nicht verständlich ist (Feldbeschriftung, Pflichthinweis).
4. Lange Befehlsblöcke scrollen waagerecht im Hilfebereich (`pre` mit `tabindex="0"`).
5. Eine Abweichung erfordert eine eigene, ausdrücklich genehmigte ADR.

## Folgen
Umgestellt: `/admin/azure` und die langen Erklärabsätze von Einstellungen, MCP-Plattform, MCP-Quellen, Monitoring, System, Benutzer, Komponente- und Verbindungsdetail. Neue Hilfe folgt demselben Muster.
