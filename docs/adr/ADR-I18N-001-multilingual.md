# ADR-I18N-001 – Mehrsprachigkeit (Deutsch, Englisch)

Status: angenommen · Datum: 2026-12-19

## Kontext
Artikel und Oberfläche sollen in **de** und **en** vorliegen. Die Sprache wird automatisch erkannt, kann aber administrativ (Standard, aktivierte Sprachen) und von jeder Besucherin und jedem Besucher festgelegt werden.

## Entscheidung
1. **Sprachen**: `de`, `en` (`I18n::ALL`). Aktivierte Sprachen: `APP_LANGS` (`de+en`, `de`, `en`), Standard: `APP_LANG`. Beides im Admin unter „Einstellungen → Anwendung“.
2. **Erkennung** (`I18n::detect`), in dieser Reihenfolge: `?lang=` (ausdrückliche Wahl, wird als Cookie gemerkt) › Cookie `bs_lang` › `Accept-Language` (nach q-Wert, nur aktivierte Sprachen) › `APP_LANG` › `de`. Eingaben werden gegen die Liste der aktivierten Sprachen geprüft, nie ungeprüft verwendet.
3. **Persönliche Wahl ohne Personenbezug**: Das Cookie enthält nur den Sprachcode (funktional, `SameSite=Lax`, 1 Jahr); es wird nichts in der Datenbank gespeichert (ADR-016, SEC). Der Umschalter (DE/EN) ist ein normaler Link mit `?lang=` (voller Seitenwechsel, Ziele ≥ 44 px, Tastatur bedienbar, `aria-current`).
4. **URLs bleiben stabil** (ADR-010): kein Sprachpräfix. Antworten tragen `Vary: Accept-Language, Cookie` und `Content-Language`. Artikelseiten verweisen per `<link rel="alternate" hreflang>` auf Übersetzungen.
5. **Datenmodell** (Migration 012): jede Sprachfassung ist eine Zeile in `articles` mit `lang` und optionalem `translation_group` (Schlüssel aus dem Frontmatter `translation`). Der Slug ist nur je Sprache eindeutig (`UNIQUE(lang, slug)`).
6. **Sichtbarkeit und Rückgriff**: In der Sprache `X` sieht man alle Fassungen in `X` und alle Fassungen anderer Sprachen, zu denen es keine Übersetzung in `X` gibt (`ArticleRepository::visible`). Beim Öffnen einer fremdsprachigen Fassung erscheint ein Hinweis; das Artikelelement trägt `lang`. Bei vorhandener Übersetzung wechselt der Umschalter direkt zur anderen Fassung. Themenzähler und Suche verwenden dieselbe Regel.
7. **Oberfläche**: Texte liegen in `src/Lang/{de,en}.php` (gleiche Schlüssel, Platzhalter `{name}`; per Test erzwungen). Templates nutzen `V::t()`, app.js erhält die nötigen Texte über `data-i18n` am `<html>`-Element (`I18n::forJs`), Datumsformat je Sprache (`d.m.Y` / `Y-m-d`).
8. **Veröffentlichung**: Frontmatter `lang` (Standard `de`) und `translation`; die Autoren-App erzeugt und erhält beide. Ungültige Sprachen lehnt `Frontmatter::validatePublic` ab. Die Sprache ist Teil des freigegebenen Pakets und damit des Hashs (4-Augen-Prinzip unverändert).
9. **Service Worker** (ADR-016): Seiten werden weiterhin je Pfad zwischengespeichert, Netzwerk zuerst. Offline sieht man die zuletzt geladene Sprachfassung; Varianten mit `?lang=` werden nie gespeichert.

## Nicht Teil dieser Entscheidung
Der interne Arbeitsbereich (Admin, Workspace, Audit, Setup) bleibt vorerst deutsch. Das Wörterbuch-Verfahren lässt sich darauf ausdehnen; das braucht eine eigene Freigabe.

## Betroffene ADRs
ADR-010 (Direktlinks bleiben stabil), ADR-016 (Cache/Cookie), ADR-009 (Suche je Sprache), ADR-011 (Reader: Sprachkennzeichnung, Hinweis), ADR-AUTHOR-APP-001 (Frontmatter), ADR-004–006 (Umschalter ≤ 1 Klick, Zielgröße).

## Tests
`tests/Unit/I18nTest.php` (Erkennungsreihenfolge, Wörterbuchparität, Rückgriff, Alternativen), `PublishingTest` (Slug je Sprache), `author-app/test/core.test.js` (Frontmatter), E2E `tests/e2e/i18n.mjs`.
