# ADR-PLATFORM-006 – Zentrale Runtime-Benutzerverwaltung
Status: vorgeschlagen (2026-12-20), ergänzt ADR-AGENT-003; siehe ADR-PLATFORM-001

## Entscheidung
1. Menschliche Benutzer werden zentral in BlogSite (Entra ID) geführt; technische Komponenten authentifizieren sich nur per Zertifikat.
2. Die Zuordnung Benutzer ↔ Runtime ↔ Rolle liegt in `runtime_users` und wird mit dem Desired-Paket an die Runtime verteilt (nur die für sie nötigen Zeilen: Objekt-ID, Rolle).
3. **Anmeldung an der lokalen Oberfläche:** Der Agent ist OIDC-Client direkt gegen Entra (Authorization Code + PKCE, `localhost`-Redirect, etablierte Bibliothek) und prüft Signatur, Aussteller, Zielgruppe, Mandant, Ablauf, Nonce. Er autorisiert gegen die verteilte Benutzerliste. Es gibt keine von BlogSite signierten Benutzertokens, keine Passwort-Synchronisation, keine Entra-Zugangsdaten im Agenten.
4. Sitzungen sind kurz; die Benutzerliste gilt offline höchstens 12 Stunden, danach nur Recovery-Zugang. Rollenentzug wirkt online mit der nächsten Synchronisation.
5. Start-Token nur für die Ersteinrichtung; separater Recovery-Zugang (Passphrase, scrypt-Hash lokal). Jede administrative Aktion wird einer Person zugeordnet und lokal sowie bei Verbindung zentral protokolliert.

## Fortschreibung (2026-12-20, Auftrag UX-Redesign)
Nr. 3 (direkte OIDC-Anmeldung des Agenten gegen Entra) ist für die Agent-Runtime **abgelöst** durch ADR-IAM-011 bis -014 (zentrale Agent-Benutzer, Passwort + E-Mail-Code, Autorisierung über den zertifikatsgebundenen Connect-Kanal). Die übrigen Punkte (zentrale Zuordnung, Recovery, lokales Audit) gelten weiter.
