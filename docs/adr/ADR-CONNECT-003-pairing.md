# ADR-CONNECT-003 – Pairing und Erstregistrierung
Status: angenommen (Freigabe durch den Auftraggeber 2026-12-19) · Datum: 2026-12-19 · Umsetzung: nicht implementiert, sofern nicht anders vermerkt

## Ablauf (Assistent im Admin, ohne Kommandozeile)
1. Typ wählen, Namen vergeben, Funktionen/Berechtigungen aus Vorlagen wählen.
2. BlogSite erzeugt einen **Kopplungscode**: 128 Bit aus `random_bytes`, Base32 in Gruppen (z. B. `ABCD-EFGH-…`); gespeichert wird nur der **SHA-256-Hash**, mit Ablauf (15 min), **einmalig**, an Name und Berechtigungen gebunden. Anzeige nur einmal.
3. Die Komponente erzeugt lokal Schlüsselpaar und selbstsigniertes Zertifikat und sendet `POST /api/connect/pair` mit Code, Zertifikat und **Besitznachweis** (Signatur über Code und Server-Challenge mit dem neuen Schlüssel).
4. BlogSite prüft Code (zeitkonstant, nicht abgelaufen, unbenutzt), Besitznachweis und Zertifikatsprofil (P-256, Gültigkeit ≤ 400 Tage), speichert Zertifikat und Fingerabdruck und **verbraucht den Code atomar** (Transaktion; zweiter Versuch scheitert).
5. Der Administrator bestätigt die Verbindung im Assistenten (Fingerabdruck wird angezeigt, Verbindungstest), erst dann ist sie aktiv.

## Schutz gegen Angriffe
Rate Limit je IP und global für `/api/connect/pair`; Fehlversuche lassen sich keinem Code zuordnen (nur der Hash ist bekannt), deshalb gilt ein Limit je Absender (10 pro 10 min) und global (60 pro Stunde); einheitliche Fehlermeldung ohne Unterscheidung „falsch/abgelaufen“; Audit für alles. Die Komponente darf den Code nach Erfolg nicht speichern. Der private Schlüssel wird nie übertragen.

Verwandt: [ADR-CONNECT-002](ADR-CONNECT-002-certificate-auth.md), [ADR-CONNECT-007](ADR-CONNECT-007-connection-ux.md).
