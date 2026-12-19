# ADR-AUTHOR-APP-003 – Eigenständiges Deployment
Status: angenommen (Freigabe durch den Auftraggeber 2026-12-19) · Datum: 2026-12-19 · Umsetzung: teilweise (Phase 6; Details in docs/CONNECT-PLAN.md)

Varianten: lokal, Release-ZIP, optionales Docker-Image, Static-Web-App-Artefakt, optional Azure Static Web Apps (Bicep-Vorlage; **kein Deployment ohne Freigabe**).
- Die gehostete Variante liegt auf einer **vom BlogSite-Webspace getrennten** Infrastruktur mit eigener Absicherung.
- **Ausdrücklich**: Wer die Auslieferung kontrolliert, kann dem Browser anderen Code liefern und damit Klartext oder Schlüssel abgreifen. Eine gehostete Author App ist **nicht gleichwertig** mit einer unabhängig verifizierten lokalen Installation (Prüfsumme/Signatur des ZIPs). Das steht im Supportbereich und in der App.
- Schutz in der gehosteten Variante: strenge CSP, Subresource Integrity, keine Fremdskripte, Service Worker mit gepinnter Version; sie mindern, schließen das Risiko aber nicht aus.
- Empfehlung: lokaler Companion-Dienst bzw. Betriebssystem-Schlüsselspeicher für Schlüssel, wenn der Browser das Niveau nicht erreicht.
