# Offene Punkte: Reenrichment, Fakten und PDF-Qualität (Stand DEV-Abnahme 2027-01-02)

Quelle: DEV-Abnahme GMM 600 (Catalog `blogsite.german-moto-masters-600-v2`, Version 3, Entwurf 5197, Antrag 4007). Alles unten ist **nicht umgesetzt**; die Einordnung „Ursache“ ist, wo angegeben, aus dem Code abgeleitet und am laufenden System **nicht belegt**. Bezug: ADR-CATALOG-033/034, `docs/REENRICHMENT-LAUF-CHECKLISTE.md`.

| ID | Punkt | Stand | Einordnung |
|---|---|---|---|
| OP-1 | **Fakten 0/46, Dokument-Cache ohne Faktenschema.** Der Deep-Link-Cache im Agent (`agent/src/catalog/worker.mjs`, `st.docs`) gilt nur für Link-Richtlinien-Hash und bei PDFs die Adapterversion, nicht für das Faktenschema. Fakten entstehen nur beim Abruf; zwischengespeicherte Seiten (bis 7 Tage) werden auch in einem freigegebenen Lauf (`force_fetch`/`full`) nicht neu abgerufen. | offen | vermutete Ursache, nicht am System belegt; wirkt auf das Kernziel 46 Fakten |
| OP-2 | **Reenrichment-Lauf nicht durchgeführt.** Antrag 4007 wartet auf Freigabe, keine Lauf-ID, kein Run-Report; Lifecycle-Nachweise 1/8. Warm-Lauf und selektive Neuauswertung nicht getestet. | offen | Betreiberaktion |
| OP-3 | **Runtime „Testdocker“ meldet 0.2.9 und Build `0.2.9` statt 0.2.10 / `0444dec`.** Image und `/data` nicht nachgewiesen; PDF-Adapter 2 läuft (Code von `b98aa9b`). | offen | Umstellung auf Image `dev-0444dec` durch den Betreiber |
| OP-4 | **Adapterversion je Revision nicht sichtbar.** Sie wird je Revision gespeichert (`technical_document_revisions.adapter_version/quality_status`), aber weder im MCP noch im Cockpit ausgewiesen; Revision 1 nicht von 2 unterscheidbar. | offen | Lücke der Umsetzung |
| OP-5 | **Parent-ID des Reglements wechselte (37209 → 37203).** Vermutung: mehrere Datensätze verlinken dasselbe PDF, der zuletzt übertragende setzt die Elternverknüpfung (nicht stabil). | offen | nicht geprüft |
| OP-6 | **Dokumentzahl 12 im Scope statt 11** laut Engineering-Referenz; 3 Dokumente außerhalb sind noch nicht als `out_of_scope` markiert (Markierung erst nach einem abgeschlossenen Lauf). | offen | Abgleich mit Referenz fehlt |
| OP-7 | **PDF-Vollständigkeit inhaltlich nicht bestätigt.** Belegt: 0 Steuer-/Ersatzzeichen, 6/6 Seiten, Schriften 11/11. Nicht belegt: vollständiger Text, Lesereihenfolge, Tabellen. Stichprobe gegen das Originaldokument fehlt. | offen | manuell |
| OP-8 | **Reglement-Warnung (Gültigkeit UNKNOWN, Frische WARN)** nach der Neuextraktion nicht bestätigt. | offen | prüfen |
| OP-9 | **Produktion:** Server-Stand `0444dec` ausgeliefert (Lauf 53227007960); Migrationen 081/082, neue Admin-Funktionen und Reenrichment/PDF auf Produktion nicht geprüft; Produktiv-Agent nicht ausgeliefert. | offen | siehe `docs/DEPLOY-PROTOKOLL-2027-01-02.md` |

Nicht zählen als erledigt: alles ohne Beleg. Reihenfolge: OP-3 (Agent) → OP-2 (Lauf) → OP-1/OP-4/OP-5 (Korrekturen, nur nach ausdrücklichem Auftrag).
