# ADR-CATALOG-023 – Lookup-Quellen laufen parallel

Status: angenommen · ergänzt ADR-CATALOG-016/-020

## Entscheidung
Die fälligen Lookup-Quellen eines Catalogs werden am Agent gleichzeitig ausgeführt statt nacheinander. Zwei Regeln halten die Reihenfolge-Semantik ein:
- Eine Quelle wartet auf jede höher priorisierte Quelle mit `stopIfFound` desselben Kennungstyps, denn deren Funde entscheiden, welche Kennungen sie noch abfragt.
- Quellen desselben Hosts laufen nacheinander (Abruflimits des Anbieters, z. B. NVD oder MSRC), alle anderen gleichzeitig.

Fehler einer Quelle brechen die anderen nicht ab; der erste Fehler wird nach dem Ende aller gemeldet. Pausen, Obergrenzen, Zwischenspeicher und Schlüssel-Host-Bindung (ADR-CATALOG-020/022) gelten unverändert je Quelle.

## Tests
`agent/test/lookup.test.mjs`: parallele Ausführung verschiedener Hosts, Serialisierung desselben Hosts, Priorität/stopIfFound unverändert.
