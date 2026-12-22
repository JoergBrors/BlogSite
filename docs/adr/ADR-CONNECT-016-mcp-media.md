# ADR-CONNECT-016: Bilder über MCP

Status: angenommen (auf Nutzerwunsch)

## Entscheidung
- Neue MCP-Werkzeuge (Scope `drafts:write`, standardmäßig **nicht freigegeben**, Administrator schaltet sie unter MCP-Plattform ein): `media_upload` (JPEG/PNG/WebP, Base64, max. 2 MB, Alt/Urheber/Lizenz Pflicht), `media_list`, `article_set_cover_image`, `article_attach_media`.
- Bilder sind wie alle MCP-Eingaben **öffentlich freigegeben** und liegen in `mcp_media` (Migration 035; 14 Tage gültig, höchstens 20 offene je Besitzer, Besitzer-Isolation, gleiches Bild nicht doppelt). Prüfung durch `MediaValidator`.
- **Agenten/MCP veröffentlichen nie:** Zuordnung zu einem Slug ist nur ein Vorschlag. Auf der KI-Text-Freigabeseite wählt ein Mensch (Publisher) die Bilder; das Titelbild wird vorn, weitere Bilder hinten in den Text eingefügt, `Publishing::publishPlain` speichert sie mit Medien-Manifest. Übernommene Bilder werden aus `mcp_media` gelöscht.
- `McpServer::MAX_BODY` steigt von 64 KiB auf 3,2 MB (authentifiziert, ratenbegrenzt) für Base64-Uploads.

## Grenzen
Bilder werden bei der Freigabe eines KI-Textes (Aufgabe mit passendem Slug) übernommen; im Editor und in manuellen Entwürfen sind sie über den Bildpool nutzbar (ADR-UX-011).

## Tests
`McpMediaTest`.

## Ergänzung: ChatGPT-Dateiübergabe `media_upload_file`
- Das Werkzeug trägt `_meta: {"openai/fileParams": ["file"]}`; ChatGPT übergibt `file.download_url`, `file_id`, `mime_type`, `file_name` statt Base64. Base64 (`media_upload`) bleibt als Rückfall für andere MCP-Clients.
- **SSRF-Schutz (Server lädt eine fremd gelieferte Adresse):** nur https auf Port 443, keine Zugangsdaten in der URL, Host muss auf einer Allowlist stehen (Standard: oaiusercontent.com, openai.com, chatgpt.com, openaiusercontent.com und Unterdomänen; änderbar über `MCP_FILE_HOSTS`), Auflösung auf private/reservierte Adressen wird abgelehnt und die geprüfte IP per `CURLOPT_RESOLVE` festgenagelt (kein DNS-Rebinding), keine Weiterleitungen, Timeout 15 s, Abbruch über 2 MB. Danach gilt die gleiche Prüfung wie bei `media_upload` (Format nach Dateiinhalt, Pflichtangaben).
- Nicht belegt: Die tatsächlichen Download-Hosts von ChatGPT sind hier nicht verifiziert; schlägt der Abruf mit „Host nicht freigegeben“ fehl, den gemeldeten Host in `MCP_FILE_HOSTS` ergänzen. Ein echter Upload aus ChatGPT steht aus.

## Ergänzung: Diagnose `media_probe_file` und Server-Instructions
- `media_probe_file` (gleiche `file`-Definition mit `openai/fileParams`) lädt und prüft die Datei, **speichert nichts** und gibt die temporäre Adresse nie zurück. Antwort nennt die Stufe (`handoff`, `download`, `validation`, `done`), Dateiname, Host, Größe, erkannten Typ. So lässt sich ein ChatGPT-seitiger Übergabefehler (keine `download_url`) von einem Download-/Prüffehler unterscheiden.
- Die MCP-Instructions weisen den Client an, bei Chat-Bildern `media_upload_file` zu nutzen, Bilder nie aus der Darstellung zu rekonstruieren und Fehler nach Stufe zu melden.
