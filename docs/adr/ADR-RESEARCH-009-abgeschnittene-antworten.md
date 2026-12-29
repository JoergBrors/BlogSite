# ADR-RESEARCH-009 – Abgeschnittene KI-Antworten nie als fertigen Text liefern

Status: angenommen (Fehlerbehebung), ergänzt ADR-RESEARCH-007/008 und ADR-AI-003.

## Anlass
Ein Recherche-Artikel (Tiefe „deep“, 12.000 Ausgabe-Token) endete mitten im Satz („… eines \`az comm“) und kam trotzdem als Entwurf zur Freigabe. Ursache: Die Anbieter-Adapter lasen nur den Text. Das Token-Limit der Antwort (Anthropic `stop_reason: max_tokens`, OpenAI `incomplete_details.reason: max_output_tokens`, Google `finishReason: MAX_TOKENS`, Chat `finish_reason: length`) wurde nicht ausgewertet. Der angehängte Quellenhinweis machte den Text zusätzlich vollständig aussehend.

## Entscheidung
1. `truncationReason()` erkennt das Token-Limit für alle Anbieterformate als festes Kürzel.
2. Bei Abbruch durch das Limit: **einmal automatisch wiederholen** mit doppeltem Limit (höchstens 32.000). Nicht im Batch (dort derselbe Anfragekörper, keine stille Verdopplung).
3. Ist die Antwort danach (oder im Batch / am Maximum) weiter abgeschnitten, schlägt der Lauf mit `invalid_output` und Hinweis `antwort_abgeschnitten:<Kürzel>` fehl, nicht wiederholbar. Es entsteht **kein** Entwurf mit Teiltext.
4. Kosten und Token beider Versuche werden addiert (der Abbruch kostet echte Token); unbekannte Kosten bleiben unbekannt.

## Folgen
- Mehr Kosten bei zu knappem Limit (höchstens doppelt je Lauf); dauerhafte Abhilfe: größere Tiefe oder kleineren Auftrag wählen.
- Die Änderung steckt im Runner, den der Agent mitbringt: sie wirkt erst mit einem neuen Agent-Release.
- Bereits gespeicherte, abgeschnittene Artikel bleiben unverändert und müssen per Aktualisierungslauf neu erzeugt werden.

## Tests
`runner/test/adapters.test.mjs` (Wiederholung mit doppeltem Limit und addierten Kosten, Fehler nach der Wiederholung, Maximum ohne Wiederholung, Erkennung je Anbieterformat ohne Fehlalarm bei normalem Ende).
