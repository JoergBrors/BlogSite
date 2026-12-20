# ADR-CONNECT-001 – Einheitliche Integrationsplattform „BlogSite Connect“
Status: angenommen (Freigabe durch den Auftraggeber 2026-12-19) · Datum: 2026-12-19 · Umsetzung: nicht implementiert, sofern nicht anders vermerkt

## Kontext
Technische Komponenten (Runner, Agent-Pool, MCP-Server, Author App, Azure Functions, KI-Anbieter, Crawler) werden heute auf drei Wegen angebunden: Entra-Maschinentokens (ADR-IAM, `/api/agent/*`), Agent-Pool mit `POOL_CONFIG_KEYS` ([ADR-INFRA-006](ADR-INFRA-006-agent-pool.md)) und Runner-Konfiguration. Das ist für Einzelne zu komplex (GUIDs, App-ID-URIs, JSON).

## Entscheidung
1. Es gibt **eine** Verbindungsverwaltung („Verbindungen“, ersetzt „Agent-Pool“ im Admin-Menü) für alle Komponententypen. Ein Typ ist nur ein Profil (Berechtigungs-Vorlage und Assistent), kein eigener Code-Pfad.
2. **Herstellerneutral**: Die Verbindung kennt keine KI-Anbieter. Anbieter sitzen hinter Adaptern in der externen Laufzeit ([ADR-AGENT-001](ADR-AGENT-001-declarative-agents.md)).
3. **Menschen** bleiben bei Entra ID ([ADR-IAM-001-010](ADR-IAM-001-010-identity-and-access-management.md)). **Technische Komponenten** brauchen keine Entra-App; sie authentifizieren sich per Zertifikat und signierten Anfragen ([ADR-CONNECT-002](ADR-CONNECT-002-certificate-auth.md)). Bestehende Entra-Maschinenidentitäten bleiben optional gültig; derselbe Endpunkt akzeptiert beide Verfahren (keine parallele API).
4. **Keine Vorgaben, die STRATO nicht erfüllt**: PHP/MariaDB, kein Dauerprozess, keine Pflicht für mTLS, Docker oder Node auf dem Webserver. Komponenten verbinden sich **ausgehend** per HTTPS und holen Aufträge ab ([ADR-AGENT-002](ADR-AGENT-002-job-processing.md)).
5. Bestehende Funktionen bleiben; der Agent-Pool wird kontrolliert abgelöst ([ADR-CONNECT-008](ADR-CONNECT-008-pool-migration.md)).

## Folgen
Eine Tabellenfamilie `connect_*`, eine Signaturprüfung, ein Admin-Bereich. Verwandt: [ADR-CONNECT-003](ADR-CONNECT-003-pairing.md), [-006](ADR-CONNECT-006-certificate-lifecycle.md), [-007](ADR-CONNECT-007-connection-ux.md).

## Fortschreibung (autonome Agenten, Dezember 2026)

Connect-API-Version **2**: Push-Endpunkte unter `/api/connect/agent/*`, Funktion `agent.sync` (und `agent.result`); `agent.claim` ist entfernt. Es gibt bewusst keinen globalen Scope `agent.tick` (ADR-CONNECT-009). Siehe [ADR-AGENT-003](ADR-AGENT-003-autonomous-agents.md).

**Fortschreibung (Control Plane):** Verbindungen sind Runtimes; Workloads brauchen kein eigenes Zertifikat. `author.submit` nur für `author_app` (ADR-PLATFORM-002). Siehe [ADR-PLATFORM-001](ADR-PLATFORM-001-control-plane.md).
