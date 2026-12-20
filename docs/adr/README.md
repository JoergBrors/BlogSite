# Verbindliche Design-ADRs

Stand: 2026-12-17. Alle Entscheidungen verbindlich; Änderungen nur per genehmigter Folge-ADR. Werte sind projektspezifisch, nicht zwingend Apple-Vorgaben. Visuelle Browserprüfung und Messung der Mauswege stehen aus; Aktualität der Apple-Referenzen bei Implementierung verifizieren.

- [ADR-001 – Apple Human Interface Guidelines](ADR-001-apple-design.md)
- [ADR-002 – Liquid Glass](ADR-002-liquid-glass.md)
- [ADR-003 – Desktop-Arbeitsbereich](ADR-003-desktop-layout.md)
- [ADR-004 – Minimale Mauswege](ADR-004-minimal-mouse-travel.md)
- [ADR-005 – Tastaturbedienung](ADR-005-keyboard-navigation.md)
- [ADR-006 – Mobile Navigation](ADR-006-mobile-navigation.md)
- [ADR-007 – Mobiler Artikelwechsel](ADR-007-bottom-sheet.md)
- [ADR-008 – Adaptive Bildschirmarchitektur](ADR-008-responsive-layout.md)
- [ADR-009 – Zentraler Suchprompt](ADR-009-search.md)
- [ADR-010 – Navigationszustand](ADR-010-navigation-state.md)
- [ADR-011 – Lesemodus](ADR-011-reader.md)
- [ADR-012 – Design-Tokens](ADR-012-design-tokens.md)
- [ADR-013 – Hell- und Dunkelmodus](ADR-013-dark-mode.md)
- [ADR-014 – Barrierefreiheit](ADR-014-accessibility.md)
- [ADR-015 – Performance vor Effekten](ADR-015-performance.md)
- [ADR-016 – PWA und Datenschutz](ADR-016-pwa-privacy.md)

## Weitere verbindliche ADRs

- [ADR Design-IP und Legal Compliance](ADR-Design-IP-and-Legal-Compliance.md) – Vorrang bei Konflikten
- [ADR-GENERAL-USAGE – Redaktion und Artikelerstellung](ADR-GENERAL-USAGE.md)
- [ADR-IAM-001–010 – Identity und Access Management](ADR-IAM-001-010-identity-and-access-management.md)
- [ADR-SEC-001 – Security-Architektur](ADR-SEC-001-Security-Architecture.md)
- [ADR Application Bootstrap und Setup-Wizard](ADR-Application-Bootstrap-and-Setup-Wizard.md) (Status: vorgeschlagen)
- [ADR-INFRA-005 – STRATO-Hosting und Agenten-Scheduling](ADR-INFRA-005-strato-hosting-and-agent-scheduling.md) (zuvor ADR-005; Umbenennung wegen doppelter Nummer mit ADR-005 Tastaturbedienung)
- [ADR-INFRA-006 – KI-Agent-Pool (abgelöst durch Connect)](ADR-INFRA-006-agent-pool.md)
- [ADR-I18N-001 – Mehrsprachigkeit (de, en)](ADR-I18N-001-multilingual.md)
- [ADR-AUTHOR-APP-001 – Lokale Autoren-App (PoC-Ergebnis)](ADR-AUTHOR-APP-001-local-author-app.md)

## Klarstellung ADR-006

Die mobile Tab-Bar bleibt auch im Lesemodus sichtbar; „Artikel wechseln“ sitzt als Aktion über der Tab-Bar. Das Technikjournal-Verhalten (Tab-Bar im Lesemodus ausgeblendet) wird nicht übernommen. Keine Folge-ADR nötig.

## BlogSite Connect, Agenten, Release, Support (Entwurf, Phase 1)

Status: **angenommen** (Freigabe 2026-12-19); Umsetzung je Phase, Stand im Plan. Plan und Stand: [docs/CONNECT-PLAN.md](../CONNECT-PLAN.md).

