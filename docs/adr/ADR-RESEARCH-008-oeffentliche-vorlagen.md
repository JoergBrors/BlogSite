# ADR-RESEARCH-008 – Öffentliche Vorlagen, Hilfe-Paket und Einreichung ohne Anmeldung

Status: angenommen · Ergänzt ADR-RESEARCH-004 (Komponenten-Vorlagen) und ADR-CATALOG-006 (Import/Export)

## Kontext
Recherche-Vorlagen und Catalogs lassen sich exportieren und importieren (ADR-RESEARCH-004). Gewünscht: Export und Einreichen auch ohne Anmeldung, einzelne Catalogs als Einreichung und ein leeres, dokumentiertes ZIP mit Markdown-Hilfetexten, damit ein LLM eine gültige Import-Datei erzeugen kann (inkl. Lookup-Quellen, ADR-CATALOG-016).

## Entscheidung
1. **Öffentliche Seite `/vorlagen`** (ohne Anmeldung, DE/EN): Downloads, mitgelieferte Catalog-Vorlagen, von Administratoren bereitgestellte Vorlagen, Einreichformular.
2. **Hilfe-Paket** `/vorlagen/hilfe-paket.zip` (`Connect\LlmKit`): README, Hilfen zu Recherche-Vorlage, Catalog-Schema, Lookup-Quellen, Prompt für ein LLM, Prüfliste/Fehler, leere Vorlagen, geprüfte Beispiele, JSON-Schema. Eigener minimaler ZIP-Writer (Methode „gespeichert“), keine Bibliothek.
3. **Was öffentlich ist:** leere Vorlagen, Hilfe-Paket, mitgelieferte Catalog-Templates und ausdrücklich per Administrator-Opt-in öffentlich gestellte, freigegebene Einreichungen (`component_submissions.is_public`). Eigene Recherchen/Catalogs bleiben anmeldepflichtig, bis ein Administrator sie bereitstellt („Öffentlich bereitstellen“, jederzeit zurücknehmbar).
4. **Einreichen ohne Anmeldung** (`POST /vorlagen/einreichen`, Art `component` oder `catalog`): strenge Prüfung wie beim Import (https, keine Zugangsdaten/Skripte, ≤300 KB, Lookup-Regeln), signiertes Zeit-Token (HMAC, 3 s – 2 h), Honeypot, Rate-Limit (5/Stunde je gesalzenem IP-Hash), höchstens 3 offene je Besucher und 100 insgesamt. Gespeichert wird nur der geprüfte Inhalt; der Besucher nur als gesalzener Hash.
5. **Nichts wird automatisch aktiviert oder veröffentlicht.** Freigabe nur durch Administratoren; Catalog und alle Quellen starten deaktiviert; vorhandene Catalog-IDs werden nie überschrieben.
6. Downloads mit `Content-Disposition: attachment`, `nosniff`, `noindex`.

## Folgen
- Migration 044 (`kind`, `is_public`, `result_key`). `allowsPost` um `vorlagen/einreichen` und die Admin-Verben erweitert.
- `ComponentTemplate::help()` beschreibt Lookup, Kennzahlen (`attr:`), `references`, `detectLinks`; Export→Import erhält diese Felder verlustfrei (Test).
- Risiko Missbrauch/Spam: begrenzt durch Token, Honeypot, Rate-Limit, Queue-Obergrenze; Restrisiko Inhalte mit irreführenden Texten → Administrator-Prüfung ist Pflicht, bevor etwas öffentlich wird.

## Tests
`tests/Unit/PublicTemplatesTest.php`: Kit-Dateien/ZIP lesbar, Beispiele gültig, Roundtrip mit Lookup, Token (Verzögerung/Signatur/Ablauf), Ablehnung ungültiger Eingaben, anonyme Einreichung (Queue, Honeypot, Freigabe deaktiviert, Opt-in öffentlich), Besucher-Limit, Pfadsicherheit. Render-Check gegen Testserver: `/vorlagen`, ZIP (`PK`, vollständig lesbar), JSON-Downloads 200; POST ohne Token 422. Nicht im Browser geprüft.
