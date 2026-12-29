# ADR-AI-008 – Token-Budget, Wiederholungsleiter und kapitelweise Generierung
Status: vorgeschlagen (2026-12-29). Bezug: ADR-RESEARCH-009 (Abschneide-Erkennung), ADR-AI-004 (Kosten nie verschweigen), ADR-AGENT-005 (keine Klartext-Ergebnisse in der lokalen Datenbank).

## Entscheidung
- **Budget** (`runner/src/budget.mjs`): Ausgabelimit mit Leiter statt fester Verdopplung (1× → 1,5× → 2,5×, höchstens 32000). Bei vermuteten Reasoning-Modellen (Namensheuristik, abschaltbar per `reasoning_reserve`) beginnt die Leiter mit Reserve. Ein Kontextfenster wird nur geprüft, wenn die Definition `context_window` angibt; unbekannt gilt nie als unbegrenzt. Passt der Kontext nicht, endet der Lauf früh mit `kontext_zu_gross`.
- **Verbrauch bei Fehlschlag:** `ProviderError.usage` trägt Tokens und (bei bekannten Preisen) Kosten fehlgeschlagener Versuche; der Scheduler bucht sie auf den Lauf. Unbekannte Kosten bleiben `NULL`.
- **Kapitelweise** (`research.chapterMode: auto`, nur Tiefe detail/deep, live, ohne Websuche; Standard `off`): Gliederungsaufruf (JSON, streng geprüft) → je Kapitel ein Aufruf → deterministisches Zusammensetzen (Frontmatter und KI-Kennzeichnung über `normalizeOutput`). Wird ein Kapitel abgeschnitten, ist der Lauf wiederholbar und erzeugt nur dieses Kapitel neu (jeweils mit mehr Budget). Zwischenstände nur im Arbeitsspeicher (2 h), nie in Datenbank oder Zentrale.
- Teilausgaben (`output_kind: fragment`) durchlaufen dieselben Sicherheitsprüfungen wie Artikel (kein Skript/`javascript:`).

## Grenzen
Kein Batch im Kapitelmodus; Neustart des Agenten verwirft Zwischenstände; Reasoning-Parameter der Anbieter werden nicht gesetzt (nur Reserve im Limit); nicht gegen echte Anbieter getestet.
