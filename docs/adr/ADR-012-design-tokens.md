# ADR-012 – Design-Tokens

Status: Verbindlich / akzeptiert
Datum: 2026-12-17
Priorität: verbindlich

## Kontext

BlogSite benötigt eine schnelle, adaptive und Apple-inspirierte Weboberfläche für Desktop und mobile PWA.

## Entscheidung (MUSS)

Zentrale CSS-Variablen: systemorientiertes Blau, dezentes Violett für Recherche; Abstände 4/8/12/16/24/32/48 px; Rundungen 8/16/24 px und Kapseln; Animation 150–250 ms, Fensterübergänge maximal 300 ms; Apple-Systemschrift mit plattformübergreifenden Fallbacks.

## Abnahme

Keine verstreuten individuellen Farb- und Abstandswerte ohne Begründung; reduzierte Bewegung respektieren.

## Konsequenzen

Abweichungen erfordern eine ausdrücklich genehmigte Folge-ADR; Abnahme vor Freigabe dokumentieren.

Rechtlicher Rahmen: [ADR Design-IP und Legal Compliance](ADR-Design-IP-and-Legal-Compliance.md) hat bei Konflikten Vorrang.
