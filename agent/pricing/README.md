# Kostenmatrix der KI-Anbieter

`cost-matrix.json` enthält die **öffentlichen Listenpreise** von OpenAI, Anthropic, Google (Gemini) und Azure (OpenAI-Modelle in Foundry), die am **29.12.2026** gelesen wurden: Modellpreise (Standard, Batch, Cache, Flex, Fast, Long-Context), Werkzeugpreise (Websuche u. a.), Zuschläge und Quellen. Sie dient der Transparenz.

## Was sie nicht ist
- Keine Rechnung und keine Preisgarantie (ohne Steuern, Rabatte, Verträge, Wechselkurse).
- **Keine Grundlage der Kostenerfassung.** Gemessene Kosten kommen weiter aus den konfigurierten Preisen (`PRICE_<ANBIETER>_IN/OUT_CENTS_PER_MTOK`); unbekannte Kosten bleiben unbekannt (ADR-AI-004). `src/pricing.mjs` (`findModel`, `estimateCostUsd`) liest die Matrix nur; es ist nirgends im Laufzeitpfad eingehängt, und die Datei wird derzeit nicht in Docker-Image oder Installationspakete kopiert.

## Aufbau
`sources` (Quelladressen, Lesedatum) → `providers.<anbieter>.models[]` (`prices.standard|batch|flex|fast|ultrafast|longContext|changes`, `source`, `confidence`, `notes`), `tools[]` (z. B. Websuche), `surcharges[]`, `notes[]`. Einheit: USD je 1 Mio. Token, sofern nicht anders angegeben.

`confidence`: `page` = aus dem Seitentext, `summary` = aus einer Zusammenfassung des Lesemodells (weniger belastbar, vor Verwendung prüfen), `api` = aus der öffentlichen Preis-API des Anbieters.

## Bekannte Lücken
- Es gibt auf keiner Quelle ein „Zuletzt aktualisiert“-Datum; `retrievedAt` ist der Lesetag.
- Azure: Preisseite lieferte nur Platzhalter; Zahlen aus der Azure Retail Prices API (nur Region swedencentral, Standard, kurzer Kontext). Batch, Flex, Priority, PTU, Long-Context, Cache-Schreiben und Fremdmodelle fehlen.
- Google: Nicht-Text-Modelle (Live, TTS, Bild, Embedding, Musik) stehen als Text in `priceText`; einige Einträge nur als `summary`. Batch von `gemini-3.6-flash` nicht gelesen.
- Anthropic: API-Kennungen stehen nicht auf der Preisseite; nur vier Kennungen sind aus der Umgebungsangabe übernommen.
- Mehrere Preise ändern sich zum 01.01.2027 (siehe `changes`).

## Aktualisieren
Seiten neu lesen, Werte mit der Quelle abgleichen, `retrievedAt` setzen, `cd agent && npm test` (prüft Aufbau, Quellenbezug, Plausibilität, Stichproben).
