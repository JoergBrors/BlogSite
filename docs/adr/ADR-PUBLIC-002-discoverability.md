# ADR-PUBLIC-002 – Öffentliche Auffindbarkeit: Sitemap, Feeds, Metadaten

Status: angenommen (Slice 3 der Public-Experience-Planung)

## Entscheidung
- Eine gemeinsame Projektion (`Discovery::published`): ausschließlich `status='published'` und `is_test_data=0`, feste Feldliste, gebundene Parameter, Obergrenzen. Entwürfe, archivierte Artikel, Testdaten und private Tabellen kommen nie vor. Outside gehört zur öffentlichen Auslieferung (Gesamtfeed, Sitemap), technische Feeds enthalten es nicht.
- Routen (öffentlich, ohne Anmeldung): `/robots.txt`, `/sitemap.xml`, `/feed.atom`, `/feed.xml` (RSS) sowie je Bereich `/blog|recherche|outside/feed.atom|xml`. ETag/304, `Cache-Control: public, max-age=300, must-revalidate`, Feed-Limit 50. Feeds haben stabile IDs (`tag:<host>,article:<id>`).
- `robots.txt`: öffentliche Seiten inklusive Outside crawlbar, geschützte Pfade und `/suche` gesperrt, Sitemap-Verweis. `SEO_NOINDEX=1` (Staging) sperrt alles – robots ist keine Zugriffskontrolle. Eine Crawler-/Trainings-Policy gibt es bewusst nicht (Entscheidung des Betreibers offen).
- Sitemap: Startseite, Bereichslisten, alle Artikel mit `lastmod` aus der tatsächlichen Version und `xhtml:link` für vorhandene Übersetzungen.
- Artikel-Head: individuelle Beschreibung (Summary, sonst Textanfang), Canonical, Open Graph/Twitter, `hreflang` (inkl. selbstreferenziell), JSON-LD `BlogPosting` + `BreadcrumbList`, Startseite `WebSite` (ohne SearchAction – Google hat die Sitelinks-Suchbox eingestellt). JSON-LD wird mit `JSON_HEX_TAG|JSON_HEX_AMP` serialisiert (kein Ausbruch aus dem Script-Block); als Datenblock vom `script-src 'self'` nicht berührt, kein `unsafe-inline`.
- Adressen stammen aus der validierten `APP_URL`; ohne gültige `APP_URL` entfallen absolute Canonical/OG/JSON-LD (kein Host-Header-Vertrauen). Suchseiten, `?q=`, Fehlerseiten und Offline-Seite erhalten `noindex,follow`.
- Sprachfassungen: Canonical/hreflang nutzen `?lang=<xx>` nur, wenn Übersetzungen existieren; sonst die schlichte Adresse.

## Tests
`tests/Unit/DiscoveryTest.php` (Sitemap/Feeds wohlgeformt trotz `</script>`/`&`, nur Veröffentlichtes, Outside nur im Gesamtfeed, robots, JSON-LD parsebar, noindex), Abruf am Testserver (200, ETag→304).

## Grenzen
Kein Cover-Bild/`og:image` (kein freigegebenes Titelbild im Modell). Keine Garantie für Indexierung, Ranking oder KI-Zitate. Bildmedien und Autorenangaben werden nicht erfunden.
