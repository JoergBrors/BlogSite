# ADR-CONNECT-013 – Ergebnisse öffentlicher MCP-Aufträge optional unverschlüsselt
Status: angenommen auf ausdrückliche Anweisung des Betreibers (2026-12-22); schränkt den Grundsatz „keine Klartextentwürfe auf STRATO“ (AGENTS.md, ADR-CONNECT-005, ADR-CONNECT-010) für einen eng begrenzten Fall ein. **Vorläufig**: gilt „fürs Erste“, solange der Blog über KI-Clients befüllt wird; die Verschlüsselung bleibt als Option jederzeit wieder einschaltbar.

## Kontext
Eingaben über den MCP-Endpunkt sind per Definition öffentlich (ADR-CONNECT-010), der Auftragstext und der Artikeltext bei Überarbeitung/Review stammen aus veröffentlichten Inhalten. Die lokale Entschlüsselung jedes Ergebnisses (age) bremst das Befüllen des Blogs durch ein LLM, ohne dass dadurch ein privater Inhalt geschützt würde.

## Entscheidung
1. **Je Verarbeitungsgruppe** gibt es die Einstellung „Ergebnisse mit age verschlüsseln“ (`processing_groups.mcp_plain`). **Derzeit Standard: aus** (Klartext); jederzeit einschaltbar unter *MCP-Plattform → Verarbeitungsgruppe festlegen*.
2. **Geltungsbereich eng:** nur Ergebnisse von MCP-Aufträgen der Operationen `article.draft.request`, `article.revise.request`, `article.review.request`, nur für die zugewiesene Runtime des Auftrags und nur solange der Auftrag angenommen ist (`claimed|running|result_received`). `probe.ping` und alle anderen Läufe (Zeitplan, manuell, Befehle) bleiben **immer** verschlüsselt.
3. **Ablauf:** BlogSite teilt der Runtime beim Abruf die Zustellart mit (`delivery: plain|encrypted`). Die Runtime sendet bei `plain` `plaintext_b64` statt `ciphertext_b64`. Der Server nimmt Klartext nur an, wenn Punkt 2 erfüllt ist (sonst 422 `plaintext_not_allowed`), und markiert das Ergebnis (`agent_results.is_plain = 1`). Ist die Verschlüsselung eingeschaltet, wird Klartext abgelehnt.
4. **Anzeige und Weiterverarbeitung:** Die Ergebnis-Ansicht zeigt den Text (maskiert) und bietet ihn als `.md` an. **Entwürfe in BlogSite bleiben immer age-verschlüsselt**: „Als Entwurf übernehmen“ ist für Klartext-Ergebnisse nicht möglich; der Text wird in der Autoren-App eingefügt, dort geprüft und eingereicht. Veröffentlicht wird weiterhin nie automatisch.
5. **Grenzen:** Der Klartext liegt in MariaDB auf STRATO (und in deren Backups). Die Komponente darf für MCP-Aufträge nur öffentliche Eingaben verarbeiten; private Quellen oder Zugangsdaten dürfen nicht in Anweisungen dieser Komponente stehen. Private Schlüssel, Secrets und private Entwürfe bleiben unberührt.
6. **Rückweg:** Einschalten der Verschlüsselung wirkt für alle neu abgerufenen Aufträge; bereits gespeicherte Klartext-Ergebnisse bleiben bis zur Löschung/Verwerfung bestehen und sind in der Ansicht als unverschlüsselt gekennzeichnet.

## Folgen
Migration 030 (additiv, Standard `mcp_plain = 1`, `is_plain = 0`); Agent-DB v8 (`job_inbox.delivery`); Tests: Klartext nur bei angenommenem MCP-Auftrag, Gruppe mit `mcp_plain`, nie bei `probe.ping`/fremden Läufen; Agent: Klartext- und Chiffrat-Pfad.
