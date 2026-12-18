# Asset-Inventar (ADR Design-IP und Legal Compliance)

## Prüfung der Technikjournal-Vorlage

| Asset | Befund | Entscheidung |
|---|---|---|
| ui/icon-180/192/512.png | Herkunft ungeklärt | Nicht übernehmen; BDS-Icons neu erstellen |
| ui/icons.js (handgezeichnete SVG-Pfade) | Eigene Pfade, Lucide-ähnlich, Herkunft nicht belegt | Nicht übernehmen; eigene oder lizenzierte Icons |
| ui/flow.svg | Vorlagenspezifisch | Nicht übernehmen |
| app.css / app.js / sw-template.js | Vorlagencode | Nur Struktur und Logik als Vorbild, kein 1:1-Code |
| Schrift | System-Stack, keine Webfonts | BDS: `system-ui` |
| Beispielartikel | Beispiele des Nutzers | Nur als synthetische Testdaten |

## Eingesetzte Assets

| Asset | Herkunft | Lizenz |
|---|---|---|
| BDS-Icons (View.php, 10 Strichsymbole) | selbst gezeichnet | eigenes Werk |
| public/assets/icons/icon.svg, icon-{180,192,512}.png | selbst erzeugt (tools/make-icons.php, einfache Geometrie) | eigenes Werk |
| Systemschrift | `system-ui`-Stack, keine Auslieferung | – |
| league/commonmark (PHP, Composer) | packagist | BSD-3-Clause; Hinweis in THIRD_PARTY_NOTICES.md |
| phpunit, playwright-core (nur Dev) | packagist/npm | BSD-3 / Apache-2.0; nicht ausgeliefert |
