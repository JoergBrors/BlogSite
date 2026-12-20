# UX-Redesign, Agent Cockpit und eigenständige Agent-Anmeldung

## Inhalt
- **Management Center**: Sidebar-Shell, Design System 2.0 (Hell/Dunkel/System), Cockpit, Systemzustand getrennt.
- **Komponenten**: Assistent, Reiter, grafischer Zeitplaneditor, „Einrichtung erforderlich“ statt Fehlläufen, „Jetzt ausführen“.
- **Empfängerschlüssel**: zentrale Verwaltung öffentlicher age-Schlüssel; Agent verlangt lokale Freigabe neuer/geänderter Schlüssel.
- **Monitoring** und Vollbild-Monitormodus; Agent meldet nur technische Messwerte.
- **Agent-Anmeldung ohne Entra ID**: Passwort + E-Mail-Code über BlogSite, PKCE, Einlösung über den zertifikatsgebundenen Kanal; Rollen, Sitzungswiderruf.
- **Lokales Agent Cockpit** im gleichen Design.
- Support de/en (Management Center, Mailversand), ADR-UX-001…005, ADR-IAM-011…014, ADR-INFRA-007, ADR-SEC-002.

## Migrationen (additiv, laufen automatisch)
021 `agent_identity`, 022 `age_recipients`, 023 `runtime_metrics`. Agent-DB wird auf v5 migriert (Sicherung vor Migration).

## Tests
PHPUnit 468 · Agent 79 · Runner 20 · E2E (admin-audit, components-admin, monitoring, agents-admin, connect-admin, admin-settings) · Docker-Integrationstest 32/32 · Token-Lint, Kontrast, Release-Parität.

## Maßnahmen für die Inbetriebnahme (Nutzer)
1. Mailabsender `SECURITY_MAIL_FROM` und Maildienst prüfen; **SPF/DKIM/DMARC für brors.net** einrichten (nicht automatisch prüfbar).
2. Die Entra-App-Registrierung für den Agenten **entfällt**.
3. Neues Agent-Image bauen und den Container aktualisieren (Monitoring und Cockpit brauchen die neue Version); nicht ohne Auftrag geschehen.
4. Alten Kopplungscode aus früherem Screenshot ungültig machen.
5. Nach dem Update neue/geänderte Empfängerschlüssel lokal freigeben.

## Grenzen
Nicht umgesetzt: Laufhistorie-/Kosten-Reiter, Duplizieren/Archivieren, Monitoring-Filter nach Komponente/Provider, geschätzte Kosten, automatischer Ansichtswechsel, Runtime-Detail mit Reitern. Nicht geprüft: echter Mailversand, Screenreader, Browser außer Edge, ARM64, Produktion. **Kein Deploy ohne Backup, Dry-Run und Freigabe.**

🤖 Generated with [Claude Code](https://claude.com/claude-code)
