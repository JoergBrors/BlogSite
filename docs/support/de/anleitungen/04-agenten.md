# Agenten

Agenten holen Aufträge ab (Recherche, Zusammenfassung) und liefern **Entwürfe** zur menschlichen Prüfung. Sie haben nur die Rechte „Auftrag abholen“ und „Ergebnis liefern“ – nie Veröffentlichung oder Scheduler.

Profile: `connect` (nur Verbindung), `worker`/`research` (Aufträge verarbeiten), `mcp` (MCP-Gateway), `all-in-one`. Das Profil `crawler` prüft ausschließlich die in einem Agenten genannten https-Quellen (nur diese Hosts, nur öffentliche Adressen). Agenten legst du in der lokalen Oberfläche unter „Agenten“ an: Name, Aufgabe, Anweisungen, Anbieter (OpenAI, Anthropic, Google, Azure AI Foundry), Quellen, freigegebene Tools, Zeitplan und Limits. Die Prüfung durch einen Menschen ist Pflicht; Agenten veröffentlichen nie.

Eine Agentendefinition ist reine Konfiguration (Aufgabe, Anbieter, erlaubte Quellen und Tools, Limits). Sie verlangt immer eine Prüfung der Ergebnisse. Private Inhalte werden nicht an KI-Anbieter gesendet.
