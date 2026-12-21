# ADR-IAM-012 – Passwort und E-Mail-Sicherheitscode
Status: vorgeschlagen (2026-12-20), Auftrag UX-Redesign; siehe ADR-PLATFORM-001/-010

## Entscheidung
1. Zweistufig: E-Mail + Passwort, danach ein 6-stelliger Einmalcode per E-Mail (kryptografisch zufällig, 5 Minuten gültig, höchstens 5 Fehlversuche, neuer Code jederzeit ohne Wartezeit (alter Code sofort ungültig), einmalig und atomar verbraucht, an den Anmeldevorgang gebunden). Nur der Hash des Codes wird gespeichert.
2. Passwörter: Argon2id (PHP `password_hash`), Mindestlänge 12, Passwortmanager erlaubt. Rate Limits je Konto und Herkunft, gleichförmige Antworten gegen Account-Enumeration, CSRF-Schutz, Session-ID-Wechsel nach Erfolg. Fehlgeschlagener Mailversand umgeht den Code nie.
3. Passwort, Codes und Tokens erscheinen nie in Logs, URLs, Telemetrie oder PWA-Caches. Audit-Ereignisse enthalten nur Kennung und Ergebnis.
4. E-Mail-Codes sind nicht phishing-resistent; Passkeys/TOTP sind als spätere, optionale Verstärkung vorgesehen.
