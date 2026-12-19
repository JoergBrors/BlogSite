# MCP-Tools freigeben

Der Agent kann lokale MCP-Server nutzen (stdio oder Streamable HTTP). Die Server stehen in der Datei `mcp.json` im Datenvolumen.

- Erkannte Tools sind zunächst **gesperrt**. In der lokalen Oberfläche gibst du jedes Tool einzeln mit Scope, Zeitlimit, Größenlimit und Aufrufbudget frei.
- Ändert sich Beschreibung oder Schema eines freigegebenen Tools, wird es automatisch wieder gesperrt.
- Ergebnisse gelten als **nicht vertrauenswürdige Daten**, nie als Anweisung. Zugriffe auf private oder lokale Netzadressen werden blockiert.
- Jeder Aufruf wird ohne Inhalte protokolliert (Tool, Hash der Argumente, Dauer, Größe).
