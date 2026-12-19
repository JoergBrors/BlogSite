# ADR-RELEASE-003 – Supply-Chain-Sicherheit
Status: angenommen (Freigabe durch den Auftraggeber 2026-12-19) · Datum: 2026-12-19 · Umsetzung: nicht implementiert, sofern nicht anders vermerkt

Workflows (bestehende erweitern): `ci-blogsite`, `ci-agent`, `ci-author-app`, `release-docker`, `release-author-app`, `release-blogsite`, `deploy-strato` (vorhanden), `deploy-author-app-static`, `security-scan`.
- Actions auf Commit-SHA gepinnt, `permissions` minimal je Job, Produktion nur mit Umgebungs-Freigabe.
- Dependency-Audit (composer, npm), Secret-Scan (`tools/secret-scan.py`, vorhanden), Container-Scan (Trivy), SBOM (CycloneDX/Syft), Build-Provenance (GitHub Attestations), Image-Signatur (Cosign keyless), Prüfsummen mit `--check --strict`.
- Grenzen: Eine kompromittierte Build-Infrastruktur kann Artefakte schädigen; Gegenmaßnahmen sind Pinning, Attestation und unabhängig prüfbare Digests – kein vollständiger Schutz.

## Umsetzung (Phase 4, Stand 2026-12-19)
- Workflows: `ci-blogsite`, `ci-agent`, `ci-author-app`, `security-scan`, `release-docker`, `release-author-app`, `release-blogsite`, bestehend `deploy-strato`, `agent-runner`. `deploy-author-app-static` folgt mit Phase 6.
- Alle Actions sind auf Commit-SHA gepinnt (Kommentar mit Version); Workflow-Rechte sind je Job minimal, schreibende Rechte nur in `release-docker/publish` (`packages`, `id-token`, `attestations`) und `release-blogsite/assemble` (`contents`, nur Entwurf).
- Veröffentlichung erfordert `confirm=RELEASE` **und** die Freigabe in der GitHub-Umgebung `release` (Prüfer müssen dort eingetragen werden; das ist eine Einstellung im Repository, die nicht aus dem Code heraus prüfbar ist).
- Image: Basis `node:22-slim@sha256:…` gepinnt, Trivy-Scan (HIGH/CRITICAL mit Fix) vor der Veröffentlichung, Multi-Arch (amd64, arm64), SBOM und Provenance über BuildKit, Cosign keyless am Digest, GitHub-Attestation, bestehende Versions-Tags werden nicht überschrieben.
- Prüfsummen: `tools/release/manifest.mjs verify` bricht bei fehlender, zusätzlicher oder abweichender Datei ab; `deploy-strato` nutzt `sha256sum --check --strict` (vorher wurden Fehler ignoriert).
- Konsistenz der Build-Skripte: `tools/check-release-parity.py` (CI). Dabei fehlte `pool-key.php` im PowerShell-Skript; behoben.
- Nicht nachgewiesen: tatsächliche Läufe der neuen Workflows auf GitHub (nur Syntaxprüfung mit actionlint und lokale Tests der Skripte); Signaturprüfung durch Nutzer (`cosign verify`) ist noch nicht dokumentiert.
