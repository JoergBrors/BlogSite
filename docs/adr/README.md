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
- [ADR-INFRA-006 – KI-Agent-Pool (MCP-, Recherche- und Crawler-Agenten)](ADR-INFRA-006-agent-pool.md)
- [ADR-I18N-001 – Mehrsprachigkeit (de, en)](ADR-I18N-001-multilingual.md)
- [ADR-AUTHOR-APP-001 – Lokale Autoren-App (PoC-Ergebnis)](ADR-AUTHOR-APP-001-local-author-app.md)

## Klarstellung ADR-006

Die mobile Tab-Bar bleibt auch im Lesemodus sichtbar; „Artikel wechseln“ sitzt als Aktion über der Tab-Bar. Das Technikjournal-Verhalten (Tab-Bar im Lesemodus ausgeblendet) wird nicht übernommen. Keine Folge-ADR nötig.
