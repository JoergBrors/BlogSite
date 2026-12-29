# ADR-AI-009 – Kompakte Kontextform
Status: vorgeschlagen (2026-12-29). Bezug: ADR-AI-002 (Routing/Kontext).

## Entscheidung
`research.contextFormat: compact` (Standard `legacy`): gleiche Inhalte wie bisher, aber kurze Feldbezeichner (Z, F, B, A, K, mit Legende), Quellen-IDs (`s1…`) statt wiederholter Quellennamen und Entfernen von Dubletten (gleiche URL, sonst Titel + Datum). CVE-Kennungen, URLs, Fakten und Daten bleiben vollständig. Das Schätzverhältnis (Zeichen je Token) ist ein Parameter (`charsPerToken`).

## Messung
Auf synthetischen Fixtures nur etwa 0,4–5 % weniger Zeichen (`docs/RESEARCH-ENGINE-V3-BASELINE.md`). Deshalb kein neuer Standard. Weitere Hebel (Relevanzauswahl, Delta, kürzere Zusammenfassungen) sind eigene Stufen und brauchen Messung an echten Läufen.
