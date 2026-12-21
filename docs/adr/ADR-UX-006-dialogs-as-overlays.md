# ADR-UX-006 – Dialoge als Überlagerung (Overlay)
Status: angenommen auf Anweisung des Betreibers (2026-12-22); ergänzt ADR-UX-001 (Verwaltung), ADR-005 (Tastatur), ADR-007 (Fokus) und ADR-014 (Barrierefreiheit)

## Kontext
Formulare lagen untereinander auf den Verwaltungsseiten (z. B. „Azure und Verarbeitungsgruppen“). Dadurch wurden Seiten lang, Listen und Eingabe vermischten sich, und die Felder waren schwer zu lesen. Die Oberfläche soll ruhig bleiben: Seiten zeigen Zustand und Listen, Eingaben passieren in einem Dialog.

## Entscheidung
1. **Jeder Dialog der Verwaltung öffnet in einer modalen Überlagerung**: Anlegen, Ändern, Bestätigen (Löschen, Widerrufen) und Detailansichten mit Eingabe. Auf der Seite bleiben nur Liste, Status und Auslöser („Neue Verbindung …“, „Bearbeiten“, „Löschen …“).
2. **Technik:** natives `<dialog class="overlay overlay-dialog">` mit `showModal()`; Stil aus `components.css` (`.overlay`, `.overlay-dialog`, `.dlg-body`, `.dlg-foot`, `.fld`), Verhalten aus `public/assets/js/dialog.js` (kein Inline-Skript, CSP `script-src 'self'`). Auslöser tragen `data-dialog-open="<id>"`; Schließen-Elemente `data-dialog-close`.
3. **Aufbau:** Kopf mit Titel (`aria-labelledby`) und Schließen-Schaltfläche; scrollbarer Körper; **Fußzeile mit den Aktionen** (Abbrechen links der Hauptaktion, Hauptaktion rechts als `btn-primary`). Mehrere Aktionen sind erlaubt, z. B. „Speichern“ und „Speichern und testen“.
4. **Test im Dialog:** Dialoge, die eine externe Verbindung beschreiben, bieten „Speichern und testen“ (speichert, führt den Test aus, zeigt das Ergebnis auf der Seite). Der Test ändert in der Gegenstelle nichts außer einer kurzlebigen, neutralen Testnachricht, und das steht im Dialog oder auf der Seite.
5. **Felder:** je Feld ein sichtbares `<label for>`, Hinweis per `aria-describedby`, Pflicht im Text („Pflicht“), nie nur durch Farbe. Felder stehen untereinander (`.fld`).
6. **Bestätigungen** nennen, was entfernt wird, was bestehen bleibt und welche Wirkung das außerhalb von BlogSite hat. Die Aktion heißt wie die Wirkung („Endgültig entfernen“).
7. **Tastatur und Fokus:** Escape schließt; Fokus geht beim Öffnen auf das erste Feld und kehrt beim Schließen zum Auslöser zurück; Hintergrund ist inert (nativ durch `showModal`). Klick auf den Hintergrund schließt.
8. **Ohne JavaScript:** Auslöser sind Anker auf die Dialog-ID; CSS zeigt den Dialog über `:target` (nicht modal, aber sichtbar); „Abbrechen“ ist ein Anker auf `#`.
9. **Mobil:** unter 768 px erscheint der Dialog als Sheet am unteren Rand (max. 92 % Höhe, Safe-Area), Aktionen bleiben sichtbar.
10. Eine Abweichung (z. B. Inline-Formular) erfordert eine eigene, ausdrücklich genehmigte ADR.

## Folgen
- Neue Verwaltungsseiten verwenden dieses Muster; bestehende Seiten werden schrittweise umgestellt. Umgestellt: `/admin/azure`. Offen: Provider, Komponenten, Verbindungen, Empfänger, MCP-Plattform, Einstellungen.
- Test: `tests/Unit/AzurePageRenderTest.php` prüft Dialogstruktur (Titel, Schließen, Abbrechen), Labels und Tabellenüberschriften. Noch nicht automatisiert geprüft: Fokusführung und Tastaturpfad im Browser; manuelle Abnahme gemäß DESIGN-ACCEPTANCE.
