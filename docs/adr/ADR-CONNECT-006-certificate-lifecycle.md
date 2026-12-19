# ADR-CONNECT-006 – Zertifikatslebenszyklus
Status: angenommen (Freigabe durch den Auftraggeber 2026-12-19) · Datum: 2026-12-19 · Umsetzung: umgesetzt in Phase 8 (Details in docs/CONNECT-PLAN.md)

## Entscheidung
- **Gültigkeit** höchstens 400 Tage, Standard 365. **Warnungen** 60/30/7 Tage vor Ablauf (Admin-Übersicht und E-Mail über den vorhandenen Notifier).
- **Erneuerung ohne Datenverlust**: Die Komponente erzeugt ein neues Schlüsselpaar und sendet das neue Zertifikat, **signiert mit dem noch gültigen alten Schlüssel** (`POST /api/connect/renew`). BlogSite hält beide parallel (`current`, `next`), nach der ersten erfolgreichen Anfrage mit `next` wird `current` abgelöst; Überlappung höchstens 7 Tage.
- **Widerruf** sofort durch Admin (Status `revoked`, wirkt bei der nächsten Anfrage); abgelaufene Zertifikate werden abgelehnt. Entfernen löscht Zertifikate und Nonces, Audit bleibt.
- **Notfall**: Ist der alte Schlüssel verloren, ist neues Pairing nötig (Admin bestätigt).
- Verbindungsschlüssel und age-Schlüssel sind getrennt; der Supportbereich erklärt die Unterschiede (HTTPS-Serverzertifikat, Verbindungszertifikat, privater Verbindungsschlüssel, age-Schlüssel, Provider-Zugangsdaten).

Verwandt: [ADR-CONNECT-002](ADR-CONNECT-002-certificate-auth.md), [ADR-AUTHOR-APP-004](ADR-AUTHOR-APP-004-key-management.md).
