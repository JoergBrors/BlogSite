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
            'KI-Anbieter' => 'Recherchen laufen auf Agenten außerhalb dieses Servers. Private Inhalte werden nicht an KI-Anbieter übermittelt. KI-gestützte Inhalte sind gekennzeichnet.',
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
            'AI providers' => 'Research runs on agents outside this server. Private content is not sent to AI providers. AI-assisted content is labelled.',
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
