# Agenten

Agenten holen Aufträge ab (Recherche, Zusammenfassung) und liefern **Entwürfe** zur menschlichen Prüfung. Sie haben nur die Rechte „Auftrag abholen“ und „Ergebnis liefern“ – nie Veröffentlichung oder Scheduler.

Profile: `connect` (nur Verbindung), `worker`/`research` (Aufträge verarbeiten), `mcp` (MCP-Gateway), `all-in-one`. Das Profil `crawler` ist noch nicht verfügbar.

Eine Agentendefinition ist reine Konfiguration (Aufgabe, Anbieter, erlaubte Quellen und Tools, Limits). Sie verlangt immer eine Prüfung der Ergebnisse. Private Inhalte werden nicht an KI-Anbieter gesendet.
