# Secret-Rotationskonzept

**Stand: 2026-12-18 (Version 2).** Änderungsverlauf: V1 Inventar, Abläufe, Notfall, Prüfwerkzeug. V2 ergänzt Versandwege (Graph/SMTP) samt Exchange-Besonderheiten, `config/setup.secret`, Sitzungsinvalidierung, Rotationsprotokoll, Jahreskalender, Zertifikatsbenachrichtigung und die Verknüpfung mit ADR-SEC-001.

Gilt für BlogSite (PHP/MariaDB auf STRATO ohne Dauerprozess, Entra ID, lokale age-Verschlüsselung, externer Agenten-Runner). Entwurf zur Freigabe; die **Fristen sind Vorschläge** und müssen von dir bestätigt werden (ADR-SEC-001: Geheimnisse, Schlüsselverwaltung).

Grundsätze: keine Geheimnisse im Repository, in Logs, im Audit oder im PWA-Cache. Zertifikate statt Client Secrets. Rotation immer mit **Überlappung** (neu hinzufügen, umstellen, prüfen, alt entfernen), damit jederzeit ein Rückfall möglich ist. Die Anwendung gibt nie Geheimniswerte aus (`tools/secret-check.php`, `/admin`).

## 1. Inventar

| Geheimnis | Ort | Zweck | Vorschlag Frist | Rotation durch |
|---|---|---|---|---|
| Entra-Anmeldezertifikat (RSA 3072) | `ENTRA_CERT_PATH/KEY_PATH`, außerhalb Webroot, Schlüssel 0600 | Client Assertion für Anmeldung (OIDC) | 12 Monate, Start der Rotation ab 60 Tagen vor Ablauf | Admin |
| Mail-Versandzertifikat | `MAIL_CERT_PATH/KEY_PATH` | App-Token für Graph/SMTP | 12 Monate | Admin |
| `APP_SECRET` | `config/.env.local` | HMAC für Rate-Limits und IP-Hashes im Audit | 12 Monate oder bei Verdacht | Admin |
| Datenbankpasswort `DB_PASS` | `config/.env.local`, MariaDB | Datenbankzugriff (Least Privilege) | 12 Monate oder bei Verdacht | Admin |
| SMTP-Passwort `SMTP_PASS` (nur `plain`) | `config/.env.local` | SMTP-Anmeldung | 6 Monate; besser auf XOAUTH2 wechseln | Admin |
| Provider-API-Schlüssel (Anthropic/OpenAI) | **nur** Runner-Umgebung (GitHub Actions Secret o. Ä.) | Modellaufrufe | 90 Tage | Admin/Betreiber des Runners |
| Runner-Identität (Workload Identity) – entfällt seit Slice 5 (ADR-AGENT-003), Federated Credential in Entra entfernen | Entra Federated Credential | früher Maschinen-Token für die entfernte Agenten-API | kein Geheimnis; Subject-Bindung prüfen | Admin |
| `config/setup.secret` | lokal, 0600, außerhalb Webroot | HMAC für Rate-Limits **vor** der Konfiguration (nur Setup) | wird mit Setup-Abschluss durch `APP_SECRET` ersetzt; danach löschen | Admin |
| Bootstrap-Token | nur Hash, Setup | einmalige Einrichtung | einmalig, nach Setup ungültig | – |
| Private age-Schlüssel der Redakteure/Autoren | **nur lokal**, verschlüsselt (Passphrase), Offline-Backup | Entschlüsselung von Entwürfen/Ergebnissen | bei Verlust/Verdacht, sonst nach Bedarf (siehe 3.6) | jede Person |

Kein Geheimnis, aber konfigurationskritisch: Teamadresse und Absender (`NOTIFY_MAIL_TO/FROM`), `ENTRA_TENANT_ID`, Client-IDs. Bei Personalwechsel prüfen, ob die Teamadresse noch die richtigen Empfänger erreicht.

Zugriff auf Betriebsebene (Entra-Rollen „Application Administrator“, Exchange-Administration, STRATO-Kundenkonto, GitHub-Organisation) gehört nicht zu den Geheimnissen dieser Anwendung, ist aber bei jedem Personalwechsel mitzurotieren bzw. zu entziehen (Checkliste in Abschnitt 6).

Nicht rotierbar im üblichen Sinn: Passphrase der Autoren-App (Person wählt selbst, Länge ≥ 12).

## 2. Überwachung

