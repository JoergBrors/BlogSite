# ADR-INFRA-007 – Zentraler Sicherheitsmaildienst
Status: vorgeschlagen (2026-12-20), Auftrag UX-Redesign; siehe ADR-PLATFORM-001/-010

## Entscheidung
1. Alle Sicherheitsnachrichten (Einladung, Anmeldecode, Passwort zurücksetzen/geändert, Sicherheitswarnung, Kontosperrung, Zertifikatswarnung, kritischer Agentenfehler) versendet ausschließlich die zentrale Anwendung über die vorhandene Mail-Infrastruktur von brors.net. Agenten erhalten keine SMTP-Zugangsdaten.
2. Vorlagen deutsch/englisch, Absender zentral konfigurierbar und auf autorisierte brors.net-Adressen beschränkt. SPF, DKIM und DMARC sind Betriebsvoraussetzung (siehe Support).
3. Tests verwenden einen lokalen Mail-Fangdienst (Datei-/Mailpit-Zustellung); reale Versandtests nur mit ausdrücklicher Freigabe. Der Mailtransport setzt keine Entra-Anmeldung des Agent-Benutzers voraus.
