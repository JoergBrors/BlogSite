# ADR-UX-012 – Einstellungsseite: Karten, Auswahl statt Freitext

Status: angenommen (lokal umgesetzt, nicht deployt)

## Entscheidung
- `/admin/einstellungen` zeigt je Gruppe eine Karte (zwei Spalten ab etwa 50 rem, eine auf Mobilgeräten), Sprungleiste mit den Gruppen, Beschriftung über dem Feld, Hilfetext darunter (`aria-describedby`) und eine am unteren Rand angeheftete Speicherleiste mit der Bestätigung für riskante Änderungen. Nur Designtokens, keine Inline-Styles (CSP).
- Neue Gruppe „Öffentlicher Lese-MCP und Catalogs“ mit Schaltern, **Werkzeug- und Bereichsauswahl als Kontrollkästchen** (Typ `multi:`) und Zahlenfeldern mit Bereich (`min`/`max`). Kein Freitext.
- Serverseitig bleibt alles streng: Auswahl nur aus der Allowlist (Muster `^[a-z_]{1,30}$`, keine Doppelten), alles angehakt = leer (= alles erlaubt), nichts angehakt = `none` (Bereiche: Fehler, mindestens einer), Zahlen nur Ziffern im Bereich (`Settings::RANGES`). Nicht gesendete Auswahlfelder bleiben unverändert (`<KEY>__sent`).

## Betroffene ADRs
ADR-UX-001 (Admin-Shell), ADR-PUBLIC-011 (Einstellungen des Lese-MCP), DESIGN-ACCEPTANCE: Prüfung Desktop/Mobile, Tastatur, Kontrast per Token-Lint; Sichtprüfung nur im Dev-Server (Edge, dunkel, 1440 px und 390 px), nicht auf echten Geräten.

## Tests
`PublicApiTest` (Auswahl, Bereiche, Zahlen, unbekannte Werte, nicht gesendet), `python tools/lint-tokens.py`.
