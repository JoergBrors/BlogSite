# ADR-015 – Performance vor Effekten

Status: Verbindlich / akzeptiert
Datum: 2026-12-17
Priorität: verbindlich

## Kontext

BlogSite benötigt eine schnelle, adaptive und Apple-inspirierte Weboberfläche für Desktop und mobile PWA.

## Entscheidung (MUSS)

Zielwerte LCP ≤2,5 s, INP ≤200 ms, CLS ≤0,1; visuelle Rückmeldung ≤100 ms. Keine permanenten Hintergrundanimationen, unnötigen 3D-Effekte oder großen Animationsbibliotheken. Keine Node.js-Laufzeit auf STRATO.

## Abnahme

Core Web Vitals unter dokumentierten Bedingungen messen; reale Felddaten wenn verfügbar (75. Perzentil).

## Konsequenzen

Abweichungen erfordern eine ausdrücklich genehmigte Folge-ADR; Abnahme vor Freigabe dokumentieren.

Rechtlicher Rahmen: [ADR Design-IP und Legal Compliance](ADR-Design-IP-and-Legal-Compliance.md) hat bei Konflikten Vorrang.
