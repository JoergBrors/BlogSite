# ADR-PLATFORM-003 – Desired State und Reported State
Status: vorgeschlagen (2026-12-20), ergänzt ADR-AGENT-003; siehe ADR-PLATFORM-001

## Entscheidung
| Zustand | Führend |
|---|---|
| Gewünschte Workload-Konfiguration, Zuweisung, Zeitplan, Limits, Providerprofil, MCP-Zuweisung, Runtime-Benutzer | BlogSite (versioniert) |
| Angewendete Version/Prüfsumme, Betriebszustand, Scheduler, Jobs, Historie, Outbox, Fähigkeiten, Secret-Vorhandensein | Runtime |
| Provider-Zugangsdaten, private Verbindungsschlüssel, private age-Schlüssel | ausschließlich lokal |
| Ergebnisse, Review, Freigabe, Veröffentlichung | BlogSite (Ergebnisse als Chiffrat) |

Je Runtime gibt es eine monoton steigende **Desired-Version** mit Prüfsumme. Die Runtime meldet Zustand `synchronisiert`, `ausstehend`, `wartet auf lokale Freigabe` oder `fehlerhaft` (letzte gültige Version bleibt aktiv). Ein Zeitplan, den BlogSite zeigt, ist nur dann „nächster Lauf“, wenn die Runtime ihn bestätigt gemeldet hat (wie ADR-AGENT-007).
