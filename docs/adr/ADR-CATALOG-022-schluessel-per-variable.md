# ADR-CATALOG-022 – API-Schlüssel per Variablenname im Catalog

Status: angenommen · ergänzt ADR-CATALOG-020

## Entscheidung
Eine Quelle darf `auth: {envVar, header}` tragen. `envVar` ist nur der **Name** einer Umgebungsvariable am Agent (Form `NAME_API_KEY`, Großbuchstaben), `header` ist `apiKey` oder `X-API-Key`. Der Schlüssel selbst steht ausschließlich in `agent.env`; der Catalog enthält nie einen Wert.

## Schutz vor Missbrauch
- Nur Variablennamen mit Endung `_API_KEY`; andere Variablen (z. B. `HOME`, `PATH`) sind nicht lesbar.
- Der Agent sendet den Schlüssel nur, wenn der Host der Abrufadresse in `<NAME>_HOSTS` (agent.env, kommagetrennt) steht. Für `NVD_API_KEY` gilt ersatzweise `services.nvd.nist.gov`. Ein fremder Catalog kann den Schlüssel so nicht an einen anderen Host umleiten.
- Nur https; bei Umleitung auf einen anderen Host wird der Header entfernt; Wert muss `[A-Za-z0-9._~-]{16,128}` entsprechen.
- Ohne `auth`-Angabe gilt für den NVD-Host weiterhin die bisherige Zuordnung (`NVD_API_KEY`).

## Bedienung
Reiter Regeln → „API-Schlüssel“: Variablenname und Header wählen, speichern (neue Catalog-Version). Tests: `CatalogTest`, `agent/test/lookup.test.mjs`.
