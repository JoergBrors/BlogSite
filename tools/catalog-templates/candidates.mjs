// Kandidaten für die mitgelieferten Catalog-Templates (ADR-CATALOG-002). Aufgenommen werden nur Quellen, die `check-sources.mjs`
// real abrufen und parsen konnte; der Rest steht mit Befund in docs/CATALOG-SOURCES.md. Quellen starten in BlogSite deaktiviert.
const rss = (id, name, url, trust = 'official', extra = {}) => ({ id, name, type: 'rss', url, trust, ...extra });
const atom = (id, name, url, trust = 'official') => ({ id, name, type: 'atom', url, trust });
const json = (id, name, url, trust, rules) => ({ id, name, type: 'json', url, trust, rules });

export const TEMPLATES = [
  { id: 'blogsite.security-radar', name: 'Security Radar', category: 'security', description: 'CVE, Schwachstellen, Bedrohungen und Sicherheitsupdates.', sources: [
    json('cisa-kev', 'CISA Known Exploited Vulnerabilities', 'https://www.cisa.gov/sites/default/files/feeds/known_exploited_vulnerabilities.json', 'official', { items: 'vulnerabilities', map: { external_id: 'cveID', title: 'vulnerabilityName', summary: 'shortDescription', published_at: 'dateAdded', vendor: 'vendorProject', products: 'product' } }),
    json('github-advisories', 'GitHub Advisory Database', 'https://api.github.com/advisories?per_page=40', 'official', { map: { external_id: 'ghsa_id', title: 'summary', summary: 'description', canonical_url: 'html_url', published_at: 'published_at', updated_at: 'updated_at', classification: 'severity' } }),
    rss('sans-isc', 'SANS Internet Storm Center', 'https://isc.sans.edu/rssfeed.xml', 'community'),
    rss('msrc', 'Microsoft Security Response Center', 'https://api.msrc.microsoft.com/update-guide/rss'),
    rss('cert-bund', 'BSI CERT-Bund Sicherheitshinweise', 'https://wid.cert-bund.de/content/public/securityAdvisory/rss'),
    rss('cisco-psirt', 'Cisco Security Advisories', 'https://sec.cloudapps.cisco.com/security/center/psirtrss20/CiscoSecurityAdvisory.xml'),
    rss('fortinet-psirt', 'Fortinet PSIRT', 'https://filestore.fortinet.com/fortiguard/rss/ir.xml'),
    rss('bsi-kurzinfo', 'BSI Kurzinformationen', 'https://www.bsi.bund.de/SiteGlobals/Functions/RSSFeed/RSSNewsfeed/RSSNewsfeed_Kurzinformationen.xml'),
    rss('enisa-news', 'ENISA News', 'https://www.enisa.europa.eu/news/rss'),
  ] },
  { id: 'blogsite.microsoft-azure', name: 'Microsoft Azure', category: 'cloud', description: 'Neue Dienste, Preview, General Availability und Retirements.', sources: [
    rss('azure-updates', 'Azure Updates', 'https://www.microsoft.com/releasecommunications/api/v2/azure/rss'),
    rss('azure-blog', 'Azure Blog', 'https://azure.microsoft.com/en-us/blog/feed/'),
    rss('azure-announcements', 'Azure Announcements', 'https://azure.microsoft.com/en-us/blog/content-type/announcements/feed/'),
    rss('azure-devops-blog', 'Azure DevOps Blog', 'https://devblogs.microsoft.com/devops/feed/'),
    rss('azure-status', 'Azure Status', 'https://rssfeed.azure.status.microsoft/en-us/status/feed/'),
    atom('azure-sdk', 'Azure SDK Releases', 'https://azure.github.io/azure-sdk/feed.xml'),
    rss('azure-sdk-blog', 'Azure SDK Blog', 'https://devblogs.microsoft.com/azure-sdk/feed/'),
  ] },
  { id: 'blogsite.microsoft-365', name: 'Microsoft 365 / Office 365', category: 'cloud', description: 'Roadmap, Teams, Exchange, SharePoint und Copilot (öffentliche Quellen; das Message Center ist privat und nicht enthalten).', sources: [
    rss('m365-roadmap', 'Microsoft 365 Roadmap', 'https://www.microsoft.com/releasecommunications/api/v2/m365/rss'),
    rss('m365-dev-blog', 'Microsoft 365 Developer Blog', 'https://devblogs.microsoft.com/microsoft365dev/feed/'),
    rss('ms-security-blog', 'Microsoft Security Blog', 'https://www.microsoft.com/en-us/security/blog/feed/'),
    rss('m365-community-blog', 'Microsoft 365 Blog (Community Hub)', 'https://techcommunity.microsoft.com/gxcuf89792/rss/board?board.id=Microsoft365Blog'),
    rss('teams-blog', 'Microsoft Teams Blog', 'https://techcommunity.microsoft.com/gxcuf89792/rss/board?board.id=MicrosoftTeamsBlog'),
    rss('exchange-blog', 'Exchange Team Blog', 'https://techcommunity.microsoft.com/gxcuf89792/rss/board?board.id=Exchange'),
  ] },
  { id: 'blogsite.apple-macos', name: 'Apple & macOS', category: 'endpoint', description: 'Betriebssysteme, Sicherheitsupdates und Mac Administration.', sources: [
    rss('apple-dev-news', 'Apple Developer News', 'https://developer.apple.com/news/rss/news.rss'),
    rss('apple-dev-releases', 'Apple Developer Releases', 'https://developer.apple.com/news/releases/rss/releases.rss'),
    rss('apple-newsroom', 'Apple Newsroom', 'https://www.apple.com/newsroom/rss-feed.rss'),
    json('sofa-macos', 'MacAdmins SOFA (macOS-Versionen)', 'https://sofafeed.macadmins.io/v2/macos_data_feed.json', 'community', { items: 'OSVersions', map: { external_id: 'Latest.ProductVersion', title: 'OSVersion', summary: 'Latest.ProductVersion', published_at: 'Latest.ReleaseDate' } }),
    rss('derflounder', 'Der Flounder', 'https://derflounder.wordpress.com/feed/', 'community'),
    rss('eclectic-light', 'The Eclectic Light Company', 'https://eclecticlight.co/feed/', 'community'),
    rss('mr-macintosh', 'Mr. Macintosh', 'https://mrmacintosh.com/feed/', 'community'),
    rss('macrumors', 'MacRumors', 'https://feeds.macrumors.com/MacRumors-All', 'community'),
  ] },
  { id: 'blogsite.identity-endpoint', name: 'Identity & Endpoint Management', category: 'endpoint', description: 'Entra ID, Intune, Defender und Conditional Access.', sources: [
    rss('intune-blog', 'Intune Customer Success', 'https://techcommunity.microsoft.com/gxcuf89792/rss/board?board.id=IntuneCustomerSuccess'),
    rss('entra-blog', 'Microsoft Entra Blog', 'https://techcommunity.microsoft.com/gxcuf89792/rss/board?board.id=Identity'),
    rss('defender-blog', 'Microsoft Defender Blog', 'https://techcommunity.microsoft.com/gxcuf89792/rss/board?board.id=MicrosoftDefenderXDRBlog'),
    rss('ms-security-blog', 'Microsoft Security Blog', 'https://www.microsoft.com/en-us/security/blog/feed/'),
    atom('ms-learn-entra', 'Microsoft Learn – Entra Neuigkeiten', 'https://learn.microsoft.com/api/search/rss?search=entra&locale=en-us'),
  ] },
  { id: 'blogsite.artificial-intelligence', name: 'Artificial Intelligence', category: 'ai', description: 'Neue Modelle, APIs, Agenten und Frameworks.', sources: [
    rss('openai-news', 'OpenAI News', 'https://openai.com/news/rss.xml'),
    rss('google-ai', 'Google AI Blog', 'https://blog.google/technology/ai/rss/'),
    rss('deepmind', 'Google DeepMind', 'https://deepmind.google/blog/rss.xml'),
    rss('anthropic-news', 'Anthropic News', 'https://www.anthropic.com/news/rss.xml'),
    rss('huggingface', 'Hugging Face Blog', 'https://huggingface.co/blog/feed.xml'),
    atom('claude-code', 'Claude Code Releases', 'https://github.com/anthropics/claude-code/releases.atom'),
    atom('anthropic-sdk', 'Anthropic SDK (Python) Releases', 'https://github.com/anthropics/anthropic-sdk-python/releases.atom'),
  ] },
  { id: 'blogsite.tech-communities', name: 'Tech Communities', category: 'community', description: 'Diskussionen, Erfahrungen, technische Probleme und Trends. Meldungen sind Hinweise und Erfahrungsberichte, keine bestätigten Fakten.', sources: [
    rss('hacker-news', 'Hacker News (Front Page)', 'https://news.ycombinator.com/rss', 'community'),
    rss('serverfault', 'Server Fault', 'https://serverfault.com/feeds', 'community'),
    rss('security-se', 'Information Security Stack Exchange', 'https://security.stackexchange.com/feeds', 'community'),
    rss('reddit-sysadmin', 'Reddit r/sysadmin', 'https://www.reddit.com/r/sysadmin/.rss', 'community'),
    rss('reddit-azure', 'Reddit r/AZURE', 'https://www.reddit.com/r/AZURE/.rss', 'community'),
  ] },
  { id: 'blogsite.devops-opensource', name: 'DevOps & Open Source', category: 'development', description: 'Container, Kubernetes, GitHub und Software-Releases.', sources: [
    rss('cncf-blog', 'CNCF Blog', 'https://www.cncf.io/feed/'),
    rss('kubernetes-blog', 'Kubernetes Blog', 'https://kubernetes.io/feed.xml'),
    atom('kubernetes-releases', 'Kubernetes Releases (GitHub)', 'https://github.com/kubernetes/kubernetes/releases.atom'),
    atom('docker-releases', 'Moby/Docker Engine Releases (GitHub)', 'https://github.com/moby/moby/releases.atom'),
    atom('github-changelog', 'GitHub Changelog', 'https://blog.github.com/changelog/feed/'),
  ] },
  { id: 'blogsite.multi-cloud', name: 'Multi-Cloud', category: 'cloud', description: 'Neuerungen bei AWS und Google Cloud.', sources: [
    rss('aws-whats-new', "AWS What's New", 'https://aws.amazon.com/about-aws/whats-new/recent/feed/'),
    rss('gcp-release-notes', 'Google Cloud Release Notes', 'https://docs.cloud.google.com/feeds/gcp-release-notes.xml'),
    rss('aws-security-blog', 'AWS Security Blog', 'https://aws.amazon.com/blogs/security/feed/'),
  ] },
  { id: 'blogsite.compliance-privacy', name: 'Compliance & Datenschutz', category: 'compliance', description: 'IT-Regulierung, Datenschutz und Sicherheitsanforderungen.', sources: [
    rss('edpb-news', 'EDPB News', 'https://www.edpb.europa.eu/feed/news_en'),
    rss('enisa-news', 'ENISA News', 'https://www.enisa.europa.eu/news/rss'),
    rss('bsi-presse', 'BSI Presse', 'https://www.bsi.bund.de/SiteGlobals/Functions/RSSFeed/RSSNewsfeed/RSSNewsfeed_Presse.xml'),
    rss('eur-lex-cyber', 'EUR-Lex (Neuerscheinungen)', 'https://eur-lex.europa.eu/EN/display-feed.rss?myRssId=Rv8ZNkRk2jQ6SqLPH8Wq3A%3D%3D'),
  ] },
  { id: 'blogsite.networking-infrastructure', name: 'Networking & Infrastructure', category: 'infrastructure', description: 'Netzwerke, Firewalls, Virtualisierung und Storage.', sources: [
    rss('cisco-psirt', 'Cisco Security Advisories', 'https://sec.cloudapps.cisco.com/security/center/psirtrss20/CiscoSecurityAdvisory.xml'),
    rss('fortinet-psirt', 'Fortinet PSIRT', 'https://filestore.fortinet.com/fortiguard/rss/ir.xml'),
    rss('proxmox-news', 'Proxmox News', 'https://www.proxmox.com/en/news/press-releases/rss'),
    rss('vmware-blog', 'VMware / Broadcom Blog', 'https://blogs.vmware.com/feed'),
    rss('packet-pushers', 'Packet Pushers', 'https://feeds.packetpushers.net/packetpushersfullfeed/', 'community'),
    rss('servethehome', 'ServeTheHome', 'https://www.servethehome.com/feed/', 'community'),
  ] },
  { id: 'blogsite.developer-technologies', name: 'Developer Technologies', category: 'development', description: 'Programmiersprachen, APIs und Entwicklungswerkzeuge.', sources: [
    rss('php-releases', 'PHP Releases', 'https://www.php.net/releases/feed.php'),
    atom('php-news', 'PHP.net News', 'https://www.php.net/feed.atom'),
    rss('python-blog', 'Python Insider', 'https://blog.python.org/feeds/posts/default?alt=rss'),
    rss('python-peps', 'Python PEPs', 'https://peps.python.org/peps.rss'),
    rss('nodejs-blog', 'Node.js Blog', 'https://nodejs.org/en/feed/blog.xml'),
    rss('dotnet-blog', '.NET Blog', 'https://devblogs.microsoft.com/dotnet/feed/'),
    rss('vscode-updates', 'Visual Studio Code Updates', 'https://code.visualstudio.com/feed.xml'),
  ] },
];
