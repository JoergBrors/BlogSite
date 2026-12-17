# ADR: Design-IP und Legal Compliance

- Status: Accepted (Projektentscheidung, keine juristische Freigabe)
- Datum: 2026-12-17
- Geltung: alle Design-ADRs, Desktop, Mobile, PWA, Admin und alle Entwicklungsagenten

## Kontext
BlogSite nutzt moderne Bedienkonzepte, unter anderem inspiriert durch Apple Human Interface Guidelines. Eine eigenständige Markenidentität ist erforderlich. Allgemeine Gestaltungsideen sind von konkreten geschützten Gestaltungen, Marken, Assets und Software zu unterscheiden.

## Entscheidung
- MUST: Eigenständiges BlogSite Design System (BDS) mit eigenen Design-Tokens, Farben, Formen, Icons, Branding und Animationen entwickeln.
- MUST: UI-Komponenten selbst implementieren oder mit nachgewiesenen Nutzungsrechten übernehmen.
- MUST: Herkunft, Version, Lizenz, erforderliche Hinweise und erlaubte Web-/Weiterverteilung für externe Assets dokumentieren (`THIRD_PARTY_NOTICES.md`, Asset-Inventar).
- MUST: Bestehende Technikjournal-Vorlage einschließlich Fonts, Icons, Bilder, CSS und JavaScript vor Übernahme prüfen. Ungeklärte Assets ersetzen oder sperren.
- MUST NOT: Apple-Oberflächen pixelgenau nachbilden, Apple-Logos als Branding nutzen, Apple-Quellcode oder Grafiken ohne Rechte kopieren oder eine offizielle Apple-Verbindung suggerieren.
- MUST NOT: SF Pro, SF Symbols oder andere Apple-Ressourcen ohne ausdrücklich nachgewiesene Rechte für den konkreten Web-Einsatz mitliefern.
- MAY: Apple HIG als konzeptionelle Orientierung nutzen; allgemeine Muster wie Sidebar, Bottom Sheets, Tabs, Glaseffekte, Dark Mode und kurze Mauswege eigenständig umsetzen.
- SHOULD: Native CSS-Systemschrift (`system-ui`) oder geprüfte freie Fonts (z. B. Inter) und Icons (z. B. Lucide) verwenden; Lizenzbedingungen der konkreten Version prüfen.
- MUST: WCAG 2.2 AA als Ziel, reduzierte Bewegung, Tastaturbedienung und lesbare Kontraste auch bei Transparenz berücksichtigen.

## Durchsetzung
Jede Design-ADR muss diese ADR referenzieren und ihr entsprechen. Bei Konflikten hat diese Compliance-ADR Vorrang; Abweichungen bedürfen dokumentierter Rechteklärung und ausdrücklicher Freigabe. Pull Requests mit UI-Änderungen müssen Herkunft/Lizenzen neuer Assets und eine manuelle Prüfung des visuellen Gesamteindrucks dokumentieren. CI-Lizenzprüfungen ergänzen, ersetzen jedoch keine manuelle Prüfung. Vor öffentlichem Release: Asset-Inventar, Lizenzhinweise, Marken-/Designprüfung und bei verbleibenden Zweifeln fachanwaltliche Prüfung. Keine Freigabe bei ungeklärten Rechten. Diese Regeln gelten auch für KI-generierte Assets und Agenten.

## Alternativen und Folgen
Eine exakte Apple-Nachbildung wird wegen vermeidbarer Rechts- und Markenrisiken verworfen. Ein eigenständiges Design erhält die gewünschten Bedienmuster, erfordert jedoch eigene Gestaltung und laufende Lizenzpflege. Keine Garantie der Schutzrechtsfreiheit.

## Referenzen zur Prüfung
- https://developer.apple.com/design/human-interface-guidelines/
- https://developer.apple.com/sf-symbols/
- https://developer.apple.com/fonts/
- https://www.apple.com/legal/intellectual-property/guidelinesfor3rdparties.html
- https://www.dpma.de/designs/
- https://www.euipo.europa.eu/
- https://www.gesetze-im-internet.de/geschmmg_2004/

## Offene Abnahmeaufgaben
Technikjournal-ZIP auf Assets und Lizenzen prüfen, konkreten visuellen Gesamteindruck bewerten, ggf. Schutzrechtsrecherche durchführen. Bestehende Design-ADRs mit relativem Link auf diese Datei ergänzen, sobald ihre Pfade verfügbar sind.
