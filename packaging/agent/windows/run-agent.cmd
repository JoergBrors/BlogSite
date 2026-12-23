@echo off
rem Startet den BlogSite Agent (Aufgabe "BlogSite Agent", Konto LOCAL SERVICE). Einstellungen: %ProgramData%\BlogSite Agent\agent.env
setlocal
set "BASE=%ProgramData%\BlogSite Agent"
set "AGENT_DATA_DIR=%BASE%\data"
set "AGENT_PROFILE=worker"
set "AGENT_UI_BIND=127.0.0.1"
set "AGENT_UI_PORT=8787"
rem Ist der Port belegt (z. B. nach einem Neustart), nimmt der Agent den nächsten freien Port; die Adresse steht im Protokoll
set "AGENT_UI_PORT_SEARCH=50"
set "NODE_ENV=production"
if exist "%BASE%\agent.env" (
  for /f "usebackq eol=# tokens=1,* delims==" %%a in ("%BASE%\agent.env") do set "%%a=%%b"
)
cd /d "%~dp0"
"%~dp0node.exe" "%~dp0agent\src\main.mjs" > "%BASE%\agent.log" 2>&1
