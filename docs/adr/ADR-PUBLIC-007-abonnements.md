# ADR-PUBLIC-007: Abonnements per Feed und E-Mail (Double-Opt-in)

Status: angenommen (ausdrücklich vom Betreiber beauftragt)

## Entscheidung
- Feeds (Atom/RSS je Bereich) bleiben der Weg ohne personenbezogene Daten; `/abonnieren` verlinkt sie.
- E-Mail-Abos für die Bereiche KI-Recherche, technischer Blog und persönlicher Blog: Anmeldung auf `/abonnieren`, Aktivierung erst nach Klick und Bestätigung (Double-Opt-in, Bestätigung per POST, damit Link-Scanner nichts aktivieren). Offene Anfragen verfallen nach 3 Tagen.
- Gespeichert: Adresse **verschlüsselt** (libsodium `secretbox`, Schlüssel per HMAC aus `APP_SECRET`; ein bloßer Hash genügt nicht, weil die Adresse zum Versand lesbar sein muss), dazu ein HMAC-SHA256 der Adresse für Suche und Eindeutigkeit, Bereich, Sprache, Zeitpunkte. Ohne `APP_SECRET` oder libsodium sind E-Mail-Abos aus.
- Abmeldung: Link in jeder Mail; zusätzlich fordert `/abonnieren` per Adresse einen neuen Abmeldelink an (Antwort immer neutral). Der Prüfwert in Bestätigungs- und Abmeldelinks ist ein HMAC (`APP_SECRET`) über Kennung und Adressprüfwert; es gibt keinen gespeicherten Token. Abmeldung löscht die Zeile.
- Versand je Empfänger eine eigene Mail (kein offener Verteiler), HTML mit Textalternative, ohne Tracking-Pixel und ohne Linkverfolgung; die Artikeladresse ist eine Kurz-URL (ADR-PUBLIC-006). Versand nach der Veröffentlichung (höchstens 100 je Veröffentlichung; je Abonnent und Artikel nur einmal, bei Fehler erneut möglich). Ohne eingerichtete Mail (`NOTIFY_MAIL_FROM`, Mailer, `APP_URL`) bleiben nur Feeds.
- Antworten verraten nicht, ob eine Adresse bereits existiert; Honeypot, Ursprungsprüfung und Ratenbegrenzung gegen Missbrauch.
- Datenschutzerklärung (de/en) ergänzt.

## Tests
`tests/Unit/SubscriptionsTest.php`.

## Ergänzung: einfacheres Abonnieren
- Formular: E-Mail-Adresse, Bereiche als Kästchen (aus dem Artikel vorgewählt), ein Knopf. Feeds und „Abonnement beenden“ sind eingeklappt.
- Mehrere Bereiche erzeugen **eine** Bestätigungsmail; der Link bestätigt alle offenen Anfragen derselben Adresse (`subscribeAreas`, `confirm`).
- Artikelseite: Knopf „Abonnieren“ neben dem Stern und ein kleines Formular (nur Adresse) am Ende des Artikels, Bereich = Bereich des Artikels.
- Der Honeypot ist per CSS-Klasse `.hp` versteckt (die CSP erlaubt keine Inline-Styles; zuvor war das Feld sichtbar).

## Ergänzung: Themen abonnieren
- Migration 052: `subscriptions.topic` (leer = ganzer Bereich), Eindeutigkeit `(email_sha, area, topic)`. Themen-Abos gelten für `blog` (technischer Blog inklusive KI-Recherche) oder `outside` (persönlicher Blog) und für Artikel mit diesem Thema.
- Auf einer Themen-Liste (`?thema=…`) führt „Thema abonnieren“ zu `/abonnieren?area=…&thema=…`; das Formular bietet unter „Nur bestimmte Themen“ alle Themen als Kästchen. Themen werden gegen die Themenliste geprüft.
- Eine Bestätigungsmail für alle Auswahlen; hat dieselbe Adresse Bereich und Thema abonniert, kommt jeder Artikel nur einmal.

## Ergänzung: Abo-Seite in zwei Schritten
- Schritt 1 „Was möchtest du lesen?“: Bereiche und Themen als Auswahl-Chips (immer sichtbar, Häkchen und Farbe zeigen die Wahl, Tastatur und 44-px-Ziele). Schritt 2: Adresse und ein Knopf. Feed und „Abonnement beenden“ bleiben eingeklappt darunter.
- Vom Artikel aus (`/abonnieren?area=…&artikel=<slug>`) sind dessen Themen vorgewählt (hat er keine, sein Bereich); ein Hinweis nennt den Artikel.
- Öffentliche Seiten laden CSS/JS mit `?v=<Änderungszeit>` (wie die Admin-Oberfläche), damit nach einem Deploy keine alten Styles aus dem Browser-Cache erscheinen (ein sichtbarer Honeypot und ungestylte Auswahl waren die Folge).

