# E-Mail-Versand und Anmeldung der Agent-Benutzer

Einladungen, Passwort-Zurücksetzen und der 6-stellige Sicherheitscode werden per E-Mail von einer Adresse unter **brors.net** verschickt.

## Konfiguration
- Absender: Umgebungsvariable `SECURITY_MAIL_FROM` (Standard `security@brors.net`). Zulässig sind nur Adressen der Domains aus `SECURITY_MAIL_DOMAINS` (Standard `brors.net`).
- Der Versand läuft über den in der Administration unter **System → Einstellungen** eingerichteten Maildienst.
- Für zuverlässige Zustellung müssen für `brors.net` **SPF**, **DKIM** und **DMARC** beim Maildienst eingerichtet sein. Das lässt sich in BlogSite nicht prüfen; bitte beim Anbieter kontrollieren, bevor du Personen einlädst.

## Ablauf
1. Einladung unter **Sicherheit → Agent-Benutzer**. Der Link gilt 72 Stunden und ist einmalig.
2. Die Person vergibt ein Passwort (mindestens 12 Zeichen). Standardpasswörter gibt es nicht.
3. Anmeldung: Passwort, dann Code aus der E-Mail (5 Minuten, 5 Versuche, neuer Code jederzeit ohne Wartezeit, der alte wird dabei ungültig).
4. Passwort vergessen: Link zum Zurücksetzen (60 Minuten). Nach dem Zurücksetzen enden alle Sitzungen.

## Wenn keine E-Mail ankommt
Spam-Ordner prüfen, Adresse prüfen, im Audit-Protokoll nach dem Versand suchen und die Maildienst-Einstellungen testen („Testmail“). Passwörter und Codes stehen nie in Protokollen.

## Notzugang
Fällt der Maildienst aus, kommst du über die **Recovery-Passphrase** der lokalen Oberfläche weiter (nur für Administratoren, nur lokal).
