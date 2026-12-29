# ADR-AI-007 – Zentrale Verteilung der Kostenmatrix
Status: vorgeschlagen (2026-12-29)

## Kontext
`agent/pricing/cost-matrix.json` (öffentliche Listenpreise, Transparenz) war nur im Repository. Sie soll zentral aktualisierbar sein und auf die Agents gelangen; der Anfangsstand soll in MSI, deb und Docker-Image enthalten sein.

## Entscheidung
- **Anfangsstand im Paket:** `stageApp()` (`packaging/agent/build.mjs`, gilt für MSI und deb) und `agent/Dockerfile` kopieren `agent/pricing`.
- **Zentrale:** Migration 060 (`cost_matrix_versions`, `cost_matrix_state`, `cost_matrix_seen`), Klasse `BlogSite\Pricing\CostMatrix`, Seite `/admin/kostenmatrix` (Ansehen/Download: `control.view`; Hochladen/Aktivieren: `workload.manage`; CSRF, Rate-Limit, Audit `costmatrix.upload|activate`). Prüfung vor dem Speichern (≤ 1 MB, Schema 1, https-Quellen, eindeutige IDs, Quellenbezug, Preisfelder nur Zahlen 0–100000, Token-Schwellen bis 1e8). Doppelte Datei (gleiche Prüfsumme) erzeugt keine neue Version; die letzten 20 Versionen bleiben, Rückfall durch Aktivieren einer älteren.
- **Agent:** Connect-Operation `pricing` (`AgentPush`) liefert `null`, `unchanged` oder die Datei mit SHA-256. Der Agent prüft Prüfsumme und dieselben Regeln (`validateMatrix`), schreibt atomar nach `<Datenverzeichnis>/pricing/` und wählt den Stand mit dem späteren `retrievedAt` (Gleichstand: Zentrale). Abruf beim ersten Zyklus, dann alle 6 Stunden; Fehler werden still übergangen und blockieren Synchronisation, Heartbeat und Läufe nie.
- **Nicht Teil der Entscheidung:** Die Matrix bleibt **Nachschlagewerk**. Sie wird nicht in die Kostenerfassung eingehängt; unbekannte Kosten bleiben unbekannt (ADR-AI-004).

## Sicherheit
Enthält nur öffentliche Preisdaten, keine Zugangsdaten und keinen Code. Die Datei wird nie ausgeführt, nur als JSON gelesen. Der Transportweg ist der signierte Connect-Kanal; zusätzlich Prüfsumme und Strukturprüfung am Agent (kein blindes Übernehmen).

## Tests
`tests/Unit/CostMatrixTest.php`, `agent/test/pricing.test.mjs`, Browsertest `/admin/kostenmatrix` (Desktop/Mobil).

## Grenzen
Agents vor 0.2.3 nutzen weiter die mitgelieferte Datei. Der Meldestand der Runtimes erscheint erst ab dieser Version. Kein Test gegen einen echten Agent im Netz; Verteilung ist mit synthetischen Antworten geprüft.
