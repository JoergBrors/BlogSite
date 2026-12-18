# Secret-Rotationskonzept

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
| Runner-Identität (Workload Identity) | Entra Federated Credential | Maschinen-Token für Agenten-API | kein Geheimnis; Subject-Bindung prüfen | Admin |
| Bootstrap-Token | nur Hash, Setup | einmalige Einrichtung | einmalig, nach Setup ungültig | – |
| Private age-Schlüssel der Redakteure/Autoren | **nur lokal**, verschlüsselt (Passphrase), Offline-Backup | Entschlüsselung von Entwürfen/Ergebnissen | bei Verlust/Verdacht, sonst nach Bedarf (siehe 3.6) | jede Person |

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

### 3.3 `APP_SECRET`

Neuen Zufallswert (≥ 32 Byte, Base64) in `config/.env.local` setzen. Folgen: Rate-Limit-Zähler und IP-Hashes ändern sich; **Audit-Ereignisse vor und nach der Rotation lassen sich über IP-Hashes nicht mehr korrelieren** (gewollt, im Audit-Export vermerken). Sitzungen bleiben gültig (sie hängen nicht an diesem Wert). Kein Überlappungsbedarf.

### 3.4 Datenbankpasswort

Zweiten Benutzer mit identischen Rechten anlegen oder Passwort per `ALTER USER` ändern und `DB_PASS` im selben Wartungsfenster anpassen; danach `tools/secret-check.php` und ein Seitenaufruf. Rückfall: altes Passwort wiederherstellen. Das Root-Passwort wird nie von der Anwendung genutzt und nie in Dateien abgelegt.

### 3.5 Provider-API-Schlüssel

Neuen Schlüssel beim Anbieter erzeugen, im Secret-Speicher des Runners ersetzen, einen manuellen Agentenlauf auslösen (Admin → „Jetzt auslösen“), danach den alten Schlüssel beim Anbieter widerrufen. Schlüssel liegen nie auf STRATO.

### 3.6 Private age-Schlüssel

Rotation ist aufwändig, weil bestehende Chiffrate den alten Schlüssel brauchen: neuen Schlüssel erzeugen, **beide** behalten, neue Empfänger in der Agentendefinition und in „Prüfer-Schlüssel“ eintragen, alte Entwürfe bei Bedarf lokal neu verschlüsseln. Bei Verlust ohne Backup sind Inhalte nicht wiederherstellbar (bewusst). Bei Verdacht auf Kompromittierung: Schlüssel sofort als Empfänger entfernen, betroffene Chiffrate neu verschlüsseln, Vorfall dokumentieren.

## 4. Notfall (Verdacht auf Kompromittierung)

1. **Eindämmen:** betroffenes Geheimnis sofort ersetzen (Reihenfolge je nach Art: Provider-Schlüssel und Mail-Zertifikat zuerst, da extern nutzbar; dann DB-Passwort, `APP_SECRET`, Entra-Zertifikat).
2. In Entra Anmeldungen und App-Tokens prüfen; verdächtige Sitzungen beenden (`config/sessions` leeren erzwingt Neuanmeldung).
3. Audit auswerten (`/audit`, CSV-Export), Archive prüfen (`tools/audit-archive.php verify`).
4. Agenten deaktivieren, bis der Runner neue Schlüssel hat (Admin → Agenten).
5. Nachbereitung: Ursache klären, Vorfall im Betriebsprotokoll festhalten, Fristen anpassen.

## 5. Nachweis und Tests

- Automatisiert: `tests/Unit/SecretInventoryTest.php` (Ablaufstufen, falsches Schlüsselpaar, Webroot, schwache Werte, keine Werte in der Ausgabe) und `tests/Unit/NotifierTest.php` (Zertifikatsmeldungen: einmal je Stufe, keine Geheimnisse, Wiederholung nach Versandfehler, neue Meldung nach Erneuerung). `tools/rotate-cert.php` wurde einmal von Hand geprüft (neues Paar erzeugt, zweiter Aufruf überschreibt nichts).
- **Nicht geprüft:** der komplette Rotationsablauf gegen einen echten Entra-Tenant (Upload, Umstellung, Rückfall) sowie die Datenbank-Passwortrotation auf STRATO. Beides ist vor Produktion zu üben und zu protokollieren (SETUP-010).
- Offen: Entscheidung über die Fristen, echter Mailtest, Aufnahme in `docs/DESIGN-ACCEPTANCE.md`/Betriebsprotokoll.
