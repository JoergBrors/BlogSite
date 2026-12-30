# ADR-PUBLIC-012 – SEO-Grundlagen: Sprache, Titel, Autor, Bilder

Status: angenommen (lokal umgesetzt, nicht deployt)

## Entscheidung
- **Sprache:** Ohne ausdrückliche Wahl (`?lang=` oder Cookie `bs_lang`) erscheint die Oberfläche eines Artikels in dessen Sprache (nicht nach `Accept-Language`/`APP_LANG`). Damit sehen Suchmaschinen und Erstbesucher nie eine fremdsprachige Oberfläche zum Text; `<html lang>`, `Content-Language` und `og:locale` folgen. Wählt jemand bewusst eine andere Oberfläche, trägt der Artikel `lang` auf dem `<article>`. Bei vorhandenen Übersetzungen kommt zusätzlich `hreflang="x-default"`.
- **Startseite:** Titel „Technischer Blog und KI-Recherchen · BlogSite“ (statt „Home“), Beschreibung unverändert.
- **Autor:** Einstellungen `SITE_AUTHOR` (Anzeigename) und `AUTHOR_SAMEAS` (bis zu 5 https-Profile, streng geprüft). `BlogPosting` und `WebSite` enthalten `author`/`publisher` als `Person` mit `sameAs`. Keine Kontaktdaten, keine IDs.
- **Bilder:** `og:image` und JSON-LD `image` = erstes eigenes Bild des Artikels (`/media/<sha>.<ext>`), sonst `/assets/img/og-default.png` (1200×630, erzeugt von `tools/make-icons.php`); `twitter:card` = `summary_large_image`.
- **H1:** siehe ADR-UX-013. `www` → Hauptdomain leitet der Hoster um (Prüfung in `tools/check-webroot.sh`).

## Nicht Teil davon / manuell
Search-Console-/Bing-Verifizierung (Aufgabe des Betreibers, keine Geheimnisse im Code), eigene Autorenseite, Sitemap-Sprachvarianten.

## Tests
`DiscoveryTest` (Bildwahl, Autor, Locale nach Artikelsprache, https-Liste), Dev-Server-Stichproben mit `Accept-Language: en`. Nicht geprüft: Darstellung in Suchmaschinen/Social-Vorschau, Artikel mit eigenem Bild (im Bestand keiner).
