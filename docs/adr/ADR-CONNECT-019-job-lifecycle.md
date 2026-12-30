# ADR-CONNECT-019 – MCP-Auftragslebenszyklus: Verarbeitung, Prüfung, Veröffentlichung

Status: angenommen (lokal umgesetzt, nicht deployt)

## Problem
`job_get_result` meldete bei „done“ nur die Verarbeitung. Ob der Text geprüft, veröffentlicht oder abgelehnt wurde und unter welcher Adresse er steht, blieb offen; nach Bereinigung der Aufträge ging der Bezug verloren.

## Entscheidung
- **Verknüpfung:** Beim menschlichen Veröffentlichen (`PlainReview::publish`) wird der Auftrag in `mcp_job_publications` mit Artikel, Adresse, Bereich, Sprache und Version festgehalten (Migration 062). Nur Metadaten, nie Text; die Tabelle hängt nicht per Fremdschlüssel am Auftrag und überlebt dessen Bereinigung. Agenten und MCP veröffentlichen weiterhin nie.
- **Statusmodell** (nur für den Besitzer, `job_get_status`/`job_get_result`): `processingStatus` queued|running|result_received|done|failed; `reviewStatus` none|draft_ready|in_review|approved|rejected; `publicationStatus` not_published|published|withdrawn; `publicAvailability` pending|verified|unavailable (aus dem Datenbankstand, kein HTTP-Abruf); `article` {slug, area, lang, publishedVersion, publishedAt, publicUrl, superseded}. „done“ bedeutet nur „verarbeitet“.
- **Überholt:** Veröffentlicht ein späterer Auftrag denselben Artikel, gelten frühere Aufträge als `superseded`. Abgelehnte Ergebnisse erscheinen nie öffentlich.
- **Idempotenz:** `mcp_jobs.payload_hash` (SHA-256 über Operation, Komponente, Nutzdaten). Gleiche Kennung + gleicher Inhalt ⇒ vorhandener Auftrag, gleiche Kennung + anderer Inhalt ⇒ Fehler `idempotency_conflict`; eine Änderung oder Überarbeitung braucht eine neue Kennung.
- **Fehlercodes:** Werkzeugfehler liefern `structuredContent.error {code, message}`: `invalid_argument`, `not_found` (auch für fremde Aufträge, nicht unterscheidbar), `idempotency_conflict`. Interne IDs werden nicht ausgegeben.

## Abgrenzung
Kein Klartext auf dem Host über das bisherige Maß hinaus; keine neue Berechtigung. Alte Aufträge ohne Prüfsumme verhalten sich wie bisher.

## Tests
`PlainReviewTest` (Lebenszyklus, Rücknahme, bereinigter Auftrag, abgelehnt, überholt, Idempotenz), `McpPlatformTest`, `JobsTest`. Nicht mit echten MCP-Clients und nicht gegen Produktion geprüft.
