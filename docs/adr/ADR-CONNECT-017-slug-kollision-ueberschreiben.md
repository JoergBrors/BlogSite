# ADR-CONNECT-017 – Slug-Kollision bei der Freigabe und bewusstes Überschreiben
Status: vorgeschlagen (2026-12-30). Bezug: ADR-CONNECT-014 (Klartext-Freigabe), ADR-RESEARCH-005 (fortlaufend aktualisierter Artikel), ADR-UX-009 (Versionshistorie).

## Anlass
Der KI-Text einer Komponente mit Artikel-Verhalten „aktualisieren“ (Adresse `{komponente}`) ließ sich nicht veröffentlichen: „Dieser Slug wird in dieser Sprache bereits von einem anderen Artikel verwendet.“ Die Freigabe erkannte den vorhandenen Artikel nur im Status `published`; die Kollisionsprüfung beim Speichern gilt für jeden Status.

## Entscheidung
1. **Erkennung in jedem Status** (`PlainReview::clash`). Bei `update|replace` wird ein vorhandener Artikel unter der Komponenten-Adresse zur Aktualisierung vorgeschlagen; ist er `archived`, wird er beim Veröffentlichen wieder aufgenommen (Hinweis in der Prüfansicht, `reactivate`).
2. **Bewusstes Überschreiben** bei anderen Kollisionen: Die Prüfansicht zeigt Titel, Status und Bereich des vorhandenen Artikels und bietet die Checkbox „Ich ersetze den vorhandenen Artikel“ (`overwrite=1`). Ohne Bestätigung wird abgelehnt, die Aufgabe bleibt offen. Wechselt dabei der Bereich, ist zusätzlich `overwrite_kind=1` nötig.
3. **Kein Löschen:** Das Ergebnis ist eine neue Version desselben Artikels (`article_versions`); frühere Versionen bleiben und sind über die Versionsverwaltung wiederherstellbar. Medien, Themen und Quellen werden wie bei einer Revision ersetzt.
4. **Geländer:** Nur Rolle Publisher, CSRF und Ratenbegrenzung wie bisher; Agenten und MCP können nie überschreiben. Das Audit-Ereignis `freigabe.publish` trägt den Zusatz `overwrite`.

## Tests
`PlainReviewTest`: Überschreiben nur mit Bestätigung (Version 2, Historie bleibt, ein Artikel), Bereichswechsel braucht zweite Bestätigung, archivierter Artikel wird von einer Aktualisieren-Komponente wieder aufgenommen.

## Grenzen
Der Zustand des Artikels `commvault` auf Produktion ist nicht geprüft; die Lösung deckt veröffentlicht, archiviert und fremden Inhalt ab. Kein Live-Test im Browser; Darstellung (Desktop/Mobile) ist per DESIGN-ACCEPTANCE noch abzunehmen.
