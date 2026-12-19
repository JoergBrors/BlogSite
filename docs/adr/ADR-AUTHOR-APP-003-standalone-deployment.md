# ADR-AUTHOR-APP-003 – Eigenständiges Deployment
Status: angenommen (Freigabe durch den Auftraggeber 2026-12-19) · Datum: 2026-12-19 · Umsetzung: teilweise (Phase 6; Details in docs/CONNECT-PLAN.md)

Varianten: lokal, Release-ZIP, optionales Docker-Image, Static-Web-App-Artefakt, optional Azure Static Web Apps (Bicep-Vorlage; **kein Deployment ohne Freigabe**).
- Die gehostete Variante liegt auf einer **vom BlogSite-Webspace getrennten** Infrastruktur mit eigener Absicherung.
- **Ausdrücklich**: Wer die Auslieferung kontrolliert, kann dem Browser anderen Code liefern und damit Klartext oder Schlüssel abgreifen. Eine gehostete Author App ist **nicht gleichwertig** mit einer unabhängig verifizierten lokalen Installation (Prüfsumme/Signatur des ZIPs). Das steht im Supportbereich und in der App.
- Schutz in der gehosteten Variante: strenge CSP, Subresource Integrity, keine Fremdskripte, Service Worker mit gepinnter Version; sie mindern, schließen das Risiko aber nicht aus.
- Empfehlung: lokaler Companion-Dienst bzw. Betriebssystem-Schlüsselspeicher für Schlüssel, wenn der Browser das Niveau nicht erreicht.

## Fortschreibung (Konsolidierung §8): Sicherheitsunterschiede und Schlüsselspeicher

| Variante | Wer kontrolliert den Code | Schlüsselschutz | Einordnung |
|---|---|---|---|
| Lokal (Release-ZIP, Prüfsumme/Manifest geprüft, `127.0.0.1`) | nur der Nutzer | Verbindungsschlüssel nicht exportierbar (WebCrypto/IndexedDB), age-Schlüssel passphrasengeschützt | Referenzniveau |
| Docker-Image (Digest) | Nutzer nach Digest-Prüfung | wie lokal | gleichwertig, solange Digest geprüft |
| Gehostet (Static Web App) | Betreiber der Auslieferung, bei Kompromittierung ein Angreifer | wie lokal, aber der Browser führt bei jedem Laden den ausgelieferten Code aus | **nicht gleichwertig**: CSP, SRI und gepinnter Service Worker mindern, schließen nicht aus; Warnhinweis in der App (`hosted-note`) und im Support |

- **Betriebssystem-Schlüsselspeicher/Companion:** Ein Browser kann den Windows-Tresor, die macOS-Keychain oder einen TPM-Schlüssel nicht direkt nutzen. Ein lokaler Companion-Dienst (Loopback, Start-Token, Origin-Prüfung wie die Agent-Oberfläche) könnte Signatur und age-Entschlüsselung kapseln. Bewertung: sinnvoll für hochsensible Fälle, aber eigener Vertrauensanker und Wartungsaufwand; **nicht Teil dieser Version**, als Folgeentscheidung vorgemerkt (neue ADR bei Umsetzung). Bis dahin gilt: lokale Installation für sensible Inhalte, gehostete Variante nur mit bewusster Risikoakzeptanz.
- **Validierung (Stand):** `tools/finalize.mjs` erzeugt SRI und CSP (Tests `finalize.test.js`); Bicep wurde **nicht kompiliert** (kein Bicep-CLI in dieser Umgebung), der Workflow `deploy-author-app-static.yml` lief nie. Kein Azure-Deployment ohne Freigabe.
