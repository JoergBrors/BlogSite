# ADR-CONNECT-014 – Review und Freigabe von KI-Texten aus öffentlichen MCP-Aufträgen
Status: angenommen auf ausdrückliche Anweisung des Betreibers (2026-12-22); ergänzt ADR-CONNECT-013 um einen menschlich freigegebenen Veröffentlichungsweg für unverschlüsselte Ergebnisse. Der Grundsatz „Agenten und MCP veröffentlichen nie“ bleibt unverändert.

## Kontext
Ergebnisse öffentlicher MCP-Aufträge (Entwurf, Überarbeitung) liegen nach ADR-CONNECT-013 unverschlüsselt vor. Der bisherige Weg (als verschlüsselten Entwurf übernehmen, lokal in der Autoren-App prüfen, Veröffentlichungspaket hochladen) ist für diese ausdrücklich öffentlichen Texte unnötig umständlich und am Handy nicht benutzbar. Gebraucht wird eine Prüfansicht, in der ein Mensch den Text liest, Angaben ergänzt und freigibt.

## Entscheidung
1. **Modul „KI-Texte freigeben“** (`/workspace/freigabe`, Navigation Redaktion): Liste offener Klartext-Aufgaben und Einzelansicht mit gerenderter Vorschau (Markdown wie im Blog, HTML-Eingaben entfernt), Angaben zum Artikel (Titel, Adresse, Sprache, Zusammenfassung, Themen per Auswahl, Quellen) und den Aktionen Veröffentlichen, Zurückweisen (mit Grund) und bei Review-Texten „Als abgearbeitet markieren“.
2. **Nur Menschen mit Rolle Publisher veröffentlichen**; Redakteure sehen und weisen zurück. Agent-Rollen sind ausgeschlossen. Veröffentlicht wird nie automatisch: ausdrückliche Bestätigung (Häkchen) und POST mit CSRF, Ratenbegrenzung, Audit-Eintrag (`freigabe.publish`, `.zurueckweisen`, `.abgearbeitet`).
3. **Nur Klartext-Ergebnisse** der Operationen `article.draft.request` und `article.revise.request`. Review-Texte (`article.review.request`) sind Prüfhinweise und nie veröffentlichbar. Verschlüsselte Ergebnisse gehen weiter nur über Entwurf und Autoren-App.
4. **Kennzeichnung:** Jeder so veröffentlichte Artikel ist als KI-gestützt gekennzeichnet (`ai_generated`); das lässt sich in der Ansicht nicht abwählen.
5. **Datenmodell ohne Umgehung:** Veröffentlichung läuft über denselben Artikel- und Versionspfad wie das Veröffentlichungspaket (`articles`, `article_versions`, Themen, Quellen, Slug-Kollisionsprüfung, Manifest-Hash). Eine Überarbeitung ersetzt den veröffentlichten Artikel (Slug und Sprache bleiben) als neue Version; die vorigen Versionen bleiben wiederherstellbar. Ist der Artikel nicht mehr veröffentlicht, wird abgelehnt.
6. **Atomar:** Die Aufgabe wird vor dem Veröffentlichen exklusiv reserviert (Zustand erledigt, Grund `veroeffentlicht`) und bei jedem Fehler wieder geöffnet; Doppelklicks und Parallelzugriffe erzeugen keine zweite Veröffentlichung.
7. **Mobil:** Einspaltig, große Touch-Ziele (`--touch-min`), feststehende Aktionsleiste am unteren Rand mit Rücksicht auf Safe-Area, Angaben einklappbar, nur Designtokens.

## Folgen
Keine Migration. Neue Klassen `Editorial\PlainReview`, `Publishing::publishPlain`, `ReviewTasks::claimForPublishing/reopen`; Seiten `freigabe-liste`, `freigabe-ansicht`; Tests `PlainReviewTest` (Vorschlagswerte, Rollen, Veröffentlichung, Überarbeitung als neue Version, Slug-Kollision mit Rückabwicklung, Review-Texte, Rendern, POST-Routen). Nicht umgesetzt: Text im Review bearbeiten (Korrekturen erfolgen über eine neue Überarbeitungs-Anfrage), Bilder/Medien, Übersetzungsgruppen.

## Ergänzung: Adapter „Direkt übernehmen“ (Anbieter `direct`)
Schreibt der KI-Client (z. B. ChatGPT über MCP) den Artikel selbst, braucht es keine zweite KI. Die Werkzeuge `article_create_draft` und `article_request_revision` nehmen dafür optional `markdown` (20 bis 50000 Zeichen) an. Der Anbieter `direct` der Komponente übernimmt diesen Text unverändert (keine Kosten, kein Providerprofil, kein Schlüssel) und liefert ihn als Ergebnis ins Freigabe-Modul. Ohne `markdown` scheitert der Auftrag mit `no_text` (sichtbar in der MCP-Plattform, per „Erneut senden“ wiederholbar), zu lange Texte mit `text_too_long`. Der Text wird wie jede öffentliche Eingabe nie als Anweisung ausgeführt. Er geht in die Auftragsdaten, nie in die Queue-Nachricht (Nachrichtenlimit); die Obergrenze der Auftragsdaten steigt dafür auf 64000 Zeichen. Platzhaltertext des Testadapters wird im Freigabe-Modul nie veröffentlicht. Offen: optionale Übersetzung des übernommenen Textes mit einem echten Providerprofil.

Das Format von `markdown` (optionaler Kopfbereich mit title, slug, lang, summary, topics, sources; danach Markdown ohne Bilder und rohes HTML) steht verbindlich in `McpServer::MD_FORMAT`. Es erscheint in den Beschreibungen von `article_create_draft` und `article_request_revision` sowie in den Server-Anweisungen beim Verbindungsaufbau, sodass der KI-Client es bei jedem Auftrag sieht. Ein Test veröffentlicht ein Beispiel genau in diesem Format.

## Ergaenzung: KI-Recherche in der Freigabe

Klartext-Ergebnisse geplanter Recherche-Komponenten (kein MCP-Auftrag) erscheinen unter „KI-Texte“ mit Kennzeichnung „KI-Recherche“ und werden wie KI-Texte geprueft und (nur durch Publisher) freigegeben; Veroeffentlichung immer als KI-gestuetzt. Verschluesselte Ergebnisse bleiben unter „Alle Ergebnisse“.
