# ADR-AUTHOR-APP-004 – Schlüsselverwaltung der Author App
Status: angenommen (Freigabe durch den Auftraggeber 2026-12-19) · Datum: 2026-12-19 · Umsetzung: teilweise (Phase 6; Details in docs/CONNECT-PLAN.md)

- **Zwei getrennte Schlüsselarten**: age-Schlüssel (Inhalt, nur lokal, nie auf STRATO) und Verbindungsschlüssel (Authentifizierung, nur lokal). Getrennte Sicherung, getrennte Rotation, getrennte Passphrasen.
- Persistenz: Browser-Variante verschlüsselt mit Passphrase (vorhanden, `vault.js`); bevorzugt Companion/OS-Schlüsselspeicher (Windows DPAPI/Credential Manager, macOS Keychain, Linux Secret Service) – **Untersuchung offen**, Ergebnis wird hier ergänzt.
- Wiederherstellung: dokumentierter Export des age-Schlüssels (verschlüsselt, offline), Rechnerwechsel = Import; der Verbindungsschlüssel wird **neu gekoppelt**, nicht kopiert.
- Verlust des age-Schlüssels macht private Entwürfe unlesbar (bewusst, kein Treuhandschlüssel).
