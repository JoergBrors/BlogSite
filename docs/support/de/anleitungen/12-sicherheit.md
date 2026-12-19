# Sicherheit

- Private Inhalte liegen nur als age-Chiffrat auf dem Server; der Server entschlüsselt nie.
- Agenten und Apps können nie veröffentlichen; Veröffentlichung braucht menschliche Freigabe, gebunden an Version und Prüfsumme.
- Anfragen von Agenten sind signiert (Zertifikat, Zeitfenster, Einmal-Kennung gegen Wiederholung). Widerruf wirkt sofort.
- Geheimnisse (Provider-Schlüssel, private Schlüssel) stehen nie in Images, Repository oder Logs.
- Sicherheitslücken melde bitte vertraulich an die im Impressum genannte Adresse, nicht öffentlich.
