# ADR-016 – PWA und Datenschutz

Status: Verbindlich / akzeptiert
Datum: 2026-12-17
Priorität: P0

## Kontext

BlogSite benötigt eine schnelle, adaptive und Apple-inspirierte Weboberfläche für Desktop und mobile PWA.

## Entscheidung (MUSS)

Nur zuvor erfolgreich gecachte öffentliche Inhalte offline verfügbar machen; Offline-Status sichtbar und Navigation funktionsfähig. Admin, Entwürfe, Zugangsdaten, private Anhänge und private Daten niemals im Service-Worker-Cache.

## Abnahme

Cache Storage online/offline nach öffentlichen und privaten Zugriffen prüfen; keine privaten Routen in Cache-Allowlist.

## Konsequenzen

Abweichungen erfordern eine ausdrücklich genehmigte Folge-ADR; Abnahme vor Freigabe dokumentieren.

Rechtlicher Rahmen: [ADR Design-IP und Legal Compliance](ADR-Design-IP-and-Legal-Compliance.md) hat bei Konflikten Vorrang.
