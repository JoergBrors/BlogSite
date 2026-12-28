<?php
declare(strict_types=1);

/** Technische Beschreibung der Datenverarbeitung (ohne Rechtsgrundlagen – die prüft und ergänzt der Betreiber, ADR-LEGAL-001). */
return [
    'de' => [
        'datenschutz' => [
            'Hosting' => 'Die Website wird auf einem Webhosting-Dienst mit PHP und MariaDB betrieben. Veröffentlichte Artikel liegen als Klartext in der Datenbank; private Inhalte liegen ausschließlich als verschlüsselte Daten vor und werden auf dem Server nie entschlüsselt.',
            'Server-Logs' => 'Beim Aufruf verarbeitet der Webserver technisch notwendige Verbindungsdaten (u. a. IP-Adresse, Zeitpunkt, aufgerufene Adresse). Die Anwendung selbst protokolliert keine Inhalte und keine Suchbegriffe.',
            'Anmeldung (Microsoft Entra ID)' => 'Nur für Redaktion und Verwaltung: Die Anmeldung erfolgt über Microsoft Entra ID. Besucher der öffentlichen Seiten melden sich nicht an.',
            'Cookies und Sitzungen' => 'Öffentliche Seiten setzen höchstens den Sprach-Cookie „bs_lang“ (Sprachwahl, kein Personenbezug) und speichern die Designwahl lokal im Browser. Für angemeldete Personen wird ein Sitzungs-Cookie verwendet.',
            'Technische Verbindungsmetadaten' => 'Verbundene Agenten und Apps werden über Zertifikat-Fingerabdrücke, Zeitpunkte und Status verwaltet; es werden keine privaten Inhalte in Verbindungsmetadaten gespeichert.',
            'KI-Anbieter' => 'Recherchen laufen auf Agenten außerhalb dieses Servers. Private Inhalte werden nicht an KI-Anbieter übermittelt. KI-gestützte Inhalte sind gekennzeichnet. Ist bei einer Recherche die KI-Websuche eingeschaltet, kann der jeweilige KI-Anbieter (OpenAI, Google oder Anthropic) Suchanfragen verarbeiten, die aus öffentlichen Katalogdaten abgeleitet sind; private Inhalte sind nie Teil davon.',
            'Öffentlicher MCP-Zugang' => 'Ist der öffentliche MCP-Zugang eingeschaltet, kann ein KI-Assistent über das Model Context Protocol veröffentlichte Artikel lesen und Entwurfs-, Überarbeitungs- und Prüfaufträge sowie Bilder einreichen. Eingaben über diesen Zugang gelten als öffentlich und werden nicht vertraulich behandelt; sie sollen keine personenbezogenen oder vertraulichen Angaben enthalten. Ergebnisse solcher Aufträge können im Klartext auf dem Server liegen, bis ein Mensch sie prüft; veröffentlicht wird nie automatisch. Der Zugang nutzt Tokens und speichert keine Gesprächsinhalte; protokolliert werden nur technische Kennungen, Zeitpunkte und der Status.',
            'Kurz-URLs' => 'Für Artikel und Mitteilungen können kurze Adressen (z. B. „…/au38we8f“) erzeugt werden. Gespeichert werden der zufällige Code, die Zieladresse, der Erstellzeitpunkt und ein Trefferzähler; es werden keine IP-Adressen, Browserkennungen oder Referrer gespeichert. Externe Systeme können über eine Schnittstelle mit Zugangsschlüssel Kurz-URLs anlegen; die Zieladressen müssen https verwenden. Wenn du einen markierten Abschnitt oder ein Zitat teilst, sendet dein Browser die Adresse des Artikels samt dem markierten Textfragment an uns, damit ein Kurzlink entsteht; dieses Textfragment wird als Teil der Zieladresse gespeichert, ohne Bezug zu dir. Schlägt das fehl, wird der lange Link verwendet.',
            'Favoriten und Leseliste' => 'Favoriten speichert Ihr Browser ausschließlich lokal auf Ihrem Gerät (localStorage). Sie werden nicht an den Server übertragen und können jederzeit in der Favoritenliste oder durch Löschen der Websitedaten entfernt werden.',
            'Abonnements per E-Mail' => 'Wenn Sie Artikel (Bereiche oder einzelne Themen) per E-Mail abonnieren, speichern wir Ihre E-Mail-Adresse (verschlüsselt, damit sie in einem Datenbankabzug nicht lesbar ist; für die Suche zusätzlich als nicht umkehrbarer Prüfwert), die gewählten Bereiche und Themen, den Zeitpunkt der Anmeldung; die Links zur Bestätigung und Abmeldung enthalten einen aus Ihrer Adresse berechneten Prüfwert (kein Zugriff auf andere Daten). Das Abonnement wird erst nach Bestätigung per Link (Double-Opt-in) aktiv. Jede Mail enthält einen Abmeldeknopf, der eine Seite mit allen Abonnements der Adresse öffnet; dort beenden Sie einzelne oder alle (das löscht die Adresse) oder folgen vorgeschlagenen Themen; mit der Abmeldung wird die Adresse gelöscht. Die E-Mails enthalten keine Tracking-Pixel und keine Linkverfolgung. Alternativ können Sie die Feeds (Atom/RSS) ohne Angabe personenbezogener Daten abonnieren.',
            'Externe Quellen und Medien' => 'Artikel können Links zu externen Quellen enthalten. Eingebettete Videos werden erst nach ausdrücklichem Klick (Zwei-Klick-Lösung) vom jeweiligen Anbieter geladen.',
            'Downloads (GitHub)' => 'Downloads im Supportbereich verweisen auf GitHub-Releases. Beim Abruf gelten die Datenschutzbestimmungen von GitHub.',
            'Speicherfristen' => 'Audit-Daten werden gemäß der im Betrieb konfigurierten Aufbewahrungsdauer gehalten. Sicherheitsrelevante Ereignisse werden ohne Inhalte protokolliert.',
            'Betroffenenrechte und Kontakt' => 'Anfragen zu Auskunft, Berichtigung, Löschung und Widerspruch richten Sie bitte an die oben genannte Kontaktadresse.',
        ],
        'disclaimer' => [
            'Kennzeichnung' => 'KI-gestützte Recherchen sind als solche gekennzeichnet und zeigen Quellen sowie das Datum der letzten Prüfung. Inhalte mit dem Hinweis „Testdaten“ sind synthetisch.',
            'Externe Links' => 'Für Inhalte verlinkter externer Seiten sind deren Betreiber verantwortlich.',
            'Kontakt' => 'Hinweise auf Fehler senden Sie bitte an die im Impressum genannte Adresse.',
        ],
    ],
    'en' => [
        'datenschutz' => [
            'Hosting' => 'The website runs on a web hosting service with PHP and MariaDB. Published articles are stored as plain text in the database; private content exists only as encrypted data and is never decrypted on the server.',
            'Server logs' => 'When you visit, the web server processes technically necessary connection data (including IP address, time and requested address). The application itself does not log content or search terms.',
            'Sign-in (Microsoft Entra ID)' => 'Editors and administrators only: sign-in uses Microsoft Entra ID. Visitors of the public pages do not sign in.',
            'Cookies and sessions' => 'Public pages set at most the language cookie “bs_lang” (language choice, no personal data) and store the theme choice locally in your browser. Signed-in people receive a session cookie.',
            'Technical connection metadata' => 'Connected agents and apps are managed through certificate fingerprints, timestamps and status; no private content is stored in connection metadata.',
            'AI providers' => 'Research runs on agents outside this server. Private content is not sent to AI providers. AI-assisted content is labelled. If AI web search is enabled for a research, the AI provider (OpenAI, Google or Anthropic) may process search queries derived from public catalog data; private content is never part of them.',
            'Public MCP access' => 'If public MCP access is enabled, an AI assistant can read published articles through the Model Context Protocol and submit draft, revision and review requests as well as images. Input through this access is public and is not treated as confidential; it must not contain personal or confidential information. Results of such requests may be stored in plain text on the server until a person reviews them; nothing is ever published automatically. Access uses tokens and does not store conversations; only technical identifiers, timestamps and status are logged.',
            'Short URLs' => 'Short addresses (e.g. “…/au38we8f”) can be created for articles and messages. We store the random code, the target address, the creation time and a hit counter; no IP addresses, browser identifiers or referrers are stored. External systems can create short URLs through an interface using an access key; target addresses must use https. If you share a selected passage or quote, your browser sends us the article address including the selected text fragment so that a short link can be created; the fragment is stored as part of the target address, without any reference to you. If this fails, the long link is used.',
            'Favorites and reading list' => 'Your browser stores favorites only locally on your device (localStorage). They are not sent to the server and can be removed at any time in the favorites list or by clearing site data.',
            'E-mail subscriptions' => 'If you subscribe to articles (areas or single topics) by e-mail, we store your e-mail address (encrypted so it is unreadable in a database dump; additionally as a non-reversible check value for lookup), the chosen areas and topics, the time of sign-up; the confirmation and unsubscribe links contain a check value computed from your address (no access to other data). The subscription becomes active only after you confirm by link (double opt-in). Every e-mail contains an unsubscribe link that opens a page listing all subscriptions of the address; there you can end some or all of them (this deletes the address) or follow suggested topics. E-mails contain no tracking pixels and no link tracking. Alternatively you can subscribe to the feeds (Atom/RSS) without giving any personal data.',
            'External sources and media' => 'Articles may link to external sources. Embedded videos are loaded from the provider only after an explicit click (two-click embed).',
            'Downloads (GitHub)' => 'Downloads in the support area link to GitHub releases. GitHub’s privacy terms apply when you download.',
            'Retention' => 'Audit data is kept for the retention period configured by the operator. Security-relevant events are logged without content.',
            'Data subject rights and contact' => 'Please direct requests about access, rectification, erasure and objection to the contact address above.',
        ],
        'disclaimer' => [
            'Labelling' => 'AI-assisted research is labelled as such and shows its sources and the date of the last check. Content marked “test data” is synthetic.',
            'External links' => 'The operators of linked external sites are responsible for their content.',
            'Contact' => 'Please report errors to the address given in the imprint.',
        ],
    ],
];
