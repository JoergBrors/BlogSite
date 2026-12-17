# BlogSite – verbindliche Entwicklungsregeln

Die Design-ADRs unter [docs/adr](docs/adr/README.md), das [Designsystem](docs/DESIGN-SYSTEM.md) und die [Abnahmekriterien](docs/DESIGN-ACCEPTANCE.md) sind für alle Frontend-Änderungen verbindlich. MUSS-Anforderungen sind abnahmekritisch. Abweichungen erfordern eine neue, ausdrücklich genehmigte ADR. Bei jeder Änderung betroffene ADRs und Tests dokumentieren.

Desktop und Mobile eigenständig optimieren; kurze Mauswege, Tastaturbedienung und Lesbarkeit priorisieren. PHP/MariaDB auf STRATO ohne dauerhaften Prozess; keine privaten Inhalte im Klartext auf dem Host oder im Cache. Keine Live-Deployments ohne ausdrückliche Freigabe.
