# ADR-RELEASE-001 – Komponentenübergreifende Versionierung
Status: angenommen (Freigabe durch den Auftraggeber 2026-12-19) · Datum: 2026-12-19 · Umsetzung: nicht implementiert, sofern nicht anders vermerkt

- Ein **Release** (SemVer, Tag `vX.Y.Z`) bündelt Core, Migrationen, Agent, MCP Gateway, Author App, Compose, Static-Web-App-Artefakt, Doku.
- **Release-Manifest** `release-manifest.json`: Komponentenversionen, API-Kompatibilität (`connect_api`-Bereich), Artefaktnamen, SHA-256, Image-Digests, Commit. Es wird beim Release erzeugt, signiert und mit ausgeliefert; die Supportseite liest nur dieses Manifest ([ADR-SUPPORT-001](ADR-SUPPORT-001-support-area.md)).
- Migrationen sind Teil des Core-Releases und werden beim ersten Aufruf angewendet (vorhanden); Build-Skripte (`build-release.sh`/`.ps1`) müssen denselben Inhalt liefern (Test in CI).
- Prüfsummenfehler brechen **immer** ab (behoben in `deploy-strato.yml`, vorher `|| true`).