## Ergänzung: Verwaltungsseite statt Einzel-Abmeldung
- Der Knopf in Abo-Mails und die Abmelde-Anforderung führen auf `/abo/verwalten?t=…` (HMAC-Token, kein Cookie): Liste aller Abonnements der Adresse, „Auswahl abbestellen“, „Alles abbestellen“ (löscht die Adresse) und bis zu 8 Vorschläge zum Folgen (sofort aktiv). Die Abmelde-Anforderung per Adresse sendet **eine** Mail mit der Liste. `/abo/abmelden` bleibt als Alt-Link gültig und zeigt dieselbe Seite.
- Same-Origin der Formulare: `Sec-Fetch-Site: same-origin` oder gleiche Adresse (Schema egal); Formularseite mit `Referrer-Policy: same-origin`. Audit: [docs/AUDIT-ABO-TEILEN-KURZLINK-2026-12-28.md](../AUDIT-ABO-TEILEN-KURZLINK-2026-12-28.md).

## Ergänzung: Abonnieren vom Artikel aus, Zusammenfassung in der Bestätigungsmail
- Vom Artikel aus ist nur dessen **Bereich** vorgewählt; Themen sind nie vorgewählt und nie nötig, können aber zusätzlich gewählt werden.
- Das Formular führt den Artikel (`from=<slug>`) mit. Die Bestätigungsmail fasst die Auswahl zusammen: ganze Bereiche, Themen, „Ausgelöst vom Artikel“ (nur der Titel, maskiert), was man erhält und die Adresse.
- Auswahl-Chips heißen `.pick`/`.picks` (die Klassen `.chip`/`.chips` gehören der Anzeige in Listen und kollidierten mit dem Abo-Formular).

## Ergänzung: Abschlussmail nach der Bestätigung
- Nach dem Klick auf den Bestätigungslink sendet `confirm()` eine Mail „Dein Abonnement ist aktiv“ mit Zusammenfassung (ganze Bereiche, Themen, was man erhält, Adresse) und dem Knopf „Abonnements verwalten“. Sie geht nur bei neu aktivierten Abonnements raus; ein erneuter Klick auf denselben Link sendet nichts.

## Ergänzung: Verwaltungslink gilt nur einmal, Seite zeigt zugeordnete Artikel
- Der Link `/abo/verwalten?t=…` aus einer Mail ist **einmal gültig**. Das Öffnen der Seite (GET) verbraucht ihn nicht, damit Mail-Scanner ihn nicht entwerten; erst der Klick auf „Verwaltung öffnen“ (POST) tut das, speichert nur den Hash (`subscription_links_used`) und startet eine **Sitzung von 30 Minuten** (Cookie `abo_s`, HttpOnly, Secure, SameSite=Strict, Pfad `/abo/verwalten`; gespeichert wird nur der Hash in `subscription_sessions`, keine Adresse im Klartext). Danach kommt ein Redirect auf `/abo/verwalten` ohne Token in der URL.
- Ein benutzter Link zeigt „schon benutzt“ und verweist auf die Anforderung eines neuen Links. Der Abmelde-Alt-Link `/abo/abmelden` ist davon nicht betroffen. Da das Token je Abonnement stabil ist, entwertet die Nutzung auch ältere Mails desselben Abonnements; ein neuer Link lässt sich jederzeit per Adresse anfordern.
- Die Verwaltungsseite zeigt je Abonnement (Bereich oder Thema) die bis zu 5 neuesten zugeordneten Artikel mit Link. Migration `053_subscription_links_sessions.sql`.
- Test: `SubscriptionsTest::testManageLinkWorksOnlyOnceAndOpensShortSession`.

## Ergänzung: Abo vom Artikel aus gilt nur für diesen Artikel
- Wer vom Artikel aus abonniert, abonniert **nur diesen Artikel**: Zeile `area = 'artikel'`, `topic = <Slug>` (keine Migration, vorhandene Spalten). Bereiche und Themen sind nicht vorgewählt und bleiben optional; die Auswahl „Nur dieser Artikel“ ist vorgewählt und abwählbar. Ohne jede Auswahl gilt der Artikel.
- `notifyArticle` meldet Einzelartikel-Abos bei jeder (erneuten) Veröffentlichung dieses Artikels in der abonnierten Sprache; ein Doppelaufruf binnen 10 Minuten sendet nichts. Bereichs- und Themenabos werden weiter nur einmal je Artikel benachrichtigt.
- Bestätigungs-, Abschluss- und Verwaltungsseite zeigen „Artikel: <Titel>“ mit Link; die Verwaltungsseite erlaubt das Beenden einzeln. Test: `SubscriptionsTest::testSingleArticleSubscriptionOnlyGetsThatArticleAndItsUpdates`.
- Präzisierung zum Einmal-Link: Eine Adresse mit `?t=…` zeigt **nie** die Verwaltung selbst, auch nicht bei offener Sitzung, sondern nur „Verwaltung öffnen“ (Link unbenutzt) oder „schon benutzt“. Die Verwaltung liegt nur unter `/abo/verwalten` ohne Token (Sitzungs-Cookie, 303 nach dem Klick). Mail-Scanner, die den Link nur per GET abrufen, verbrauchen ihn nicht und der Mensch kann ihn danach noch öffnen; erst der Klick (POST) verbraucht ihn.
- Präzisierung: Der Mail-Link lässt sich über den Dialog **zweimal** öffnen (`Subscriptions::LINK_USES`, Zähler `uses`); die dritte Nutzung zeigt „schon benutzt“. So überlebt er einen Scanner, der den Knopf auslöst, oder ein versehentlich geschlossenes Fenster.
