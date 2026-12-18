# ADR-002 – Liquid Glass

Status: Verbindlich / akzeptiert
Datum: 2026-12-17
Priorität: verbindlich

## Kontext

BlogSite benötigt eine schnelle, adaptive und Apple-inspirierte Weboberfläche für Desktop und mobile PWA.

## Entscheidung (MUSS)

Sidebar, Suchfenster, Tab-Bar, Kontextmenüs und Werkzeugleisten als funktionale Glasebenen; Artikel, Markdown, Code und Tabellen deckend, Karten überwiegend deckend. Keine verschachtelten Glasebenen; deckender Fallback ohne backdrop-filter.

## Abnahme

Kontrast in hell/dunkel, ohne Blur und bei reduzierter Transparenz prüfen. https://developer.apple.com/design/human-interface-guidelines/materials

## Konsequenzen

Abweichungen erfordern eine ausdrücklich genehmigte Folge-ADR; Abnahme vor Freigabe dokumentieren.

Rechtlicher Rahmen: [ADR Design-IP und Legal Compliance](ADR-Design-IP-and-Legal-Compliance.md) hat bei Konflikten Vorrang.
