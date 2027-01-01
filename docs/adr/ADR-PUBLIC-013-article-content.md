# ADR-PUBLIC-013 – Verlustfreier Artikelabruf (Public MCP, Public REST, geschützter MCP)

Status: angenommen (lokal umgesetzt und getestet; nicht deployt). Bezug: ADR-PUBLIC-003/011, ADR-CONNECT-014, ADR-SEC (Security by Default), Reuse First.

## Entscheidung
1. **Eine Implementierung**: `BlogSite\Content\ArticleContentService` (nur lesend) bedient `/api/public/posts/{area}/{slug}/…`, den Public MCP (`/mcp/public`) und den geschützten MCP. Sichtbarkeit, Formate, Cursor, Hashes, Abschnitte, Quellen und Medien existieren genau einmal. Keine LLM-Aufrufe, keine Schreibzugriffe, keine neue Tabelle, kein Dauerprozess.
2. **Formate**: `markdown` = `articles.body_md` unverändert (die bei der Freigabe festgelegte öffentliche Fassung ohne Frontmatter/Kommentare; nie aus HTML/Text rekonstruiert), `text` = Klartext aus `body_html`, `html` = bereinigtes `body_html`.
3. **Hashes** sind getrennt und unveränderlich definiert: `markdownHash`, `textHash`, `htmlHash` = SHA-256 über die vollständigen UTF-8-Bytes der ausgelieferten Darstellung; `sectionHash` = SHA-256 des Abschnitts-Markdown. Der frühere REST-Wert `content_hash` ist der `markdownHash` und bleibt unverändert. Manifest-/Freigabe-Hashes (Medienmanifest, ADR-CONNECT-014) werden nicht verändert oder umgedeutet.
4. **Maß**: Offsets und Längen in Unicode-Codepoints; Bytes getrennt (`totalBytes`). Keine Normalisierung (BOM, LF/CRLF, abschließende Zeilenumbrüche bleiben erhalten; `markdownInfo` weist sie aus). JSON-Escaping übernimmt der Transport; die Konkatenation der Seiten ergibt exakt die Darstellung. Kombinierende Zeichen können an einer Seitengrenze getrennt werden (Codepoint-Maß).
5. **Cursor**: HMAC-signiert (`APP_SECRET`), gebunden an Artikel, Sprache, Version, Format/Abschnitt und Inhalts-Hash. Bei jeder Fortsetzung wird erneut geprüft, dass der Artikel veröffentlicht ist (zurückgezogen ⇒ 404/nicht gefunden). Geänderter Inhalt ⇒ `cursor_stale` (HTTP 409), manipuliert/fremd ⇒ `cursor_invalid` (400).
6. **Abschnitte**: ATX-Überschriften außerhalb von Codeblöcken; stabile Kennung aus dem Überschriftentext (Duplikate `-2`, Vorspann `einleitung-vorspann`), `end` schließt Unterabschnitte ein. Setext-Überschriften zählen nicht.
7. **Caching**: REST liefert ETag, Last-Modified und bedingte Abrufe (304); Versions-/Hash-Abfrage ohne Inhalt. Hashes werden beim Lesen berechnet (SHA-256 über wenige hundert KB, ohne Persistenz); Rendering wird nicht wiederholt, weil `body_html` bei der Veröffentlichung gespeichert wird. HTTP-Kompression ist Sache des Hosts (nicht zugesichert).
8. **Public MCP bleibt read-only**: nur `article_get_content|outline|section|sources|media|version`. `article_get_delta` und eine öffentliche Versionshistorie sind bewusst **nicht** umgesetzt (P2; standardmäßig aus, bis eine öffentliche Historie ausdrücklich freigegeben wird).
9. **Revisionsschutz (geschützter MCP)**: `article_request_revision` akzeptiert `expectedVersion`, `expectedContentHash` (= `markdownHash`) und verlangt dann `idempotencyKey`. Abweichung ⇒ `version_conflict`, nichts wird angelegt. Eine vollständige Fassung (`markdown`) ohne Basisangabe wird abgelehnt (`revision_base_required`); reine Anweisungen ohne Basis bleiben als Kompatibilitätspfad möglich. Basis (`baseVersion`/`baseHash`) wird im Auftrag gespeichert und bei der Freigabe (Veröffentlichung) erneut gegen den veröffentlichten Stand geprüft. Veröffentlicht wird nie automatisch.

## Grenzen / bewusst offen
- Bereits heruntergeladene Inhalte sind nicht rückrufbar; öffentliche Caches (max-age 60) laufen ab, es gibt keinen aktiven Purge auf STRATO.
- Ältere Artikel, deren ursprüngliches Markdown nie gespeichert wurde, können nicht erkannt werden; `markdownInfo.source` nennt `published_body_md`.
- Rate Limit: bestehendes `pubapi`-Limit je Aufrufer; Größenlimit 40000 Codepoints je Seite.
- Reale Abnahme gegen eine Dev-Cloud-Instanz: **BLOCKED** (nicht verfügbar); lokal simuliert geprüft (siehe `docs/PUBLIC-CONTENT-ACCEPTANCE.md`).
