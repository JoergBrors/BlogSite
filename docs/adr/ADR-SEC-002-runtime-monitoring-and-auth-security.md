# ADR-SEC-002 – Runtime-Monitoring und Authentifizierungssicherheit
Status: vorgeschlagen (2026-12-20), Auftrag UX-Redesign; siehe ADR-PLATFORM-001/-010

## Entscheidung
1. Monitoring-Daten enthalten nur technische Metadaten; verboten sind private Inhalte, Secrets, Schlüssel, vollständige Prompts, Passwörter und Codes.
2. Ein kompromittierter Control-Plane-Server darf keinen Zugriff auf lokale Secrets, private Schlüssel oder beliebige Befehle erhalten: sicherheitskritische Änderungen (Endpunkte, Hosts, Tools, Empfängerwechsel, Secret-Zuordnung) bleiben von der lokalen Freigabe abhängig (ADR-PLATFORM-009), unabhängig von zentralen Rollen.
3. Authentifizierungsdaten werden nie im Service-Worker-Cache abgelegt; Auth-Antworten sind `no-store`. Alle Anmelde- und Rollenereignisse sind auditiert (Kennung, Ergebnis, Herkunftshash).
