# Release-Manifest

Jedes Release enthält `release-manifest.json` und `SHA256SUMS`. Das Manifest nennt Version, Commit, Komponenten (Kern, Agent-Image mit **Digest**, Author App, Compose-Datei), Datenbankmigrationen, die Connect-API-Kompatibilität und alle Artefakte mit SHA-256.

Die Prüfung ist streng: Fehlt eine Datei, ist eine zusätzlich vorhanden oder stimmt eine Prüfsumme nicht, gilt das Release als ungültig. Die Downloads auf [dieser Seite](/support/downloads) entstehen ausschließlich aus dem Manifest dieser Installation.
