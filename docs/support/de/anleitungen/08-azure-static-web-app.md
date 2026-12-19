# Author App als Static Web App

Optional kann die Author App als statische Seite bei Azure Static Web Apps betrieben werden – **getrennt vom BlogSite-Webspace**. Das Repository enthält dafür eine Bicep-Vorlage (`infra/author-app-static`) und einen manuell auszulösenden Workflow. Es wird nichts automatisch bereitgestellt.

Die Seite wird mit strenger Content-Security-Policy und Subresource Integrity ausgeliefert; Verbindungen sind nur zu ausdrücklich konfigurierten BlogSite-Adressen erlaubt. Beachte die Einschränkung zur gehosteten Variante unter [Author App](/support/author-app).
