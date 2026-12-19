# Zertifikate und Schlüssel

| Schlüssel | Zweck | Wo er liegt | Sicherung |
|---|---|---|---|
| age-Schlüssel | Inhalte ver-/entschlüsseln | nur lokal, nie auf dem Server | verschlüsselt und offline sichern; Verlust = private Entwürfe unlesbar |
| Verbindungsschlüssel | Anmeldung bei BlogSite | Gerät des Agenten/der App | **nicht kopieren**, bei Rechnerwechsel neu koppeln |

Verbindungszertifikate sind höchstens 400 Tage gültig. Eine Erneuerung erzeugt ein neues Schlüsselpaar; der alte Schlüssel bleibt bis zur ersten erfolgreichen Anfrage mit dem neuen erhalten. Bei Verdacht auf Diebstahl: Verbindung im Admin **widerrufen** und neu koppeln.
