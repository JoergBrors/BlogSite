# ADR-GENERAL-USAGE – Allgemeine Nutzung und redaktionelle Artikelerstellung

- Datum: 2026-12-17
- Status: Angenommen als Anforderung; Bibliotheksauswahl offen
- Zielplattform: Desktop, Tablet, Smartphone, PWA; PHP/MariaDB auf STRATO; Entra ID.

## Kontext und Entscheidung

BlogSite ist ein persönliches Redaktionssystem für eigene technische Blogartikel, Dokumentationen, Tutorials und KI-Recherchen. Manuelle Erstellung, MCP und Declarative Agents nutzen dasselbe fachliche Artikelmodell. Markdown ist das führende portable Inhaltsformat; öffentliches HTML wird sicher daraus erzeugt. Private Inhalte werden ausschließlich im separat bezogenen lokalen Autoren-Workflow bearbeitet.

## Editor

Ein visueller WYSIWYG-Editor MUSS ohne Markdown-Kenntnisse bedienbar sein. Modi: WYSIWYG, Markdown-Quelltext, Split View, Veröffentlichungsvorschau und Focus Mode. Wechsel müssen unterstützte Inhalte semantisch verlustfrei erhalten; nicht unterstützte Syntax darf nicht stillschweigend entfernt werden.

Pflichtfunktionen: Überschriften H1–H6 (Artikelüberschrift separat), Fett, Kursiv, Durchstreichen, Listen, Checklisten, Tabellen, Zitate, Hinweisboxen, Links, Bilder per Drag-and-drop und Zwischenablage, Videolinks, Codeblöcke mit Syntax-Highlighting, Mermaid, Inhaltsverzeichnisse, Fußnoten, Quellen, Undo/Redo, lokale Zwischenspeicherung, Tastaturkürzel, Kontextmenüs und Slash-Kommandos. Markdown-Erweiterungen werden explizit dokumentiert.

Milkdown ist ein bevorzugter PoC-Kandidat; Alternativen Tiptap, Toast UI Editor und CodeMirror als Quelltext-Ergänzung. Auswahl nach Lizenz, Wartbarkeit, Sicherheit, Roundtrip, Barrierefreiheit und mobiler Bedienung. Statische JavaScript-Bundles; kein Node.js-Prozess auf STRATO. Kein proprietäres Dokumentformat als führender Speicher.

## Medien und Videos

Bilder: JPEG, PNG, WebP, AVIF, GIF; SVG nur nach geeigneter Sicherheitsprüfung. Alt-Text, Bildunterschrift, Urheber, Lizenz, Quelle; responsive Darstellung und Entfernung sensibler Metadaten. Uploads nach MIME, Größe und Inhalt prüfen, keine ausführbaren Dateien. Markdown verwendet portable Medienreferenzen. Private Dateien und Originalnamen werden lokal mit age verschlüsselt.

YouTube und Vimeo als Link oder optionale Zwei-Klick-Einbettung; Microsoft Stream als Link mit bestehenden Zugriffsrechten; freigegebene externe MP4 optional über HTML5; sonst Standardlink. Vor Aktivierung keine Verbindung zum externen Player, auch keine externen Vorschaubilder. Keine beliebigen HTML-/JavaScript-Einbettungen. Nur erlaubte URL-Schemata und Player-Domains; serverseitig sichere Markdown-Ausgabe und CSP.

## Redaktion und Artikelmodell

Separater authentifizierter Arbeitsbereich: Übersicht, neuer Artikel, eigene Artikel, Entwürfe, Review, veröffentlichte Artikel, KI-Recherchen, Medienbibliothek, Themen, Versionen, Einstellungen. Private Entwurfslisten zeigen Klartext ausschließlich lokal.

Metadaten: ID, Titel, Slug, Autor, Zusammenfassung, Kategorie, Tags, Cover, Erstellungs-, Änderungs- und Veröffentlichungsdatum, Status, KI-Kennzeichnung, zuletzt geprüft, Quellen, Version, Sichtbarkeit. Bei privaten Entwürfen bleiben inhaltliche Metadaten verschlüsselt; serverseitig nur neutrale ID und notwendige Betriebsmetadaten.

Workflow: Entwurf → Bearbeitung → Review → Freigabe → ausdrückliche Veröffentlichung → Überarbeitung/Archivierung. Ältere veröffentlichte Fassungen sind wiederherstellbar. Freigabe gilt exakt der geprüften Version einschließlich Medien; Änderungen erfordern erneute Freigabe. Kein Agent veröffentlicht automatisch.

