# ADR-CATALOG-020 – Host-gebundene API-Schlüssel am Agent (NVD)

Status: angenommen · Ergänzt ADR-CATALOG-016 und die Plattform-Grundsätze (Security by Default)

## Kontext
Die NVD-API erlaubt ohne Schlüssel etwa 5 Anfragen je 30 s (Lookup-Pause 7 s), mit Schlüssel etwa 50. Catalogs enthalten laut ADR-CATALOG-001 keine Zugangsdaten.

## Entscheidung
- Der Agent liest den Schlüssel aus seiner Umgebung (`agent.env`, Variable `NVD_API_KEY`) und sendet ihn als Header `apiKey` **ausschließlich** an `services.nvd.nist.gov` über https. Die Zuordnung Host → Variable ist im Agent fest verdrahtet (`agent/src/catalog/hostauth.mjs`); ein Catalog kann weder Variablennamen noch Header wählen (kein Abfließen anderer Variablen wie Provider-Schlüssel).
- Der Schlüssel wird nie geloggt, nie an den Server übertragen und nie in einem Catalog, Ergebnis oder Befehl gespeichert. Gültig ist nur die Form `[A-Za-z0-9-]{20,64}`.
- Bei Umleitung auf einen anderen Host wird der Header entfernt (`safeFetch`).
- Mit Schlüssel verkürzt der Agent die Lookup-Pause dieses Hosts auf höchstens 1,5 s; kürzere Vorgaben des Catalogs bleiben.
- Ohne Schlüssel ändert sich nichts.

## Abruflimits der NVD (Stand der Prüfung: nvd.nist.gov/developers/start-here)
- Ohne Schlüssel 5, mit Schlüssel 50 Anfragen je gleitendem 30-s-Fenster, gezählt je Schlüssel (alle Instanzen zusammen). Die NVD empfiehlt, zwischen Abrufen mehrere Sekunden zu pausieren; Antwort bei Überschreitung ist HTTP 429 (früher 403).
- Umsetzung: ohne Schlüssel 7 s Pause (Catalog-Vorgabe), mit Schlüssel 1,5 s (höchstens 20 je 30 s). Bei 429/403 hält der Lauf **sofort** an, sendet nichts erneut (kein Backoff-Wiederholen bei 429) und lässt die Kennungen offen; sie kommen beim nächsten Lauf dran. Je Lauf höchstens `maxPerRun` Abrufe (NVD-Quelle: 60).
- Aktuelle Zahlen der NVD vor Änderungen der Pausen erneut prüfen; mehrere Agents mit demselben Schlüssel teilen sich das Limit.

## Quellenhinweis (Nutzungsbedingungen)
Quellen können `attribution` (≤300 Zeichen, nur Text) und `terms_url` (https) tragen. Der Agent hängt die Hinweise aller aktiven Quellen der verwendeten Catalogs deterministisch an jeden Recherchebericht an („Quellen- und Lizenzhinweise“, ohne Dopplungen), nicht von der KI formuliert. Die NVD-Quelle im Template trägt: „This product uses the NVD API but is not endorsed or certified by the NVD.“ Offen: Hinweis auf der Seite „Datenquellen und Lizenzen“ und im Security-Radar-Bereich.

## Einrichtung
Zeile `NVD_API_KEY=<Schlüssel>` in die `agent.env` (Dev: `.dev/agent.env`; installiert: `C:\ProgramData\BlogSite Agent\agent.env`), Agent neu starten. Der Schlüssel gehört nicht ins Repository und nicht in den Chat.

## Hinweis Nutzungsbedingungen
Die NVD bittet um den sichtbaren Hinweis „This product uses the NVD API but is not endorsed or certified by the NVD.“ bei öffentlicher Nutzung der Daten; Umsetzung auf den Seiten ist ein eigener Schritt (Quellen-/Lizenzhinweise aus Catalog-Metadaten).

## Tests
`agent/test/lookup.test.mjs`: Host-Bindung, https-only, Formprüfung, Pause nur mit Schlüssel, Header im Abruf, kein Mitsenden bei Umleitung.
