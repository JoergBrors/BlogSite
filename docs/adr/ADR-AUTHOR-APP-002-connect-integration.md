# ADR-AUTHOR-APP-002 – Connect-Integration der Author App
Status: angenommen (Freigabe durch den Auftraggeber 2026-12-19) · Datum: 2026-12-19 · Umsetzung: teilweise (Phase 6; Details in docs/CONNECT-PLAN.md)

- Pairing mit BlogSite aus der App (Kopplungscode, lokales Schlüsselpaar per WebCrypto/Companion), Verwaltung **mehrerer Instanzen**, Verbindungsprüfung, Offline-Betrieb bleibt.
- Die App signiert Anfragen mit dem **Verbindungsschlüssel** ([ADR-CONNECT-002](ADR-CONNECT-002-certificate-auth.md)); der **age-Schlüssel** ist davon getrennt ([ADR-AUTHOR-APP-004](ADR-AUTHOR-APP-004-key-management.md)).
- Veröffentlichung bleibt an menschliche Freigabe und Version/Hash gebunden; die App darf einreichen, nicht veröffentlichen ([ADR-AUTHOR-APP-001](ADR-AUTHOR-APP-001-local-author-app.md)).
- Heute: Autoren-Sitzung per Entra, Übertragung als Paket. Connect-Pairing ist Folgearbeit (Phase 6).

## Fortschreibung: direkte Übertragung verschlüsselter Entwürfe (Konsolidierung §7)

- **Funktion** `author.submit` (nur Typ `author_app`): `POST /api/connect/drafts` (neu) und `POST /api/connect/drafts/{ID}` (Aktualisierung) mit rohem age-Chiffrat (`application/octet-stream`, Content-Digest über die Rohbytes, RFC 9421 wie bisher); `GET /api/connect/drafts` listet nur Metadaten des Eigentümers.
- **Zuordnung:** Jede Author-App-Verbindung wird im Admin einer menschlichen Identität (Objekt-ID, laut letzter Anmeldung Autor oder Redakteur) und genau einer Browser-Origin zugeordnet (Migration 015: `owner_oid`, `allowed_origin`). Ohne Zuordnung oder wenn der Eigentümer die Rolle verloren hat: 403. Entwürfe gehören dem Eigentümer und unterliegen denselben Grenzen (Anzahl, Größe, Status `DRAFT`) wie beim Upload im Browser.
- **Keine Umgehung:** Über Connect gibt es weder Einreichen noch Prüfen, Freigeben oder Veröffentlichen; Rollen, Review und Manifest-Hash-Freigabe bleiben der angemeldeten Weboberfläche vorbehalten. Der Server entschlüsselt nie; Klartext wird abgewiesen.
- **CORS:** Preflight und Antworten setzen `Access-Control-Allow-Origin` nur bei exakter Übereinstimmung mit der Origin einer nicht widerrufenen Verbindung (kein `*`, keine Credentials, `Vary: Origin`). Authentifizierung bleibt die Signatur.
- **Schlüssel:** Verbindungsschlüssel (nicht exportierbar) und age-Schlüssel bleiben in der App; die lokale Dateiübertragung (Export `entwurf-ID.age`) bleibt unverändert verfügbar.
- Getestet: PHPUnit (`ConnectTest`), Client-Test (`connect.test.js`: octet-stream-Signatur, Klartext-/ID-Ablehnung). Nicht getestet: Browser-E2E gegen einen echten Server mit CORS.
