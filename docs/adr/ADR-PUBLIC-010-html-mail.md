# ADR-PUBLIC-010: HTML-Mails mit Button und Details

Status: angenommen (ausdrücklich vom Betreiber beauftragt)

## Entscheidung
- `MailTemplate` erzeugt eine schlichte HTML-Mail (Tabellenlayout, Inline-Styles, keine Bilder/Schriften/Tracking) mit Titel, Einleitung, Detailtabelle und Button samt Klartextfassung. Buttonziele nur `https`.
- Versandwege mit `HtmlMailer` (PHP-`mail`, SMTP: multipart/alternative; Graph: HTML; Datei: beides) senden HTML; andere Mailer bekommen den Text.
- Prüfaufgaben-Mails zeigen jetzt Anzahl, insgesamt offene Aufgaben und ältesten offenen Eingang plus Button „Prüfaufgaben öffnen“; **weiterhin keine Titel, Inhalte oder Agentennamen** (ADR-CONNECT/Notifier). Zertifikats-Mails als Tabelle mit Button.
- Abonnenten-Mails (ADR-PUBLIC-007) nutzen dieselbe Vorlage.

## Tests
`tests/Unit/MailTemplateTest.php`, `NotifierTest.php` (DB nötig).
