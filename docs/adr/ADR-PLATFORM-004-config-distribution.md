# ADR-PLATFORM-004 – Konfigurationsverteilung
Status: vorgeschlagen (2026-12-20), ergänzt ADR-AGENT-003; siehe ADR-PLATFORM-001

## Entscheidung
1. Die Verteilung nutzt `POST /api/connect/agent/sync` (Connect-API 2, additive Felder). Request: `config{applied_version,checksum,state,error}` und `capabilities`; Antwort: `desired{version,checksum,package}`, nur bei Abweichung oder auf Anforderung (`full`).
2. Das Paket ist kanonisches JSON (sortierte Schlüssel), enthält **keine Secrets, Schlüssel oder privaten Inhalte** und ist an die Verbindung gebunden (Verbindungs-ID im Paket).
3. Die Runtime lehnt ab: Versionen ≤ angewendet (Downgrade/Replay), falsche Prüfsumme, falsche Verbindungs-ID, ungültige Definitionen. Anwendung atomar in einer Transaktion; bei Fehler bleibt die letzte gültige Version aktiv, der Fehler wird gemeldet.
4. Kein Signaturschlüssel auf STRATO. Schutz gegen einen kompromittierten Server: zertifikatsgebundener TLS-Kanal, lokale Vertrauensrichtlinie (ADR-PLATFORM-009), keine verteilte Programmlogik.
5. Ältere Server ohne diese Funktion: Die Runtime arbeitet wie bisher mit lokaler Konfiguration.
