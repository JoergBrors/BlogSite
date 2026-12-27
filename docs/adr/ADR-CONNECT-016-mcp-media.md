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

## Ergänzung: Medien-Widget (MCP Apps)
- Drei Übertragungswege: (1) native Dateiübergabe `media_upload_file` (`openai/fileParams`), (2) **Widget** `media_select` → Ressource `ui://blogsite/media-widget.html` (`text/html;profile=mcp-app`, `resources/list`/`resources/read`, nur sichtbar bei freigegebenem `media_select`), (3) Base64 `media_upload`.
- Hilfswerkzeuge `media_probe_widget` (prüft, speichert nichts) und `media_upload_widget` (importiert) tragen `_meta.ui.visibility: ["app"]`; **die Sichtbarkeit ersetzt keine Autorisierung**: Token-Scope `drafts:write`, Admin-Freigabe und Besitzerprüfung gelten unverändert. Beide verwenden dieselbe `McpMedia`-Verarbeitung wie `media_upload_file` (HTTPS, Host-Allowlist, IP-/Rebinding-Schutz, keine Weiterleitungen, 2 MB, Inhaltsprüfung); die Adresse wird nie ausgegeben, gespeichert oder protokolliert.
- Idempotenz: dasselbe Bild (SHA-256) desselben Besitzers liefert dieselbe `mediaId` (`duplicate: true`); `idempotencyKey` wird entgegengenommen, die Wiederholungssicherheit beruht auf dem Inhalts-Hash.
- Fehlercodes: FILE_API_UNAVAILABLE, FILE_SELECTION_CANCELLED, FILE_URL_UNAVAILABLE (Widget); FILE_URL_NOT_ALLOWED, FILE_URL_EXPIRED, FILE_DOWNLOAD_FAILED, FILE_TOO_LARGE, UNSUPPORTED_MIME_TYPE, INVALID_IMAGE, MISSING_ATTRIBUTION, QUOTA_EXCEEDED, ACCESS_DENIED (Server); Zuordnungsfehler meldet das Widget als MEDIA_ASSIGNMENT_FAILED. Diagnosezeile im Log: Correlation-ID, Werkzeug, Schritt, Größe, MIME, Ergebnis, Dauer (keine Adresse).
- Nicht umgesetzt: Entfernen von EXIF/GPS-Metadaten (keine Bildbibliothek-Neukodierung; Bilder werden unverändert gespeichert – Hinweis an Autoren, vor dem Upload zu bereinigen).
- Nicht belegt: Verhalten im echten ChatGPT-Client (Widget-Anzeige, `selectFiles`, `getFileDownloadUrl`, Bridge-Nachrichten); die Widget-Skriptlogik ist nicht automatisiert im Browser getestet.

## Korrektur: Widget-Timeout in ChatGPT („Zeitlimit für diese App überschritten“)
- Befund (Audit-Log, 23.12.2026 00:06 UTC): `media_select` und `resources/read` liefen serverseitig erfolgreich; der Fehler lag im Widget. Ursache: Der MCP-Apps-Handshake (`ui/initialize` → Antwort → `ui/notifications/initialized`) wurde übersprungen, sobald `window.openai.callTool` existierte; der Host wartete vergeblich.
- Korrektur: Der Handshake läuft immer (Protokollversion 2025-11-21, Zeitlimit 8 s, danach Weiterbetrieb), Host-Anfragen (`ping`, `ui/resource-teardown`) werden beantwortet, `ui/notifications/size-changed` wird gesendet; die Statuszeile zeigt „Mit ChatGPT verbunden“. Das offizielle SDK wird bewusst nicht eingebunden (kein Bundle/CDN nötig; die Bridge ist die dokumentierte JSON-RPC-Schnittstelle).
- Geprüft: simulierter Host (Node) – Handshake-Reihenfolge, Ping-Antwort und Größenmeldung korrekt. Nicht geprüft: echter ChatGPT-Client.

## Stand nach dem ChatGPT-Test (23.12.2026)
- Das Widget wird jetzt angezeigt und vorbelegt (Handshake-Korrektur). ChatGPT stellt im Widget aber **keine** `window.openai.selectFiles/uploadFile`-Funktion bereit (Meldung FILE_API_UNAVAILABLE). Der Diagnose-Bereich im Widget listet die tatsächlich vorhandenen `window.openai`-Eigenschaften und die Handshake-Antwort des Hosts.
- Rückfall im Widget: „Neue Datei hochladen“ liest das Bild lokal (FileReader, nur JPEG/PNG/WebP, max. 2 MB), prüft die Dateisignatur und überträgt es über `media_upload` direkt aus dem Widget (nicht durch das Sprachmodell). Die Library-Auswahl bleibt deaktiviert, solange der Host sie nicht anbietet.
- Die Phasen-Diagnose über `/mcp-widget-log` erreichte den Server aus ChatGPT nicht (vermutlich CSP des Widgets); sie wurde am 2026-12-27 samt Route und Beacon entfernt, nachdem der Weg stabil lief (die eigentliche Ursache der Verbindungsprobleme war der Handshake bzw. der nicht durchgereichte Authorization-Header).
