# Author App – Azure Static Web App (Vorlage)

Nur eine Vorlage. **Nichts davon wird automatisch ausgeführt** (ADR-AUTHOR-APP-003; Freigabe des Auftraggebers erforderlich).

1. Ressourcengruppe getrennt vom BlogSite-Webspace anlegen und `main.bicep` bereitstellen:
   `az deployment group create -g <gruppe> -f main.bicep -p name=<name>` (vorher `--what-if`).
2. Deployment-Token der Static Web App als GitHub-Secret `AZURE_STATIC_WEB_APPS_API_TOKEN` in der Umgebung `author-app-static` ablegen (Umgebung mit Prüfern schützen).
3. Workflow `deploy-author-app-static` manuell starten (`confirm=DEPLOY`; mit `dry_run=true` wird nur gebaut und geprüft).
4. Erlaubte BlogSite-Ziele (`connect-src`) per Repository-Variable `AUTHOR_APP_CONNECT_ORIGINS` (https-Origins, kommagetrennt); ohne Wert sind keine Verbindungen erlaubt.

**Sicherheitshinweis:** Die gehostete Variante ist nicht gleichwertig mit einer lokal installierten, per Prüfsumme verifizierten App – wer die Auslieferung kontrolliert, kann dem Browser anderen Code liefern. Strenge CSP, SRI und fehlende Fremdskripte mindern das Risiko, schließen es nicht aus. Die App zeigt dazu einen Hinweis.
