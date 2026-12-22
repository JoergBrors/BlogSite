# ADR-UX-010: Archiv mit gzip-Paketen

Status: angenommen (auf Nutzerwunsch)

## Entscheidung
- Eigener Reiter „Archiv“ (`/workspace/archiv`) in der Redaktion: alle archivierten Artikel und Entwürfe mit Größe (gzip/roh), Paket-Download (`.json.gz`), Versionen und „Zurückholen“ (Artikel, nur Rolle Veröffentlichen).
- Beim Archivieren (Artikel-Archivierung und Archivieren über den Entwurf) legt `Editorial\Archive` Versionstexte, Medien (base64) bzw. Entwurfsdaten (Klartext oder age-Chiffrat) als gzip-JSON mit SHA-256 in `archive_items` ab (Migration 034, additiv) und leert die Originalspalten (`article_versions.body_md`, `media.data`, `drafts.body_plain/ciphertext`). Zurückholen prüft die Prüfsumme und stellt wieder her. Die Versionsansicht liest archivierte Texte aus dem Paket.
- Keine eigene Kryptografie: verschlüsselte Entwürfe bleiben Chiffrat, nur komprimiert. Bereits komprimierte Bilder sparen kaum Platz; der Gewinn liegt bei Texten.
- Archivierte Entwürfe lassen sich nicht zurückholen (Daten bleiben im Paket abrufbar).

## Tests
`PublishingTest::testArticleCanBeArchivedAndReactivatedByPublisherOnly`.
