# ADR-CONNECT-010 – Öffentlicher MCP-Endpunkt
Status: vorgeschlagen (2026-12-21); ergänzt ADR-GENERAL-USAGE, ADR-CONNECT-005

## Entscheidung
- `POST https://www.brors.org/mcp`: zustandsloses Streamable HTTP, nur JSON-Antworten, kein SSE, kein Dauerprozess (STRATO). Origin-/Host-Prüfung, `MCP-Protocol-Version`, Rate-Limit, Audit ohne Inhalte.
- **Eingaben sind öffentlich freigegeben**: Nutzdaten liegen im Auftrag in MariaDB, die Queue enthält nur neutrale Metadaten und die Job-ID. Private Inhalte laufen nie über MCP.
- Lesewerkzeuge nur für veröffentlichte Artikel; Schreibwerkzeuge erzeugen Jobs (Entwurf, Revision, Quelle, Thema, Prüfanfrage). **Nie**: veröffentlichen, löschen (Standard gesperrt), Rollen, Sicherheitsrichtlinien, Zugangsdaten.
- Ergebnisse verschlüsselt der Agent mit vorhandenen age-Empfängerschlüsseln; `job_get_result` liefert nur neutrale IDs/Status. Ein Mensch übernimmt und veröffentlicht.
- Protokolladapter minimal in PHP, Version vor Umsetzung gegen die Spezifikation geprüft und dokumentiert.

## Tests
Protokoll-/Werkzeugtests (PHPUnit), E2E `tests/e2e/mcp-endpoint.mjs`; reale Clients praktisch prüfen.

## Nachtrag 2026-12-23: Authorization-Header auf Shared-Hosting
Auf STRATO erreichte der `Authorization: Bearer …`-Header PHP nicht zuverlässig (Dev-Server `php -S` zeigt das Problem nicht). Abhilfe: `public/.htaccess` reicht den Header als `HTTP_AUTHORIZATION` durch, der Endpunkt liest zusätzlich `REDIRECT_HTTP_AUTHORIZATION` und `getallheaders()`, und das Audit unterscheidet `no_authorization_header`, `bad_scheme` und `invalid_token`. Test: `tests/e2e/htaccess.sh` (Wegwerf-Apache).
