# Catalog-Quellen: geprüfte Quellen und Kandidaten

Stand der Abrufprüfung: 2026-12-28 (`tools/catalog-templates/check-sources.mjs`, echte GET-Abrufe mit der Parser-Engine des Agents).
Nur Quellen mit Status **ok** und mindestens einem Eintrag sind in die Templates übernommen; alle Quellen starten in BlogSite **deaktiviert**. Nutzungsbedingungen, Urheberrecht und Abruflimits der Anbieter sind vor dem Aktivieren zu prüfen. Community-Quellen liefern Hinweise und Erfahrungsberichte, keine bestätigten Fakten.

## Security Radar (`blogsite.security-radar`)

| Quelle | Typ | Status | Einträge | Neuester Eintrag |
|---|---|---|---|---|
| [CISA Known Exploited Vulnerabilities](https://www.cisa.gov/sites/default/files/feeds/known_exploited_vulnerabilities.json) | json | ✔ übernommen | 200 | 2026-12-23 |
| [GitHub Advisory Database](https://api.github.com/advisories?per_page=40) | json | ✔ übernommen | 40 | 2026-12-23 |
| [SANS Internet Storm Center](https://isc.sans.edu/rssfeed.xml) | rss | ✔ übernommen | 10 | 2026-12-27 |
| [Microsoft Security Response Center](https://api.msrc.microsoft.com/update-guide/rss) | rss | ✔ übernommen | 200 | 2026-12-23 |
| [Microsoft Security Advisories (ADV, ohne CVE-Patchday)](https://api.msrc.microsoft.com/sug/v2.0/en-US/vulnerability?$filter=vulnType%20eq%20%27Security%20Advisory%27&$orderby=latestRevisionDate%20desc&$top=30) | json | ✔ übernommen | 30 | 2026-12-23 |
| [Microsoft MSRC – Einzelabruf je Advisory (ADV)](https://api.msrc.microsoft.com/sug/v2.0/en-US/vulnerability/{key}) | json | ✔ übernommen | 1 | 2026-12-23 |
| [BSI CERT-Bund Sicherheitshinweise](https://wid.cert-bund.de/content/public/securityAdvisory/rss) | rss | ✔ übernommen | 200 | 2026-12-24 |
| [Cisco Security Advisories](https://sec.cloudapps.cisco.com/security/center/psirtrss20/CiscoSecurityAdvisory.xml) | rss | ✔ übernommen | 50 | 2026-12-21 |
| [Fortinet PSIRT](https://filestore.fortinet.com/fortiguard/rss/ir.xml) | rss | ✔ übernommen | 50 | 2026-12-14 |
| [CERT-EU Security Advisories](https://cert.europa.eu/publications/security-advisories-rss) | rss | ✔ übernommen | 10 | – |
| [UK NCSC](https://www.ncsc.gov.uk/api/1/services/v1/all-rss-feed.xml) | rss | ✔ übernommen | 20 | 2026-12-16 |
| [CERT.at Warnungen](https://www.cert.at/cert-at.de.warnings.rss_2.0.xml) | rss | ✔ übernommen | 50 | 2026-12-10 |
| [FIRST EPSS (höchste Ausnutzungswahrscheinlichkeit)](https://api.first.org/data/v1/epss?order=!epss&limit=100&envelope=true) | json | ✔ übernommen | 100 | – |
| [NVD – Batch-Abruf je CVE (CVSS, Beschreibung, Verweise)](https://services.nvd.nist.gov/rest/json/cves/2.0?cveIds={key}) | json | ✔ übernommen | 1 | 2024-03-29 |
| [FIRST EPSS – Einzelabruf je CVE (Wahrscheinlichkeit der Ausnutzung)](https://api.first.org/data/v1/epss?cve={key}) | json | ✔ übernommen | 1 | 2026-12-27 |
| [CVE Program – Eintrag je CVE (offizielle Beschreibung, Produkte, Verweise)](https://cveawg.mitre.org/api/cve/{key}) | json | ✔ übernommen | 1 | 2024-03-29 |
| [Microsoft MSRC – Einzelabruf je CVE (ausgenutzt?, Einstufung, CVSS)](https://api.msrc.microsoft.com/sug/v2.0/en-US/vulnerability/{key}) | json | ✔ übernommen | 1 | 2026-12-23 |
| [Ubuntu – Einzelabruf je CVE (Priorität, Status, CVSS)](https://ubuntu.com/security/cves/{key}.json) | json | ✔ übernommen | 1 | 2024-03-29 |
| [Red Hat – Einzelabruf je CVE (Einstufung, CVSS, Status)](https://access.redhat.com/hydra/rest/securitydata/cve/{key}.json) | json | ✔ übernommen | 1 | 2024-03-29 |
| [CVE Program – neu veröffentlichte CVEs (cvelistV5)](https://raw.githubusercontent.com/CVEProject/cvelistV5/main/cves/delta.json) | json | ✔ übernommen | 1 | – |
| [CVE Program – aktualisierte CVEs (cvelistV5)](https://raw.githubusercontent.com/CVEProject/cvelistV5/main/cves/delta.json) | json | ✔ übernommen | 1 | – |
| [Palo Alto Networks Security Advisories](https://security.paloaltonetworks.com/rss.xml) | rss | ✔ übernommen | 25 | 2026-12-24 |
| [Ubuntu Security Notices](https://ubuntu.com/security/notices/rss.xml) | rss | ✔ übernommen | 10 | 2026-12-25 |
| [Debian Security Advisories](https://www.debian.org/security/dsa) | rss | ✔ übernommen | 30 | 2026-12-24 |
| [AWS Security Bulletins](https://aws.amazon.com/security/security-bulletins/feed/) | rss | ✔ übernommen | 26 | 2026-12-22 |
| [Red Hat Security (Blog-Kanal)](https://www.redhat.com/en/rss/blog/channel/security) | rss | ✔ übernommen | 10 | 2026-12-17 |
| [Cloudflare Security Blog](https://blog.cloudflare.com/tag/security/rss/) | rss | ✔ übernommen | 20 | 2026-12-22 |
| [BSI Kurzinformationen](https://www.bsi.bund.de/SiteGlobals/Functions/RSSFeed/RSSNewsfeed/RSSNewsfeed_Kurzinformationen.xml) | rss | ✖ http_404 – Adresse existiert nicht (mehr) – Feed-Adresse beim Anbieter prüfen | 0 | – |
| [ENISA News](https://www.enisa.europa.eu/news/rss) | rss | ✖ http_404 – Adresse existiert nicht (mehr) – Feed-Adresse beim Anbieter prüfen | 0 | – |

## Security Community & Threat Intelligence (`blogsite.security-community`)

| Quelle | Typ | Status | Einträge | Neuester Eintrag |
|---|---|---|---|---|
| [BleepingComputer](https://www.bleepingcomputer.com/feed/) | rss | ✔ übernommen | 15 | 2026-12-26 |
| [The Hacker News](https://feeds.feedburner.com/TheHackersNews) | rss | ✔ übernommen | 50 | 2026-12-26 |
| [KrebsOnSecurity](https://krebsonsecurity.com/feed/) | rss | ✔ übernommen | 10 | 2026-12-21 |
| [Heise Security](https://www.heise.de/security/feed.xml) | rss | ✔ übernommen | 20 | 2026-12-27 |
| [SecurityWeek](https://www.securityweek.com/feed/) | rss | ✔ übernommen | 10 | 2026-12-25 |
| [The Record](https://therecord.media/feed) | rss | ✔ übernommen | 5 | 2026-12-24 |
| [abuse.ch Blog](https://abuse.ch/blog/rss/) | rss | ✔ übernommen | 19 | 2026-07-28 |
| [GreyNoise Labs](https://www.labs.greynoise.io/grimoire/index.xml) | rss | ✔ übernommen | 20 | 2026-03-23 |
| [Rapid7 Blog](https://www.rapid7.com/blog/rss/) | rss | ✔ übernommen | 20 | 2026-12-22 |
| [Tenable Blog](https://www.tenable.com/blog/feed) | rss | ✔ übernommen | 10 | 2026-12-25 |
| [Qualys Blog](https://blog.qualys.com/feed) | rss | ✔ übernommen | 10 | 2026-12-24 |
| [CrowdStrike Blog](https://www.crowdstrike.com/blog/feed) | rss | ✔ übernommen | 10 | 2026-12-23 |
| [Google Threat Intelligence / Mandiant](https://cloudblog.withgoogle.com/topics/threat-intelligence/rss/) | rss | ✔ übernommen | 20 | 2026-12-10 |
| [Unit 42 (Palo Alto Networks)](https://unit42.paloaltonetworks.com/feed/) | rss | ✔ übernommen | 15 | 2026-12-23 |
| [Cisco Talos Intelligence](https://blog.talosintelligence.com/rss/) | rss | ✔ übernommen | 15 | 2026-12-17 |
| [Huntress Blog](https://www.huntress.com/blog/rss.xml) | rss | ✔ übernommen | 200 | 2026-12-23 |
| [Wiz Research](https://www.wiz.io/feed/rss.xml) | rss | ✔ übernommen | 200 | 2026-12-23 |

## Microsoft Azure (`blogsite.microsoft-azure`)

| Quelle | Typ | Status | Einträge | Neuester Eintrag |
|---|---|---|---|---|
| [Azure Updates](https://www.microsoft.com/releasecommunications/api/v2/azure/rss) | rss | ✔ übernommen | 200 | 2026-12-21 |
| [Azure Blog](https://azure.microsoft.com/en-us/blog/feed/) | rss | ✔ übernommen | 10 | 2026-12-21 |
| [Azure Announcements](https://azure.microsoft.com/en-us/blog/content-type/announcements/feed/) | rss | ✔ übernommen | 10 | 2026-12-21 |
| [Azure DevOps Blog](https://devblogs.microsoft.com/devops/feed/) | rss | ✔ übernommen | 10 | 2026-12-11 |
| [Azure SDK Releases](https://azure.github.io/azure-sdk/feed.xml) | atom | ✔ übernommen | 10 | 2020-06-02 |
| [Azure SDK Blog](https://devblogs.microsoft.com/azure-sdk/feed/) | rss | ✔ übernommen | 25 | 2026-12-01 |
| [Azure Status](https://rssfeed.azure.status.microsoft/en-us/status/feed/) | rss | leer – nicht übernommen | 0 | – |

## Microsoft 365 / Office 365 (`blogsite.microsoft-365`)

| Quelle | Typ | Status | Einträge | Neuester Eintrag |
|---|---|---|---|---|
| [Microsoft 365 Roadmap](https://www.microsoft.com/releasecommunications/api/v2/m365/rss) | rss | ✔ übernommen | 200 | 2026-12-24 |
| [Microsoft 365 Developer Blog](https://devblogs.microsoft.com/microsoft365dev/feed/) | rss | ✔ übernommen | 10 | 2026-12-21 |
| [Microsoft Security Blog](https://www.microsoft.com/en-us/security/blog/feed/) | rss | ✔ übernommen | 10 | 2026-12-23 |
| [Microsoft 365 Blog (Community Hub)](https://techcommunity.microsoft.com/gxcuf89792/rss/board?board.id=Microsoft365Blog) | rss | ✖ http_404 – Adresse existiert nicht (mehr) – Feed-Adresse beim Anbieter prüfen | 0 | – |
| [Microsoft Teams Blog](https://techcommunity.microsoft.com/gxcuf89792/rss/board?board.id=MicrosoftTeamsBlog) | rss | ✖ http_404 – Adresse existiert nicht (mehr) – Feed-Adresse beim Anbieter prüfen | 0 | – |
| [Exchange Team Blog](https://techcommunity.microsoft.com/gxcuf89792/rss/board?board.id=Exchange) | rss | ✖ http_404 – Adresse existiert nicht (mehr) – Feed-Adresse beim Anbieter prüfen | 0 | – |

## Apple & macOS (`blogsite.apple-macos`)

| Quelle | Typ | Status | Einträge | Neuester Eintrag |
|---|---|---|---|---|
| [Apple Developer News](https://developer.apple.com/news/rss/news.rss) | rss | ✔ übernommen | 151 | 2026-12-23 |
| [Apple Developer Releases](https://developer.apple.com/news/releases/rss/releases.rss) | rss | ✔ übernommen | 200 | 2026-12-22 |
| [Apple Newsroom](https://www.apple.com/newsroom/rss-feed.rss) | rss | ✔ übernommen | 20 | 2026-12-17 |
| [MacAdmins SOFA (macOS-Versionen)](https://sofafeed.macadmins.io/v2/macos_data_feed.json) | json | ✔ übernommen | 6 | 2026-12-21 |
| [Der Flounder](https://derflounder.wordpress.com/feed/) | rss | ✔ übernommen | 10 | 2026-12-16 |
| [The Eclectic Light Company](https://eclecticlight.co/feed/) | rss | ✔ übernommen | 10 | 2026-12-27 |
| [Mr. Macintosh](https://mrmacintosh.com/feed/) | rss | ✔ übernommen | 10 | 2026-12-21 |
| [MacRumors](https://feeds.macrumors.com/MacRumors-All) | rss | ✔ übernommen | 20 | 2026-12-27 |

## Identity & Endpoint Management (`blogsite.identity-endpoint`)

| Quelle | Typ | Status | Einträge | Neuester Eintrag |
|---|---|---|---|---|
| [Microsoft Security Blog](https://www.microsoft.com/en-us/security/blog/feed/) | rss | ✔ übernommen | 10 | 2026-12-23 |
| [Microsoft Learn – Entra Neuigkeiten](https://learn.microsoft.com/api/search/rss?search=entra&locale=en-us) | atom | ✔ übernommen | 100 | 2026-12-22 |
| [Intune Customer Success](https://techcommunity.microsoft.com/gxcuf89792/rss/board?board.id=IntuneCustomerSuccess) | rss | ✖ http_404 – Adresse existiert nicht (mehr) – Feed-Adresse beim Anbieter prüfen | 0 | – |
| [Microsoft Entra Blog](https://techcommunity.microsoft.com/gxcuf89792/rss/board?board.id=Identity) | rss | ✖ http_404 – Adresse existiert nicht (mehr) – Feed-Adresse beim Anbieter prüfen | 0 | – |
| [Microsoft Defender Blog](https://techcommunity.microsoft.com/gxcuf89792/rss/board?board.id=MicrosoftDefenderXDRBlog) | rss | ✖ http_404 – Adresse existiert nicht (mehr) – Feed-Adresse beim Anbieter prüfen | 0 | – |

## Artificial Intelligence (`blogsite.artificial-intelligence`)

| Quelle | Typ | Status | Einträge | Neuester Eintrag |
|---|---|---|---|---|
| [OpenAI News](https://openai.com/news/rss.xml) | rss | ✔ übernommen | 200 | 2026-12-23 |
| [Google AI Blog](https://blog.google/technology/ai/rss/) | rss | ✔ übernommen | 20 | 2026-12-21 |
| [Google DeepMind](https://deepmind.google/blog/rss.xml) | rss | ✔ übernommen | 100 | 2026-12-22 |
| [Hugging Face Blog](https://huggingface.co/blog/feed.xml) | rss | ✔ übernommen | 100 | 2026-12-21 |
| [Claude Code Releases](https://github.com/anthropics/claude-code/releases.atom) | atom | ✔ übernommen | 10 | 2026-12-24 |
| [Anthropic SDK (Python) Releases](https://github.com/anthropics/anthropic-sdk-python/releases.atom) | atom | ✔ übernommen | 10 | 2026-12-22 |
| [Anthropic News](https://www.anthropic.com/news/rss.xml) | rss | ✖ http_404 – Adresse existiert nicht (mehr) – Feed-Adresse beim Anbieter prüfen | 0 | – |

## Tech Communities (`blogsite.tech-communities`)

| Quelle | Typ | Status | Einträge | Neuester Eintrag |
|---|---|---|---|---|
| [Hacker News (Front Page)](https://news.ycombinator.com/rss) | rss | ✔ übernommen | 30 | 2026-12-27 |
| [Server Fault](https://serverfault.com/feeds) | rss | ✔ übernommen | 30 | 2026-12-25 |
| [Information Security Stack Exchange](https://security.stackexchange.com/feeds) | rss | ✔ übernommen | 30 | 2026-12-26 |
| [Reddit r/sysadmin](https://www.reddit.com/r/sysadmin/.rss) | rss | ✖ http_404 – Adresse existiert nicht (mehr) – Feed-Adresse beim Anbieter prüfen | 0 | – |
| [Reddit r/AZURE](https://www.reddit.com/r/AZURE/.rss) | rss | ✖ rate_limited – Abruf wird begrenzt (HTTP 429) | 0 | – |

## DevOps & Open Source (`blogsite.devops-opensource`)

| Quelle | Typ | Status | Einträge | Neuester Eintrag |
|---|---|---|---|---|
| [CNCF Blog](https://www.cncf.io/feed/) | rss | ✔ übernommen | 10 | 2026-12-25 |
| [Kubernetes Blog](https://kubernetes.io/feed.xml) | rss | ✔ übernommen | 50 | 2026-12-23 |
| [Kubernetes Releases (GitHub)](https://github.com/kubernetes/kubernetes/releases.atom) | atom | ✔ übernommen | 10 | 2026-12-16 |
| [Moby/Docker Engine Releases (GitHub)](https://github.com/moby/moby/releases.atom) | atom | ✔ übernommen | 10 | 2026-12-11 |
| [GitHub Changelog](https://blog.github.com/changelog/feed/) | atom | ✔ übernommen | 10 | 2026-12-26 |

## Multi-Cloud (`blogsite.multi-cloud`)

| Quelle | Typ | Status | Einträge | Neuester Eintrag |
|---|---|---|---|---|
| [AWS What's New](https://aws.amazon.com/about-aws/whats-new/recent/feed/) | rss | ✔ übernommen | 100 | 2026-12-24 |
| [Google Cloud Release Notes](https://docs.cloud.google.com/feeds/gcp-release-notes.xml) | rss | ✔ übernommen | 30 | 2026-12-26 |
| [AWS Security Blog](https://aws.amazon.com/blogs/security/feed/) | rss | ✔ übernommen | 20 | 2026-12-22 |

## Compliance & Datenschutz (`blogsite.compliance-privacy`)

| Quelle | Typ | Status | Einträge | Neuester Eintrag |
|---|---|---|---|---|
| [EDPB News](https://www.edpb.europa.eu/feed/news_en) | rss | ✔ übernommen | 10 | 2026-12-18 |
| [ENISA News](https://www.enisa.europa.eu/news/rss) | rss | ✖ http_404 – Adresse existiert nicht (mehr) – Feed-Adresse beim Anbieter prüfen | 0 | – |
| [BSI Presse](https://www.bsi.bund.de/SiteGlobals/Functions/RSSFeed/RSSNewsfeed/RSSNewsfeed_Presse.xml) | rss | ✖ http_404 – Adresse existiert nicht (mehr) – Feed-Adresse beim Anbieter prüfen | 0 | – |
| [EUR-Lex (Neuerscheinungen)](https://eur-lex.europa.eu/EN/display-feed.rss?myRssId=Rv8ZNkRk2jQ6SqLPH8Wq3A%3D%3D) | rss | ✖ xml_invalid – Antwort ist kein gültiges XML | 0 | – |

## Networking & Infrastructure (`blogsite.networking-infrastructure`)

| Quelle | Typ | Status | Einträge | Neuester Eintrag |
|---|---|---|---|---|
| [Cisco Security Advisories](https://sec.cloudapps.cisco.com/security/center/psirtrss20/CiscoSecurityAdvisory.xml) | rss | ✔ übernommen | 50 | 2026-12-21 |
| [Fortinet PSIRT](https://filestore.fortinet.com/fortiguard/rss/ir.xml) | rss | ✔ übernommen | 50 | 2026-12-14 |
| [VMware / Broadcom Blog](https://blogs.vmware.com/feed) | rss | ✔ übernommen | 10 | 2026-12-24 |
| [Packet Pushers](https://feeds.packetpushers.net/packetpushersfullfeed/) | rss | ✔ übernommen | 200 | 2026-12-17 |
| [ServeTheHome](https://www.servethehome.com/feed/) | rss | ✔ übernommen | 6 | 2026-12-26 |
| [Proxmox News](https://www.proxmox.com/en/news/press-releases/rss) | rss | ✖ http_404 – Adresse existiert nicht (mehr) – Feed-Adresse beim Anbieter prüfen | 0 | – |

## Developer Technologies (`blogsite.developer-technologies`)

| Quelle | Typ | Status | Einträge | Neuester Eintrag |
|---|---|---|---|---|
| [PHP Releases](https://www.php.net/releases/feed.php) | rss | ✔ übernommen | 5 | 2026-12-17 |
| [PHP.net News](https://www.php.net/feed.atom) | atom | ✔ übernommen | 200 | 2026-12-17 |
| [Python Insider](https://blog.python.org/feeds/posts/default?alt=rss) | rss | ✔ übernommen | 50 | 2026-12-15 |
| [Python PEPs](https://peps.python.org/peps.rss) | rss | ✔ übernommen | 10 | 2026-12-07 |
| [Node.js Blog](https://nodejs.org/en/feed/blog.xml) | rss | ✔ übernommen | 200 | 2026-12-23 |
| [.NET Blog](https://devblogs.microsoft.com/dotnet/feed/) | rss | ✔ übernommen | 10 | 2026-12-21 |
| [Visual Studio Code Updates](https://code.visualstudio.com/feed.xml) | rss | ✔ übernommen | 50 | 2027-01-06 |

## Bewusst nicht enthalten

- **Microsoft 365 Message Center** (Graph API, mandantenspezifisch): ausschließlich ein *privater* Catalog; Ergebnisse dürfen nie auf den Server oder in externe KI-Anfragen gelangen.
- **NIST NVD**: die API liefert ohne Datumsfenster die ältesten CVE zuerst; dynamische Zeitfenster (`pubStartDate`) sind mit festen Quell-URLs nicht abbildbar.
- **FIRST EPSS und CVE Program**: nur als Listen der *Top-100* (EPSS) bzw. des *letzten Deltas* (cvelistV5) enthalten – keine Abfrage einzelner CVEs und keine vollständige Historie; OSV bleibt außen vor (Abfrage-API).
- **Nicht abrufbar oder ohne Feed (geprüft)**: Google Project Zero und Google Cloud Security Bulletins (Weiterleitung auf nicht erlaubten Host), OpenSSL, Apache, SAP, Apple Security Releases und Broadcom/VMware Advisories (kein öffentlicher Feed gefunden), Shadowserver, Reddit (r/netsec, r/cybersecurity), ENISA, BSI-Kurzinformationen (HTTP 404). Diese brauchen Rule-Builder-Regeln für HTML-Seiten oder eine Freigabe des Hosts.
- **Reddit, Anthropic, ENISA, BSI, Proxmox, Microsoft Tech Community (Boards)**: bei der Prüfung nicht abrufbar (siehe Tabellen); Adressen müssen beim Anbieter erfragt werden.
- **Azure Architecture Center, Microsoft Adoption, Cisco/Fortinet-Webseiten**: kein Feed – HTML-Adapter folgt.
