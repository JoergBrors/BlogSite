# ADR-UX-011: Bilder im Editor und in manuellen Entwürfen

Status: angenommen (auf Nutzerwunsch)

## Entscheidung
- Werkzeugleiste „Bild“: Auswahl aus dem Bildpool (eigene Uploads, MCP-Bilder) oder Upload im Browser (`POST /workspace/bilder`, JPEG/PNG/WebP, max. 2 MB, Alt/Urheber/Lizenz Pflicht, Rate-Limit). Pool = `mcp_media` (Besitzer `user:…` oder `mcp:…`, 14 Tage gültig).
- Im Text steht `![Alt](media/<sha256>.<ext>)` in eigenem Absatz; der Editor zeigt das Bild über `/workspace/bild/<sha>` (nur Autorenrollen, `sandbox`-CSP) und wandelt es beim Speichern zurück.
- Enthält ein Klartext-Entwurf Bilder, speichert `drafts.body_plain` das Veröffentlichungspaket (Bundle-JSON). Prüfsumme, Vier-Augen-Freigabe, Veröffentlichung und Artikelbearbeitung (Bilder des Artikels werden aus `media` übernommen) nutzen dafür unverändert `Publishing::packageHash/publish`. Der Editor arbeitet mit dem Markdown (`Editorial\DraftMedia::split/compose`). Prüfer sehen Text und Bilder der freigegebenen Fassung.
- Externe Bild-Adressen bleiben verboten; unbekannte oder abgelaufene Pool-Bilder werden beim Speichern abgelehnt.

## Grenzen
Verschlüsselte Entwürfe (Autoren-App) bleiben wie bisher Paket-Upload. Kein Zuschneiden/Skalieren im Browser.

## Tests
`McpMediaTest::testManualDraftWithPoolImageBecomesApprovablePackage`.
