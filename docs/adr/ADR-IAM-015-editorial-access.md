# ADR-IAM-015: Redaktionelle Aufsicht und Zuweisung je Entwurf/Artikel

Status: angenommen (ausdrücklicher Auftrag des Betreibers: Administrator und Reviewer dürfen automatisch alles redaktionell bearbeiten; alle anderen nur, wenn ihnen ein Entwurf oder Artikel zugewiesen ist; der Besitzer bestimmt, wem er zuweist).
Ändert ADR-IAM-003 („Admin ohne redaktionelle Rechte“) **bewusst** für Prüfen und Bearbeiten; Veröffentlichen bleibt ausschließlich dem Publisher vorbehalten. Ergänzt ADR-IAM-006, ADR-CONNECT-014/015, ADR-UX-008.

## Entscheidung
- Neues Recht `editorial.all` (Administrator, Reviewer). Beide erhalten zusätzlich `draft.create`, `content.edit` und (Administrator) `review.perform`/`freigabe.view`. **Nicht** `publish`.
- Alle anderen Rollen sehen und bearbeiten nur **eigene** Entwürfe (Besitzer = Autor) und Artikel, deren `owner_oid` sie sind (gesetzt bei der ersten Veröffentlichung), sowie **zugewiesene**.
- Zuweisung (`editorial_assignments`, Migration 032): je Entwurf oder Artikel die Funktion **Bearbeiten** (Rollen Autor, Redakteur, Reviewer, Administrator) oder **Prüfen** (Redakteur, Reviewer, Publisher, Administrator). Vergeben und entziehen darf der Besitzer sowie Administrator/Reviewer; Zuweisbar sind nur bekannte Benutzer (frühere Anmeldung) mit passender Entra-Rolle. Seite `/workspace/zugriff/{entwurf|artikel}/ID`; Anzeige mit pseudonymer Kennung und Rollen (es werden weiterhin keine Namen gespeichert).
- Eine Prüf-Zuweisung ersetzt das globale Prüfrecht nur für diesen Entwurf (`Workflow::approve/reject($assigned)`). Agenten haben nie Prüf- oder Zugriffsrechte, auch nicht bei Zuweisung.
- **Vier-Augen-Prinzip bleibt:** Wer eine Fassung geschrieben oder mitbearbeitet hat (`drafts.editor_oids`), kann genau diese Fassung nicht selbst freigeben. Eigene Entwürfe sind nicht prüfbar; die Ein-Personen-Ausnahme (SEC-09) gilt unverändert.
- Verschlüsselte Entwürfe bleiben dem Server unlesbar; die Zuweisung steuert dort nur das Laden des Chiffrats zur Prüfung.

## Tests
`EditorialAccessTest` (Besitzer/Aufsicht/Zuweisung, fremde Rechte, Prüfen per Zuweisung, Mitbearbeiter kann nicht freigeben, Administrator veröffentlicht nie, Artikelbesitz), angepasste `AuthorizationTest`, `WorkflowTest`, `PlainReviewTest`, `ReviewTasksTest`. Seiten per synthetischer Sitzung (Administrator: 200; Redakteur ohne Zuweisung: Prüfen 403, Zugriff 404).
