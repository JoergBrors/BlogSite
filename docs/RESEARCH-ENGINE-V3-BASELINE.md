# Research Engine V3 – Stufe 1: Baseline und Messung

Stand 2026-12-29. **Alle Token-Zahlen sind Schätzungen** (≈ 4 Zeichen je Token) auf **synthetischen** Fixtures (`agent/bench/research-bench.mjs`); es gab keine Modellaufrufe und keine Messung am echten Commvault-Lauf.

## Kontextgröße: bisherige gegen kompakte Form

| Fixture | Einträge | bisher (Token ≈) | kompakt (Token ≈) | Einsparung | Einträge im Kontext bisher → kompakt |
|---|---|---|---|---|---|
| Commvault Level 400 (60 Einträge) | 60 | 10223 | 9793 | 4.2 % | 60 → 60 |
| Security Radar (400 CVE-Zeilen, 10 % Dubletten) | 400 | 22474 | 22379 | 0.4 % | 163 → 172 |
| macOS Briefing (25 Einträge) | 25 | 4365 | 4136 | 5.3 % | 25 → 25 |

**Befund:** Die kompakte Form (kurze Feldbezeichner, Quellen-IDs, Dubletten entfernt) spart auf diesen Fixtures nur etwa 0,4–5 %. Die im Architekturreview genannten 50–75 % sind mit diesem Hebel **nicht** erreichbar; der Großteil des Kontexts sind Zusammenfassungen und Fakten, nicht Feldnamen. Größere Hebel (Relevanzauswahl, Delta, Kürzen der Zusammenfassungen) gehören in spätere Stufen und müssen gemessen werden. Deshalb bleibt `contextFormat` standardmäßig `legacy`.

## Zur gemeldeten Abschneidung
- Recherche setzt das Ausgabelimit je Tiefe (quick 2048, standard 4096, detail 8192, deep 12000). Bis 0.2.3 gab es genau einen Wiederholungsversuch mit doppeltem Limit. Dass auch dieser abgeschnitten wurde, spricht für ein zu langes Ergebnis oder für Denk-Token, die auf das Limit zählen. **Nicht verifiziert** (kein Lauflog).
- Neu: Leiter 1× → 1,5× → 2,5× (höchstens 32000), Reserve für vermutete Reasoning-Modelle (Heuristik), Vorabprüfung gegen ein angegebenes Kontextfenster, Verbrauch fehlgeschlagener Versuche wird gebucht, und optional kapitelweise Erzeugung (`chapterMode: auto`), die nur das abgeschnittene Kapitel wiederholt.

## Grenzen
Nicht gegen echte Anbieter getestet (kein kostenpflichtiger Lauf); Reasoning-Erkennung ist eine Namensheuristik; Kapitel-Zwischenstände liegen nur im Arbeitsspeicher (Neustart = Neubeginn).

## Befund aus einem echten Protokoll (2026-12-29)
Commvault, Tiefe standard, Batch: Eingabe gemessen 6340 Token (Schätzung 1357), Ausgabe 4096 = Limit, `max_output_tokens`, kein zweiter Versuch. Folge: Limits angehoben und Batch-Wiederholung eingeführt (ADR-AI-010). Offen: Ursache der ≈5000 Token Eingabe-Overhead; die Debug-Ereignisse `llm.input` und `research.items` liefern die Aufteilung.
