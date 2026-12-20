# ADR-IAM-013 – Runtime-Sitzungen und Recovery
Status: vorgeschlagen (2026-12-20), Auftrag UX-Redesign; siehe ADR-PLATFORM-001/-010

## Entscheidung
1. Die Anmeldeseite liegt auf brors.org; die lokale Oberfläche startet den Vorgang (Authorization Code + PKCE, `localhost`-Redirect, Bindung an Runtime-ID und `state`). Der Code wird vom Agenten über den **zertifikatsgebundenen Connect-Kanal** (`/api/connect/agent/auth/exchange`, signiert mit dem Agentenzertifikat) eingelöst. Dadurch ist kein Signierschlüssel auf STRATO nötig (ADR-PLATFORM-001); die Autorisierung ist an genau diese Runtime gebunden und wirkt einmalig.
2. Die Antwort enthält Benutzer-ID, Anzeigename, Rollen für diese Runtime und eine Gültigkeit. Der Agent prüft Runtime-ID, `state`, PKCE-Verifier, Ablauf und erstellt eine lokale Sitzung (30 min Leerlauf, 8 h absolut).
3. Online prüft die Runtime Rollen und Sperren bei jedem Sync neu; Entzug wirkt spätestens nach dem nächsten Sync. Keine reguläre Offline-Neuanmeldung; bestehende Sitzungen gelten offline höchstens 30 Minuten ohne Berechtigung für administrative Änderungen.
4. Der lokale **Recovery-Zugang** (Passphrase, scrypt, einmal angezeigt, Sperre nach 5 Fehlversuchen) bleibt getrennt und ist die einzige Offline-Anmeldung. Das Start-Token dient nur der Ersteinrichtung.
