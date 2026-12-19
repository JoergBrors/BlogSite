# ADR-AUTHOR-APP-002 – Connect-Integration der Author App
Status: angenommen (Freigabe durch den Auftraggeber 2026-12-19) · Datum: 2026-12-19 · Umsetzung: teilweise (Phase 6; Details in docs/CONNECT-PLAN.md)

- Pairing mit BlogSite aus der App (Kopplungscode, lokales Schlüsselpaar per WebCrypto/Companion), Verwaltung **mehrerer Instanzen**, Verbindungsprüfung, Offline-Betrieb bleibt.
- Die App signiert Anfragen mit dem **Verbindungsschlüssel** ([ADR-CONNECT-002](ADR-CONNECT-002-certificate-auth.md)); der **age-Schlüssel** ist davon getrennt ([ADR-AUTHOR-APP-004](ADR-AUTHOR-APP-004-key-management.md)).
- Veröffentlichung bleibt an menschliche Freigabe und Version/Hash gebunden; die App darf einreichen, nicht veröffentlichen ([ADR-AUTHOR-APP-001](ADR-AUTHOR-APP-001-local-author-app.md)).
- Heute: Autoren-Sitzung per Entra, Übertragung als Paket. Connect-Pairing ist Folgearbeit (Phase 6).
