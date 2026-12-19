# Author App

Die Author App läuft lokal im Browser und verschlüsselt private Entwürfe mit **age**, bevor sie den Rechner verlassen. Sie lädt keinen Code vom BlogSite-Webspace.

- Installation: ZIP aus den [Downloads](/support/downloads), **Prüfsumme prüfen**, entpacken und `node serve.mjs` starten.
- Es gibt zwei getrennte Schlüssel: den **age-Schlüssel** (Inhalte) und den **Verbindungsschlüssel** (Anmeldung bei BlogSite). Siehe [Zertifikate und Schlüssel](/support/zertifikate-und-schluessel).
- Eine **gehostete** Variante ist nicht gleichwertig mit einer lokalen, geprüften Installation: Wer die Auslieferung kontrolliert, kann dem Browser anderen Code liefern. Für vertrauliche Inhalte die lokale Variante nutzen.
