# ADR-010 – Navigationszustand

Status: Verbindlich / akzeptiert
Datum: 2026-12-17
Priorität: P0

## Kontext

BlogSite benötigt eine schnelle, adaptive und Apple-inspirierte Weboberfläche für Desktop und mobile PWA.

## Entscheidung (MUSS)

Home öffnet direkt Startseite; Zurück vorherige Ansicht; Artikelwechsel erhält Suchkontext. Browser-Zurück/Vorwärts stellt Navigationszustand wieder her. Stabile Artikel-Direktlinks; Reload stellt URL-Zustand wieder her. Suchbegriff, Filter, Bereich und Scrollposition beim Rückweg wiederherstellen.

## Abnahme

Home und Zurück getrennt aus Lesemodus testen; Direktlink, Reload und Browser-History prüfen.

## Konsequenzen

Abweichungen erfordern eine ausdrücklich genehmigte Folge-ADR; Abnahme vor Freigabe dokumentieren.

Rechtlicher Rahmen: [ADR Design-IP und Legal Compliance](ADR-Design-IP-and-Legal-Compliance.md) hat bei Konflikten Vorrang.
