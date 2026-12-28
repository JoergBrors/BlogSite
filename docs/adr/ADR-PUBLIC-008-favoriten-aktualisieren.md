# ADR-PUBLIC-008: Favoriten (lokal) und Aktualisieren in der PWA

Status: angenommen (ausdrücklich vom Betreiber beauftragt)

## Entscheidung
- Favoriten liegen ausschließlich im Browser (`localStorage`, höchstens 200, nur Pfade `/blog|recherche|outside/<slug>`); nichts geht zum Server, kein Konto nötig. Stern-Schaltfläche am Artikel, Seite `/favoriten`, Eintrag in der Navigation. Geräteübergreifende Favoriten sind bewusst nicht Teil dieser Entscheidung (würde Konto und Speicherung erfordern).
- Aktualisieren: Schaltfläche in der Listenkopfzeile und, in der installierten PWA (`display-mode: standalone`), ein schwebender Knopf auf jeder Seite; auf Touchgeräten zusätzlich Ziehen am Seitenanfang (Schwelle 80 px, nur wenn der Scrollbereich oben steht, nie in Dialogen/Formularen/Editoren). Aktualisieren lädt die aktuelle öffentliche Seite am HTTP-Cache vorbei neu, behält die Scrollposition, löscht den Vorab-Ladespeicher und stößt die Service-Worker-Aktualisierung an; auf nicht öffentlichen Seiten gilt ein normales Neuladen.
- Tastatur/Screenreader: echte Buttons mit Beschriftung, `aria-pressed`, Hinweis „Zum Aktualisieren ziehen“; Reduced-Motion ohne Drehanimation.

## Tests
JS-Syntaxprüfung, Sichtprüfung; Texte in `src/Lang`.