- `php tools/secret-check.php` (monatlich per Cron oder von Hand, vor jedem Release): Ablauf in Tagen, Zertifikat passt zum Schlüssel, Schlüssel liegt nicht im Webroot, Dateirechte, Mindestlängen. Exitcode 1 bei Warnung.
- `/admin` zeigt dieselbe Übersicht (nur Admin). Stufen: **Warnung ab 60 Tagen**, **kritisch ab 14 Tagen** vor Ablauf oder abgelaufen.
- **Benachrichtigung:** `tools/notify-tasks.php` (täglich per Cron empfohlen) meldet ablaufende Zertifikate per E-Mail an das konfigurierte Teampostfach, je Zertifikat und Stufe (Warnung ≤ 60 Tage, kritisch ≤ 14 Tage, abgelaufen) genau einmal. Ein erneuertes Zertifikat hat einen neuen Fingerabdruck und löst wieder Meldungen aus. Die Nachricht nennt nur Bezeichnung und Restlaufzeit, nie Pfade, Fingerabdrücke oder Schlüssel. Ohne konfigurierten E-Mail-Weg (`NOTIFY_MAIL_*`) gibt es keine Meldung; dann bleiben nur `/admin` und `tools/secret-check.php`. Nicht abgedeckt: Ablauf von Provider-Schlüsseln und Passwörtern (kein Ablaufdatum bekannt) – dafür Kalendererinnerung gemäß Frist in Abschnitt 1.

## 3. Abläufe

### 3.1 Entra-Anmeldezertifikat (und 3.2 Mail-Zertifikat analog)

1. `php tools/rotate-cert.php entra` erzeugt ein **neues** Zertifikat neben dem aktiven (nie überschreibend) und nennt den Fingerabdruck.
2. Die `.cer`-Datei in der Entra-App-Registrierung **zusätzlich** hochladen (altes bleibt gültig).
3. Pfade in `config/.env.local` auf das neue Paar umstellen. Hinweis: Das Dev-/Prod-System liest die Konfiguration bei jeder Anfrage; kein Neustart nötig.
4. Prüfen: `tools/secret-check.php`; Anmeldung mit Test-Admin; bei Mail: ein Testversand (nur mit Freigabe).
5. Nach erfolgreicher Prüfung und mindestens einem Tag Beobachtung das alte Zertifikat in Entra entfernen und die alte Schlüsseldatei sicher löschen.
6. **Rückfall:** Pfade zurückstellen (altes Zertifikat ist in Entra noch vorhanden). Wegen SETUP-010 muss dies vor Produktion einmal geübt werden.

### 3.2 Mail-Versandzertifikat (Besonderheiten)

Gleicher Ablauf wie 3.1 mit `rotate-cert.php mail`; das neue `.cer` kommt in die **Versand-App-Registrierung** (`MAIL_CLIENT_ID`), nicht in die Anmelde-App. Zusätzlich gilt:
- `graph`: Die Exchange Application Access Policy hängt an der **App-ID**, nicht am Zertifikat; sie bleibt bei der Rotation bestehen. Nach dem Umstellen `Test-ApplicationAccessPolicy` für das Absenderpostfach erneut ausführen (erlaubt) und für ein anderes Postfach (verweigert).
- `smtp` + `xoauth2`: Dienstprinzipal und Postfachberechtigung bleiben bestehen; nur das Zertifikat wechselt.
- `smtp` + `plain`: Passwort im Postfach/Server ändern und `SMTP_PASS` im selben Wartungsfenster anpassen; besser auf XOAUTH2 wechseln.
- Prüfung nach Umstellung: genau ein Testversand mit ausdrücklicher Freigabe, danach `tools/notify-tasks.php` ohne Fehlermeldung im Log.

### 3.3 `APP_SECRET`

Neuen Zufallswert (≥ 32 Byte, Base64) in `config/.env.local` setzen. Folgen: Rate-Limit-Zähler und IP-Hashes ändern sich; **Audit-Ereignisse vor und nach der Rotation lassen sich über IP-Hashes nicht mehr korrelieren** (gewollt, im Audit-Export vermerken). Sitzungen bleiben gültig (sie hängen nicht an diesem Wert). Kein Überlappungsbedarf. `config/setup.secret` ist nach dem Setup nicht mehr nötig und wird gelöscht.

### 3.4 Datenbankpasswort

Zweiten Benutzer mit identischen Rechten anlegen oder Passwort per `ALTER USER` ändern und `DB_PASS` im selben Wartungsfenster anpassen; danach `tools/secret-check.php` und ein Seitenaufruf. Rückfall: altes Passwort wiederherstellen. Das Root-Passwort wird nie von der Anwendung genutzt und nie in Dateien abgelegt.

### 3.5 Provider-API-Schlüssel

