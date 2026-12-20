# ADR-IAM-011 – Eigenständige Agent-Benutzeridentität
Status: vorgeschlagen (2026-12-20), Auftrag UX-Redesign; siehe ADR-PLATFORM-001/-010

## Entscheidung
1. Menschliche Benutzer der **Agent-Runtime** authentifizieren sich nicht mehr über Microsoft Entra ID. Sie sind zentrale „Agent-Benutzer“ in BlogSite (Anzeigename, E-Mail, Passwort-Hash, Status, Sperre, Runtime-Zuordnung, Rollen). Entra bleibt für Administration und Redaktion von BlogSite unverändert.
2. **Ablösung:** ADR-PLATFORM-006 Nr. 3 (OIDC direkt gegen Entra am Agenten) ist für die Agent-Runtime abgelöst; Entra-App-Registrierung, Client-ID und Tenant für den Agenten entfallen. Es gibt keine dauerhaft parallelen Verfahren für den regulären Zugang.
3. Keine Selbstregistrierung; Einladung durch berechtigte Administratoren. Keine Passwörter oder Hashes werden an Agenten verteilt. Es werden nie Standardpasswörter erzeugt oder verschickt.
4. Migration: Bestehende Entra-Zuordnungen (`runtime_users`) werden nicht automatisch zu Konten; Administratoren übernehmen oder laden neu ein.
5. **Vertrauensausnahme:** Der Auftraggeber verlangt zentrale Passwortprüfung; STRATO speichert daher Argon2id-Hashes (einwegig). Ein kompromittierter Server könnte Anmeldungen fälschen; deshalb bleiben lokale Vertrauensrichtlinien und Recovery von der zentralen Anmeldung unabhängig (ADR-SEC-002).
