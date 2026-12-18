# ADR-008 – Adaptive Bildschirmarchitektur

Status: Verbindlich / akzeptiert
Datum: 2026-12-17
Priorität: verbindlich

## Kontext

BlogSite benötigt eine schnelle, adaptive und Apple-inspirierte Weboberfläche für Desktop und mobile PWA.

## Entscheidung (MUSS)

Nach verfügbarer Fensterbreite statt Gerätetyp: unter 768 px mobile Tab-Bar; 768–1023 px kompakte Tablet-Navigation; 1024–1279 px zwei Spalten mit einblendbarer Sidebar; ab 1280 px drei Spalten; ab 1920 px begrenzte Lesebreite. Werte sind Projektvorgaben.

## Abnahme

Fenster an allen Breakpoints verkleinern/vergrößern, Zustände behalten; schmale Desktopfenster und Zoom testen.

## Konsequenzen

Abweichungen erfordern eine ausdrücklich genehmigte Folge-ADR; Abnahme vor Freigabe dokumentieren.

Rechtlicher Rahmen: [ADR Design-IP und Legal Compliance](ADR-Design-IP-and-Legal-Compliance.md) hat bei Konflikten Vorrang.
