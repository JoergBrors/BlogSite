# ADR-CONNECT-002 – Zertifikatsbasierte Authentifizierung
Status: angenommen (Freigabe durch den Auftraggeber 2026-12-19) · Datum: 2026-12-19 · Umsetzung: nicht implementiert, sofern nicht anders vermerkt

## Entscheidung
1. **Transport**: nur HTTPS. Das Serverzertifikat (Hoster) schützt den Transport und ist **kein** Verbindungszertifikat.
2. **Verbindungszertifikat**: pro Installation ein eigenes selbstsigniertes X.509-Zertifikat mit **ECDSA P-256**. Es wird nur als öffentliches Zertifikat registriert; der Schlüssel entsteht lokal und bleibt dort. Es gibt keine PKI und keine Vertrauenskette: Vertrauen entsteht durch das Pairing ([ADR-CONNECT-003](ADR-CONNECT-003-pairing.md)) und das Pinnen des Fingerabdrucks (SHA-256 des DER-Zertifikats).
3. **Anfragesignatur nach RFC 9421** (HTTP Message Signatures, Algorithmus `ecdsa-p256-sha256`) mit **Content-Digest nach RFC 9530** (SHA-256). Abgedeckt: `@method`, `@target-uri`, `content-digest`, `content-type`; Parameter `created`, `expires` (≤ 5 min), `nonce`, `keyid` (= Fingerabdruck).
4. **Replay-Schutz**: Zeitfenster ±120 s und Nonce-Tabelle (`connect_nonces`, eindeutig je Verbindung, Bereinigung nach Ablauf). Gleiche Nonce wird abgelehnt.
5. **Prüfung bei jeder Anfrage**: Verbindung aktiv, nicht widerrufen, Zertifikat gültig, Berechtigung (Scope) für den Endpunkt, Rate Limit je Verbindung, Audit-Eintrag. Widerruf wirkt sofort, weil der Zustand pro Anfrage aus der Datenbank gelesen wird.
6. **Kryptografie**: ausschließlich OpenSSL (PHP) bzw. Node `crypto` / WebCrypto; keine eigenen Algorithmen. Statische API-Schlüssel sind als alleinige Dauerauthentifizierung ausgeschlossen.
7. **mTLS** ist optional und wird nicht vorausgesetzt (auf STRATO nicht verlässlich verfügbar).

## Nicht-Ziele / Grenzen
Ein kompromittierter Host der Komponente kann deren Schlüssel nutzen, bis der Widerruf erfolgt; deshalb kurze Rotationszyklen und Ablaufwarnungen ([ADR-CONNECT-006](ADR-CONNECT-006-certificate-lifecycle.md)). Verwandt: [ADR-SEC-001](ADR-SEC-001-Security-Architecture.md), [ADR-CONNECT-001](ADR-CONNECT-001-integration-platform.md).
