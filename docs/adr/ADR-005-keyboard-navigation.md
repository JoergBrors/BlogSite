# ADR-005 – Tastaturbedienung

Status: Verbindlich / akzeptiert
Datum: 2026-12-17
Priorität: P0

## Kontext

BlogSite benötigt eine schnelle, adaptive und Apple-inspirierte Weboberfläche für Desktop und mobile PWA.

## Entscheidung (MUSS)

Gesamte öffentliche Anwendung ohne Maus bedienbar. Cmd/Ctrl+K Suche (Browserkonflikte berücksichtigen), Pfeil hoch/runter in Trefferliste, Enter öffnen, Escape oberste Überlagerung schließen bzw. Lesemodus verlassen, Tab/Shift+Tab Fokus. Keine unerwarteten Aktionen bei Texteingabe. Sichtbarer Fokus und Wiederherstellung.

## Abnahme

Alle Hauptpfade ausschließlich per Tastatur testen; Browserfunktionen respektieren und sichtbare Suchalternative anbieten.

## Konsequenzen

Abweichungen erfordern eine ausdrücklich genehmigte Folge-ADR; Abnahme vor Freigabe dokumentieren.

Rechtlicher Rahmen: [ADR Design-IP und Legal Compliance](ADR-Design-IP-and-Legal-Compliance.md) hat bei Konflikten Vorrang.
