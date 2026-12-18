# ADR-014 – Barrierefreiheit

Status: Verbindlich / akzeptiert
Datum: 2026-12-17
Priorität: P0

## Kontext

BlogSite benötigt eine schnelle, adaptive und Apple-inspirierte Weboberfläche für Desktop und mobile PWA.

## Entscheidung (MUSS)

WCAG 2.2 AA als Ziel; semantisches HTML, Kontrast, Screenreader, sichtbarer Fokus, Tastatur, reduzierte Bewegung. Bei reduzierter Transparenz/erhöhtem Kontrast deckende Alternative. Bei 200 % Zoom bedienbar.

## Abnahme

Manuelle Tastatur- und Screenreader-Tests, Kontrastprüfung, Zoom und Reflow gemäß WCAG 2.2 AA.

## Konsequenzen

Abweichungen erfordern eine ausdrücklich genehmigte Folge-ADR; Abnahme vor Freigabe dokumentieren.

Rechtlicher Rahmen: [ADR Design-IP und Legal Compliance](ADR-Design-IP-and-Legal-Compliance.md) hat bei Konflikten Vorrang.
