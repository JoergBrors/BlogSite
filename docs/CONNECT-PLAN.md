# BlogSite Connect – Plan und Stand

Branch: `feature/blogsite-connect`. Auftrag: siehe ADR-CONNECT-001 ff. Alles hier ist **Entwurf**, bis die ADRs freigegeben sind.

## Bestandsanalyse (2026-12-19)
| Bereich | Bestand | Konsequenz |
|---|---|---|
| Maschinenzugang | Entra-JWT auf `/api/agent/*`, Job-API mit Lease/Fencing (Migration 005) | Connect-Signatur wird **zusätzliche** Authentifizierung am selben Endpunkt |
| Agent-Pool | `src/Pool`, Migration 011, `/admin/pool`, `agent-pool/` (Node) | Ablösung nach ADR-CONNECT-008, nicht löschen |
| Runner | `runner/` (Provider-Adapter, 23 Tests), `agent-runner.yml` | geht im Paket `agent/` auf |
| Author App | lokal, age, Passphrase-Vault, Paketübertragung | Connect-Pairing, getrennte Schlüssel |
| Release | `build-release.sh/.ps1`, `deploy-strato.yml` | Prüfsummen-Defekt behoben (siehe unten), Manifest folgt |
| Support/Legal | nicht vorhanden | neu |
| i18n | de/en öffentlich (ADR-I18N-001) | Support und Legal nutzen es |

## Sofort behoben
`deploy-strato.yml` ignorierte Prüfsummenfehler (`|| true`, `--ignore-missing`; die Prüfsummendatei enthielt zudem einen absoluten Pfad). Jetzt relativer Dateiname und `sha256sum --check --strict`; Manipulation bricht den Lauf ab (lokal nachgestellt).

## Phasen und Stand
| Phase | Inhalt | Stand |
|---|---|---|
| 1 | Analyse, ADRs, Migrationskonzept | **ADRs als Entwurf, Prüfsummen-Fix** |
| 2 | Connect-API, Pairing, RFC-9421-Prüfung, Widerruf, Rotation (Migration 013) | offen |
| 3 | Docker-Agent, lokale Oberfläche, Compose | offen |
| 4 | GHCR-Release, Manifest, Signatur, SBOM | offen |
| 5 | MCP-Gateway, Declarative Agents, Job-Anbindung | offen |
| 6 | Author-App-Integration, Static-Web-App, Bicep | offen |
| 7 | Support, Downloads, Footer, Legal, Setup-Wizard | offen |
| 8 | Sicherheitsprüfung, Integrations-/Migrationstests | offen |

## Abnahmeszenarien (26)
Keines ist bisher erfüllt; Szenario 20 („bestehende Funktionen bleiben“) gilt für diesen Stand (PHPUnit 279 grün).

## Annahmen und offene Risiken
- STRATO: ECDSA/OpenSSL in PHP ist vorhanden (PHP 8.5 live); mTLS und Long-Polling-Dauer **nicht geprüft**.
- RFC 9421 hat in PHP keine verbreitete Bibliothek; geplant ist eine **kleine Prüfroutine über OpenSSL** (keine eigene Kryptografie, aber eigener Parser) mit Testvektoren aus dem RFC. Alternative: JWS/DPoP-ähnliches Verfahren. Das ist die wichtigste Entscheidung vor Phase 2.
- GHCR, Cosign, Azure, Docker-Builds: weder prüfbar noch freigegeben; es erfolgt nichts davon ohne ausdrückliche Freigabe.
- Rechtstexte werden nie erfunden (ADR-LEGAL-001).
