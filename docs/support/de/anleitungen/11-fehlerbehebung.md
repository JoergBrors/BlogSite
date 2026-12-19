# Fehlerbehebung

- **Kopplung abgelehnt:** Code abgelaufen (15 Minuten), schon verwendet oder falsch getippt – neuen Code erzeugen.
- **„Abgelehnt (widerrufen, deaktiviert, abgelaufen oder Uhrzeit abweichend)“:** Status der Verbindung im Admin prüfen; die Uhr des Geräts muss auf ±2 Minuten stimmen.
- **Status bleibt „wartend“:** Die Verbindung muss im Admin bestätigt werden.
- **Oberfläche des Agenten nicht erreichbar:** Port 8787 belegt? Link mit Token aus `docker logs` verwenden; nur über `127.0.0.1`/`localhost` erreichbar.
- **Keine Verbindung hinter bestimmten Webhostern:** Manche Hoster entfernen unbekannte Header wie `Signature`. Das ist für STRATO noch nicht abschließend geprüft; bei Verdacht den Support des Hosters fragen.
