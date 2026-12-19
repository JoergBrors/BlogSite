# Pull Request: BlogSite Connect, Agent-Plattform und Release-Infrastruktur

Branch `feature/blogsite-connect` → `main`. Entwurf der Beschreibung; Details und Restrisiken: [CONNECT-PLAN.md](CONNECT-PLAN.md).

## Inhalt
- **P1** 18 ADRs, Bestandsanalyse (freigegeben).
- **P2** Connect-Server: Pairing, RFC-9421-Signaturen, Widerruf, Erneuerung, Admin „Verbindungen“, Job-API per Signatur (Migration 013).
- **P3** BlogSite Agent (Docker/Node 22): Pairing, lokale Oberfläche, Profile, gemeinsamer signierter Job-Client.
- **P4** CI-/Release-Workflows (SHA-gepinnt), Release-Manifest mit strenger Prüfung, Trivy/Cosign/Attestation (nicht auf GitHub ausgeführt).
- **P5** MCP-Gateway im Agent (Tool-Freigabe, SSRF-Schutz, Audit), deklarative Agentendefinition.
- **P6** Author-App-Connect-Client, SRI/CSP, manueller Static-Web-App-Workflow, Bicep-Vorlage (nichts bereitgestellt).
- **P7** Supportbereich de/en, Footer, Impressum/Datenschutz/Disclaimer mit Betreiberkonfiguration.
- **P8** Ablaufwarnungen, Pool→Connect-Assistent, zwei Härtungen aus der Sicherheitsdurchsicht (Migration 014).

## Tests (lokal)
PHPUnit 299 grün · Agent 15 · Runner 23 · Author App 34 · Manifest 4 · E2E: smoke, i18n, acceptance, connect-http, connect-admin, agent-interop, author-interop · actionlint ohne Befund · Trivy-Scan des Agent-Images 0 Funde.

## Nicht geprüft / offen (Auszug)
CI- und Release-Workflows sind auf GitHub noch nie gelaufen · STRATO-Header-Durchleitung ungeprüft · Container-Pairing gegen echten HTTPS-Server ungetestet · Bicep nicht kompiliert · Rechtstexte vom Betreiber zu prüfen · Funktionslücken siehe CONNECT-PLAN.md.

## Vor dem Merge (Entscheidungen des Auftraggebers)
- Umgebungen `release` und `author-app-static` mit Prüfern anlegen.
- Erste CI-Läufe auswerten; danach über Branch-Deploy die STRATO-Header testen (nur mit ausdrücklicher Freigabe).
- Kein Deployment, keine Image-Veröffentlichung, keine Azure-Bereitstellung ohne Freigabe.

🤖 Generated with [Claude Code](https://claude.com/claude-code)
