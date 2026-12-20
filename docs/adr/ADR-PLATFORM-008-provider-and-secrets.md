# ADR-PLATFORM-008 – Provider- und Secret-Verwaltung
Status: vorgeschlagen (2026-12-20), ergänzt ADR-AGENT-003; siehe ADR-PLATFORM-001

## Entscheidung
Zentral liegen **Providerprofile**: Name, Anbieter, Modell, erlaubte Endpunkte, Limits, **Secret-Referenz (nur ein Name)**, zugewiesene Runtimes. Den API-Schlüssel hält ausschließlich die Runtime (Umgebungsvariable `BLOGSITE_SECRET_<REF>`, Docker Secret `/run/secrets/<ref>` oder Cloud Managed Identity). Die Runtime meldet nur boolesch, ob die Referenz verwendbar ist. BlogSite kann Secrets weder lesen noch zurückfordern. Ein Workload darf nur Referenzen seines Providerprofils nutzen.
