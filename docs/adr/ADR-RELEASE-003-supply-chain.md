# ADR-RELEASE-003 – Supply-Chain-Sicherheit
Status: angenommen (Freigabe durch den Auftraggeber 2026-12-19) · Datum: 2026-12-19 · Umsetzung: nicht implementiert, sofern nicht anders vermerkt

Workflows (bestehende erweitern): `ci-blogsite`, `ci-agent`, `ci-author-app`, `release-docker`, `release-author-app`, `release-blogsite`, `deploy-strato` (vorhanden), `deploy-author-app-static`, `security-scan`.
- Actions auf Commit-SHA gepinnt, `permissions` minimal je Job, Produktion nur mit Umgebungs-Freigabe.
- Dependency-Audit (composer, npm), Secret-Scan (`tools/secret-scan.py`, vorhanden), Container-Scan (Trivy), SBOM (CycloneDX/Syft), Build-Provenance (GitHub Attestations), Image-Signatur (Cosign keyless), Prüfsummen mit `--check --strict`.
- Grenzen: Eine kompromittierte Build-Infrastruktur kann Artefakte schädigen; Gegenmaßnahmen sind Pinning, Attestation und unabhängig prüfbare Digests – kein vollständiger Schutz.