Neuen Schlüssel beim Anbieter erzeugen, im Secret-Speicher des Runners ersetzen, einen manuellen Agentenlauf auslösen (Admin → „Jetzt auslösen“), danach den alten Schlüssel beim Anbieter widerrufen. Schlüssel liegen nie auf STRATO.

### 3.6 Private age-Schlüssel

Rotation ist aufwändig, weil bestehende Chiffrate den alten Schlüssel brauchen: neuen Schlüssel erzeugen, **beide** behalten, neue Empfänger in der Agentendefinition und in „Prüfer-Schlüssel“ eintragen, alte Entwürfe bei Bedarf lokal neu verschlüsseln. Bei Verlust ohne Backup sind Inhalte nicht wiederherstellbar (bewusst). Bei Verdacht auf Kompromittierung: Schlüssel sofort als Empfänger entfernen, betroffene Chiffrate neu verschlüsseln, Vorfall dokumentieren.

### 3.7 Sitzungen invalidieren

Nach Verdacht auf Kompromittierung (oder Wechsel von `APP_SECRET`, falls gewünscht) erzwingt das Leeren von `config/sessions` eine Neuanmeldung aller Personen. Rollenentzug in Entra wirkt nach der Revalidierungsfrist (Vorschlag 10 Minuten, `SESSION_REVALIDATE_SECONDS`; siehe ADR-IAM, Abschnitt Session-Revalidierung); für sofortige Wirkung die Sitzungen leeren.

## 4. Notfall (Verdacht auf Kompromittierung)

1. **Eindämmen:** betroffenes Geheimnis sofort ersetzen (Reihenfolge je nach Art: Provider-Schlüssel und Mail-Zertifikat zuerst, da extern nutzbar; dann DB-Passwort, `APP_SECRET`, Entra-Zertifikat).
2. In Entra Anmeldungen und App-Tokens prüfen; verdächtige Sitzungen beenden (`config/sessions` leeren erzwingt Neuanmeldung).
3. Audit auswerten (`/audit`, CSV-Export), Archive prüfen (`tools/audit-archive.php verify`).
4. Agenten deaktivieren, bis der Runner neue Schlüssel hat (Admin → Agenten).
5. Nachbereitung: Ursache klären, Vorfall im Betriebsprotokoll festhalten, Fristen anpassen.

## 5. Rotationsprotokoll und Kalender

- Jede Rotation wird in `docs/ROTATION-LOG.md` festgehalten (Datum, Geheimnis, durchgeführt von, Prüfergebnis, Rückfall nötig ja/nein). **Nie Werte, Pfade oder Fingerabdrücke eintragen.**
- Jahreskalender (Vorschlag): Quartalsweise `tools/secret-check.php` prüfen und Teamadresse/Zugriffe überprüfen; 90 Tage nach der letzten Rotation Provider-Schlüssel erneuern; 60 Tage vor Ablauf Zertifikate vorbereiten (die Benachrichtigung erinnert); jährlich Rückfallübung für Zertifikat und Datenbankpasswort auf dem Testsystem.

## 6. Personalwechsel (Checkliste)

Zugang in Entra (App-Rollen, Administratorrollen), Exchange, STRATO, GitHub und Provider-Konten entziehen; Teamadresse prüfen; wenn die Person Zugriff auf Schlüsseldateien oder Runner-Secrets hatte, die betroffenen Geheimnisse nach Abschnitt 3 rotieren; die private age-Schlüsseldatei der Person gehört der Person und wird nicht übernommen (Inhalte, die nur sie lesen konnte, sind weg, wenn kein weiterer Empfänger eingetragen war).

## 7. Nachweis und Tests

- Automatisiert: `tests/Unit/SecretInventoryTest.php` (Ablaufstufen, falsches Schlüsselpaar, Webroot, schwache Werte, keine Werte in der Ausgabe) und `tests/Unit/NotifierTest.php` (Zertifikatsmeldungen: einmal je Stufe, keine Geheimnisse, Wiederholung nach Versandfehler, neue Meldung nach Erneuerung). `tools/rotate-cert.php` wurde einmal von Hand geprüft (neues Paar erzeugt, zweiter Aufruf überschreibt nichts).
- **Nicht geprüft:** der komplette Rotationsablauf gegen einen echten Entra-Tenant (Upload, Umstellung, Rückfall) sowie die Datenbank-Passwortrotation auf STRATO. Beides ist vor Produktion zu üben und zu protokollieren (SETUP-010).
- Offen: Entscheidung über die Fristen, echter Mailtest, Aufnahme in `docs/DESIGN-ACCEPTANCE.md`/Betriebsprotokoll.