## Rollen

Entra ID und serverseitige Autorisierung gemäß Identity-ADR: Public Reader liest öffentlich; Author erstellt und bearbeitet eigene Inhalte; Editor bearbeitet berechtigte Artikel; Reviewer prüft; Publisher gibt frei und veröffentlicht; Administrator verwaltet; Agent erzeugt ausschließlich autorisierte Entwürfe. Mehrfachrollen möglich; Rollen verleihen keinen privaten Entschlüsselungsschlüssel.

## UX

Desktop: linke Sidebar, zentraler Editor, optionaler rechter Metadateninspektor, einklappbare Bereiche, kontextabhängige Werkzeugleiste und Command Palette (Cmd/Ctrl+K); kurze Mauswege und vollständige Tastaturbedienung. Mobil: Vollbildeditor, Touch-Werkzeugleiste, Bottom Sheets, Safe Areas, Hoch-/Querformat. Reduzierte Bewegung, sichtbarer Fokus und keine direkten Kopien geschützter Apple-Gestaltung. Öffentliche PWA-Navigation bleibt unverändert.

## Sicherheit und lokale Autorenanwendung

Der öffentliche Webspace darf ausschließlich bereits freigegebene öffentliche Fassungen im Klartext verarbeiten. Neue private Texte, Änderungen und Anhänge werden in einem unabhängig bereitgestellten lokalen Editor bearbeitet; der Editor bezieht keinen ausführbaren Code vom STRATO-Webspace. Lokale Verschlüsselung mit age vor Upload, Schlüssel ausschließlich außerhalb STRATO, Offline-Sicherung; PHP speichert, liefert und löscht nur Chiffrate. Kein privater Klartext in SQL, Logs, PWA-Cache, Suche, Backups oder synchronisierten Klartextordnern. Lokale Zwischenspeicherung muss das gleiche Schutzniveau einhalten. Keine privaten Daten an Modellanbieter. Ein kompromittierter Autorenrechner bleibt ein Risiko; ein kompromittierter Host kann öffentliche Inhalte manipulieren und Chiffrate löschen.

## MCP und Agents

Gemeinsames Artikelmodell; konzeptionelle Operationen: article.create, article.update, article.get, article.search, article.add_media, article.add_source, article.submit_review, article.get_versions. Serveroperationen für private Entwürfe bleiben auf Chiffrate und neutrale IDs beschränkt; Klartextoperationen nur lokal, ohne Modellanbieter. Externe MCP-Server und Declarative Agents unterliegen minimalen Berechtigungen und dem Review-Workflow.

## Import und Export

Markdown, Markdown mit YAML-Frontmatter, ZIP mit Medien, HTML-Export, Import bestehender Markdown-Dokumentationen und verschlüsselter Export privater Entwürfe. Private Klartextexporte ausschließlich lokal und ausdrücklich ausgelöst.

## Abnahme

- USG-001: Artikel ohne Markdown-Kenntnisse erstellen.
- USG-002: Markdown direkt bearbeiten.
- USG-003: Modi ohne Verlust unterstützter Inhalte wechseln; Roundtrip-Tests.
- USG-004: Bilder per Drag-and-drop einfügen.
- USG-005: Videolinks einfügen.
- USG-006: Markdown exportieren.
- USG-007: Ältere öffentliche Version wiederherstellen.
- USG-008: Private Entwürfe und Anhänge ausschließlich verschlüsselt auf STRATO; synthetische Klartext-Lecktests und lokale Wiederherstellung.
- USG-009: Agenten können nicht eigenständig veröffentlichen.
- USG-010: Desktop- und Mobilbedienung.
- USG-011: Wesentliche Funktionen per Tastatur.
- USG-012: Keine privaten Inhalte oder Adminseiten im öffentlichen PWA-Cache.
- USG-013: Gemeinsames Artikelmodell für manuelle und MCP-Erstellung.
- USG-014: Keine externen Player-Verbindungen vor Aktivierung.

## Beziehungen und offene Entscheidungen

Fachliche Abhängigkeiten: Design/UX, Desktop/Mobile PWA, Identity/Rollen, Security, MCP/Declarative Agents, STRATO/Cronjobs, Designrecht/Apple. Konkrete relative Querverweise nach Prüfung der vorhandenen ADR-Dateipfade ergänzen.

Offen: Editorbibliothek, Bereitstellung der unabhängigen lokalen Anwendung, Markdown-Erweiterungsprofil, optionale Videoformate und konkrete STRATO-Limits. Keine Live-Bereitstellung durch diese ADR.