- [ADR-CONNECT-001 – Einheitliche Integrationsplattform](ADR-CONNECT-001-integration-platform.md)
- [ADR-CONNECT-002 – Zertifikatsbasierte Authentifizierung](ADR-CONNECT-002-certificate-auth.md)
- [ADR-CONNECT-003 – Pairing und Erstregistrierung](ADR-CONNECT-003-pairing.md)
- [ADR-CONNECT-004 – Docker-Integration](ADR-CONNECT-004-docker-integration.md)
- [ADR-CONNECT-005 – MCP Gateway](ADR-CONNECT-005-mcp-gateway.md)
- [ADR-CONNECT-006 – Zertifikatslebenszyklus](ADR-CONNECT-006-certificate-lifecycle.md)
- [ADR-CONNECT-007 – Verbindungsverwaltung und UX](ADR-CONNECT-007-connection-ux.md)
- [ADR-CONNECT-008 – Ablösung und Migration des Agent-Pools](ADR-CONNECT-008-pool-migration.md)
- [ADR-AGENT-001 – Declarative Agents](ADR-AGENT-001-declarative-agents.md)
- [ADR-AGENT-002 – Externe Job-Verarbeitung](ADR-AGENT-002-job-processing.md)
- [ADR-AGENT-003 – Autonome Agenten](ADR-AGENT-003-autonomous-agents.md)
- [ADR-AGENT-004 – Push-Kommunikation und Outbox](ADR-AGENT-004-push-and-outbox.md)
- [ADR-AGENT-005 – Lokaler Jobspeicher](ADR-AGENT-005-local-job-store.md)
- [ADR-AGENT-006 – Offline-Betrieb und Wiederanlauf](ADR-AGENT-006-offline-and-recovery.md)
- [ADR-AGENT-007 – Zentrale Steuerung](ADR-AGENT-007-central-control.md)
- [ADR-CONNECT-009 – Agentenregistrierung und Push-Schnittstelle](ADR-CONNECT-009-agent-registration-push.md)
- [ADR-PLATFORM-001 – Zentrale Control Plane](ADR-PLATFORM-001-control-plane.md)
- [ADR-PLATFORM-002 – Runtime- und Workload-Modell](ADR-PLATFORM-002-runtime-and-workload.md)
- [ADR-PLATFORM-003 – Desired State und Reported State](ADR-PLATFORM-003-desired-and-reported-state.md)
- [ADR-PLATFORM-004 – Konfigurationsverteilung](ADR-PLATFORM-004-config-distribution.md)
- [ADR-PLATFORM-005 – Workload-Zuweisung und Migration](ADR-PLATFORM-005-assignment-and-migration.md)
- [ADR-PLATFORM-006 – Zentrale Runtime-Benutzerverwaltung](ADR-PLATFORM-006-runtime-user-management.md)
- [ADR-PLATFORM-007 – Rollen und Berechtigungen](ADR-PLATFORM-007-roles-and-permissions.md)
- [ADR-PLATFORM-008 – Provider- und Secret-Verwaltung](ADR-PLATFORM-008-provider-and-secrets.md)
- [ADR-PLATFORM-009 – Lokale Vertrauensgrenzen](ADR-PLATFORM-009-local-trust-boundaries.md)
- [ADR-PLATFORM-010 – Einheitliches Administrationsdesign](ADR-PLATFORM-010-admin-design.md)
- [ADR-AUTHOR-APP-002 – Connect-Integration](ADR-AUTHOR-APP-002-connect-integration.md)
- [ADR-AUTHOR-APP-003 – Eigenständiges Deployment](ADR-AUTHOR-APP-003-standalone-deployment.md)
- [ADR-AUTHOR-APP-004 – Schlüsselverwaltung](ADR-AUTHOR-APP-004-key-management.md)
- [ADR-RELEASE-001 – Komponentenübergreifende Versionierung](ADR-RELEASE-001-versioning.md)
- [ADR-RELEASE-002 – Docker Container Registry](ADR-RELEASE-002-container-registry.md)
- [ADR-RELEASE-003 – Supply-Chain-Sicherheit](ADR-RELEASE-003-supply-chain.md)
- [ADR-SUPPORT-001 – Öffentlicher Supportbereich](ADR-SUPPORT-001-support-area.md)
- [ADR-LEGAL-001 – Rechtliche Seiten und Betreiberkonfiguration](ADR-LEGAL-001-legal-pages.md)
