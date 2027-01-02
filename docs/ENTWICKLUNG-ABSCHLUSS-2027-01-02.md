# Abschluss der Entwicklung, Stand 2027-01-02

Abschlussbericht für den Betreiber. Vollständiger Bericht zu Deploy und Paketen: `docs/DEPLOY-PROTOKOLL-2027-01-02.md`; offene Punkte: `docs/OFFENE-PUNKTE-REENRICHMENT.md`. Stand `main` bei Erstellung: `f203742`.

## Umgesetzt und in `main`
- Pull Requests #108 bis #119, alle mit grüner CI gemergt, Branches gelöscht (auf GitHub nur noch `main`).
- Reenrichment nach Aktivierung (ADR-CATALOG-033, Migration 081) und PDF-Textqualität (ADR-CATALOG-034, Migration 082).
- Agent 0.2.10 und 0.2.11 (`release-docker` reicht `BUILD_COMMIT` durch, Prüfschritt im Scan-Job; OP-10 erledigt).
- Anleitungen und Protokolle: Deploy-Protokoll, Reenrichment-Checkliste, offene Punkte, Umstellung auf 0.2.11, F-02-Schrittfolge (nichts ausgeführt).
- `.gitignore`: Produktiv-Catalog-Snapshot wird ignoriert.

## Ausgeliefert
| Was | Stand | Nachweis |
|---|---|---|
| Server brors.org | `0444dec` (Lauf 53227007960) | von außen geprüft: Startseite 200, Admin 302, interne Pfade 403, Webroot-Prüfung bestanden |
| Agent-Pakete 0.2.11 (msi, deb) | online unter `/downloads/agent/` (Lauf 53232898117) | heruntergeladen und gegen `.sha256` geprüft |
| Docker-Image 0.2.11 | `ghcr.io/joergbrors/blogsite-agent:0.2.11@sha256:3b6f1371e9163bf770407ef40e39cea0ad820d7660e5a0d96e30d49d8128fe67` | Digest, Provenance, cosign, Start `healthy`, Build-Commit `dd18c0d…` |

Die Pakete sind nicht signiert. Kein `latest`-Tag wurde gesetzt.

## Nicht belegt
- Installation und Start der Pakete, Update über eine bestehende Installation.
- Migrationen 081/082 und neue Admin-Funktionen auf Produktion; Support-Seite „Agent installieren“ auf 0.2.11.
- Datenbanksicherung und Freigabe in `strato-production` (Betreiber, von uns nicht geprüft).
- Inhaltliche Vollständigkeit der PDF-Extraktion (GMM-Reglement), Fakten (0/46), Reenrichment-Lauf, Warm-Cache-Test.

## Offen (Betreiber)
- Umstellung der Runtime „Testdocker“ und des Produktiv-Agents auf 0.2.11: `docs/AGENT-UMSTELLUNG-0.2.11.md`.
- Reenrichment-Lauf in DEV (Antrag 4007): `docs/REENRICHMENT-LAUF-CHECKLISTE.md`.
- Offene Punkte OP-1 bis OP-9: `docs/OFFENE-PUNKTE-REENRICHMENT.md`. Korrekturen (OP-1, OP-4, OP-5) nur nach ausdrücklichem Auftrag.

## Nicht ausgeführt
Keine Aktivierung eines Catalogs, keine produktiven Catalog-Änderungen, keine bezahlten KI-Läufe, keine automatische Veröffentlichung, keine Befehle an die Runtime „Testdocker“.
