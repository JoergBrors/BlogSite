// Azure Static Web App für die gehostete Author App (ADR-AUTHOR-APP-003). VORLAGE – wird von keinem Workflow ausgeführt.
// Bereitstellung nur manuell und nur nach ausdrücklicher Freigabe, in einem Abonnement/einer Ressourcengruppe, die vom BlogSite-Webspace getrennt sind.
// Die App ist rein statisch; es gibt keine Funktionen, keine Datenbank, keine Geheimnisse in dieser Vorlage.
targetScope = 'resourceGroup'

@description('Name der Static Web App (global eindeutig im Standard-Hostnamen).')
@minLength(2)
@maxLength(40)
param name string

@description('Region. Static Web Apps unterstützen nur wenige Regionen.')
@allowed(['westeurope', 'westus2', 'centralus', 'eastus2', 'eastasia'])
param location string = 'westeurope'

@description('Standard bietet u. a. Zugriffsbeschränkung und mehr Header-Kontrolle; Free genügt für den Test.')
@allowed(['Free', 'Standard'])
param sku string = 'Standard'

@description('Öffentlichen Netzwerkzugriff erlauben. Für Tests mit eingeschränktem Kreis auf Disabled setzen und per Private Endpoint nutzen (nur Standard).')
@allowed(['Enabled', 'Disabled'])
param publicNetworkAccess string = 'Enabled'

resource site 'Microsoft.Web/staticSites@2023-12-01' = {
  name: name
  location: location
  sku: { name: sku, tier: sku }
  properties: {
    // Keine Repository-Anbindung und kein Build durch Azure: Das Artefakt kommt aus dem geprüften Release (deploy-author-app-static.yml, manuell).
    stagingEnvironmentPolicy: 'Disabled'
    allowConfigFileUpdates: true
    publicNetworkAccess: publicNetworkAccess
  }
  tags: { purpose: 'blogsite-author-app', managedBy: 'bicep-template' }
}

output defaultHostname string = site.properties.defaultHostname
output resourceId string = site.id
