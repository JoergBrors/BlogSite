# BlogSite Designsystem 1.0

Verbindlich gemäß [ADRs](adr/README.md).

## Layout

Desktop: links Navigation und Themen (200–240 px), Mitte Artikel/Treffer (260–340 px), rechts deckender zentrierter Reader. Unabhängige Scrollbereiche, einklappbare Spalten. Mobile: Home/Suche/Blog/Recherche unten, Artikelwechsel als Bottom Sheet. Breakpoints: <768, 768–1023, 1024–1279, ≥1280, ≥1920 px gemäß ADR-008.

## Materialien und Tokens

Liquid Glass nur funktionale Navigation und Overlays; deckende Inhalte und Fallbacks. Blau primär, Violett Recherche, Light/Dark/System. CSS-Tokens für Abstände 4/8/12/16/24/32/48 px, Radien 8/16/24 px und Kapseln. Systemschrift, Reader 16–18 px, 1,6–1,75 Zeilenhöhe, 65–80 Zeichen Zielbreite. Animation 150–250 ms, Übergänge max. 300 ms, reduced motion beachten. Touch-Ziele ≥44×44 CSS-px.

## Interaktion

Kurze Mauswege, stabile Aktionspositionen, sichtbarer Fokus, Tastaturpfade und persistenter Suchkontext. Home ist nicht Zurück. Nur veröffentlichte Artikel in Suche und öffentlichem Offline-Cache.

## Dialoge (Verwaltung)

Jede Eingabe, Bestätigung und Detailansicht der Verwaltung öffnet in einem modalen `<dialog class="overlay overlay-dialog">` ([ADR-UX-006](adr/ADR-UX-006-dialogs-as-overlays.md)). Kopf mit Titel und Schließen, scrollbarer Körper (`.dlg-body`, Felder `.fld` untereinander mit `<label for>` und Hinweis), Fußzeile (`.dlg-foot`) mit Abbrechen und Hauptaktion; bei Verbindungen zusätzlich „Speichern und testen“. Auslöser: `data-dialog-open`. Escape und Hintergrundklick schließen, Fokus kehrt zum Auslöser zurück; mobil als Bottom Sheet; ohne JavaScript über `:target`.

## Quellen

- https://developer.apple.com/design/human-interface-guidelines/
- https://developer.apple.com/documentation/TechnologyOverviews/liquid-glass
- https://developer.apple.com/design/human-interface-guidelines/toolbars
- https://www.w3.org/TR/WCAG22/

Apple-Richtlinien sind Inspiration für Webimplementierung, keine Garantie nativer Darstellung. Konkrete Werte sind Projektentscheidungen.

## Hilfe (Verwaltung)
Hilfetexte, Checklisten und Befehle: `<details class="help"><summary>Hilfe: …</summary><div class="help-body">…</div></details>`, standardmäßig eingeklappt ([ADR-UX-007](adr/ADR-UX-007-collapsible-help.md)).
