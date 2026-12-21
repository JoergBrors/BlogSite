# ADR-INFRA-008 – Azure Queue Storage als Auftragsvermittlung
Status: vorgeschlagen (2026-12-21)

## Entscheidung
- Nur Queue Storage (GPv2, LRS, EU), **kein Shared Key**, RBAC auf Queue-Ebene.
- BlogSite = Service Principal mit Zertifikat, Rolle *Queue Data Message Sender*; je Runtime eigener Service Principal und **lokal erzeugtes Zertifikat** (privater Schlüssel verlässt die Runtime nie), Rolle *Queue Data Message Processor*.
- Token per Entra client_credentials (`https://storage.azure.com/.default`) über `AppTokenProvider`/`ClientAssertion`; REST via curl/fetch, keine SDKs.
- Azure-, Connect- und age-Schlüssel strikt getrennt. Queue-Nachrichten <64 KiB, nur neutrale Metadaten.
- Ressourcen legt der Betreiber an; BlogSite liefert To-do-Liste und CLI-Skripte, keine automatische Bereitstellung. Echte Tests nur nach ausdrücklicher Freigabe.
