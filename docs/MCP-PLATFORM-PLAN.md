# MCP-Plattform – Anforderungs- und Implementierungsmatrix

Stufen: dokumentiert · implementiert · getestet (automatisiert) · praktisch geprüft · produktiv. Ehrlicher Stand je Slice.

| Slice | Inhalt | Stand |
|---|---|---|
| M0 | P0 Secret-Referenzen (`GOOGLE_API_KEY`), ADRs, Grundsätze | implementiert, getestet |
| M1 | Provider bearbeiten, Modell-Discovery (kostenloser Abruf, Befehl provider.models) | implementiert, getestet; Modelltest (kostenpflichtig) offen |
| M2 | Typabhängige Komponenten, Feed-Discovery (Migration 025) | offen |
| M3 | Ausgehendes MCP: Pagination, OAuth/PKCE, Fingerprint, Zugriffsklassen | offen |
| M4 | Azure-Grundlage (Migration 026), Mock-Azure | offen |
| M5 | Verarbeitungsgruppen, Jobzuverlässigkeit (Migration 027) | offen |
| M6 | Öffentlicher MCP-Endpunkt, OAuth/Tokens (Migration 028) | offen |
| M7 | Discovery-/Testsystem | offen |
| M8 | Management-Center-Navigation, Monitoring, Cockpit | offen |
| M9 | Setup Windows/Debian/Docker | offen |
| M10 | Doku, Support, Abnahme | offen |

Randbedingungen: keine Produktivbereitstellung, keine neuen Agent-Pakete, keine Azure-Ressourcen und keine echten Zugangsdaten ohne ausdrückliche Freigabe. ADRs: CONNECT-010..012, INFRA-008/009, PLATFORM-011/012.
